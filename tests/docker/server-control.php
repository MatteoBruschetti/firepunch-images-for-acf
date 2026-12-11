<?php
/**
 * WP-CLI bridge for the Compose lab. Use the actual upload path with Docker's
 * internal DNS because the admin site's host port is outside the containers.
 */
$host = $args[0];
$url  = 'http://' . $host;
add_filter( 'pre_option_home', static fn() => $url );
add_filter( 'pre_option_siteurl', static fn() => $url );
add_filter(
	'upload_dir',
	static function ( $uploads ) use ( $url ) {
		foreach ( array( 'url', 'baseurl' ) as $key ) {
			$uploads[ $key ] = $url . wp_parse_url( $uploads[ $key ], PHP_URL_PATH );
		}
		return $uploads;
	}
);

$plugin = MB_AVIF_WebP_Optimizer::get_instance();
$mode   = $args[1];
$id     = (int) ( $args[2] ?? 0 );
switch ( $mode ) {
	case 'snippet':
		$locations = ( new ReflectionMethod( $plugin, 'server_locations' ) )->invoke( $plugin );
		echo ( new ReflectionMethod( $plugin, 'nginx_server_snippet' ) )->invoke( $plugin, $locations );
		return;

	case 'rules_hash':
		$path = wp_get_upload_dir()['basedir'] . '/.htaccess';
		echo is_file( $path ) ? hash_file( 'sha256', $path ) : hash( 'sha256', '' );
		return;

	case 'indexed':
		$path  = wp_get_attachment_metadata( $id )['file'];
		$state = get_post_meta( $id, '_firepunch', true );
		$index = get_post_meta( $id, MB_AVIF_WebP_Optimizer::SERVER_INDEX . hash( 'sha256', $path ), true );
		exit( 'done' === ( $state['status'] ?? '' ) && ! empty( $state['files'][ $path ]['variant_digests']['avif'] )
			&& $state['files'][ $path ]['digest'] === hash_file( 'sha256', get_attached_file( $id ) ) && $index ? 0 : 1 );

	case 'path':
		echo wp_parse_url( wp_get_attachment_image_url( $id, $args[3] ), PHP_URL_PATH );
		return;

	case 'smallest':
		$path  = wp_get_attachment_metadata( $id )['file'];
		$entry = get_post_meta( $id, '_firepunch', true )['files'][ $path ];
		echo $entry['webp'] > 0 && $entry['webp'] < $entry['avif'] ? 'webp' : 'avif';
		return;

	case 'digest':
		echo hash_file( 'sha256', get_attached_file( $id ) );
		return;

	case 'remove_webp':
		wp_delete_file( get_attached_file( $id ) . '.webp' );
		return;

	case 'replace':
		$path  = get_attached_file( $id );
		$mtime = filemtime( $path );
		$size  = filesize( $path );
		$image = imagecreatetruecolor( 300, 225 );
		imagefilledrectangle( $image, 0, 0, 299, 224, imagecolorallocate( $image, 14, 105, 208 ) );
		ob_start();
		imagejpeg( $image, null, 90 );
		$jpeg = ob_get_clean();
		if ( strlen( $jpeg ) >= $size || file_put_contents( $path, str_pad( $jpeg, $size, "\0" ) ) !== $size || ! touch( $path, $mtime ) ) {
			exit( 1 );
		}
		return;
}

$result = ( new ReflectionMethod( $plugin, 'configure_server_delivery' ) )->invoke( $plugin, $mode );
$state  = get_option( MB_AVIF_WebP_Optimizer::SERVER_OPTION );
echo wp_json_encode( $state ) . PHP_EOL;
exit( $result || ( 'off' === $mode && empty( $state['error'] ) ) ? 0 : 1 );
