#!/bin/bash
# Prepares the test site for oauth-flow.sh. Saves what restore.sh needs first:
# a DB export and a copy of the installed plugin folder (if any).
set -e
D="$(cd "$(dirname "$0")" && pwd)"
. "$D/lib.sh"
cd "$D/../.."   # plugin root, so a relative E2E_PLUGIN_ZIP resolves

if [ -f "$S/db-before.sql" ]; then
	echo "A previous run was not restored ($S/db-before.sql exists). Run restore.sh first." >&2
	exit 1
fi

P="$E2E_WP_PATH/wp-content/plugins/enable-abilities-for-mcp"
e2e_wp db export "$S/db-before.sql" --host="$E2E_DB_HOST" --port="$E2E_DB_PORT" >/dev/null
rm -rf "$S/plugin-before"
[ -d "$P" ] && cp -r "$P" "$S/plugin-before"

e2e_wp plugin install "$E2E_PLUGIN_ZIP" --force --activate >/dev/null
e2e_wp option update ewpa_oauth_connectors_enabled 1 >/dev/null

# A fresh random password per run; never stored in the repo.
head -c 24 /dev/urandom | base64 | tr -d '=+/\n' | head -c 20 > "$S/editor-password"
e2e_wp user create "$E2E_USER" "$E2E_USER@example.invalid" --role=editor --user_pass="$(cat "$S/editor-password")" --porcelain >/dev/null

echo "Ready: plugin $(e2e_wp plugin get enable-abilities-for-mcp --field=version), WordPress $(e2e_wp core version), Editor $E2E_USER"
