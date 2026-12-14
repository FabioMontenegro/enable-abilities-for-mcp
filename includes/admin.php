<?php
/**
 * Admin settings page for Enable Abilities for MCP.
 *
 * @package EnableAbilitiesForMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ─── Register admin menu ─────────────────────────────────────────────────────
add_action(
	'admin_menu',
	function () {
		add_options_page(
			__( 'WP Abilities', 'enable-abilities-for-mcp' ),
			__( 'WP Abilities', 'enable-abilities-for-mcp' ),
			'manage_options',
			'ewpa-settings',
			'ewpa_render_settings_page'
		);
	}
);

// ─── Links on the Plugins screen ────────────────────────────────────────────

add_filter( 'plugin_action_links_' . plugin_basename( EWPA_PLUGIN_FILE ), 'ewpa_plugin_action_links' );
add_filter( 'plugin_row_meta', 'ewpa_plugin_row_meta', 10, 2 );

/**
 * Adds a Settings link to this plugin's row on the Plugins screen.
 *
 * The settings page lives under Settings rather than in its own top-level menu,
 * which makes it easy to lose. This is the shortcut to it.
 *
 * @param array $links Action links for this plugin.
 * @return array
 */
function ewpa_plugin_action_links( $links ) {
	$links[] = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'options-general.php?page=ewpa-settings' ) ),
		esc_html__( 'Settings', 'enable-abilities-for-mcp' )
	);

	return $links;
}

/**
 * Adds a Donate link to the description line of this plugin's row.
 *
 * It belongs on this line, next to "View details", and not beside Deactivate:
 * the action links are where an administrator goes to operate the plugin, and
 * an ask for money is not one of those actions.
 *
 * @param array  $links       Meta links shown under the plugin description.
 * @param string $plugin_file Plugin the current row belongs to.
 * @return array
 */
function ewpa_plugin_row_meta( $links, $plugin_file ) {
	if ( plugin_basename( EWPA_PLUGIN_FILE ) !== $plugin_file ) {
		return $links;
	}

	$links[] = sprintf(
		'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
		esc_url( 'https://ko-fi.com/fabiomontenegro' ),
		esc_html__( 'Donate', 'enable-abilities-for-mcp' )
	);

	return $links;
}

// ─── MCP Adapter dependency notice ──────────────────────────────────────────
add_action( 'admin_notices', 'ewpa_admin_notice_mcp_adapter' );

/**
 * Shows a dismissible admin notice when the MCP Adapter runtime is unavailable.
 *
 * There are three states, not two. The MCP Adapter plugin defines WP_MCP_VERSION when
 * it boots, whatever folder it was installed in. Since 0.7.0 it refuses to boot at all
 * when another copy of WP\MCP\Core\McpAdapter is already registered by a different
 * autoloader, which is exactly what a plugin bundling its own copy does. The constant
 * is then missing even though the plugin is installed and active, so telling the
 * administrator to download it is both wrong and useless: the real fix is to find the
 * plugin shipping the stale copy.
 */
function ewpa_admin_notice_mcp_adapter(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	if ( defined( 'WP_MCP_VERSION' ) ) {
		return;
	}

	// The class existing is not enough: another plugin may simply ship a copy while
	// MCP Adapter is not installed at all. Only an active MCP Adapter that still did not
	// define its constant is the stand-down case.
	$adapter_active = ewpa_mcp_adapter_plugin_is_active();

	// Three outcomes, kept apart on purpose: null is no copy loaded at all, the empty
	// string is a copy whose location could not be resolved, and anything else names it.
	// Casting null to a string would blame an imaginary plugin whenever the adapter
	// failed to boot for some reason other than a conflicting copy.
	$conflict = $adapter_active ? ewpa_mcp_adapter_conflict_source() : null;
	$mcp_url  = 'https://wordpress.org/plugins/mcp-adapter/';
	?>
	<div class="notice notice-warning is-dismissible">
		<p>
			<?php
			if ( ! $adapter_active ) {
				printf(
					/* translators: %1$s: opening <a> tag, %2$s: closing </a> tag */
					esc_html__( 'Enable Abilities for MCP requires the MCP Adapter plugin to work. %1$sDownload MCP Adapter%2$s', 'enable-abilities-for-mcp' ),
					'<a href="' . esc_url( $mcp_url ) . '" target="_blank" rel="noopener noreferrer">',
					'</a>'
				);
			} elseif ( null === $conflict ) {
				esc_html_e( 'MCP Adapter is installed and active but did not start, so Enable Abilities for MCP has nothing to register its abilities with. Check whether it meets its own PHP and WordPress requirements, and whether another plugin interferes with it.', 'enable-abilities-for-mcp' );
			} elseif ( '' === $conflict ) {
				esc_html_e( 'MCP Adapter did not start because another copy of it is already loaded on this site, bundled by a different plugin. Update or deactivate that plugin; MCP Adapter stands down while an older bundled copy is registered first.', 'enable-abilities-for-mcp' );
			} else {
				printf(
					/* translators: %s: plugin folder or file path shipping the conflicting copy */
					esc_html__( 'MCP Adapter did not start because another copy of it is already loaded from %s. Update or deactivate that plugin; MCP Adapter stands down while an older bundled copy is registered first.', 'enable-abilities-for-mcp' ),
					'<code>' . esc_html( $conflict ) . '</code>'
				);
			}
			?>
		</p>
	</div>
	<?php
}

/**
 * Tells whether the MCP Adapter plugin itself is active.
 *
 * The folder can be renamed, so the entry file name is what identifies it.
 *
 * @return bool
 */
function ewpa_mcp_adapter_plugin_is_active(): bool {
	$active = (array) get_option( 'active_plugins', array() );

	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}

	foreach ( $active as $plugin ) {
		// Listed is not the same as present: a folder removed by hand stays in the
		// option until WordPress notices, and then it is not active in any useful sense.
		if ( 'mcp-adapter.php' === basename( (string) $plugin ) && file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Tells where a conflicting copy of MCP Adapter was loaded from.
 *
 * Autoloading is deliberately not triggered: in the conflicting case the other copy is
 * already loaded, because the adapter's own guard resolved the class before standing
 * down. Asking for it again would only risk loading a copy nobody had loaded yet.
 *
 * @return string|null Plugin folder or path, an empty string when the location cannot
 *                     be resolved, or null when no copy is loaded at all.
 */
function ewpa_mcp_adapter_conflict_source(): ?string {
	if ( ! class_exists( '\WP\MCP\Core\McpAdapter', false ) ) {
		return null;
	}

	try {
		$file = ( new ReflectionClass( '\WP\MCP\Core\McpAdapter' ) )->getFileName();
	} catch ( ReflectionException $e ) {
		return '';
	}

	if ( ! is_string( $file ) || '' === $file ) {
		return '';
	}

	$file       = wp_normalize_path( $file );
	$plugin_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );

	if ( str_starts_with( $file, $plugin_dir ) ) {
		$relative = substr( $file, strlen( $plugin_dir ) );
		$folder   = strtok( $relative, '/' );

		return false === $folder ? $relative : $folder;
	}

	$content_dir = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );

	if ( str_starts_with( $file, $content_dir ) ) {
		return substr( $file, strlen( $content_dir ) );
	}

	return $file;
}

// ─── Migration notice ───────────────────────────────────────────────────────
add_action( 'admin_notices', 'ewpa_admin_notice_migration' );

/**
 * Shows a one-time dismissible notice after key migration from v1.7 to v1.8.
 */
function ewpa_admin_notice_migration(): void {
	if ( ! get_transient( 'ewpa_migration_notice' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	delete_transient( 'ewpa_migration_notice' );
	?>
	<div class="notice notice-info is-dismissible">
		<p>
			<?php esc_html_e( 'Ability keys updated to English for internationalization. Your settings have been preserved.', 'enable-abilities-for-mcp' ); ?>
		</p>
	</div>
	<?php
}

// ─── Settings page load: create table + lazy bearer migration ────────────────
add_action(
	'load-settings_page_ewpa-settings',
	function () {
		ewpa_create_activity_log_table();

		// If ewpa_bearer_enabled was never saved but a key exists, persist it now
		// so the toggle renders correctly without requiring a plugin reactivation.
		if ( false === get_option( 'ewpa_bearer_enabled' ) && get_option( EWPA_API_KEY_OPTION ) ) {
			update_option( 'ewpa_bearer_enabled', true );
		}
	}
);

// ─── Enqueue admin assets ───────────────────────────────────────────────────
add_action( 'admin_enqueue_scripts', 'ewpa_enqueue_admin_assets' );

/**
 * Enqueue CSS and JS only on the plugin settings page.
 *
 * @param string $hook_suffix The current admin page hook suffix.
 */
function ewpa_enqueue_admin_assets( $hook_suffix ) {
	if ( 'settings_page_ewpa-settings' !== $hook_suffix ) {
		return;
	}

	wp_enqueue_style(
		'ewpa-admin',
		EWPA_PLUGIN_URL . 'assets/css/admin.css',
		array(),
		EWPA_VERSION
	);

	wp_enqueue_script(
		'ewpa-admin',
		EWPA_PLUGIN_URL . 'assets/js/admin.js',
		array(),
		EWPA_VERSION,
		true
	);

	wp_localize_script(
		'ewpa-admin',
		'ewpaAdmin',
		array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'ewpa_api_key_nonce' ),
			'logsNonce' => wp_create_nonce( 'ewpa_logs_nonce' ),
			'i18n'      => array(
				'keyActive'         => __( 'API Key active', 'enable-abilities-for-mcp' ),
				'regenerate'        => __( 'Regenerate API Key', 'enable-abilities-for-mcp' ),
				'revoke'            => __( 'Revoke API Key', 'enable-abilities-for-mcp' ),
				'confirmRegenerate' => __( 'This will invalidate the previous key. Continue?', 'enable-abilities-for-mcp' ),
				'confirmRevoke'     => __( 'Are you sure you want to revoke the API Key? External connections will stop working.', 'enable-abilities-for-mcp' ),
				'enabled'           => __( 'Enabled', 'enable-abilities-for-mcp' ),
				'disabled'          => __( 'Disabled', 'enable-abilities-for-mcp' ),
				'show'              => __( 'Show', 'enable-abilities-for-mcp' ),
				'hide'              => __( 'Hide', 'enable-abilities-for-mcp' ),
				'credError'         => __( 'Could not encode credentials. Please check your username and password.', 'enable-abilities-for-mcp' ),
				'confirmClearAll'   => __( 'Clear all activity logs? This cannot be undone.', 'enable-abilities-for-mcp' ),
				'confirmClearUser'  => __( 'Clear logs for this user? This cannot be undone.', 'enable-abilities-for-mcp' ),
				'cleared'           => __( 'Logs cleared.', 'enable-abilities-for-mcp' ),
				'copied'            => __( 'Copied!', 'enable-abilities-for-mcp' ),
				'sectionCount'      => ewpa_section_count_label(),
				'copy'              => __( 'Copy', 'enable-abilities-for-mcp' ),
			),
		)
	);
}

// ─── Handle form submission ──────────────────────────────────────────────────
add_action(
	'admin_init',
	function () {
		if (
		! isset( $_POST['ewpa_save_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ewpa_save_nonce'] ) ), 'ewpa_save_settings' )
		) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$all_keys = ewpa_get_all_ability_keys();
		$enabled  = array();

		if ( isset( $_POST['ewpa_abilities'] ) && is_array( $_POST['ewpa_abilities'] ) ) {
			$raw_abilities = array_map( 'sanitize_text_field', wp_unslash( $_POST['ewpa_abilities'] ) );
			foreach ( $raw_abilities as $key ) {
				if ( in_array( $key, $all_keys, true ) ) {
					$enabled[] = $key;
				}
			}
		}

		update_option( EWPA_OPTION_KEY, $enabled );

		// Third-party abilities: the submission only decides the abilities the form offered;
		// a disabled ability that was not offered keeps its denylist entry. The form marker
		// separates an empty offered list, meaning no third-party plugin was active when the
		// page rendered so the submission decides nothing, from a form rendered before the
		// field existed, which did offer every ability it knew about.
		$ewpa_tp_offered = null;
		if ( isset( $_POST['ewpa_tp_form'] ) ) {
			$ewpa_tp_offered = array();
			if ( isset( $_POST['ewpa_tp_offered'] ) && is_array( $_POST['ewpa_tp_offered'] ) ) {
				$ewpa_tp_offered = array_map( 'sanitize_text_field', wp_unslash( $_POST['ewpa_tp_offered'] ) );
			}
		}
		$ewpa_tp_posted = array();
		if ( isset( $_POST['ewpa_tp_abilities'] ) && is_array( $_POST['ewpa_tp_abilities'] ) ) {
			$ewpa_tp_posted = array_map( 'sanitize_text_field', wp_unslash( $_POST['ewpa_tp_abilities'] ) );
		}
		ewpa_tp_save_submission( $ewpa_tp_offered, $ewpa_tp_posted );

		add_settings_error(
			'ewpa_settings',
			'ewpa_saved',
			__( 'Settings saved successfully.', 'enable-abilities-for-mcp' ),
			'success'
		);
	}
);

// ─── AJAX: Toggle Bearer auth ────────────────────────────────────────────────
add_action( 'wp_ajax_ewpa_toggle_bearer', 'ewpa_ajax_toggle_bearer' );

/**
 * AJAX handler to enable or disable the Bearer token authentication method.
 */
function ewpa_ajax_toggle_bearer(): void {
	check_ajax_referer( 'ewpa_api_key_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions.', 'enable-abilities-for-mcp' ) ) );
	}

	$enabled = ! empty( $_POST['enabled'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) );
	update_option( 'ewpa_bearer_enabled', $enabled );

	wp_send_json_success( array( 'enabled' => $enabled ) );
}

// ─── AJAX: Toggle OAuth (claude.ai custom connectors) ────────────────────────
add_action( 'wp_ajax_ewpa_oauth_toggle', 'ewpa_ajax_oauth_toggle' );

/**
 * AJAX handler to enable/disable the embedded OAuth 2.1 layer.
 */
function ewpa_ajax_oauth_toggle(): void {
	check_ajax_referer( 'ewpa_oauth_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions.', 'enable-abilities-for-mcp' ) ) );
	}

	$enabled     = ! empty( $_POST['enabled'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) );
	$was_enabled = get_option( 'ewpa_oauth_enabled' );
	update_option( 'ewpa_oauth_enabled', $enabled );
	ewpa_oauth_on_toggle( $was_enabled, $enabled );

	// Re-flush rewrite rules so /oauth/* and /.well-known/* routes appear (or vanish)
	// on the next request, as required by the mcp-oauth library when toggled at runtime.
	if ( class_exists( '\WPMedia\MCP\OAuth\Bootstrap' ) && method_exists( '\WPMedia\MCP\OAuth\Bootstrap', 'schedule_rewrite_flush' ) ) {
		\WPMedia\MCP\OAuth\Bootstrap::schedule_rewrite_flush();
	}

	wp_send_json_success( array( 'enabled' => $enabled ) );
}

// ─── AJAX: ChatGPT / third-party OAuth connectors ────────────────────────────
add_action( 'wp_ajax_ewpa_connectors_toggle', 'ewpa_ajax_connectors_toggle' );
add_action( 'wp_ajax_ewpa_connectors_save_callbacks', 'ewpa_ajax_connectors_save_callbacks' );
add_action( 'wp_ajax_ewpa_connectors_create_client', 'ewpa_ajax_connectors_create_client' );
add_action( 'wp_ajax_ewpa_connectors_delete_client', 'ewpa_ajax_connectors_delete_client' );

/**
 * AJAX handler to enable/disable third-party OAuth connectors.
 */
function ewpa_ajax_connectors_toggle(): void {
	check_ajax_referer( 'ewpa_connectors_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions.', 'enable-abilities-for-mcp' ) ) );
	}

	$enabled = ! empty( $_POST['enabled'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) );
	update_option( EWPA_CONNECTORS_OPTION, $enabled, false );

	// /oauth/register only exists while the OAuth layer is booted; re-persist
	// the rules so the endpoint appears (or vanishes) on the next request.
	ewpa_oauth_connectors_schedule_flush();

	wp_send_json_success( array( 'enabled' => $enabled ) );
}

/**
 * AJAX handler to save the allowed callback (redirect_uri) list.
 */
function ewpa_ajax_connectors_save_callbacks(): void {
	check_ajax_referer( 'ewpa_connectors_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions.', 'enable-abilities-for-mcp' ) ) );
	}

	// Not sanitize_textarea_field(): these are URLs with a newline separator,
	// and each line is parsed and validated by ewpa_oauth_parse_callback_list().
	$raw      = isset( $_POST['callbacks'] ) ? wp_unslash( $_POST['callbacks'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$patterns = ewpa_oauth_save_callback_allowlist( (string) $raw );

	wp_send_json_success(
		array(
			'callbacks' => implode( "\n", $patterns ),
			'count'     => count( $patterns ),
			'message'   => sprintf(
				/* translators: %d: number of saved callback URLs */
				_n( '%d callback URL saved.', '%d callback URLs saved.', count( $patterns ), 'enable-abilities-for-mcp' ),
				count( $patterns )
			),
		)
	);
}

/**
 * AJAX handler to create a client by hand, for connectors that ask for a
 * Client ID and Secret instead of registering themselves.
 */
function ewpa_ajax_connectors_create_client(): void {
	check_ajax_referer( 'ewpa_connectors_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions.', 'enable-abilities-for-mcp' ) ) );
	}

	$name        = isset( $_POST['client_name'] ) ? sanitize_text_field( wp_unslash( $_POST['client_name'] ) ) : '';
	$raw_uris    = isset( $_POST['redirect_uris'] ) ? wp_unslash( $_POST['redirect_uris'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- URL list, validated below.
	$uris        = array_filter( array_map( 'trim', (array) preg_split( '/[\r\n]+/', (string) $raw_uris ) ) );
	$with_secret = ! empty( $_POST['with_secret'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['with_secret'] ) );

	if ( empty( $uris ) ) {
		wp_send_json_error( array( 'message' => __( 'Enter at least one callback URL for this client.', 'enable-abilities-for-mcp' ) ) );
	}

	$client = ewpa_oauth_create_client(
		array(
			'client_name'                => '' !== $name ? $name : __( 'Manual connector', 'enable-abilities-for-mcp' ),
			'redirect_uris'              => array_values( $uris ),
			'token_endpoint_auth_method' => $with_secret ? 'client_secret_post' : 'none',
		),
		'manual'
	);

	if ( is_wp_error( $client ) ) {
		wp_send_json_error( array( 'message' => $client->get_error_message() ) );
	}

	wp_send_json_success(
		array(
			'client_id'     => $client['client_id'],
			// Returned once, at creation; only its hash is stored.
			'client_secret' => isset( $client['client_secret'] ) ? $client['client_secret'] : '',
			'client_name'   => $client['client_name'],
			'redirect_uris' => $client['redirect_uris'],
		)
	);
}

/**
 * AJAX handler to remove a registered client.
 */
function ewpa_ajax_connectors_delete_client(): void {
	check_ajax_referer( 'ewpa_connectors_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions.', 'enable-abilities-for-mcp' ) ) );
	}

	$client_id = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';

	if ( ! ewpa_oauth_delete_client( $client_id ) ) {
		wp_send_json_error( array( 'message' => __( 'That client no longer exists.', 'enable-abilities-for-mcp' ) ) );
	}

	wp_send_json_success( array( 'client_id' => $client_id ) );
}

// ─── AJAX: Generate API Key ──────────────────────────────────────────────────
add_action( 'wp_ajax_ewpa_generate_api_key', 'ewpa_ajax_generate_api_key' );

/**
 * AJAX handler to generate a new API key.
 */
function ewpa_ajax_generate_api_key(): void {
	check_ajax_referer( 'ewpa_api_key_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions.', 'enable-abilities-for-mcp' ) ) );
	}

	$plain_key = ewpa_generate_api_key( get_current_user_id() );

	wp_send_json_success(
		array(
			'key'     => $plain_key,
			'message' => __( 'API Key generated successfully.', 'enable-abilities-for-mcp' ),
		)
	);
}

// ─── AJAX: Revoke API Key ────────────────────────────────────────────────────
add_action( 'wp_ajax_ewpa_revoke_api_key', 'ewpa_ajax_revoke_api_key' );

/**
 * AJAX handler to revoke the current API key.
 */
function ewpa_ajax_revoke_api_key(): void {
	check_ajax_referer( 'ewpa_api_key_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions.', 'enable-abilities-for-mcp' ) ) );
	}

	ewpa_revoke_api_key();

	wp_send_json_success( array( 'message' => __( 'API Key revoked successfully.', 'enable-abilities-for-mcp' ) ) );
}

/**
 * Renders the admin settings page.
 */
function ewpa_render_settings_page(): void {
	$registry     = ewpa_get_abilities_registry();
	$current_user = wp_get_current_user();
	$profile_url  = admin_url( 'profile.php#application-passwords-section' );
	$mcp_url      = site_url( '/wp-json/mcp/mcp-adapter-default-server' );

	$ewpa_bearer_on = (bool) get_option( 'ewpa_bearer_enabled', false );
	$ewpa_api_key   = get_option( EWPA_API_KEY_OPTION );
	$ewpa_has_key   = is_array( $ewpa_api_key ) && ! empty( $ewpa_api_key['hash'] );
	?>
	<div class="wrap ewpa-wrap">
		<h1>
			<img class="ewpa-logo" src="<?php echo esc_url( EWPA_PLUGIN_URL . 'assets/img/enable-abilities-mark.svg' ); ?>" width="36" height="36" alt="" />
			<?php esc_html_e( 'Enable Abilities for MCP', 'enable-abilities-for-mcp' ); ?>
		</h1>
		<p class="ewpa-subtitle">
			<?php esc_html_e( 'Manage which WordPress abilities are available for MCP. Enable or disable each one according to your needs.', 'enable-abilities-for-mcp' ); ?>
		</p>

		<?php settings_errors( 'ewpa_settings' ); ?>

		<?php ewpa_snippets_render_activation_screen(); ?>

		<?php /* ── Tab navigation ──────────────────────────────────────────── */ ?>
		<nav class="ewpa-tabs-nav nav-tab-wrapper" role="tablist">
			<button class="ewpa-tab-btn nav-tab" data-tab="connection" role="tab">
				<span class="dashicons dashicons-admin-network"></span>
				<?php esc_html_e( 'Connection', 'enable-abilities-for-mcp' ); ?>
			</button>
			<button class="ewpa-tab-btn nav-tab" data-tab="logs" role="tab">
				<span class="dashicons dashicons-chart-bar"></span>
				<?php esc_html_e( 'Activity Log', 'enable-abilities-for-mcp' ); ?>
			</button>
			<button class="ewpa-tab-btn nav-tab" data-tab="abilities" role="tab">
				<span class="dashicons dashicons-superhero-alt"></span>
				<?php esc_html_e( 'Abilities', 'enable-abilities-for-mcp' ); ?>
			</button>
		</nav>

		<?php /* ══ TAB: Connection ══════════════════════════════════════════ */ ?>
		<div class="ewpa-tab-panel" id="ewpa-tab-connection" role="tabpanel">
		<div class="ewpa-section ewpa-connection-section">
			<div class="ewpa-section-header">
				<div class="ewpa-section-title">
					<span class="dashicons dashicons-admin-network"></span>
					<div>
						<h2><?php esc_html_e( 'MCP Connection', 'enable-abilities-for-mcp' ); ?></h2>
						<p class="ewpa-section-desc">
							<?php esc_html_e( 'Choose how your MCP clients authenticate. Both methods log activity per user.', 'enable-abilities-for-mcp' ); ?>
						</p>
					</div>
				</div>
			</div>
			<div class="ewpa-section-body" style="padding: 0;">

				<?php /* ── Panel 1: claude.ai OAuth custom connector ───── */ ?>
				<?php
				$ewpa_oauth_on  = (bool) get_option( 'ewpa_oauth_enabled', false );
				$ewpa_oauth_url = site_url( '/wp-json/mcp/mcp-oauth-server' );
				?>
				<div class="ewpa-auth-panel" style="padding: 20px; border-bottom: 1px solid #dcdcde;">
					<div style="display: flex; align-items: flex-start; gap: 16px;">
						<div style="flex: 1;">
							<h3 style="margin: 0 0 4px; font-size: 14px;">
								<?php esc_html_e( 'claude.ai OAuth Custom Connector', 'enable-abilities-for-mcp' ); ?>
							</h3>
							<p class="description" style="margin: 0;">
								<?php esc_html_e( 'Connect from claude.ai on the web, mobile or desktop without any local setup: Claude discovers the OAuth 2.1 server (/oauth/* endpoints and .well-known discovery documents), you log in with your WordPress user and approve a consent screen. Each user authenticates with their own role. Requires a public HTTPS site and a paid Claude plan (custom connectors).', 'enable-abilities-for-mcp' ); ?>
							</p>
						</div>
						<div style="flex-shrink: 0; display: flex; align-items: center; gap: 10px; padding-top: 2px;">
							<span class="description" style="font-size: 12px;" id="ewpa-oauth-status">
								<?php echo $ewpa_oauth_on ? esc_html__( 'Enabled', 'enable-abilities-for-mcp' ) : esc_html__( 'Disabled', 'enable-abilities-for-mcp' ); ?>
							</span>
							<label class="ewpa-switch" style="margin: 0;">
								<input type="checkbox" id="ewpa-oauth-toggle" <?php checked( $ewpa_oauth_on ); ?>>
								<span class="ewpa-slider"></span>
							</label>
						</div>
					</div>
					<div id="ewpa-oauth-body" style="margin-top: 16px; <?php echo $ewpa_oauth_on ? '' : 'display:none;'; ?>">
						<p class="description" style="margin: 0 0 6px;">
							<?php esc_html_e( 'Add a custom connector in claude.ai → Settings → Connectors with this URL (no Client ID or Secret needed):', 'enable-abilities-for-mcp' ); ?>
						</p>
						<div style="display: flex; align-items: center; gap: 8px;">
							<code id="ewpa-oauth-url" style="display: block; flex: 1; padding: 8px 12px; background: #f6f7f7; border: 1px solid #dcdcde; word-break: break-all;"><?php echo esc_url( $ewpa_oauth_url ); ?></code>
							<button type="button" class="button ewpa-copy-btn" data-target="ewpa-oauth-url">
								<?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?>
							</button>
						</div>
					</div>
					<script>
					( function () {
						var toggle = document.getElementById( 'ewpa-oauth-toggle' );
						if ( ! toggle ) {
							return;
						}
						toggle.addEventListener( 'change', function () {
							var body = new URLSearchParams();
							body.append( 'action', 'ewpa_oauth_toggle' );
							body.append( 'nonce', '<?php echo esc_js( wp_create_nonce( 'ewpa_oauth_nonce' ) ); ?>' );
							body.append( 'enabled', toggle.checked ? 'true' : 'false' );
							fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function () {
								var status = document.getElementById( 'ewpa-oauth-status' );
								if ( status ) {
									status.textContent = toggle.checked ? '<?php echo esc_js( __( 'Enabled', 'enable-abilities-for-mcp' ) ); ?>' : '<?php echo esc_js( __( 'Disabled', 'enable-abilities-for-mcp' ) ); ?>';
								}
								var panelBody = document.getElementById( 'ewpa-oauth-body' );
								if ( panelBody ) {
									panelBody.style.display = toggle.checked ? '' : 'none';
								}
							} );
						} );
					} )();
					</script>
				</div>

				<?php /* ── Panel 1b: ChatGPT & other OAuth connectors ──── */ ?>
				<?php
				$ewpa_conn_on        = (bool) get_option( EWPA_CONNECTORS_OPTION, false );
				$ewpa_conn_callbacks = implode( "\n", ewpa_oauth_get_callback_allowlist() );
				$ewpa_conn_clients   = ewpa_oauth_get_clients();
				$ewpa_conn_refused   = ewpa_oauth_get_refused_callbacks();
				$ewpa_conn_nonce     = wp_create_nonce( 'ewpa_connectors_nonce' );
				$ewpa_register_url   = home_url( '/oauth/register' );

				// Sort newest first so a connector that just registered is at the top.
				uasort(
					$ewpa_conn_clients,
					static function ( $a, $b ) {
						return ( (int) ( $b['created'] ?? 0 ) ) <=> ( (int) ( $a['created'] ?? 0 ) );
					}
				);
				?>
				<div class="ewpa-auth-panel" style="padding: 20px; border-bottom: 1px solid #dcdcde;">
					<div style="display: flex; align-items: flex-start; gap: 16px;">
						<div style="flex: 1;">
							<h3 style="margin: 0 0 4px; font-size: 14px; display: flex; align-items: center; gap: 8px;">
								<?php esc_html_e( 'ChatGPT & Other OAuth Connectors', 'enable-abilities-for-mcp' ); ?>
								<span class="ewpa-badge ewpa-badge-warning"><?php esc_html_e( 'Beta', 'enable-abilities-for-mcp' ); ?></span>
							</h3>
							<p class="description" style="margin: 0;">
								<?php esc_html_e( 'Claude identifies itself with a metadata URL that this plugin already trusts. ChatGPT instead registers itself dynamically (RFC 7591), so it needs its own door: turn this on to expose /oauth/register, and list below the callback URLs a connector is allowed to send users back to. Each user still logs in with their own WordPress account and approves a consent screen. Requires a public HTTPS site.', 'enable-abilities-for-mcp' ); ?>
							</p>
							<p class="description" style="margin: 4px 0 0;">
								<?php esc_html_e( 'Beta: ChatGPT controls its connector flow and callback URLs and can change them without notice. If connecting stops working after a ChatGPT update, please report it in the plugin support forum.', 'enable-abilities-for-mcp' ); ?>
							</p>
						</div>
						<div style="flex-shrink: 0; display: flex; align-items: center; gap: 10px; padding-top: 2px;">
							<span class="description" style="font-size: 12px;" id="ewpa-conn-status">
								<?php echo $ewpa_conn_on ? esc_html__( 'Enabled', 'enable-abilities-for-mcp' ) : esc_html__( 'Disabled', 'enable-abilities-for-mcp' ); ?>
							</span>
							<label class="ewpa-switch" style="margin: 0;">
								<input type="checkbox" id="ewpa-conn-toggle" <?php checked( $ewpa_conn_on ); ?>>
								<span class="ewpa-slider"></span>
							</label>
						</div>
					</div>

					<div id="ewpa-conn-body" style="margin-top: 16px; <?php echo $ewpa_conn_on ? '' : 'display:none;'; ?>">

						<?php if ( ! $ewpa_oauth_on ) : ?>
							<div class="notice notice-warning inline" style="margin: 0 0 16px; padding: 8px 12px;">
								<p style="margin: 0;">
									<?php esc_html_e( 'The OAuth server above is turned off, so no connector can reach these endpoints. Enable it first.', 'enable-abilities-for-mcp' ); ?>
								</p>
							</div>
						<?php endif; ?>

						<p class="description" style="margin: 0 0 6px;">
							<?php esc_html_e( 'In ChatGPT, turn on Developer mode (paid plans only) and create a connector with this MCP server URL:', 'enable-abilities-for-mcp' ); ?>
						</p>
						<div style="display: flex; align-items: center; gap: 8px; margin-bottom: 18px;">
							<code id="ewpa-conn-url" style="display: block; flex: 1; padding: 8px 12px; background: #f6f7f7; border: 1px solid #dcdcde; word-break: break-all;"><?php echo esc_url( $ewpa_oauth_url ); ?></code>
							<button type="button" class="button ewpa-copy-btn" data-target="ewpa-conn-url">
								<?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?>
							</button>
						</div>

						<?php /* ── Allowed callback URLs ───────────────────── */ ?>
						<h4 style="margin: 0 0 4px; font-size: 13px;"><?php esc_html_e( 'Allowed callback URLs', 'enable-abilities-for-mcp' ); ?></h4>
						<p class="description" style="margin: 0 0 8px;">
							<?php esc_html_e( 'One URL per line. A connector may only send users back to a URL that matches one of these — anything else is refused before the login screen appears. Use * inside the path to stand for any characters (never in the host). Lines starting with # are notes. The defaults below are the callbacks ChatGPT commonly uses; confirm the exact one your connector shows and remove the rest.', 'enable-abilities-for-mcp' ); ?>
						</p>
						<textarea id="ewpa-conn-callbacks" rows="6" class="large-text code" spellcheck="false" style="font-family: Consolas, Monaco, monospace; font-size: 12px;"><?php echo esc_textarea( $ewpa_conn_callbacks ); ?></textarea>
						<p style="margin: 8px 0 0; display: flex; align-items: center; gap: 10px;">
							<button type="button" class="button button-primary" id="ewpa-conn-save-callbacks">
								<?php esc_html_e( 'Save callback URLs', 'enable-abilities-for-mcp' ); ?>
							</button>
							<span class="description" id="ewpa-conn-callbacks-msg" style="font-size: 12px;"></span>
						</p>

						<?php /* ── Recently refused callbacks ──────────────── */ ?>
						<?php
						$ewpa_refused_sources = array(
							'register'  => __( 'Registration', 'enable-abilities-for-mcp' ),
							'cimd'      => __( 'Metadata URL', 'enable-abilities-for-mcp' ),
							'authorize' => __( 'Sign-in', 'enable-abilities-for-mcp' ),
						);
						?>
						<?php if ( ! empty( $ewpa_conn_refused ) ) : ?>
							<div id="ewpa-conn-refused" style="margin-top: 16px; padding: 12px 14px; background: #fcf9e8; border: 1px solid #f0e6b8;">
								<h4 style="margin: 0 0 4px; font-size: 13px;"><?php esc_html_e( 'Recently refused callback URLs', 'enable-abilities-for-mcp' ); ?></h4>
								<p class="description" style="margin: 0 0 8px;">
									<?php esc_html_e( 'A connector asked to send users back to these URLs and the list above refused them. If you just tried to connect one of these connectors yourself, add its URL and save. Anyone can make a URL appear here, so never add one you do not recognize.', 'enable-abilities-for-mcp' ); ?>
								</p>
								<table class="widefat striped">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Callback URL', 'enable-abilities-for-mcp' ); ?></th>
											<th style="width: 22%;"><?php esc_html_e( 'Connector', 'enable-abilities-for-mcp' ); ?></th>
											<th style="width: 14%;"><?php esc_html_e( 'When', 'enable-abilities-for-mcp' ); ?></th>
											<th style="width: 110px;"></th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $ewpa_conn_refused as $ewpa_refused ) : ?>
											<?php
											$ewpa_refused_source = $ewpa_refused_sources[ $ewpa_refused['source'] ] ?? '';
											?>
											<tr>
												<td>
													<strong><?php echo esc_html( (string) wp_parse_url( $ewpa_refused['uri'], PHP_URL_HOST ) ); ?></strong><br>
													<code style="word-break: break-all;"><?php echo esc_html( $ewpa_refused['uri'] ); ?></code>
												</td>
												<td>
													<?php echo esc_html( '' !== $ewpa_refused['client_name'] ? $ewpa_refused['client_name'] : __( 'Unnamed', 'enable-abilities-for-mcp' ) ); ?>
													<?php if ( '' !== $ewpa_refused_source ) : ?>
														<br><span class="description" style="font-size: 12px;"><?php echo esc_html( $ewpa_refused_source ); ?></span>
													<?php endif; ?>
												</td>
												<td>
													<?php
													echo esc_html(
														sprintf(
															/* translators: %s: human-readable time difference, e.g. "5 mins" */
															__( '%s ago', 'enable-abilities-for-mcp' ),
															human_time_diff( $ewpa_refused['time'] )
														)
													);
													?>
												</td>
												<td>
													<button type="button" class="button ewpa-conn-add-refused" data-uri="<?php echo esc_attr( $ewpa_refused['uri'] ); ?>">
														<?php esc_html_e( 'Add to list', 'enable-abilities-for-mcp' ); ?>
													</button>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						<?php endif; ?>

						<?php /* ── Registered clients ──────────────────────── */ ?>
						<h4 style="margin: 22px 0 4px; font-size: 13px;"><?php esc_html_e( 'Registered connectors', 'enable-abilities-for-mcp' ); ?></h4>
						<p class="description" style="margin: 0 0 8px;">
							<?php esc_html_e( 'Connectors that have registered themselves, plus any client you created by hand. Removing one stops it starting new sessions; sessions it already holds are revoked from Users → Profile → Application Passwords.', 'enable-abilities-for-mcp' ); ?>
						</p>
						<table class="widefat striped" id="ewpa-conn-clients" style="margin-bottom: 10px;">
							<thead>
								<tr>
									<th style="width: 22%;"><?php esc_html_e( 'Name', 'enable-abilities-for-mcp' ); ?></th>
									<th style="width: 26%;"><?php esc_html_e( 'Client ID', 'enable-abilities-for-mcp' ); ?></th>
									<th><?php esc_html_e( 'Callback URLs', 'enable-abilities-for-mcp' ); ?></th>
									<th style="width: 14%;"><?php esc_html_e( 'Added', 'enable-abilities-for-mcp' ); ?></th>
									<th style="width: 80px;"></th>
								</tr>
							</thead>
							<tbody>
								<?php if ( empty( $ewpa_conn_clients ) ) : ?>
									<tr class="ewpa-conn-empty">
										<td colspan="5" class="description">
											<?php esc_html_e( 'No connector has registered yet.', 'enable-abilities-for-mcp' ); ?>
										</td>
									</tr>
								<?php else : ?>
									<?php foreach ( $ewpa_conn_clients as $ewpa_cid => $ewpa_client ) : ?>
										<tr data-client-id="<?php echo esc_attr( $ewpa_cid ); ?>">
											<td>
												<?php echo esc_html( (string) ( $ewpa_client['client_name'] ?? '' ) ); ?>
												<?php if ( 'manual' === ( $ewpa_client['source'] ?? '' ) ) : ?>
													<span class="description" style="font-size: 11px;">(<?php esc_html_e( 'manual', 'enable-abilities-for-mcp' ); ?>)</span>
												<?php endif; ?>
											</td>
											<td><code style="font-size: 11px; word-break: break-all;"><?php echo esc_html( $ewpa_cid ); ?></code></td>
											<td style="font-size: 11px; word-break: break-all;">
												<?php echo esc_html( implode( ', ', (array) ( $ewpa_client['redirect_uris'] ?? array() ) ) ); ?>
											</td>
											<td class="description" style="font-size: 12px;">
												<?php echo esc_html( date_i18n( (string) get_option( 'date_format' ), (int) ( $ewpa_client['created'] ?? 0 ) ) ); ?>
											</td>
											<td>
												<button type="button" class="button button-small ewpa-conn-delete">
													<?php esc_html_e( 'Remove', 'enable-abilities-for-mcp' ); ?>
												</button>
											</td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>

						<?php /* ── Manual client ───────────────────────────── */ ?>
						<details style="margin-top: 14px;">
							<summary style="cursor: pointer; font-weight: 600; font-size: 13px;">
								<?php esc_html_e( 'Create a Client ID and Secret by hand', 'enable-abilities-for-mcp' ); ?>
							</summary>
							<div style="margin-top: 10px;">
								<p class="description" style="margin: 0 0 12px;">
									<?php esc_html_e( 'Use this when a connector asks you to paste credentials instead of registering itself. The endpoint URLs below are fixed and always valid; the Client ID and Secret appear once you create a client. The callback URLs you enter must already be in the allowed list above, and the secret is shown only once — only its hash is stored.', 'enable-abilities-for-mcp' ); ?>
								</p>

								<?php /* Endpoint URLs are static, so show them before anything is created. */ ?>
								<table class="widefat striped" style="margin-bottom: 14px;">
									<tbody>
										<tr>
											<td style="width: 190px;"><strong><?php esc_html_e( 'Authorization URL', 'enable-abilities-for-mcp' ); ?></strong></td>
											<td><code id="ewpa-conn-authz-url" style="word-break: break-all;"><?php echo esc_html( home_url( '/oauth/authorize' ) ); ?></code></td>
											<td style="width: 70px;"><button type="button" class="button button-small ewpa-copy-btn" data-target="ewpa-conn-authz-url"><?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?></button></td>
										</tr>
										<tr>
											<td><strong><?php esc_html_e( 'Token URL', 'enable-abilities-for-mcp' ); ?></strong></td>
											<td><code id="ewpa-conn-token-url" style="word-break: break-all;"><?php echo esc_html( home_url( '/oauth/token' ) ); ?></code></td>
											<td><button type="button" class="button button-small ewpa-copy-btn" data-target="ewpa-conn-token-url"><?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?></button></td>
										</tr>
										<tr>
											<td><strong><?php esc_html_e( 'Scope', 'enable-abilities-for-mcp' ); ?></strong></td>
											<td><code id="ewpa-conn-scope">mcp</code></td>
											<td><button type="button" class="button button-small ewpa-copy-btn" data-target="ewpa-conn-scope"><?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?></button></td>
										</tr>
										<tr>
											<td><strong><?php esc_html_e( 'PKCE', 'enable-abilities-for-mcp' ); ?></strong></td>
											<td colspan="2" class="description"><?php esc_html_e( 'Required — S256. The connector must send code_challenge; a request without it is refused.', 'enable-abilities-for-mcp' ); ?></td>
										</tr>
									</tbody>
								</table>

								<p>
									<label for="ewpa-conn-name" style="display: block; margin-bottom: 4px;"><?php esc_html_e( 'Name', 'enable-abilities-for-mcp' ); ?></label>
									<input type="text" id="ewpa-conn-name" class="regular-text" placeholder="<?php esc_attr_e( 'ChatGPT', 'enable-abilities-for-mcp' ); ?>">
								</p>
								<p>
									<label for="ewpa-conn-uris" style="display: block; margin-bottom: 4px;"><?php esc_html_e( 'Callback URLs (one per line)', 'enable-abilities-for-mcp' ); ?></label>
									<textarea id="ewpa-conn-uris" rows="3" class="large-text code" spellcheck="false" style="font-family: Consolas, Monaco, monospace; font-size: 12px;"><?php echo esc_textarea( $ewpa_conn_callbacks ); ?></textarea>
									<span class="description"><?php esc_html_e( 'Prefilled from the allowed list above. Trim it to the callback your connector actually uses.', 'enable-abilities-for-mcp' ); ?></span>
								</p>
								<p>
									<label>
										<input type="checkbox" id="ewpa-conn-secret" checked>
										<?php esc_html_e( 'Also issue a client secret (needed when the connector has a Client Secret field)', 'enable-abilities-for-mcp' ); ?>
									</label>
								</p>
								<p style="display: flex; align-items: center; gap: 10px;">
									<button type="button" class="button button-primary" id="ewpa-conn-create">
										<?php esc_html_e( 'Create client', 'enable-abilities-for-mcp' ); ?>
									</button>
									<span class="description" id="ewpa-conn-create-msg" style="font-size: 12px;"></span>
								</p>
								<div id="ewpa-conn-created" style="display: none; padding: 12px 14px; background: #f6f7f7; border: 1px solid #dcdcde;"></div>
							</div>
						</details>

						<p class="description" style="margin: 16px 0 0; font-size: 12px;">
							<?php
							printf(
								/* translators: %s: the dynamic client registration endpoint URL */
								esc_html__( 'Registration endpoint: %s — advertised automatically in the .well-known discovery document while this is enabled.', 'enable-abilities-for-mcp' ),
								'<code>' . esc_html( $ewpa_register_url ) . '</code>'
							);
							?>
						</p>
					</div>

					<script>
					( function () {
						var nonce  = '<?php echo esc_js( $ewpa_conn_nonce ); ?>';
						var toggle = document.getElementById( 'ewpa-conn-toggle' );
						var body   = document.getElementById( 'ewpa-conn-body' );

						function post( action, fields ) {
							var data = new URLSearchParams();
							data.append( 'action', action );
							data.append( 'nonce', nonce );
							Object.keys( fields || {} ).forEach( function ( key ) {
								data.append( key, fields[ key ] );
							} );
							return fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: data } )
								.then( function ( response ) { return response.json(); } );
						}

						if ( toggle ) {
							toggle.addEventListener( 'change', function () {
								post( 'ewpa_connectors_toggle', { enabled: toggle.checked ? 'true' : 'false' } ).then( function () {
									var status = document.getElementById( 'ewpa-conn-status' );
									if ( status ) {
										status.textContent = toggle.checked ? '<?php echo esc_js( __( 'Enabled', 'enable-abilities-for-mcp' ) ); ?>' : '<?php echo esc_js( __( 'Disabled', 'enable-abilities-for-mcp' ) ); ?>';
									}
									if ( body ) {
										body.style.display = toggle.checked ? '' : 'none';
									}
								} );
							} );
						}

						var saveBtn = document.getElementById( 'ewpa-conn-save-callbacks' );
						if ( saveBtn ) {
							saveBtn.addEventListener( 'click', function () {
								var field = document.getElementById( 'ewpa-conn-callbacks' );
								var msg   = document.getElementById( 'ewpa-conn-callbacks-msg' );
								saveBtn.disabled = true;
								post( 'ewpa_connectors_save_callbacks', { callbacks: field.value } ).then( function ( result ) {
									saveBtn.disabled = false;
									if ( result && result.success ) {
										// Echo back the normalised list so invalid lines visibly disappear.
										field.value = result.data.callbacks;
										msg.textContent = result.data.message;
									} else {
										msg.textContent = ( result && result.data && result.data.message ) || '<?php echo esc_js( __( 'Could not save.', 'enable-abilities-for-mcp' ) ); ?>';
									}
								} );
							} );
						}

						var refused = document.getElementById( 'ewpa-conn-refused' );
						if ( refused ) {
							refused.addEventListener( 'click', function ( event ) {
								var button = event.target.closest( '.ewpa-conn-add-refused' );
								if ( ! button ) {
									return;
								}
								var field = document.getElementById( 'ewpa-conn-callbacks' );
								var msg   = document.getElementById( 'ewpa-conn-callbacks-msg' );
								var uri   = button.getAttribute( 'data-uri' );
								var lines = field.value.split( /\r?\n/ ).map( function ( line ) { return line.trim(); } );
								if ( lines.indexOf( uri ) === -1 ) {
									field.value = field.value.replace( /\s*$/, '' ) + ( field.value.trim() ? '\n' : '' ) + uri;
								}
								button.disabled = true;
								msg.textContent = '<?php echo esc_js( __( 'Added to the list. Click Save callback URLs to apply it.', 'enable-abilities-for-mcp' ) ); ?>';
								field.focus();
							} );
						}

						var table = document.getElementById( 'ewpa-conn-clients' );
						if ( table ) {
							table.addEventListener( 'click', function ( event ) {
								var button = event.target.closest( '.ewpa-conn-delete' );
								if ( ! button ) {
									return;
								}
								var row = button.closest( 'tr' );
								if ( ! window.confirm( '<?php echo esc_js( __( 'Remove this connector? It will have to reconnect from scratch.', 'enable-abilities-for-mcp' ) ); ?>' ) ) {
									return;
								}
								button.disabled = true;
								post( 'ewpa_connectors_delete_client', { client_id: row.getAttribute( 'data-client-id' ) } ).then( function ( result ) {
									if ( result && result.success ) {
										row.parentNode.removeChild( row );
									} else {
										button.disabled = false;
									}
								} );
							} );
						}

						var createBtn = document.getElementById( 'ewpa-conn-create' );
						if ( createBtn ) {
							createBtn.addEventListener( 'click', function () {
								var msg = document.getElementById( 'ewpa-conn-create-msg' );
								var out = document.getElementById( 'ewpa-conn-created' );
								msg.textContent = '';
								createBtn.disabled = true;
								post( 'ewpa_connectors_create_client', {
									client_name: document.getElementById( 'ewpa-conn-name' ).value,
									redirect_uris: document.getElementById( 'ewpa-conn-uris' ).value,
									with_secret: document.getElementById( 'ewpa-conn-secret' ).checked ? 'true' : 'false'
								} ).then( function ( result ) {
									createBtn.disabled = false;
									if ( ! result || ! result.success ) {
										msg.textContent = ( result && result.data && result.data.message ) || '<?php echo esc_js( __( 'Could not create the client.', 'enable-abilities-for-mcp' ) ); ?>';
										return;
									}
									// Everything the connector form asks for, in one block.
									var lines = [
										'<?php echo esc_js( __( 'Authorization URL', 'enable-abilities-for-mcp' ) ); ?>: <?php echo esc_js( home_url( '/oauth/authorize' ) ); ?>',
										'<?php echo esc_js( __( 'Token URL', 'enable-abilities-for-mcp' ) ); ?>: <?php echo esc_js( home_url( '/oauth/token' ) ); ?>',
										'<?php echo esc_js( __( 'Scope', 'enable-abilities-for-mcp' ) ); ?>: mcp',
										'<?php echo esc_js( __( 'Client ID', 'enable-abilities-for-mcp' ) ); ?>: ' + result.data.client_id
									];
									if ( result.data.client_secret ) {
										lines.push( '<?php echo esc_js( __( 'Client Secret', 'enable-abilities-for-mcp' ) ); ?>: ' + result.data.client_secret );
										lines.push( '' );
										lines.push( '<?php echo esc_js( __( '⚠ Copy the secret now — it is not shown again.', 'enable-abilities-for-mcp' ) ); ?>' );
									}
									out.textContent = lines.join( '\n' );
									out.style.whiteSpace = 'pre-wrap';
									out.style.wordBreak = 'break-all';
									out.style.fontFamily = 'Consolas, Monaco, monospace';
									out.style.fontSize = '12px';
									out.style.display = '';
									msg.textContent = '<?php echo esc_js( __( 'Created. Reload the page to see it in the table.', 'enable-abilities-for-mcp' ) ); ?>';
								} );
							} );
						}
					} )();
					</script>
				</div>

				<?php /* ── Panel 2: Application Passwords ──────────────────── */ ?>
				<div class="ewpa-auth-panel" style="padding: 20px; border-bottom: 1px solid #dcdcde;">
					<div style="display: flex; align-items: flex-start; gap: 16px; margin-bottom: 16px;">
						<div style="flex: 1;">
							<h3 style="margin: 0 0 4px; font-size: 14px;">
								<?php esc_html_e( 'WordPress Application Passwords', 'enable-abilities-for-mcp' ); ?>
								<span style="background: #00a32a; color: #fff; font-size: 10px; font-weight: 600; padding: 2px 7px; border-radius: 3px; vertical-align: middle; margin-left: 6px; letter-spacing: .5px;">
									<?php esc_html_e( 'RECOMMENDED FOR TEAMS', 'enable-abilities-for-mcp' ); ?>
								</span>
							</h3>
							<p class="description" style="margin: 0;">
								<?php
								esc_html_e(
									'Each user creates their own token from their WordPress profile. Removing or deactivating a user immediately revokes their MCP access — no shared secrets, full audit trail.',
									'enable-abilities-for-mcp'
								);
								?>
							</p>
						</div>
					</div>

					<?php /* Step 1: create the password */ ?>
					<div style="display: flex; align-items: center; gap: 12px; margin-bottom: 16px; flex-wrap: wrap;">
						<div style="flex: 1; min-width: 200px;">
							<p class="description" style="margin: 0;">
								<strong><?php esc_html_e( 'Step 1 —', 'enable-abilities-for-mcp' ); ?></strong>
								<?php esc_html_e( 'Create an Application Password in your profile. Copy it — shown only once.', 'enable-abilities-for-mcp' ); ?>
							</p>
						</div>
						<a href="<?php echo esc_url( $profile_url ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer" style="flex-shrink: 0;">
							<span class="dashicons dashicons-external" style="margin-top: 3px; margin-right: 4px; font-size: 16px;"></span>
							<?php
							printf(
								/* translators: %s: current WordPress username */
								esc_html__( 'Open profile for %s', 'enable-abilities-for-mcp' ),
								'<strong>' . esc_html( $current_user->user_login ) . '</strong>'
							);
							?>
						</a>
					</div>

					<?php /* Step 2: in-browser credential generator */ ?>
					<p class="description" style="margin: 0 0 8px;">
						<strong><?php esc_html_e( 'Step 2 —', 'enable-abilities-for-mcp' ); ?></strong>
						<?php esc_html_e( 'Generate your connection credentials right here — your password never leaves this page.', 'enable-abilities-for-mcp' ); ?>
					</p>
					<div class="ewpa-cred-generator">
						<div class="ewpa-cred-field">
							<label for="ewpa-cred-username"><?php esc_html_e( 'WordPress username', 'enable-abilities-for-mcp' ); ?></label>
							<input type="text" id="ewpa-cred-username" value="<?php echo esc_attr( $current_user->user_login ); ?>" readonly style="background:#f6f7f7; max-width: 280px;">
						</div>
						<div class="ewpa-cred-field">
							<label for="ewpa-cred-apppass"><?php esc_html_e( 'Application Password', 'enable-abilities-for-mcp' ); ?></label>
							<div style="display: flex; gap: 8px; align-items: center; max-width: 360px;">
								<input type="password" id="ewpa-cred-apppass" placeholder="xxxx xxxx xxxx xxxx xxxx xxxx" style="flex: 1;" autocomplete="off">
								<button type="button" class="button" id="ewpa-toggle-pass" style="white-space: nowrap;">
									<?php esc_html_e( 'Show', 'enable-abilities-for-mcp' ); ?>
								</button>
							</div>
							<p class="description" style="margin-top: 4px; font-size: 12px;">
								<?php esc_html_e( 'Paste the Application Password you just copied from your profile (spaces are OK).', 'enable-abilities-for-mcp' ); ?>
							</p>
						</div>
						<button type="button" class="button button-primary" id="ewpa-gen-creds">
							<span class="dashicons dashicons-lock" style="margin-top: 3px; margin-right: 4px; font-size: 16px;"></span>
							<?php esc_html_e( 'Generate Credentials', 'enable-abilities-for-mcp' ); ?>
						</button>

						<div id="ewpa-creds-output" class="ewpa-cred-output" style="display: none;">
							<p style="margin: 0 0 4px; font-size: 12px; color: #00a32a; font-weight: 600;">
								<span class="dashicons dashicons-yes-alt" style="font-size: 14px; vertical-align: middle;"></span>
								<?php esc_html_e( 'Generated locally — your password was never sent to the server.', 'enable-abilities-for-mcp' ); ?>
							</p>
							<p class="description" style="margin: 0 0 6px; font-size: 12px;">
								<?php esc_html_e( 'Copy and use this as YOUR_BASE64_CREDENTIALS in the config below:', 'enable-abilities-for-mcp' ); ?>
							</p>
							<code id="ewpa-creds-value" style="display: block; word-break: break-all; padding: 8px 10px; background: #f0f0f1; border: 1px solid #c3c4c7; border-radius: 3px; font-size: 13px; margin-bottom: 8px;"></code>
							<button type="button" class="button ewpa-copy-btn" data-target="ewpa-creds-value">
								<?php esc_html_e( 'Copy credentials', 'enable-abilities-for-mcp' ); ?>
							</button>
						</div>
					</div>

					<?php /* Step 3: connect the client */ ?>
					<p class="description" style="margin: 12px 0 0;">
						<strong><?php esc_html_e( 'Step 3 —', 'enable-abilities-for-mcp' ); ?></strong>
						<?php esc_html_e( 'Connect your client with any example from the “Connect your AI client” section below — after Step 2 the snippets are updated automatically with your credentials.', 'enable-abilities-for-mcp' ); ?>
					</p>

				</div>

				<?php /* ── Panel 3: Bearer token ─────────────────────────── */ ?>
				<div class="ewpa-auth-panel" style="padding: 20px; border-bottom: 1px solid #dcdcde;">
					<div style="display: flex; align-items: flex-start; gap: 16px;">
						<div style="flex: 1;">
							<h3 style="margin: 0 0 4px; font-size: 14px;">
								<?php esc_html_e( 'Single Admin Bearer Token', 'enable-abilities-for-mcp' ); ?>
							</h3>
							<p class="description" style="margin: 0 0 10px;">
								<?php
								esc_html_e(
									'One shared API key authenticates all MCP requests as a single admin user. Ideal for personal sites, automation scripts, or single-operator setups.',
									'enable-abilities-for-mcp'
								);
								?>
							</p>
							<div class="notice notice-warning inline" style="margin: 0; padding: 8px 12px; display: flex; align-items: flex-start; gap: 8px;">
								<span class="dashicons dashicons-warning" style="color: #dba617; margin-top: 2px; flex-shrink: 0;"></span>
								<p style="margin: 0; font-size: 12px;">
									<?php
									esc_html_e(
										'Team sites: anyone who has the token keeps access even after their WordPress account is removed. Use Application Passwords below for per-user control.',
										'enable-abilities-for-mcp'
									);
									?>
								</p>
							</div>
						</div>
						<div style="flex-shrink: 0; display: flex; align-items: center; gap: 10px; padding-top: 2px;">
							<span class="description" style="font-size: 12px;" id="ewpa-bearer-status-label">
								<?php echo $ewpa_bearer_on ? esc_html__( 'Enabled', 'enable-abilities-for-mcp' ) : esc_html__( 'Disabled', 'enable-abilities-for-mcp' ); ?>
							</span>
							<label class="ewpa-switch" style="margin: 0;">
								<input type="checkbox" id="ewpa-bearer-toggle" <?php checked( $ewpa_bearer_on ); ?>>
								<span class="ewpa-slider"></span>
							</label>
						</div>
					</div>

					<?php /* Bearer key management — shown when enabled */ ?>
					<div id="ewpa-bearer-body" style="margin-top: 16px; <?php echo $ewpa_bearer_on ? '' : 'display:none;'; ?>">
						<div id="ewpa-api-key-status">
							<?php if ( $ewpa_has_key ) : ?>
								<p class="ewpa-key-active">
									<span class="dashicons dashicons-yes-alt" style="color: #00a32a;"></span>
									<?php
									printf(
										/* translators: %s: formatted date */
										esc_html__( 'API Key active — generated on %s', 'enable-abilities-for-mcp' ),
										esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ewpa_api_key['created_at'] ) )
									);
									?>
								</p>
							<?php else : ?>
								<p class="ewpa-key-inactive">
									<span class="dashicons dashicons-warning" style="color: #dba617;"></span>
									<?php esc_html_e( 'No API Key configured.', 'enable-abilities-for-mcp' ); ?>
								</p>
							<?php endif; ?>
						</div>

						<div id="ewpa-api-key-display" style="display: none; margin: 12px 0;">
							<div class="notice notice-warning inline" style="margin: 0; padding: 12px;">
								<p><strong><?php esc_html_e( 'Copy this key now. It will not be shown again:', 'enable-abilities-for-mcp' ); ?></strong></p>
								<p>
									<code id="ewpa-api-key-value" style="font-size: 14px; padding: 6px 10px; background: #f6f7f7; display: inline-block; word-break: break-all;"></code>
									<button type="button" class="button button-small ewpa-copy-btn" id="ewpa-copy-key" data-target="ewpa-api-key-value" style="margin-left: 8px;">
										<?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?>
									</button>
								</p>
							</div>
						</div>

						<div class="ewpa-key-actions" style="margin-top: 12px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
							<?php if ( $ewpa_has_key ) : ?>
								<button type="button" class="button" id="ewpa-regenerate-key">
									<?php esc_html_e( 'Regenerate API Key', 'enable-abilities-for-mcp' ); ?>
								</button>
								<button type="button" class="button button-link-delete" id="ewpa-revoke-key">
									<?php esc_html_e( 'Revoke API Key', 'enable-abilities-for-mcp' ); ?>
								</button>
							<?php else : ?>
								<button type="button" class="button button-primary" id="ewpa-generate-key">
									<?php esc_html_e( 'Generate API Key', 'enable-abilities-for-mcp' ); ?>
								</button>
							<?php endif; ?>
						</div>

					</div>
				</div>

				<?php /* ── Panel 4: Connect your AI client (shared examples) ─ */ ?>
				<div class="ewpa-auth-panel" style="padding: 20px; background: #f0f6fc; border-top: 3px solid #2271b1;">
					<h3 style="margin: 0 0 4px; font-size: 15px; display: flex; align-items: center; gap: 8px;">
						<span class="dashicons dashicons-rest-api" style="color: #2271b1;"></span>
						<?php esc_html_e( 'Connect your AI client', 'enable-abilities-for-mcp' ); ?>
					</h3>
					<p class="description" style="margin: 0 0 14px;">
						<?php esc_html_e( 'These examples work with both token methods — with Single Admin Bearer Token keep “Authorization: Bearer YOUR-API-KEY”; with Application Passwords replace it with “Authorization: Basic YOUR_BASE64_CREDENTIALS” (generated in Step 2 above). The claude.ai OAuth connector needs no manual config — just its URL.', 'enable-abilities-for-mcp' ); ?>
					</p>
							<?php
							$ewpa_bearer_json  = "{\n";
							$ewpa_bearer_json .= "  \"mcpServers\": {\n";
							$ewpa_bearer_json .= "    \"my-wordpress-site\": {\n";
							$ewpa_bearer_json .= "      \"command\": \"npx\",\n";
							$ewpa_bearer_json .= "      \"args\": [\n";
							$ewpa_bearer_json .= "        \"-y\",\n";
							$ewpa_bearer_json .= "        \"mcp-remote\",\n";
							$ewpa_bearer_json .= '        "' . esc_url( $mcp_url ) . "\",\n";
							$ewpa_bearer_json .= "        \"--header\",\n";
							$ewpa_bearer_json .= "        \"Authorization: Bearer YOUR-API-KEY\"\n";
							$ewpa_bearer_json .= "      ]\n";
							$ewpa_bearer_json .= "    }\n";
							$ewpa_bearer_json .= "  }\n";
							$ewpa_bearer_json .= '}';

							$ewpa_codex_toml  = "[mcp_servers.my-wordpress-site]\n";
							$ewpa_codex_toml .= "command = \"npx\"\n";
							$ewpa_codex_toml .= "args = [\n";
							$ewpa_codex_toml .= "  \"-y\",\n";
							$ewpa_codex_toml .= "  \"mcp-remote\",\n";
							$ewpa_codex_toml .= '  "' . esc_url( $mcp_url ) . "\",\n";
							$ewpa_codex_toml .= "  \"--header\",\n";
							$ewpa_codex_toml .= "  \"Authorization: Bearer YOUR-API-KEY\"\n";
							$ewpa_codex_toml .= ']';

							$ewpa_antigravity_json  = "{\n";
							$ewpa_antigravity_json .= "  \"mcpServers\": {\n";
							$ewpa_antigravity_json .= "    \"my-wordpress-site\": {\n";
							$ewpa_antigravity_json .= '      "serverUrl": "' . esc_url( $mcp_url ) . "\",\n";
							$ewpa_antigravity_json .= "      \"headers\": {\n";
							$ewpa_antigravity_json .= "        \"Authorization\": \"Bearer YOUR-API-KEY\"\n";
							$ewpa_antigravity_json .= "      }\n";
							$ewpa_antigravity_json .= "    }\n";
							$ewpa_antigravity_json .= "  }\n";
							$ewpa_antigravity_json .= '}';
							?>

							<details open style="margin-bottom: 10px; border: 1px solid #dcdcde; border-radius: 4px; padding: 10px 14px;">
								<summary style="cursor: pointer; font-weight: 600; font-size: 13px;"><?php esc_html_e( 'Claude Desktop / Claude Code', 'enable-abilities-for-mcp' ); ?></summary>
								<p class="description" style="margin: 8px 0 6px;">
									<?php
									printf(
										/* translators: %s: config file name */
										esc_html__( 'Add this block to %s (Claude Desktop → Settings → Developer → Edit Config). For Claude Code, the same server can be added with "claude mcp add-json".', 'enable-abilities-for-mcp' ),
										'<code>claude_desktop_config.json</code>'
									);
									?>
								</p>
								<div style="position: relative;">
									<pre id="ewpa-bearer-config" style="background: #1e1e1e; color: #d4d4d4; padding: 14px 16px; border-radius: 4px; overflow-x: auto; font-size: 13px; line-height: 1.5; margin: 0;"><code style="color: inherit; background: none;"><?php echo esc_html( $ewpa_bearer_json ); ?></code></pre>
									<button type="button" class="button ewpa-copy-btn" data-target="ewpa-bearer-config" style="position: absolute; top: 8px; right: 8px;">
										<?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?>
									</button>
								</div>
							</details>

							<details style="margin-bottom: 10px; border: 1px solid #dcdcde; border-radius: 4px; padding: 10px 14px;">
								<summary style="cursor: pointer; font-weight: 600; font-size: 13px;"><?php esc_html_e( 'OpenAI Codex CLI', 'enable-abilities-for-mcp' ); ?></summary>
								<p class="description" style="margin: 8px 0 6px;">
									<?php
									printf(
										/* translators: %s: config file path */
										esc_html__( 'Add this block to %s (create the file if it does not exist):', 'enable-abilities-for-mcp' ),
										'<code>~/.codex/config.toml</code>'
									);
									?>
								</p>
								<div style="position: relative;">
									<pre id="ewpa-codex-config" style="background: #1e1e1e; color: #d4d4d4; padding: 14px 16px; border-radius: 4px; overflow-x: auto; font-size: 13px; line-height: 1.5; margin: 0;"><code style="color: inherit; background: none;"><?php echo esc_html( $ewpa_codex_toml ); ?></code></pre>
									<button type="button" class="button ewpa-copy-btn" data-target="ewpa-codex-config" style="position: absolute; top: 8px; right: 8px;">
										<?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?>
									</button>
								</div>
							</details>

							<details style="margin-bottom: 10px; border: 1px solid #dcdcde; border-radius: 4px; padding: 10px 14px;">
								<summary style="cursor: pointer; font-weight: 600; font-size: 13px;"><?php esc_html_e( 'Google Antigravity', 'enable-abilities-for-mcp' ); ?></summary>
								<p class="description" style="margin: 8px 0 6px;">
									<?php
									printf(
										/* translators: %s: config file name */
										esc_html__( 'In the Agent side panel open “···” → MCP Servers → Manage MCP Servers → View raw config, and add this block to %s. Antigravity connects to the endpoint directly — no npx needed.', 'enable-abilities-for-mcp' ),
										'<code>mcp_config.json</code>'
									);
									?>
								</p>
								<div style="position: relative;">
									<pre id="ewpa-antigravity-config" style="background: #1e1e1e; color: #d4d4d4; padding: 14px 16px; border-radius: 4px; overflow-x: auto; font-size: 13px; line-height: 1.5; margin: 0;"><code style="color: inherit; background: none;"><?php echo esc_html( $ewpa_antigravity_json ); ?></code></pre>
									<button type="button" class="button ewpa-copy-btn" data-target="ewpa-antigravity-config" style="position: absolute; top: 8px; right: 8px;">
										<?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?>
									</button>
								</div>
							</details>

					<?php /* MCP endpoint — shared by every client */ ?>
					<h4 style="margin: 12px 0 6px; font-size: 13px;"><?php esc_html_e( 'MCP Endpoint URL', 'enable-abilities-for-mcp' ); ?></h4>
					<div style="display: flex; align-items: center; gap: 8px;">
						<code id="ewpa-mcp-url" style="display: block; flex: 1; padding: 8px 12px; background: #f6f7f7; border: 1px solid #dcdcde; word-break: break-all;">
							<?php echo esc_url( $mcp_url ); ?>
						</code>
						<button type="button" class="button ewpa-copy-btn" data-target="ewpa-mcp-url">
							<?php esc_html_e( 'Copy', 'enable-abilities-for-mcp' ); ?>
						</button>
					</div>
					<p class="description" style="margin-top: 10px;">
						<?php esc_html_e( 'The name “my-wordpress-site” is just an identifier — rename it to anything meaningful and use it to invoke this MCP server from your AI client (e.g. “use my-wordpress-site to…”).', 'enable-abilities-for-mcp' ); ?>
					</p>
				</div>

			</div>
		</div>

		</div><?php /* /ewpa-tab-panel connection */ ?>

		<?php /* ══ TAB: Activity Log ═══════════════════════════════════════ */ ?>
		<div class="ewpa-tab-panel" id="ewpa-tab-logs" role="tabpanel">
		<?php ewpa_render_activity_log_section(); ?>
		</div><?php /* /ewpa-tab-panel logs */ ?>

		<?php /* ══ TAB: Abilities ══════════════════════════════════════════ */ ?>
		<div class="ewpa-tab-panel" id="ewpa-tab-abilities" role="tabpanel">
		<form method="post" action="">
			<?php wp_nonce_field( 'ewpa_save_settings', 'ewpa_save_nonce' ); ?>
			<?php // Marks a form that reports which third-party abilities it offered, even when it offered none. ?>
			<input type="hidden" name="ewpa_tp_form" value="1">

			<div class="ewpa-toolbar">
				<div class="ewpa-toolbar-left">
					<span class="ewpa-counter">
						<strong id="ewpa-enabled-count">0</strong> / <strong id="ewpa-total-count">0</strong>
						<?php esc_html_e( 'abilities enabled', 'enable-abilities-for-mcp' ); ?>
					</span>
				</div>
				<div class="ewpa-toolbar-right">
					<button type="button" class="button" id="ewpa-enable-all">
						<?php esc_html_e( 'Enable All', 'enable-abilities-for-mcp' ); ?>
					</button>
					<button type="button" class="button" id="ewpa-disable-all">
						<?php esc_html_e( 'Disable All', 'enable-abilities-for-mcp' ); ?>
					</button>
				</div>
			</div>

			<?php foreach ( $registry as $section_key => $section ) : ?>
				<?php
				$ewpa_section_enabled = count( array_filter( array_keys( $section['abilities'] ), 'ewpa_is_ability_enabled' ) );
				?>
				<div class="ewpa-section ewpa-collapsible" data-section="<?php echo esc_attr( $section_key ); ?>">
					<div class="ewpa-section-header">
						<?php ewpa_render_section_expand_button( $section_key, $section['section_label'] ); ?>
						<div class="ewpa-section-title">
							<span class="dashicons <?php echo esc_attr( $section['section_icon'] ); ?>"></span>
							<div>
								<h2>
									<?php echo esc_html( $section['section_label'] ); ?>
									<?php if ( ! empty( $section['section_badge'] ) ) : ?>
										<span class="ewpa-badge ewpa-badge-<?php echo esc_attr( $section['section_badge'] ); ?>">
											<?php esc_html_e( 'Caution', 'enable-abilities-for-mcp' ); ?>
										</span>
									<?php endif; ?>
								</h2>
								<p class="ewpa-section-desc"><?php echo esc_html( $section['section_desc'] ); ?></p>
							</div>
						</div>
						<?php ewpa_render_section_count( $section_key, $ewpa_section_enabled, count( $section['abilities'] ) ); ?>
						<label class="ewpa-section-toggle">
							<input type="checkbox" class="ewpa-section-check" data-section="<?php echo esc_attr( $section_key ); ?>">
							<span><?php esc_html_e( 'All', 'enable-abilities-for-mcp' ); ?></span>
						</label>
					</div>
					<div class="ewpa-section-body" id="ewpa-section-body-<?php echo esc_attr( $section_key ); ?>">
						<?php
						if ( ! empty( $section['section_notice'] ) && is_callable( $section['section_notice'] ) ) {
							$notice_html = call_user_func( $section['section_notice'] );
							if ( $notice_html ) {
								echo wp_kses_post( $notice_html );
							}
						}
						?>
						<?php foreach ( $section['abilities'] as $ability_key => $ability ) : ?>
							<div class="ewpa-ability">
								<label class="ewpa-switch">
									<input
										type="checkbox"
										name="ewpa_abilities[]"
										value="<?php echo esc_attr( $ability_key ); ?>"
										class="ewpa-ability-check"
										data-section="<?php echo esc_attr( $section_key ); ?>"
										<?php checked( ewpa_is_ability_enabled( $ability_key ) ); ?>
									>
									<span class="ewpa-slider"></span>
								</label>
								<div class="ewpa-ability-info">
									<strong><?php echo esc_html( $ability['label'] ); ?></strong>
									<code class="ewpa-ability-key"><?php echo esc_html( $ability_key ); ?></code>
									<p><?php echo esc_html( $ability['desc'] ); ?></p>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endforeach; ?>

			<?php /* ── Third-party abilities (registered by other plugins) ── */ ?>
			<?php
			if ( function_exists( 'wp_get_abilities' ) ) {
				wp_get_abilities(); // Initializes the registry so the snapshot below is fresh.
			}
			$ewpa_tp_sections = ewpa_tp_get_sections();
			$ewpa_tp_disabled = ewpa_tp_get_disabled();
			?>
			<?php foreach ( $ewpa_tp_sections as $tp_ns => $tp_abilities ) : ?>
				<?php
				$ewpa_tp_enabled = count( array_diff( array_keys( $tp_abilities ), $ewpa_tp_disabled ) );
				?>
				<div class="ewpa-section ewpa-collapsible" data-section="tp-<?php echo esc_attr( $tp_ns ); ?>">
					<div class="ewpa-section-header">
						<?php ewpa_render_section_expand_button( 'tp-' . $tp_ns, ucfirst( $tp_ns ) ); ?>
						<div class="ewpa-section-title">
							<span class="dashicons dashicons-admin-plugins"></span>
							<div>
								<h2>
									<?php echo esc_html( ucfirst( $tp_ns ) ); ?>
									<span class="ewpa-badge" style="background: #2271b1; color: #fff;">
										<?php esc_html_e( 'Third-party', 'enable-abilities-for-mcp' ); ?>
									</span>
								</h2>
								<p class="ewpa-section-desc">
									<?php
									printf(
										/* translators: %s: ability namespace */
										esc_html__( 'Abilities registered by another plugin (namespace "%s"). Disabling one removes it from every MCP server on this site.', 'enable-abilities-for-mcp' ),
										esc_html( $tp_ns )
									);
									?>
								</p>
							</div>
						</div>
						<?php ewpa_render_section_count( 'tp-' . $tp_ns, $ewpa_tp_enabled, count( $tp_abilities ) ); ?>
						<label class="ewpa-section-toggle">
							<input type="checkbox" class="ewpa-section-check" data-section="tp-<?php echo esc_attr( $tp_ns ); ?>">
							<span><?php esc_html_e( 'All', 'enable-abilities-for-mcp' ); ?></span>
						</label>
					</div>
					<div class="ewpa-section-body" id="ewpa-section-body-tp-<?php echo esc_attr( $tp_ns ); ?>">
						<?php foreach ( $tp_abilities as $tp_key => $tp_info ) : ?>
							<div class="ewpa-ability">
								<label class="ewpa-switch">
									<input type="hidden" name="ewpa_tp_offered[]" value="<?php echo esc_attr( $tp_key ); ?>">
									<input
										type="checkbox"
										name="ewpa_tp_abilities[]"
										value="<?php echo esc_attr( $tp_key ); ?>"
										class="ewpa-ability-check"
										data-section="tp-<?php echo esc_attr( $tp_ns ); ?>"
										<?php checked( ! in_array( $tp_key, $ewpa_tp_disabled, true ) ); ?>
									>
									<span class="ewpa-slider"></span>
								</label>
								<div class="ewpa-ability-info">
									<strong><?php echo esc_html( $tp_info['label'] ); ?></strong>
									<code class="ewpa-ability-key"><?php echo esc_html( $tp_key ); ?></code>
									<p><?php echo esc_html( $tp_info['desc'] ); ?></p>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endforeach; ?>

			<?php submit_button( __( 'Save Changes', 'enable-abilities-for-mcp' ), 'primary large', 'submit', true, array( 'id' => 'ewpa-save-btn' ) ); ?>
		</form>
		</div><?php /* /ewpa-tab-panel abilities */ ?>

	</div><?php /* /wrap */ ?>

	<?php
}

/**
 * Renders the button that expands or collapses an abilities section.
 *
 * @param string $section_key   Section key, used to reference the section body.
 * @param string $section_label Section label, used in the accessible name.
 */
function ewpa_render_section_expand_button( string $section_key, string $section_label ): void {
	?>
	<button type="button" class="ewpa-section-expand" aria-expanded="true" aria-controls="ewpa-section-body-<?php echo esc_attr( $section_key ); ?>">
		<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
		<span class="screen-reader-text">
			<?php
			/* translators: %s: abilities section name */
			echo esc_html( sprintf( __( 'Show or hide the %s abilities', 'enable-abilities-for-mcp' ), $section_label ) );
			?>
		</span>
	</button>
	<?php
}

/**
 * Renders the enabled/total counter of an abilities section.
 *
 * @param string $section_key Section key.
 * @param int    $enabled     Abilities enabled in the section.
 * @param int    $total       Abilities in the section.
 */
function ewpa_render_section_count( string $section_key, int $enabled, int $total ): void {
	?>
	<span
		class="ewpa-section-count"
		data-section="<?php echo esc_attr( $section_key ); ?>"
		title="<?php echo esc_attr( sprintf( ewpa_section_count_label(), $enabled, $total ) ); ?>"
	><?php echo esc_html( $enabled . '/' . $total ); ?></span>
	<?php
}

/**
 * Returns the translatable description of a section counter.
 *
 * @return string Format with the enabled count (%1$d) and the total (%2$d).
 */
function ewpa_section_count_label(): string {
	/* translators: 1: abilities enabled in the section, 2: abilities in the section */
	return __( '%1$d of %2$d abilities enabled', 'enable-abilities-for-mcp' );
}

/**
 * Renders the Activity Log section inside the settings page.
 */
function ewpa_render_activity_log_section(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination on admin page, no state change.
	$current_page = isset( $_GET['ewpa_log_page'] ) ? max( 1, absint( $_GET['ewpa_log_page'] ) ) : 1;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter on admin page, no state change.
	$filter_user = isset( $_GET['ewpa_log_user'] ) ? absint( $_GET['ewpa_log_user'] ) : 0;

	$data        = ewpa_get_activity_logs(
		array(
			'page'    => $current_page,
			'user_id' => $filter_user,
		)
	);
	$logs        = $data['logs'];
	$total       = $data['total'];
	$per_page    = 20;
	$total_pages = (int) ceil( $total / $per_page );

	$log_users = ewpa_get_log_users();
	$base_url  = admin_url( 'options-general.php?page=ewpa-settings&ewpa_tab=logs' );
	?>
	<div class="ewpa-section ewpa-log-section">
		<div class="ewpa-section-header">
			<div class="ewpa-section-title">
				<span class="dashicons dashicons-chart-bar"></span>
				<div>
					<h2><?php esc_html_e( 'Activity Log', 'enable-abilities-for-mcp' ); ?></h2>
					<p class="ewpa-section-desc">
						<?php esc_html_e( 'MCP ability executions per user — last 30 days.', 'enable-abilities-for-mcp' ); ?>
					</p>
				</div>
			</div>
		</div>
		<div class="ewpa-section-body" style="padding: 20px;">

			<?php /* Toolbar: filter + clear */ ?>
			<div style="display: flex; align-items: center; gap: 12px; margin-bottom: 16px; flex-wrap: wrap;">
				<form method="get" action="<?php echo esc_url( $base_url ); ?>" style="display: flex; align-items: center; gap: 8px;">
					<input type="hidden" name="page" value="ewpa-settings">
					<label for="ewpa-log-user-filter" style="font-weight: 600; white-space: nowrap;">
						<?php esc_html_e( 'User:', 'enable-abilities-for-mcp' ); ?>
					</label>
					<select id="ewpa-log-user-filter" name="ewpa_log_user" onchange="this.form.submit()">
						<option value="0" <?php selected( 0, $filter_user ); ?>>
							<?php esc_html_e( 'All users', 'enable-abilities-for-mcp' ); ?>
						</option>
						<?php foreach ( $log_users as $lu ) : ?>
							<option value="<?php echo esc_attr( $lu->user_id ); ?>" <?php selected( (int) $lu->user_id, $filter_user ); ?>>
								<?php echo esc_html( $lu->user_login ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</form>

				<div style="margin-left: auto; display: flex; gap: 8px;">
					<?php if ( $filter_user ) : ?>
						<button type="button" class="button ewpa-clear-logs" data-user="<?php echo esc_attr( $filter_user ); ?>">
							<?php esc_html_e( 'Clear logs for this user', 'enable-abilities-for-mcp' ); ?>
						</button>
					<?php endif; ?>
					<?php if ( $total > 0 ) : ?>
						<button type="button" class="button button-link-delete ewpa-clear-logs" data-user="0">
							<?php esc_html_e( 'Clear all logs', 'enable-abilities-for-mcp' ); ?>
						</button>
					<?php endif; ?>
				</div>
			</div>

			<?php /* Log table */ ?>
			<?php if ( empty( $logs ) ) : ?>
				<p class="description">
					<?php esc_html_e( 'No activity recorded yet. Logs will appear here once users start calling abilities via MCP.', 'enable-abilities-for-mcp' ); ?>
				</p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped" style="border-radius: 4px; overflow: hidden;">
					<thead>
						<tr>
							<th style="width: 160px;"><?php esc_html_e( 'Date / Time', 'enable-abilities-for-mcp' ); ?></th>
							<th style="width: 130px;"><?php esc_html_e( 'User', 'enable-abilities-for-mcp' ); ?></th>
							<th><?php esc_html_e( 'Ability', 'enable-abilities-for-mcp' ); ?></th>
							<th style="width: 90px;"><?php esc_html_e( 'Status', 'enable-abilities-for-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td style="white-space: nowrap;">
									<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $log->created_at ) ) ); ?>
								</td>
								<td>
									<?php if ( $log->user_id && $log->user_login ) : ?>
										<a href="<?php echo esc_url( get_edit_user_link( $log->user_id ) ); ?>">
											<?php echo esc_html( $log->user_login ); ?>
										</a>
									<?php else : ?>
										<span class="description"><?php esc_html_e( 'Unknown', 'enable-abilities-for-mcp' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<code style="font-size: 12px;"><?php echo esc_html( $log->ability ); ?></code>
								</td>
								<td>
									<?php if ( 'success' === $log->status ) : ?>
										<span style="color: #00a32a; font-weight: 600;">&#10003; <?php esc_html_e( 'Success', 'enable-abilities-for-mcp' ); ?></span>
									<?php else : ?>
										<span style="color: #d63638; font-weight: 600;">&#10007; <?php esc_html_e( 'Error', 'enable-abilities-for-mcp' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php /* Pagination */ ?>
				<?php if ( $total_pages > 1 ) : ?>
					<div class="tablenav bottom" style="margin-top: 8px;">
						<div class="tablenav-pages" style="display: flex; align-items: center; gap: 6px; float: right;">
							<span class="displaying-num">
								<?php
								printf(
									/* translators: %d: total entries */
									esc_html( _n( '%d entry', '%d entries', $total, 'enable-abilities-for-mcp' ) ),
									(int) $total
								);
								?>
							</span>
							<?php if ( $current_page > 1 ) : ?>
								<a class="button" href="
								<?php
								echo esc_url(
									add_query_arg(
										array(
											'ewpa_log_page' => $current_page - 1,
											'ewpa_log_user' => $filter_user,
										),
										$base_url
									)
								);
								?>
														">
									&lsaquo;
								</a>
							<?php endif; ?>
							<span><?php echo esc_html( $current_page . ' / ' . $total_pages ); ?></span>
							<?php if ( $current_page < $total_pages ) : ?>
								<a class="button" href="
								<?php
								echo esc_url(
									add_query_arg(
										array(
											'ewpa_log_page' => $current_page + 1,
											'ewpa_log_user' => $filter_user,
										),
										$base_url
									)
								);
								?>
														">
									&rsaquo;
								</a>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>

			<?php endif; ?>

		</div>
	</div>
	<?php
}

/*
 * ==========================================================================
 * REVIEW REQUEST NOTICE
 * ==========================================================================
 * Invites admins to review the plugin on WordPress.org once their AI
 * assistant has actually used it (25+ logged ability executions). Three
 * states: later (snoozed 30 days), dismissed (never again), done.
 * ==========================================================================
 */

/**
 * Returns the review-notice state option.
 *
 * @return array { status: pending|later|dismissed|done, later_until: int }
 */
function ewpa_review_notice_state(): array {
	$state = get_option( 'ewpa_review_notice', array() );
	return wp_parse_args(
		is_array( $state ) ? $state : array(),
		array(
			'status'      => 'pending',
			'later_until' => 0,
		)
	);
}

/**
 * Counts logged ability executions (cached for an hour).
 *
 * @return int
 */
function ewpa_review_notice_activity_count(): int {
	$count = get_transient( 'ewpa_review_activity_count' );
	if ( false !== $count ) {
		return (int) $count;
	}

	global $wpdb;
	$table = ewpa_log_table();
	$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- internal table name, count only.

	set_transient( 'ewpa_review_activity_count', $count, HOUR_IN_SECONDS );

	return $count;
}

/**
 * Decides whether the review notice should render on the current screen.
 *
 * @return bool
 */
function ewpa_review_notice_should_show(): bool {
	if ( ! current_user_can( 'manage_options' ) ) {
		return false;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'settings_page_ewpa-settings' ), true ) ) {
		return false;
	}

	$state = ewpa_review_notice_state();

	if ( in_array( $state['status'], array( 'dismissed', 'done' ), true ) ) {
		return false;
	}

	if ( 'later' === $state['status'] && time() < (int) $state['later_until'] ) {
		return false;
	}

	/**
	 * Filters the minimum number of logged ability executions before the
	 * review notice appears.
	 *
	 * @param int $threshold Default 25.
	 */
	$threshold = (int) apply_filters( 'ewpa_review_notice_threshold', 25 );

	return ewpa_review_notice_activity_count() >= $threshold;
}

// AJAX: persist the review-notice action (later | dismiss | done).
add_action( 'wp_ajax_ewpa_review_notice', 'ewpa_ajax_review_notice' );

/**
 * AJAX handler for the review notice actions.
 */
function ewpa_ajax_review_notice(): void {
	check_ajax_referer( 'ewpa_review_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error();
	}

	$review_action = isset( $_POST['review_action'] ) ? sanitize_key( wp_unslash( $_POST['review_action'] ) ) : '';
	if ( ! in_array( $review_action, array( 'later', 'dismiss', 'done' ), true ) ) {
		wp_send_json_error();
	}

	$state = array(
		'status'      => 'later' === $review_action ? 'later' : ( 'dismiss' === $review_action ? 'dismissed' : 'done' ),
		'later_until' => 'later' === $review_action ? time() + ( 30 * DAY_IN_SECONDS ) : 0,
	);
	update_option( 'ewpa_review_notice', $state, false );

	// "Maybe later" just snoozes. The two final answers get a thank-you that the
	// page swaps in, which is the only place the Ko-fi link appears.
	if ( 'later' === $review_action ) {
		wp_send_json_success();
	}

	wp_send_json_success( array( 'thanks' => ewpa_review_notice_thanks_html() ) );
}

/**
 * Returns the thank-you shown after "Leave a review" or "Already reviewed".
 *
 * Kept out of the first notice on purpose: one ask at a time.
 *
 * @return string Escaped markup.
 */
function ewpa_review_notice_thanks_html(): string {
	$kofi_link = sprintf(
		'<a href="%1$s" target="_blank" rel="noopener noreferrer" style="color:#047A5C;font-weight:600;">%2$s</a>',
		esc_url( 'https://ko-fi.com/fabiomontenegro' ),
		esc_html__( 'buy me a coffee on Ko-fi', 'enable-abilities-for-mcp' )
	);

	return '<p style="margin:0 0 4px;font-size:14px;"><strong>'
		. esc_html__( 'Thanks for the support! 💚', 'enable-abilities-for-mcp' )
		. '</strong></p><p style="margin:0;">'
		. sprintf(
			/* translators: %s: link with the text "buy me a coffee on Ko-fi". */
			esc_html__( 'If you&#8217;d like to go one step further, you can %s.', 'enable-abilities-for-mcp' ),
			$kofi_link
		)
		. ' <em>— Fabio Montenegro</em></p>';
}

add_action( 'admin_notices', 'ewpa_render_review_notice' );

/**
 * Renders the review request notice.
 */
function ewpa_render_review_notice(): void {
	if ( ! ewpa_review_notice_should_show() ) {
		return;
	}

	$count      = ewpa_review_notice_activity_count();
	$review_url = 'https://wordpress.org/support/plugin/enable-abilities-for-mcp/reviews/#new-post';
	$nonce      = wp_create_nonce( 'ewpa_review_nonce' );
	?>
	<div class="notice notice-info" id="ewpa-review-notice" style="border-left-color:#06D6A0;padding:14px 16px;display:flex;gap:14px;align-items:flex-start;">
		<img src="<?php echo esc_url( EWPA_PLUGIN_URL . 'assets/img/enable-abilities-mark.svg' ); ?>" width="40" height="40" alt="" style="flex-shrink:0;margin-top:2px;" />
		<div class="ewpa-review-notice-content">
		<p style="margin:0 0 4px;font-size:14px;">
			<strong>
				<?php
				printf(
					/* translators: %s: number of ability executions logged. */
					esc_html__( 'Your AI assistant has already run %s actions on this site through Enable Abilities for MCP.', 'enable-abilities-for-mcp' ),
					esc_html( number_format_i18n( $count ) )
				);
				?>
			</strong>
		</p>
		<p style="margin:0 0 10px;">
			<?php esc_html_e( 'If the plugin is making your workflow easier, a 5-star review helps other WordPress + AI users find it — and keeps this free, open-source project moving.', 'enable-abilities-for-mcp' ); ?>
			<em>— Fabio Montenegro</em>
		</p>
		<p style="margin:0;">
			<a href="<?php echo esc_url( $review_url ); ?>" target="_blank" rel="noopener" class="button button-primary" data-ewpa-review="done" style="background:#06D6A0;border-color:#04B589;color:#0D1421;font-weight:600;">
				<?php esc_html_e( 'Leave a review ★', 'enable-abilities-for-mcp' ); ?>
			</a>
			<a href="#" class="button" data-ewpa-review="later" style="margin-left:6px;color:#0D1421;border-color:#5F6F84;">
				<?php esc_html_e( 'Maybe later', 'enable-abilities-for-mcp' ); ?>
			</a>
			<a href="#" data-ewpa-review="dismiss" style="margin-left:10px;text-decoration:none;color:#047A5C;">
				<?php esc_html_e( 'Already reviewed / don&#8217;t show again', 'enable-abilities-for-mcp' ); ?>
			</a>
		</p>
		</div>
	</div>
	<script>
	( function () {
		var notice = document.getElementById( 'ewpa-review-notice' );
		if ( ! notice ) {
			return;
		}
		var busy = false;
		var hide = function () {
			notice.style.transition = 'opacity .3s';
			notice.style.opacity = '0';
			setTimeout( function () { notice.remove(); }, 300 );
		};
		notice.addEventListener( 'click', function ( e ) {
			var el = e.target.closest( '[data-ewpa-review]' );
			if ( ! el ) {
				return;
			}
			if ( '#' === el.getAttribute( 'href' ) ) {
				e.preventDefault();
			}
			if ( busy ) {
				return;
			}
			busy = true;
			var reviewAction = el.getAttribute( 'data-ewpa-review' );
			var body = new URLSearchParams();
			body.append( 'action', 'ewpa_review_notice' );
			body.append( 'nonce', '<?php echo esc_js( $nonce ); ?>' );
			body.append( 'review_action', reviewAction );
			var request = fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } );
			if ( 'later' === reviewAction ) {
				hide();
				return;
			}
			// Leave a review / Already reviewed: swap in the thank-you the server returns.
			request.then( function ( r ) { return r.json(); } ).then( function ( res ) {
				var content = notice.querySelector( '.ewpa-review-notice-content' );
				if ( content && res && res.success && res.data && res.data.thanks ) {
					content.innerHTML = res.data.thanks;
					return;
				}
				hide();
			} ).catch( hide );
		} );
	} )();
	</script>
	<?php
}
