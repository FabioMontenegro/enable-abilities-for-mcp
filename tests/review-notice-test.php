<?php
/**
 * Covers the review notice's thank-you state (Ko-fi link).
 *
 * The notice first asks for a review. Clicking "Leave a review" or "Already
 * reviewed" stores the choice over AJAX and the notice then turns into a short
 * thank-you with a Ko-fi link. "Maybe later" just snoozes it. The Ko-fi link is
 * never part of the first notice: one ask at a time.
 *
 * The click itself is the AJAX handler, so these checks drive it directly and
 * read what it sends back to the page.
 *
 * Run: php tests/review-notice-test.php
 */

// ─── WordPress doubles ───────────────────────────────────────────────────────

// admin.php bails out immediately without this.
define( 'ABSPATH', __DIR__ . '/' );
define( 'EWPA_PLUGIN_FILE', dirname( __DIR__ ) . '/enable-abilities-for-mcp.php' );
define( 'EWPA_PLUGIN_URL', 'https://example.test/wp-content/plugins/enable-abilities-for-mcp/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['ewpa_caps']        = array( 'manage_options' );
$GLOBALS['ewpa_options']     = array();
$GLOBALS['ewpa_transients']  = array( 'ewpa_review_activity_count' => 40 );
$GLOBALS['ewpa_nonce_ok']    = true;
$GLOBALS['ewpa_screen']      = (object) array( 'id' => 'dashboard' );
$GLOBALS['ewpa_json_result'] = null;

/**
 * Thrown by the wp_send_json_* doubles, which never return in WordPress.
 */
class Ewpa_Json_Sent extends Exception {
}

/**
 * @param string $capability Capability to check.
 * @return bool
 */
function current_user_can( $capability ) {
	return in_array( $capability, $GLOBALS['ewpa_caps'], true );
}

/**
 * @param string $option  Option name.
 * @param mixed  $default Default value.
 * @return mixed
 */
function get_option( $option, $default = false ) {
	return $GLOBALS['ewpa_options'][ $option ] ?? $default;
}

/**
 * @param string $option Option name.
 * @param mixed  $value  Value.
 * @return bool
 */
function update_option( $option, $value ) {
	$GLOBALS['ewpa_options'][ $option ] = $value;
	return true;
}

/**
 * @param string $key Transient name.
 * @return mixed
 */
function get_transient( $key ) {
	return $GLOBALS['ewpa_transients'][ $key ] ?? false;
}

/**
 * @return object
 */
function get_current_screen() {
	return $GLOBALS['ewpa_screen'];
}

/**
 * @param array $args     Values.
 * @param array $defaults Defaults.
 * @return array
 */
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, (array) $args );
}

/**
 * @param string $action    Nonce action.
 * @param string $query_arg Request key.
 * @return bool
 */
function check_ajax_referer( $action, $query_arg ) {
	if ( ! $GLOBALS['ewpa_nonce_ok'] || 'ewpa_review_nonce' !== $action || 'nonce' !== $query_arg ) {
		$GLOBALS['ewpa_json_result'] = array( 'nonce_failed' => true );
		throw new Ewpa_Json_Sent();
	}
	return true;
}

/**
 * @param mixed $data Payload.
 * @return void
 */
function wp_send_json_success( $data = null ) {
	$GLOBALS['ewpa_json_result'] = array(
		'success' => true,
		'data'    => $data,
	);
	throw new Ewpa_Json_Sent();
}

/**
 * @param mixed $data Payload.
 * @return void
 */
function wp_send_json_error( $data = null ) {
	$GLOBALS['ewpa_json_result'] = array(
		'success' => false,
		'data'    => $data,
	);
	throw new Ewpa_Json_Sent();
}

/**
 * @param string $key Key.
 * @return string
 */
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

/**
 * @param mixed $value Value.
 * @return mixed
 */
function wp_unslash( $value ) {
	return $value;
}

/**
 * @param string $text Text to escape.
 * @return string
 */
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
}

/**
 * @param string $text Text to escape.
 * @return string
 */
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * @param string $url URL to escape.
 * @return string
 */
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}

/**
 * @param string $text Text.
 * @return string
 */
function esc_js( $text ) {
	return (string) $text;
}

/**
 * @param string $text   Text to translate.
 * @param string $domain Text domain.
 * @return string
 */
function esc_html__( $text, $domain = 'default' ) {
	$GLOBALS['ewpa_domains'][] = $domain;
	return esc_html( $text );
}

/**
 * @param string $text   Text to translate.
 * @param string $domain Text domain.
 * @return void
 */
function esc_html_e( $text, $domain = 'default' ) {
	echo esc_html__( $text, $domain ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Doubles in a test harness.
}

/**
 * @param string $text   Text to translate.
 * @param string $domain Text domain.
 * @return string
 */
function __( $text, $domain = 'default' ) {
	$GLOBALS['ewpa_domains'][] = $domain;
	return (string) $text;
}

/**
 * @param string $text   Text to translate.
 * @param string $domain Text domain.
 * @return string
 */
function esc_attr__( $text, $domain = 'default' ) {
	$GLOBALS['ewpa_domains'][] = $domain;
	return esc_attr( $text );
}

/**
 * @param int $number Number.
 * @return string
 */
function number_format_i18n( $number ) {
	return number_format( (float) $number );
}

/**
 * @param string $action Nonce action.
 * @return string
 */
function wp_create_nonce( $action ) {
	return 'nonce-' . $action;
}

// Everything else admin.php registers at load time is irrelevant here.
$GLOBALS['ewpa_noop_functions'] = array(
	'add_action',
	'add_filter',
	'apply_filters',
	'plugin_basename',
	'register_setting',
	'is_wp_error',
	'_n',
	'_x',
	'_e',
);

foreach ( $GLOBALS['ewpa_noop_functions'] as $ewpa_fn ) {
	if ( ! function_exists( $ewpa_fn ) ) {
		eval( 'function ' . $ewpa_fn . '() { return null; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Bulk doubles.
	}
}

// apply_filters is a no-op above: the threshold filter returns null, cast to 0,
// so the notice shows on any activity count.

// ─── Subject ─────────────────────────────────────────────────────────────────

require dirname( __DIR__ ) . '/includes/admin.php';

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

/**
 * Renders the first notice and returns its markup.
 *
 * @return string
 */
function ewpa_render(): string {
	ob_start();
	ewpa_render_review_notice();
	return (string) ob_get_clean();
}

/**
 * Simulates one click: posts the action to the AJAX handler.
 *
 * @param string $action later | dismiss | done.
 * @return array The JSON the page receives.
 */
function ewpa_click( string $action ): array {
	$GLOBALS['ewpa_json_result'] = null;
	$_POST                       = array(
		'nonce'         => 'nonce-ewpa_review_nonce',
		'review_action' => $action,
	);

	try {
		ewpa_ajax_review_notice();
	} catch ( Ewpa_Json_Sent $e ) {
		unset( $e );
	}

	return (array) $GLOBALS['ewpa_json_result'];
}

/**
 * Returns the thank-you markup a response carries, or ''.
 *
 * @param array $result JSON the page received.
 * @return string
 */
function ewpa_thanks_of( array $result ): string {
	return is_array( $result['data'] ?? null ) && isset( $result['data']['thanks'] ) ? (string) $result['data']['thanks'] : '';
}

const EWPA_KOFI = 'https://ko-fi.com/fabiomontenegro';

// ─── Scenarios ───────────────────────────────────────────────────────────────

echo "== before any click ==\n";
$ewpa_html = ewpa_render();
ewpa_check( 'the_first_notice_renders', false !== strpos( $ewpa_html, 'ewpa-review-notice' ), substr( $ewpa_html, 0, 200 ) );
ewpa_check( 'the_first_notice_asks_for_a_review', false !== strpos( $ewpa_html, 'Leave a review' ) );
ewpa_check( 'the_first_notice_has_no_ko_fi_link', false === stripos( $ewpa_html, 'ko-fi' ), $ewpa_html );
ewpa_check( 'the_first_notice_has_no_thank_you', false === strpos( $ewpa_html, 'Thanks for the support' ) );
ewpa_check( 'the_first_notice_keeps_the_three_choices', 3 === substr_count( $ewpa_html, 'data-ewpa-review=' ) );
ewpa_check( 'the_page_script_shows_the_thank_you_from_the_response', false !== strpos( $ewpa_html, 'content.innerHTML = res.data.thanks' ) );
ewpa_check( 'the_page_script_still_hides_the_notice_on_maybe_later', 1 === preg_match( "/'later' === reviewAction \) \{\s*hide\(\);/", $ewpa_html ) );

echo "\n== click: Leave a review ==\n";
$GLOBALS['ewpa_options'] = array();
$ewpa_res                = ewpa_click( 'done' );
$ewpa_thanks             = ewpa_thanks_of( $ewpa_res );
ewpa_check( 'leave_a_review_succeeds', true === ( $ewpa_res['success'] ?? null ), var_export( $ewpa_res, true ) );
ewpa_check( 'leave_a_review_is_stored_as_done', 'done' === ( $GLOBALS['ewpa_options']['ewpa_review_notice']['status'] ?? '' ) );
ewpa_check( 'leave_a_review_returns_the_thank_you', false !== strpos( $ewpa_thanks, 'Thanks for the support!' ), $ewpa_thanks );
ewpa_check( 'leave_a_review_returns_the_ko_fi_link', false !== strpos( $ewpa_thanks, 'href="' . EWPA_KOFI . '"' ), $ewpa_thanks );
ewpa_check( 'the_ko_fi_link_opens_a_new_tab', 1 === preg_match( '/<a [^>]*target="_blank"[^>]*>/', $ewpa_thanks ), $ewpa_thanks );
ewpa_check( 'the_ko_fi_link_has_noopener_noreferrer', 1 === preg_match( '/<a [^>]*rel="noopener noreferrer"[^>]*>/', $ewpa_thanks ), $ewpa_thanks );
ewpa_check( 'the_ko_fi_link_text_mentions_ko_fi', 1 === preg_match( '#<a [^>]*>[^<]*Ko-fi[^<]*</a>#', $ewpa_thanks ), $ewpa_thanks );

echo "\n== click: Already reviewed ==\n";
$GLOBALS['ewpa_options'] = array();
$ewpa_res                = ewpa_click( 'dismiss' );
$ewpa_thanks             = ewpa_thanks_of( $ewpa_res );
ewpa_check( 'already_reviewed_succeeds', true === ( $ewpa_res['success'] ?? null ) );
ewpa_check( 'already_reviewed_is_stored_as_dismissed', 'dismissed' === ( $GLOBALS['ewpa_options']['ewpa_review_notice']['status'] ?? '' ) );
ewpa_check( 'already_reviewed_returns_the_thank_you', false !== strpos( $ewpa_thanks, 'Thanks for the support!' ), $ewpa_thanks );
ewpa_check( 'already_reviewed_returns_the_ko_fi_link', false !== strpos( $ewpa_thanks, 'href="' . EWPA_KOFI . '"' ), $ewpa_thanks );

echo "\n== click: Maybe later ==\n";
$GLOBALS['ewpa_options'] = array();
$ewpa_res                = ewpa_click( 'later' );
ewpa_check( 'maybe_later_succeeds', true === ( $ewpa_res['success'] ?? null ) );
ewpa_check( 'maybe_later_is_stored_as_later', 'later' === ( $GLOBALS['ewpa_options']['ewpa_review_notice']['status'] ?? '' ) );
ewpa_check( 'maybe_later_gets_no_thank_you', '' === ewpa_thanks_of( $ewpa_res ) && false === stripos( (string) wp_json_encode_for_test( $ewpa_res ), 'ko-fi' ) );

echo "\n== the existing guards still hold ==\n";
$GLOBALS['ewpa_options']  = array();
$GLOBALS['ewpa_nonce_ok'] = false;
$ewpa_res                 = ewpa_click( 'done' );
ewpa_check( 'a_bad_nonce_stops_before_anything_is_stored', ! empty( $ewpa_res['nonce_failed'] ) && ! isset( $GLOBALS['ewpa_options']['ewpa_review_notice'] ) );
$GLOBALS['ewpa_nonce_ok'] = true;
$GLOBALS['ewpa_caps']     = array();
$ewpa_res                 = ewpa_click( 'done' );
ewpa_check( 'a_non_admin_gets_an_error_and_no_thank_you', false === ( $ewpa_res['success'] ?? null ) && '' === ewpa_thanks_of( $ewpa_res ) );
ewpa_check( 'a_non_admin_stores_nothing', ! isset( $GLOBALS['ewpa_options']['ewpa_review_notice'] ) );
$GLOBALS['ewpa_caps'] = array( 'manage_options' );
$ewpa_res             = ewpa_click( 'bogus' );
ewpa_check( 'an_unknown_action_gets_an_error_and_no_thank_you', false === ( $ewpa_res['success'] ?? null ) && '' === ewpa_thanks_of( $ewpa_res ) );

echo "\n== translation ==\n";
$GLOBALS['ewpa_domains'] = array();
ewpa_click( 'done' );
$ewpa_domains = array_unique( (array) ( $GLOBALS['ewpa_domains'] ?? array() ) );
ewpa_check( 'the_thank_you_strings_use_the_plugin_text_domain', array( 'enable-abilities-for-mcp' ) === array_values( $ewpa_domains ), implode( ',', $ewpa_domains ) );

/**
 * JSON-encodes a value without WordPress.
 *
 * @param mixed $value Value.
 * @return string
 */
function wp_json_encode_for_test( $value ): string {
	return (string) json_encode( $value );
}

echo "\n$ewpa_pass passed, $ewpa_fail failed.\n";
exit( $ewpa_fail > 0 ? 1 : 0 );
