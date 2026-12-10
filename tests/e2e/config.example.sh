#!/bin/bash
# Copy to config.sh (gitignored) and adjust. Example for a LocalWP site on Windows (Git Bash).
E2E_SITE_URL="http://example.local"
E2E_WP_PATH="C:/Users/you/Local Sites/example/app/public"
E2E_PLUGIN_ZIP="dist/enable-abilities-for-mcp-3.1.0.zip"   # relative to the plugin root, or absolute

# WP-CLI: a command on PATH ("wp"), or LocalWP's phar run with the site's PHP.
E2E_PHP="C:/Users/you/AppData/Roaming/Local/lightning-services/php-8.4.4+2/bin/win64/php.exe"
E2E_PHP_INI=""   # optional php.ini for the CLI (for example one without imagick)
E2E_WP_CLI="C:/Program Files (x86)/Local/resources/extraResources/bin/wp-cli/wp-cli.phar"

# LocalWP gives each site its own MySQL port (Database tab).
E2E_DB_HOST="127.0.0.1"
E2E_DB_PORT="10011"
