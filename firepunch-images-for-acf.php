<?php
/**
 * Plugin Name: FirePunch | Instant AVIF & WebP images for Advanced Custom Fields developers
 * Description: Automatic and asynchronous AVIF & WebP image optimization for ACF custom themes.
 * Version:     2.5.1
 * Author:      Matteo Bruschetti
 * Author URI:  https://matteobruschetti.it
 * License:     GPLv2 or later
 * Text Domain: firepunch-images-for-acf
 * Requires at least: 6.2
 * Requires PHP: 8.1
 *
 * === System Requirements & Dependencies ===
 * To ensure correct functionality, the server and the theme must meet the following requirements:
 *
 * 1. SERVER & PHP:
 * - PHP version 8.1 or higher (required for native AVIF support in the GD library).
 * - GD Extension (v2.3.0+) or ImageMagick with both AVIF and WebP support enabled in the graphics module.
 *
 * 2. THEME DEVELOPMENT (ACF / Custom Theme):
 * - The theme must retrieve images using the Attachment ID.
 * - If used with ACF (Advanced Custom Fields), use the "Image ID" return format, or "Image Array" and read its 'ID' key.
 * - Template images must be rendered using either the global plugin function `firepunch_img($id)` or the native `wp_get_attachment_image($id)`.
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/trait-firepunch-server-delivery.php';

/**
 * Class MB_AVIF_WebP_Optimizer
 *
 * Handles the conversion queue, frontend HTML rewriting and variant cleanup.
 */
class MB_AVIF_WebP_Optimizer {
	use FirePunch_Server_Delivery;

	const VERSION         = '2.5.1';
	const STATE_META      = '_firepunch';
	const SCAN_OPTION     = 'firepunch_library_scan';
	const SETTINGS_OPTION = 'firepunch_settings';
	const SERVER_OPTION   = 'firepunch_server_delivery';
	const SERVER_MARKER   = '.firepunch-server';
	const SERVER_INDEX    = '_firepunch_url_';
	const APACHE_BEGIN    = '# BEGIN FirePunch Images';
	const APACHE_END      = '# END FirePunch Images';
	const PROBE_NAME      = 'firepunch-http-[0-9a-f-]{36}\.png';
	const WORKER_HOOK     = 'firepunch_process_queue';
	const ASYNC_HOOK      = 'firepunch_wake_queue';
	const LEGACY_JOB      = 'mb_avif_webp_generate_variants';
	const LEGACY_RECOVERY = 'firepunch_recover_stalled_variants';
	const RUN_SECONDS     = 20;
	const MAX_ATTEMPTS    = 3;
	private const MEDIA_HTTP_MAX_BYTES = 8 * MB_IN_BYTES;
	private const MEDIA_VARIANT_FORMATS = array( 'webp' => 'WebP', 'avif' => 'AVIF' );
	private const LIBRARY_COUNTS_REVISION = 'firepunch_library_counts_revision';
	private const DEFAULT_SETTINGS = array(
		'webp'    => 70,
		'avif'    => 70,
		'sizes'   => null,
		'content' => true,
	);

	private const HTTP_TEST_SOURCES = array( 'jpg', 'png' );
	private const HTTP_TEST_FORMATS = array( 'webp', 'avif' );

	private static $instance = null;
	private $missing_variants = array();

	/**
	 * Get the singleton instance.
	 *
	 * @return MB_AVIF_WebP_Optimizer
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Registers hooks.
	 */
	private function __construct() {
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'generate_variants_on_upload' ), 10, 2 );
		add_filter( 'wp_update_attachment_metadata', array( $this, 'handle_metadata_update' ), 10, 2 );
		add_filter( 'wp_get_attachment_image', array( $this, 'filter_attachment_image_html' ), 10, 5 );
		add_filter( 'the_content', array( $this, 'filter_content_images' ), 13 );
		add_filter( 'acf_the_content', array( $this, 'filter_content_images' ), 13 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_content_style' ) );
		add_action( 'added_post_meta', array( $this, 'handle_attachment_file_claim' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'handle_attachment_file_claim' ), 10, 4 );
		add_action( 'delete_attachment', array( $this, 'cleanup_variants_on_delete' ) );
		add_action( 'add_attachment', array( $this, 'invalidate_library_counts_on_save' ) );
		add_action( 'attachment_updated', array( $this, 'invalidate_library_counts_on_save' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'invalidate_library_counts_on_delete' ), 10, 2 );

		add_filter( 'cron_schedules', array( $this, 'cron_intervals' ) );
		add_action( 'init', array( $this, 'ensure_worker_schedule' ) );
		add_action( 'init', array( $this, 'serve_negotiated_image' ), 0 );
		add_action( self::WORKER_HOOK, array( $this, 'process_queue' ) );
		add_action( self::ASYNC_HOOK, array( $this, 'process_queue' ) );
		add_action( 'shutdown', array( $this, 'queue_missing_variants' ) );

		add_action( 'admin_post_firepunch_convert_library', array( $this, 'start_library_conversion' ) );
		add_action( 'wp_ajax_firepunch_start_library_conversion', array( $this, 'start_library_conversion_ajax' ) );
		add_action( 'wp_ajax_firepunch_library_progress', array( $this, 'request_library_progress' ) );
		add_action( 'wp_ajax_firepunch_library_diagnostics', array( $this, 'request_library_diagnostics' ) );
		add_action( 'wp_ajax_firepunch_run_library_batch', array( $this, 'run_library_batch_ajax' ) );
		add_action( 'admin_post_firepunch_http_test', array( $this, 'request_http_test' ) );
		add_action( 'admin_post_firepunch_server_delivery', array( $this, 'request_server_delivery' ) );
		add_filter( 'manage_media_columns', array( $this, 'add_media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_media_column' ), 10, 2 );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_media_variant_script' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_attachment_variant_script' ) );
		add_action( 'wp_ajax_firepunch_media_variants', array( $this, 'request_media_variant_details' ) );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'add_media_variant_details' ), 10, 2 );
		add_action( 'attachment_submitbox_misc_actions', array( $this, 'render_media_variant_details' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_failed_media' ) );

		// Diagnostic page hook
		add_action( 'admin_menu', array( $this, 'add_diagnostic_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'add_option_' . self::SETTINGS_OPTION, array( $this, 'schedule_initial_settings' ), 10, 2 );
		add_action( 'update_option_' . self::SETTINGS_OPTION, array( $this, 'schedule_changed_settings' ), 10, 2 );

		// Quick link to settings on the plugins page
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_plugin_action_links' ) );
	}

	/**
	 * Adds the "Settings" link to the WordPress plugins page.
	 *
	 * @param array $links Array of existing action links.
	 * @return array Updated array of links.
	 */
	public function add_plugin_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( $this->settings_page_url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'firepunch-images-for-acf' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	private function settings_page_url( $tab ) {
		return add_query_arg( 'tab', $tab, admin_url( 'options-general.php?page=firepunch-images-for-acf' ) );
	}

	/**
	 * Queues new uploads and regenerations, including replacements at the same path.
	 */
	public function generate_variants_on_upload( $metadata, $attachment_id ) {
		if ( ! empty( $metadata['file'] ) && $this->is_convertible_attachment( $attachment_id ) ) {
			// A regeneration can overwrite a source at the same path and within
			// the same filesystem timestamp. Re-encode known attachments in that case.
			$state = $this->get_state( $attachment_id );
			$force = ! empty( $state['hash'] ) || ! empty( $state['prior_hash'] );
			$this->enqueue_attachment( $attachment_id, $force, $this->get_source_files( $metadata ) );
		}
		return $metadata;
	}

	/**
	 * Image edits can change the file list without running metadata generation.
	 */
	public function handle_metadata_update( $data, $attachment_id ) {
		if ( ! is_array( $data ) || empty( $data['file'] ) || ! $this->is_convertible_attachment( $attachment_id ) ) {
			return $data;
		}

		$stored = wp_get_attachment_metadata( $attachment_id, true );
		$files  = $this->get_source_files( $data );

		if ( empty( $stored['file'] ) ) {
			return $data;
		}

		if ( $files !== $this->get_source_files( $stored ) ) {
			$this->enqueue_attachment( $attachment_id, false, $files );
		} else {
			$state = $this->get_state( $attachment_id );
			$full  = $state['files'][ $files['full'] ] ?? array();
			if ( isset( $full['stamp'] ) ) {
				$uploads = wp_get_upload_dir();
				$path    = trailingslashit( $uploads['basedir'] ) . $files['full'];
				if ( $full['stamp'] !== $this->source_stamp( $path )
					|| ( $this->server_enabled() && ! empty( $full['digest'] ) && $full['digest'] !== $this->file_digest( $path ) )
				) {
					$this->enqueue_attachment( $attachment_id, true, $files );
				}
			}
		}

		return $data;
	}

	private function is_convertible_attachment( $attachment_id ) {
		return $this->is_library_image( get_post( $attachment_id ) );
	}

	private function is_library_image( $post ) {
		return $post instanceof WP_Post && 'attachment' === $post->post_type && 'inherit' === $post->post_status
			&& str_starts_with( $post->post_mime_type, 'image/' )
			&& ! in_array( $post->post_mime_type, array( 'image/gif', 'image/svg+xml' ), true );
	}

	public function invalidate_library_counts_on_save( $post_id, $post = null, $previous = null ) {
		if ( $this->is_library_image( $post ?? get_post( $post_id ) ) !== $this->is_library_image( $previous ) ) {
			delete_option( self::LIBRARY_COUNTS_REVISION );
		}
	}

	public function invalidate_library_counts_on_delete( $post_id, $post ) {
		if ( $this->is_library_image( $post ) ) {
			delete_option( self::LIBRARY_COUNTS_REVISION );
		}
	}

	/**
	 * Maps the full size and named sizes to their paths relative to uploads.
	 */
	private function get_source_files( $metadata ) {
		$files = array( 'full' => $metadata['file'] );
		$dir   = dirname( $metadata['file'] );

		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size_key => $size ) {
			if ( 'full' !== $size_key && ! empty( $size['file'] ) ) {
				$files[ $size_key ] = '.' === $dir ? $size['file'] : $dir . '/' . $size['file'];
			}
		}

		ksort( $files );
		return $files;
	}

	/**
	 * Opens a site-local lock. Keep the lock files in place so every process
	 * locks the same inode. The OS releases a lock if a PHP process exits.
	 *
	 * @return resource|false
	 */
	private function acquire_lock( $name, $blocking = true ) {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return false;
		}

		$path = trailingslashit( $uploads['basedir'] ) . '.firepunch-' . get_current_blog_id() . '-' . $name . '.lock';
		// Native streams are required for an advisory lock shared across PHP requests.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $path, 'c' );
		if ( false === $handle ) {
			return false;
		}
		if ( ! flock( $handle, $blocking ? LOCK_EX : LOCK_EX | LOCK_NB ) ) {
			$this->release_lock( $handle );
			return false;
		}
		return $handle;
	}

	private function release_lock( $handle ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
	}

	private function get_state( $attachment_id, $fresh = false ) {
		if ( $fresh ) {
			wp_cache_delete( $attachment_id, 'post_meta' );
		}
		$state = get_post_meta( $attachment_id, self::STATE_META, true );
		return is_array( $state ) ? $state : array();
	}

	private function save_image_state( $attachment_id, $state, $previous ) {
		$saved = (bool) update_post_meta( $attachment_id, self::STATE_META, $state );
		if ( $saved && ( $state['status'] ?? '' ) !== ( $previous['status'] ?? '' ) ) {
			delete_option( self::LIBRARY_COUNTS_REVISION );
		}
		return $saved;
	}

	/**
	 * Records work before notifying either scheduler. A new revision invalidates
	 * an encoding started before a replacement or edit.
	 */
	private function enqueue_attachment( $attachment_id, $force = false, $layout = array(), $expected_revision = null ) {
		$lock = $this->acquire_lock( 'state' );
		if ( false === $lock ) {
			return false;
		}
		try {
			$previous = $this->get_state( $attachment_id, true );
			if ( ! empty( $previous['deleted'] ) || ! $this->is_convertible_attachment( $attachment_id )
				|| ( null !== $expected_revision && $expected_revision !== ( $previous['revision'] ?? '' ) )
			) {
				return false;
			}

			return $this->save_queued_state( $attachment_id, $previous, $force, $layout );
		} finally {
			$this->release_lock( $lock );
			if ( null === $expected_revision ) {
				$this->wake_worker();
			}
		}
	}

	/** Called under the state lock, including when a Media Library import takes over a variant. */
	private function save_queued_state( $attachment_id, $previous, $force, $layout ) {
		$owned = $previous['owned'] ?? array();
		if ( $layout && $owned ) {
			$base = trailingslashit( wp_get_upload_dir()['basedir'] );
			foreach ( array_diff( array_keys( $owned ), $layout ) as $file ) {
				if ( ! file_exists( $base . $file ) ) {
					$this->delete_owned_variants( $file, $owned[ $file ] );
					unset( $owned[ $file ] );
				}
			}
		}

		return $this->save_image_state(
			$attachment_id,
			array(
				'status'       => 'queued',
				'revision'     => wp_generate_uuid4(),
				'updated'      => time(),
				'queued_at'    => in_array( $previous['status'] ?? '', array( 'queued', 'processing' ), true )
					? ( $previous['queued_at'] ?? $previous['updated'] ?? time() ) : time(),
				'layout'       => $layout,
				'force'        => $force || ! empty( $previous['force'] ),
				'owned'        => $owned,
				'prior_hash'   => $previous['hash'] ?? $previous['prior_hash'] ?? '',
				'prior_layout' => ( $previous['layout'] ?? array() ) ?: ( $previous['prior_layout'] ?? array() ),
				'temporary'    => $previous['temporary'] ?? '',
				'published'    => $previous['published'] ?? array(),
				'files'        => array(),
				'attempts'     => 0,
			),
			$previous
		);
	}

	public function handle_attachment_file_claim( $meta_id, $attachment_id, $key, $value ) {
		if ( '_wp_attached_file' !== $key || ! is_string( $value ) || ! preg_match( '/\.(avif|webp)$/iD', $value, $match )
			|| 'attachment' !== get_post_type( $attachment_id ) ) {
			return;
		}

		$file   = _wp_relative_upload_path( $value );
		$format = strtolower( $match[1] );
		$source = substr( $file, 0, -strlen( $match[0] ) );
		// Canonical destinations are keyed by source. Alternate destinations carry a UUID.
		$needle = preg_match( '/^firepunch-([0-9a-f-]{36})$/iD', wp_basename( $source ), $token ) ? $token[1] : $source;
		$lock   = $this->acquire_lock( 'state' );
		if ( false === $lock ) {
			return;
		}
		$queued = false;
		try {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Find possible owners only when registering a next-gen attachment. Verify its exact recorded path below.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = %s AND meta_value LIKE %s", self::STATE_META, '%' . $wpdb->esc_like( $needle ) . '%' ) );
			foreach ( $ids as $id ) {
				$state = $this->get_state( $id, true );
				foreach ( $state['owned'] ?? array() as $path => $records ) {
					$variant = $this->variant_location( $path, $format, $records[ $format ] ?? array() );
					if ( null !== $variant && 0 === strcasecmp( $variant, $file ) ) {
						unset( $state['owned'][ $path ][ $format ] );
						$queued = $this->save_queued_state( $id, $state, false, array() ) || $queued;
						break;
					}
				}
			}
		} finally {
			$this->release_lock( $lock );
		}
		if ( $queued ) {
			$this->wake_worker();
		}
	}

	public function cron_intervals( $schedules ) {
		$schedules['firepunch_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute', 'firepunch-images-for-acf' ),
		);
		return $schedules;
	}

	public function ensure_worker_schedule() {
		if ( wp_next_scheduled( self::WORKER_HOOK ) ) {
			return;
		}

		$lock = $this->acquire_lock( 'state', false );
		if ( false === $lock ) {
			return;
		}
		try {
			wp_cache_delete( 'cron', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			if ( ! wp_next_scheduled( self::WORKER_HOOK ) ) {
				wp_schedule_event( time(), 'firepunch_minute', self::WORKER_HOOK );
			}
		} finally {
			$this->release_lock( $lock );
		}
	}

	private function wake_worker() {
		$this->ensure_worker_schedule();
		if ( function_exists( 'as_enqueue_async_action' ) && did_action( 'action_scheduler_init' ) ) {
			if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
				// An external Action Scheduler runner can keep draining the queue even
				// when the site does not let WordPress spawn its own cron requests.
				as_schedule_recurring_action( time(), MINUTE_IN_SECONDS, self::ASYNC_HOOK, array(), 'firepunch', true );
			} else {
				as_enqueue_async_action( self::ASYNC_HOOK, array(), 'firepunch', true );
			}
		}
	}

	/** Recheck reported misses after rendering, then let the existing worker repair them. */
	public function queue_missing_variants() {
		$pending = $this->missing_variants;
		$this->missing_variants = array();
		foreach ( $pending as $blog_id => $attachments ) {
			$switched = get_current_blog_id() !== $blog_id;
			if ( $switched ) {
				switch_to_blog( $blog_id );
			}
			try {
				$queued = false;
				foreach ( $attachments as $id => $files ) {
					$queued = $this->requeue_missing_variants( $id, $files ) || $queued;
				}
				if ( $queued ) {
					$this->wake_worker();
				}
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	private function requeue_missing_variants( $id, $files ) {
		$lock = $this->acquire_lock( 'state' );
		if ( false === $lock ) {
			return false;
		}
		try {
			$state   = $this->get_state( $id, true );
			$base    = trailingslashit( wp_get_upload_dir()['basedir'] );
			$changed = false;
			foreach ( $files as $file => $formats ) {
				foreach ( $formats as $format => $_ ) {
					$record = $state['owned'][ $file ][ $format ] ?? array();
					$path   = $this->variant_location( $base . $file, $format, $record );
					if ( ! $path || empty( $state['files'][ $file ][ $format ] ) || $this->variant_file_available( $path ) ) {
						continue;
					}
					unset( $state['files'][ $file ][ $format ], $state['files'][ $file ]['variant_digests'][ $format ] );
					$changed = true;
				}
			}
			if ( ! $changed ) {
				return false;
			}

			// Keep the other published candidates usable while the worker repairs this one.
			$previous = $state;
			$state['queued_at'] = in_array( $state['status'] ?? '', array( 'queued', 'processing' ), true )
				? ( $state['queued_at'] ?? $state['updated'] ?? time() ) : time();
			$state['status']   = 'queued';
			$state['revision'] = wp_generate_uuid4();
			$state['updated']  = time();
			$state['attempts'] = 0;
			return $this->save_image_state( $id, $state, $previous );
		} finally {
			$this->release_lock( $lock );
		}
	}

	public static function on_deactivate() {
		self::clear_schedule( array( self::WORKER_HOOK, self::ASYNC_HOOK, self::LEGACY_JOB, self::LEGACY_RECOVERY ) );
		if ( get_option( self::SERVER_OPTION ) ) {
			$plugin = self::get_instance();
			$lock   = $plugin->acquire_lock( 'server' );
			if ( false !== $lock ) {
				try {
					$plugin->stop_server_delivery();
				} finally {
					$plugin->release_lock( $lock );
				}
			}
			$server = get_option( self::SERVER_OPTION, array() );
			if ( ! empty( $server['dir'] ) && is_file( $server['dir'] . '/' . self::SERVER_MARKER ) ) {
				wp_die( esc_html__( 'Server delivery could not be disabled. Remove .firepunch-server from the uploads directory, then deactivate FirePunch.', 'firepunch-images-for-acf' ) );
			}
		}
	}

	private static function clear_schedule( $hooks ) {
		foreach ( $hooks as $hook ) {
			wp_unschedule_hook( $hook );

			if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
				as_unschedule_all_actions( $hook );
			}
		}
		delete_transient( 'mb_avif_webp_last_scheduled' );
	}

	/**
	 * One worker runs at a time, whether called by WP-Cron, Action Scheduler or CLI.
	 * A processing record seen under this lock belongs to an interrupted run.
	 */
	public function process_queue() {
		$this->process_queue_batch( self::RUN_SECONDS );
	}

	private function process_queue_batch( $seconds, $background = true ) {
		$lock = $this->acquire_lock( 'worker', false );
		if ( false === $lock ) {
			return;
		}
		try {
			$deadline       = microtime( true ) + $seconds;
			$previous_scan  = null;
			$previous_queue = null;
			do {
				$scan   = get_option( self::SCAN_OPTION );
				$queued = $this->query_images( 12, 0, array( 'queued', 'processing' ) )->posts;
				// Pending metadata can leave the same IDs queued. Wait for the next worker wake in that case.
				if ( $scan === $previous_scan && $queued === $previous_queue ) {
					break;
				}
				$previous_scan = $scan;
				if ( empty( $scan['scan_complete'] ) && ( ! empty( $scan['manual'] ) || count( $queued ) < 12 ) ) {
					$this->scan_library_batch( $deadline );
					$queued = $this->query_images( 12, 0, array( 'queued', 'processing' ) )->posts;
				}
				$previous_queue = $queued;
				foreach ( $queued as $id ) {
					if ( microtime( true ) >= $deadline ) {
						break;
					}
					$this->process_attachment( $id, $deadline );
				}
			} while ( ! empty( $scan['manual'] ) && microtime( true ) < $deadline );
			$this->save_library_progress( $background );
			update_option( 'firepunch_worker_last_completed', time(), false );
		} finally {
			$this->release_lock( $lock );
		}
	}

	/**
	 * Converts one queued attachment in the foreground using the same worker lock.
	 *
	 * @return bool Whether a worker lock was acquired.
	 */
	public function process_attachment_variants( $attachment_id ) {
		$lock = $this->acquire_lock( 'worker', false );
		if ( false === $lock ) {
			return false;
		}
		try {
			$this->process_attachment( absint( $attachment_id ), microtime( true ) + self::RUN_SECONDS );
		} finally {
			$this->release_lock( $lock );
		}
		return true;
	}

	/** Detect APNG and animated WebP without decoding or buffering the image. */
	private function is_animated_attachment( $id ) {
		$path = wp_get_original_image_path( $id, true );
		if ( ! $path || ! preg_match( '/\.(?:a?png|webp)$/iD', $path ) || ! $this->is_inside_uploads( $path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- The local file can disappear after validation.
		$handle = @fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}

		// WP_Filesystem reads the whole file. Read only the headers and seek past chunk payloads.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread
		try {
			$signature = fread( $handle, 8 );
			if ( "RIFF" === substr( $signature, 0, 4 ) ) {
				$header = fread( $handle, 13 );
				// Animated WebP requires VP8X with the animation flag set.
				return strlen( $header ) === 13 && 'WEBPVP8X' === substr( $header, 0, 8 )
					&& 0 !== ( ord( $header[12] ) & 0x02 );
			}
			if ( "\x89PNG\r\n\x1a\n" !== $signature ) {
				return false;
			}

			// A valid APNG puts its animation control chunk before the first IDAT.
			while ( strlen( $chunk = fread( $handle, 8 ) ) === 8 ) {
				$type = substr( $chunk, 4 );
				if ( 'acTL' === $type ) {
					return true;
				}
				$length = unpack( 'N', $chunk )[1];
				if ( in_array( $type, array( 'IDAT', 'IEND' ), true ) || $length > 0x7fffffff
					|| 0 !== fseek( $handle, $length + 4, SEEK_CUR )
				) {
					break;
				}
			}
			return false;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handle.
			fclose( $handle );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fread
	}

	/** Returns the full-size path and the intermediate paths selected for conversion. */
	private function selected_source_files( $id, $metadata ) {
		$settings  = $this->get_settings();
		$available = array_keys( (array) ( $metadata['sizes'] ?? array() ) );
		$selected  = null === $settings['sizes'] ? $available : array_values( array_intersect( $available, $settings['sizes'] ) );

		/**
		 * Filters the registered sizes that receive variants. The full size is always considered.
		 *
		 * @param string[] $sizes Available intermediate size names.
		 * @param int      $id Attachment ID.
		 * @param array    $metadata Attachment metadata.
		 */
		$selected = (array) apply_filters( 'firepunch_variant_image_sizes', $selected, $id, $metadata );
		return array_filter(
			$this->get_source_files( $metadata ),
			static fn( $size ) => 'full' === $size || in_array( $size, $selected, true ),
			ARRAY_FILTER_USE_KEY
		);
	}

	private function conversion_plan( $id, $metadata, $uploads ) {
		$plan = array();
		foreach ( $this->selected_source_files( $id, $metadata ) as $file ) {
			$path = trailingslashit( $uploads['basedir'] ) . $file;
			$plan[ $file ] = array(
				'webp' => $this->get_variant_quality( 'image/webp', $path ),
				'avif' => $this->get_variant_quality( 'image/avif', $path ),
			);
		}
		return $plan;
	}

	private function plan_hash( $plan ) {
		return hash(
			'sha256',
			wp_json_encode(
				array(
					'owned-variants-v1', // Rebuild legacy plans whose filenames were inferred.
					$plan,
					wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ),
					wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) ),
				)
			)
		);
	}

	/**
	 * Saves a checkpoint if the job is still current. When a file was encoded,
	 * publishing it and updating its state share the same short lock.
	 */
	private function checkpoint( $id, $state, $variant = null ) {
		$lock = $this->acquire_lock( 'state' );
		if ( false === $lock ) {
			return false;
		}

		try {
			$current = $this->get_state( $id, true );
			if ( ( $current['revision'] ?? '' ) !== $state['revision'] || ! empty( $current['deleted'] ) ) {
				return false;
			}

			if ( ! empty( $state['animated'] ) ) {
				foreach ( $state['owned'] as $owned_file => $records ) {
					$this->delete_owned_variants( $owned_file, $records );
				}
				$state['owned'] = array();
			}

			if ( null !== $variant ) {
				$file      = $variant['file'];
				$source    = $variant['source'];
				$temporary = $current['temporary'] ?? '';

				if ( $state['files'][ $file ]['stamp'] !== $this->source_stamp( $source )
					|| ( ! empty( $state['files'][ $file ]['digest'] ) && $state['files'][ $file ]['digest'] !== $this->file_digest( $source ) )
				) {
					$state['status']   = 'queued';
					$state['files']    = array();
					$state['attempts'] = 0;
					$state['force']    = true;
				} else {
					$this->record_variant_result( $state, $temporary, $variant );
					$state['attempts'] = 1;
				}

				$state['temporary'] = '';
				if ( $temporary && is_file( $temporary ) ) {
					wp_delete_file( $temporary );
				}
			}

			$state['queued_at'] ??= $state['updated'] ?? time();
			$state['updated'] = time();
			return $this->save_image_state( $id, $state, $current ) ? $state : false;
		} finally {
			$this->release_lock( $lock );
		}
	}

	/** Commit an encode or reuse decision while the attachment revision is locked. */
	private function record_variant_result( &$state, $temporary, $variant ) {
		$file   = $variant['file'];
		$format = $variant['format'];
		$result = $variant['result'];
		$record = $state['owned'][ $file ][ $format ] ?? array();
		$target = $this->owned_variant_path( $file, $format, $record );

		if ( is_int( $result ) && $result > 0 ) {
			if ( $temporary ) {
				$published = $this->publish_variant( $file, $format, $temporary, $target, $record );
				if ( is_wp_error( $published ) ) {
					$result = $published;
				} else {
					$record                    = $published;
					$record['quality']         = $variant['quality'];
					$record['encoder_quality'] = $variant['encoder_quality'];
					$record['source_digest']   = $state['files'][ $file ]['digest'] ?? '';
					$state['owned'][ $file ][ $format ] = $record;
					$state['published'][ $file ][ $format ] = $record;
				}
			} elseif ( ! $target ) {
				// The file changed hands between the reuse check and publication.
				$state['status'] = 'queued';
				$state['force']  = true;
				$state['files']  = array();
				return;
			}
		}

		if ( is_wp_error( $result ) ) {
			$state['error'] = $result->get_error_message();
		}
		if ( $target && ( 0 === $result || ( $state['force'] && is_wp_error( $result ) ) ) ) {
			wp_delete_file( $target );
			unset( $state['owned'][ $file ][ $format ] );
		}
		$state['files'][ $file ][ $format ] = is_int( $result ) ? $result : 0;
		if ( is_wp_error( $result ) ) {
			$state['files'][ $file ]['outcomes'][ $format ] = 'failed';
		} elseif ( 0 === $result ) {
			$state['files'][ $file ]['outcomes'][ $format ] = $variant['skip_reason'];
		} else {
			unset( $state['files'][ $file ]['outcomes'][ $format ] );
		}
		if ( ! empty( $state['server_verified'] ) && is_int( $result ) && $result > 0 ) {
			$state['files'][ $file ]['variant_digests'][ $format ] = $record['digest'];
		}
	}

	/**
	 * Runs WebP across all sizes before AVIF. Each completed encode is
	 * checkpointed, including intentional skips, so a retry can resume.
	 */
	private function process_attachment( $id, $deadline ) {
		$state = $this->get_state( $id, true );
		if ( ! in_array( $state['status'] ?? '', array( 'queued', 'processing' ), true ) || ! $this->is_convertible_attachment( $id ) ) {
			return;
		}

		$metadata = wp_get_attachment_metadata( $id, true );
		if ( empty( $metadata['file'] ) ) {
			if ( ! empty( $state['layout'] ) && time() - $state['updated'] < MINUTE_IN_SECONDS ) {
				return;
			}
			$state['status'] = 'skipped';
			$state['error']  = __( 'Attachment image metadata is missing.', 'firepunch-images-for-acf' );
			$this->checkpoint( $id, $state );
			return;
		}
		$layout = $this->get_source_files( $metadata );
		if ( ! empty( $state['layout'] ) && $layout !== $state['layout'] ) {
			// A pre-save hook can queue a layout before WordPress commits it.
			if ( time() - $state['updated'] < MINUTE_IN_SECONDS ) {
				return;
			}
			$state['files'] = array();
		}
		$state['layout'] = $layout;

		if ( ! empty( $state['temporary'] ) && is_file( $state['temporary'] ) && $this->is_inside_uploads( $state['temporary'] ) ) {
			wp_delete_file( $state['temporary'] );
		}
		$state['temporary'] = '';

		if ( $state['attempts'] >= self::MAX_ATTEMPTS ) {
			$state['status'] = 'failed';
			$state['error']  = __( 'Conversion stopped repeatedly before completing.', 'firepunch-images-for-acf' );
			$this->checkpoint( $id, $state );
			return;
		}

		$uploads = wp_get_upload_dir();
		$plan    = $this->conversion_plan( $id, $metadata, $uploads );
		$hash    = $this->plan_hash( $plan );
		if ( $this->is_animated_attachment( $id ) ) {
			$state['status']   = 'skipped';
			$state['animated'] = true;
			$state['files']    = array();
			$state['attempts'] = 0;
			$state['hash']     = $hash;
			unset( $state['error'] );
			if ( $this->checkpoint( $id, $state ) ) {
				$this->sync_server_index( $id, array() );
			}
			return;
		}
		unset( $state['animated'] );
		if ( isset( $state['hash'] ) && $state['hash'] !== $hash ) {
			$state['force'] = true;
			$state['files'] = array();
		}
		if ( ! empty( $state['prior_hash'] ) && $state['prior_hash'] !== $hash && $state['prior_layout'] === $layout ) {
			$state['force'] = true;
		}
		$state['hash']   = $hash;
		$state['status'] = 'processing';
		++$state['attempts'];
		if ( $this->server_enabled() && empty( $state['server_verified'] ) ) {
			// A legacy variant can have a fresh mtime without a verified source digest.
			$state['force']           = true;
			$state['files']           = array();
			$state['server_verified'] = true;
		}

		if ( ! $this->checkpoint( $id, $state ) ) {
			return;
		}

		foreach ( array( 'webp', 'avif' ) as $format ) {
			foreach ( $plan as $file => $qualities ) {
				$path        = trailingslashit( $uploads['basedir'] ) . $file;
				$stamp       = $this->source_stamp( $path );
				$hash_source = $file === $metadata['file'] || ! empty( $state['server_verified'] );
				$digest      = $stamp && $hash_source ? $this->file_digest( $path ) : '';
				$prior       = $state['files'][ $file ] ?? array();

				if ( $prior && ( $stamp !== $prior['stamp'] || ( $digest && ! empty( $prior['digest'] ) && $prior['digest'] !== $digest ) ) ) {
					$state['files']    = array();
					$state['attempts'] = 0;
					$state['status']   = 'queued';
					$state['force']    = true;
					$this->checkpoint( $id, $state );
					return;
				}
				if ( isset( $state['files'][ $file ][ $format ] ) ) {
					continue;
				}

				if ( microtime( true ) >= $deadline ) {
					$state['status']   = 'queued';
					$state['attempts'] = 0;
					$this->checkpoint( $id, $state );
					return;
				}

				$state['files'][ $file ]['stamp'] = $stamp;
				$state['files'][ $file ]['bytes'] = $stamp['size'] ?? 0;
				$state['temporary']              = '';
				$skip_reason                     = '';
				$encoder_quality                 = null;

				if ( ! $stamp || ( $hash_source && ! $digest ) ) {
					$state['error'] = __( 'One or more source files are unavailable in local uploads.', 'firepunch-images-for-acf' );
					$state['files'][ $file ][ $format ] = 0;
					$state['files'][ $file ]['outcomes'][ $format ] = 'source_unavailable';
					unset( $state['files'][ $file ]['digest'] );
					continue;
				}
				if ( $digest ) {
					$state['files'][ $file ]['digest'] = $digest;
				}

				$record = $state['owned'][ $file ][ $format ] ?? array();
				$target = ! $state['force'] && ( empty( $record['source_digest'] ) || $record['source_digest'] === $digest )
					? $this->owned_variant_path( $file, $format, $record )
					: null;
				if ( $target && $this->has_fresh_variant( $path, $target ) ) {
					$result = (int) filesize( $target );
				} else {
					$state['temporary'] = dirname( $path ) . '/.firepunch-' . wp_generate_uuid4() . '.' . $format;
					if ( ! $this->checkpoint( $id, $state ) ) {
						return;
					}

					$result = $this->encode_variant( $path, $state['temporary'], $format, $qualities[ $format ], $stamp['size'], $skip_reason, $encoder_quality );
				}

				$temporary = $state['temporary'];
				$state     = $this->checkpoint(
					$id,
					$state,
					array(
						'file'            => $file,
						'source'          => $path,
						'format'          => $format,
						'result'          => $result,
						'quality'         => $qualities[ $format ],
						'encoder_quality' => $encoder_quality,
						'skip_reason'     => $skip_reason,
					)
				);
				if ( $temporary && is_file( $temporary ) ) {
					wp_delete_file( $temporary );
				}
				if ( false === $state || 'queued' === $state['status'] ) {
					return;
				}
			}
		}

		$has_variants = array_sum( array_column( $state['files'], 'webp' ) ) || array_sum( array_column( $state['files'], 'avif' ) );
		$state['status'] = ! empty( $state['error'] ) ? 'failed' : ( $has_variants ? 'done' : 'skipped' );
		unset( $state['prior_hash'], $state['prior_layout'] );
		$state['force']    = false;
		$state['attempts'] = 0;
		$published = $state['published'] ?? array();
		unset( $state['published'] );
		if ( $this->checkpoint( $id, $state ) ) {
			$this->sync_server_index( $id, $state['files'] );
			if ( $published ) {
				/**
				 * Fires after a conversion batch is saved and its server index is synchronized.
				 *
				 * @param int   $id Attachment ID.
				 * @param array $published Publication records keyed by relative source path and format.
				 */
				do_action( 'firepunch_variants_published', $id, $published );
			}
		}
	}

	private function file_digest( $path ) {
		// The file may disappear during conversion or replacement.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return @hash_file( 'sha256', $path );
	}

	private function source_stamp( $path ) {
		clearstatcache( true, $path );
		if ( ! $this->is_inside_uploads( $path ) || ! is_file( $path ) || is_link( $path ) ) {
			return array();
		}
		// An editor or media replacement can unlink the source between these calls.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$stat = @stat( $path );
		return $stat ? array_intersect_key( $stat, array_flip( array( 'ino', 'size', 'mtime', 'ctime' ) ) ) : array();
	}

	private function has_fresh_variant( $source, $variant ) {
		clearstatcache( true, $variant );
		return is_file( $variant ) && ! is_link( $variant ) && filesize( $variant ) > 0
			&& is_file( $source ) && filemtime( $variant ) >= filemtime( $source )
			&& filesize( $variant ) < filesize( $source )
			&& 'image/' . pathinfo( $variant, PATHINFO_EXTENSION ) === wp_get_image_mime( $variant );
	}

	/**
	 * Encodes to a temporary file. The worker publishes only smaller, valid output.
	 *
	 * @param string|null $skip_reason      Receives the reason when encoding is skipped.
	 * @param int|null    $encoder_quality Receives the output quality reported by a core editor.
	 * @return int|WP_Error Output bytes, zero for an intentional skip, or an error.
	 */
	private function encode_variant( $source, $temporary, $format, $quality, $source_bytes, &$skip_reason = null, &$encoder_quality = null ) {
		$input = wp_get_image_mime( $source );
		$mime  = 'image/' . $format;
		if ( ! $input || 'image/gif' === $input ) {
			$skip_reason = 'unsupported_input';
			return 0;
		}
		if ( $mime === $input ) {
			$skip_reason = 'same_format';
			return 0;
		}
		if ( ! wp_image_editor_supports( array( 'mime_type' => $mime ) ) ) {
			$skip_reason = 'unsupported_output';
			return 0;
		}

		wp_raise_memory_limit( 'image' );
		$time_limit = (int) ini_get( 'max_execution_time' );
		if ( $time_limit > 0 && function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Reset the available time for this encode on hosts that permit it.
			@set_time_limit( max( $time_limit, self::RUN_SECONDS + 5 ) );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Use the site's registered WordPress editors in their configured order.
		$editors = apply_filters( 'wp_image_editors', array( 'WP_Image_Editor_Imagick', 'WP_Image_Editor_GD' ) );
		$args    = array( 'path' => $source, 'mime_type' => $input, 'output_mime_type' => $mime );
		$result  = 0;
		foreach ( array_unique( $editors ) as $class ) {
			if ( ! is_subclass_of( $class, 'WP_Image_Editor' ) || ! $class::test( $args )
				|| ! $class::supports_mime_type( $input ) || ! $class::supports_mime_type( $mime )
			) {
				continue;
			}
			$editor = new $class( $source );
			$result = $editor->load();
			if ( ! is_wp_error( $result ) ) {
				$result = $this->save_variant( $editor, $temporary, $mime, $quality, $source_bytes, $skip_reason, $encoder_quality );
			}
			unset( $editor );
			if ( ! is_wp_error( $result ) ) {
				return $result;
			}
			if ( is_file( $temporary ) ) {
				wp_delete_file( $temporary );
				if ( is_file( $temporary ) ) {
					break;
				}
			}
		}
		if ( 0 === $result ) {
			$skip_reason = 'unsupported_output';
		}
		return $result;
	}

	private function save_variant( $editor, $temporary, $mime, $quality, $source_bytes, &$skip_reason, &$encoder_quality ) {
		$force_quality = static function ( $value, $requested_mime ) use ( $mime, $quality ) {
			return $requested_mime === $mime ? $quality : $value;
		};
		// Keep the requested output type even when a site remaps JPEG or PNG in core.
		$keep_mime = static fn() => array();

		add_filter( 'wp_editor_set_quality', $force_quality, PHP_INT_MAX, 2 );
		add_filter( 'image_editor_output_format', $keep_mime, PHP_INT_MAX );
		try {
			$saved = $editor->save( $temporary, $mime );
		} finally {
			remove_filter( 'image_editor_output_format', $keep_mime, PHP_INT_MAX );
			remove_filter( 'wp_editor_set_quality', $force_quality, PHP_INT_MAX );
		}

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		clearstatcache( true, $temporary );
		$bytes = is_file( $temporary ) ? filesize( $temporary ) : 0;
		if ( ! $bytes || $mime !== wp_get_image_mime( $temporary ) ) {
			return new WP_Error( 'firepunch_encode', __( 'The encoder did not produce a valid image.', 'firepunch-images-for-acf' ) );
		}
		if ( $bytes >= $source_bytes ) {
			$skip_reason = 'not_smaller';
			return 0;
		}
		if ( in_array( get_class( $editor ), array( WP_Image_Editor_GD::class, WP_Image_Editor_Imagick::class ), true ) ) {
			$used_quality = $editor->get_quality();
			if ( is_int( $used_quality ) && $used_quality >= 1 && $used_quality <= 100 ) {
				$encoder_quality = $used_quality;
			}
		}
		return $bytes;
	}

	/**
	 * Queries image IDs for queue selection, library scanning and diagnostics.
	 *
	 * The explicit status field in the serialized state keeps queue selection
	 * in one postmeta record with its corresponding checkpoint.
	 */
	private function query_images( $limit, $after = 0, $statuses = array(), $count = false, $through = null ) {
		$args = array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'post_mime_type'         => 'image',
			'posts_per_page'         => $limit,
			'fields'                 => 'ids',
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => ! $count,
			'cache_results'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		if ( $statuses ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = array( 'relation' => 'OR' );
			foreach ( $statuses as $status ) {
				$args['meta_query'][] = $this->image_status_clause( $status );
			}
		}

		$query = new WP_Query();
		$where = static function ( $sql, $current ) use ( $query, $after, $through ) {
			if ( $query !== $current ) {
				return $sql;
			}
			global $wpdb;
			$sql .= $wpdb->prepare(
				" AND {$wpdb->posts}.ID > %d AND {$wpdb->posts}.post_mime_type NOT IN (%s, %s)",
				$after,
				'image/gif',
				'image/svg+xml'
			);
			if ( null !== $through ) {
				$sql .= $wpdb->prepare( " AND {$wpdb->posts}.ID <= %d", $through );
			}
			return $sql;
		};

		add_filter( 'posts_where', $where, 10, 2 );
		try {
			$query->query( $args );
		} finally {
			remove_filter( 'posts_where', $where, 10 );
		}
		return $query;
	}

	private function image_status_clause( $status ) {
		return array(
			'key'     => self::STATE_META,
			// Match a complete serialized key/value pair, including its type and length.
			'value'   => sprintf( 's:6:"status";s:%d:"%s";', strlen( $status ), $status ),
			'compare' => 'LIKE',
		);
	}

	/**
	 * Walks older libraries in bounded batches. Subsequent sweeps pick up
	 * changed filter settings, replaced sources and removed variants.
	 */
	private function scan_library_batch( $deadline ) {
		$scan = get_option( self::SCAN_OPTION );
		if ( ! is_array( $scan ) ) {
			// On upgrade, the durable scan takes over work left with the old schedulers.
			self::clear_schedule( array( self::LEGACY_JOB, self::LEGACY_RECOVERY ) );
			$scan = array( 'after' => 0, 'next' => 0, 'manual' => false );
			add_option( self::SCAN_OPTION, $scan, '', false );
		}

		if ( ! empty( $scan['scan_complete'] ) || $scan['next'] > time() ) {
			return;
		}

		$ids = $this->query_images( 25, $scan['after'] )->posts;
		if ( $ids ) {
			update_meta_cache( 'post', $ids );
		}
		$after = $scan['after'];
		foreach ( $ids as $id ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			$this->maybe_enqueue_library_image( $id, false, $scan['manual'] );
			$after = (int) $id;
		}

		$complete = ! $ids || ( count( $ids ) < 25 && $after === (int) end( $ids ) );
		$next     = array_merge(
			$scan,
			$complete
				? array( 'after' => 0, 'next' => time() + DAY_IN_SECONDS )
				: array( 'after' => $after, 'next' => 0 )
		);
		if ( $complete && ! empty( $scan['manual'] ) ) {
			$next['scan_complete'] = true;
		}

		$lock = $this->acquire_lock( 'state' );
		if ( false !== $lock ) {
			try {
				wp_cache_delete( self::SCAN_OPTION, 'options' );
				if ( get_option( self::SCAN_OPTION ) === $scan ) {
					update_option( self::SCAN_OPTION, $next, false );
				}
			} finally {
				$this->release_lock( $lock );
			}
		}
	}

	private function maybe_enqueue_library_image( $id, $force = false, $retry = false ) {
		$state  = $this->get_state( $id );
		$status = $state['status'] ?? '';
		if ( ! $force && in_array( $status, array( 'queued', 'processing' ), true ) ) {
			return;
		}
		if ( $force || ! $state || ( $retry && 'failed' === $status ) ) {
			$this->enqueue_attachment( $id, $force, array(), $state['revision'] ?? '' );
			return;
		}

		$metadata = wp_get_attachment_metadata( $id, true );
		if ( empty( $metadata['file'] ) ) {
			return;
		}

		$uploads = wp_get_upload_dir();
		$hash    = $this->plan_hash( $this->conversion_plan( $id, $metadata, $uploads ) );
		$server = $this->server_enabled();
		if ( $hash !== ( $state['hash'] ?? '' ) || $this->get_source_files( $metadata ) !== ( $state['layout'] ?? array() )
			|| ( $server && empty( $state['server_verified'] ) && empty( $state['animated'] ) )
		) {
			$this->enqueue_attachment( $id, false, array(), $state['revision'] );
			return;
		}

		if ( ( ! empty( $state['owned'] ) || ! empty( $state['animated'] ) )
			&& ( ! empty( $state['animated'] ) ) !== $this->is_animated_attachment( $id )
		) {
			$this->enqueue_attachment( $id, true, array(), $state['revision'] );
			return;
		}

		foreach ( $state['files'] as $file => $entry ) {
			$path = trailingslashit( $uploads['basedir'] ) . $file;
			if ( $this->source_stamp( $path ) !== $entry['stamp']
				|| ( $server && ! empty( $entry['digest'] ) && $entry['digest'] !== $this->file_digest( $path ) )
			) {
				$this->enqueue_attachment( $id, true, array(), $state['revision'] );
				return;
			}
			foreach ( array( 'webp', 'avif' ) as $format ) {
				if ( ! empty( $entry[ $format ] ) ) {
					$target = $this->variant_location( $path, $format, $state['owned'][ $file ][ $format ] ?? array() );
					if ( ! $target || ! $this->has_fresh_variant( $path, $target )
						|| ( $server && ( $entry['variant_digests'][ $format ] ?? '' ) !== $this->file_digest( $target ) )
					) {
						$this->enqueue_attachment( $id, $server, array(), $state['revision'] );
						return;
					}
				}
			}
		}
		$this->sync_server_index( $id, $state['files'] ?? array() );
	}

	public function start_library_conversion() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to convert the media library.', 'firepunch-images-for-acf' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'firepunch_convert_library' );

		$result = $this->begin_library_conversion();
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
		wp_safe_redirect( $this->settings_page_url( 'library' ) );
		exit;
	}

	private function begin_library_conversion() {
		$lock = $this->acquire_lock( 'state' );
		if ( false === $lock ) {
			return new WP_Error( 'firepunch_uploads_unavailable', __( 'The uploads directory is unavailable for conversion.', 'firepunch-images-for-acf' ) );
		}
		try {
			wp_cache_delete( self::SCAN_OPTION, 'options' );
			$scan = get_option( self::SCAN_OPTION );
			if ( empty( $scan['manual'] ) && empty( $scan['after'] ) && ! $this->query_images( 1, 0, array( 'queued', 'processing' ) )->posts ) {
				$scan = array( 'after' => 0, 'next' => 0, 'manual' => true, 'started' => time(), 'revision' => wp_generate_uuid4() );
				if ( ! update_option( self::SCAN_OPTION, $scan, false ) ) {
					return new WP_Error( 'firepunch_scan_unavailable', __( 'The library check could not be started. Please try again.', 'firepunch-images-for-acf' ) );
				}
			}
		} finally {
			$this->release_lock( $lock );
		}
		if ( empty( $scan['manual'] ) ) {
			return $this->get_library_status();
		}
		$this->wake_worker();
		$this->schedule_library_batch( 0 );
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			spawn_cron();
		}
		return $this->get_library_status();
	}

	private function schedule_library_batch( $delay ) {
		// Use a distinct argument so the manual check can wake before the recurring worker.
		$args = array( 'library' );
		if ( ! wp_next_scheduled( self::WORKER_HOOK, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::WORKER_HOOK, $args );
		}
	}

	private function save_library_progress( $background ) {
		wp_cache_delete( self::SCAN_OPTION, 'options' );
		$scan = get_option( self::SCAN_OPTION );
		if ( empty( $scan['manual'] ) ) {
			return;
		}

		$through = empty( $scan['scan_complete'] ) ? (int) $scan['after'] : null;
		$revision = $this->get_library_counts_revision();
		$version  = array( $revision, $through );
		if ( $revision && ( $scan['counts_version'] ?? null ) === $version ) {
			if ( $background ) {
				$this->schedule_library_batch( 5 );
			}
			return;
		}

		$total   = (int) $this->query_images( 1, 0, array(), true )->found_posts;
		$checked = null === $through ? $total : (int) $this->query_images( 1, 0, array(), true, $through )->found_posts;
		$pending = $checked ? (int) $this->query_images( 1, 0, array( 'queued', 'processing' ), true, $through )->found_posts : 0;
		$queue   = null === $through ? $pending : (int) $this->query_images( 1, 0, array( 'queued', 'processing' ), true )->found_posts;
		$failed  = $checked ? (int) $this->query_images( 1, 0, array( 'failed' ), true, $through )->found_posts : 0;
		$summary = array( 'total' => $total, 'checked' => min( $total, $checked ), 'pending' => $pending, 'queue' => $queue, 'failed' => $failed );
		$complete = null === $through && ! $pending;
		if ( $complete ) {
			$summary['rows'] = $this->library_status_counts( $total );
		}

		$lock = $this->acquire_lock( 'state' );
		if ( false === $lock ) {
			return;
		}
		try {
			wp_cache_delete( self::SCAN_OPTION, 'options' );
			if ( get_option( self::SCAN_OPTION ) !== $scan ) {
				return;
			}
			// An upload or edit can enqueue work while the counts are being collected.
			if ( $complete && $this->query_images( 1, 0, array( 'queued', 'processing' ) )->posts ) {
				return;
			}
			if ( $background && $summary !== ( $scan['progress'] ?? array() ) ) {
				$scan['background_at'] = time();
			}
			$scan['progress'] = $summary;
			if ( $complete ) {
				$scan['manual'] = false;
				unset( $scan['scan_complete'], $scan['counts_version'] );
			} else {
				$scan['counts_version'] = $version;
			}
			update_option( self::SCAN_OPTION, $scan, false );
		} finally {
			$this->release_lock( $lock );
		}
		if ( ! $complete && $background ) {
			$this->schedule_library_batch( 5 );
		}
	}

	private function verify_library_ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'firepunch_library_progress' );
	}

	public function start_library_conversion_ajax() {
		$this->verify_library_ajax();
		$result = $this->begin_library_conversion();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message(), 503 );
		}
		wp_send_json_success( $result );
	}

	public function request_library_progress() {
		$this->verify_library_ajax();
		wp_send_json_success( $this->get_library_status() );
	}

	public function request_library_diagnostics() {
		$this->verify_library_ajax();
		$oldest = $this->oldest_queued_job();
		$age    = match ( $oldest ) {
			null    => __( 'Queue empty', 'firepunch-images-for-acf' ),
			0       => __( 'No recorded age', 'firepunch-images-for-acf' ),
			default => human_time_diff( $oldest ),
		};
		wp_send_json_success( array( 'oldest' => $age ) );
	}

	public function run_library_batch_ajax() {
		$this->verify_library_ajax();
		$progress = $this->get_library_status();
		if ( ! empty( $progress['fallback'] ) ) {
			$this->process_queue_batch( 5, false );
			$progress = $this->get_library_status();
		}
		wp_send_json_success( $progress );
	}

	private function get_library_progress( $scan ) {
		$active   = ! empty( $scan['manual'] );
		$snapshot = $scan['progress'] ?? ( $active ? array() : ( $scan['manual_result'] ?? null ) );
		if ( null === $snapshot ) {
			return null;
		}

		$grace = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 0 : 5;
		$wait  = max( ( $scan['started'] ?? 0 ) + $grace, ( $scan['background_at'] ?? 0 ) + 25 );
		$phase = 'waiting';
		if ( ! empty( $scan['scan_complete'] ) ) {
			$phase = 'converting';
		} elseif ( ! empty( $scan['after'] ) || isset( $scan['progress'] ) ) {
			$phase = 'scanning';
		}
		return $this->format_library_progress( $snapshot, $active, $phase, $active && time() >= $wait );
	}

	private function format_library_progress( $snapshot, $active, $phase, $fallback ) {
		$total     = $snapshot['total'] ?? 0;
		$checked   = $snapshot['checked'] ?? $total;
		$pending   = $snapshot['pending'] ?? 0;
		$failed    = $snapshot['failed'] ?? 0;
		$processed = max( 0, $checked - $pending );
		$percent   = $active ? min( 99, (int) floor( 100 * $processed / max( 1, $total ) ) ) : 100;
		$phase     = $active ? $phase : 'complete';
		$status    = match ( $phase ) {
			'waiting'    => __( 'Waiting for the background worker…', 'firepunch-images-for-acf' ),
			'scanning'   => __( 'Checking the media library…', 'firepunch-images-for-acf' ),
			'converting' => __( 'Converting queued images…', 'firepunch-images-for-acf' ),
			default      => $failed
				? __( 'Library check finished with conversion errors.', 'firepunch-images-for-acf' )
				: __( 'Library check complete.', 'firepunch-images-for-acf' ),
		};

		return array(
			'active'   => $active,
			'fallback' => $fallback,
			'phase'    => $phase,
			'percent'  => $percent,
			'status'   => $status,
			'processed' => isset( $snapshot['total'] )
				? sprintf(
					/* translators: 1: the count of processed images, 2: the total image count. */
					__( '%1$s of %2$s images processed', 'firepunch-images-for-acf' ),
					number_format_i18n( $processed ),
					number_format_i18n( $total )
				)
				: __( 'Counting images…', 'firepunch-images-for-acf' ),
			'checked'  => isset( $snapshot['total'] )
				? sprintf(
					/* translators: 1: the count of checked images, 2: the total image count. */
					__( '%1$s of %2$s', 'firepunch-images-for-acf' ),
					number_format_i18n( $checked ),
					number_format_i18n( $total )
				)
				: '—',
			'pending'  => isset( $snapshot['total'] ) ? number_format_i18n( $pending ) : '—',
			'queue'    => isset( $snapshot['total'] ) ? number_format_i18n( $snapshot['queue'] ?? $pending ) : '—',
			'failed'   => isset( $snapshot['total'] ) ? number_format_i18n( $failed ) : '—',
			'has_errors' => $failed > 0,
			'rows'     => array_map( 'number_format_i18n', $snapshot['rows'] ?? array() ),
		);
	}

	private function get_library_counts_revision() {
		$revision = get_option( self::LIBRARY_COUNTS_REVISION );
		if ( ! $revision ) {
			$revision = wp_generate_uuid4();
			if ( ! add_option( self::LIBRARY_COUNTS_REVISION, $revision, '', false ) ) {
				$revision = get_option( self::LIBRARY_COUNTS_REVISION );
			}
		}
		return $revision;
	}

	private function get_library_status() {
		$scan     = get_option( self::SCAN_OPTION );
		$last     = (int) get_option( 'firepunch_worker_last_completed' );
		$last_run = $last ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) : __( 'Never recorded', 'firepunch-images-for-acf' );
		if ( ! empty( $scan['manual'] ) ) {
			return $this->get_library_progress( $scan ) + array( 'visible' => true, 'last_run' => $last_run );
		}

		$checking = ( $scan['next'] ?? 0 ) <= time();
		$after    = (int) ( $scan['after'] ?? 0 );
		$revision = $this->get_library_counts_revision();
		$version  = array( $revision, $checking, $after, $scan['revision'] ?? '' );
		$cached   = get_transient( 'firepunch_library_status' );
		if ( $revision && ( $cached['version'] ?? null ) === $version ) {
			$snapshot = $cached['snapshot'];
		} else {
			$rows    = $this->library_status_counts();
			$total   = array_sum( $rows );
			$queue   = $rows['queued'] + $rows['processing'];
			$pending = $queue;
			$checked = $total - $rows['awaiting'];
			if ( $checking ) {
				$checked = $after ? (int) $this->query_images( 1, 0, array(), true, $after )->found_posts : 0;
				$pending = $checked && $pending ? (int) $this->query_images( 1, 0, array( 'queued', 'processing' ), true, $after )->found_posts : 0;
			}
			$snapshot = array( 'rows' => $rows, 'total' => $total, 'checked' => min( $total, $checked ), 'pending' => $pending, 'queue' => $queue, 'failed' => $rows['failed'] );
			// A queue status, library membership or scan position change invalidates the shared counts.
			if ( $revision ) {
				set_transient( 'firepunch_library_status', array( 'version' => $version, 'snapshot' => $snapshot ), 5 * MINUTE_IN_SECONDS );
			}
		}

		$rows     = $snapshot['rows'];
		$active   = ( $checking && $snapshot['total'] > 0 ) || $rows['queued'] > 0 || $rows['processing'] > 0;
		$finished = ! $rows['awaiting'] && ( $snapshot['total'] > 0 || isset( $scan['progress'], $scan['started'] ) || isset( $scan['manual_result'] ) );
		$fallback = $active && defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$phase    = 'waiting';
		if ( $checking && $after ) {
			$phase = 'scanning';
		} elseif ( $rows['processing'] ) {
			$phase = 'converting';
		}
		return $this->format_library_progress( $snapshot, $active, $phase, $fallback ) + array( 'visible' => $active || $finished, 'last_run' => $last_run );
	}

	public function add_media_column( $columns ) {
		$columns['firepunch'] = __( 'FirePunch', 'firepunch-images-for-acf' );
		return $columns;
	}

	public function enqueue_media_variant_script() {
		if ( ! is_admin() || wp_script_is( 'firepunch-media-variants', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_script( 'firepunch-media-variants', plugins_url( 'assets/media-variants.js', __FILE__ ), array(), (string) filemtime( __DIR__ . '/assets/media-variants.js' ), true );
		wp_enqueue_style( 'firepunch-media-variants', plugins_url( 'assets/media-variants.css', __FILE__ ), array(), (string) filemtime( __DIR__ . '/assets/media-variants.css' ) );
		wp_localize_script(
			'firepunch-media-variants',
			'firepunchMediaVariants',
			array(
				'url'           => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'firepunch_media_variants' ),
				'checking'      => __( 'Checking variant files…', 'firepunch-images-for-acf' ),
				'failure'       => __( 'Could not verify variant files.', 'firepunch-images-for-acf' ),
				'publicFailure' => __( 'The public check could not be completed.', 'firepunch-images-for-acf' ),
				'refresh'       => __( 'Refresh variant status', 'firepunch-images-for-acf' ),
			)
		);
	}

	public function enqueue_attachment_variant_script( $hook ) {
		if ( 'post.php' === $hook && 'attachment' === get_current_screen()?->post_type ) {
			$this->enqueue_media_variant_script();
		}
	}

	public function add_media_variant_details( $response, $attachment ) {
		if ( is_admin() && isset( $response['compat']['meta'] ) && str_starts_with( $attachment->post_mime_type, 'image/' )
			&& current_user_can( 'read_post', $attachment->ID ) ) {
			$response['compat']['meta'] .= $this->media_variant_details( $attachment );
		}
		return $response;
	}

	public function render_media_variant_details( $attachment ) {
		if ( str_starts_with( $attachment->post_mime_type, 'image/' ) ) {
			echo '<div class="misc-pub-section">' . wp_kses_post( $this->media_variant_details( $attachment ) ) . '</div>';
		}
	}

	public function request_media_variant_details() {
		check_ajax_referer( 'firepunch_media_variants' );
		$id = isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! $id ) {
			wp_send_json_error( null, 400 );
		}
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'read_post', $id ) ) {
			wp_send_json_error( null, 403 );
		}

		$attachment = get_post( $id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type || ! str_starts_with( $attachment->post_mime_type, 'image/' ) ) {
			wp_send_json_error( null, 404 );
		}
		$state    = $this->get_state( $id );
		$snapshot = $this->media_variant_snapshot( $attachment, $state );
		$versions = array();
		foreach ( self::MEDIA_VARIANT_FORMATS as $format => $label ) {
			$version = isset( $_POST['versions'][ $format ] ) && is_string( $_POST['versions'][ $format ] )
				? sanitize_text_field( wp_unslash( $_POST['versions'][ $format ] ) ) : '';
			if ( preg_match( '/^[a-f0-9]{64}$/D', $version ) ) {
				$versions[ $format ] = $version;
			}
		}
		if ( 'public' === sanitize_key( wp_unslash( $_POST['stage'] ?? '' ) ) ) {
			$matched = array_intersect_assoc( $snapshot['versions'], $versions );
			$rows    = $this->media_variant_public_rows( $attachment, $snapshot, $matched );
			if ( $rows ) {
				// A queued job can publish a replacement while the HTTP check is running.
				$current = $this->media_variant_snapshot( $attachment, $this->get_state( $id, true ) );
				$matched = array_intersect_assoc( $current['versions'], $matched );
			}
			wp_send_json_success(
				array(
					'rows'  => array_intersect_key( $rows, $matched ),
					'stale' => count( $matched ) !== count( $versions ),
				)
			);
		}
		wp_send_json_success(
			array(
				'rows'    => $this->media_variant_local_rows( $snapshot, array_diff_assoc( $snapshot['versions'], $versions ) ),
				'pending' => in_array( $snapshot['status'], array( 'queued', 'processing' ), true ),
			)
		);
	}

	private function media_variant_details( $attachment ) {
		$snapshot = $this->media_variant_snapshot( $attachment, $this->get_state( $attachment->ID ) );
		$rows     = $this->media_variant_local_rows( $snapshot, $snapshot['versions'], false );
		return '<div class="firepunch-media-variants" data-firepunch-attachment="' . esc_attr( (string) $attachment->ID ) . '"><strong><span aria-hidden="true">🔥</span>'
			. esc_html__( 'FirePunch variants (full size)', 'firepunch-images-for-acf' )
				. '</strong><ul class="firepunch-variant-list" aria-live="polite">' . implode( '', array_column( $rows, 'html' ) ) . '</ul>'
			. '<div role="status"></div></div>';
	}

	private function media_variant_snapshot( $attachment, $state ) {
		$metadata = wp_get_attachment_metadata( $attachment->ID, true );
		$file     = $metadata['file'] ?? '';
		$entry    = $state['files'][ $file ] ?? array();
		$records  = $state['owned'][ $file ] ?? array();
		$status   = $state['status'] ?? '';
		$versions = array();

		// Queue heartbeats and checkpoints for thumbnails should not invalidate a full-size result.
		foreach ( self::MEDIA_VARIANT_FORMATS as $format => $label ) {
			$published = ! empty( $entry[ $format ] ) && ! empty( $records[ $format ] );
			$versions[ $format ] = hash( 'sha256', wp_json_encode( array(
				$file,
				$entry[ $format ] ?? null,
				isset( $entry[ $format ] ) ? array( $entry['stamp'] ?? null, $entry['digest'] ?? '', $entry['bytes'] ?? 0 ) : null,
				$published ? $records[ $format ] : $this->media_variant_status( $entry, $format, $status ),
			) ) );
		}
		return compact( 'file', 'entry', 'records', 'status', 'versions' );
	}

	private function media_variant_local_rows( $snapshot, $formats, $verify = true ) {
		$entry   = $snapshot['entry'];
		$records = $snapshot['records'];
		$file    = $snapshot['file'];
		$source  = $verify && $file && array_intersect_key( $entry, $formats ) ? trailingslashit( wp_get_upload_dir()['basedir'] ) . $file : '';
		$stamp   = $source ? $this->source_stamp( $source ) : array();
		$digest  = $stamp && ( ! empty( $entry['digest'] ) || array_filter( array_column( $records, 'source_digest' ) ) ) ? $this->file_digest( $source ) : '';
		$rows    = array();

		foreach ( $formats as $format => $version ) {
			$label    = self::MEDIA_VARIANT_FORMATS[ $format ];
			$bytes    = $entry[ $format ] ?? 0;
			$record   = $records[ $format ] ?? array();
			$probe    = $bytes && $record && $verify;
			$html     = '<li data-firepunch-format="' . esc_attr( $format ) . '"><strong class="firepunch-variant-name">' . esc_html( $label ) . '</strong>';
			$source_status = '';

			if ( $probe ) {
				$source_status = $this->media_source_status( $stamp, $digest, $entry, $record['source_digest'] ?? '' );
				$local_status = $this->media_variant_file_status( $source, $format, $record, $bytes );
				$verified = 'local_verified' === $local_status && 'current' === $source_status;
				$metrics = 'local_verified' === $local_status && ( $verified || 'legacy_source' === $source_status )
					? implode( ' · ', $this->media_variant_metrics( $entry, $bytes, $record, $verified ) ) : '';
				$local = $this->media_variant_status_label( $local_status );
				if ( 'current' !== $source_status ) {
					$local .= ' · ' . $this->media_variant_status_label( $source_status );
				}
				$html .= '<div class="firepunch-variant-metrics" data-firepunch-metrics>' . esc_html( $metrics ) . '</div>'
					. '<dl class="firepunch-variant-checks"><div><dt>' . esc_html__( 'Local', 'firepunch-images-for-acf' ) . '</dt>'
					. '<dd class="' . ( $verified ? 'firepunch-variant-verified' : '' ) . '">' . esc_html( $local ) . '</dd></div>'
					. '<div><dt>' . esc_html__( 'Public URL', 'firepunch-images-for-acf' ) . '</dt><dd data-firepunch-public>'
					. esc_html__( 'Checking…', 'firepunch-images-for-acf' ) . '</dd></div></dl>';
			} elseif ( $bytes && $record ) {
				$html .= '<div>' . esc_html__( 'Awaiting verification', 'firepunch-images-for-acf' ) . '</div>';
			} else {
				$text = array( $this->media_variant_status_label( $this->media_variant_status( $entry, $format, $snapshot['status'] ) ) );
				if ( $verify && isset( $entry[ $format ] ) && ! empty( $entry['stamp'] ) ) {
					$source_status = $this->media_source_status( $stamp, $digest, $entry, $entry['digest'] ?? '' );
					if ( in_array( $source_status, array( 'outdated', 'source_metadata_changed', 'source_unavailable' ), true ) ) {
						$text = array( $this->media_variant_status_label( $source_status ) );
					} elseif ( 'legacy_source' === $source_status ) {
						$text[] = $this->media_variant_status_label( $source_status );
					}
				}
				$html .= '<div>' . esc_html( implode( ' · ', $text ) ) . '</div>';
			}
			$rows[ $format ] = array(
				'html'    => $html . '</li>',
				'version' => $version,
				'probe'   => $probe,
				'source'  => $source_status,
			);
		}
		return $rows;
	}

	private function media_variant_public_rows( $attachment, $snapshot, $formats ) {
		$entry   = $snapshot['entry'];
		$records = $snapshot['records'];
		$formats = array_intersect_key( $formats, array_filter( $entry ), $records );
		if ( ! $formats ) {
			return array();
		}

		$file = $snapshot['file'];
		$url  = $this->media_source_url( $attachment->ID, $file );
		$mime = $attachment->post_mime_type;
		$source_records = array_filter( array_intersect_key( $records, $formats ), static fn( $record, $format ) =>
			! empty( $record['source_digest'] ) && $entry[ $format ] < self::MEDIA_HTTP_MAX_BYTES, ARRAY_FILTER_USE_BOTH );
		$remote_digest = '';
		if ( $url && $source_records ) {
			$source = trailingslashit( wp_get_upload_dir()['basedir'] ) . $file;
			if ( ! $this->source_stamp( $source ) ) {
				$remote_digest = $this->media_public_source_digest( $url, $mime, $entry );
			}
		}

		$rows = array();
		foreach ( $formats as $format => $version ) {
			$bytes  = $entry[ $format ];
			$record = $records[ $format ];
			list( $status, $checked, $code ) = $this->media_variant_public_status( $url, $mime, $format, $record, $bytes );
			$match = 'public_verified' === $status;
			$source_expected = $record['source_digest'] ?? '';
			$source_match = $remote_digest && $source_expected === $remote_digest;
			$text = $this->media_variant_status_label( $status );
			if ( 'public_http_error' === $status ) {
				/* translators: %s: HTTP status code. */
				$text = sprintf( __( 'Public URL returned HTTP %s', 'firepunch-images-for-acf' ), number_format_i18n( $code ) );
			}
			if ( $remote_digest && $source_expected && ! $source_match ) {
				$text .= ' · ' . $this->media_variant_status_label( 'public_source_changed' );
			}
			$html = esc_html( $text );
			if ( $checked ) {
				/* translators: %s: time of the public URL check in the site's timezone. */
				$time = sprintf( __( 'Checked at %s', 'firepunch-images-for-acf' ), wp_date( get_option( 'time_format' ), $checked ) );
				$html .= '<time class="firepunch-variant-time" datetime="' . esc_attr( wp_date( DATE_W3C, $checked ) ) . '">' . esc_html( $time ) . '</time>';
			}
			$rows[ $format ] = array(
				'html'             => $html,
				'verified'         => $match && ( ! $remote_digest || ! $source_expected || $source_match ),
				'sourceCurrent'    => $source_match,
				'verifiedMetrics'  => $match ? implode( ' · ', $this->media_variant_metrics( $entry, $bytes, $record, true ) ) : '',
				'recordedMetrics'  => $match ? implode( ' · ', $this->media_variant_metrics( $entry, $bytes, $record, false ) ) : '',
			);
		}
		return $rows;
	}

	private function media_variant_metrics( $entry, $bytes, $record, $verified ) {
		$text = array( size_format( $bytes, 1 ) );
		if ( $verified && ( $entry['bytes'] ?? 0 ) > $bytes ) {
			/* translators: %s: percentage of the source file size saved. */
			$text[] = sprintf( __( '%s%% smaller', 'firepunch-images-for-acf' ), number_format_i18n( 100 * ( 1 - $bytes / $entry['bytes'] ), 1 ) );
		}
		if ( isset( $record['encoder_quality'] ) ) {
			/* translators: %s: quality reported by the image encoder. */
			$text[] = sprintf( __( 'Encoder quality %s%%', 'firepunch-images-for-acf' ), number_format_i18n( $record['encoder_quality'] ) );
		} elseif ( isset( $record['quality'] ) ) {
			/* translators: %s: quality requested for the conversion. */
			$text[] = sprintf( __( 'Requested quality %s%% (actual quality unverified)', 'firepunch-images-for-acf' ), number_format_i18n( $record['quality'] ) );
		} else {
			$text[] = __( 'Quality not recorded', 'firepunch-images-for-acf' );
		}
		return $text;
	}

	private function media_source_status( $stamp, $digest, $entry, $expected_digest ) {
		if ( ! $stamp ) {
			return 'source_unavailable';
		}
		if ( $expected_digest ) {
			if ( ! $digest ) {
				return 'source_unverified';
			}
			return $expected_digest === $digest ? 'current' : 'outdated';
		}
		return $stamp === ( $entry['stamp'] ?? array() ) ? 'legacy_source' : 'source_metadata_changed';
	}

	private function media_variant_file_status( $source, $format, $record, $bytes ) {
		$path = $source ? $this->variant_location( $source, $format, $record ) : null;
		$stamp = $path ? $this->source_stamp( $path ) : array();
		if ( ! $stamp || ! is_readable( $path ) ) {
			return 'local_unverified';
		}
		$digest = $this->file_digest( $path );
		if ( ! $digest ) {
			return 'local_unverified';
		}
		return $bytes === $stamp['size'] && $record['digest'] === $digest ? 'local_verified' : 'local_changed';
	}

	private function media_source_url( $attachment_id, $file ) {
		$url = wp_get_attachment_url( $attachment_id );
		if ( ! $url || ! in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		return wp_basename( $file ) === $this->get_local_basename( $url, $this->get_attachment_dir_url( $file ), $attachment_id ) ? $url : '';
	}

	private function media_public_source_digest( $url, $mime, $entry ) {
		if ( ! $url || empty( $entry['digest'] ) || empty( $entry['bytes'] ) || $entry['bytes'] >= self::MEDIA_HTTP_MAX_BYTES ) {
			return '';
		}
		$http = $this->fetch_image_response( $url, $mime, $entry['bytes'] + 1 );
		return ! is_wp_error( $http ) && 200 === $http['status'] ? $http['digest'] : '';
	}

	private function media_variant_public_status( $url, $source_mime, $format, $record, $bytes ) {
		// Keep the interactive download bounded. Large responses remain explicitly unverified.
		if ( ! $url ) {
			return array( 'public_unknown_url', 0, 0 );
		}
		if ( $bytes >= self::MEDIA_HTTP_MAX_BYTES ) {
			return array( 'public_size_limit', 0, 0 );
		}
		if ( empty( $record['digest'] ) ) {
			return array( 'public_missing_digest', 0, 0 );
		}
		if ( ! $this->server_enabled() || ! in_array( $source_mime, array( 'image/jpeg', 'image/png' ), true ) || ! $this->server_covers_urls( $url, array() ) ) {
			$url = $this->variant_location( $url, $format, $record );
			if ( ! $url ) {
				return array( 'public_unknown_url', 0, 0 );
			}
			$url = add_query_arg( 'fpv', $record['digest'], $url );
		}
		$mime = 'image/' . $format;
		$http = $this->fetch_image_response( $url, $mime, $bytes + 1 );
		$checked = time();
		if ( is_wp_error( $http ) ) {
			$timed_out = preg_match( '/\b(?:curl error 28|timed? out|timeout)\b/i', $http->get_error_message() );
			return array( $timed_out ? 'public_timeout' : 'public_connection_error', $checked, 0 );
		}
		if ( in_array( $http['status'], array( 404, 410 ), true ) ) {
			return array( 'public_missing', $checked, $http['status'] );
		}
		if ( 200 !== $http['status'] ) {
			return array( 'public_http_error', $checked, $http['status'] );
		}
		$type = strtolower( trim( explode( ';', $http['type'], 2 )[0] ) );
		$status = $mime === $type && $record['digest'] === $http['digest'] ? 'public_verified' : 'public_different';
		return array( $status, $checked, $http['status'] );
	}

	private function media_variant_status( $entry, $format, $job_status ) {
		if ( isset( $entry[ $format ] ) ) {
			return $entry['outcomes'][ $format ] ?? 'not_generated';
		}
		return in_array( $job_status, array( 'queued', 'processing', 'failed' ), true ) ? $job_status : 'not_generated';
	}

	private function media_variant_status_label( $status ) {
		return match ( $status ) {
			'queued', 'processing' => $this->conversion_status_label( $status ),
			'outdated'             => __( 'Source changed since conversion', 'firepunch-images-for-acf' ),
			'legacy_source', 'source_unverified' => __( 'Source content unverified', 'firepunch-images-for-acf' ),
			'source_metadata_changed' => __( 'Source file metadata changed; content unverified', 'firepunch-images-for-acf' ),
			'local_verified'      => __( 'Local variant matches the conversion', 'firepunch-images-for-acf' ),
			'local_unverified'    => __( 'No verified local copy', 'firepunch-images-for-acf' ),
			'local_changed'       => __( 'Local file differs from the generated variant', 'firepunch-images-for-acf' ),
			'public_source_changed' => __( 'Public source differs from the recorded source', 'firepunch-images-for-acf' ),
			'public_verified'     => __( 'Public URL serves the recorded variant', 'firepunch-images-for-acf' ),
			'public_missing'      => __( 'File not found at the public URL', 'firepunch-images-for-acf' ),
			'public_different'    => __( 'Public URL returned a different file or media type', 'firepunch-images-for-acf' ),
			'public_unknown_url'   => __( 'Public URL not recognized', 'firepunch-images-for-acf' ),
			'public_size_limit'    => __( 'File exceeds the public check size limit', 'firepunch-images-for-acf' ),
			'public_missing_digest' => __( 'No recorded fingerprint to verify the response', 'firepunch-images-for-acf' ),
			'public_timeout'       => __( 'The public request timed out', 'firepunch-images-for-acf' ),
			'public_connection_error' => __( 'Could not reach the public URL', 'firepunch-images-for-acf' ),
			'not_smaller'          => __( 'Skipped (no size savings)', 'firepunch-images-for-acf' ),
			'same_format'          => __( 'Skipped (already in this format)', 'firepunch-images-for-acf' ),
			'unsupported_input'   => __( 'Skipped (unsupported source format)', 'firepunch-images-for-acf' ),
			'unsupported_output'  => __( 'Skipped (encoder unavailable)', 'firepunch-images-for-acf' ),
			'source_unavailable'   => __( 'Source unavailable locally', 'firepunch-images-for-acf' ),
			'failed'               => __( 'Conversion failed', 'firepunch-images-for-acf' ),
			default                => __( 'Not generated', 'firepunch-images-for-acf' ),
		};
	}

	public function filter_failed_media( $query ) {
		global $pagenow;
		if ( ! is_admin() || 'upload.php' !== $pagenow || ! $query->is_main_query() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This read-only flag filters the list of attachments.
		if ( '1' !== sanitize_key( wp_unslash( $_GET['firepunch_failed'] ?? '' ) ) ) {
			return;
		}

		$filter   = array( $this->image_status_clause( 'failed' ) );
		$existing = $query->get( 'meta_query' );
		if ( $existing ) {
			$filter[] = $existing;
		}
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query->set( 'meta_query', $filter );
	}

	public function render_media_column( $column, $id ) {
		if ( 'firepunch' !== $column || ! $this->is_convertible_attachment( $id ) ) {
			return;
		}

		$state = $this->get_state( $id );
		echo esc_html( $this->conversion_status_label( $state['status'] ?? '' ) );

		if ( ! empty( $state['files'] ) ) {
			$metadata = wp_get_attachment_metadata( $id, true );
			$layout   = empty( $metadata['file'] ) ? array() : $this->get_source_files( $metadata );
			$base     = trailingslashit( wp_get_upload_dir()['basedir'] );
			foreach ( array( 'webp' => 'WebP', 'avif' => 'AVIF' ) as $format => $label ) {
				$source_bytes  = 0;
				$variant_bytes = 0;
				foreach ( $state['files'] as $file ) {
					if ( ! empty( $file[ $format ] ) ) {
						$source_bytes  += $file['bytes'];
						$variant_bytes += $file[ $format ];
					}
				}
				if ( $source_bytes ) {
					printf(
						'<br>%s',
						esc_html(
							sprintf(
								/* translators: 1: image format, 2: percentage saved across the sizes that have a variant. */
								__( '%1$s · %2$s%% smaller', 'firepunch-images-for-acf' ),
								$label,
								number_format_i18n( 100 * ( 1 - $variant_bytes / $source_bytes ), 1 )
							)
						)
					);
				}
				if ( $variant_bytes ) {
					$missing = array();
					foreach ( $layout as $size => $file ) {
						$record = $state['owned'][ $file ][ $format ] ?? array();
						$path   = $this->variant_location( $base . $file, $format, $record );
						if ( empty( $state['files'][ $file ][ $format ] ) || ! $path || ! $this->variant_file_available( $path ) ) {
							$missing[] = $size;
						}
					}
					if ( $missing ) {
						/* translators: 1: image format, 2: size names without a variant. */
						echo '<br>' . esc_html( sprintf( __( '%1$s coverage incomplete: %2$s', 'firepunch-images-for-acf' ), $label, implode( ', ', $missing ) ) );
					}
				}
			}
		}

		if ( ! empty( $state['error'] ) && current_user_can( 'manage_options' ) ) {
			echo '<br>' . esc_html( $state['error'] );
		}
	}

	private function conversion_status_label( $status ) {
		return match ( $status ) {
			'queued'     => __( 'Queued', 'firepunch-images-for-acf' ),
			'processing' => __( 'Processing', 'firepunch-images-for-acf' ),
			'done'       => __( 'Converted', 'firepunch-images-for-acf' ),
			'failed'     => __( 'Failed', 'firepunch-images-for-acf' ),
			'skipped'    => __( 'Skipped', 'firepunch-images-for-acf' ),
			default      => __( 'Awaiting scan', 'firepunch-images-for-acf' ),
		};
	}

	private function oldest_queued_job() {
		$ids = $this->query_images( -1, 0, array( 'queued', 'processing' ) )->posts;
		if ( ! $ids ) {
			return null;
		}
		$oldest = 0;
		foreach ( array_chunk( $ids, 100 ) as $batch ) {
			update_meta_cache( 'post', $batch );
			foreach ( $batch as $id ) {
				$state = $this->get_state( $id );
				$since = (int) ( $state['queued_at'] ?? $state['updated'] ?? 0 );
				if ( $since && ( ! $oldest || $since < $oldest ) ) {
					$oldest = $since;
				}
			}
		}
		return $oldest;
	}

	private function library_status_counts( $total = null ) {
		$total ??= (int) $this->query_images( 1, 0, array(), true )->found_posts;
		$rows = array();
		foreach ( array( 'queued', 'processing', 'done', 'failed', 'skipped' ) as $status ) {
			$rows[ $status ] = (int) $this->query_images( 1, 0, array( $status ), true )->found_posts;
		}
		return $rows + array( 'awaiting' => max( 0, $total - array_sum( $rows ) ) );
	}

	private function render_library_conversion() {
		$progress = $this->get_library_status();
		$active   = $progress['active'];
		$rows     = $progress['rows'];
		$failed   = admin_url( 'upload.php?mode=list&firepunch_failed=1' );
		wp_enqueue_script( 'firepunch-library-progress', plugins_url( 'includes/library-progress.js', __FILE__ ), array(), (string) filemtime( __DIR__ . '/includes/library-progress.js' ), true );
		?>
		<h2><?php esc_html_e( 'Media library conversion', 'firepunch-images-for-acf' ); ?></h2>
		<p>
			<?php esc_html_e( 'Last completed worker run', 'firepunch-images-for-acf' ); ?>
			<strong id="firepunch-library-last-run"><?php echo esc_html( $progress['last_run'] ); ?></strong>
		</p>
		<div id="firepunch-library-progress"
			data-active="<?php echo $active ? '1' : '0'; ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'firepunch_library_progress' ) ); ?>"
			data-retry-message="<?php esc_attr_e( 'Live update interrupted. Retrying…', 'firepunch-images-for-acf' ); ?>"
			data-reload-message="<?php esc_attr_e( 'Reload this page to resume progress updates.', 'firepunch-images-for-acf' ); ?>"
			data-start-message="<?php esc_attr_e( 'Starting the library check…', 'firepunch-images-for-acf' ); ?>"
			data-start-error="<?php esc_attr_e( 'Could not start the library check. Please try again.', 'firepunch-images-for-acf' ); ?>">
			<p id="firepunch-library-status" role="status"><?php echo esc_html( $progress['visible'] ? $progress['status'] : '' ); ?></p>
			<div id="firepunch-library-report" <?php echo $progress['visible'] ? '' : 'hidden'; ?>>
				<p>
					<progress max="100" value="<?php echo esc_attr( $progress['percent'] ?? 0 ); ?>" style="width: min(85%, 30em); height: 1.25em; vertical-align: middle;"
						aria-label="<?php esc_attr_e( 'Media library progress', 'firepunch-images-for-acf' ); ?>"></progress>
					<strong data-count="percent" aria-hidden="true"><?php echo esc_html( ( $progress['percent'] ?? 0 ) . '%' ); ?></strong>
				</p>
				<p>
					<strong data-count="processed"><?php echo esc_html( $progress['processed'] ); ?></strong>
					<span aria-hidden="true">·</span>
					<?php esc_html_e( 'In queue', 'firepunch-images-for-acf' ); ?> <strong data-count="queue"><?php echo esc_html( $progress['queue'] ); ?></strong>
					<span aria-hidden="true">·</span>
					<?php esc_html_e( 'Conversion errors', 'firepunch-images-for-acf' ); ?> <strong data-count="failed"><?php echo esc_html( $progress['failed'] ); ?></strong>
				</p>
			</div>
			<p id="firepunch-library-fallback" <?php echo empty( $progress['fallback'] ) ? 'hidden' : ''; ?>><?php esc_html_e( 'Keep this tab open while it runs conversion batches. A background runner can continue after you leave.', 'firepunch-images-for-acf' ); ?></p>
			<p id="firepunch-library-failed" <?php echo empty( $progress['has_errors'] ) ? 'hidden' : ''; ?>><a href="<?php echo esc_url( $failed ); ?>"><?php esc_html_e( 'View failed images', 'firepunch-images-for-acf' ); ?></a></p>

			<details id="firepunch-library-totals" <?php echo $rows ? '' : 'hidden'; ?>>
				<summary><?php esc_html_e( 'Library totals', 'firepunch-images-for-acf' ); ?></summary>
				<ul>
					<?php foreach ( array( 'queued', 'processing', 'done', 'failed', 'skipped', 'awaiting' ) as $status ) : ?>
						<li><?php echo esc_html( $this->conversion_status_label( $status ) ); ?> <strong data-total="<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $rows[ $status ] ?? '—' ); ?></strong></li>
					<?php endforeach; ?>
				</ul>
			</details>
			<details id="firepunch-queue-diagnostics" hidden
				data-loading="<?php esc_attr_e( 'Loading…', 'firepunch-images-for-acf' ); ?>"
				data-error="<?php esc_attr_e( 'Could not load queue diagnostics. Reopen this section to try again.', 'firepunch-images-for-acf' ); ?>">
				<summary><?php esc_html_e( 'Queue diagnostics', 'firepunch-images-for-acf' ); ?></summary>
				<p role="status"><?php esc_html_e( 'Oldest queued job', 'firepunch-images-for-acf' ); ?> <strong></strong></p>
			</details>

			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" <?php echo $active ? 'hidden' : ''; ?>>
				<input type="hidden" name="action" value="firepunch_convert_library">
				<?php wp_nonce_field( 'firepunch_convert_library' ); ?>
				<p class="submit">
					<button type="submit" class="button button-secondary">
						<?php esc_html_e( 'Check library and retry failed images', 'firepunch-images-for-acf' ); ?>
					</button>
				</p>
			</form>
			<noscript><p><?php esc_html_e( 'Reload this page to see the latest progress.', 'firepunch-images-for-acf' ); ?></p></noscript>
		</div>
		<?php
	}

	/**
	 * Converts media in the foreground, including sites with WP-Cron disabled.
	 *
	 * ## OPTIONS
	 *
	 * [--missing]
	 * : Convert missing or outdated variants and retry failures. This is the default.
	 *
	 * [--all]
	 * : Re-encode eligible files even if current variants are available.
	 *
	 * [--ids=<ids>]
	 * : Limit conversion to a comma-separated list of attachment IDs.
	 *
	 * ## EXAMPLES
	 *
	 *     wp firepunch convert --missing
	 *     wp firepunch convert --all --ids=42,91
	 */
	public function cli_convert( $args, $options ) {
		$force = isset( $options['all'] );
		if ( $force && isset( $options['missing'] ) ) {
			WP_CLI::error( 'Use either --missing or --all.' );
		}
		if ( isset( $options['ids'] ) && ! preg_match( '/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D', $options['ids'] ) ) {
			WP_CLI::error( 'Pass attachment IDs as positive integers separated by commas.' );
		}

		$ids    = isset( $options['ids'] ) ? array_unique( array_map( 'intval', explode( ',', $options['ids'] ) ) ) : null;
		$after  = 0;
		$failed = 0;
		do {
			$batch = $ids ?? $this->query_images( 25, $after )->posts;
			foreach ( $batch as $id ) {
				if ( ! $this->is_convertible_attachment( $id ) ) {
					WP_CLI::warning( sprintf( 'Attachment %d is ineligible.', $id ) );
					++$failed;
					continue;
				}
				$this->maybe_enqueue_library_image( $id, $force, true );
				$state = $this->get_state( $id, true );
				while ( in_array( $state['status'] ?? '', array( 'queued', 'processing' ), true ) ) {
					if ( ! $this->process_attachment_variants( $id ) ) {
						$this->wake_worker();
						break;
					}
					$updated = $this->get_state( $id, true );
					if ( $updated === $state ) {
						break;
					}
					$state = $updated;
				}
				if ( in_array( $state['status'] ?? '', array( 'done', 'skipped' ), true ) ) {
					WP_CLI::log( sprintf( '%d %s', $id, $this->conversion_status_label( $state['status'] ) ) );
				} else {
					WP_CLI::warning( sprintf( '%d %s', $id, $state['error'] ?? $this->conversion_status_label( $state['status'] ?? '' ) ) );
					++$failed;
				}
			}
			$after = (int) end( $batch );
		} while ( null === $ids && count( $batch ) === 25 );

		if ( $failed ) {
			WP_CLI::error( sprintf( '%d attachment(s) did not finish conversion.', $failed ) );
		}
		WP_CLI::success( 'Media conversion finished.' );
	}

	/**
	 * Compression quality to use for a generated variant.
	 *
	 * @param string $mime_type Target mime type.
	 * @param string $filepath  Absolute path to the source image.
	 * @return int Quality between 1 and 100.
	 */
	private function get_variant_quality( $mime_type, $filepath ) {
		$settings = $this->get_settings();
		$default  = $settings[ 'image/avif' === $mime_type ? 'avif' : 'webp' ];

		/**
		 * Filters the compression quality used for a generated next-gen variant.
		 *
		 * Filtro dedicato al plugin: wp_editor_set_quality appartiene al core ed è già
		 * usato da molti plugin per regolare la qualità JPEG del sito, quindi non è la
		 * sede giusta per decidere la qualità di WebP e AVIF. Passandogli un valore
		 * esplicito, inoltre, quei callback venivano invocati con un mime che non si
		 * aspettavano e potevano essere applicati due volte per un solo salvataggio.
		 *
		 * @param int    $quality   Quality between 1 and 100.
		 * @param string $mime_type Target mime type.
		 * @param string $filepath  Absolute path to the source image.
		 */
		$quality = (int) apply_filters( 'firepunch_variant_quality', $default, $mime_type, $filepath );

		// Difesa dai filtri di terze parti: un valore fuori range farebbe fallire l'encoder.
		return max( 1, min( 100, $quality ) );
	}

	public function filter_attachment_image_html( $html, $attachment_id, $size, $icon, $attr ) {
		if ( ( doing_filter( 'the_content' ) || doing_filter( 'acf_the_content' ) ) && ! $this->get_settings()['content'] ) {
			return $html;
		}
		return $this->can_render_pictures() ? $this->transform_img_to_picture( $html, $attachment_id ) : $html;
	}

	private function can_render_pictures() {
		// Il wrapper <picture> serve al rendering del tema. Altrove è inutile o dannoso:
		// in wp-admin (libreria media, meta box) e nelle risposte REST del block editor
		// molti consumatori si aspettano un singolo <img> e ne fanno il parsing come
		// stringa, mentre i feed RSS e i client di posta ignorano <picture> del tutto.
		// is_feed() è protetta da did_action( 'wp' ): interrogare i conditional tag prima
		// che la query sia stata eseguita emette un avviso _doing_it_wrong().
		// Le richieste admin-ajax.php restano incluse: "carica altri", filtri e infinite
		// scroll del tema passano da lì e renderizzano markup del frontend.
		return ( ! is_admin() || wp_doing_ajax() )
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ! ( function_exists( 'wp_is_rest_endpoint' ) && wp_is_rest_endpoint() )
			&& ! wp_is_json_request()
			&& ( ! did_action( 'wp' ) || ! is_feed() );
	}

	public function enqueue_content_style() {
		if ( ! $this->get_settings()['content'] ) {
			return;
		}
		wp_register_style( 'firepunch-content', false, array(), self::VERSION );
		wp_enqueue_style( 'firepunch-content' );
		// Keep the image itself in the gallery's flex layout, including inside links.
		wp_add_inline_style( 'firepunch-content', '.wp-block-gallery .firepunch-content-picture,.blocks-gallery-grid .firepunch-content-picture{display:contents}' );
	}

	/**
	 * Adds picture markup after WordPress has set responsive image attributes.
	 * Inspect the whole fragment to keep existing pictures and interactive images intact.
	 */
	public function filter_content_images( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<img' ) || ! $this->can_render_pictures()
			|| ! $this->get_settings()['content']
			|| ! class_exists( 'WP_HTML_Tag_Processor' )
		) {
			return $html;
		}

		$tags = new class( $html ) extends WP_HTML_Tag_Processor {
			/** @return array{int, int}|null The start and byte length of the current tag. */
			public function current_image_range() {
				// Reuse a single bookmark, including on WordPress 6.2.
				if ( ! $this->set_bookmark( 'firepunch-image' ) || ! isset( $this->bookmarks['firepunch-image'] ) ) {
					return null;
				}
				$span = $this->bookmarks['firepunch-image'];
				// Older WordPress versions store the offset of the closing > byte.
				return array( $span->start, $span->length ?? ( $span->end - $span->start + 1 ) );
			}
		};

		$protected = array( 'PICTURE' => 0, 'TEMPLATE' => 0, 'NOSCRIPT' => 0 );
		$result    = '';
		$offset    = 0;

		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( isset( $protected[ $tag ] ) ) {
				$protected[ $tag ] = $tags->is_tag_closer() ? max( 0, $protected[ $tag ] - 1 ) : $protected[ $tag ] + 1;
				continue;
			}

			// WordPress attaches lightbox behavior directly to the image.
			if ( 'IMG' !== $tag || $tags->is_tag_closer() || array_sum( $protected )
				|| null !== $tags->get_attribute( 'data-wp-on--click' )
			) {
				continue;
			}

			$range = $tags->current_image_range();
			if ( ! $range ) {
				continue;
			}

			list( $start, $length ) = $range;
			$classes       = (string) $tags->get_attribute( 'class' );
			$attachment_id = preg_match( '/(?:^|\s)wp-image-([0-9]+)(?=\s|$)/i', $classes, $match ) ? absint( $match[1] ) : 0;
			$image         = substr( $html, $start, $length );
			$picture       = $this->transform_img_to_picture( $image, $attachment_id );
			if ( $image !== $picture ) {
				$picture = substr_replace( $picture, ' class="firepunch-content-picture"', strlen( '<picture' ), 0 );
				$result .= substr( $html, $offset, $start - $offset ) . $picture;
				$offset  = $start + $length;
			}
		}

		return $result . substr( $html, $offset );
	}

	/**
	 * Helper function to transform <img> string to <picture> string with <source> elements.
	 *
	 * Un <source> che punta a un file inesistente rompe l'immagine: il browser sceglie il
	 * <source> in base al type e, se quel file va in 404, non torna all'<img>. Per questo
	 * ogni URL emesso deve corrispondere a una variante registrata per QUEL file, e un
	 * formato viene offerto solo se copre tutti i candidati dell'<img>.
	 *
	 * @param string $html          Original HTML.
	 * @param int    $attachment_id Optional attachment ID.
	 * @return string
	 */
	public function transform_img_to_picture( $html, $attachment_id = null ) {
		// Avoid double wrapping if already a picture
		if ( empty( $html ) || false !== strpos( $html, '<picture' ) ) {
			return $html;
		}

		// WP_HTML_Tag_Processor fa parte del core da WP 6.2, la versione minima dichiarata
		// dal plugin. Se la classe manca restituiamo l'HTML originale: niente <picture>,
		// ma nessun errore fatale.
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag( 'img' ) ) {
			return $html;
		}

		$src    = $processor->get_attribute( 'src' );
		$srcset = $processor->get_attribute( 'srcset' );
		$sizes  = $processor->get_attribute( 'sizes' );

		if ( ! is_string( $src ) || '' === $src ) {
			return $html;
		}

		// If no attachment ID was passed, try to look it up
		if ( ! $attachment_id ) {
			$attachment_id = attachment_url_to_postid( $src ) ?: $this->find_crop_attachment( $src );
		}

		if ( ! $attachment_id ) {
			return $html;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( empty( $metadata ) || empty( $metadata['file'] ) ) {
			return $html;
		}

		$dir_url = $this->get_attachment_dir_url( $metadata['file'] );
		if ( '' === $dir_url ) {
			return $html;
		}

		// Senza srcset l'unico candidato è il src, che può essere un taglio e non
		// l'originale: va verificato con lo stesso indice, non con le chiavi dell'originale.
		$has_srcset = is_string( $srcset ) && '' !== $srcset;
		if ( $has_srcset && null === $this->get_local_basename( strtok( $src, '?#' ) ?: '', $dir_url, $attachment_id ) ) {
			return $html;
		}
		$candidates = $has_srcset
			? $this->parse_srcset( $srcset )
			: array(
				array(
					'url'        => $src,
					'descriptor' => '',
				),
			);

		if ( empty( $candidates ) ) {
			return $html;
		}
		if ( $this->server_enabled() && $this->server_covers_urls( $src, $candidates ) ) {
			return $html;
		}

		$index = $this->get_variant_index( $metadata, $attachment_id );
		if ( ! $index || $this->is_animated_attachment( $attachment_id ) ) {
			return $html;
		}

		$base      = trailingslashit( wp_get_upload_dir()['basedir'] );
		$available = array();
		$bytes     = array( 'avif' => array(), 'webp' => array() );

		// Tutto o niente per formato: un <source> con solo alcune larghezze costringe il
		// browser a scegliere tra quelle, scaricando un taglio piccolo e sgranato su
		// desktop o uno enorme su mobile. null = formato escluso per questa immagine.
		$sources = array(
			'avif' => array(),
			'webp' => array(),
		);

		foreach ( $candidates as $candidate ) {
			$basename = $this->get_local_basename( $candidate['url'], $dir_url, $attachment_id );
			$entry    = null === $basename ? array() : ( $index[ $basename ] ?? array() );

			foreach ( $sources as $format => $urls ) {
				$record = $entry['variants'][ $format ] ?? array();
				$url    = $this->variant_location( $candidate['url'], $format, $record );
				if ( ! $url ) {
					$sources[ $format ] = null;
					continue;
				}

				$file = $entry['file'];
				$path = $this->variant_location( $base . $file, $format, $record );
				$available[ $path ] ??= $this->variant_file_available( $path );
				if ( ! $available[ $path ] ) {
					$this->missing_variants[ get_current_blog_id() ][ $attachment_id ][ $file ][ $format ] = true;
					$sources[ $format ] = null;
					continue;
				}

				if ( null !== $urls ) {
					$descriptor = '' !== $candidate['descriptor'] ? ' ' . $candidate['descriptor'] : '';
					$sources[ $format ][] = add_query_arg( 'fpv', $record['digest'], $url ) . $descriptor;
					$bytes[ $format ][] = $entry['bytes'][ $format ];
				}
			}
		}

		// A picture source must cover every descriptor. Prefer WebP only if it
		// saves bytes at one or more widths without increasing any other width.
		if ( $sources['avif'] && $sources['webp'] ) {
			$savings = array_map( static fn( $avif, $webp ) => $avif - $webp, $bytes['avif'], $bytes['webp'] );
			if ( min( $savings ) >= 0 && max( $savings ) > 0 ) {
				$sources = array_reverse( $sources, true );
			}
		}

		$sizes_attr  = ( is_string( $sizes ) && '' !== $sizes ) ? ' sizes="' . esc_attr( $sizes ) . '"' : '';
		$source_tags = '';

		foreach ( $sources as $format => $urls ) {
			if ( ! empty( $urls ) ) {
				$source_tags .= '<source srcset="' . esc_attr( implode( ', ', $urls ) ) . '"' . $sizes_attr . ' type="image/' . $format . '">';
			}
		}

		if ( '' === $source_tags ) {
			return $html;
		}

		// Markup compatto: spazi e a capo dentro un elemento inline possono creare
		// spaziature visibili nei layout in linea.
		return '<picture>' . $source_tags . $html . '</picture>';
	}

	/** Resolve a resized URL only when exactly one attachment owns its metadata path. */
	private function find_crop_attachment( $url ) {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( rawurldecode( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) ) );
		$path    = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( ! str_starts_with( $path, $base ) || false !== strpbrk( $url, '?#' ) ) {
			return 0;
		}
		$file = substr( $path, strlen( $base ) );
		$name = wp_basename( $file );
		if ( '' === $name ) {
			return 0;
		}

		$ids = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => 'image',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Match the serialized filename, then validate the exact relative path.
				'meta_query'             => array(
					array(
						'key'     => '_wp_attachment_metadata',
						'value'   => serialize( $name ),
						'compare' => 'LIKE',
					),
				),
			)
		);
		if ( $ids ) {
			update_meta_cache( 'post', $ids );
		}
		$match = 0;
		foreach ( $ids as $id ) {
			$metadata = wp_get_attachment_metadata( $id, true );
			if ( empty( $metadata['file'] ) || ! in_array( $file, $this->get_source_files( $metadata ), true ) ) {
				continue;
			}
			if ( $match ) {
				return 0;
			}
			$match = $id;
		}
		return $match;
	}

	/** Only expose files for which this attachment has a publication record. */
	private function get_variant_index( $metadata, $attachment_id ) {
		$state = $this->get_state( $attachment_id );
		$index = array();
		foreach ( $this->get_source_files( $metadata ) as $file ) {
			$variants = array();
			foreach ( $state['owned'][ $file ] ?? array() as $format => $record ) {
				if ( ! empty( $state['files'][ $file ][ $format ] ) ) {
					$variants[ $format ] = $record;
				}
			}
			if ( $variants ) {
				$index[ wp_basename( $file ) ] = array( 'file' => $file, 'variants' => $variants, 'bytes' => $state['files'][ $file ] );
			}
		}
		return $index;
	}

	/**
	 * Scheme-less URL of the uploads directory holding the attachment files.
	 *
	 * @param string $file Attachment file path relative to the uploads directory.
	 * @return string Empty string when the uploads directory is not available.
	 */
	private function get_attachment_dir_url( $file ) {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			return '';
		}

		$dir = dirname( $file );
		$url = trailingslashit( $uploads['baseurl'] ) . ( ( '.' === $dir || '' === $dir ) ? '' : trailingslashit( $dir ) );

		return $this->strip_url_scheme( $url );
	}

	private function uploads_use_site_host( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		foreach ( array( home_url(), site_url() ) as $origin ) {
			if ( '' !== $host && $host === strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) )
				&& wp_parse_url( $url, PHP_URL_PORT ) === wp_parse_url( $origin, PHP_URL_PORT )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Basename of a candidate URL that is safe to extend with a variant extension.
	 *
	 * Solo gli URL della cartella uploads locale: un plugin di offload (S3) o una CDN
	 * servono i file da un host dove le varianti non sono mai state caricate. Gli URL con
	 * query string non si possono estendere ("img.jpg?w=300.avif"), quindi sono esclusi
	 * anche se il filtro li autorizza.
	 *
	 * @param string $url           Candidate URL from src or srcset.
	 * @param string $dir_url       Scheme-less URL of the attachment directory.
	 * @param int    $attachment_id Attachment ID.
	 * @return string|null Decoded basename, or null when no variant URL can be built.
	 */
	private function get_local_basename( $url, $dir_url, $attachment_id ) {
		if ( false !== strpbrk( $url, '?#' ) ) {
			return null;
		}

		$url_no_scheme = $this->strip_url_scheme( $url );

		// URL relativi alla root ("/wp-content/uploads/..."): confrontiamo solo il path.
		$prefix = $dir_url;
		if ( '/' === substr( $url_no_scheme, 0, 1 ) && '//' !== substr( $url_no_scheme, 0, 2 ) ) {
			$prefix = (string) wp_parse_url( 'http:' . $dir_url, PHP_URL_PATH );
		}

		$remainder = ( '' !== $prefix && 0 === strpos( $url_no_scheme, $prefix ) ) ? substr( $url_no_scheme, strlen( $prefix ) ) : '';
		$is_local  = '' !== $remainder && false === strpos( $remainder, '/' )
			&& ( $this->uploads_use_site_host( $dir_url ) || $prefix !== $dir_url );

		/**
		 * Filters whether a variant URL may be built from an image URL.
		 *
		 * Di default solo gli URL della cartella uploads locale. Una CDN "pull" che
		 * rispecchia l'intera cartella uploads, varianti comprese, può autorizzare il
		 * proprio host restituendo true.
		 *
		 * @param bool   $is_local      Whether the URL points to the local uploads directory.
		 * @param string $url           Image URL taken from src or srcset.
		 * @param int    $attachment_id Attachment ID.
		 */
		if ( ! apply_filters( 'firepunch_variant_url_allowed', $is_local, $url, (int) $attachment_id ) ) {
			return null;
		}

		return rawurldecode( wp_basename( $url ) );
	}

	/**
	 * Removes the http(s) scheme so that http and https URLs compare equal.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function strip_url_scheme( $url ) {
		return (string) preg_replace( '#^https?:#i', '', $url );
	}

	/**
	 * Parse srcset attribute string into structured array.
	 *
	 * @param string $srcset_str The raw srcset value.
	 * @return array
	 */
	private function parse_srcset( $srcset_str ) {
		$candidates = array();
		$parts      = explode( ',', $srcset_str );
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( empty( $part ) ) {
				continue;
			}
			$subparts = preg_split( '/\s+/', $part );
			if ( ! empty( $subparts[0] ) ) {
				$candidates[] = array(
					'url'        => $subparts[0],
					'descriptor' => isset( $subparts[1] ) ? $subparts[1] : '',
				);
			}
		}
		return $candidates;
	}



	/**
	 * Backend Hook: Cleanup generated variants when attachment is deleted.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function cleanup_variants_on_delete( $attachment_id ) {
		$lock = $this->acquire_lock( 'state' );
		if ( false !== $lock ) {
			try {
				$state = $this->get_state( $attachment_id, true );
				$temp  = $state['temporary'] ?? '';
				$this->save_image_state(
					$attachment_id,
					array(
						'status'   => 'skipped',
						'revision' => wp_generate_uuid4(),
						'deleted'  => true,
					),
					$state
				);
				foreach ( $state['owned'] ?? array() as $file => $records ) {
					$this->delete_owned_variants( $file, $records );
				}
				if ( $temp && $this->is_inside_uploads( $temp ) && is_file( $temp ) ) {
					wp_delete_file( $temp );
				}
			} finally {
				$this->release_lock( $lock );
			}
		}
	}

	/**
	 * Whether an absolute filepath resolves inside the WordPress uploads directory.
	 *
	 * Used as a path traversal guard on both the write and the delete paths, since the
	 * filenames they operate on originate from attachment metadata stored in the database.
	 *
	 * @param string $filepath The absolute filepath.
	 * @return bool
	 */
	private function is_inside_uploads( $filepath ) {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return false;
		}

		$base_real = realpath( $uploads['basedir'] );
		$file_real = realpath( dirname( $filepath ) );

		if ( false === $base_real || false === $file_real ) {
			return false;
		}

		// Normalizziamo i separatori (Windows) e forziamo lo slash finale su entrambi i
		// path: senza di esso il confronto per prefisso è ingannevole, perché
		// "/uploads" combacia anche con directory sorelle come "/uploads-backup".
		$base_dir = trailingslashit( wp_normalize_path( $base_real ) );
		$file_dir = trailingslashit( wp_normalize_path( $file_real ) );

		// Su Windows i path non sono case sensitive e realpath() può restituire un case
		// diverso da quello di wp_upload_dir() (es. "C:/Users" contro "c:/users"), facendo
		// fallire il confronto e disattivando in silenzio l'intero plugin su quegli host.
		// Ignoriamo il case solo su quelle piattaforme, per non allentare il controllo su
		// Linux, dove due path che differiscono per maiuscole sono due file distinti.
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			return 0 === stripos( $file_dir, $base_dir );
		}

		return 0 === strpos( $file_dir, $base_dir );
	}

	/** Resolve the same recorded destination for a filesystem path or a validated public URL. */
	private function variant_location( $source, $format, $record ) {
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) || ! isset( $record['token'], $record['digest'] ) ) {
			return null;
		}
		if ( '' === $record['token'] ) {
			return $source . '.' . $format;
		}
		if ( ! wp_is_uuid( $record['token'], 4 ) ) {
			return null;
		}
		$dir = dirname( $source );
		return ( '.' === $dir ? '' : trailingslashit( $dir ) ) . 'firepunch-' . $record['token'] . '.' . $format;
	}

	/** Check the local variant without reading or hashing its contents. */
	private function variant_file_available( $path ) {
		$stamp = $this->source_stamp( $path );
		return ! empty( $stamp['size'] ) && is_readable( $path );
	}

	/** WordPress can register an existing file, including one previously created by FirePunch. */
	private function is_attachment_file( $path ) {
		global $wpdb;
		$relative = _wp_relative_upload_path( $path );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current claims, including trashed media, before touching a public file.
		$claimed = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value IN (%s, %s) LIMIT 1", $relative, $path ) );
		return null !== $claimed || '' !== $wpdb->last_error;
	}

	/** An old filename or byte count alone does not establish ownership. */
	private function owned_variant_path( $file, $format, $record ) {
		$source = trailingslashit( wp_get_upload_dir()['basedir'] ) . $file;
		$target = $this->variant_location( $source, $format, $record );
		if ( ! $target || ! $this->source_stamp( $target ) || $this->is_attachment_file( $target )
			|| $record['digest'] !== $this->file_digest( $target ) ) {
			return null;
		}
		return $target;
	}

	private function delete_owned_variants( $file, $records ) {
		foreach ( $records as $format => $record ) {
			$path = $this->owned_variant_path( $file, $format, $record );
			if ( $path ) {
				wp_delete_file( $path );
			}
		}
	}

	/** Publish under the state lock. Allocate a different name if another file owns the usual one. */
	private function publish_variant( $file, $format, $temporary, $owned_path, $record ) {
		$source = trailingslashit( wp_get_upload_dir()['basedir'] ) . $file;
		$error  = new WP_Error( 'firepunch_publish', __( 'Could not publish the converted file.', 'firepunch-images-for-acf' ) );
		$digest = $this->file_digest( $temporary );
		if ( ! $digest ) {
			return $error;
		}

		if ( $owned_path ) {
			$record['digest'] = $digest;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
			return @rename( $temporary, $owned_path ) ? $record : $error;
		}

		foreach ( array( $record['token'] ?? '', wp_generate_uuid4() ) as $token ) {
			$record = array( 'token' => $token, 'digest' => $digest );
			$target = $this->variant_location( $source, $format, $record );
			if ( ! $target || file_exists( $target ) || is_link( $target ) || $this->is_attachment_file( $target ) ) {
				continue;
			}

			// link() atomically installs the finished file only if the destination is free.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( function_exists( 'link' ) && @link( $temporary, $target ) ) {
				return $record;
			}

			// Filesystems without hard links still need an exclusive reservation before rename.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
			$reservation = @fopen( $target, 'xb' );
			if ( false === $reservation ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $reservation );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
			if ( @rename( $temporary, $target ) ) {
				return $record;
			}
			wp_delete_file( $target );
			return $error;
		}
		return $error;
	}

	private function get_settings() {
		return (array) get_option( self::SETTINGS_OPTION, array() ) + self::DEFAULT_SETTINGS;
	}

	public function register_settings() {
		register_setting( 'firepunch', self::SETTINGS_OPTION, array( 'sanitize_callback' => array( $this, 'sanitize_settings' ) ) );
	}

	public function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		// update_option() may sanitize twice when the option is first created.
		$all_sizes = '1' === ( $input['all_sizes'] ?? '' ) || ( array_key_exists( 'sizes', $input ) && null === $input['sizes'] );
		$sizes     = $input['sizes'] ?? array();
		$content   = $input['content'] ?? false;
		$webp      = filter_var( $input['webp'] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 100 ) ) );
		$avif      = filter_var( $input['avif'] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 100 ) ) );

		$valid_sizes = is_array( $sizes ) && ! array_filter( $sizes, static fn( $size ) => ! is_string( $size ) || ! in_array( $size, get_intermediate_image_sizes(), true ) );
		if ( ! $webp || ! $avif || ! $valid_sizes || ! in_array( $content, array( true, false, '1' ), true )
			|| ! in_array( $input['all_sizes'] ?? '0', array( '0', '1' ), true )
		) {
			add_settings_error( self::SETTINGS_OPTION, 'firepunch_invalid_settings', __( 'Enter whole-number qualities from 1 to 100 and select registered image sizes.', 'firepunch-images-for-acf' ) );
			return $this->get_settings();
		}

		$sizes = array_values( array_unique( $sizes ) );
		sort( $sizes );
		return array( 'webp' => $webp, 'avif' => $avif, 'sizes' => $all_sizes ? null : $sizes, 'content' => (bool) $content );
	}

	public function schedule_initial_settings( $option, $settings ) {
		$this->schedule_changed_settings( self::DEFAULT_SETTINGS, $settings );
	}

	public function schedule_changed_settings( $previous, $settings ) {
		$conversion_keys = array( 'webp' => true, 'avif' => true, 'sizes' => true );
		if ( array_intersect_key( $previous, $conversion_keys ) === array_intersect_key( $settings, $conversion_keys ) ) {
			return;
		}

		if ( ! $this->restart_library_scan() && function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::SETTINGS_OPTION, 'firepunch_scan_unavailable', __( 'Settings saved. The uploads directory was unavailable, so the library will be checked on the next scheduled scan.', 'firepunch-images-for-acf' ), 'warning' );
		}
	}

	private function restart_library_scan() {
		$lock = $this->acquire_lock( 'state' );
		if ( false === $lock ) {
			return false;
		}
		try {
			wp_cache_delete( self::SCAN_OPTION, 'options' );
			$scan = get_option( self::SCAN_OPTION );
			update_option(
				self::SCAN_OPTION,
				array( 'after' => 0, 'next' => 0, 'manual' => ! empty( $scan['manual'] ), 'revision' => wp_generate_uuid4() ),
				false
			);
		} finally {
			$this->release_lock( $lock );
		}
		$this->wake_worker();
		return true;
	}

	private function render_settings() {
		$settings = $this->get_settings();
		?>
		<div class="card" style="max-width: 1080px;">
			<h2><?php esc_html_e( 'Conversion settings', 'firepunch-images-for-acf' ); ?></h2>
			<?php settings_errors( self::SETTINGS_OPTION ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( 'firepunch' ); ?>
				<p><label for="firepunch-webp"><?php esc_html_e( 'WebP quality', 'firepunch-images-for-acf' ); ?></label>
					<input type="number" id="firepunch-webp" name="firepunch_settings[webp]" min="1" max="100" required value="<?php echo esc_attr( $settings['webp'] ); ?>"></p>
				<p><label for="firepunch-avif"><?php esc_html_e( 'AVIF quality', 'firepunch-images-for-acf' ); ?></label>
					<input type="number" id="firepunch-avif" name="firepunch_settings[avif]" min="1" max="100" required value="<?php echo esc_attr( $settings['avif'] ); ?>"></p>
				<fieldset>
					<legend><?php esc_html_e( 'Image sizes', 'firepunch-images-for-acf' ); ?></legend>
					<p><?php esc_html_e( 'The full size is always considered. Clear the first checkbox to use the selection below.', 'firepunch-images-for-acf' ); ?></p>
					<p><label><input type="checkbox" name="firepunch_settings[all_sizes]" value="1" <?php checked( null === $settings['sizes'] ); ?>>
						<?php esc_html_e( 'All registered sizes, including new ones', 'firepunch-images-for-acf' ); ?></label></p>
					<?php foreach ( get_intermediate_image_sizes() as $size ) : ?>
						<label style="display:inline-block;margin-right:1em;">
							<input type="checkbox" name="firepunch_settings[sizes][]" value="<?php echo esc_attr( $size ); ?>"
								<?php checked( in_array( $size, (array) $settings['sizes'], true ) ); ?>>
							<?php echo esc_html( $size ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<p><label><input type="checkbox" name="firepunch_settings[content]" value="1" <?php checked( $settings['content'] ); ?>>
					<?php esc_html_e( 'Optimize images in post content and ACF WYSIWYG fields', 'firepunch-images-for-acf' ); ?></label></p>
				<p><?php esc_html_e( 'Quality and size changes are applied to the library in the background. Developer filters take precedence.', 'firepunch-images-for-acf' ); ?></p>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Builds a small RGB PNG with no metadata or dependency on a specific image editor.
	 * An uncompressed IDAT leaves room for both encoders to make a smaller file.
	 */
	private function write_http_fixture( $path, $rgb ) {
		$chunk = static function ( $type, $data ) {
			return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		};
		$png = "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', 64, 64, 8, 2, 0, 0, 0 ) )
			. $chunk( 'IDAT', gzcompress( str_repeat( "\0" . str_repeat( $rgb, 64 ), 64 ), 0 ) )
			. $chunk( 'IEND', '' );

		return file_put_contents( $path, $png, LOCK_EX ) === strlen( $png );
	}

	private function with_http_fixture( $test, $source = 'png' ) {
		$uploads = wp_upload_dir();
		if ( $uploads['error'] ) {
			return new WP_Error( 'firepunch_uploads', __( 'The local uploads directory is unavailable.', 'firepunch-images-for-acf' ) );
		}

		$name  = 'firepunch-http-' . wp_generate_uuid4() . '.' . $source;
		$path  = trailingslashit( $uploads['path'] ) . $name;
		$url   = trailingslashit( $uploads['url'] ) . $name;
		$paths = array( $path, $path . '.webp', $path . '.avif' );

		try {
			if ( ! $this->is_inside_uploads( $path ) || ! wp_is_writable( $uploads['path'] ) ) {
				return new WP_Error( 'firepunch_fixture', __( 'Could not write the temporary image in uploads.', 'firepunch-images-for-acf' ) );
			}
			// Use a bundled JPEG so the source does not depend on the site's image editors.
			$jpeg    = __DIR__ . '/includes/http-test.jpg';
			$written = 'jpg' === $source
				? is_readable( $jpeg ) && copy( $jpeg, $path )
				: $this->write_http_fixture( $path, "\x12\x8c\xd4" );
			if ( ! $written ) {
				return new WP_Error( 'firepunch_fixture', __( 'Could not write the temporary image in uploads.', 'firepunch-images-for-acf' ) );
			}
			return $test( $path, $url );
		} finally {
			foreach ( $paths as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}
	}

	private function fetch_image_response( $url, $accept, $limit = 32768 ) {
		// The URL comes from WordPress uploads. Do not follow redirects or send credentials.
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 3,
				'redirection'         => 0,
				'limit_response_size' => $limit,
				'decompress'          => false,
				'headers'             => array( 'Accept' => $accept, 'Accept-Encoding' => 'identity' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$headers = array();
		foreach ( array( 'cache-control', 'vary', 'age', 'expires', 'etag', 'last-modified', 'x-cache', 'cf-cache-status' ) as $header ) {
			$value = wp_remote_retrieve_header( $response, $header );
			if ( $value ) {
				$headers[ $header ] = implode( ', ', (array) $value );
			}
		}
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'type'    => implode( ', ', (array) wp_remote_retrieve_header( $response, 'content-type' ) ),
			'headers' => $headers,
			'digest'  => hash( 'sha256', wp_remote_retrieve_body( $response ) ),
		);
	}

	public function run_http_test() {
		$report = array();
		foreach ( self::HTTP_TEST_SOURCES as $source ) {
			$report[ $source ] = $this->with_http_fixture(
				function ( $path, $url ) {
					$results = array();
					$bytes   = filesize( $path );
					foreach ( self::HTTP_TEST_FORMATS as $format ) {
						$mime    = 'image/' . $format;
						$variant = $path . '.' . $format;
						$encoded = $this->encode_variant( $path, $variant, $format, $this->get_variant_quality( $mime, $path ), $bytes, $skip_reason );
						if ( 0 === $encoded ) {
							$encoded = 'not_smaller' === $skip_reason
								? new WP_Error( 'firepunch_no_savings', __( 'Skipped because the variant was at least as large as the original.', 'firepunch-images-for-acf' ) )
								: new WP_Error( 'firepunch_encoder_unavailable', __( 'No available editor can encode this source to the requested format.', 'firepunch-images-for-acf' ) );
						}
						$results[ $format ] = array(
							'encoded' => $encoded,
							'http'    => is_wp_error( $encoded ) ? null : $this->test_http_variant( $variant, $url . '.' . $format, $mime ),
						);
					}
					return $results;
				},
				$source
			);
		}
		return $report;
	}

	private function test_http_variant( $path, $url, $mime ) {
		$digest = $this->file_digest( $path );
		$http   = $this->fetch_image_response( $url, $mime );
		if ( is_wp_error( $http ) ) {
			return $http;
		}

		$http['failure'] = '';
		if ( 200 !== $http['status'] ) {
			/* translators: %d is the HTTP status code. */
			$http['failure'] = sprintf( __( 'Unexpected HTTP status %d.', 'firepunch-images-for-acf' ), $http['status'] );
		} elseif ( $mime !== strtolower( trim( explode( ';', $http['type'], 2 )[0] ) ) ) {
			$http['failure'] = __( 'Unexpected Content-Type.', 'firepunch-images-for-acf' );
		} elseif ( $digest !== $http['digest'] ) {
			$http['failure'] = __( 'The response did not match the generated file.', 'firepunch-images-for-acf' );
		}
		return $http;
	}

	public function request_http_test() {
		$this->verify_admin_post( 'firepunch_http_test' );
		$results = $this->run_http_test();
		set_transient( 'firepunch_http_test_' . get_current_user_id(), array( 'tested_at' => time(), 'results' => $results ), 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( $this->settings_page_url( 'server' ) );
		exit;
	}

	private function verify_admin_post( $action ) {
		if ( ! current_user_can( 'manage_options' ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'firepunch-images-for-acf' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private function render_http_test() {
		$report    = get_transient( 'firepunch_http_test_' . get_current_user_id() );
		$report    = is_array( $report ) ? $report : array();
		$results   = $report['results'] ?? array();
		$tested_at = $report['tested_at'] ?? 0;
		?>
		<div class="card" style="max-width: 1080px;">
			<h2 id="firepunch-http-self-test"><?php esc_html_e( 'Image conversion and HTTP delivery', 'firepunch-images-for-acf' ); ?></h2>
			<p><?php esc_html_e( 'Test sample JPG and PNG images with your current conversion settings and public uploads URL.', 'firepunch-images-for-acf' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="firepunch_http_test">
				<?php wp_nonce_field( 'firepunch_http_test' ); ?>
				<?php submit_button( __( 'Run HTTP self-test', 'firepunch-images-for-acf' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php if ( $tested_at ) : ?>
				<p>
					<?php esc_html_e( 'Last test', 'firepunch-images-for-acf' ); ?>
					<time datetime="<?php echo esc_attr( wp_date( DATE_W3C, $tested_at ) ); ?>"><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $tested_at ) ); ?></time>
				</p>
			<?php endif; ?>
			<div role="region" aria-labelledby="firepunch-http-self-test" tabindex="0" style="overflow-x: auto; margin-top: 16px;">
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Conversion', 'firepunch-images-for-acf' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Generation', 'firepunch-images-for-acf' ); ?></th>
					<th scope="col"><?php esc_html_e( 'HTTP delivery', 'firepunch-images-for-acf' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( self::HTTP_TEST_SOURCES as $source ) : ?>
					<?php $source_results = $results[ $source ] ?? array(); ?>
					<?php foreach ( self::HTTP_TEST_FORMATS as $format ) : ?>
						<?php
						// An upload or fixture error affects both conversions from this source.
						$result  = is_wp_error( $source_results ) ? array( 'encoded' => $source_results ) : ( $source_results[ $format ] ?? array() );
						$encoded = $result['encoded'] ?? null;
						?>
						<tr>
							<th scope="row"><?php echo esc_html( strtoupper( $source ) . ' → ' . ( 'webp' === $format ? 'WebP' : 'AVIF' ) ); ?></th>
							<td>
								<?php if ( null === $encoded ) : ?>
									<?php esc_html_e( 'Not tested', 'firepunch-images-for-acf' ); ?>
								<?php elseif ( is_wp_error( $encoded ) ) : ?>
									<?php echo esc_html( $encoded->get_error_message() ); ?>
								<?php else : ?>
									<?php
									/* translators: %s is the size of the generated image. */
									echo esc_html( sprintf( __( 'Generated (%s)', 'firepunch-images-for-acf' ), size_format( $encoded ) ) );
									?>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( null === $encoded ) : ?>
									<?php esc_html_e( 'Not tested', 'firepunch-images-for-acf' ); ?>
								<?php else : ?>
									<?php $this->render_http_test_delivery( $result['http'] ?? null ); ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		</div>
		<?php
	}

	private function render_http_test_delivery( $http ) {
		if ( null === $http ) {
			esc_html_e( 'Not run', 'firepunch-images-for-acf' );
			return;
		}
		if ( is_wp_error( $http ) ) {
			esc_html_e( 'Unverified', 'firepunch-images-for-acf' );
			?>
			<details>
				<summary><?php esc_html_e( 'HTTP details', 'firepunch-images-for-acf' ); ?></summary>
				<p><?php echo esc_html( $http->get_error_message() ); ?></p>
			</details>
			<?php
			return;
		}

		if ( $http['failure'] ) {
			/* translators: %s is the reason HTTP delivery could not be verified. */
			echo esc_html( sprintf( __( 'Unverified. %s', 'firepunch-images-for-acf' ), $http['failure'] ) );
		} else {
			esc_html_e( 'Verified', 'firepunch-images-for-acf' );
		}
		?>
		<details>
			<summary><?php esc_html_e( 'HTTP details', 'firepunch-images-for-acf' ); ?></summary>
			<?php /* translators: %d is the HTTP status code. */ ?>
			<div><?php echo esc_html( sprintf( __( 'HTTP status %d', 'firepunch-images-for-acf' ), $http['status'] ) ); ?></div>
			<div><code>Content-Type</code> <?php echo esc_html( $http['type'] ?: '—' ); ?></div>
			<?php foreach ( $http['headers'] as $name => $value ) : ?>
				<div><code><?php echo esc_html( $name ); ?></code> <?php echo esc_html( $value ); ?></div>
			<?php endforeach; ?>
		</details>
		<?php
	}

	private function render_system_requirements() {
		$imagick_active = extension_loaded( 'imagick' ) && class_exists( 'Imagick' );
		$gd_active      = extension_loaded( 'gd' ) && function_exists( 'gd_info' );
		?>
		<div class="card" style="max-width: 1080px;">
			<h2><?php esc_html_e( 'System Requirements', 'firepunch-images-for-acf' ); ?></h2>
			<dl>
				<dt><strong><?php esc_html_e( 'PHP version', 'firepunch-images-for-acf' ); ?></strong></dt>
				<dd>
					<?php
					/* translators: %s is the current PHP version. */
					echo esc_html( sprintf( __( '%s installed. PHP 8.1 or later required.', 'firepunch-images-for-acf' ), PHP_VERSION ) );
					?>
				</dd>
				<dt><strong><?php esc_html_e( 'ImageMagick (Imagick)', 'firepunch-images-for-acf' ); ?></strong></dt>
				<dd><span aria-hidden="true"><?php echo esc_html( $imagick_active ? '✅' : '❌' ); ?></span> <?php echo $imagick_active ? esc_html__( 'Active', 'firepunch-images-for-acf' ) : esc_html__( 'Inactive', 'firepunch-images-for-acf' ); ?></dd>
				<dt><strong><?php esc_html_e( 'GD Library', 'firepunch-images-for-acf' ); ?></strong></dt>
				<dd><span aria-hidden="true"><?php echo esc_html( $gd_active ? '✅' : '❌' ); ?></span> <?php echo $gd_active ? esc_html__( 'Active', 'firepunch-images-for-acf' ) : esc_html__( 'Inactive', 'firepunch-images-for-acf' ); ?></dd>
			</dl>
		</div>
		<?php
	}

	/**
	 * Add the plugin settings page under the Settings menu.
	 */
	public function add_diagnostic_page() {
		add_options_page(
			__( 'FirePunch', 'firepunch-images-for-acf' ),
			__( 'FirePunch', 'firepunch-images-for-acf' ),
			'manage_options',
			'firepunch-images-for-acf',
			array( $this, 'render_diagnostic_page' )
		);
	}

	/**
	 * Render the settings navigation and the selected tab.
	 */
	public function render_diagnostic_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tabs = array(
			'settings' => __( 'Settings', 'firepunch-images-for-acf' ),
			'library'  => __( 'Media Library', 'firepunch-images-for-acf' ),
			'server'   => __( 'Server', 'firepunch-images-for-acf' ),
			'guide'    => __( 'Guide', 'firepunch-images-for-acf' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This parameter only selects the displayed tab.
		$tab        = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$active_tab = isset( $tabs[ $tab ] ) ? $tab : 'settings';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'FirePunch', 'firepunch-images-for-acf' ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'FirePunch settings', 'firepunch-images-for-acf' ); ?>">
				<?php foreach ( $tabs as $tab => $label ) : ?>
					<a href="<?php echo esc_url( $this->settings_page_url( $tab ) ); ?>"
						class="nav-tab<?php echo $active_tab === $tab ? ' nav-tab-active' : ''; ?>"
						<?php if ( $active_tab === $tab ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			switch ( $active_tab ) {
				case 'library':
					$this->render_library_conversion();
					break;
				case 'server':
					$this->render_server_tab();
					break;
				case 'guide':
					$this->render_guide();
					break;
				default:
					$this->render_settings();
					break;
			}
			?>
		</div>
		<?php
	}

	private function render_server_tab() {
		$this->render_system_requirements();
		$this->render_server_delivery();
		$this->render_http_test();
	}

	private function render_guide() {
		?>
            <div class="card" style="max-width: 1080px; margin-top: 24px; border-radius: 16px;">
               <h2 class="title" style="margin-top: 6px; margin-bottom: 8px;"><?php esc_html_e( '👀 How to manually verify generated files', 'firepunch-images-for-acf' ); ?></h2>
               <div style="margin-top: 0px; margin-bottom: 16px; color: #646970;">
                  <ol>
                     <li>
                        <?php esc_html_e( 'Upload an image in the media library.', 'firepunch-images-for-acf' ); ?>
                     </li>
                     <li>
                        <?php esc_html_e( 'To see the image, paste its URL into a new browser tab. For example:', 'firepunch-images-for-acf' ); ?>
                        <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #72aee6; overflow-x: auto; font-family: monospace; direction: ltr;"><code>https://example.com/wp-content/uploads/immagine.jpg</code></pre>
                     </li>
                     <li>
                        <?php esc_html_e( 'Check the selected image URL in the browser’s Network panel. For picture markup, these are typical variant URLs. FirePunch uses a unique filename when the usual name is occupied.', 'firepunch-images-for-acf' ); ?>
                        <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #72aee6; overflow-x: auto; font-family: monospace; direction: ltr;"><code>https://example.com/wp-content/uploads/immagine.jpg.avif
https://example.com/wp-content/uploads/immagine.jpg.webp</code></pre>
                     </li>
                  </ol>
               </div>
			   </div>


            <div class="card" style="max-width: 1080px; margin-top: 24px; border-radius: 16px;">
               <h2 class="title" style="margin-top: 6px; margin-bottom: 8px;"><?php esc_html_e( '🧑‍💻 How to use in ACF based WP custom theme development', 'firepunch-images-for-acf' ); ?></h2>
               <p style="margin-top: 0px; margin-bottom: 16px; color: #646970;">
                  <?php echo wp_kses_post( __( 'The plugin provides a global function <code>firepunch_img()</code> designed to integrate, inside a <code>&lt;picture&gt;</code> HTML tag, the next-gen format images (with fallbacks to standard formats) from an ACF image field.', 'firepunch-images-for-acf' ) ); ?>
               </p>

               <?php
               // youtube-nocookie.com evita i cookie di tracciamento di Google prima che
               // l'utente avvii il video, loading="lazy" rimanda la richiesta al momento in
               // cui il riquadro entra nel viewport e referrerpolicy limita i dati inviati.
               ?>
               <div class="video-container" style="position: relative; padding-bottom: 56.25%; height: 0; overflow: hidden; max-width: 100%; border-radius: 8px;">
                  <iframe
                        src="https://www.youtube-nocookie.com/embed/oEg8D7W3K1U"
                        title="FirePunch Tutorial"
                        loading="lazy"
                        referrerpolicy="strict-origin-when-cross-origin"
                        style="position: absolute; top: 0; left: 0; width: 100%; height: 100%; border: 0;"
                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                        allowfullscreen>
                  </iframe>
               </div>
               
               <hr style="border: 0; border-top: 1px solid #f0f0f1; margin: 15px 0;">

               <h3 style="font-size: 1.1em; margin-bottom: 5px;">1. <?php esc_html_e( 'ACF Standard example', 'firepunch-images-for-acf' ); ?></h3>
               <p style="margin-top: 0; color: #646970;"><?php esc_html_e( 'Use this approach to retrieve a specific ACF image field, while maintaining a fallback in case the plugin is uninstalled.', 'firepunch-images-for-acf' ); ?></p>
               <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #3582c4; overflow-x: auto; font-family: monospace; direction: ltr;"><code>&lt;figure&gt;
   &lt;?php if($acf_img_field): ?&gt;
      &lt;?php if ( function_exists('firepunch_img') ) {
         $img_id = $acf_img_field['ID']; 
         echo firepunch_img($img_id);
      } else { ?&gt;
         &lt;img src="&lt;?php echo esc_url($acf_img_field['url']); ?&gt;" alt="&lt;?php echo esc_attr( $acf_img_field['alt'] ); ?&gt;" /&gt;
      &lt;?php } ?&gt;
   &lt;?php endif; ?&gt;
&lt;/figure&gt;</code></pre>

               <hr style="border: 0; border-top: 1px solid #f0f0f1; margin: 15px 0;">

               <h3 style="font-size: 1.1em; margin-top: 20px; margin-bottom: 5px;">2. <?php esc_html_e( 'ACF example with Specific Size and Lazy Loading', 'firepunch-images-for-acf' ); ?></h3>
               <p style="margin-top: 0; color: #646970;"><?php esc_html_e( 'Use this approach to request a specific image size (e.g., large) while also enabling native lazy loading.', 'firepunch-images-for-acf' ); ?></p>
               <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #3582c4; overflow-x: auto; font-family: monospace; direction: ltr;"><code>&lt;figure&gt;
   &lt;?php if($acf_img_field): ?&gt;
      &lt;?php if ( function_exists('firepunch_img') ) {
         $img_id = $acf_img_field['ID']; 
         echo firepunch_img($img_id, 'large', 'lazy');
      } else { ?&gt;
         &lt;img loading="lazy" src="&lt;?php echo esc_url($acf_img_field['url']); ?&gt;" alt="&lt;?php echo esc_attr( $acf_img_field['alt'] ); ?&gt;" /&gt;
      &lt;?php } ?&gt;
   &lt;?php endif; ?&gt;
&lt;/figure&gt;</code></pre>

               <hr style="border: 0; border-top: 1px solid #f0f0f1; margin: 15px 0;">

               <h3 style="font-size: 1.1em; margin-top: 20px; margin-bottom: 5px;">3. <?php esc_html_e( 'WordPress Native Example (Automatic Integration)', 'firepunch-images-for-acf' ); ?></h3>
               <p style="margin-top: 0; color: #646970;"><?php esc_html_e( 'Use this approach if you prefer core WordPress functions. The plugin automatically intercepts and rewrites the output into a picture tag with no extra checks needed.', 'firepunch-images-for-acf' ); ?></p>
               <pre style="background: #f6f7f7; padding: 15px; border-left: 4px solid #3582c4; overflow-x: auto; font-family: monospace; direction: ltr;"><code>&lt;figure&gt;
   &lt;?php if ( ! empty( $attachment_id ) ) {
      echo wp_get_attachment_image( $attachment_id, 'large', false, array( 'loading' => 'lazy' ) );
   } ?&gt;
&lt;/figure&gt;</code></pre>
            </div>
		<?php
	}
}

// Instantiate singleton.
MB_AVIF_WebP_Optimizer::get_instance();

register_deactivation_hook( __FILE__, array( 'MB_AVIF_WebP_Optimizer', 'on_deactivate' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'firepunch convert', array( MB_AVIF_WebP_Optimizer::get_instance(), 'cli_convert' ) );
}

/**
 * Global helper function for templates.
 *
 * Renders the HTML with picture tags (benefitting from filter rewrite).
 *
 * Nome canonico, correttamente prefissato: il prefisso wp_ è riservato al core di
 * WordPress e le linee guida di WordPress.org ne vietano l'uso ai plugin, perché una
 * futura funzione wp_avif_img() nel core entrerebbe in collisione con la nostra.
 * wp_avif_img() resta disponibile come alias retrocompatibile.
 *
 * @param int          $attachment_id The attachment ID.
 * @param string|array $size          The image size. Default 'full'.
 * @param mixed        $attr          Image attributes array, or 'lazy' / 'eager'.
 * @return string Image HTML wrapped in <picture>.
 */
if ( ! function_exists( 'firepunch_img' ) ) {
	function firepunch_img( $attachment_id, $size = 'full', $attr = '' ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return '';
		}

		// Shortcut se viene passato 'lazy' o 'eager' direttamente come size
		if ( $size === 'lazy' || $size === 'eager' ) {
			$attr = $size;
			$size = 'full';
		}

		// Convertiamo sempre in array per una gestione unificata
		if ( ! is_array( $attr ) ) {
			$attr_val = $attr;
			$attr = array();
			if ( $attr_val === true || $attr_val === 'lazy' ) {
				$attr['loading'] = 'lazy';
			} elseif ( $attr_val === false || $attr_val === 'eager' ) {
				$attr['loading'] = 'eager';
			}
		}

		// Verifichiamo se l'utente ha passato una sua classe custom
		$has_custom_class = isset( $attr['class'] );

		// Se non c'è una classe custom, impostiamo un placeholder per sovrascrivere 
		// le classi fastidiose generate di default da WP (es. attachment-full)
		if ( ! $has_custom_class ) {
			$attr['class'] = 'mb-remove-class-placeholder';
		}

		$html = wp_get_attachment_image( $attachment_id, $size, false, $attr );

		// Rimuoviamo completamente l'attributo usando il placeholder
		if ( ! $has_custom_class ) {
			$html = str_replace( ' class="mb-remove-class-placeholder"', '', $html );
		}

		return $html;
	}
}

/**
 * Backwards-compatible alias of firepunch_img().
 *
 * Mantenuto per non rompere i temi che lo usano già: la documentazione pubblica del
 * plugin lo indica da sempre. Il nome canonico è firepunch_img().
 *
 * @param int          $attachment_id The attachment ID.
 * @param string|array $size          The image size. Default 'full'.
 * @param mixed        $attr          Image attributes array, or 'lazy' / 'eager'.
 * @return string Image HTML wrapped in <picture>.
 */
if ( ! function_exists( 'wp_avif_img' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
	function wp_avif_img( $attachment_id, $size = 'full', $attr = '' ) {
		return firepunch_img( $attachment_id, $size, $attr );
	}
}
