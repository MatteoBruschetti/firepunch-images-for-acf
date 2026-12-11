#!/usr/bin/env bash
# Run only against the disposable Compose lab after smoke.sh seeded it.
set -euo pipefail

cd "$(dirname "$0")"
work=$(mktemp -d)
id=
saved_settings=
apache="http://$(docker compose port wordpress 80)"
nginx="http://$(docker compose port nginx 80)"
cache="http://$(docker compose port nginx 81)"

wp() {
	docker compose exec -T --user www-data wordpress wp "$@"
}

control() {
	wp eval-file - "$@" < server-control.php
}

reload_nginx() {
	docker compose exec -T nginx sh -ec 'nginx -t && nginx -s reload'
}

cleanup() {
	control wordpress off || true
	if [[ -n "$id" ]]; then
		wp post delete "$id" --force >/dev/null || true
	fi
	if [[ -n "$saved_settings" ]]; then
		wp option update firepunch_settings "$saved_settings" --format=json >/dev/null
	else
		wp option delete firepunch_settings >/dev/null 2>&1 || true
	fi
	docker compose exec -T nginx rm -f /etc/nginx/firepunch/images.conf
	reload_nginx
	rm -rf "$work"
}
trap cleanup EXIT

request() {
	local origin=$1 path=$2 accept=$3 type=$4
	local response
	response=$(curl --fail --silent --show-error --max-time 10 -D "$work/headers" -o "$work/body" \
		-H "Accept: $accept" -w '%{http_code} %{content_type}' "$origin$path")
	if [[ "$response" != "200 image/$type" ]]; then
		echo "$origin$path with $accept returned $response; expected 200 image/$type" >&2
		exit 1
	fi
	tr -d '\r' < "$work/headers" > "$work/headers.txt"
	grep -Ei '^vary:.*(^|[ ,])accept([ ,]|$)' "$work/headers.txt" >/dev/null
	grep -Ei '^cache-control:.*no-store' "$work/headers.txt" >/dev/null
	if [[ "$origin" == "$cache" ]]; then
		grep -Ei '^x-cache: MISS$' "$work/headers.txt" >/dev/null
	fi
	echo "$origin$path with $accept → $response"
}

wait_for_index() {
	local until=$((SECONDS + 90))
	until control wordpress indexed "$id"; do
		if (( SECONDS >= until )); then
			echo "Timed out waiting for the worker to index attachment $id" >&2
			exit 1
		fi
		sleep 2
	done
}

saved_settings=$(wp option get firepunch_settings --format=json 2>/dev/null || true)
wp option update firepunch_settings '{"webp":82,"avif":60,"sizes":null,"content":true}' --format=json >/dev/null
source=$(wp eval 'echo get_attached_file( get_option( "firepunch_demo_attachments" )[0] );')
control wordpress off
rules_before=$(control wordpress rules_hash)
control wordpress apache
id=$(wp media import "$source" --porcelain)
wp firepunch convert --ids="$id" || true
wait_for_index
full=$(control wordpress path "$id" full)
thumb=$(control wordpress path "$id" thumbnail)
smallest=$(control wordpress smallest "$id")
request "$apache" "$full" 'image/avif,image/webp' "$smallest"
request "$apache" "$full" 'image/avif;q=0,image/webp' webp
request "$apache" "$full" 'image/webp;q=0.5,image/avif' avif
request "$apache" "$full" 'image/avif;q=0.5,image/webp' webp
request "$apache" "$full" 'image/avif;q=0,image/webp;q=0' jpeg
control wordpress off
test "$(control wordpress rules_hash)" = "$rules_before"

# Actual nginx configuration, including a deliberately broken caching proxy.
docker compose exec -T nginx mkdir -p /etc/nginx/firepunch
control nginx snippet | sed 's@unix:/run/php/php-fpm.sock@php-fpm:9000@' \
	| docker compose exec -T nginx sh -ec 'cat > /etc/nginx/firepunch/images.conf'
reload_nginx
control nginx:81 nginx
for origin in "$nginx" "$cache"; do
	request "$origin" "$full" 'image/avif,image/webp' "$smallest"
	request "$origin" "$full" 'image/avif;q=0,image/webp' webp
	request "$origin" "$full" 'image/jpeg' jpeg
	request "$origin" "$full" 'image/avif,image/webp' "$smallest"
done

request "$cache" "$thumb" 'image/webp' webp
wp option update firepunch_settings '{"webp":82,"avif":60,"sizes":["medium"],"content":true}' --format=json >/dev/null
request "$cache" "$thumb" 'image/webp' jpeg

control wordpress remove_webp "$id"
request "$cache" "$full" 'image/webp' jpeg
request "$cache" "$full" 'image/avif' avif
control wordpress replace "$id"
expected=$(control wordpress digest "$id")
request "$cache" "$full" 'image/avif,image/webp' jpeg
test "$(shasum -a 256 "$work/body" | cut -d ' ' -f 1)" = "$expected"
wp firepunch convert --ids="$id" || true
wait_for_index
smallest=$(control wordpress smallest "$id")
request "$cache" "$full" 'image/avif,image/webp' "$smallest"

if control nginx:82 nginx > "$work/failed"; then
	echo 'An unsafe cache was accepted.' >&2
	exit 1
fi
grep '"mode":""' "$work/failed"
grep -Ei 'cache|MIME type|image bytes' "$work/failed" >/dev/null
test "$(control wordpress rules_hash)" = "$rules_before"
response=$(curl --fail --silent --show-error --max-time 10 -o /dev/null -H 'Accept: image/avif' -w '%{content_type}' "$nginx$full")
test "$response" = image/jpeg
echo 'The unsafe cache left server delivery disabled; direct delivery was restored.'
