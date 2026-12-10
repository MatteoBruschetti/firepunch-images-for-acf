#!/usr/bin/env bash
set -euo pipefail

missing=()
for name in STAGING_SSH_KEY STAGING_SSH_KNOWN_HOSTS STAGING_HOST STAGING_PORT \
	STAGING_SSH_USER STAGING_WP_PATH STAGING_URL; do
	if [[ -z "${!name:-}" ]]; then missing+=("$name"); fi
done
if (( ${#missing[@]} )); then
	echo "::error::Missing configuration in GitHub environment staging: ${missing[*]}"
	exit 1
fi
if [[ ! "$EXPECTED_VERSION" =~ ^[0-9][0-9A-Za-z.+_-]*$ || "$STAGING_WP_PATH" != /* ||
	! "$STAGING_URL" =~ ^https?://[^[:space:]\?\#]+$ || ! "$STAGING_PORT" =~ ^[0-9]{1,5}$ ]] ||
	(( 10#$STAGING_PORT < 1 || 10#$STAGING_PORT > 65535 )); then
	echo '::error::Invalid expected version, WordPress path, staging URL or SSH port.'
	exit 1
fi

cd "$(dirname "$0")"
umask 077
work=$(mktemp -d)
remote_dir=
active_theme=
skip_themes=
if [[ "${PREVIEW_BLOCK_THEME:-false}" == true ]]; then
	skip_themes=--skip-themes
fi
token="firepunch-smoke-$(openssl rand -hex 12)"
printf '%s\n' "$STAGING_SSH_KEY" > "$work/key"
printf '%s\n' "$STAGING_SSH_KNOWN_HOSTS" > "$work/known_hosts"
unset STAGING_SSH_KEY STAGING_SSH_KNOWN_HOSTS

ssh_staging() {
	ssh -F /dev/null -T -p "$STAGING_PORT" -l "$STAGING_SSH_USER" \
		-i "$work/key" -o BatchMode=yes -o IdentitiesOnly=yes -o ConnectTimeout=15 \
		-o ServerAliveInterval=10 -o ServerAliveCountMax=2 \
		-o StrictHostKeyChecking=yes -o GlobalKnownHostsFile=/dev/null \
		-o "UserKnownHostsFile=$work/known_hosts" -- "$STAGING_HOST" "$1"
}

remote() {
	ssh_staging "set -eu
		wp_path=\$(printf '%s' '$wp_path' | base64 -d)
		site_url=\$(printf '%s' '$site_url' | base64 -d)
		work=\$(printf '%s' '$remote_dir' | base64 -d)
		wp_at_site() {
			wp --path=\"\$wp_path\" --url=\"\$site_url\" \"\$@\"
		}
		wp_test() {
			wp_at_site $skip_themes eval-file \"\$work/smoke.php\" \\
				\"\$1\" '$token' '$EXPECTED_VERSION' \"\$site_url\"
		}
		$1"
}

cleanup() {
	local result=$?
	if [[ -n "$remote_dir" ]]; then
		if remote 'status=0
			if [ -f "$work/smoke.php" ]; then wp_test cleanup || status=1; fi
			if [ -f "$work/remove-preview-theme" ] && wp_at_site theme is-installed twentytwentyfive; then
				wp_at_site theme delete twentytwentyfive || status=1
			fi
			if [ "$status" = 0 ]; then rm -rf "$work"; fi
			exit "$status"'; then
			echo '- Contenuti temporanei di questo collaudo rimossi.' >> "$GITHUB_STEP_SUMMARY"
		else
			echo "::error::Cleanup failed for $token. See the run log for the test content IDs."
			printf -- '- Pulizia incompleta per `%s`.\n' "$token" >> "$GITHUB_STEP_SUMMARY"
			result=1
		fi
		if [[ -n "$active_theme" ]]; then
			if [[ $(remote 'wp_at_site option get stylesheet') == "$active_theme" ]]; then
				printf -- '- Tema attivo dello staging confermato dopo la pulizia `%s`.\n' "$active_theme" | tee -a "$GITHUB_STEP_SUMMARY"
			else
				echo '::error::The original staging theme could not be confirmed after cleanup.'
				result=1
			fi
		fi
	fi
	rm -rf "$work"
	exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

printf '### FirePunch staging smoke test\n\n- Sito <%s>\n- Collaudo `%s`\n' \
	"$STAGING_URL" "$token" >> "$GITHUB_STEP_SUMMARY"

# Large, unique originals give the encoders enough room to save bytes.
convert -size 640x480 gradient:'#133d5e-#efa78c' -seed 42 +noise Gaussian -strip -quality 100 "$work/photo.jpg"
convert -size 640x480 gradient:'#143d5e-#7fd899' -alpha set -channel A -evaluate set 75% +channel \
	-strip -define png:compression-level=0 "PNG32:$work/transparent.png"

wp_path=$(printf '%s' "$STAGING_WP_PATH" | base64 -w0)
site_url=$(printf '%s' "$STAGING_URL" | base64 -w0)
temp_path=$(ssh_staging "umask 077; mktemp -d /tmp/$token.XXXXXXXX")
if [[ ! "$temp_path" =~ ^/tmp/$token\.[a-zA-Z0-9]{8}$ ]]; then
	echo '::error::SSH did not return a remote temporary directory.'
	exit 1
fi
remote_dir=$(printf '%s' "$temp_path" | base64 -w0)
tar -c -f - smoke.php -C "$work" photo.jpg transparent.png | remote 'tar -xf - -C "$work"'
if [[ -n "$skip_themes" ]]; then
	active_theme=$(remote 'wp_at_site option get stylesheet')
	if ! remote 'wp_at_site theme is-installed twentytwentyfive'; then
		curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' \
			--max-time 60 --output "$work/twentytwentyfive.zip" https://downloads.wordpress.org/theme/twentytwentyfive.zip
		remote 'cat > "$work/twentytwentyfive.zip"
			if ! wp_at_site theme is-installed twentytwentyfive; then
				touch "$work/remove-preview-theme"
				wp_at_site theme install "$work/twentytwentyfive.zip"
			fi' < "$work/twentytwentyfive.zip"
	fi
fi
remote 'wp_test create'
if [[ -n "$skip_themes" ]]; then
	remote 'wp_test preview'
fi
printf -- '- FirePunch `%s` attivo. Import JPEG e PNG e creazione della pagina Gutenberg riusciti.\n' \
	"$EXPECTED_VERSION" | tee -a "$GITHUB_STEP_SUMMARY"

deadline=$((SECONDS + 300))
while true; do
	if remote 'wp_test status' > "$work/manifest.json"; then
		break
	else
		status=$?
	fi
	if (( status != 75 )); then exit "$status"; fi
	if (( SECONDS >= deadline )); then
		echo "::error::The configured queue did not finish within 300 seconds for $token."
		exit 1
	fi
	# A normal page request lets WP-Cron spawn if the site uses it. No CLI conversion.
	curl --fail --silent --show-error --max-time 10 --output /dev/null \
		"${STAGING_URL%/}/?firepunch-smoke=$token-$SECONDS"
	sleep 8
done
echo '- Coda completata. Entrambi gli allegati hanno varianti AVIF e WebP a dimensione piena.' | tee -a "$GITHUB_STEP_SUMMARY"
python3 verify-http.py "$STAGING_URL" "$work/manifest.json" | tee -a "$GITHUB_STEP_SUMMARY"
