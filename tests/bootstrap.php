<?php
/**
 * PHPUnit bootstrap: carica il WordPress installato da tests/bin/install-wp.sh.
 *
 * PHPUnit include questo file dentro un metodo: le variabili globali che wp-config.php
 * assegna a livello di file vanno dichiarate qui, altrimenti resterebbero locali.
 */

global $table_prefix;

$firepunch_wp_dir = getenv( 'WP_TEST_DIR' ) ? getenv( 'WP_TEST_DIR' ) : dirname( __DIR__ ) . '/.wp-test';
$firepunch_wp     = $firepunch_wp_dir . '/wordpress/wp-load.php';

if ( ! file_exists( $firepunch_wp ) ) {
	fwrite( STDERR, "WordPress di test mancante: esegui prima tests/bin/install-wp.sh\n" );
	exit( 1 );
}

require $firepunch_wp;
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/image-edit.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

// Il core carica le classi degli editor solo dentro wp_get_image_editor(): i test le
// usano prima, per verificare il supporto dei formati.
require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
