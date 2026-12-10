<?php
/** WP-CLI commands for the staging smoke test. */

list( $operation, $token, $expected_version, $site_url ) = $args;
if ( ! preg_match( '/^firepunch-smoke-[0-9a-f]{24}$/D', $token ) || untrailingslashit( home_url() ) !== untrailingslashit( $site_url ) ) {
	WP_CLI::error( 'The smoke test token or staging home URL did not match.' );
}

const FIREPUNCH_SMOKE_META = '_firepunch_staging_smoke';
const FIREPUNCH_SMOKE_THEME = 'twentytwentyfive';

$preview_file = WPMU_PLUGIN_DIR . '/' . $token . '.php';

function firepunch_smoke_preview_url( $page, $token ) {
	return add_query_arg( 'firepunch_smoke_theme', $token, get_permalink( $page ) );
}

function firepunch_smoke_ids( $type, $token ) {
	return get_posts(
		array(
			'post_type'      => $type,
			'post_status'    => array( 'inherit', 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => FIREPUNCH_SMOKE_META,
			'meta_value'     => $token,
		)
	);
}

if ( 'cleanup' === $operation ) {
	$failed = array();
	foreach ( array( $preview_file, $preview_file . '.tmp' ) as $file ) {
		if ( is_file( $file ) && ! unlink( $file ) ) {
			$failed[] = basename( $file );
		}
	}
	if ( is_file( __DIR__ . '/created-mu-directory' ) && 2 === count( scandir( WPMU_PLUGIN_DIR ) ?: array() ) ) {
		if ( ! rmdir( WPMU_PLUGIN_DIR ) ) {
			$failed[] = 'empty mu-plugins directory';
		}
	}
	foreach ( array( 'page', 'attachment' ) as $type ) {
		foreach ( firepunch_smoke_ids( $type, $token ) as $id ) {
			if ( wp_delete_post( $id, true ) ) {
				WP_CLI::log( "Removed test $type $id." );
			} else {
				$failed[] = $id;
			}
		}
	}
	if ( $failed ) {
		WP_CLI::error( 'Could not remove test data: ' . implode( ', ', $failed ) );
	}
	return;
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
$plugin  = 'firepunch-images-for-acf/firepunch-images-for-acf.php';
$version = is_plugin_active( $plugin ) ? get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin, false, false )['Version'] : '';
if ( $expected_version !== $version ) {
	WP_CLI::error( "Expected FirePunch $expected_version active; found '" . ( $version ?: 'inactive' ) . "'." );
}

if ( 'create' === $operation ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	$blocks = array();
	foreach ( array( 'photo.jpg' => 'JPEG', 'transparent.png' => 'PNG' ) as $file => $label ) {
		$title = "$token $label";
		$id    = media_handle_sideload(
			array( 'name' => "$token-$file", 'tmp_name' => __DIR__ . '/' . $file ),
			0,
			$title,
			array( 'meta_input' => array( FIREPUNCH_SMOKE_META => $token ) )
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( "$label import: " . $id->get_error_message() );
		}
		WP_CLI::log( "Imported $label attachment $id for $token." );
		$url   = wp_get_attachment_url( $id );
		$image = sprintf(
			'<figure class="wp-block-image size-full"><img src="%1$s" srcset="%1$s 640w" alt="%2$s" class="wp-image-%3$d" /></figure>',
			esc_url( $url ),
			esc_attr( $title ),
			$id
		);
		$blocks[] = serialize_block(
			array(
				'blockName'    => 'core/image',
				'attrs'        => array( 'id' => $id, 'sizeSlug' => 'full', 'linkDestination' => 'none' ),
				'innerContent' => array( $image ),
			)
		);
	}
	$page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => $token,
			'post_title'   => $token,
			'post_content' => implode( "\n\n", $blocks ),
			'meta_input'   => array( FIREPUNCH_SMOKE_META => $token ),
		),
		true
	);
	if ( is_wp_error( $page ) ) {
		WP_CLI::error( $page->get_error_message() );
	}
	WP_CLI::log( "Created Gutenberg test page $page for $token." );
	return;
}

if ( 'preview' === $operation ) {
	$pages = firepunch_smoke_ids( 'page', $token );
	$theme = wp_get_theme( FIREPUNCH_SMOKE_THEME );
	if ( 1 !== count( $pages ) || ! $theme->is_block_theme() ) {
		WP_CLI::error( 'The block theme or the single test page is missing.' );
	}
	$template = $theme->get_stylesheet_directory() . '/templates/page.html';
	if ( ! is_readable( $template ) || ! has_block( 'core/post-content', file_get_contents( $template ) ) ) {
		WP_CLI::error( 'The alternate page template has no Post Content block.' );
	}
	$page = $pages[0];
	if ( ! has_block( 'core/image', get_post_field( 'post_content', $page, 'raw' ) ) ) {
		WP_CLI::error( 'The test page did not save its Gutenberg image blocks.' );
	}
	if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
		if ( ! wp_mkdir_p( WPMU_PLUGIN_DIR ) || ! touch( __DIR__ . '/created-mu-directory' ) ) {
			WP_CLI::error( 'Could not prepare the staging mu-plugins directory.' );
		}
	}
	$parts = wp_parse_url( firepunch_smoke_preview_url( $page, $token ) );
	$config = array(
		'request' => ( $parts['path'] ?? '/' ) . '?' . $parts['query'],
		'theme'   => FIREPUNCH_SMOKE_THEME,
		'page'    => $page,
	);
	$code = <<<'PHP'
<?php
( static function ( $config ) {
	if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || $config['request'] !== ( $_SERVER['REQUEST_URI'] ?? '' ) ) {
		return;
	}
	$theme = static function () use ( $config ) { return $config['theme']; };
	add_filter( 'pre_option_template', $theme );
	add_filter( 'pre_option_stylesheet', $theme );
	add_filter( 'render_block_core/post-content', static function ( $content ) use ( $config ) {
		if ( is_page( $config['page'] ) && get_stylesheet() === $config['theme'] ) {
			$content = '<span hidden data-firepunch-post-content="' . esc_attr( $config['theme'] ) . '"></span>' . $content;
		}
		return $content;
	} );
} )(
PHP;
	$temporary = $preview_file . '.tmp';
	if ( file_exists( $preview_file ) || false === file_put_contents( $temporary, $code . var_export( $config, true ) . ' );' )
		|| ! chmod( $temporary, 0644 ) || ! rename( $temporary, $preview_file ) ) {
		WP_CLI::error( 'Could not install the temporary theme preview.' );
	}
	WP_CLI::log( 'Twenty Twenty-Five templates/page.html contains Post Content. Preview limited to the staging test page.' );
	return;
}

if ( 'status' !== $operation ) {
	WP_CLI::error( 'Unknown staging smoke test operation.' );
}

$ids   = firepunch_smoke_ids( 'attachment', $token );
$pages = firepunch_smoke_ids( 'page', $token );
if ( 2 !== count( $ids ) || 1 !== count( $pages ) ) {
	WP_CLI::error( 'Expected exactly two test attachments and one test page.' );
}

$pending = false;
$images  = array();
foreach ( $ids as $id ) {
	$meta   = wp_get_attachment_metadata( $id );
	$state  = get_post_meta( $id, '_firepunch', true );
	$status = $state['status'] ?? 'missing';
	if ( in_array( $status, array( 'queued', 'processing' ), true ) ) {
		fwrite( STDERR, "Attachment $id: $status\n" );
		$pending = true;
		continue;
	}
	$full = $state['files'][ $meta['file'] ?? '' ] ?? array();
	if ( 'done' !== $status || empty( $full['avif'] ) || empty( $full['webp'] ) ) {
		WP_CLI::error( "Attachment $id ($status) has no complete AVIF/WebP pair. " . ( $state['error'] ?? '' ) );
	}
	$variants = array();
	$uploads  = trailingslashit( wp_get_upload_dir()['baseurl'] );
	foreach ( array( 'avif', 'webp' ) as $format ) {
		$record = $state['owned'][ $meta['file'] ][ $format ] ?? array();
		$owner  = $record['token'] ?? null;
		if ( ! isset( $record['digest'] ) || ( '' !== $owner && ! wp_is_uuid( $owner ?? '', 4 ) ) ) {
			WP_CLI::error( "Attachment $id is missing the publication record for $format." );
		}
		$directory = dirname( $meta['file'] );
		$basename  = '' === $owner ? wp_basename( $meta['file'] ) . '.' . $format : 'firepunch-' . $owner . '.' . $format;
		$file      = '.' === $directory ? $basename : trailingslashit( $directory ) . $basename;
		$variants[ 'image/' . $format ] = array(
			'url'    => $uploads . implode( '/', array_map( 'rawurlencode', explode( '/', $file ) ) ),
			'sha256' => $record['digest'],
		);
	}
	$images[] = array(
		'id'       => $id,
		'alt'      => get_the_title( $id ),
		'url'      => wp_get_attachment_url( $id ),
		'mime'     => get_post_mime_type( $id ),
		'sha256'   => hash_file( 'sha256', get_attached_file( $id ) ),
		'variants' => $variants,
	);
}
if ( $pending ) {
	WP_CLI::halt( 75 );
}

echo wp_json_encode(
	array(
		'page'          => is_file( $preview_file ) ? firepunch_smoke_preview_url( $pages[0], $token ) : get_permalink( $pages[0] ),
		'preview_theme' => is_file( $preview_file ) ? FIREPUNCH_SMOKE_THEME : '',
		'server'        => ! empty( get_option( 'firepunch_server_delivery' )['mode'] ),
		'images'        => $images,
	)
);
