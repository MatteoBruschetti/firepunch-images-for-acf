#!/usr/bin/env bash
#
# Installa un WordPress usa e getta per i test, con SQLite al posto di MySQL:
# nessun database server richiesto, gira uguale in locale e in CI.
#
# Uso: tests/bin/install-wp.sh [versione-wordpress]   (default: latest)
# La cartella di destinazione è .wp-test/ nella root del plugin, o $WP_TEST_DIR.

set -euo pipefail

WP_VERSION="${1:-latest}"
SQLITE_VERSION="3.2.0"

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DIR="${WP_TEST_DIR:-$ROOT/.wp-test}"
WP="$DIR/wordpress"

rm -rf "$DIR"
mkdir -p "$DIR/download"

if [ "$WP_VERSION" = "latest" ]; then
	WP_URL="https://wordpress.org/latest.zip"
else
	WP_URL="https://wordpress.org/wordpress-$WP_VERSION.zip"
fi

curl -sSfL -o "$DIR/download/wordpress.zip" "$WP_URL"
curl -sSfL -o "$DIR/download/sqlite.zip" "https://downloads.wordpress.org/plugin/sqlite-database-integration.$SQLITE_VERSION.zip"

unzip -q "$DIR/download/wordpress.zip" -d "$DIR"
unzip -q "$DIR/download/sqlite.zip" -d "$WP/wp-content/plugins/"

# Drop-in del database: db.copy contiene due segnaposto da sostituire con i path reali.
SQLITE_DIR="$WP/wp-content/plugins/sqlite-database-integration"
sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$SQLITE_DIR#g" \
	-e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#g" \
	"$SQLITE_DIR/db.copy" > "$WP/wp-content/db.php"

cat > "$WP/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', '' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', '' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
define( 'DB_DIR', __DIR__ . '/wp-content/database/' );
define( 'DB_FILE', 'wordpress.sqlite' );

$table_prefix = 'wp_';

define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', dirname( __DIR__ ) . '/debug.log' );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );

$_SERVER['HTTP_HOST']   = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once ABSPATH . 'wp-settings.php';
PHP

# Il plugin viene caricato come mu-plugin direttamente dal working tree.
mkdir -p "$WP/wp-content/mu-plugins"
php -r 'echo "<?php\nrequire " . var_export( $argv[1], true ) . ";\n";' \
	"$ROOT/firepunch-images-for-acf.php" > "$WP/wp-content/mu-plugins/firepunch-images-for-acf.php"

php -r '
	define( "WP_INSTALLING", true );
	require $argv[1] . "/wp-load.php";
	require_once ABSPATH . "wp-admin/includes/upgrade.php";
	$result = wp_install( "FirePunch tests", "admin", "admin@example.test", false, "", wp_generate_password() );
	if ( is_wp_error( $result ) ) {
		fwrite( STDERR, $result->get_error_message() . "\n" );
		exit( 1 );
	}
	update_option( "siteurl", "http://example.test" );
	update_option( "home", "http://example.test" );
' "$WP"

echo "WordPress $WP_VERSION installed in $WP"
