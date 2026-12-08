<?php
/** Popola un'installazione locale di WordPress con le immagini della demo. */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$wordpress = $argv[1] ?? '';
if ( '' === $wordpress || ! is_file( $wordpress . '/wp-load.php' ) ) {
	fwrite( STDERR, "Uso: php tests/bin/seed-demo.php <cartella-wordpress>\n" );
	exit( 1 );
}

if ( ! extension_loaded( 'gd' ) ) {
	fwrite( STDERR, "La demo richiede l'estensione PHP GD.\n" );
	exit( 1 );
}

require $wordpress . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

function firepunch_demo_photo( string $path ): bool {
	$width  = 2400;
	$height = 1600;
	$image  = imagecreatetruecolor( $width, $height );
	mt_srand( 226 );

	// Un paesaggio con texture a grana fine, così la compressione lavora su dettagli e gradienti.
	for ( $x = 0; $x < $width; $x += 2 ) {
		$ridge = 790 + 150 * sin( $x / 230 ) + 70 * sin( $x / 91 ) + 24 * sin( $x / 27 );
		$shore = 1160 + 50 * sin( $x / 260 );

		for ( $y = 0; $y < $height; $y += 2 ) {
			$noise = mt_rand( 0, 27 );
			if ( $y < $ridge ) {
				$light = (int) ( $y / 11 );
				$color = imagecolorallocate( $image, 46 + $light + $noise, 88 + $light + $noise, 126 + $light + $noise );
			} elseif ( $y < $shore ) {
				$light = (int) ( 24 + 24 * sin( $x / 75 + $y / 129 ) );
				$color = imagecolorallocate( $image, 29 + $light + $noise, 49 + $light + $noise, 40 + $light + $noise );
			} else {
				$light = (int) ( 20 + 20 * sin( $y / 12 + $x / 113 ) );
				$color = imagecolorallocate( $image, 28 + $light + $noise, 61 + $light + $noise, 78 + $light + $noise );
			}

			imagefilledrectangle( $image, $x, $y, $x + 1, $y + 1, $color );
		}
	}

	return imagejpeg( $image, $path, 94 );
}

function firepunch_demo_transparent_png( string $path ): bool {
	$image = imagecreatetruecolor( 640, 480 );
	imagealphablending( $image, false );
	imagesavealpha( $image, true );
	imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );

	for ( $radius = 190; $radius > 0; --$radius ) {
		$color = imagecolorallocatealpha( $image, 30 + $radius, 170 - intdiv( $radius, 2 ), 180, intdiv( $radius, 6 ) );
		imagefilledellipse( $image, 320, 240, 2 * $radius, 2 * $radius, $color );
	}

	return imagepng( $image, $path );
}

function firepunch_demo_icon( string $path ): bool {
	// GD può convertire il PNG truecolor. L'originale resta più piccolo delle varianti.
	$image = imagecreatetruecolor( 16, 16 );
	imagefill( $image, 0, 0, imagecolorallocate( $image, 25, 45, 70 ) );
	$gold = imagecolorallocate( $image, 255, 190, 50 );
	imagefilledrectangle( $image, 6, 3, 9, 12, $gold );
	imagefilledrectangle( $image, 3, 6, 12, 9, $gold );

	return imagepng( $image, $path, 9 );
}

function firepunch_demo_animated_gif( string $path ): bool {
	$image = imagecreate( 96, 96 );
	$blue  = imagecolorallocate( $image, 25, 45, 70 );
	$gold  = imagecolorallocate( $image, 255, 190, 50 );
	$frames = array();

	foreach ( array( 27, 69 ) as $x ) {
		imagefilledrectangle( $image, 0, 0, 95, 95, $blue );
		imagefilledellipse( $image, $x, 48, 34, 34, $gold );
		ob_start();
		imagegif( $image );
		$frames[] = ob_get_clean();
	}

	// GD scrive GIF statiche. I due fotogrammi condividono la stessa palette globale.
	$palette_size = 3 * ( 2 << ( ord( $frames[0][10] ) & 7 ) );
	$header_size  = 13 + $palette_size;
	$gif          = 'GIF89a' . substr( $frames[0], 6, $header_size - 6 );
	$gif         .= "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00"; // Ripetizione continua.
	foreach ( $frames as $frame ) {
		$gif .= "\x21\xF9\x04\x04\x32\x00\x00\x00"; // Ritardo di 50 centesimi di secondo.
		$gif .= substr( $frame, $header_size, -1 ); // Immagine senza intestazione e terminatore.
	}

	return file_put_contents( $path, $gif . "\x3B" ) !== false;
}

try {
	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) ) {
		throw new RuntimeException( $uploads['error'] );
	}

	$fixtures = array(
		array( 'paesaggio.jpg', 'Foto JPEG (2400 × 1600)', 'image/jpeg', 'firepunch_demo_photo' ),
		array( 'trasparenza.png', 'PNG con trasparenza', 'image/png', 'firepunch_demo_transparent_png' ),
		array( 'icona.png', 'Icona PNG (16 × 16)', 'image/png', 'firepunch_demo_icon' ),
		array( 'animazione.gif', 'GIF animata', 'image/gif', 'firepunch_demo_animated_gif' ),
	);
	$images = array();

	foreach ( $fixtures as list( $filename, $label, $mime_type, $generate ) ) {
		$path = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], $filename );
		if ( ! $generate( $path ) ) {
			throw new RuntimeException( "Impossibile scrivere $path" );
		}

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime_type,
				'post_title'     => $label,
				'post_status'    => 'inherit',
			),
			$path,
			0,
			true
		);
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}

		update_post_meta( $id, '_wp_attachment_image_alt', $label );
		if ( 'image/jpeg' === $mime_type ) {
			// La soglia standard di 2560 px non scalerebbe la foto da 2400 px.
			$demo_threshold = static fn() => 2000;
			add_filter( 'big_image_size_threshold', $demo_threshold );
			$metadata = wp_generate_attachment_metadata( $id, $path );
			remove_filter( 'big_image_size_threshold', $demo_threshold );
		} else {
			$metadata = wp_generate_attachment_metadata( $id, $path );
		}
		if ( empty( $metadata['file'] ) ) {
			throw new RuntimeException( "Metadati mancanti per $path" );
		}

		wp_update_attachment_metadata( $id, $metadata );
		MB_AVIF_WebP_Optimizer::get_instance()->process_attachment_variants( $id );
		$images[] = $id;
	}

	$mu_plugin = <<<'PHP'
<?php
add_shortcode( 'firepunch_demo', static function () {
	$html = '';
	$images = get_option( 'firepunch_demo_attachments', array() );
	foreach ( $images as $id ) {
		$title = get_the_title( $id );
		$html .= '<section><h2>' . esc_html( $title ) . '</h2>';
		foreach ( array( 'thumbnail', 'medium', 'large', 'full' ) as $size ) {
			$html .= '<figure><figcaption>' . esc_html( 'firepunch_img() · ' . $size ) . '</figcaption>';
			$html .= firepunch_img( $id, $size, 'eager' ) . '</figure>';
		}
		if ( $id === $images[0] ) {
			$html .= '<figure><figcaption>wp_get_attachment_image() · large</figcaption>';
			$html .= wp_get_attachment_image( $id, 'large', false, array( 'loading' => 'eager' ) ) . '</figure>';
		}
		$html .= '</section>';
	}
	return $html;
} );
PHP;

	if ( false === file_put_contents( WPMU_PLUGIN_DIR . '/firepunch-demo.php', $mu_plugin ) ) {
		throw new RuntimeException( 'Impossibile scrivere il mu-plugin della demo.' );
	}
	update_option( 'firepunch_demo_attachments', $images );

	$page = wp_insert_post(
		array(
			'post_title'   => 'FirePunch demo',
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_content' => '[firepunch_demo]',
		),
		true
	);
	$post = wp_insert_post(
		array(
			'post_title'   => 'FirePunch demo: immagine in evidenza',
			'post_status'  => 'publish',
			'post_content' => 'Il tema visualizza la foto JPEG come immagine in evidenza.',
		),
		true
	);
	foreach ( array( $page, $post ) as $result ) {
		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( $result->get_error_message() );
		}
	}
	if ( ! set_post_thumbnail( $post, $images[0] ) ) {
		throw new RuntimeException( 'Impossibile impostare l’immagine in evidenza.' );
	}

	printf( "Pagina demo: %s\nPost con immagine in evidenza: %s\n", get_permalink( $page ), get_permalink( $post ) );
} catch ( RuntimeException $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
