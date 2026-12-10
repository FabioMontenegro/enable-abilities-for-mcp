#!/bin/bash
# Undoes setup.sh: plugin folder and database back to their state before the test.
set -e
D="$(cd "$(dirname "$0")" && pwd)"
. "$D/lib.sh"

if [ ! -f "$S/db-before.sql" ]; then
	echo "Nothing to restore ($S/db-before.sql not found)." >&2
	exit 1
fi

P="$E2E_WP_PATH/wp-content/plugins/enable-abilities-for-mcp"
rm -f "$E2E_WP_PATH/wp-content/mu-plugins/ewpa-e2e-block-cimd.php"
rm -rf "$P"
if [ -d "$S/plugin-before" ]; then
	cp -r "$S/plugin-before" "$P"
	diff -rq "$S/plugin-before" "$P" >/dev/null && echo "Plugin folder restored."
fi

# wp db import ignores a custom port on some setups, so use the mysql client.
e2e_db_creds
mysql -h"$E2E_DB_HOST" -P"$E2E_DB_PORT" -u"$DB_USER" -p"$DB_PASSWORD" "$DB_NAME" < "$S/db-before.sql" 2>&1 | grep -v "Using a password" || true
echo "Database restored."

e2e_wp user get "$E2E_USER" --field=ID >/dev/null 2>&1 && echo "WARNING: test user still present" || echo "Test user removed."
rm -rf "$S"
