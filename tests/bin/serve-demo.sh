#!/usr/bin/env bash
# Avvia un WordPress usa e getta per ispezionare le immagini generate da FirePunch.

set -euo pipefail

cd "$(dirname "$0")/../.."

WP_TEST_DIR=.wp-demo WP_TEST_URL=http://localhost:8889 tests/bin/install-wp.sh
php tests/bin/seed-demo.php .wp-demo/wordpress

exec php -S localhost:8889 -t .wp-demo/wordpress
