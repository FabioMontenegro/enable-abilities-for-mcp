#!/bin/bash
# Shared settings for the e2e scripts. Values come from tests/e2e/config.sh
# (copy config.example.sh; it is gitignored) or from the environment.
E2E_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
[ -f "$E2E_DIR/config.sh" ] && . "$E2E_DIR/config.sh"

: "${E2E_SITE_URL:?Set E2E_SITE_URL in tests/e2e/config.sh (see config.example.sh)}"
: "${E2E_WP_PATH:?Set E2E_WP_PATH in tests/e2e/config.sh}"
: "${E2E_PLUGIN_ZIP:?Set E2E_PLUGIN_ZIP in tests/e2e/config.sh}"
E2E_PHP="${E2E_PHP:-php}"
E2E_WP_CLI="${E2E_WP_CLI:-wp}"
E2E_DB_HOST="${E2E_DB_HOST:-127.0.0.1}"
E2E_DB_PORT="${E2E_DB_PORT:-3306}"
E2E_USER="${E2E_USER:-ewpa_e2e_editor}"
S="${E2E_STATE_DIR:-$E2E_DIR/.state}"
mkdir -p "$S"

# Runs WP-CLI against the test site. E2E_WP_CLI may be a phar (run with E2E_PHP) or a command.
e2e_wp() {
	local ini=()
	[ -n "$E2E_PHP_INI" ] && ini=(-c "$E2E_PHP_INI")
	case "$E2E_WP_CLI" in
		*.phar) "$E2E_PHP" "${ini[@]}" "$E2E_WP_CLI" --path="$E2E_WP_PATH" "$@" ;;
		*) $E2E_WP_CLI --path="$E2E_WP_PATH" "$@" ;;
	esac
}

# Reads DB_NAME, DB_USER and DB_PASSWORD from the site's wp-config.php.
e2e_db_creds() {
	eval "$(grep -E "define\( *'DB_(NAME|USER|PASSWORD)'" "$E2E_WP_PATH/wp-config.php" | sed -E "s/define\( *'(DB_[A-Z]+)', *'([^']*)' *\);.*/\1='\2'/")"
}
