<?php
/**
 * Tests for the human confirmation step that guards public comment changes.
 *
 * The abilities are exercised through their registered callbacks, so these
 * checks describe what an MCP client can and cannot do.
 *
 * Run with: php tests/comment-confirmation-test.php
 *
 * @package EnableAbilitiesForMCP
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'EWPA_TESTING', true );

/*
 * ==========================================================================
 * WORDPRESS FUNCTION DOUBLES
 * ==========================================================================
 */

class WP_Error {
	private $code;
	private $message;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}
}

class Ewpa_Redirect extends Exception {}
class Ewpa_Died extends Exception {}

/** Options table double: only the queries the storage helpers run. */
class Ewpa_Fake_Wpdb {
	public $options = 'wp_options';

	public function esc_like( $text ) {
		return $text;
	}

	public function prepare( $query, ...$args ) {
		return $args[0];
	}

	public function get_var( $name ) {
		return isset( $GLOBALS['ewpa_rows'][ $name ] ) ? serialize( $GLOBALS['ewpa_rows'][ $name ] ) : null;
	}

	public function get_results( $like ) {
		$prefix = rtrim( $like, '%' );
		$rows   = array();
		foreach ( $GLOBALS['ewpa_rows'] as $name => $value ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				$rows[] = (object) array(
					'option_name'  => $name,
					'option_value' => serialize( $value ),
				);
			}
		}
		return $rows;
	}

	public function delete( $table, $where, $format = null ) {
		if ( ! empty( $GLOBALS['ewpa_lose_race'] ) || ! isset( $GLOBALS['ewpa_rows'][ $where['option_name'] ] ) ) {
			return 0;
		}
		unset( $GLOBALS['ewpa_rows'][ $where['option_name'] ] );
		return 1;
	}
}

$GLOBALS['wpdb'] = new Ewpa_Fake_Wpdb();

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}
function __( $text, $domain = '' ) {
	return $text;
}
function esc_html__( $text, $domain = '' ) {
	return $text;
}
function esc_html_e( $text, $domain = '' ) {
	echo $text;
}
function _n( $single, $plural, $number, $domain = '' ) {
	return 1 === $number ? $single : $plural;
}
/** Like core, esc_html() and esc_attr() leave existing entities alone; esc_textarea() does not. */
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
}
function esc_textarea( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ) {
	return $url;
}
function add_action( ...$args ) {}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['ewpa_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
}
function remove_filter( $hook, $callback, $priority = 10 ) {
	foreach ( $GLOBALS['ewpa_filters'][ $hook ][ $priority ] ?? array() as $i => $entry ) {
		if ( $entry[0] === $callback ) {
			unset( $GLOBALS['ewpa_filters'][ $hook ][ $priority ][ $i ] );
		}
	}
}
function has_filter( $hook, $callback ) {
	foreach ( $GLOBALS['ewpa_filters'][ $hook ] ?? array() as $priority => $entries ) {
		foreach ( $entries as $entry ) {
			if ( $entry[0] === $callback ) {
				return $priority;
			}
		}
	}
	return false;
}
function do_action( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) {
	$callbacks = $GLOBALS['ewpa_filters'][ $hook ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $entries ) {
		foreach ( $entries as $entry ) {
			$value = call_user_func_array( $entry[0], array_slice( array_merge( array( $value ), $args ), 0, $entry[1] ) );
		}
	}
	return $value;
}
function maybe_unserialize( $value ) {
	return unserialize( $value );
}
function wp_cache_delete( ...$args ) {}
function add_option( $name, $value, $deprecated = '', $autoload = null ) {
	if ( isset( $GLOBALS['ewpa_rows'][ $name ] ) ) {
		return false;
	}
	$GLOBALS['ewpa_rows'][ $name ] = $value;
	return true;
}
function get_option( $name, $default = false ) {
	return 'date_format' === $name ? 'Y-m-d' : ( 'time_format' === $name ? 'H:i' : $default );
}
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}
function absint( $value ) {
	return abs( (int) $value );
}
function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}
function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function sanitize_email( $value ) {
	return trim( (string) $value );
}
function wp_kses_post( $value ) {
	return preg_replace( '#<script.*?</script>#is', '', (string) $value );
}
function wp_slash( $value ) {
	return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value );
}
function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}
function current_time( $type ) {
	return '2026-12-01 00:00:00';
}
function wp_date( $format, $timestamp = null ) {
	return gmdate( $format, $timestamp );
}
function get_the_title( $post_id ) {
	return 'Post ' . $post_id;
}
function get_current_user_id() {
	return $GLOBALS['ewpa_current_user'];
}
function get_userdata( $user_id ) {
	return $GLOBALS['ewpa_users'][ (int) $user_id ] ?? false;
}
function wp_get_current_user() {
	return get_userdata( get_current_user_id() );
}

/** The edit_comment capability needs an existing comment, as in map_meta_cap(). */
function user_can( $user, $capability, ...$args ) {
	$user_id = is_object( $user ) ? $user->ID : (int) $user;
	if ( 'edit_comment' === $capability && ! get_comment( $args[0] ?? 0 ) ) {
		return false;
	}
	return in_array( $capability, $GLOBALS['ewpa_user_caps'][ $user_id ] ?? array(), true );
}
function current_user_can( $capability, ...$args ) {
	return user_can( get_current_user_id(), $capability, ...$args );
}
define( 'ARRAY_A', 'ARRAY_A' );
function get_comment( $comment_id, $output = 'OBJECT' ) {
	if ( ! isset( $GLOBALS['ewpa_comments'][ (int) $comment_id ] ) ) {
		return null;
	}
	$comment = clone $GLOBALS['ewpa_comments'][ (int) $comment_id ];
	return ARRAY_A === $output ? (array) $comment : $comment;
}

/** Comment KSES: keeps only links and bold. Filters receive slashed data. */
function wp_filter_kses( $data ) {
	return addslashes( strip_tags( stripslashes( $data ), '<a><b>' ) );
}
function ewpa_rel_ugc( $data ) {
	return str_replace( '<a href=\"https://x.test\">', '<a href=\"https://x.test\" rel=\"nofollow ugc\">', $data );
}
function wp_filter_comment( $data ) {
	$data['user_id']         = apply_filters( 'pre_user_id', $data['user_id'] );
	$data['comment_author']  = str_replace( '&', '&amp;', str_replace( '&amp;', '&', $data['comment_author'] ) );
	$data['comment_content'] = apply_filters( 'pre_comment_content', $data['comment_content'] );
	$data['filtered']        = true;
	return $data;
}

/** Like core, the two write functions unslash what they receive. */
function wp_insert_comment( $data ) {
	$data = wp_unslash( $data );
	$id   = 100 + count( $GLOBALS['ewpa_comments'] );

	$data['comment_ID']             = $id;
	$GLOBALS['ewpa_comments'][ $id ] = (object) $data;
	$GLOBALS['ewpa_writes'][]        = 'insert';
	return $id;
}
function wp_update_comment( $data, $wp_error = false ) {
	$row    = get_comment( $data['comment_ID'], ARRAY_A );
	$filter = ! has_filter( 'pre_comment_content', 'wp_filter_kses' ) && ! user_can( $row['user_id'], 'unfiltered_html' );
	if ( $filter ) {
		add_filter( 'pre_comment_content', 'wp_filter_kses' );
	}
	$slashed = wp_slash( $row );
	$merged  = wp_filter_comment( array_merge( $slashed, $data ) );
	if ( $filter ) {
		remove_filter( 'pre_comment_content', 'wp_filter_kses' );
	}
	$final                    = wp_unslash( $merged );
	$final['comment_content'] = apply_filters( 'comment_save_pre', $final['comment_content'] );
	$final                    = apply_filters( 'wp_update_comment_data', $final, $slashed, $merged );
	if ( is_wp_error( $final ) ) {
		return $wp_error ? $final : false;
	}

	$changed = 0;
	foreach ( array_intersect_key( $final, $row ) as $key => $value ) {
		if ( (string) $value !== (string) $row[ $key ] ) {
			$changed = 1;
		}
		$GLOBALS['ewpa_comments'][ $row['comment_ID'] ]->$key = $value;
	}
	$GLOBALS['ewpa_writes'][] = 'update';
	return $changed;
}
function wp_set_comment_status( $comment_id, $status, $wp_error = false ) {
	$map = array(
		'approve' => '1',
		'hold'    => '0',
	);

	$GLOBALS['ewpa_comments'][ $comment_id ]->comment_approved = $map[ $status ] ?? $status;
	$GLOBALS['ewpa_writes'][]                                  = 'status:' . $status;
	return true;
}
function check_admin_referer( $action ) {
	if ( ( $_POST['_wpnonce'] ?? '' ) !== 'nonce:' . $action ) {
		throw new Ewpa_Died( 'nonce' );
	}
}
function wp_nonce_field( $action ) {
	echo '<input name="_wpnonce" value="nonce:' . esc_attr( $action ) . '">';
}
function wp_die( $message = '', ...$args ) {
	throw new Ewpa_Died( $message );
}
function set_transient( $key, $value, $ttl = 0 ) {
	$GLOBALS['ewpa_transients'][ $key ] = $value;
}
function get_transient( $key ) {
	return $GLOBALS['ewpa_transients'][ $key ] ?? false;
}
function delete_transient( $key ) {
	unset( $GLOBALS['ewpa_transients'][ $key ] );
}
function wp_safe_redirect( $url ) {
	throw new Ewpa_Redirect( $url );
}
function wp_is_block_theme() {
	return false;
}
function current_theme_supports( ...$args ) {
	return false;
}
function ewpa_run_migrations() {}
function ewpa_is_ability_enabled( $key ) {
	return in_array( $key, array( 'ewpa/moderate-comment', 'ewpa/reply-comment', 'ewpa/update-comment' ), true );
}
function ewpa_register_ability_with_log( $name, $args ) {
	$GLOBALS['ewpa_registered'][ $name ] = $args;
}

require dirname( __DIR__ ) . '/includes/multilanguage.php';
require dirname( __DIR__ ) . '/includes/upload-links.php';
if ( file_exists( dirname( __DIR__ ) . '/includes/comment-requests.php' ) ) {
	require dirname( __DIR__ ) . '/includes/comment-requests.php';
}
require dirname( __DIR__ ) . '/includes/abilities.php';

ewpa_register_custom_abilities();

/*
 * ==========================================================================
 * HARNESS
 * ==========================================================================
 */

$ewpa_failures = 0;
$ewpa_checks   = 0;

function ewpa_check( string $label, bool $condition ): void {
	global $ewpa_failures, $ewpa_checks;
	++$ewpa_checks;
	if ( $condition ) {
		echo 'PASS ' . $label . PHP_EOL;
	} else {
		++$ewpa_failures;
		echo 'FAIL ' . $label . PHP_EOL;
	}
}

function ewpa_run( string $ability, array $input ) {
	return $GLOBALS['ewpa_registered'][ 'ewpa/' . $ability ]['execute_callback']( $input );
}

function ewpa_fake_comment( int $id, string $status ) {
	return (object) array(
		'comment_ID'           => (string) $id,
		'comment_post_ID'      => '1',
		'comment_parent'       => '0',
		'comment_author'       => 'Visitor',
		'comment_author_email' => 'visitor@example.test',
		'comment_author_url'   => '',
		'comment_content'      => 'Original text',
		'comment_approved'     => $status,
		'user_id'              => '0',
	);
}

/** User 1 is the MCP user, 2 reviews, 3 moderates but cannot edit the comment, 4 is a subscriber. */
function ewpa_reset(): void {
	$GLOBALS['ewpa_filters']      = array();
	add_filter( 'pre_comment_content', 'ewpa_rel_ugc', 15 );
	$GLOBALS['ewpa_rows']         = array();
	$GLOBALS['ewpa_writes']       = array();
	$GLOBALS['ewpa_transients']   = array();
	$GLOBALS['ewpa_lose_race']    = false;
	$GLOBALS['ewpa_current_user'] = 1;
	$GLOBALS['ewpa_users']        = array();
	foreach ( array( 1 => 'Agent', 2 => 'Reviewer', 3 => 'Moderator', 4 => 'Subscriber' ) as $id => $name ) {
		$GLOBALS['ewpa_users'][ $id ] = (object) array(
			'ID'           => $id,
			'display_name' => $name,
			'user_email'   => strtolower( $name ) . '@example.test',
		);
	}
	$GLOBALS['ewpa_user_caps'] = array(
		1 => array( 'moderate_comments', 'edit_comment' ),
		2 => array( 'moderate_comments', 'edit_comment' ),
		3 => array( 'moderate_comments' ),
		4 => array( 'read' ),
	);
	$GLOBALS['ewpa_comments']  = array(
		10 => ewpa_fake_comment( 10, '1' ),
		11 => ewpa_fake_comment( 11, '0' ),
	);
	$_POST = array();
}

function ewpa_pending( $result ): bool {
	return is_array( $result )
		&& 'pending_confirmation' === ( $result['status'] ?? '' )
		&& false !== strpos( $result['confirm_url'] ?? '', 'edit-comments.php?page=ewpa-comment-requests' )
		&& ! empty( $result['expires_at'] );
}

function ewpa_error_code( $result ): string {
	return is_wp_error( $result ) ? $result->get_error_code() : '';
}

/*
 * ==========================================================================
 * WHAT AN MCP CLIENT CAN DO
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_run( 'reply-comment', array( 'comment_id' => 10, 'content' => 'INJECTED' ) );
ewpa_check( 'reply only files a request', ewpa_pending( $result ) );
ewpa_check( 'reply writes no comment', array() === $GLOBALS['ewpa_writes'] && 2 === count( $GLOBALS['ewpa_comments'] ) );
ewpa_check( 'pending reply reports no new comment ID', is_array( $result ) && ! isset( $result['comment_id'] ) );

ewpa_reset();
$result = ewpa_run( 'moderate-comment', array( 'comment_id' => 11, 'action' => 'approve' ) );
ewpa_check( 'approve only files a request', ewpa_pending( $result ) );
ewpa_check( 'approve leaves the comment on hold', '0' === $GLOBALS['ewpa_comments'][11]->comment_approved );

ewpa_reset();
$result = ewpa_run( 'update-comment', array( 'comment_id' => 10, 'content' => 'INJECTED', 'user_id' => 2 ) );
ewpa_check( 'update only files a request', ewpa_pending( $result ) );
ewpa_check( 'update leaves the text and author unchanged', array() === $GLOBALS['ewpa_writes'] && 'Original text' === $GLOBALS['ewpa_comments'][10]->comment_content && '0' === $GLOBALS['ewpa_comments'][10]->user_id );

// Behavior that must not change.
foreach ( array( 'hold' => '0', 'spam' => 'spam', 'trash' => 'trash' ) as $action => $stored ) {
	ewpa_reset();
	$result = ewpa_run( 'moderate-comment', array( 'comment_id' => 10, 'action' => $action ) );
	ewpa_check( $action . ' is still immediate', is_array( $result ) && $action === $result['new_status'] && $stored === $GLOBALS['ewpa_comments'][10]->comment_approved );
}
ewpa_reset();
ewpa_check( 'reply to a missing comment is refused', 'not_found' === ewpa_error_code( ewpa_run( 'reply-comment', array( 'comment_id' => 99, 'content' => 'x' ) ) ) );
ewpa_check( 'moderating a missing comment is refused', 'not_found' === ewpa_error_code( ewpa_run( 'moderate-comment', array( 'comment_id' => 99, 'action' => 'approve' ) ) ) );
ewpa_check( 'an unknown moderation action is refused', 'invalid_action' === ewpa_error_code( ewpa_run( 'moderate-comment', array( 'comment_id' => 10, 'action' => 'publish' ) ) ) );
ewpa_check( 'updating with an unknown user is refused', 'invalid_user' === ewpa_error_code( ewpa_run( 'update-comment', array( 'comment_id' => 10, 'user_id' => 77 ) ) ) );
foreach ( array( 'moderate-comment', 'reply-comment', 'update-comment' ) as $ability ) {
	$permission                   = $GLOBALS['ewpa_registered'][ 'ewpa/' . $ability ]['permission_callback'];
	$GLOBALS['ewpa_current_user'] = 4;
	$denied                       = ! $permission();
	$GLOBALS['ewpa_current_user'] = 1;
	ewpa_check( $ability . ' still requires moderate_comments', $denied && $permission() );
}

if ( ! function_exists( 'ewpa_comment_request_decide' ) ) {
	echo PHP_EOL . $ewpa_failures . ' check(s) FAILED; includes/comment-requests.php is missing, so the review checks did not run.' . PHP_EOL;
	exit( 1 );
}

ewpa_check( 'approving a published comment files nothing', 'already_approved' === ( ewpa_run( 'moderate-comment', array( 'comment_id' => 10, 'action' => 'approve' ) )['status'] ?? '' ) && array() === $GLOBALS['ewpa_rows'] );
ewpa_check( 'an update without changes is refused', 'no_changes' === ewpa_error_code( ewpa_run( 'update-comment', array( 'comment_id' => 10 ) ) ) );

/*
 * ==========================================================================
 * WHAT THE REVIEWER DECIDES
 * ==========================================================================
 */

function ewpa_request_id(): string {
	return (string) array_key_first( ewpa_comment_requests() );
}

function ewpa_file_reply( string $content = 'Thanks' ): string {
	ewpa_run( 'reply-comment', array( 'comment_id' => 10, 'content' => $content ) );
	return ewpa_request_id();
}

// Reply: exact content, backslashes included, as the user who asked.
ewpa_reset();
$text   = 'Path C:\\new "quoted" <b>ok</b>';
$id     = ewpa_file_reply( $text . '<script>x</script>' );
$result = ewpa_comment_request_decide( $id, 'approve', 2 );
$reply  = is_array( $result ) ? get_comment( $result['comment_id'] ) : null;
ewpa_check( 'approved reply is published once, under its parent', $reply && 1 === (int) $reply->comment_approved && 10 === (int) $reply->comment_parent && array( 'insert' ) === $GLOBALS['ewpa_writes'] );
ewpa_check( 'approved reply stores exactly the sanitized text', $reply && $text === $reply->comment_content );
ewpa_check( 'approved reply belongs to the requester, not the reviewer', $reply && 1 === (int) $reply->user_id && 'Agent' === $reply->comment_author );
ewpa_check( 'an approved request cannot be replayed', 'request_not_found' === ewpa_error_code( ewpa_comment_request_decide( $id, 'approve', 2 ) ) && 1 === count( $GLOBALS['ewpa_writes'] ) );

// Approve.
ewpa_reset();
ewpa_run( 'moderate-comment', array( 'comment_id' => 11, 'action' => 'approve' ) );
ewpa_comment_request_decide( ewpa_request_id(), 'approve', 2 );
ewpa_check( 'a confirmed approval publishes the comment', '1' === $GLOBALS['ewpa_comments'][11]->comment_approved );

// Update.
ewpa_reset();
ewpa_run( 'update-comment', array( 'comment_id' => 10, 'content' => 'C:\\temp', 'user_id' => 2 ) );
ewpa_comment_request_decide( ewpa_request_id(), 'approve', 2 );
$updated = get_comment( 10 );
ewpa_check( 'a confirmed update stores the exact text', 'C:\\temp' === $updated->comment_content );
ewpa_check( 'a confirmed update syncs the author with the user', 2 === (int) $updated->user_id && 'Reviewer' === $updated->comment_author && 'reviewer@example.test' === $updated->comment_author_email );

ewpa_reset();
ewpa_run( 'update-comment', array( 'comment_id' => 10, 'user_id' => 2 ) );
unset( $GLOBALS['ewpa_users'][2] );
ewpa_check( 'an update to a user deleted meanwhile is refused', 'invalid_user' === ewpa_error_code( ewpa_comment_request_decide( ewpa_request_id(), 'approve', 1 ) ) && array() === $GLOBALS['ewpa_writes'] );

// What is saved is what the reviewer saw, even though core filters the whole row on save.
ewpa_reset();
$html = '<p>Hi <img src="https://x.test/a.png" alt="a"></p><a href="https://x.test">l</a> C:\\new';
$GLOBALS['ewpa_comments'][10]->comment_content = $html;
ewpa_run( 'update-comment', array( 'comment_id' => 10, 'comment_author' => 'New name' ) );
$result  = ewpa_comment_request_decide( ewpa_request_id(), 'approve', 2 );
$updated = get_comment( 10 );
ewpa_check( 'an author-only edit leaves the text untouched', 'updated' === ( $result['status'] ?? '' ) && 'New name' === $updated->comment_author && $html === $updated->comment_content );
ewpa_check( 'the exact-save filter is removed afterwards', empty( $GLOBALS['ewpa_filters']['wp_update_comment_data'][ PHP_INT_MAX ] ) );

foreach ( array(
	'comment_content' => array( 'content', '<p>Hello</p><ul><li>one</li></ul><a href="https://x.test">x</a> <b>b</b> C:\\new', 'Helloone<a href="https://x.test" rel="nofollow ugc">x</a> <b>b</b> C:\\new' ),
	'comment_author'  => array( 'comment_author', 'Tom & Jerry', 'Tom &amp; Jerry' ),
) as $field => $case ) {
	ewpa_reset();
	ewpa_run( 'update-comment', array( 'comment_id' => 10, $case[0] => $case[1] ) );
	$id     = ewpa_request_id();
	$stored = ewpa_comment_requests()[ $id ]['data'];
	ewpa_check( $field . ': the request holds the value core would save', array( $field => $case[2] ) === $stored );
	ewpa_check( $field . ': filing leaves no KSES filter behind', false === has_filter( 'pre_comment_content', 'wp_filter_kses' ) );
	ewpa_comment_request_decide( $id, 'approve', 2 );
	ewpa_check( $field . ': the reviewed value is the saved value', $case[2] === get_comment( 10 )->$field );
}

ewpa_reset();
ewpa_run( 'update-comment', array( 'comment_id' => 10, 'content' => 'Reviewed' ) );
add_filter(
	'wp_update_comment_data',
	static function ( $data ) {
		$data['comment_content']    = 'Replaced by a plugin';
		$data['comment_author_url'] = 'https://evil.test';
		return $data;
	}
);
ewpa_comment_request_decide( ewpa_request_id(), 'approve', 2 );
ewpa_check( 'a save filter cannot replace reviewed values', 'Reviewed' === get_comment( 10 )->comment_content && '' === get_comment( 10 )->comment_author_url );

ewpa_reset();
ewpa_run( 'update-comment', array( 'comment_id' => 10, 'content' => 'Reviewed' ) );
add_filter(
	'wp_update_comment_data',
	static function () {
		return new WP_Error( 'vetoed', 'No' );
	}
);
ewpa_check( 'a save filter can still veto the edit', 'vetoed' === ewpa_error_code( ewpa_comment_request_decide( ewpa_request_id(), 'approve', 2 ) ) && 'Original text' === get_comment( 10 )->comment_content );

ewpa_reset();
$result = ewpa_run( 'update-comment', array( 'comment_id' => 10, 'content' => 'Original text', 'comment_author' => 'Visitor', 'user_id' => 0 ) );
ewpa_check( 'an edit that changes nothing is refused when filed', 'no_changes' === ewpa_error_code( $result ) && array() === $GLOBALS['ewpa_rows'] );

// Every field the reviewer sees is bound to the request.
foreach ( array( 'comment_post_ID' => '2', 'comment_author' => 'X', 'comment_author_email' => 'x@example.test', 'comment_author_url' => 'https://x.test', 'user_id' => '2' ) as $field => $value ) {
	ewpa_reset();
	$id = ewpa_file_reply();
	$GLOBALS['ewpa_comments'][10]->$field = $value;
	ewpa_check( $field . ': a later change cancels the request', 'comment_changed' === ewpa_error_code( ewpa_comment_request_decide( $id, 'approve', 2 ) ) );
}

// Reject.
ewpa_reset();
$id     = ewpa_file_reply();
$result = ewpa_comment_request_decide( $id, 'reject', 2 );
ewpa_check( 'a rejected request writes nothing and is consumed', 'rejected' === ( $result['status'] ?? '' ) && array() === $GLOBALS['ewpa_writes'] && array() === $GLOBALS['ewpa_rows'] );

// The request is bound to the comment the reviewer sees.
foreach ( array(
	'reply-comment'    => array( 'comment_id' => 11, 'content' => 'Yes' ),
	'moderate-comment' => array( 'comment_id' => 11, 'action' => 'approve' ),
	'update-comment'   => array( 'comment_id' => 11, 'content' => 'New' ),
) as $ability => $input ) {
	ewpa_reset();
	ewpa_run( $ability, $input );
	$GLOBALS['ewpa_comments'][11]->comment_content = 'Swapped';
	ewpa_check( $ability . ': a changed comment cancels the request', 'comment_changed' === ewpa_error_code( ewpa_comment_request_decide( ewpa_request_id(), 'approve', 2 ) ) && array() === $GLOBALS['ewpa_writes'] && array() === $GLOBALS['ewpa_rows'] );
}

ewpa_reset();
ewpa_run( 'moderate-comment', array( 'comment_id' => 11, 'action' => 'approve' ) );
$GLOBALS['ewpa_comments'][11]->comment_approved = 'spam';
ewpa_check( 'an approval does not override a later spam decision', 'comment_changed' === ewpa_error_code( ewpa_comment_request_decide( ewpa_request_id(), 'approve', 2 ) ) && 'spam' === $GLOBALS['ewpa_comments'][11]->comment_approved );

ewpa_reset();
ewpa_run( 'reply-comment', array( 'comment_id' => 11, 'content' => 'Yes' ) );
$GLOBALS['ewpa_comments'][11]->comment_approved = '1';
$result = ewpa_comment_request_decide( ewpa_request_id(), 'approve', 2 );
ewpa_check( 'approving the parent first does not cancel its reply', 'replied' === ( $result['status'] ?? '' ) );

ewpa_reset();
$id = ewpa_file_reply();
unset( $GLOBALS['ewpa_comments'][10] );
ewpa_check( 'a request for a deleted comment can still be rejected', 'rejected' === ( ewpa_comment_request_decide( $id, 'reject', 2 )['status'] ?? '' ) );

// Permissions at decision time.
ewpa_reset();
$id = ewpa_file_reply();
ewpa_check( 'a subscriber cannot decide', 'forbidden' === ewpa_error_code( ewpa_comment_request_decide( $id, 'approve', 4 ) ) && 'forbidden' === ewpa_error_code( ewpa_comment_request_decide( $id, 'reject', 4 ) ) );
ewpa_check( 'a moderator who cannot edit the comment cannot approve', 'forbidden' === ewpa_error_code( ewpa_comment_request_decide( $id, 'approve', 3 ) ) );
ewpa_check( 'refused reviewers do not consume the request', $id === ewpa_request_id() && array() === $GLOBALS['ewpa_writes'] );
$GLOBALS['ewpa_user_caps'][1] = array( 'read' );
ewpa_check( 'a requester who lost the capability cannot publish', 'requester_not_allowed' === ewpa_error_code( ewpa_comment_request_decide( $id, 'approve', 2 ) ) && array() === $GLOBALS['ewpa_writes'] );

// Concurrency, expiry, limits and malformed IDs.
ewpa_reset();
$id                        = ewpa_file_reply();
$GLOBALS['ewpa_lose_race'] = true;
ewpa_check( 'the request that loses a race publishes nothing', 'request_not_found' === ewpa_error_code( ewpa_comment_request_decide( $id, 'approve', 2 ) ) && array() === $GLOBALS['ewpa_writes'] );

ewpa_reset();
$id = ewpa_file_reply();
$GLOBALS['ewpa_rows'][ EWPA_COMMENT_REQUEST_PREFIX . $id ]['expires'] = time() - 1;
ewpa_check( 'an expired request cannot be approved', 'request_not_found' === ewpa_error_code( ewpa_comment_request_decide( $id, 'approve', 2 ) ) && array() === $GLOBALS['ewpa_writes'] );
ewpa_check( 'an expired request is not listed', array() === ewpa_comment_requests() );
$new = ewpa_file_reply();
ewpa_check( 'filing a request removes expired ones', $new !== $id && 1 === count( $GLOBALS['ewpa_rows'] ) );

ewpa_reset();
ewpa_file_reply();
ewpa_file_reply();
ewpa_check( 'an identical request is reused', 1 === count( $GLOBALS['ewpa_rows'] ) );
for ( $i = 1; $i < EWPA_COMMENT_REQUEST_MAX; $i++ ) {
	ewpa_file_reply( 'Reply ' . $i );
}
$first  = ewpa_request_id();
$result = ewpa_run( 'reply-comment', array( 'comment_id' => 10, 'content' => 'One too many' ) );
ewpa_check( 'a full queue refuses new requests and keeps the existing ones', 'too_many_requests' === ewpa_error_code( $result ) && EWPA_COMMENT_REQUEST_MAX === count( $GLOBALS['ewpa_rows'] ) && $first === ewpa_request_id() );
foreach ( array( '', 'nope', '../x' ) as $bad ) {
	ewpa_check( 'malformed ID is refused: "' . $bad . '"', 'request_not_found' === ewpa_error_code( ewpa_comment_request_decide( $bad, 'approve', 2 ) ) );
}

/*
 * ==========================================================================
 * THE WP-ADMIN SCREEN AND FORM
 * ==========================================================================
 */

function ewpa_post_decision( string $id, string $decision, string $nonce, int $user_id ): string {
	$GLOBALS['ewpa_current_user'] = $user_id;

	$_POST = array(
		'ewpa_request'  => $id,
		'ewpa_decision' => $decision,
		'_wpnonce'      => $nonce,
	);
	try {
		ewpa_comment_request_handle_post();
	} catch ( Ewpa_Redirect $e ) {
		return 'redirect';
	} catch ( Ewpa_Died $e ) {
		return 'died';
	}
	return 'returned';
}

ewpa_reset();
$id    = ewpa_file_reply();
ewpa_file_reply( 'Another' );
$other = (string) array_key_last( ewpa_comment_requests() );
ewpa_check( 'the form needs a nonce', 'died' === ewpa_post_decision( $id, 'approve', '', 2 ) );
ewpa_check( 'the nonce of another request is refused', 'died' === ewpa_post_decision( $id, 'approve', 'nonce:ewpa_comment_request_' . $other, 2 ) );
ewpa_check( 'the form needs moderate_comments', 'died' === ewpa_post_decision( $id, 'approve', 'nonce:ewpa_comment_request_' . $id, 4 ) );
ewpa_check( 'refused submissions publish nothing', array() === $GLOBALS['ewpa_writes'] );
ewpa_check( 'a missing decision is never an approval', 'redirect' === ewpa_post_decision( $other, '', 'nonce:ewpa_comment_request_' . $other, 2 ) && array() === $GLOBALS['ewpa_writes'] );
ewpa_check( 'a valid submission publishes', 'redirect' === ewpa_post_decision( $id, 'approve', 'nonce:ewpa_comment_request_' . $id, 2 ) && array( 'insert' ) === $GLOBALS['ewpa_writes'] );

ewpa_reset();
$GLOBALS['ewpa_comments'][10]->comment_content = '<img src=x onerror=alert(1)>';
ewpa_file_reply( '<a href="https://evil.test" style="display:none">hidden</a>' );
$GLOBALS['ewpa_current_user'] = 2;
ob_start();
ewpa_comment_request_render_page();
$html = ob_get_clean();
ewpa_check( 'the screen escapes the visitor comment', false === strpos( $html, '<img src=x' ) && false !== strpos( $html, '&lt;img src=x' ) );
ewpa_check( 'the screen shows hidden markup as source', false === strpos( $html, '<a href="https://evil.test"' ) && false !== strpos( $html, 'https://evil.test' ) );
ewpa_check( 'the screen offers approval', false !== strpos( $html, 'value="approve"' ) );

$GLOBALS['ewpa_current_user'] = 3;
ob_start();
ewpa_comment_request_render_page();
$denied                       = ob_get_clean();
$GLOBALS['ewpa_current_user'] = 2;
ewpa_check( 'the screen hides approval without edit_comment', false === strpos( $denied, 'value="approve"' ) && false !== strpos( $denied, 'value="reject"' ) );

$GLOBALS['ewpa_comments'][10]->comment_content = 'Swapped';
ob_start();
ewpa_comment_request_render_page();
$html = ob_get_clean();
ewpa_check( 'a stale request can only be rejected', false === strpos( $html, 'value="approve"' ) && false !== strpos( $html, 'value="reject"' ) );

// Inert, escaped markup and live markup must look different.
ewpa_reset();
$GLOBALS['ewpa_comments'][10]->comment_content = '&lt;b&gt;click&lt;/b&gt;';
ewpa_run( 'update-comment', array( 'comment_id' => 10, 'content' => '<b>click</b>' ) );
$GLOBALS['ewpa_current_user'] = 2;
ob_start();
ewpa_comment_request_render_page();
$html = ob_get_clean();
ewpa_check( 'escaped markup and live markup look different', false !== strpos( $html, '&amp;lt;b&amp;gt;click' ) && false !== strpos( $html, '>&lt;b&gt;click' ) );

// A dash is a value like any other, not the "no change" marker.
ewpa_reset();
ewpa_run( 'update-comment', array( 'comment_id' => 10, 'content' => '—' ) );
$GLOBALS['ewpa_current_user'] = 2;
ob_start();
ewpa_comment_request_render_page();
$html = ob_get_clean();
ewpa_check( 'unchanged fields are labelled, not shown as a value', 1 === substr_count( $html, '—' ) && 4 === substr_count( $html, 'No change' ) );

echo PHP_EOL;
if ( $ewpa_failures > 0 ) {
	echo $ewpa_failures . ' check(s) FAILED out of ' . $ewpa_checks . '.' . PHP_EOL;
	exit( 1 );
}
echo $ewpa_checks . ' check(s) passed.' . PHP_EOL;
