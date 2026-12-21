<?php
/**
 * Regression tests for the OAuth connector callback allowlist.
 *
 * These functions are the security boundary for RFC 7591 dynamic client
 * registration: a self-registered client may only ever return a user to a
 * URL the administrator listed. Run this suite whenever
 * includes/oauth-connectors.php changes and on every wp-media/mcp-oauth
 * upgrade.
 *
 * Run with: php tests/oauth-connectors-test.php
 *
 * @package EnableAbilitiesForMCP
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['ewpa_test_options'] = array();

/**
 * Minimal get_option() backed by an in-memory store.
 *
 * @param string $name    Option name.
 * @param mixed  $default Value returned when the option is absent.
 * @return mixed
 */
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['ewpa_test_options'] ) ? $GLOBALS['ewpa_test_options'][ $name ] : $default;
}

/*
 * wp_parse_url() and its helpers, copied verbatim from wp-includes/http.php.
 * A hand-written approximation would defeat the purpose: this suite exists to
 * catch parser-level redirect tricks, so the parser must be core's own.
 */

// phpcs:disable
function wp_parse_url( $url, $component = -1 ) {
	$to_unset = array();
	$url      = (string) $url;

	if ( str_starts_with( $url, '//' ) ) {
		$to_unset[] = 'scheme';
		$url        = 'placeholder:' . $url;
	} elseif ( str_starts_with( $url, '/' ) ) {
		$to_unset[] = 'scheme';
		$to_unset[] = 'host';
		$url        = 'placeholder://placeholder' . $url;
	}

	$parts = parse_url( $url );

	if ( false === $parts ) {
		// Parsing failure.
		return $parts;
	}

	// Remove the placeholder values.
	foreach ( $to_unset as $key ) {
		unset( $parts[ $key ] );
	}

	return _get_component_from_parsed_url_array( $parts, $component );
}

function _get_component_from_parsed_url_array( $url_parts, $component = -1 ) {
	if ( -1 === $component ) {
		return $url_parts;
	}

	$key = _wp_translate_php_url_constant_to_key( $component );
	if ( false !== $key && is_array( $url_parts ) && isset( $url_parts[ $key ] ) ) {
		return $url_parts[ $key ];
	} else {
		return null;
	}
}

function _wp_translate_php_url_constant_to_key( $constant ) {
	$translation = array(
		PHP_URL_SCHEME   => 'scheme',
		PHP_URL_HOST     => 'host',
		PHP_URL_PORT     => 'port',
		PHP_URL_USER     => 'user',
		PHP_URL_PASS     => 'pass',
		PHP_URL_PATH     => 'path',
		PHP_URL_QUERY    => 'query',
		PHP_URL_FRAGMENT => 'fragment',
	);

	return $translation[ $constant ] ?? false;
}
// phpcs:enable

require dirname( __DIR__ ) . '/includes/oauth-connectors.php';

$ewpa_failures = 0;
$ewpa_total    = 0;

/**
 * Records one boolean expectation.
 *
 * @param string $label    Case description.
 * @param bool   $expected Expected result.
 * @param bool   $actual   Actual result.
 */
function ewpa_check( string $label, bool $expected, bool $actual ): void {
	global $ewpa_failures, $ewpa_total;
	++$ewpa_total;

	if ( $expected === $actual ) {
		echo 'PASS ' . $label . PHP_EOL;
		return;
	}

	++$ewpa_failures;
	echo 'FAIL ' . $label . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' . PHP_EOL;
}

/**
 * Records one array expectation.
 *
 * @param string $label    Case description.
 * @param array  $expected Expected result.
 * @param array  $actual   Actual result.
 */
function ewpa_check_same( string $label, array $expected, array $actual ): void {
	global $ewpa_failures, $ewpa_total;
	++$ewpa_total;

	if ( $expected === $actual ) {
		echo 'PASS ' . $label . PHP_EOL;
		return;
	}

	++$ewpa_failures;
	echo 'FAIL ' . $label . PHP_EOL . '  expected: ' . var_export( $expected, true ) . PHP_EOL . '  got:      ' . var_export( $actual, true ) . PHP_EOL;
}

/**
 * Sets the stored allowlist. Null removes the option so defaults apply.
 *
 * @param string|null $raw Raw allowlist, or null for "never saved".
 */
function ewpa_set_allowlist( ?string $raw ): void {
	if ( null === $raw ) {
		unset( $GLOBALS['ewpa_test_options'][ EWPA_CALLBACKS_OPTION ] );
		return;
	}

	$GLOBALS['ewpa_test_options'][ EWPA_CALLBACKS_OPTION ] = $raw;
}

$backslash = chr( 92 );

echo '--- default allowlist (never saved) ---' . PHP_EOL;
ewpa_set_allowlist( null );
ewpa_check( 'accepts a ChatGPT connector callback from the defaults', true, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauth/conn_abc123' ) );
ewpa_check( 'accepts an exact default callback', true, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector_platform_oauth_redirect' ) );
ewpa_check( 'rejects a host absent from the defaults', false, ewpa_oauth_callback_is_allowed( 'https://evil.example.com/connector/oauth/abc' ) );

echo '--- pinned allowlist: rejections ---' . PHP_EOL;
ewpa_set_allowlist( 'https://chatgpt.com/connector/oauth/*' );
ewpa_check( 'rejects an off-list host', false, ewpa_oauth_callback_is_allowed( 'https://evil.example.com/steal' ) );
ewpa_check( 'rejects userinfo in the authority', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com@evil.example.com/connector/oauth/abc' ) );
ewpa_check( 'rejects user:pass in the authority', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com:x@evil.example.com/connector/oauth/abc' ) );
ewpa_check( 'rejects a backslash before the authority @', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com' . $backslash . '@evil.example.com/connector/oauth/abc' ) );
ewpa_check( 'rejects subdomain confusion', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com.evil.example.com/connector/oauth/abc' ) );
ewpa_check( 'rejects a port the pattern does not name', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com:8443/connector/oauth/abc' ) );
ewpa_check( 'rejects a lookalike path prefix', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauthX/abc' ) );
ewpa_check( 'rejects a query string smuggled through the wildcard', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauth/abc?next=https://evil.example.com' ) );
ewpa_check( 'rejects any fragment', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauth/abc#@evil.example.com' ) );
ewpa_check( 'rejects plain http on a non-loopback host', false, ewpa_oauth_callback_is_allowed( 'http://chatgpt.com/connector/oauth/abc' ) );
ewpa_check( 'rejects a protocol-relative URL', false, ewpa_oauth_callback_is_allowed( '//evil.example.com/connector/oauth/abc' ) );
ewpa_check( 'rejects a javascript: scheme', false, ewpa_oauth_callback_is_allowed( 'javascript://chatgpt.com/connector/oauth/abc' ) );
ewpa_check( 'rejects an empty string', false, ewpa_oauth_callback_is_allowed( '' ) );
ewpa_check( 'rejects whitespace only', false, ewpa_oauth_callback_is_allowed( '   ' ) );
ewpa_check( 'rejects a URI longer than 2000 characters', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauth/' . str_repeat( 'a', 2000 ) ) );

echo '--- pinned allowlist: acceptances ---' . PHP_EOL;
ewpa_check( 'accepts a legitimate connector callback', true, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauth/abc123' ) );
ewpa_check( 'accepts an uppercase host (DNS is case-insensitive)', true, ewpa_oauth_callback_is_allowed( 'https://CHATGPT.com/connector/oauth/abc' ) );
ewpa_check( 'accepts a deeper path under the wildcard', true, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauth/a/b/c' ) );
// An "@" after the first path slash is a literal path character, not userinfo
// (RFC 3986: the authority ends at that slash), so the destination host is
// still chatgpt.com. Accepting it is correct; this case guards against a
// future "fix" that would wrongly treat it as an attack.
ewpa_check( 'accepts an @ inside the path (host is still chatgpt.com)', true, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauth/x@evil.example.com/cb' ) );

echo '--- cleared allowlist ---' . PHP_EOL;
// An administrator who saves an empty list must block everything. Falling back
// to the defaults here would silently re-open what they meant to close.
ewpa_set_allowlist( '' );
ewpa_check( 'an empty saved allowlist blocks even a default callback', false, ewpa_oauth_callback_is_allowed( 'https://chatgpt.com/connector/oauth/abc123' ) );

echo '--- admin input parsing ---' . PHP_EOL;
$raw = implode(
	"\n",
	array(
		'# ChatGPT connectors',
		'https://chatgpt.com/connector/oauth/*',
		'',
		'https://*.example.com/cb',
		'ftp://chatgpt.com/cb',
		'chatgpt.com/no-scheme',
		'https://chatgpt.com/connector/oauth/*',
		'https://app.example.com/callback',
	)
);
ewpa_check_same(
	'keeps valid entries, drops comments, blanks, wildcard hosts, non-http schemes, schemeless entries and duplicates',
	array( 'https://chatgpt.com/connector/oauth/*', 'https://app.example.com/callback' ),
	ewpa_oauth_parse_callback_list( $raw )
);

echo '--- loopback (RFC 8252) ---' . PHP_EOL;
ewpa_check( '127.0.0.1 is loopback', true, ewpa_oauth_is_loopback_host( '127.0.0.1' ) );
ewpa_check( 'localhost is loopback', true, ewpa_oauth_is_loopback_host( 'localhost' ) );
ewpa_check( '::1 is loopback', true, ewpa_oauth_is_loopback_host( '::1' ) );
// PHP's parse_url() keeps the brackets around an IPv6 literal, so the host a
// matcher actually receives for http://[::1]:port/ is "[::1]", not "::1".
ewpa_check( '[::1] (as returned by parse_url) is loopback', true, ewpa_oauth_is_loopback_host( '[::1]' ) );
ewpa_check( 'a bracketed non-loopback host is not loopback', false, ewpa_oauth_is_loopback_host( '[evil.example.com]' ) );
ewpa_check( 'a bracketed IPv4 literal is not loopback (brackets are IPv6-only)', false, ewpa_oauth_is_loopback_host( '[127.0.0.1]' ) );
ewpa_check( '127.0.0.2 is not treated as loopback', false, ewpa_oauth_is_loopback_host( '127.0.0.2' ) );
ewpa_check( 'a public host is not loopback', false, ewpa_oauth_is_loopback_host( 'evil.example.com' ) );

ewpa_set_allowlist( 'http://127.0.0.1/callback' );
ewpa_check( 'accepts an IPv4 loopback callback on an ephemeral port', true, ewpa_oauth_callback_is_allowed( 'http://127.0.0.1:53214/callback' ) );
ewpa_check( 'rejects an IPv4 loopback callback on a different path', false, ewpa_oauth_callback_is_allowed( 'http://127.0.0.1:53214/other' ) );
ewpa_check( 'rejects a lookalike loopback host', false, ewpa_oauth_callback_is_allowed( 'http://localhost.evil.example.com/callback' ) );

ewpa_set_allowlist( 'http://[::1]/callback' );
ewpa_check( 'accepts an IPv6 loopback callback on an ephemeral port', true, ewpa_oauth_callback_is_allowed( 'http://[::1]:53214/callback' ) );

echo '--- authorization-time redirect_uri match ---' . PHP_EOL;
$registered = array( 'https://chatgpt.com/connector/oauth/abc123', 'http://127.0.0.1/callback' );
ewpa_check( 'exact https match', true, ewpa_oauth_redirect_uri_matches( 'https://chatgpt.com/connector/oauth/abc123', $registered ) );
ewpa_check( 'different https path does not match', false, ewpa_oauth_redirect_uri_matches( 'https://chatgpt.com/connector/oauth/other', $registered ) );
ewpa_check( 'added query string does not match', false, ewpa_oauth_redirect_uri_matches( 'https://chatgpt.com/connector/oauth/abc123?x=1', $registered ) );
ewpa_check( 'loopback on a different port matches', true, ewpa_oauth_redirect_uri_matches( 'http://127.0.0.1:61000/callback', $registered ) );
ewpa_check( 'loopback on a different path does not match', false, ewpa_oauth_redirect_uri_matches( 'http://127.0.0.1:61000/other', $registered ) );
ewpa_check( 'IPv6 loopback on a different port matches', true, ewpa_oauth_redirect_uri_matches( 'http://[::1]:61000/callback', array( 'http://[::1]/callback' ) ) );

/*
 * CIMD resolution. Transients live in their own in-memory store, the way a
 * persistent object cache (Redis) keeps them out of wp_options, so the
 * invalidation checks below cannot pass by deleting option rows.
 */
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

$GLOBALS['ewpa_test_transients'] = array();
$GLOBALS['ewpa_test_fetches']    = 0;
$GLOBALS['ewpa_test_http']       = array();

/**
 * Minimal WP_Error stand-in.
 */
class WP_Error {
	/**
	 * Error code.
	 *
	 * @var string
	 */
	private $code;

	/**
	 * Error message.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Builds the error.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 */
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}

	/**
	 * Returns the error code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		return $this->code;
	}

	/**
	 * Returns the error message.
	 *
	 * @return string
	 */
	public function get_error_message() {
		return $this->message;
	}
}

// phpcs:disable -- Minimal stand-ins for WordPress functions the CIMD resolver calls.
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function sanitize_text_field( $str ) {
	return trim( strip_tags( (string) $str ) );
}

function esc_url_raw( $url ) {
	return (string) $url;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['ewpa_test_options'][ $name ] = $value;
	return true;
}

function get_transient( $key ) {
	return $GLOBALS['ewpa_test_transients'][ $key ] ?? false;
}

function set_transient( $key, $value, $expiration = 0 ) {
	// Like WordPress without a persistent object cache on MySQL outside strict mode:
	// '_transient_timeout_' . $key has to fit wp_options.option_name (varchar 191), so
	// a longer name is silently truncated and the write still reports success.
	if ( strlen( $key ) > 172 ) {
		$GLOBALS['ewpa_test_transients'][ substr( $key, 0, 172 ) ] = $value;
		return true;
	}

	$GLOBALS['ewpa_test_transients'][ $key ] = $value;
	return true;
}

function wp_safe_remote_get( $url, $args = array() ) {
	++$GLOBALS['ewpa_test_fetches'];
	return $GLOBALS['ewpa_test_http'];
}

function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'] ?? '';
}

function wp_remote_retrieve_body( $response ) {
	return $response['body'] ?? '';
}

function current_user_can( $cap ) {
	return in_array( $cap, $GLOBALS['ewpa_test_caps'] ?? array(), true );
}
// phpcs:enable

/**
 * Serves a metadata document for the next fetch.
 *
 * @param array<string, mixed> $doc  The document.
 * @param int                  $code HTTP status.
 */
function ewpa_serve_cimd( array $doc, int $code = 200 ): void {
	$GLOBALS['ewpa_test_http'] = array(
		'response' => array( 'code' => $code ),
		'body'     => json_encode( $doc ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress in this harness.
	);
}

/**
 * Starts a CIMD case with an empty cache and no fetches.
 */
function ewpa_reset_cimd(): void {
	$GLOBALS['ewpa_test_transients'] = array();
	$GLOBALS['ewpa_test_fetches']    = 0;
}

/**
 * Error code of a resolver result, or a marker for a non-error.
 *
 * @param mixed $result Resolver result.
 * @return string
 */
function ewpa_cimd_code( $result ): string {
	if ( is_wp_error( $result ) ) {
		return $result->get_error_code();
	}

	return is_array( $result ) ? 'record' : 'null';
}

$cimd_id  = 'https://chatgpt.com/oauth/conn_abc/client.json';
$cb_main  = 'https://chatgpt.com/connector_platform_oauth_redirect';
$cb_extra = 'https://chatgpt.com/aip/g-123/oauth/callback';
$cb_other = 'https://chatgpt.com/other/callback';
$cimd_doc = array(
	'client_id'     => $cimd_id,
	'client_name'   => 'ChatGPT',
	'client_uri'    => 'https://chatgpt.com',
	'redirect_uris' => array( $cb_main, $cb_extra ),
	'grant_types'   => array( 'authorization_code', 'refresh_token' ),
);

echo '--- CIMD: existing happy path ---' . PHP_EOL;
ewpa_reset_cimd();
ewpa_set_allowlist( $cb_main . "\n" . $cb_extra );
ewpa_serve_cimd( $cimd_doc );
$record = ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'resolves an allowed document to a record', true, is_array( $record ) );
ewpa_check_same(
	'record keeps the expected shape',
	array(
		'client_id'                  => $cimd_id,
		'client_name'                => 'ChatGPT',
		'client_uri'                 => 'https://chatgpt.com',
		'redirect_uris'              => array( $cb_main, $cb_extra ),
		'grant_types'                => array( 'authorization_code', 'refresh_token' ),
		'token_endpoint_auth_method' => 'none',
		'client_secret_hash'         => '',
		'source'                     => 'cimd',
		'publisher'                  => 'chatgpt.com',
	),
	array_diff_key( is_array( $record ) ? $record : array(), array( 'created' => true ) )
);
ewpa_check( 'record carries a created time', true, is_array( $record ) && is_int( $record['created'] ?? null ) );
$again = ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'a second resolve within the hour is served from cache', true, 1 === $GLOBALS['ewpa_test_fetches'] );
ewpa_check( 'the cached resolve returns the same redirect_uris', true, is_array( $again ) && array( $cb_main, $cb_extra ) === $again['redirect_uris'] );

ewpa_reset_cimd();
ewpa_serve_cimd( array_merge( $cimd_doc, array( 'client_name' => '' ) ) );
$record = ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'an empty client_name falls back to the publisher host', true, is_array( $record ) && 'chatgpt.com' === $record['client_name'] );

ewpa_reset_cimd();
ewpa_serve_cimd( array_merge( $cimd_doc, array( 'client_id' => 'https://chatgpt.com/oauth/other/client.json' ) ) );
ewpa_check( 'a document claiming another client_id is invalid', true, 'cimd_invalid' === ewpa_cimd_code( ewpa_oauth_resolve_cimd( $cimd_id ) ) );

ewpa_reset_cimd();
ewpa_serve_cimd( array_merge( $cimd_doc, array( 'grant_types' => array( 'client_credentials' ) ) ) );
ewpa_check( 'a document without authorization_code is invalid', true, 'cimd_invalid' === ewpa_cimd_code( ewpa_oauth_resolve_cimd( $cimd_id ) ) );

ewpa_reset_cimd();
ewpa_serve_cimd( $cimd_doc, 500 );
ewpa_check( 'an HTTP error reports cimd_fetch_failed', true, 'cimd_fetch_failed' === ewpa_cimd_code( ewpa_oauth_resolve_cimd( $cimd_id ) ) );
ewpa_serve_cimd( $cimd_doc );
ewpa_check( 'a fetch failure is not cached', true, 'record' === ewpa_cimd_code( ewpa_oauth_resolve_cimd( $cimd_id ) ) && 2 === $GLOBALS['ewpa_test_fetches'] );

ewpa_reset_cimd();
ewpa_set_allowlist( 'https://evil.example.com/callback' );
ewpa_check( 'a publisher host absent from the allowlist is not resolved', true, 'null' === ewpa_cimd_code( ewpa_oauth_resolve_cimd( $cimd_id ) ) );
ewpa_check( 'an untrusted host is never fetched', true, 0 === $GLOBALS['ewpa_test_fetches'] );

echo '--- CIMD: allowlist changes apply to cached documents ---' . PHP_EOL;
ewpa_reset_cimd();
ewpa_set_allowlist( $cb_other );
ewpa_serve_cimd( $cimd_doc );
$result = ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'a document with no allowed callback is refused', true, 'cimd_redirect_not_allowed' === ewpa_cimd_code( $result ) );
ewpa_check( 'the refusal names the callbacks the connector wants', true, is_wp_error( $result ) && false !== strpos( $result->get_error_message(), $cb_main . ', ' . $cb_extra ) );
ewpa_set_allowlist( $cb_other . "\n" . $cb_main );
$result = ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'adding the callback lets the same client resolve within the hour', true, is_array( $result ) && array( $cb_main ) === $result['redirect_uris'] );
ewpa_check( 'the retry reuses the cached document instead of refetching', true, 1 === $GLOBALS['ewpa_test_fetches'] );

ewpa_reset_cimd();
ewpa_set_allowlist( $cb_main );
ewpa_serve_cimd( $cimd_doc );
ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_set_allowlist( $cb_main . "\n" . $cb_extra );
$result = ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'a callback added later joins the cached client', true, is_array( $result ) && array( $cb_main, $cb_extra ) === $result['redirect_uris'] );

ewpa_reset_cimd();
ewpa_set_allowlist( $cb_main . "\n" . $cb_other );
ewpa_serve_cimd( $cimd_doc );
ewpa_check( 'the client resolves while its callback is allowed', true, 'record' === ewpa_cimd_code( ewpa_oauth_resolve_cimd( $cimd_id ) ) );
ewpa_set_allowlist( $cb_other );
ewpa_check( 'removing the callback refuses the cached client', true, 'cimd_redirect_not_allowed' === ewpa_cimd_code( ewpa_oauth_resolve_cimd( $cimd_id ) ) );
ewpa_set_allowlist( 'https://evil.example.com/callback' );
ewpa_check( 'removing the publisher host stops a cached client', true, 'null' === ewpa_cimd_code( ewpa_oauth_resolve_cimd( $cimd_id ) ) );
ewpa_check( 'no refetch happened along the way', true, 1 === $GLOBALS['ewpa_test_fetches'] );

echo '--- CIMD: saving the allowlist invalidates the cache ---' . PHP_EOL;
ewpa_reset_cimd();
ewpa_set_allowlist( $cb_main );
ewpa_serve_cimd( $cimd_doc );
ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_oauth_save_callback_allowlist( $cb_main . "\n" . $cb_extra );
ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'saving the allowlist makes the next resolve refetch', true, 2 === $GLOBALS['ewpa_test_fetches'] );
ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'the refetched document is cached again', true, 2 === $GLOBALS['ewpa_test_fetches'] );
ewpa_oauth_save_callback_allowlist( $cb_main . "\n" . $cb_extra );
ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'saving an unchanged allowlist still invalidates', true, 3 === $GLOBALS['ewpa_test_fetches'] );

/*
 * Refused callbacks, listed on the admin screen so the exact URL can be added.
 */
/**
 * Empties the refused-callback list.
 */
function ewpa_reset_refused(): void {
	unset( $GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ] );
}

/**
 * URIs in the stored refused-callback list, in stored order.
 *
 * @return string[]
 */
function ewpa_refused_uris(): array {
	return array_column( (array) ( $GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ] ?? array() ), 'uri' );
}

echo '--- refused callbacks: what gets recorded ---' . PHP_EOL;
ewpa_set_allowlist( $cb_main );
ewpa_reset_refused();
ewpa_oauth_record_refused_callback( 'https://grok.com/connectors/oauth/callback', 'Grok', 'register' );
ewpa_check_same( 'a refused https callback is recorded', array( 'https://grok.com/connectors/oauth/callback' ), ewpa_refused_uris() );
$entry = $GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ][0];
ewpa_check( 'the entry keeps the connector name and source', true, 'Grok' === $entry['client_name'] && 'register' === $entry['source'] && is_int( $entry['time'] ) );

ewpa_reset_refused();
foreach (
	array(
		'a wildcard'          => 'https://grok.com/*',
		'a space'             => 'https://grok.com/a b',
		'a line break'        => "https://grok.com/a\nhttps://evil.example.com/cb",
		'plain http'          => 'http://grok.com/callback',
		'a fragment'          => 'https://grok.com/callback#x',
		'userinfo'            => 'https://user:pass@grok.com/callback',
		'no host'             => 'https:///callback',
		'more than 500 bytes' => 'https://grok.com/' . str_repeat( 'a', 500 ),
	) as $label => $uri
) {
	ewpa_oauth_record_refused_callback( $uri, 'X', 'register' );
	ewpa_check( 'a callback with ' . $label . ' is not recorded', true, array() === ewpa_refused_uris() );
}
foreach (
	array(
		'a right-to-left override'  => "https://grok.com/\u{202E}kcabllac",
		'a zero-width space'        => "https://grok\u{200B}.com/callback",
		'a Unicode line separator'  => "https://grok.com/a\u{2028}b",
		'an invalid UTF-8 byte'     => "https://grok.com/\xff",
		'an internationalized host' => 'https://gröк.com/callback',
	) as $label => $uri
) {
	ewpa_oauth_record_refused_callback( $uri, 'X', 'register' );
	ewpa_check( 'a callback with ' . $label . ' is not recorded', true, array() === ewpa_refused_uris() );
}
ewpa_oauth_record_refused_callback( 'http://127.0.0.1:5000/callback', 'CLI', 'register' );
ewpa_check_same( 'a plain-http loopback callback is recorded', array( 'http://127.0.0.1:5000/callback' ), ewpa_refused_uris() );

ewpa_reset_refused();
ewpa_oauth_record_refused_callback( 'https://grok.com/a', '<b>Grok</b>', 'bogus' );
$entry = $GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ][0];
ewpa_check( 'the connector name is stripped of markup', true, 'Grok' === $entry['client_name'] );
ewpa_check( 'an unknown source falls back to register', true, 'register' === $entry['source'] );

ewpa_reset_refused();
ewpa_oauth_record_refused_callback( 'https://grok.com/a', str_repeat( 'ñ', 150 ), 'register' );
$entry = $GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ][0];
ewpa_check( 'a long multibyte name is cut to 100 whole characters', true, str_repeat( 'ñ', 100 ) === $entry['client_name'] );

echo '--- refused callbacks: list size and order ---' . PHP_EOL;
ewpa_reset_refused();
ewpa_oauth_record_refused_callback( 'https://grok.com/a', 'Grok', 'register' );
ewpa_oauth_record_refused_callback( 'https://grok.com/b', 'Grok', 'register' );
ewpa_oauth_record_refused_callback( 'https://grok.com/a', 'Grok', 'register' );
ewpa_check_same( 'a repeat within a minute is not written again', array( 'https://grok.com/b', 'https://grok.com/a' ), ewpa_refused_uris() );
$GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ][1]['time'] = time() - 120;
ewpa_oauth_record_refused_callback( 'https://grok.com/a', 'Grok', 'register' );
ewpa_check_same( 'a later repeat moves to the top without a duplicate', array( 'https://grok.com/a', 'https://grok.com/b' ), ewpa_refused_uris() );

ewpa_reset_refused();
for ( $i = 1; $i <= 12; $i++ ) {
	ewpa_oauth_record_refused_callback( 'https://grok.com/cb' . $i, 'Grok', 'register' );
}
ewpa_check( 'the list keeps only the 10 newest', true, 10 === count( ewpa_refused_uris() ) && 'https://grok.com/cb12' === ewpa_refused_uris()[0] && ! in_array( 'https://grok.com/cb2', ewpa_refused_uris(), true ) );

echo '--- refused callbacks: reading and pruning ---' . PHP_EOL;
ewpa_reset_refused();
ewpa_set_allowlist( $cb_main );
ewpa_oauth_record_refused_callback( 'https://grok.com/a', 'Grok', 'register' );
ewpa_oauth_record_refused_callback( 'https://www.cursor.com/bot/mcp/oauth/callback', 'Cursor', 'register' );
$GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ][1]['time'] = time() - 300;
ewpa_check_same( 'the list reads newest first', array( 'https://www.cursor.com/bot/mcp/oauth/callback', 'https://grok.com/a' ), array_column( ewpa_oauth_get_refused_callbacks(), 'uri' ) );
ewpa_set_allowlist( $cb_main . "\nhttps://grok.com/a" );
ewpa_check_same( 'a callback the allowlist now allows is not listed', array( 'https://www.cursor.com/bot/mcp/oauth/callback' ), array_column( ewpa_oauth_get_refused_callbacks(), 'uri' ) );
ewpa_oauth_save_callback_allowlist( $cb_main . "\nhttps://grok.com/a" );
ewpa_check_same( 'saving the allowlist prunes callbacks it now allows', array( 'https://www.cursor.com/bot/mcp/oauth/callback' ), ewpa_refused_uris() );
$GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ] = 'garbage';
ewpa_check_same( 'a corrupt stored value reads as an empty list', array(), ewpa_oauth_get_refused_callbacks() );

echo '--- refused callbacks: where they come from ---' . PHP_EOL;
ewpa_reset_refused();
ewpa_set_allowlist( $cb_main );
$result = ewpa_oauth_create_client(
	array(
		'client_name'   => 'Grok',
		'redirect_uris' => array( 'https://grok.com/connectors/oauth/callback' ),
	),
	'dcr'
);
ewpa_check( 'a self-registration with a refused callback still fails', true, is_wp_error( $result ) && 'invalid_redirect_uri' === $result->get_error_code() );
ewpa_check_same( 'and its callback is recorded', array( 'https://grok.com/connectors/oauth/callback' ), ewpa_refused_uris() );

ewpa_reset_refused();
ewpa_oauth_create_client( array( 'redirect_uris' => array( 'https://grok.com/connectors/oauth/callback' ) ), 'manual' );
ewpa_check_same( 'a client created by hand records nothing', array(), ewpa_refused_uris() );

$grok_client = array( 'client_name' => 'Grok' );
ewpa_reset_refused();
$GLOBALS['ewpa_test_caps'] = array( 'read' );
ewpa_oauth_record_authorize_refusal( 'https://grok.com/connectors/oauth/callback', $grok_client );
ewpa_check_same( 'a refusal at sign-in by a non-administrator records nothing', array(), ewpa_refused_uris() );
$GLOBALS['ewpa_test_caps'] = array( 'read', 'manage_options' );
ewpa_oauth_record_authorize_refusal( 'https://grok.com/connectors/oauth/callback', $grok_client );
ewpa_check_same( 'a refusal at sign-in by an administrator is recorded', array( 'https://grok.com/connectors/oauth/callback' ), ewpa_refused_uris() );
ewpa_check( 'recorded with the authorize source', true, 'authorize' === $GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ][0]['source'] );
ewpa_reset_refused();
ewpa_oauth_record_authorize_refusal( $cb_main, $grok_client );
ewpa_check_same( 'an allowed but unregistered callback is not recorded', array(), ewpa_refused_uris() );

ewpa_reset_cimd();
ewpa_reset_refused();
ewpa_set_allowlist( $cb_other );
ewpa_serve_cimd( array_merge( $cimd_doc, array( 'redirect_uris' => array( 'https://chatgpt.com/r1', 'https://chatgpt.com/r2', 'https://chatgpt.com/r3', 'https://chatgpt.com/r4' ) ) ) );
ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check( 'a metadata document records at most 3 of its callbacks', true, 3 === count( ewpa_refused_uris() ) && ! in_array( 'https://chatgpt.com/r4', ewpa_refused_uris(), true ) );

ewpa_reset_cimd();
ewpa_reset_refused();
ewpa_serve_cimd( $cimd_doc );
ewpa_oauth_resolve_cimd( $cimd_id );
ewpa_check_same( 'a metadata document with no allowed callback records its callbacks', array( $cb_extra, $cb_main ), ewpa_refused_uris() );
ewpa_check( 'recorded with the connector name and the cimd source', true, 'ChatGPT' === $GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ][0]['client_name'] && 'cimd' === $GLOBALS['ewpa_test_options'][ EWPA_REFUSED_CALLBACKS_OPTION ][0]['source'] );

// ─── Authorization with a long state (issue #7) ─────────────────────────────

/**
 * Thrown by the wp_die() and wp_redirect() stand-ins, so the handler stops where
 * WordPress would stop the request, instead of reaching exit.
 */
class Ewpa_Test_Halt extends Exception {
	/**
	 * What halted the request: 'die' or 'redirect'.
	 *
	 * @var string
	 */
	public $kind;

	/**
	 * Constructor.
	 *
	 * @param string $kind    'die' or 'redirect'.
	 * @param string $message Error message or redirect target.
	 */
	public function __construct( string $kind, string $message ) {
		parent::__construct( $message );
		$this->kind = $kind;
	}
}

// phpcs:disable -- Minimal stand-ins for what the authorize handler calls.
function wp_unslash( $value ) {
	return $value;
}

function esc_html( $text ) {
	return (string) $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return $text;
}

function wp_die( $message = '', $title = '', $args = array() ) {
	throw new Ewpa_Test_Halt( 'die', (string) $message );
}

function wp_redirect( $location, $status = 302 ) {
	throw new Ewpa_Test_Halt( 'redirect', (string) $location );
}

function home_url( $path = '' ) {
	return 'https://example.test' . $path;
}

function add_query_arg( $key, $value, $url ) {
	return $url . '?' . $key . '=' . $value;
}

function is_user_logged_in() {
	return true;
}

function get_current_user_id() {
	return 1;
}

function wp_using_ext_object_cache() {
	return false;
}
// phpcs:enable

/**
 * Runs the authorize handler for a client and returns how the request ended.
 *
 * @param string $client_id Client ID.
 * @param string $state     OAuth state.
 * @return Ewpa_Test_Halt|null
 */
function ewpa_run_authorize( string $client_id, string $state ): ?Ewpa_Test_Halt {
	$_GET = array(
		'client_id'             => $client_id,
		'redirect_uri'          => 'https://agent.meta.ai/api/hatch/oauth/callback',
		'response_type'         => 'code',
		'code_challenge'        => 'challenge',
		'code_challenge_method' => 'S256',
		'state'                 => $state,
	);

	try {
		ewpa_oauth_maybe_handle_authorize();
	} catch ( Ewpa_Test_Halt $halt ) {
		return $halt;
	}

	return null;
}

$GLOBALS['ewpa_test_options']['ewpa_oauth_enabled'] = true;
$GLOBALS['ewpa_test_options'][ EWPA_CONNECTORS_OPTION ] = true;
ewpa_set_allowlist( 'https://agent.meta.ai/api/hatch/oauth/callback' );
$muse = ewpa_oauth_create_client(
	array(
		'client_name'   => 'Muse',
		'redirect_uris' => array( 'https://agent.meta.ai/api/hatch/oauth/callback' ),
	),
	'dcr'
);
$long_state = str_repeat( 'a1B2c3D4e5', 18 );

ewpa_check( 'the long-state fixture is 180 characters', true, 180 === strlen( $long_state ) );

// Without the patched library the key is the bare state: 196 characters, too long.
$GLOBALS['ewpa_test_transients'] = array();
$halt = ewpa_run_authorize( (string) $muse['client_id'], $long_state );
ewpa_check( 'a state that cannot be stored stops the flow at once', true, null !== $halt && 'die' === $halt->kind );
ewpa_check( 'and says why, instead of a later "expired state"', true, null !== $halt && false !== strpos( $halt->getMessage(), 'could not store' ) );

// With the patched library the key is hashed, whatever the state length.
eval( 'namespace WPMedia\MCP\OAuth\Auth; class AuthorizeEndpoint { public static function state_key( string $state ): string { return "mcp_oauth_state_" . md5( $state ); } }' );

$GLOBALS['ewpa_test_transients'] = array();
$halt = ewpa_run_authorize( (string) $muse['client_id'], $long_state );
ewpa_check( 'a 180-character state reaches the consent step', true, null !== $halt && 'redirect' === $halt->kind && 0 === strpos( $halt->getMessage(), 'https://example.test/oauth/authorize-callback' ) );
ewpa_check( 'and is stored under the hashed key', true, isset( $GLOBALS['ewpa_test_transients'][ 'mcp_oauth_state_' . md5( $long_state ) ] ) );
ewpa_check( 'which the callback reads back', true, ewpa_oauth_state_key( $long_state ) === 'mcp_oauth_state_' . md5( $long_state ) );

$GLOBALS['ewpa_test_transients'] = array();
$halt = ewpa_run_authorize( (string) $muse['client_id'], 'short-state' );
ewpa_check( 'a short state still reaches the consent step', true, null !== $halt && 'redirect' === $halt->kind );
ewpa_check( 'and is stored with its data', true, 'short-state' === ( $GLOBALS['ewpa_test_transients'][ 'mcp_oauth_state_' . md5( 'short-state' ) ]['state'] ?? '' ) );

echo PHP_EOL;

if ( $ewpa_failures > 0 ) {
	echo $ewpa_failures . ' of ' . $ewpa_total . ' check(s) failed.' . PHP_EOL;
	exit( 1 );
}

echo $ewpa_total . ' check(s) passed.' . PHP_EOL;
