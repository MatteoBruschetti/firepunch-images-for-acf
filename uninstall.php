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
	delete_option( 'firepunch_settings' );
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
