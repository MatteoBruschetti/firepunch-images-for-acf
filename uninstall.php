<?php
/**
 * Removes FirePunch queue data when the plugin is deleted.
 *
 * @package FirePunch
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$firepunch_uninstall_site = static function () {
	global $wpdb;
	foreach ( array( 'firepunch_process_queue', 'firepunch_wake_queue', 'mb_avif_webp_generate_variants', 'firepunch_recover_stalled_variants' ) as $hook ) {
		wp_unschedule_hook( $hook );
		if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
			as_unschedule_all_actions( $hook );
		}
	}
	foreach ( array( '_firepunch', '_firepunch_pending', '_firepunch_attempts' ) as $key ) {
		delete_post_meta_by_key( $key );
	}
	delete_option( 'firepunch_library_scan' );
	delete_transient( 'firepunch_library_status' );
	delete_option( 'firepunch_library_counts_revision' );
	delete_option( 'firepunch_worker_last_completed' );
	delete_option( 'firepunch_settings' );
	$firepunch_server = get_option( 'firepunch_server_delivery', array() );
	if ( ! empty( $firepunch_server['dir'] ) && ! is_link( $firepunch_server['dir'] ) ) {
		$firepunch_marker = $firepunch_server['dir'] . '/.firepunch-server';
		if ( is_file( $firepunch_marker ) ) {
			wp_delete_file( $firepunch_marker );
		}
	}
	delete_option( 'firepunch_server_delivery' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall all private URL index keys in one operation.
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->postmeta WHERE meta_key LIKE %s", $wpdb->esc_like( '_firepunch_url_' ) . '%' ) );
	delete_transient( 'mb_avif_webp_last_scheduled' );
};

if ( ! is_multisite() ) {
	$firepunch_uninstall_site();
	return;
}

$firepunch_offset = 0;
do {
	$firepunch_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 100,
			'offset' => $firepunch_offset,
		)
	);
	foreach ( $firepunch_sites as $firepunch_site ) {
		switch_to_blog( $firepunch_site );
		try {
			$firepunch_uninstall_site();
		} finally {
			restore_current_blog();
		}
	}
	$firepunch_offset += 100;
} while ( count( $firepunch_sites ) === 100 );
