<?php
/**
 * Covers the hint for an OAuth connector pointed at the wrong MCP server URL.
 *
 * A connector that completed OAuth but was given the default MCP Adapter URL
 * (/wp-json/mcp/mcp-adapter-default-server) sends this plugin's OAuth JWT to a
 * route that does not read it. The adapter refuses with a generic permission
 * error. The hint replaces only that error with one that names the correct URL
 * (/wp-json/mcp/mcp-oauth-server). It never authenticates the request.
 *
 * Run: php tests/oauth-wrong-url-test.php
 */

// ─── Harness ─────────────────────────────────────────────────────────────────

$ewpa_pass = 0;
$ewpa_fail = 0;

/**
 * Records one expectation.
 *
 * @param string $name Check name.
 * @param bool   $ok   Whether it held.
 * @param string $got  Observed value, for a failure message.
 * @return void
 */
function ewpa_check( string $name, bool $ok, string $got = '' ): void {
	global $ewpa_pass, $ewpa_fail;

	if ( $ok ) {
		++$ewpa_pass;
		echo "PASS $name\n";
		return;
	}

	++$ewpa_fail;
	echo "FAIL $name", '' !== $got ? "  <- $got" : '', "\n";
}

// ─── WordPress doubles ───────────────────────────────────────────────────────

define( 'ABSPATH', __DIR__ . '/' );
define( 'EWPA_API_KEY_OPTION', 'ewpa_api_key' );

$GLOBALS['ewpa_options']      = array( 'ewpa_oauth_enabled' => 1 );
$GLOBALS['ewpa_filters']      = array();
$GLOBALS['ewpa_current_user'] = 0;
$GLOBALS['ewpa_set_user']     = array();
$GLOBALS['t_jwt_claims']      = array();

const EWPA_SITE        = 'https://example.test';
const EWPA_OAUTH_URL   = 'https://example.test/wp-json/mcp/mcp-oauth-server';
const EWPA_DEFAULT_URL = 'https://example.test/wp-json/mcp/mcp-adapter-default-server';

/**
 * @param string $option  Option name.
 * @param mixed  $default Default value.
 * @return mixed
 */
function get_option( $option, $default = false ) {
	return $GLOBALS['ewpa_options'][ $option ] ?? $default;
}

/**
 * @param string   $hook     Hook name.
 * @param callable $callback Callback.
 * @param int      $priority Priority.
 * @param int      $args     Accepted args.
 * @return bool
 */
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['ewpa_filters'][ $hook ][] = array( $callback, $priority, $args );
	return true;
}

/**
 * @param string $hook  Hook name.
 * @param mixed  $value Value.
 * @return mixed
 */
function apply_filters( $hook, $value ) {
	return $value;
}

/**
 * @return int
 */
function get_current_user_id() {
	return (int) $GLOBALS['ewpa_current_user'];
}

/**
 * Records any attempt to switch the current user. The hint must never call it.
 *
 * @param int $id User ID.
 * @return void
 */
function wp_set_current_user( $id ) {
	$GLOBALS['ewpa_set_user'][] = $id;
}

/**
 * @param int|null $blog_id Blog ID.
 * @param string   $path    Route path.
 * @return string
 */
function get_rest_url( $blog_id = null, $path = '' ) {
	return EWPA_SITE . '/wp-json/' . ltrim( (string) $path, '/' );
}

/**
 * @param string $path Route path.
 * @return string
 */
function rest_url( $path = '' ) {
	return get_rest_url( null, $path );
}

/**
 * @return string
 */
function home_url() {
	return EWPA_SITE;
}

/**
 * @param string $url URL.
 * @return string
 */
function esc_url_raw( $url ) {
	return (string) $url;
}

/**
 * @param string $text   Text.
 * @param string $domain Text domain.
 * @return string
 */
function __( $text, $domain = 'default' ) {
	$GLOBALS['ewpa_domains'][] = $domain;
	return (string) $text;
}

/**
 * @param mixed $thing Value.
 * @return bool
 */
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

/**
 * Minimal WP_Error.
 */
class WP_Error {
	/** @var string */
	public $code;
	/** @var string */
	public $message;
	/** @var mixed */
	public $data;

	/**
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param mixed  $data    Data.
	 */
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	/** @return string */
	public function get_error_code() {
		return $this->code;
	}

	/** @return string */
	public function get_error_message() {
		return $this->message;
	}

	/** @return mixed */
	public function get_error_data() {
		return $this->data;
	}
}

/**
 * Minimal REST request: a route and headers.
 */
class Ewpa_Test_Request {
	/** @var string */
	private $route;
	/** @var array */
	private $headers;

	/**
	 * @param string $route   Route.
	 * @param array  $headers Headers, lower-case keys.
	 */
	public function __construct( string $route, array $headers ) {
		$this->route   = $route;
		$this->headers = $headers;
	}

	/** @return string */
	public function get_route() {
		return $this->route;
	}

	/**
	 * @param string $key Header.
	 * @return string|null
	 */
	public function get_header( $key ) {
		return $this->headers[ strtolower( $key ) ] ?? null;
	}
}

require_once __DIR__ . '/doubles/mcp-oauth.php';

// ─── Subject ─────────────────────────────────────────────────────────────────

require_once dirname( __DIR__ ) . '/includes/auth.php';

// ─── Helpers ─────────────────────────────────────────────────────────────────

/**
 * The error WordPress produces when the adapter's permission check says no.
 *
 * @return WP_Error
 */
function ewpa_adapter_refusal(): WP_Error {
	return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
}

/**
 * Valid access-token claims, as the library mints them.
 *
 * @return array
 */
function ewpa_access_claims(): array {
	return array(
		'iss'         => EWPA_SITE,
		'aud'         => EWPA_OAUTH_URL,
		'sub'         => '1',
		'app_pass_id' => 'uuid-1',
		'client_id'   => 'client',
		'scope'       => 'mcp',
		'iat'         => time(),
		'exp'         => time() + 3600,
	);
}

/**
 * Runs the response through the plugin's rest_request_after_callbacks callbacks.
 *
 * @param mixed  $response Response so far.
 * @param string $route    Route served.
 * @param string $auth     Authorization header, or '' for none.
 * @return mixed
 */
function ewpa_after_callbacks( $response, string $route, string $auth ) {
	$request = new Ewpa_Test_Request( $route, '' === $auth ? array() : array( 'authorization' => $auth ) );

	foreach ( $GLOBALS['ewpa_filters']['rest_request_after_callbacks'] ?? array() as $entry ) {
		$response = call_user_func( $entry[0], $response, array(), $request );
	}

	return $response;
}

/**
 * Tells whether a response is the original adapter refusal, untouched.
 *
 * @param mixed $response Response.
 * @return bool
 */
function ewpa_is_untouched( $response ): bool {
	return $response instanceof WP_Error && 'rest_forbidden' === $response->get_error_code();
}

/**
 * Describes a response for a failure message.
 *
 * @param mixed $response Response.
 * @return string
 */
function ewpa_show( $response ): string {
	if ( $response instanceof WP_Error ) {
		return $response->get_error_code() . ': ' . $response->get_error_message() . ' ' . json_encode( $response->get_error_data() );
	}
	return var_export( $response, true );
}

const EWPA_DEFAULT_ROUTE = '/mcp/mcp-adapter-default-server';

// ─── Scenarios ───────────────────────────────────────────────────────────────

echo "== registration ==\n";
ewpa_check( 'the_hint_is_hooked_after_callbacks', ! empty( $GLOBALS['ewpa_filters']['rest_request_after_callbacks'] ) );
ewpa_check( 'the_hint_does_not_hook_authentication', 1 >= count( $GLOBALS['ewpa_filters']['determine_current_user'] ?? array() ) );

echo "\n== a valid OAuth JWT on the default server route ==\n";
$GLOBALS['t_jwt_claims'] = ewpa_access_claims();
$GLOBALS['ewpa_domains'] = array();
$ewpa_res                = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Bearer valid-token' );
$ewpa_data               = $ewpa_res instanceof WP_Error ? (array) $ewpa_res->get_error_data() : array();
ewpa_check( 'the_refusal_is_replaced_by_the_hint', $ewpa_res instanceof WP_Error && 'ewpa_oauth_wrong_server_url' === $ewpa_res->get_error_code(), ewpa_show( $ewpa_res ) );
ewpa_check( 'the_hint_is_a_401_or_403', in_array( $ewpa_data['status'] ?? 0, array( 401, 403 ), true ), ewpa_show( $ewpa_res ) );
ewpa_check( 'the_hint_names_the_oauth_server_url', $ewpa_res instanceof WP_Error && false !== strpos( $ewpa_res->get_error_message(), EWPA_OAUTH_URL ), ewpa_show( $ewpa_res ) );
ewpa_check( 'the_hint_does_not_suggest_the_default_url', $ewpa_res instanceof WP_Error && false === strpos( $ewpa_res->get_error_message(), 'mcp-adapter-default-server' ), ewpa_show( $ewpa_res ) );
ewpa_check( 'the_hint_leaks_no_token_or_claims', $ewpa_res instanceof WP_Error && false === strpos( ewpa_show( $ewpa_res ), 'valid-token' ) && false === strpos( ewpa_show( $ewpa_res ), 'uuid-1' ) && false === strpos( ewpa_show( $ewpa_res ), 'client' ), ewpa_show( $ewpa_res ) );
ewpa_check( 'the_user_stays_0', 0 === get_current_user_id() && array() === $GLOBALS['ewpa_set_user'] );
ewpa_check( 'the_hint_is_translatable', array( 'enable-abilities-for-mcp' ) === array_values( array_unique( (array) $GLOBALS['ewpa_domains'] ) ), implode( ',', (array) $GLOBALS['ewpa_domains'] ) );
ewpa_check( 'the_token_does_not_authenticate_through_the_api_key_filter', false === ewpa_authenticate_api_key( false ) );

echo "\n== previous behavior is kept ==\n";
$GLOBALS['t_jwt_claims'] = ewpa_access_claims();
$ewpa_res                = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Bearer forged-token' );
ewpa_check( 'an_invalid_signature_keeps_the_refusal', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$GLOBALS['t_jwt_claims']        = ewpa_access_claims();
$GLOBALS['t_jwt_claims']['aud'] = 'https://other.test/wp-json/mcp/mcp-oauth-server';
$ewpa_res                       = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Bearer valid-token' );
ewpa_check( 'a_wrong_audience_keeps_the_refusal', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$GLOBALS['t_jwt_claims'] = ewpa_access_claims();
unset( $GLOBALS['t_jwt_claims']['aud'] );
$GLOBALS['t_jwt_claims']['type'] = 'refresh';
$ewpa_res                        = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Bearer valid-token' );
ewpa_check( 'a_refresh_token_without_audience_keeps_the_refusal', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$GLOBALS['t_jwt_claims']        = ewpa_access_claims();
$GLOBALS['t_jwt_claims']['iss'] = 'https://staging.test';
$ewpa_res                       = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Bearer valid-token' );
ewpa_check( 'a_foreign_issuer_keeps_the_refusal', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$GLOBALS['t_jwt_claims'] = ewpa_access_claims();
$ewpa_res                = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Bearer abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJKL' );
ewpa_check( 'a_non_jwt_bearer_keeps_the_refusal', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$ewpa_res = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, '' );
ewpa_check( 'no_authorization_header_keeps_the_refusal', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$ewpa_res = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Basic dXNlcjpwYXNz' );
ewpa_check( 'a_basic_header_keeps_the_refusal', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$GLOBALS['t_jwt_claims'] = ewpa_access_claims();
$ewpa_ok                 = array( 'jsonrpc' => '2.0' );
$ewpa_res                = ewpa_after_callbacks( $ewpa_ok, '/mcp/mcp-oauth-server', 'Bearer valid-token' );
ewpa_check( 'the_correct_oauth_route_is_untouched_on_success', $ewpa_ok === $ewpa_res, ewpa_show( $ewpa_res ) );
$ewpa_res = ewpa_after_callbacks( ewpa_adapter_refusal(), '/mcp/mcp-oauth-server', 'Bearer valid-token' );
ewpa_check( 'the_correct_oauth_route_keeps_its_own_errors', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$ewpa_res = ewpa_after_callbacks( ewpa_adapter_refusal(), '/wp/v2/users', 'Bearer valid-token' );
ewpa_check( 'other_routes_are_untouched', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$ewpa_res = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE . '-extra', 'Bearer valid-token' );
ewpa_check( 'a_route_that_only_starts_like_the_default_is_untouched', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );

$ewpa_ok  = array( 'jsonrpc' => '2.0' );
$ewpa_res = ewpa_after_callbacks( $ewpa_ok, EWPA_DEFAULT_ROUTE, 'Bearer valid-token' );
ewpa_check( 'a_successful_default_route_response_is_untouched', $ewpa_ok === $ewpa_res, ewpa_show( $ewpa_res ) );

$ewpa_other = new WP_Error( 'rest_invalid_param', 'Bad.', array( 'status' => 400 ) );
$ewpa_res   = ewpa_after_callbacks( $ewpa_other, EWPA_DEFAULT_ROUTE, 'Bearer valid-token' );
ewpa_check( 'a_non_auth_error_is_untouched', $ewpa_other === $ewpa_res, ewpa_show( $ewpa_res ) );

$GLOBALS['ewpa_current_user'] = 5;
$ewpa_res                     = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Bearer valid-token' );
ewpa_check( 'a_logged_in_user_keeps_the_refusal', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );
$GLOBALS['ewpa_current_user'] = 0;

$GLOBALS['ewpa_options']['ewpa_oauth_enabled'] = 0;
$ewpa_res                                       = ewpa_after_callbacks( ewpa_adapter_refusal(), EWPA_DEFAULT_ROUTE, 'Bearer valid-token' );
ewpa_check( 'with_oauth_switched_off_the_refusal_is_kept', ewpa_is_untouched( $ewpa_res ), ewpa_show( $ewpa_res ) );
$GLOBALS['ewpa_options']['ewpa_oauth_enabled'] = 1;

ewpa_check( 'no_scenario_switched_the_current_user', array() === $GLOBALS['ewpa_set_user'] );

echo "\n$ewpa_pass passed, $ewpa_fail failed.\n";
exit( $ewpa_fail > 0 ? 1 : 0 );
