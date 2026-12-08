#!/usr/bin/env bash
# Run against the disposable Compose environment, with or without Action Scheduler.
set -euo pipefail

cd "$(dirname "$0")"

scheduler=${1:-wp-cron}
case "$scheduler" in
	wp-cron|action-scheduler) ;;
	*) echo "Usage: $0 [wp-cron|action-scheduler]" >&2; exit 2 ;;
esac

wp() {
	docker compose exec -T --user www-data wordpress wp --url="$apache" "$@"
}

apache="http://$(docker compose port wordpress 80)"
nginx="http://$(docker compose port nginx 80)"

if ! wp core is-installed; then
	password=$(docker compose exec -T wordpress php -r 'echo bin2hex(random_bytes(16));')
	wp core install --url="$apache" --title='FirePunch test' --admin_user=admin \
		--admin_password="$password" --admin_email=admin@example.test --skip-email
fi

docker compose exec -T --user www-data wordpress sh -ec '
	mkdir -p wp-content/mu-plugins
	if [ ! -e wp-content/plugins/firepunch-images-for-acf ]; then
		ln -s /opt/firepunch/plugin wp-content/plugins/firepunch-images-for-acf
	fi
'
if ! wp plugin is-active firepunch-images-for-acf; then
	wp plugin activate firepunch-images-for-acf
fi

if [[ "$scheduler" == action-scheduler ]]; then
	if ! wp plugin is-installed action-scheduler; then
		version=$(wp eval 'echo version_compare( get_bloginfo( "version" ), "6.5", ">=" ) ? "3.9.3" : "3.8.2";')
		wp plugin install action-scheduler --version="$version"
	fi
	wp plugin activate action-scheduler
elif wp plugin is-active action-scheduler; then
	wp plugin deactivate action-scheduler
fi

if ! wp option get firepunch_demo_attachments >/dev/null 2>&1; then
	docker compose exec -T --user www-data wordpress php /opt/firepunch/seed-demo.php /var/www/html
fi

last_action=0
if [[ "$scheduler" == action-scheduler ]]; then
	last_action=$(wp eval '
		$actions = as_get_scheduled_actions(
			array( "hook" => "firepunch_wake_queue", "status" => "complete", "orderby" => "action_id", "order" => "DESC", "per_page" => 1 ),
			"ids"
		);
		echo $actions ? reset( $actions ) : 0;
	')
fi

source=$(wp eval 'echo get_attached_file( get_option( "firepunch_demo_attachments" )[0] );')
id=$(wp media import "$source" --porcelain)
trap 'wp post delete "$id" --force >/dev/null' EXIT
url=$(wp eval-file - "$id" <<'PHP'
<?php echo wp_get_attachment_url( (int) $args[0] );
PHP
)
path=${url#"$apache"}
if [[ "$path" != /wp-content/uploads/* ]]; then
	echo "Unexpected attachment URL: $url" >&2
	exit 1
fi

formats=(webp)
if [[ "$(wp eval 'echo wp_image_editor_supports( array( "mime_type" => "image/avif" ) ) ? "yes" : "no";')" == yes ]]; then
	formats+=(avif)
fi

attachment_ready() {
	wp eval-file - "$id" "$scheduler" "$last_action" "${formats[@]}" <<'PHP'
<?php
$id = (int) $args[0];
$meta = get_post_meta( $id, '_wp_attachment_metadata', true );
$state = get_post_meta( $id, '_firepunch', true );
if ( 'done' !== ( $state['status'] ?? '' ) ) {
	exit( 1 );
}
foreach ( array_slice( $args, 3 ) as $format ) {
	if ( empty( $state['files'][ $meta['file'] ][ $format ] ) ) {
		exit( 1 );
	}
}
if ( 'action-scheduler' === $args[1] ) {
	$actions = as_get_scheduled_actions( array(
		'hook'     => 'firepunch_wake_queue',
		'status'   => 'complete',
		'orderby'  => 'action_id',
		'order'    => 'DESC',
		'per_page' => 1,
	), 'ids' );
	if ( ! $actions || reset( $actions ) <= (int) $args[2] ) {
		exit( 1 );
	}
}
PHP
}

deadline=$((SECONDS + 120))
until attachment_ready; do
	if (( SECONDS >= deadline )); then
		echo "$scheduler did not finish converting attachment $id" >&2
		exit 1
	fi
	sleep 3
done

for server in "$apache" "$nginx"; do
	for format in "${formats[@]}"; do
		response=$(curl --fail --silent --show-error --max-time 10 --output /dev/null \
			--write-out '%{http_code} %{content_type}' "$server$path.$format")
		if [[ "$response" != "200 image/$format" ]]; then
			echo "$server$path.$format returned $response" >&2
			exit 1
		fi
		echo "$server$path.$format → $response"
	done
done

echo "$scheduler completed for an uploaded image."
