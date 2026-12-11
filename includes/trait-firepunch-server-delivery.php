<?php
/**
 * Optional, verified negotiation for public JPEG and PNG upload URLs.
 *
 * @package FirePunch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait FirePunch_Server_Delivery {

	private function server_formats( $accept, $original = '', $bytes = array() ) {
		$weights = array_fill_keys( array( 'image/avif', 'image/webp', $original, 'image/*', '*/*' ), null );
		foreach ( explode( ',', $accept ) as $item ) {
			$parts = array_map( 'trim', explode( ';', strtolower( $item ) ) );
			$mime  = array_shift( $parts );
			if ( '' === $mime || ! array_key_exists( $mime, $weights ) ) {
				continue;
			}
			$weight = 1.0;
			foreach ( $parts as $parameter ) {
				if ( preg_match( '/^q\s*=\s*(.*)$/D', $parameter, $match ) ) {
					$quality = preg_match( '/^(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/D', $match[1] ) ? (float) $match[1] : 0.0;
					$weight  = min( $weight, $quality );
				}
			}
			// A duplicate range must not override an explicit rejection.
			$weights[ $mime ] = null === $weights[ $mime ] ? $weight : min( $weight, $weights[ $mime ] );
		}
		$minimum = $weights[ $original ] ?? $weights['image/*'] ?? $weights['*/*'] ?? 0;
		$formats = array( 'avif' => $weights['image/avif'], 'webp' => $weights['image/webp'] );
		uksort(
			$formats,
			static fn( $a, $b ) => ( (float) $formats[ $b ] <=> (float) $formats[ $a ] )
				?: ( ( ( $bytes[ $a ] ?? 0 ) ?: PHP_INT_MAX ) <=> ( ( $bytes[ $b ] ?? 0 ) ?: PHP_INT_MAX ) )
		);
		return array_keys( array_filter( $formats, static fn( $weight ) => $weight > 0 && $weight >= $minimum ) );
	}

	private function server_enabled() {
		return ! empty( get_option( self::SERVER_OPTION )['mode'] );
	}

	/**
	 * Use an indexed postmeta key to resolve resized filenames as well as full sizes.
	 * The index is only a lookup hint. The attachment's current plan and state
	 * decide whether this URL has a variant.
	 */
	private function sync_server_index( $id, $files ) {
		if ( ! $this->server_enabled() ) {
			return;
		}

		$keys = array();
		foreach ( $files as $file => $entry ) {
			if ( ! empty( $entry['digest'] ) && ( ! empty( $entry['avif'] ) || ! empty( $entry['webp'] ) )
				&& preg_match( '/\.(?:jpe?g|png)$/iD', $file )
			) {
				$keys[] = self::SERVER_INDEX . hash( 'sha256', $file );
			}
		}

		$existing = array_filter( (array) get_post_custom_keys( $id ), static fn( $key ) => str_starts_with( $key, self::SERVER_INDEX ) );
		foreach ( array_diff( $keys, $existing ) as $key ) {
			add_post_meta( $id, $key, '1', true );
		}
		foreach ( array_diff( $existing, $keys ) as $key ) {
			delete_post_meta( $id, $key );
		}
	}

	private function server_entry( $file, $uploads ) {
		$name = wp_basename( $file );
		if ( preg_match( '/^' . self::PROBE_NAME . '$/D', $name ) ) {
			$probe = get_transient( $name );
			return is_array( $probe ) ? $probe : array();
		}
		if ( ! $this->server_enabled() || ! is_file( $uploads['basedir'] . '/' . self::SERVER_MARKER ) ) {
			return array();
		}

		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'fields'         => 'ids',
				'posts_per_page' => 2,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The key is a hash of the exact relative upload path.
				'meta_key'       => self::SERVER_INDEX . hash( 'sha256', $file ),
			)
		);
		if ( 1 !== count( $ids ) ) {
			return array();
		}
		$id       = $ids[0];
		$state    = $this->get_state( $id );
		$entry    = $state['files'][ $file ] ?? array();
		$entry['owned'] = $state['owned'][ $file ] ?? array();
		$metadata = wp_get_attachment_metadata( $id, true );
		if ( empty( $entry['digest'] ) || empty( $metadata['file'] ) || ! $this->is_convertible_attachment( $id ) || $this->is_animated_attachment( $id ) ) {
			return array();
		}
		return in_array( $file, $this->selected_source_files( $id, $metadata ), true ) ? $entry : array();
	}

	private function server_image_path( $uri, $uploads ) {
		$base = trailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
		$path = rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		if ( '/' === $base || ! str_starts_with( $path, $base ) || str_contains( $path, '\\' ) || preg_match( '/[[:cntrl:]]/', $path ) ) {
			return null;
		}
		$file = substr( $path, strlen( $base ) );
		if ( ! preg_match( '#^(?:[0-9]{4}/[0-9]{2}/)?[^./][^/]*\.(?:jpe?g|png)$#iD', $file ) ) {
			return null;
		}
		return $file;
	}

	private function server_covers_urls( $src, $candidates ) {
		$uploads = wp_get_upload_dir();
		$origin  = wp_parse_url( $uploads['baseurl'] );
		if ( ! $this->uploads_use_site_host( $uploads['baseurl'] ) ) {
			return false;
		}
		foreach ( array_merge( array( $src ), array_column( $candidates, 'url' ) ) as $url ) {
			$parts = wp_parse_url( $url );
			if ( ! $parts || isset( $parts['user'] ) || isset( $parts['pass'] )
				|| ( isset( $parts['host'] ) && ( $parts['host'] !== ( $origin['host'] ?? '' ) || ( $parts['port'] ?? null ) !== ( $origin['port'] ?? null ) ) )
				|| null === $this->server_image_path( $url, $uploads )
			) {
				return false;
			}
		}
		return true;
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handles used to stream images.
	public function serve_negotiated_image() {
		// Only the internal Apache rewrite or the FastCGI configuration may set this.
		if ( '1' !== sanitize_text_field( wp_unslash( $_SERVER['FIREPUNCH_MEDIA'] ?? $_SERVER['REDIRECT_FIREPUNCH_MEDIA'] ?? '' ) ) ) {
			return;
		}
		$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			header( 'Allow: GET, HEAD' );
			status_header( 405 );
			exit;
		}

		$uploads = wp_get_upload_dir();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the decoded path against public uploads and reject traversal below.
		$file = $this->server_image_path( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), $uploads );
		$path = trailingslashit( $uploads['basedir'] ) . $file;
		$mime = $file && $this->source_stamp( $path ) ? wp_get_image_mime( $path ) : false;
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) ) {
			status_header( 404 );
			exit;
		}

		$source = $this->open_server_file( $path );
		if ( ! $source ) {
			status_header( 404 );
			exit;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the parsed q-values and fixed MIME tokens are used.
		$accept  = wp_unslash( $_SERVER['HTTP_ACCEPT'] ?? '' );
		$formats = $this->server_formats( $accept, $mime );
		if ( $formats ) {
			$entry = $this->server_entry( $file, $uploads );
			if ( ! empty( $entry['digest'] ) && $entry['stamp'] === $this->source_stamp( $path ) ) {
				foreach ( $this->server_formats( $accept, $mime, $entry ) as $format ) {
					$variant = $this->variant_location( $path, $format, $entry['owned'][ $format ] ?? array() );
					if ( ! $variant || empty( $entry['variant_digests'][ $format ] ) || ! $this->has_fresh_variant( $path, $variant ) ) {
						continue;
					}
					$candidate = $this->open_server_file( $variant );
					if ( ! $candidate ) {
						continue;
					}
					if ( $entry['variant_digests'][ $format ] !== $this->stream_digest( $candidate ) ) {
						fclose( $candidate );
						continue;
					}
					// The source only needs hashing when a verified variant can be served.
					if ( $entry['digest'] !== $this->stream_digest( $source ) ) {
						fclose( $candidate );
						break;
					}
					fclose( $source );
					$source = $candidate;
					$mime   = 'image/' . $format;
					break;
				}
			}
		}

		status_header( 200 );
		header( 'Content-Type: ' . $mime );
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'Vary: Accept', false );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . fstat( $source )['size'] );
		if ( 'HEAD' !== $method ) {
			fpassthru( $source );
		}
		fclose( $source );
		exit;
	}

	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fclose

	private function open_server_file( $path ) {
		// A replacement can unlink this file after our stat checks.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Stream a validated local file; do not load a full image into memory.
		return @fopen( $path, 'rb' );
	}

	private function stream_digest( $handle ) {
		$hash = hash_init( 'sha256' );
		hash_update_stream( $hash, $handle );
		rewind( $handle );
		return hash_final( $hash );
	}

	/**
	 * Use paths from WordPress, restricted to unambiguous public server paths.
	 */
	private function server_locations() {
		$uploads = wp_get_upload_dir();
		$base    = untrailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
		$index   = (string) wp_parse_url( site_url( '/index.php' ), PHP_URL_PATH );
		if ( is_multisite() || $uploads['error'] || ! $this->is_inside_uploads( $uploads['basedir'] . '/.firepunch' )
			|| ! preg_match( '#^/[a-zA-Z0-9_/-]+$#D', $base ) || str_contains( $base, '//' )
			|| ! preg_match( '#^/(?:[a-zA-Z0-9_-]+/)*index\.php$#D', $index )
			|| wp_parse_url( $uploads['baseurl'], PHP_URL_HOST ) !== wp_parse_url( site_url(), PHP_URL_HOST )
		) {
			return new WP_Error( 'firepunch_server_paths', __( 'Server delivery requires a single WordPress site with public uploads on the WordPress host and a standard URL path.', 'firepunch-images-for-acf' ) );
		}

		return array( 'dir' => untrailingslashit( $uploads['basedir'] ), 'base' => $base, 'index' => $index );
	}

	private function apache_server_rules( $locations ) {
		$base   = $locations['base'];
		$marker = self::SERVER_MARKER;
		return implode(
			"\n",
			array(
				'<IfModule mod_rewrite.c>',
				'RewriteEngine On',
				'RewriteCond %{REQUEST_FILENAME} -f',
				'RewriteCond %{REQUEST_FILENAME} !-l',
				'RewriteCond $1 ^$ [OR]',
				'RewriteCond "%{DOCUMENT_ROOT}' . $base . '/$1/.htaccess" !-f',
				'RewriteCond $1 ^$ [OR]',
				'RewriteCond "%{DOCUMENT_ROOT}' . $base . '/$1/$2/.htaccess" !-f',
				'RewriteCond "%{DOCUMENT_ROOT}' . $base . '/' . $marker . '" -f',
				'RewriteRule ^(?:([0-9]{4})/([0-9]{2})/)?[^./][^/]*\.(?:jpe?g|png)$ - [E=FIREPUNCH_MEDIA:1,NC]',
				'RewriteCond %{ENV:FIREPUNCH_MEDIA} =1',
				'RewriteRule ^ ' . $locations['index'] . ' [L]',
				'</IfModule>',
			)
		);
	}

	private function nginx_server_snippet( $locations ) {
		$base = $locations['base'];
		return implode(
			"\n",
			array(
				'set $firepunch_static $uri;',
				'if (-f $document_root' . $base . '/' . self::SERVER_MARKER . ') { set $firepunch_static $uri/.firepunch; }',
				'',
				'# Merge this location with any existing public image location and retain its access controls.',
				'location ~* "^' . $base . '/(?:[0-9]{4}/[0-9]{2}/)?[^./][^/]*\.(?:jpe?g|png)$" {',
				'    if (!-f $request_filename) { return 404; }',
				'    try_files $firepunch_static @firepunch_images;',
				'}',
				'',
				'location @firepunch_images {',
				'    include fastcgi_params;',
				'    fastcgi_param SCRIPT_FILENAME $document_root' . $locations['index'] . ';',
				'    fastcgi_param FIREPUNCH_MEDIA 1;',
				'    fastcgi_pass unix:/run/php/php-fpm.sock;',
				'    fastcgi_intercept_errors on;',
				'    error_page 404 502 503 504 = @firepunch_original;',
				'}',
				'',
				'location @firepunch_original {',
				'    add_header Vary Accept always;',
				'    add_header Cache-Control "private, no-store, max-age=0" always;',
				'    try_files $uri =404;',
				'}',
			)
		);
	}

	/**
	 * Atomically update our block, preserving all other bytes. Shared uploads can
	 * have their own permissions and rules, so an unreadable or ambiguous file
	 * is left alone and prevents activation.
	 */
	private function manage_apache_rules( $dir, $rules = '' ) {
		$path = $dir . '/.htaccess';
		if ( is_link( $path ) || ( file_exists( $path ) && ( ! is_file( $path ) || ! is_readable( $path ) ) ) ) {
			return false;
		}
		$before = is_file( $path ) ? file_get_contents( $path ) : '';
		if ( false === $before ) {
			return false;
		}
		$begin = preg_quote( self::APACHE_BEGIN, '~' );
		$end   = preg_quote( self::APACHE_END, '~' );
		$separator = "# FirePunch inserted the preceding line break.\n";
		$count = preg_match_all( "~^(?:$begin|$end)\r?$~m", $before );

		if ( 0 === $count ) {
			$needs_line_break = '' !== $before && ! str_ends_with( $before, "\n" );
			$after = $before;
			if ( $rules ) {
				$after .= ( $needs_line_break ? "\n" : '' ) . self::APACHE_BEGIN . "\n"
					. ( $needs_line_break ? $separator : '' ) . $rules . "\n" . self::APACHE_END . "\n";
			}
		} elseif ( 2 === $count && preg_match( "~^$begin\r?\n.*?^$end(?:\r?\n|\z)~ms", $before, $match, PREG_OFFSET_CAPTURE ) ) {
			list( $old, $offset ) = $match[0];
			$needs_line_break = $offset > 0 && str_starts_with( $old, self::APACHE_BEGIN . "\n" . $separator );
			$block = $rules ? self::APACHE_BEGIN . "\n" . ( $needs_line_break ? $separator : '' ) . $rules . "\n" . self::APACHE_END . "\n" : '';
			$after = substr_replace( $before, $block, $offset, strlen( $old ) );
			if ( ! $rules && $needs_line_break && $offset + strlen( $old ) === strlen( $before ) ) {
				$after = substr( $after, 0, -1 );
			}
		} else {
			return false;
		}
		if ( $before === $after ) {
			return true;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$temp = wp_tempnam( '.htaccess-firepunch-' . wp_generate_uuid4(), $dir );
		if ( ! $temp ) {
			return false;
		}
		try {
			$mode = is_file( $path ) ? fileperms( $path ) & 0777 : 0644;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve permissions on an atomic configuration replacement.
			if ( file_put_contents( $temp, $after, LOCK_EX ) !== strlen( $after ) || ! chmod( $temp, $mode )
				|| ( is_file( $path ) ? file_get_contents( $path ) : '' ) !== $before
			) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Publish complete rules atomically in the same directory.
			return @rename( $temp, $path );
		} finally {
			if ( is_file( $temp ) ) {
				wp_delete_file( $temp );
			}
		}
	}

	private function stop_server_delivery( $message = '' ) {
		$previous = get_option( self::SERVER_OPTION, array() );
		$dir      = $previous['managed_dir'] ?? '';
		$base     = $previous['dir'] ?? wp_get_upload_dir()['basedir'];
		$marker   = trailingslashit( $base ) . self::SERVER_MARKER;
		if ( is_file( $marker ) && ! is_link( $base ) ) {
			wp_delete_file( $marker );
		}
		if ( is_file( $marker ) ) {
			$message .= ' ' . __( 'Remove the .firepunch-server file in uploads to restore direct static delivery.', 'firepunch-images-for-acf' );
		}

		if ( $dir && ! is_link( $dir ) && $this->manage_apache_rules( $dir ) ) {
			$dir = '';
		}
		if ( $dir ) {
			$message .= ' ' . __( 'The FirePunch block in uploads/.htaccess could not be removed. Remove that block manually.', 'firepunch-images-for-acf' );
		}
		update_option( self::SERVER_OPTION, array( 'mode' => '', 'error' => trim( $message ), 'managed_dir' => $dir, 'dir' => $base ), false );
		return ! $dir && ! is_file( $marker );
	}

	public function request_server_delivery() {
		$this->verify_admin_post( 'firepunch_server_delivery' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_admin_post() checks this action’s nonce above.
		$mode = isset( $_POST['firepunch_mode'] ) && is_string( $_POST['firepunch_mode'] ) ? sanitize_key( wp_unslash( $_POST['firepunch_mode'] ) ) : '';
		if ( ! in_array( $mode, array( 'off', 'apache', 'nginx' ), true ) ) {
			wp_die( esc_html__( 'Select a server mode.', 'firepunch-images-for-acf' ), '', array( 'response' => 400 ) );
		}
		$this->configure_server_delivery( $mode );
		wp_safe_redirect( $this->settings_page_url( 'server' ) );
		exit;
	}

	private function configure_server_delivery( $mode ) {
		$lock = $this->acquire_lock( 'server' );
		if ( false === $lock ) {
			wp_die( esc_html__( 'The uploads directory is unavailable.', 'firepunch-images-for-acf' ) );
		}
		try {
			if ( ! $this->stop_server_delivery() || 'off' === $mode ) {
				return false;
			}
			$locations = $this->server_locations();
			if ( is_wp_error( $locations ) ) {
				$this->stop_server_delivery( $locations->get_error_message() );
				return false;
			}
			$dir = $locations['dir'];
			$managed_dir = 'apache' === $mode ? $dir : '';
			// Persist ownership before touching files. Ordinary requests stay on the
			// original while verification exercises the live marker and HTTP route.
			update_option( self::SERVER_OPTION, array( 'mode' => '', 'managed_dir' => $managed_dir, 'dir' => $dir ), false );
			if ( 'apache' === $mode ) {
				if ( ! $this->manage_apache_rules( $dir, $this->apache_server_rules( $locations ) ) ) {
					$this->stop_server_delivery( __( 'Could not install the FirePunch block in uploads/.htaccess.', 'firepunch-images-for-acf' ) );
					return false;
				}
			}

			$marker = $dir . '/' . self::SERVER_MARKER;
			if ( is_link( $marker ) || false === file_put_contents( $marker, '', LOCK_EX ) ) {
				$this->stop_server_delivery( __( 'Could not write the server delivery flag in uploads.', 'firepunch-images-for-acf' ) );
				return false;
			}
			$verified = $this->with_http_fixture( array( $this, 'verify_server_delivery' ) );
			if ( is_wp_error( $verified ) ) {
				$this->stop_server_delivery( $verified->get_error_message() );
				return false;
			}
			if ( ! update_option( self::SERVER_OPTION, array( 'mode' => $mode, 'managed_dir' => $managed_dir, 'dir' => $dir ), false ) ) {
				$this->stop_server_delivery( __( 'Could not save the verified server mode.', 'firepunch-images-for-acf' ) );
				return false;
			}
			$this->restart_library_scan();
			return true;
		} finally {
			$this->release_lock( $lock );
		}
	}

	private function verify_server_delivery( $path, $url ) {
		$name     = wp_basename( $path );
		$deadline = microtime( true ) + 18;
		$entry    = array( 'stamp' => $this->source_stamp( $path ), 'digest' => hash_file( 'sha256', $path ) );
		$formats  = array();
		try {
			foreach ( array( 'avif', 'webp' ) as $format ) {
				$mime = 'image/' . $format;
				if ( ! wp_image_editor_supports( array( 'mime_type' => $mime ) ) ) {
					continue;
				}
				$variant = $path . '.' . $format;
				$encoded = $this->encode_variant( $path, $variant, $format, $this->get_variant_quality( $mime, $path ), filesize( $path ) );
				if ( ! is_int( $encoded ) || $encoded <= 0 ) {
					return new WP_Error( 'firepunch_server_encode', sprintf( /* translators: %s: image format. */ __( 'The %s fixture could not be encoded.', 'firepunch-images-for-acf' ), strtoupper( $format ) ) );
				}
				$direct = $this->fetch_image_response( $url . '.' . $format, $mime );
				if ( is_wp_error( $direct ) ) {
					return $direct;
				}
				if ( 200 !== $direct['status'] || $mime !== strtolower( $direct['type'] ) || hash_file( 'sha256', $variant ) !== $direct['digest'] ) {
					return new WP_Error( 'firepunch_server_direct', sprintf( /* translators: %s: image format. */ __( 'The direct %s URL returned the wrong status, MIME type or bytes.', 'firepunch-images-for-acf' ), strtoupper( $format ) ) );
				}
				$entry[ $format ] = $encoded;
				$entry['owned'][ $format ] = array( 'token' => '', 'digest' => $direct['digest'] );
				$entry['variant_digests'][ $format ] = $direct['digest'];
				$formats[]        = $format;
			}
			if ( ! $formats ) {
				return new WP_Error( 'firepunch_server_support', __( 'No supported encoder is available for the test.', 'firepunch-images-for-acf' ) );
			}

			set_transient( $name, $entry, MINUTE_IN_SECONDS );
			$check = function ( $accept, $expected, $case ) use ( $url, $path, $deadline ) {
				if ( microtime( true ) >= $deadline ) {
					return new WP_Error( 'firepunch_server_timeout', __( 'The server delivery checks exceeded the time limit.', 'firepunch-images-for-acf' ) );
				}
				$http = $this->fetch_image_response( $url, $accept );
				if ( is_wp_error( $http ) ) {
					return $http;
				}
				$file = 'png' === $expected ? $path : $path . '.' . $expected;
				if ( 200 !== $http['status'] || 'image/' . $expected !== strtolower( $http['type'] ) || hash_file( 'sha256', $file ) !== $http['digest'] ) {
					return new WP_Error( 'firepunch_server_bytes', sprintf( /* translators: %s: name of the HTTP check. */ __( 'The %s check returned the wrong status, MIME type or image bytes.', 'firepunch-images-for-acf' ), $case ) );
				}
				$headers = $http['headers'];
				$vary    = array_map( 'trim', explode( ',', strtolower( $headers['vary'] ?? '' ) ) );
				$cache   = array_map( 'trim', explode( ',', strtolower( $headers['cache-control'] ?? '' ) ) );
				if ( ! in_array( 'accept', $vary, true ) || ! in_array( 'no-store', $cache, true )
					|| ! empty( $headers['age'] ) || preg_match( '/\bhit\b/i', ( $headers['x-cache'] ?? '' ) . ' ' . ( $headers['cf-cache-status'] ?? '' ) )
				) {
					return new WP_Error( 'firepunch_server_cache', sprintf( /* translators: %s: name of the HTTP check. */ __( 'The %s check requires Vary: Accept and uncached delivery with Cache-Control: no-store.', 'firepunch-images-for-acf' ), $case ) );
				}
				return true;
			};

			$modern = 'image/avif,image/webp,image/png';
			$smallest = $this->server_formats( $modern, 'image/png', $entry )[0];
			$checks = array(
				array( 'image/png', 'png', __( 'original fallback', 'firepunch-images-for-acf' ) ),
				array( $modern, $smallest, __( 'modern format', 'firepunch-images-for-acf' ) ),
				array( 'image/avif;q=0,image/webp;q=0,image/*', 'png', __( 'zero quality', 'firepunch-images-for-acf' ) ),
			);
			foreach ( $formats as $format ) {
				$other    = 'avif' === $format ? 'webp' : 'avif';
				$checks[] = array( "image/$other;q=0,image/$format;q=0.9", $format, strtoupper( $format ) );
			}
			$checks[] = array( $modern, $smallest, __( 'repeated modern format', 'firepunch-images-for-acf' ) );
			foreach ( $checks as $test ) {
				$result = $check( ...$test );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}

			set_transient( $name, array(), MINUTE_IN_SECONDS );
			$result = $check( $modern, 'png', __( 'excluded image size', 'firepunch-images-for-acf' ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			set_transient( $name, $entry, MINUTE_IN_SECONDS );
			$last = end( $formats );
			wp_delete_file( $path . '.' . $last );
			$result = $check( 'image/' . $last, 'png', __( 'missing variant', 'firepunch-images-for-acf' ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 1 === count( $formats ) ) {
				$encoded = $this->encode_variant( $path, $path . '.' . $last, $last, $this->get_variant_quality( 'image/' . $last, $path ), filesize( $path ) );
				if ( ! is_int( $encoded ) || $encoded <= 0 ) {
					return new WP_Error( 'firepunch_server_encode', __( 'Could not restore a variant for the freshness test.', 'firepunch-images-for-acf' ) );
				}
				$entry['variant_digests'][ $last ] = hash_file( 'sha256', $path . '.' . $last );
			}
			if ( ! $this->write_http_fixture( $path, "\xc1\x49\x72" ) ) {
				return new WP_Error( 'firepunch_server_fixture', __( 'Could not replace the freshness test image.', 'firepunch-images-for-acf' ) );
			}
			// Simulate a replacement whose filesystem stamp cannot distinguish it.
			$entry['stamp'] = $this->source_stamp( $path );
			set_transient( $name, $entry, MINUTE_IN_SECONDS );
			return $check( $modern, 'png', __( 'same-URL replacement', 'firepunch-images-for-acf' ) );
		} finally {
			delete_transient( $name );
		}
	}

	private function render_server_delivery() {
		$state     = get_option( self::SERVER_OPTION, array() );
		$locations = $this->server_locations();
		?>
		<div class="card" style="max-width: 1080px;">
			<h2><?php esc_html_e( 'Server delivery', 'firepunch-images-for-acf' ); ?></h2>
			<p><?php
				echo esc_html( empty( $state['mode'] )
					? __( 'Disabled', 'firepunch-images-for-acf' )
					: sprintf( /* translators: %s: web server type. */ __( 'Enabled and verified for %s.', 'firepunch-images-for-acf' ), $state['mode'] ) );
			?></p>
			<?php if ( ! empty( $state['error'] ) ) : ?>
				<p><?php echo esc_html( $state['error'] ); ?></p>
			<?php endif; ?>
			<?php if ( is_wp_error( $locations ) ) : ?>
				<p><?php echo esc_html( $locations->get_error_message() ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Serve WebP or AVIF at public JPEG and PNG URLs. Activation requires a passing HTTP check. Verified responses bypass shared caches.', 'firepunch-images-for-acf' ); ?></p>
				<details>
					<summary><?php esc_html_e( 'nginx configuration', 'firepunch-images-for-acf' ); ?></summary>
					<p><?php esc_html_e( 'Adapt the PHP-FPM address. Apply the image location only to public uploads and carry over any existing access restrictions. Check with nginx -t, reload nginx, then select nginx below.', 'firepunch-images-for-acf' ); ?></p>
					<pre style="overflow:auto;"><code><?php echo esc_html( $this->nginx_server_snippet( $locations ) ); ?></code></pre>
				</details>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="firepunch_server_delivery">
				<?php wp_nonce_field( 'firepunch_server_delivery' ); ?>
				<p><label for="firepunch-mode"><?php esc_html_e( 'Server mode', 'firepunch-images-for-acf' ); ?></label>
					<select id="firepunch-mode" name="firepunch_mode">
						<option value="off"><?php esc_html_e( 'Disabled', 'firepunch-images-for-acf' ); ?></option>
						<option value="apache" <?php selected( 'apache', $state['mode'] ?? '' ); ?>>Apache / LiteSpeed</option>
						<option value="nginx" <?php selected( 'nginx', $state['mode'] ?? '' ); ?>>nginx</option>
					</select>
				</p>
				<?php submit_button( __( 'Verify and apply', 'firepunch-images-for-acf' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}
}
