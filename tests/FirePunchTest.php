<?php
/**
 * Test end-to-end su un WordPress reale (SQLite) con GD e fallback da Imagick.
 *
 * Ogni test crea allegati veri, esegue la conversione e controlla il markup che il
 * frontend produce: la regola principale è che nessun <source> punti a un file che non
 * esiste, perché il browser non torna all'<img> e mostra un'immagine rotta.
 */

use PHPUnit\Framework\TestCase;

class FirePunchTest extends TestCase {

	/**
	 * @var MB_AVIF_WebP_Optimizer
	 */
	private $plugin;

	/**
	 * @var int[]
	 */
	private $attachments = array();

	/**
	 * @var array[] Filters added by the current test: array( hook, callback ).
	 */
	private $filters = array();

	protected function setUp(): void {
		$this->plugin = MB_AVIF_WebP_Optimizer::get_instance();

		// GD come unico editor: è l'ambiente più comune su hosting condiviso, ed è quello
		// che permette di confrontare l'output byte per byte con imagewebp()/imageavif().
		$this->add_test_filter( 'wp_image_editors', static fn() => array( 'WP_Image_Editor_GD' ) );

		if ( ! WP_Image_Editor_GD::supports_mime_type( 'image/webp' ) ) {
			$this->markTestSkipped( 'GD senza supporto WebP.' );
		}
	}

	protected function tearDown(): void {
		foreach ( $this->attachments as $attachment_id ) {
			wp_delete_attachment( $attachment_id, true );
		}

		foreach ( $this->filters as $filter ) {
			remove_filter( $filter[0], $filter[1], $filter[2] );
		}

		$this->attachments = array();
		$this->filters     = array();
		$_REQUEST          = array();
	}

	public function test_worker_recovers_a_lost_job_without_writing_wordpress_metadata(): void {
		$uploads = wp_upload_dir();
		$file    = $uploads['path'] . '/firepunch-' . uniqid() . '.jpg';
		$this->write_photo( $file, 42 );
		$id       = $this->create_image_attachment( $file, 'image/jpeg' );
		$metadata = get_post_meta( $id, '_wp_attachment_metadata', true );

		$this->assertSame( 'queued', get_post_meta( $id, '_firepunch', true )['status'] ?? null );
		wp_clear_scheduled_hook( 'firepunch_process_queue' );
		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id ) );
		$this->assertSame( $metadata, get_post_meta( $id, '_wp_attachment_metadata', true ) );

		do_action( 'firepunch_process_queue' );

		$this->assertSame( 'done', get_post_meta( $id, '_firepunch', true )['status'] );
		$this->assertSame( $metadata, get_post_meta( $id, '_wp_attachment_metadata', true ) );
		$this->assertFileExists( $file . '.webp' );
		$this->assertNoMissingFiles( $this->get_sources( wp_get_attachment_image( $id ) ) );
	}

	public function test_upgrade_converts_an_attachment_without_state(): void {
		$uploads = wp_upload_dir();
		$file    = $uploads['path'] . '/firepunch-' . uniqid() . '.jpg';
		$this->write_photo( $file, 43 );
		$id = $this->create_image_attachment( $file, 'image/jpeg' );

		delete_post_meta( $id, '_firepunch' );
		delete_option( 'firepunch_library_scan' );
		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_firepunch' ) );

		do_action( 'firepunch_process_queue' );

		$this->assertFileExists( $file . '.webp' );
		$this->assertStringContainsString( 'image/webp', wp_get_attachment_image( $id ) );
	}

	public function test_interrupted_encoding_resumes_from_a_webp_checkpoint(): void {
		$this->require_avif();

		$uploads = wp_upload_dir();
		$file    = $uploads['path'] . '/firepunch-' . uniqid() . '.jpg';
		$this->write_photo( $file, 44 );
		$id     = $this->create_image_attachment( $file, 'image/jpeg' );
		$editor = new class( '' ) extends WP_Image_Editor_GD {
			public static $interrupt = true;

			public function save( $destfilename = null, $mime_type = null ) {
				$saved = parent::save( $destfilename, $mime_type );
				if ( 'image/avif' === $mime_type && self::$interrupt ) {
					self::$interrupt = false;
					throw new RuntimeException( 'Encoding interrupted' );
				}
				return $saved;
			}
		};
		$this->add_test_filter( 'wp_image_editors', static fn() => array( get_class( $editor ) ), 20 );

		try {
			$this->plugin->process_attachment_variants( $id );
			$this->fail( 'The fixture should interrupt AVIF encoding.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Encoding interrupted', $error->getMessage() );
		}

		$state = get_post_meta( $id, '_firepunch', true );
		$inode = fileinode( $file . '.webp' );
		$this->assertSame( 'processing', $state['status'] );
		$this->assertFileExists( $state['temporary'] );
		$this->assertFileDoesNotExist( $file . '.avif' );
		$this->assertStringContainsString( 'image/webp', wp_get_attachment_image( $id ) );

		do_action( 'firepunch_process_queue' );

		clearstatcache();
		$this->assertSame( $inode, fileinode( $file . '.webp' ) );
		$this->assertFileDoesNotExist( $state['temporary'] );
		$this->assertFileExists( $file . '.avif' );
		$this->assertSame( 'done', get_post_meta( $id, '_firepunch', true )['status'] );
	}

	public function test_periodic_scan_reencodes_after_quality_changes(): void {
		$id   = $this->create_converted_image();
		$file = get_attached_file( $id );
		$this->add_test_filter( 'firepunch_variant_quality', static fn( $quality, $mime ) => 'image/webp' === $mime ? 40 : $quality, 10, 2 );
		delete_option( 'firepunch_library_scan' );

		do_action( 'firepunch_process_queue' );

		$this->assertSame( $this->reference_size( $file, 'webp', 40 ), filesize( $file . '.webp' ) );
		$this->assertSame( 'done', get_post_meta( $id, '_firepunch', true )['status'] );
	}

	public function test_saved_settings_replan_the_library_in_background(): void {
		$id       = $this->create_converted_image();
		$source   = get_attached_file( $id );
		$previous = get_post_meta( $id, MB_AVIF_WebP_Optimizer::STATE_META, true );
		$scan     = get_option( MB_AVIF_WebP_Optimizer::SCAN_OPTION );
		update_option( MB_AVIF_WebP_Optimizer::SCAN_OPTION, array( 'after' => $id, 'next' => time() + DAY_IN_SECONDS, 'manual' => false ) );

		try {
			$this->plugin->register_settings();
			update_option( 'firepunch_settings', array( 'webp' => '42', 'avif' => '30', 'sizes' => array( 'medium' ), 'content' => '1' ) );
			$this->assertSame( $previous, get_post_meta( $id, MB_AVIF_WebP_Optimizer::STATE_META, true ) );
			$this->assertSame( 0, get_option( MB_AVIF_WebP_Optimizer::SCAN_OPTION )['after'] );

			$this->plugin->process_queue();
			$state = get_post_meta( $id, MB_AVIF_WebP_Optimizer::STATE_META, true );
			$this->assertNotSame( $previous['hash'], $state['hash'] );
			$this->assertCount( 2, $state['files'] );
			clearstatcache( true, $source . '.webp' );
			$this->assertSame( $this->reference_size( $source, 'webp', 42 ), filesize( $source . '.webp' ) );
		} finally {
			unregister_setting( 'firepunch', 'firepunch_settings' );
			delete_option( 'firepunch_settings' );
			update_option( MB_AVIF_WebP_Optimizer::SCAN_OPTION, $scan );
		}
	}

	public function test_settings_reject_invalid_values_and_switch_off_content_only(): void {
		$id = $this->create_converted_image();
		try {
			$this->plugin->register_settings();
			$settings = array( 'webp' => 82, 'avif' => 60, 'sizes' => null, 'content' => false );
			update_option( 'firepunch_settings', array( 'webp' => '82', 'avif' => '60', 'all_sizes' => '1' ) );
			$this->assertSame( $settings, get_option( 'firepunch_settings' ) );
			foreach ( array(
				array( 'webp' => '101' ),
				array( 'avif' => array( 60 ) ),
				array( 'sizes' => array( '../thumbnail' ), 'all_sizes' => '0' ),
			) as $invalid ) {
				update_option( 'firepunch_settings', $invalid + array( 'webp' => '75', 'avif' => '50' ) );
				$this->assertSame( $settings, get_option( 'firepunch_settings' ) );
			}

			$image = '<img src="' . wp_get_attachment_url( $id ) . '" alt="">';
			$this->assertStringNotContainsString( '<picture', apply_filters( 'the_content', $image ) );
			$this->assertSame( $image, apply_filters( 'acf_the_content', $image ) );
			$this->add_test_filter( 'the_content', static fn( $html ) => $html . wp_get_attachment_image( $id ), 10 );
			$this->assertStringNotContainsString( '<picture', apply_filters( 'the_content', '' ) );
			$this->assertStringContainsString( '<picture>', wp_get_attachment_image( $id ) );
		} finally {
			unregister_setting( 'firepunch', 'firepunch_settings' );
			delete_option( 'firepunch_settings' );
		}
	}

	public function test_http_diagnostics_separate_encoder_support_from_the_http_response_and_clean_up(): void {
		$observed = array();
		$uploads  = wp_get_upload_dir();
		$this->add_test_filter( 'pre_http_request', function ( $preempt, $args, $url ) use ( &$observed, $uploads ) {
			$this->assertStringStartsWith( $uploads['baseurl'] . '/', $url );
			$this->assertSame( 0, $args['redirection'] );
			$this->assertLessThanOrEqual( 5, $args['timeout'] );
			$path = $uploads['basedir'] . substr( $url, strlen( $uploads['baseurl'] ) );
			$this->assertSame( 'image/' . pathinfo( $path, PATHINFO_EXTENSION ), wp_get_image_mime( $path ) );
			$observed[] = $path;

			return array(
				'body'     => file_get_contents( $path ),
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'content-type' => 'application/octet-stream', 'cache-control' => 'max-age=300', 'vary' => 'Accept' ),
			);
		}, 10, 3 );

		$result = $this->plugin->run_http_test();
		$this->assertTrue( $result['webp']['supported'] );
		$this->assertGreaterThan( 0, $result['webp']['encoded'] );
		$this->assertSame( 200, $result['webp']['http']['status'] );
		$this->assertSame( 'application/octet-stream', $result['webp']['http']['type'] );
		$this->assertSame( 'max-age=300', $result['webp']['http']['headers']['cache-control'] );
		$this->assertFalse( $result['webp']['ok'] );
		foreach ( $observed as $path ) {
			$this->assertFileDoesNotExist( $path );
			$this->assertFileDoesNotExist( substr( $path, 0, strrpos( $path, '.' ) ) );
		}
	}

	public function test_server_accept_requires_explicit_positive_quality_and_respects_priority(): void {
		$accept = new ReflectionMethod( $this->plugin, 'server_formats' );
		$this->assertSame( array(), $accept->invoke( $this->plugin, 'image/*;q=1, image/avif;q=0, image/webp;q=0.000' ) );
		$this->assertSame( array( 'webp' ), $accept->invoke( $this->plugin, 'image/avif;q=0, IMAGE/WEBP; q=1' ) );
		$this->assertSame( array( 'webp', 'avif' ), $accept->invoke( $this->plugin, 'image/avif;q=0.5, image/webp;q=0.9' ) );
		$this->assertSame( array( 'avif', 'webp' ), $accept->invoke( $this->plugin, 'image/webp,image/avif' ) );
		$this->assertSame( array(), $accept->invoke( $this->plugin, 'image/avif;q=bad, image/webp;q=0, image/webp' ) );
		$this->assertSame( array(), $accept->invoke( $this->plugin, 'image/png, image/avif;q=0.7', 'image/png' ) );
	}

	public function test_apache_rules_preserve_existing_rules_on_activation_and_rollback(): void {
		$dir = wp_upload_dir()['path'] . '/firepunch-rules-' . wp_generate_uuid4();
		wp_mkdir_p( $dir );
		$path     = $dir . '/.htaccess';
		$original = "RewriteEngine On\r\nRewriteRule ^private\\.jpg$ - [F,L]";
		$manage   = new ReflectionMethod( $this->plugin, 'manage_apache_rules' );
		try {
			file_put_contents( $path, $original );
			$this->assertTrue( $manage->invoke( $this->plugin, $dir, '# test rules' ) );
			$this->assertStringStartsWith( $original . "\n# BEGIN FirePunch Images\n", file_get_contents( $path ) );
			$this->assertTrue( $manage->invoke( $this->plugin, $dir ) );
			$this->assertSame( $original, file_get_contents( $path ) );

			$broken = $original . "\n# BEGIN FirePunch Images\n";
			file_put_contents( $path, $broken );
			$this->assertFalse( $manage->invoke( $this->plugin, $dir, '# test rules' ) );
			$this->assertSame( $broken, file_get_contents( $path ) );
		} finally {
			wp_delete_file( $path );
			rmdir( $dir );
		}
	}

	public function test_webp_variant_uses_plugin_quality(): void {
		$id   = $this->create_converted_image();
		$file = get_attached_file( $id );

		$this->assertFileExists( $file . '.webp' );
		$this->assertSame( $this->reference_size( $file, 'webp', 82 ), filesize( $file . '.webp' ), 'WebP non generato a qualità 82.' );
	}

	public function test_avif_variant_uses_plugin_quality(): void {
		$this->require_avif();

		$id   = $this->create_converted_image();
		$file = get_attached_file( $id );

		$this->assertFileExists( $file . '.avif' );
		$this->assertSame( $this->reference_size( $file, 'avif', 60 ), filesize( $file . '.avif' ), 'AVIF non generato a qualità 60.' );
	}

	public function test_imagick_webp_falls_back_to_gd_for_avif(): void {
		$this->require_avif();

		require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
		if ( ! WP_Image_Editor_Imagick::test() || ! WP_Image_Editor_Imagick::supports_mime_type( 'image/webp' ) ) {
			$this->markTestSkipped( 'Imagick senza supporto WebP.' );
		}

		// Model an Imagick build without AVIF while keeping the real WebP encoder.
		$editor = new class( '' ) extends WP_Image_Editor_Imagick {
			public static $webp_files = array();

			public static function supports_mime_type( $mime_type ) {
				return 'image/avif' !== $mime_type && parent::supports_mime_type( $mime_type );
			}

			public function save( $destfilename = null, $mime_type = null ) {
				$source = $this->file;
				$saved  = parent::save( $destfilename, $mime_type );
				if ( 'image/webp' === $mime_type && ! is_wp_error( $saved ) ) {
					self::$webp_files[] = $source;
				}
				return $saved;
			}
		};

		$this->add_test_filter( 'wp_image_editors', static fn() => array( get_class( $editor ), 'WP_Image_Editor_GD' ), 20 );

		$id   = $this->create_converted_image();
		$file = get_attached_file( $id );

		$this->assertContains( $file, $editor::$webp_files );
		$this->assertSame( 'image/webp', wp_get_image_mime( $file . '.webp' ) );
		$this->assertSame( 'image/avif', wp_get_image_mime( $file . '.avif' ) );
		$this->assertSame( $this->reference_size( $file, 'avif', 60 ), filesize( $file . '.avif' ) );
	}

	public function test_quality_filter_is_applied(): void {
		$this->add_test_filter( 'firepunch_variant_quality', static fn( $quality, $mime ) => 'image/webp' === $mime ? 40 : $quality, 10, 2 );

		$id   = $this->create_converted_image();
		$file = get_attached_file( $id );

		$this->assertSame( $this->reference_size( $file, 'webp', 40 ), filesize( $file . '.webp' ) );
	}

	public function test_avif_conversion_does_not_read_discarded_webp(): void {
		$this->require_avif();

		$uploads = wp_upload_dir();
		$file    = $uploads['path'] . '/firepunch-' . uniqid() . '.png';
		$image   = imagecreatetruecolor( 16, 16 );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 25, 45, 70 ) );
		imagefilledrectangle( $image, 3, 5, 12, 10, imagecolorallocate( $image, 255, 190, 50 ) );
		imagepng( $image, $file, 9 );

		$id        = $this->create_image_attachment( $file, 'image/png' );
		$discarded = array();
		$this->add_test_filter( 'wp_delete_file', static function ( $path ) use ( &$discarded ) {
			if ( str_starts_with( wp_basename( $path ), '.firepunch-' ) && filesize( $path ) > 0 ) {
				$discarded[] = pathinfo( $path, PATHINFO_EXTENSION );
			}
			return $path;
		} );

		$warnings = array();
		set_error_handler( static function ( $severity, $message ) use ( &$warnings ) {
			$warnings[] = $message;
			return true;
		}, E_WARNING );
		try {
			$this->plugin->process_attachment_variants( $id );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $warnings );
		$this->assertSame( array( 'webp', 'avif' ), $discarded );
		$this->assertFileDoesNotExist( $file . '.webp' );
		$this->assertFileDoesNotExist( $file . '.avif' );
	}

	public function test_fully_converted_image_gets_every_candidate_in_both_formats(): void {
		$id   = $this->create_converted_image();
		$html = wp_get_attachment_image( $id, 'large' );

		$sources = $this->get_sources( $html );
		$count   = $this->count_img_candidates( $html );

		$this->assertStringStartsWith( '<picture>', $html );
		$this->assertCount( $count, $sources['webp'] );

		if ( WP_Image_Editor_GD::supports_mime_type( 'image/avif' ) ) {
			$this->assertCount( $count, $sources['avif'] );
		}

		$this->assertNoMissingFiles( $sources );
	}

	public function test_post_content_optimizes_images_outside_existing_pictures(): void {
		$id    = $this->create_converted_image();
		$image = sprintf( '<img src="%s" class="wp-image-%d" alt="Width &gt; height">', esc_url( wp_get_attachment_url( $id ) ), $id );
		$html  = '<picture data-owner="theme">' . $image . '</picture>'
			. '<figure><a href="/detail">' . $image . '</a><figcaption>Caption</figcaption></figure>';

		$result = apply_filters( 'the_content', $html );

		$this->assertSame( 2, substr_count( $result, '<picture' ) );
		$this->assertStringContainsString( '<picture data-owner="theme"><img', $result );
		$this->assertStringContainsString( '<a href="/detail"><picture class="firepunch-content-picture">', $result );
		$this->assertStringContainsString( 'alt="Width &gt; height"', $result );
		$this->assertStringContainsString( '<figcaption>Caption</figcaption>', $result );
		$this->assertStringContainsString( 'image/webp', $result );
		$this->assertNoMissingFiles( $this->get_sources( $result ) );
	}

	public function test_image_block_uses_variants_in_post_content(): void {
		$id    = $this->create_converted_image();
		$image = sprintf( '<img src="%s" class="wp-image-%d" alt="">', esc_url( wp_get_attachment_url( $id ) ), $id );
		$html  = '<!-- wp:image {"id":' . $id . ',"linkDestination":"none"} -->'
			. '<figure class="wp-block-image">' . $image . '</figure><!-- /wp:image -->';

		$result = apply_filters( 'the_content', $html );

		$this->assertStringContainsString( '<figure class="wp-block-image"><picture class="firepunch-content-picture">', $result );
		$this->assertNotEmpty( $this->get_sources( $result )['webp'] );
		$this->assertNoMissingFiles( $this->get_sources( $result ) );
	}

	public function test_acf_content_optimizes_a_library_image_without_an_image_class(): void {
		$id    = $this->create_converted_image();
		$image = sprintf( '<img src="%s" alt="Local image">', esc_url( wp_get_attachment_url( $id ) ) );

		$result = apply_filters( 'acf_the_content', '<p>' . $image . '</p>' );

		$this->assertStringContainsString( '<p><picture class="firepunch-content-picture">', $result );
		$this->assertStringContainsString( 'image/webp', $result );
		$this->assertNoMissingFiles( $this->get_sources( $result ) );
	}

	public function test_post_content_preserves_lightbox_and_non_media_images(): void {
		if ( ! is_wp_version_compatible( '6.4' ) ) {
			$this->markTestSkipped( 'Le lightbox native richiedono WordPress 6.4.' );
		}
		$id    = $this->create_converted_image();
		$image = sprintf( '<img src="%s" class="wp-image-%d" alt="">', esc_url( wp_get_attachment_url( $id ) ), $id );
		$html  = '<!-- wp:image {"id":' . $id . ',"linkDestination":"none","lightbox":{"enabled":true}} -->'
			. '<figure class="wp-block-image">' . $image . '</figure><!-- /wp:image -->'
			. '<p><img src="https://example.net/photo.jpg" alt="Remote image"></p>';

		$result = apply_filters( 'the_content', $html );

		$this->assertStringContainsString( 'wp-lightbox-container', $result );
		$this->assertStringContainsString( 'https://example.net/photo.jpg', $result );
		$this->assertStringNotContainsString( '<picture', $result );
	}

	public function test_gutenberg_gallery_preserves_links_captions_and_the_lightbox(): void {
		require_once __DIR__ . '/fixtures/blocks.php';
		$first  = $this->create_converted_image();
		$second = $this->create_converted_image();
		$third  = $this->create_converted_image();
		$blocks = firepunch_test_image_blocks( $first, $second, $third );
		$html   = apply_filters( 'the_content', $blocks['gallery'] );

		$this->assertStringContainsString( '<a href="' . wp_get_attachment_url( $second ) . '"><picture', $html );
		$this->assertStringContainsString( '>Image caption</figcaption>', $html );
		$this->assertStringContainsString( '>Gallery caption</figcaption>', $html );
		if ( is_wp_version_compatible( '6.4' ) ) {
			$this->assertSame( 2, substr_count( $html, '<picture class="firepunch-content-picture">' ) );
			$this->assertMatchesRegularExpression( '/data-wp-on--click="actions\.(?:core\.image\.)?showLightbox"/', $html );
		} else {
			$this->assertSame( 3, substr_count( $html, '<picture class="firepunch-content-picture">' ) );
		}
		$this->assertNoMissingFiles( $this->get_sources( $html ) );
	}

	public function test_gutenberg_cover_preserves_the_focal_point_and_overlay(): void {
		require_once __DIR__ . '/fixtures/blocks.php';
		$id     = $this->create_converted_image();
		$blocks = firepunch_test_image_blocks( $id, $id, $id );
		$html   = apply_filters( 'the_content', $blocks['cover'] );

		$this->assertStringContainsString( '</span><picture', $html );
		$this->assertStringContainsString( 'data-object-position="25% 65%"', $html );
		$this->assertStringContainsString( 'object-position:25% 65%', $html );
		$this->assertStringContainsString( 'wp-block-cover__inner-container', $html );
		$this->assertStringContainsString( '>Cover title</p>', $html );
		$this->assertNoMissingFiles( $this->get_sources( $html ) );
	}

	public function test_gutenberg_media_and_text_keeps_its_link_and_mobile_stacking_class(): void {
		require_once __DIR__ . '/fixtures/blocks.php';
		$id     = $this->create_converted_image();
		$blocks = firepunch_test_image_blocks( $id, $id, $id );
		$html   = apply_filters( 'the_content', $blocks['media_text'] );

		$this->assertStringContainsString( 'has-media-on-the-right is-stacked-on-mobile', $html );
		$this->assertStringContainsString( '<figure class="wp-block-media-text__media"><a href="' . wp_get_attachment_url( $id ) . '"><picture', $html );
		$this->assertStringContainsString( '>Media and text copy</p>', $html );
		$this->assertNoMissingFiles( $this->get_sources( $html ) );
	}

	public function test_classic_caption_keeps_a_linked_image_and_caption(): void {
		$id  = $this->create_converted_image();
		$url = wp_get_attachment_url( $id );
		$html = apply_filters( 'the_content', '[caption id="attachment_' . $id . '" align="aligncenter" width="1200"]'
			. '<a href="' . $url . '"><img src="' . $url . '" class="wp-image-' . $id . '" alt="Linked photo"></a> Classic caption[/caption]' );

		$this->assertStringContainsString( '<a href="' . $url . '"><picture', $html );
		$this->assertStringContainsString( '>Classic caption</', $html );
		$this->assertNoMissingFiles( $this->get_sources( $html ) );
	}

	public function test_external_fallback_is_preserved_even_if_its_srcset_is_local(): void {
		$id   = $this->create_converted_image();
		$html = '<img src="https://example.net/photo.jpg" class="wp-image-' . $id . '" srcset="' . wp_get_attachment_url( $id ) . ' 1200w" alt="">';

		$this->assertSame( $html, $this->plugin->filter_content_images( $html ) );
	}

	public function test_local_fallback_with_a_query_keeps_its_unversioned_srcset(): void {
		$id   = $this->create_converted_image();
		$url  = wp_get_attachment_url( $id );
		$html = '<img src="' . $url . '?v=2" class="wp-image-' . $id . '" srcset="' . $url . ' 1200w" alt="">';
		$this->assertStringContainsString( '<source srcset="' . $url . '.webp 1200w"', $this->plugin->filter_content_images( $html ) );
	}

	public function test_verified_server_mode_keeps_the_original_url_for_supported_uploads(): void {
		$id = $this->create_converted_image();
		update_option( MB_AVIF_WebP_Optimizer::SERVER_OPTION, array( 'mode' => 'apache' ), false );
		try {
			$html = wp_get_attachment_image( $id, 'large' );
			$this->assertStringNotContainsString( '<picture', $html );
			$this->assertStringContainsString( ' srcset=', $html );
		} finally {
			delete_option( MB_AVIF_WebP_Optimizer::SERVER_OPTION );
		}
	}

	public function test_crop_without_srcset_never_points_to_a_missing_variant(): void {
		// La thumbnail 150x150 ha proporzioni uniche, quindi niente srcset: il src è il
		// taglio stesso, e la sua variante manca perché esclusa dalla conversione.
		$this->add_test_filter( 'firepunch_variant_image_sizes', static fn( $sizes ) => array_diff( $sizes, array( 'thumbnail' ) ) );

		$id   = $this->create_converted_image();
		$html = wp_get_attachment_image( $id, 'thumbnail' );

		$this->assertStringNotContainsString( 'srcset=', $html );
		$this->assertNoMissingFiles( $this->get_sources( $html ) );
	}

	public function test_missing_avif_candidate_falls_back_to_complete_webp_srcset_and_is_repaired(): void {
		$this->require_avif();

		$id       = $this->create_converted_image();
		$uploads  = wp_get_upload_dir();
		$original = wp_get_attachment_image( $id, 'large' );
		$sources  = $this->get_sources( $original );
		$this->assertGreaterThanOrEqual( 2, count( $sources['avif'] ) );
		$missing = str_replace( $uploads['baseurl'], $uploads['basedir'], array_slice( $sources['avif'], 0, 2 ) );
		foreach ( $missing as $path ) {
			wp_delete_file( $path );
		}
		$state = get_post_meta( $id, '_firepunch', true );
		$html  = wp_get_attachment_image( $id, 'large' );
		$this->assertSame( array(), $this->get_sources( $html )['avif'] );
		$this->assertSame( $sources['webp'], $this->get_sources( $html )['webp'] );
		$this->assertSame( $state, get_post_meta( $id, '_firepunch', true ) );

		$this->run_shutdown_actions();
		$this->assertSame( 'queued', get_post_meta( $id, '_firepunch', true )['status'] );
		$this->assertSame( $sources['webp'], $this->get_sources( wp_get_attachment_image( $id, 'large' ) )['webp'] );
		$this->plugin->process_attachment_variants( $id );
		foreach ( $missing as $path ) {
			$this->assertFileExists( $path );
		}
		$this->assertSame( $sources, $this->get_sources( wp_get_attachment_image( $id, 'large' ) ) );
	}

	public function test_missing_variant_with_an_alternate_name_falls_back_to_original_and_recovers_its_url(): void {
		$uploads = wp_upload_dir();
		$source  = $uploads['path'] . '/firepunch-' . uniqid() . '.jpg';
		$this->write_photo( $source, 9 );
		$id = $this->create_image_attachment( $source, 'image/jpeg' );

		$other = $source . '.webp';
		file_put_contents( $other, 'existing file' );
		try {
			$this->plugin->process_attachment_variants( $id );
			$original = '<img src="' . wp_get_attachment_url( $id ) . '" alt="Original">';
			$sources  = $this->get_sources( $this->plugin->transform_img_to_picture( $original, $id ) );
			$this->assertCount( 1, $sources['webp'] );
			$variant = str_replace( $uploads['baseurl'], $uploads['basedir'], $sources['webp'][0] );
			$this->assertNotSame( $other, $variant );
			foreach ( array_merge( $sources['webp'], $sources['avif'] ) as $url ) {
				wp_delete_file( str_replace( $uploads['baseurl'], $uploads['basedir'], $url ) );
			}

			$this->assertSame( $original, $this->plugin->transform_img_to_picture( $original, $id ) );
			$this->run_shutdown_actions();
			$this->plugin->process_attachment_variants( $id );
			$this->assertFileExists( $variant );
			$this->assertSame( $sources, $this->get_sources( $this->plugin->transform_img_to_picture( $original, $id ) ) );
			$this->assertSame( 'existing file', file_get_contents( $other ) );
		} finally {
			wp_delete_file( $other );
		}
	}

	public function test_format_is_offered_only_when_every_candidate_has_it(): void {
		$this->add_test_filter( 'firepunch_variant_image_sizes', static fn( $sizes ) => array_intersect( $sizes, array( 'medium' ) ) );

		$id   = $this->create_converted_image();
		$html = wp_get_attachment_image( $id, 'large' );

		$this->assertSame( array( 'avif' => array(), 'webp' => array() ), $this->get_sources( $html ) );
		$this->assertStringNotContainsString( '<picture', $html );
	}

	public function test_image_edit_requeues_conversion_and_never_serves_old_variants(): void {
		$id = $this->create_converted_image();

		$_REQUEST = array(
			'history' => '[{"r":90}]',
			'target'  => 'all',
			'context' => '',
			'do'      => 'save',
		);
		$result   = wp_save_image( $id );
		$this->assertTrue( empty( $result->error ), $result->error ?? '' );

		$this->assertSame( 'queued', get_post_meta( $id, '_firepunch', true )['status'] );
		$this->assertNoMissingFiles( $this->get_sources( wp_get_attachment_image( $id, 'full' ) ) );

		$this->plugin->process_attachment_variants( $id );
		wp_cache_delete( $id, 'post_meta' );

		$html    = wp_get_attachment_image( $id, 'full' );
		$sources = $this->get_sources( $html );

		$this->assertNotEmpty( $sources['webp'] );
		$this->assertMatchesRegularExpression( '/-e\d{13}/', $sources['webp'][0], 'La variante non appartiene al file modificato.' );
		$this->assertNoMissingFiles( $sources );
	}

	public function test_replaced_source_regenerates_its_variants(): void {
		$id   = $this->create_converted_image();
		$file = get_attached_file( $id );
		$old  = md5_file( $file . '.webp' );

		// Some replacements preserve the original path and filesystem timestamp.
		$mtime = filemtime( $file );
		$this->write_photo( $file, 99 );
		touch( $file, $mtime );
		clearstatcache();

		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id ) );

		$this->plugin->process_attachment_variants( $id );
		clearstatcache();

		$this->assertFileExists( $file . '.webp' );
		$state = get_post_meta( $id, '_firepunch', true );
		$this->assertSame( 'done', $state['status'], wp_json_encode( $state ) );
		$this->assertNotSame( $old, md5_file( $file . '.webp' ) );
	}

	public function test_urls_with_query_string_are_never_extended(): void {
		$id = $this->create_converted_image();

		$this->add_test_filter(
			'wp_calculate_image_srcset',
			static function ( $sources ) {
				foreach ( $sources as $width => $source ) {
					$sources[ $width ]['url'] .= '?ver=1';
				}
				return $sources;
			}
		);

		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id, 'large' ) );
	}

	public function test_remote_host_needs_explicit_permission(): void {
		$id = $this->create_converted_image();

		$to_cdn = static function ( $url ) {
			return 'https://cdn.example.test' . wp_parse_url( $url, PHP_URL_PATH );
		};

		$this->add_test_filter(
			'wp_calculate_image_srcset',
			static function ( $sources ) use ( $to_cdn ) {
				foreach ( $sources as $width => $source ) {
					$sources[ $width ]['url'] = $to_cdn( $source['url'] );
				}
				return $sources;
			}
		);
		$this->add_test_filter(
			'wp_get_attachment_image_src',
			static function ( $image ) use ( $to_cdn ) {
				if ( is_array( $image ) ) {
					$image[0] = $to_cdn( $image[0] );
				}
				return $image;
			}
		);

		$this->assertStringNotContainsString( '<picture', wp_get_attachment_image( $id, 'large' ), 'Variante servita da un host dove potrebbe non esistere.' );

		$this->add_test_filter( 'firepunch_variant_url_allowed', '__return_true' );

		$this->assertStringContainsString( '//cdn.example.test/', implode( ' ', $this->get_sources( wp_get_attachment_image( $id, 'large' ) )['webp'] ) );
	}

	public function test_colliding_attachment_survives_conversion_regeneration_and_deletion(): void {
		$uploads = wp_upload_dir();
		$source  = $uploads['path'] . '/firepunch-' . uniqid() . '.jpg';
		$this->write_photo( $source, 7 );
		$id = $this->create_image_attachment( $source, 'image/jpeg' );

		$other = $source . '.webp';
		imagewebp( imagecreatetruecolor( 80, 80 ), $other );
		$other_id = $this->create_image_attachment( $other, 'image/webp' );
		$digest   = hash_file( 'sha256', $other );

		for ( $run = 0; $run < 2; ++$run ) {
			if ( $run ) {
				wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $source ) );
			}
			$this->plugin->process_attachment_variants( $id );
			$html = $this->plugin->transform_img_to_picture( '<img src="' . wp_get_attachment_url( $id ) . '">', $id );
			$urls = $this->get_sources( $html )['webp'];
			$this->assertCount( 1, $urls );
			$this->assertNotSame( wp_get_attachment_url( $other_id ), $urls[0] );
			$variant = str_replace( $uploads['baseurl'], $uploads['basedir'], $urls[0] );
			$this->assertSame( 1200, getimagesize( $variant )[0] );
			$this->assertSame( $digest, hash_file( 'sha256', $other ) );
		}

		wp_delete_attachment( $id, true );
		$this->assertFileDoesNotExist( $variant );
		$this->assertSame( $digest, hash_file( 'sha256', get_attached_file( $other_id ) ) );
	}

	public function test_import_claiming_a_published_variant_invalidates_its_old_url(): void {
		$id    = $this->create_converted_image();
		$other = get_attached_file( $id ) . '.webp';
		imagewebp( imagecreatetruecolor( 80, 80 ), $other );
		$other_id = $this->create_image_attachment( $other, 'image/webp' );
		$digest   = hash_file( 'sha256', $other );

		$html = wp_get_attachment_image( $id, 'full' );
		$this->assertStringNotContainsString( wp_get_attachment_url( $other_id ), $html );
		$this->plugin->process_attachment_variants( $id );
		$html = wp_get_attachment_image( $id, 'full' );
		$this->assertNotEmpty( $this->get_sources( $html )['webp'] );
		$this->assertStringNotContainsString( wp_get_attachment_url( $other_id ), $html );
		wp_delete_attachment( $id, true );
		$this->assertSame( $digest, hash_file( 'sha256', $other ) );
	}

	public function test_legacy_record_cannot_claim_an_existing_media_file(): void {
		$id     = $this->create_converted_image();
		$source = get_attached_file( $id );
		$state  = get_post_meta( $id, '_firepunch', true );
		unset( $state['owned'] );
		$state['hash'] = 'old-plan';
		update_post_meta( $id, '_firepunch', $state );
		$other_id = $this->create_image_attachment( $source . '.webp', 'image/webp' );
		$url      = wp_get_attachment_url( $other_id );
		$digest   = hash_file( 'sha256', $source . '.webp' );
		try {
			$this->assertStringNotContainsString( $url, wp_get_attachment_image( $id, 'full' ) );
			delete_option( 'firepunch_library_scan' );
			$this->plugin->process_queue();
			$html = wp_get_attachment_image( $id, 'full' );
			$this->assertNotEmpty( $this->get_sources( $html )['webp'] );
			$this->assertStringNotContainsString( $url, $html );
			wp_delete_attachment( $id, true );
			$this->assertSame( $digest, hash_file( 'sha256', $source . '.webp' ) );
		} finally {
			// Remove test fixtures intentionally retained because the old state lacks ownership.
			foreach ( $state['files'] as $file => $entry ) {
				foreach ( array( 'webp', 'avif' ) as $format ) {
					wp_delete_file( trailingslashit( wp_get_upload_dir()['basedir'] ) . $file . '.' . $format );
				}
			}
		}
	}

	public function test_deleting_an_unprocessed_attachment_preserves_unowned_siblings(): void {
		$source = wp_upload_dir()['path'] . '/firepunch-' . uniqid() . '.jpg';
		$this->write_photo( $source, 8 );
		$id = $this->create_image_attachment( $source, 'image/jpeg' );
		$other = $source . '.avif';
		file_put_contents( $other, 'existing file' );
		try {
			wp_delete_attachment( $id, true );
			$this->assertFileExists( $other );
		} finally {
			wp_delete_file( $other );
		}
	}

	public function test_deleting_the_attachment_removes_its_variants(): void {
		$id    = $this->create_converted_image();
		$files = glob( dirname( get_attached_file( $id ) ) . '/' . pathinfo( get_attached_file( $id ), PATHINFO_FILENAME ) . '*.{webp,avif}', GLOB_BRACE );

		$this->assertNotEmpty( $files );

		wp_delete_attachment( $id, true );
		$this->attachments = array();
		clearstatcache();

		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
	}

	/**
	 * Creates a JPEG attachment the way an upload does, then runs the background job.
	 */
	private function create_converted_image(): int {
		$uploads = wp_upload_dir();
		$path    = $uploads['path'] . '/firepunch-' . uniqid() . '.jpg';

		$this->write_photo( $path, count( $this->attachments ) + 1 );

		$id = $this->create_image_attachment( $path, 'image/jpeg' );
		$this->plugin->process_attachment_variants( $id );
		wp_cache_delete( $id, 'post_meta' );

		return $id;
	}

	private function create_image_attachment( string $path, string $mime_type ): int {
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime_type,
				'post_title'     => wp_basename( $path ),
				'post_status'    => 'inherit',
			),
			$path
		);

		$this->attachments[] = $id;

		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );

		return $id;
	}

	/**
	 * Writes a noisy, photo-like JPEG, so that next-gen variants are lighter than the source.
	 */
	private function write_photo( string $path, int $seed ): void {
		mt_srand( $seed );

		$width  = 1200;
		$height = 900;
		$image  = imagecreatetruecolor( $width, $height );

		for ( $y = 0; $y < $height; $y += 3 ) {
			for ( $x = 0; $x < $width; $x += 3 ) {
				$color = imagecolorallocate(
					$image,
					(int) ( $x * 255 / $width + mt_rand( 0, 40 ) ) % 256,
					(int) ( $y * 255 / $height + mt_rand( 0, 40 ) ) % 256,
					( $x + $y + mt_rand( 0, 30 ) ) % 256
				);
				imagefilledrectangle( $image, $x, $y, $x + 2, $y + 2, $color );
			}
		}

		imagejpeg( $image, $path, 90 );
	}

	/**
	 * Size of the same source encoded directly by GD at a known quality.
	 */
	private function reference_size( string $source, string $format, int $quality ): int {
		$image = imagecreatefromjpeg( $source );
		$path  = $source . '.reference.' . $format;

		'avif' === $format ? imageavif( $image, $path, $quality ) : imagewebp( $image, $path, $quality );

		$size = filesize( $path );
		unlink( $path );

		return $size;
	}

	/**
	 * @return array{avif: string[], webp: string[]} Candidate URLs (without descriptors) per format.
	 */
	private function get_sources( string $html ): array {
		$sources   = array(
			'avif' => array(),
			'webp' => array(),
		);
		$processor = new WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag( 'source' ) ) {
			$format = str_replace( 'image/', '', (string) $processor->get_attribute( 'type' ) );

			foreach ( explode( ',', (string) $processor->get_attribute( 'srcset' ) ) as $candidate ) {
				$sources[ $format ][] = strtok( trim( $candidate ), ' ' );
			}
		}

		return $sources;
	}

	private function run_shutdown_actions(): void {
		// WordPress normally drains every output buffer at the end of a request.
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		try {
			do_action( 'shutdown' );
		} finally {
			add_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		}
	}

	private function count_img_candidates( string $html ): int {
		$processor = new WP_HTML_Tag_Processor( $html );
		$processor->next_tag( 'img' );
		$srcset = $processor->get_attribute( 'srcset' );

		return is_string( $srcset ) ? count( explode( ',', $srcset ) ) : 1;
	}

	private function assertNoMissingFiles( array $sources ): void {
		$uploads = wp_upload_dir();

		foreach ( array_merge( $sources['avif'], $sources['webp'] ) as $url ) {
			$this->assertFileExists( str_replace( $uploads['baseurl'], $uploads['basedir'], $url ), 'Il <source> punta a un file inesistente: immagine rotta.' );
		}
	}

	private function require_avif(): void {
		if ( ! WP_Image_Editor_GD::supports_mime_type( 'image/avif' ) ) {
			$this->markTestSkipped( 'GD senza supporto AVIF.' );
		}
	}

	private function add_test_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
		add_filter( $hook, $callback, $priority, $args );
		$this->filters[] = array( $hook, $callback, $priority );
	}
}
