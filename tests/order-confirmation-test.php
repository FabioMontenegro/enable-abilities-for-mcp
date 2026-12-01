<?php
/**
 * Tests for the human confirmation step that guards order status changes.
 *
 * The ability is exercised through its registered callback, so these checks
 * describe what an MCP client can and cannot do. The permission doubles follow
 * map_meta_cap() in WordPress 7.1 and the HPOS translation in WooCommerce 11.3.
 *
 * Run with: php tests/order-confirmation-test.php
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
		$GLOBALS['ewpa_writes_at_delete'] = count( $GLOBALS['ewpa_writes'] );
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
	if ( empty( $GLOBALS['ewpa_filters'][ $hook ][ $priority ] ) ) {
		unset( $GLOBALS['ewpa_filters'][ $hook ][ $priority ] );
	}
}
function do_action( $hook, ...$args ) {
	$GLOBALS['ewpa_actions'][] = $hook;
	foreach ( $GLOBALS['ewpa_listeners'][ $hook ] ?? array() as $listener ) {
		$listener( ...$args );
	}
}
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
function sanitize_textarea_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}
function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function wp_slash( $value ) {
	return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value );
}
function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}
function wp_date( $format, $timestamp = null ) {
	return gmdate( $format, $timestamp );
}
function get_current_user_id() {
	return $GLOBALS['ewpa_current_user'];
}
function get_userdata( $user_id ) {
	return $GLOBALS['ewpa_users'][ (int) $user_id ] ?? false;
}
function get_post_type( $post_id ) {
	return $GLOBALS['ewpa_posts'][ (int) $post_id ]['type'] ?? false;
}

/** The order types share the shop_order capabilities; the HPOS placeholder uses the ones of posts. */
function get_post_type_object( $type ) {
	if ( ! in_array( $type, array( 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'post' ), true ) ) {
		return null;
	}
	$name = in_array( $type, array( 'shop_order', 'shop_order_refund' ), true ) ? 'shop_order' : 'post';
	return (object) array(
		'map_meta_cap' => true,
		'cap'          => (object) array(
			'edit_post'         => 'edit_' . $name,
			'edit_posts'        => 'edit_' . $name . 's',
			'edit_others_posts' => 'edit_others_' . $name . 's',
		),
	);
}

/** The edit_post branch of core for an unpublished post, followed by the filter. */
function map_meta_cap( $cap, $user_id, ...$args ) {
	if ( 'edit_shop_order' === $cap ) {
		return map_meta_cap( 'edit_post', $user_id, ...$args );
	}

	$caps = array( $cap );
	if ( 'edit_post' === $cap ) {
		$post = $GLOBALS['ewpa_posts'][ (int) ( $args[0] ?? 0 ) ] ?? null;
		$type = $post ? get_post_type_object( $post['type'] ) : null;
		$caps = array( 'do_not_allow' );
		if ( $type ) {
			$caps = array( $post['author'] && $user_id === $post['author'] ? $type->cap->edit_posts : $type->cap->edit_others_posts );
		}
	}

	return apply_filters( 'map_meta_cap', $caps, $cap, $user_id, $args );
}

/** CustomOrdersTableController::maybe_translate_order_caps(), WooCommerce 10.7+ with sync off, priority 0. */
function ewpa_fake_hpos_caps( $caps, $cap, $user_id, $args ) {
	$id   = (int) ( $args[0] ?? 0 );
	$post = $GLOBALS['ewpa_posts'][ $id ] ?? null;
	if ( 'edit_post' !== $cap || ( $post && 'shop_order_placehold' !== $post['type'] ) || ! isset( $GLOBALS['ewpa_orders'][ $id ] ) ) {
		return $caps;
	}
	$author = $post && $post['author'] ? $post['author'] : 1;
	return array( $user_id === $author ? 'edit_shop_orders' : 'edit_others_shop_orders' );
}

function user_can( $user, $capability, ...$args ) {
	$user_id = is_object( $user ) ? $user->ID : (int) $user;
	$allowed = $GLOBALS['ewpa_user_caps'][ $user_id ] ?? array();
	return array() === array_diff( map_meta_cap( $capability, $user_id, ...$args ), $allowed );
}
function current_user_can( $capability, ...$args ) {
	return user_can( get_current_user_id(), $capability, ...$args );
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
function add_submenu_page( ...$args ) {
	$GLOBALS['ewpa_menu'][] = $args;
}
function get_current_screen() {
	return (object) array( 'id' => $GLOBALS['ewpa_screen'] );
}
function wp_is_block_theme() {
	return false;
}
function current_theme_supports( ...$args ) {
	return false;
}
function ewpa_run_migrations() {}
function ewpa_is_ability_enabled( $key ) {
	return 'ewpa/wc-update-order-status' === $key;
}
function ewpa_register_ability_with_log( $name, $args ) {
	$GLOBALS['ewpa_registered'][ $name ] = $args;
}

/*
 * ==========================================================================
 * WOOCOMMERCE INACTIVE
 * ==========================================================================
 * The real classes and functions below are only declared later, so a child
 * process covers the site where WooCommerce is off but its capabilities remain.
 */

$ewpa_without_woocommerce = in_array( '--without-woocommerce', $argv ?? array(), true );

/*
 * ==========================================================================
 * WOOCOMMERCE DOUBLES
 * ==========================================================================
 * Orders live in $GLOBALS['ewpa_orders']; an object is a copy until it is saved.
 */

if ( ! $ewpa_without_woocommerce ) {
	class WooCommerce {
		public function payment_gateways() {
			$GLOBALS['ewpa_writes'][] = 'gateways';
		}
	}

	abstract class WC_Abstract_Order {
		protected $data;

		public function __construct( array $data ) {
			$this->data = $data;
		}

		public function get_id() {
			return $this->data['id'];
		}

		public function get_type() {
			return $this->data['type'];
		}

		public function get_status( $context = 'view' ) {
			return $this->data['status'];
		}

		public function get_items( $types = 'line_item' ) {
			$items = array();
			foreach ( $this->data['items'] as $id => $item ) {
				if ( in_array( $item['type'], (array) $types, true ) ) {
					$items[ $id ] = 'coupon' === $item['type'] ? new Ewpa_Fake_Coupon_Item( $item ) : new Ewpa_Fake_Line_Item( $item );
				}
			}
			return $items;
		}
	}

	/** A refund is an order object without update_status(). */
	class WC_Order_Refund extends WC_Abstract_Order {}

	class WC_Order extends WC_Abstract_Order {
		/** Simple getters such as get_customer_note(). */
		public function __call( $name, $args ) {
			if ( 0 !== strpos( $name, 'get_' ) || ! array_key_exists( substr( $name, 4 ), $this->data ) ) {
				throw new Error( 'Call to undefined method WC_Order::' . $name . '()' );
			}
			return $this->data[ substr( $name, 4 ) ];
		}

		public function update_status( $new_status, $note = '', $manual = false ) {
			$old        = $this->data['status'];
			$new_status = 0 === strpos( $new_status, 'wc-' ) ? substr( $new_status, 3 ) : $new_status;
			// Like set_status(), an unknown status silently becomes pending.
			if ( ! isset( wc_get_order_statuses()[ 'wc-' . $new_status ] ) ) {
				$new_status = 'pending';
			}
			$GLOBALS['ewpa_writes'][] = 'status:' . $new_status . ( $manual ? ':manual' : '' );
			if ( 'refused' === $GLOBALS['ewpa_save'] ) {
				return false;
			}
			// Before WooCommerce 11, save() could fail and update_status() still returned true.
			if ( 'ignored' === $GLOBALS['ewpa_save'] || $old === $new_status ) {
				$this->data['status'] = $new_status;
				return true;
			}

			$this->data['status'] = $new_status;

			$GLOBALS['ewpa_orders'][ $this->get_id() ]['status'] = $new_status;
			do_action( 'woocommerce_order_status_' . $new_status, $this->get_id(), $this, array( 'note' => $note ) );
			$this->add_order_note( trim( $note . ' Order status changed from ' . $old . ' to ' . $new_status . '.' ), 0, $manual );
			do_action( 'woocommerce_order_status_changed', $this->get_id(), $old, $new_status, $this );
			return 'reported' !== $GLOBALS['ewpa_save'];
		}

		/** Credits the current user only for manual changes; wp_insert_comment() unslashes the text. */
		public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false ) {
			$by_user = $added_by_user && current_user_can( 'edit_shop_orders', $this->get_id() );
			$data    = apply_filters(
				'woocommerce_new_order_note_data',
				array(
					'comment_post_ID' => $this->get_id(),
					'comment_author'  => $by_user ? get_userdata( get_current_user_id() )->display_name : 'WooCommerce',
					'comment_content' => $note,
				),
				array( 'order_id' => $this->get_id() )
			);

			$GLOBALS['ewpa_notes'][] = wp_unslash( $data );
		}
	}

	class Ewpa_Fake_Item {
		protected $item;

		public function __construct( array $item ) {
			$this->item = $item;
		}

		public function get_type() {
			return $this->item['type'];
		}

		public function get_name( $context = 'view' ) {
			return $this->item['name'];
		}

		public function get_quantity() {
			return $this->item['quantity'] ?? 1;
		}
	}

	class Ewpa_Fake_Line_Item extends Ewpa_Fake_Item {
		public function get_total( $context = 'view' ) {
			return $this->item['total'];
		}

		public function get_product_id( $context = 'view' ) {
			return $this->item['product_id'];
		}

		public function get_variation_id( $context = 'view' ) {
			return $this->item['variation_id'];
		}
	}

	/** Coupon items have a discount and neither a total nor a product. */
	class Ewpa_Fake_Coupon_Item extends Ewpa_Fake_Item {
		public function get_discount( $context = 'view' ) {
			return $this->item['total'];
		}
	}

	function WC() {
		return new WooCommerce();
	}
	function wc_get_order_statuses() {
		return $GLOBALS['ewpa_statuses'];
	}
	function wc_get_order_status_name( $status ) {
		return $GLOBALS['ewpa_statuses'][ 'wc-' . $status ] ?? $status;
	}
	function wc_get_order( $order_id = false ) {
		$data = $GLOBALS['ewpa_orders'][ (int) $order_id ] ?? null;
		if ( ! $data ) {
			return false;
		}
		return 'shop_order_refund' === $data['type'] ? new WC_Order_Refund( $data ) : new WC_Order( $data );
	}
}

require dirname( __DIR__ ) . '/includes/multilanguage.php';
require dirname( __DIR__ ) . '/includes/upload-links.php';
require dirname( __DIR__ ) . '/includes/comment-requests.php';
if ( file_exists( dirname( __DIR__ ) . '/includes/order-requests.php' ) ) {
	require dirname( __DIR__ ) . '/includes/order-requests.php';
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

/** Calls the ability. A PHP error counts as a "fatal" result, so the run can go on. */
function ewpa_run( array $input ) {
	try {
		return $GLOBALS['ewpa_registered']['ewpa/wc-update-order-status']['execute_callback']( $input );
	} catch ( Error $e ) {
		return new WP_Error( 'fatal', $e->getMessage() );
	}
}

function ewpa_fake_order( int $id, string $type = 'shop_order', string $status = 'pending' ): array {
	return array(
		'id'                   => $id,
		'type'                 => $type,
		'status'               => $status,
		'order_number'         => 'N-' . $id,
		'date_created'         => new DateTime( '2026-11-01 10:00:00 UTC' ),
		'date_paid'            => null,
		'total'                => '40.00',
		'total_refunded'       => 0,
		'currency'             => 'EUR',
		'payment_method'       => 'bacs',
		'payment_method_title' => 'Bank transfer',
		'customer_id'          => 9,
		'billing_first_name'   => 'Ann',
		'billing_last_name'    => 'Lee',
		'billing_email'        => 'ann@example.test',
		'customer_note'        => 'Leave at the door',
		'items'                => array(
			5 => array(
				'type'         => 'line_item',
				'name'         => 'Blue shirt',
				'quantity'     => 2,
				'total'        => '35.00',
				'product_id'   => 12,
				'variation_id' => 13,
			),
			6 => array(
				'type'  => 'coupon',
				'name'  => 'SUMMER',
				'total' => '5.00',
			),
		),
	);
}

define( 'EWPA_MODES', array( 'legacy', 'sync', 'hpos', 'hpos_old', 'hpos_gone', 'hpos_reused' ) );

/**
 * Stores the orders the way each WooCommerce mode does.
 *
 * - legacy:      HPOS off. The order is a post, created by user 1.
 * - sync:        HPOS on with sync. The post is a copy owned by whoever created the order.
 * - hpos:        HPOS on without sync. Placeholder post, capabilities translated (10.7+).
 * - hpos_old:    the same before WooCommerce 10.7, or an order that sync has not copied yet.
 * - hpos_gone:   as hpos_old, but the placeholder post no longer exists.
 * - hpos_reused: as hpos, but the ID also belongs to a blog post.
 */
function ewpa_set_mode( string $mode, int $author = 1 ): void {
	$types = array(
		'legacy'      => 'shop_order',
		'sync'        => 'shop_order',
		'hpos_reused' => 'post',
	);

	$GLOBALS['ewpa_posts'] = array();
	unset( $GLOBALS['ewpa_filters']['map_meta_cap'] );
	if ( 'hpos_gone' !== $mode ) {
		foreach ( array_keys( $GLOBALS['ewpa_orders'] ) as $id ) {
			$GLOBALS['ewpa_posts'][ $id ] = array(
				'type'   => $types[ $mode ] ?? 'shop_order_placehold',
				'author' => $author,
			);
		}
	}
	if ( in_array( $mode, array( 'hpos', 'hpos_reused' ), true ) ) {
		add_filter( 'map_meta_cap', 'ewpa_fake_hpos_caps', 0, 4 );
	}
}

/**
 * User 1 is an administrator and 2 a shop manager. Users 3 and 5 hold
 * edit_shop_orders without edit_others_shop_orders, and 5 can also edit posts by
 * other users. User 4 is a subscriber, 6 manages every order but no posts, and 7
 * is the shop manager who asks for changes over MCP.
 */
function ewpa_reset( string $mode = 'hpos' ): void {
	$GLOBALS['ewpa_filters']          = array();
	$GLOBALS['ewpa_listeners']        = array();
	$GLOBALS['ewpa_actions']          = array();
	$GLOBALS['ewpa_rows']             = array();
	$GLOBALS['ewpa_writes']           = array();
	$GLOBALS['ewpa_writes_at_delete'] = null;
	$GLOBALS['ewpa_notes']            = array();
	$GLOBALS['ewpa_transients']       = array();
	$GLOBALS['ewpa_menu']             = array();
	$GLOBALS['ewpa_screen']           = 'dashboard';
	$GLOBALS['ewpa_save']             = 'ok';
	$GLOBALS['ewpa_lose_race']        = false;
	$GLOBALS['ewpa_current_user']     = 7;
	$GLOBALS['ewpa_users']            = array();
	foreach ( array( 1 => 'Admin', 2 => 'Manager', 3 => 'Clerk', 4 => 'Subscriber', 5 => 'Editor', 6 => 'Orders', 7 => 'Agent' ) as $id => $name ) {
		$GLOBALS['ewpa_users'][ $id ] = (object) array(
			'ID'           => $id,
			'display_name' => $name,
		);
	}
	$staff = array( 'edit_posts', 'edit_others_posts', 'edit_shop_order', 'edit_shop_orders', 'edit_others_shop_orders', 'manage_woocommerce' );

	$GLOBALS['ewpa_user_caps'] = array(
		1 => array_merge( $staff, array( 'manage_options' ) ),
		2 => $staff,
		3 => array( 'edit_shop_order', 'edit_shop_orders' ),
		4 => array( 'read' ),
		5 => array( 'edit_posts', 'edit_others_posts', 'edit_shop_orders' ),
		6 => array( 'edit_shop_orders', 'edit_others_shop_orders' ),
		7 => $staff,
	);
	$GLOBALS['ewpa_statuses']  = array(
		'wc-pending'        => 'Pending payment',
		'wc-processing'     => 'Processing',
		'wc-on-hold'        => 'On hold',
		'wc-completed'      => 'Completed',
		'wc-checkout-draft' => 'Draft',
		'shipped'           => 'Registered without the prefix',
	);
	$GLOBALS['ewpa_orders']    = array(
		50 => ewpa_fake_order( 50 ),
		51 => ewpa_fake_order( 51 ),
		60 => ewpa_fake_order( 60, 'shop_order_refund', 'completed' ),
		61 => ewpa_fake_order( 61, 'shop_subscription' ),
		62 => ewpa_fake_order( 62, 'shop_order', 'trash' ),
		63 => ewpa_fake_order( 63, 'shop_order', 'auto-draft' ),
		64 => ewpa_fake_order( 64, 'shop_order', 'checkout-draft' ),
	);

	$_POST = array();
	ewpa_set_mode( $mode );
}

function ewpa_error_code( $result ): string {
	return is_wp_error( $result ) ? $result->get_error_code() : '';
}

/** Returns the "status" key of a successful result. */
function ewpa_status( $result ): string {
	return is_array( $result ) ? (string) ( $result['status'] ?? '' ) : '';
}

/** True when nothing was written to an order and no note was added. */
function ewpa_untouched(): bool {
	return array() === $GLOBALS['ewpa_writes'] && array() === $GLOBALS['ewpa_notes'] && 'pending' === $GLOBALS['ewpa_orders'][50]['status'];
}

if ( $ewpa_without_woocommerce ) {
	ewpa_reset();
	$GLOBALS['ewpa_current_user'] = 2;
	$GLOBALS['ewpa_rows']['ewpa_order_request_abc'] = array(
		'user_id'     => 7,
		'order_id'    => 50,
		'status'      => 'completed',
		'note'        => 'x',
		'target_hash' => 'x',
		'expires'     => time() + 60,
	);

	$codes = array();
	foreach ( array( 'approve', 'reject' ) as $decision ) {
		$codes[] = ewpa_error_code( ewpa_order_request_decide( 'abc', $decision, 2 ) );
	}
	ob_start();
	ewpa_order_request_menu();
	ewpa_order_request_pending_notice();
	ewpa_order_request_render_page();
	$html = ob_get_clean();

	$safe = array( 'woocommerce_inactive', 'woocommerce_inactive' ) === $codes
		&& '' === $html
		&& array() === $GLOBALS['ewpa_menu']
		&& 1 === count( $GLOBALS['ewpa_rows'] )
		&& empty( $GLOBALS['ewpa_registered'] );
	echo $safe ? 'INACTIVE-OK' : 'INACTIVE-FAILED';
	exit( 0 );
}

/*
 * ==========================================================================
 * WHAT AN MCP CLIENT CAN DO
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_run( array( 'order_id' => 50, 'status' => 'completed', 'note' => 'INJECTED' ) );
ewpa_check( 'a status change is never immediate and adds no note', ewpa_untouched() );
ewpa_check( 'a status change only files a request', 'pending_confirmation' === ewpa_status( $result ) && 'https://example.test/wp-admin/admin.php?page=ewpa-order-requests' === ( $result['confirm_url'] ?? '' ) && ! empty( $result['expires_at'] ) && ! empty( $result['message'] ) );
ewpa_check( 'the response names the order and both statuses', is_array( $result ) && 50 === $result['order_id'] && 'pending' === $result['old_status'] && 'completed' === ( $result['requested_status'] ?? '' ) && ! isset( $result['new_status'] ) );

// Who may ask for a change to an order that user 1 created, in every storage mode.
foreach ( EWPA_MODES as $mode ) {
	foreach ( array( 1 => true, 2 => true, 6 => true, 3 => false, 5 => false ) as $user_id => $allowed ) {
		ewpa_reset( $mode );
		$GLOBALS['ewpa_current_user'] = $user_id;

		$result = ewpa_run( array( 'order_id' => 50, 'status' => 'completed' ) );
		$as_due = $allowed ? 'pending_confirmation' === ewpa_status( $result ) : 'forbidden' === ewpa_error_code( $result ) && array() === $GLOBALS['ewpa_rows'];
		ewpa_check( $mode . ': ' . $GLOBALS['ewpa_users'][ $user_id ]->display_name . ( $allowed ? ' can' : ' cannot' ) . ' ask for a change to this order', $as_due && ewpa_untouched() );
	}
}

foreach ( array( 60 => 'a refund', 61 => 'another order type', 62 => 'a trashed order', 63 => 'an auto-draft', 64 => 'an unfinished checkout', 99 => 'a missing order', 0 => 'order 0' ) as $id => $label ) {
	ewpa_reset();
	ewpa_check( $label . ' is refused as not found', 'not_found' === ewpa_error_code( ewpa_run( array( 'order_id' => $id, 'status' => 'processing' ) ) ) && ewpa_untouched() && array() === $GLOBALS['ewpa_rows'] );
}

foreach ( array( 'nope', '', 'wc-', 'trash', 'wc-wc-completed', 'shipped', 'checkout-draft', 'wc-checkout-draft' ) as $status ) {
	ewpa_reset();
	ewpa_check( 'status "' . $status . '" is refused as invalid', 'invalid_status' === ewpa_error_code( ewpa_run( array( 'order_id' => 50, 'status' => $status ) ) ) && array() === $GLOBALS['ewpa_rows'] && ewpa_untouched() );
}

foreach ( array( 'pending', 'wc-pending' ) as $status ) {
	ewpa_reset();
	$result = ewpa_run( array( 'order_id' => 50, 'status' => $status, 'note' => 'x' ) );
	ewpa_check( 'asking for the current status as "' . $status . '" files nothing', 'already_set' === ewpa_status( $result ) && array() === $GLOBALS['ewpa_rows'] && ewpa_untouched() );
}

$permission = $GLOBALS['ewpa_registered']['ewpa/wc-update-order-status']['permission_callback'];
ewpa_reset();
$GLOBALS['ewpa_current_user'] = 4;
$denied                       = ! $permission( array() );
$GLOBALS['ewpa_current_user'] = 2;
ewpa_check( 'the ability still requires edit_shop_orders', $denied && $permission( array() ) );

if ( ! function_exists( 'ewpa_order_request_decide' ) ) {
	echo PHP_EOL . $ewpa_failures . ' check(s) FAILED out of ' . $ewpa_checks . '; includes/order-requests.php is missing, so the review checks did not run.' . PHP_EOL;
	exit( 1 );
}

$output = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --without-woocommerce 2>&1', $output );
ewpa_check( 'nothing breaks or is consumed while WooCommerce is inactive', array( 'INACTIVE-OK' ) === $output );

/*
 * ==========================================================================
 * PERMISSION ON EACH ORDER
 * ==========================================================================
 */

foreach ( EWPA_MODES as $mode ) {
	ewpa_reset( $mode );
	$filters = $GLOBALS['ewpa_filters'];
	$allowed = array();
	foreach ( array_keys( $GLOBALS['ewpa_users'] ) as $user_id ) {
		if ( ewpa_order_request_user_can( $user_id, 50 ) ) {
			$allowed[] = $user_id;
		}
	}
	ewpa_check( $mode . ': only users who manage every order can edit one created by someone else', array( 1, 2, 6, 7 ) === $allowed );
	ewpa_check( $mode . ': the permission check leaves no filter behind', array_filter( $GLOBALS['ewpa_filters'] ) === $filters );
}

// WooCommerce lets limited staff edit orders they created. Where it cannot tell, the check is stricter.
foreach ( array( 'legacy' => true, 'sync' => true, 'hpos' => true, 'hpos_old' => false, 'hpos_gone' => false, 'hpos_reused' => false ) as $mode => $allowed ) {
	ewpa_reset( $mode );
	ewpa_set_mode( $mode, 3 );
	ewpa_check( $mode . ': limited staff ' . ( $allowed ? 'can' : 'cannot' ) . ' edit an order they created', ewpa_order_request_user_can( 3, 50 ) === $allowed );
	ewpa_set_mode( $mode, 4 );
	ewpa_check( $mode . ': a customer cannot edit their own order', ! ewpa_order_request_user_can( 4, 50 ) );
}

// A plugin that restricts single orders is respected in every mode, even for an administrator.
foreach ( EWPA_MODES as $mode ) {
	ewpa_reset( $mode );
	add_filter(
		'map_meta_cap',
		static function ( $caps, $cap, $user_id, $args ) {
			return 'edit_post' === $cap && 50 === (int) $args[0] ? array( 'do_not_allow' ) : $caps;
		},
		10,
		4
	);
	ewpa_check( $mode . ': a restriction on one order applies to that order only', ! ewpa_order_request_user_can( 1, 50 ) && ewpa_order_request_user_can( 1, 51 ) );
}

// While one order is checked, other posts keep their own capabilities. User 6 manages orders, not posts.
ewpa_reset( 'hpos_old' );
$GLOBALS['ewpa_posts'][99] = array(
	'type'   => 'post',
	'author' => 1,
);
$ewpa_nested               = null;
add_filter(
	'map_meta_cap',
	static function ( $caps, $cap, $user_id, $args ) use ( &$ewpa_nested ) {
		if ( 'edit_post' === $cap && 50 === (int) $args[0] ) {
			$ewpa_nested = user_can( 6, 'edit_post', 99 );
		}
		return $caps;
	},
	10,
	4
);
ewpa_check( 'the order check does not change the capabilities of other posts', ewpa_order_request_user_can( 6, 50 ) && false === $ewpa_nested );

/*
 * ==========================================================================
 * WHAT THE REVIEWER DECIDES
 * ==========================================================================
 */

function ewpa_request_id(): string {
	return (string) array_key_first( ewpa_order_request_list() );
}

/** Files a request as user 7, then signs in the shop manager who reviews it. */
function ewpa_file( string $status = 'completed', string $note = '', int $order_id = 50 ): string {
	$GLOBALS['ewpa_current_user'] = 7;
	ewpa_run( array( 'order_id' => $order_id, 'status' => $status, 'note' => $note ) );
	$GLOBALS['ewpa_current_user'] = 2;
	return (string) array_key_last( ewpa_order_request_list() );
}

// Approval: exact status and note, through WooCommerce, credited to the reviewer.
ewpa_reset();
$note   = "It's at C:\\new \"dock\" &lt;b&gt;";
$id     = ewpa_file( 'wc-completed', $note . '<script></script>' );
$stored = ewpa_order_request_list()[ $id ];
ewpa_check( 'the request holds the normalized status and the sanitized note', array( 50, 'completed', $note, 7 ) === array( $stored['order_id'], $stored['status'], $stored['note'], $stored['user_id'] ) );

$heard = null;
$GLOBALS['ewpa_listeners']['woocommerce_order_status_completed'][] = static function ( $order_id, $order, $transition ) use ( &$heard ) {
	$heard = $transition['note'];
	$order->add_order_note( 'Other note: C:\\x' );
};

$result = ewpa_order_request_decide( $id, 'approve', 2 );
ewpa_check( 'an approved change is applied once, as a manual change, after loading the gateways', array( 'status' => 'updated', 'order_id' => 50 ) === $result && array( 'gateways', 'status:completed:manual' ) === $GLOBALS['ewpa_writes'] && 'completed' === $GLOBALS['ewpa_orders'][50]['status'] );
ewpa_check( 'the request is consumed before anything is written', 0 === $GLOBALS['ewpa_writes_at_delete'] && array() === $GLOBALS['ewpa_rows'] );
ewpa_check( 'WooCommerce hooks run and receive the note as approved', $note === $heard && in_array( 'woocommerce_order_status_changed', $GLOBALS['ewpa_actions'], true ) );
ewpa_check( 'the order note stores exactly the approved text', $note . ' Order status changed from pending to completed.' === $GLOBALS['ewpa_notes'][1]['comment_content'] );
ewpa_check( 'the order note is credited to the reviewer', 'Manager' === $GLOBALS['ewpa_notes'][1]['comment_author'] );
ewpa_check( 'notes added by other code are left as they are', 'Other note: C:x' === $GLOBALS['ewpa_notes'][0]['comment_content'] );
ewpa_check( 'the exact-note filter is removed afterwards', empty( $GLOBALS['ewpa_filters']['woocommerce_new_order_note_data'] ) );
ewpa_check( 'an approved request cannot be replayed', 'request_not_found' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && 2 === count( $GLOBALS['ewpa_writes'] ) );

ewpa_reset();
ewpa_order_request_decide( ewpa_file( 'on-hold' ), 'approve', 2 );
ewpa_check( 'a change without a note adds only the WooCommerce text', array( 'Order status changed from pending to on-hold.' ) === array_column( $GLOBALS['ewpa_notes'], 'comment_content' ) );

// Success is reported only when the order really has the approved status.
foreach ( array( 'refused' => 'pending', 'ignored' => 'pending', 'reported' => 'completed' ) as $failure => $status ) {
	ewpa_reset();
	$id                   = ewpa_file();
	$GLOBALS['ewpa_save'] = $failure;
	$result               = ewpa_order_request_decide( $id, 'approve', 2 );
	ewpa_check( 'save failure "' . $failure . '" is not reported as success', 'write_failed' === ewpa_error_code( $result ) && false !== strpos( $result->get_error_message(), wc_get_order_status_name( $status ) ) && array() === $GLOBALS['ewpa_rows'] );
}

ewpa_reset();
$id = ewpa_file( 'processing' );
$GLOBALS['ewpa_listeners']['woocommerce_order_status_changed'][] = static function ( $order_id ) {
	$GLOBALS['ewpa_orders'][ $order_id ]['status'] = 'on-hold';
};
$result = ewpa_order_request_decide( $id, 'approve', 2 );
ewpa_check( 'a status that another plugin replaces is reported as it is', 'write_failed' === ewpa_error_code( $result ) && false !== strpos( $result->get_error_message(), 'On hold' ) );

ewpa_reset();
$id = ewpa_file( 'on-hold' );
unset( $GLOBALS['ewpa_statuses']['wc-on-hold'] );
ewpa_check( 'a status that no longer exists is refused instead of becoming pending', 'invalid_status' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && ewpa_untouched() );

// Reject.
ewpa_reset();
$id     = ewpa_file();
$result = ewpa_order_request_decide( $id, 'reject', 2 );
ewpa_check( 'a rejected request writes nothing and is consumed', 'rejected' === ewpa_status( $result ) && ewpa_untouched() && array() === $GLOBALS['ewpa_rows'] );
foreach ( array( '', 'Approve', '1' ) as $decision ) {
	ewpa_reset();
	ewpa_order_request_decide( ewpa_file(), $decision, 2 );
	ewpa_check( 'decision "' . $decision . '" is never an approval', ewpa_untouched() );
}

// Every value the reviewer sees is bound to the request.
foreach ( array(
	'status'               => 'on-hold',
	'order_number'         => 'N-1',
	'date_created'         => new DateTime( '2026-11-02 UTC' ),
	'date_paid'            => new DateTime( '2026-11-03 UTC' ),
	'total'                => '1.00',
	'total_refunded'       => '5.00',
	'currency'             => 'USD',
	'payment_method'       => 'cod',
	'payment_method_title' => 'Cash',
	'customer_id'          => 10,
	'billing_first_name'   => 'Eve',
	'billing_last_name'    => 'Roe',
	'billing_email'        => 'eve@example.test',
	'customer_note'        => 'Swapped',
	'items'                => array(),
) as $field => $value ) {
	ewpa_reset();
	$id = ewpa_file();
	$GLOBALS['ewpa_orders'][50][ $field ] = $value;
	ewpa_check( $field . ': a later change cancels the request', 'order_changed' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && array() === $GLOBALS['ewpa_writes'] && array() === $GLOBALS['ewpa_rows'] );
}
foreach ( array( 'name' => 'Red shirt', 'quantity' => 3, 'total' => '1.00', 'product_id' => 99, 'variation_id' => 98 ) as $field => $value ) {
	ewpa_reset();
	$id = ewpa_file();
	$GLOBALS['ewpa_orders'][50]['items'][5][ $field ] = $value;
	ewpa_check( 'item ' . $field . ': a later change cancels the request', 'order_changed' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && array() === $GLOBALS['ewpa_writes'] );
}

ewpa_reset();
$id = ewpa_file();
$GLOBALS['ewpa_orders'][50]['items'][6]['total'] = '6.00';
ewpa_check( 'a changed coupon discount cancels the request', 'order_changed' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) );

// WooCommerce returns the refunded total as a number or as a string, depending on its cache.
ewpa_reset();
$id = ewpa_file();
$GLOBALS['ewpa_orders'][50]['total_refunded'] = '0.00';
ewpa_check( 'an equal refunded total of another type does not cancel the request', 'updated' === ewpa_status( ewpa_order_request_decide( $id, 'approve', 2 ) ) );

ewpa_reset();
$first  = ewpa_file( 'processing' );
$second = ewpa_file( 'completed' );
ewpa_order_request_decide( $first, 'approve', 2 );
ewpa_check( 'approving one request cancels the others for the same order', $first !== $second && 'order_changed' === ewpa_error_code( ewpa_order_request_decide( $second, 'approve', 2 ) ) && 'processing' === $GLOBALS['ewpa_orders'][50]['status'] );

// Orders that are gone or stopped being regular orders.
foreach ( array( 'approve' => 'not_found', 'reject' => '' ) as $decision => $code ) {
	ewpa_reset();
	$id = ewpa_file();
	unset( $GLOBALS['ewpa_orders'][50], $GLOBALS['ewpa_posts'][50] );
	$result = ewpa_order_request_decide( $id, $decision, 2 );
	ewpa_check( $decision . ' on a deleted order writes nothing and consumes the request', $code === ewpa_error_code( $result ) && array() === $GLOBALS['ewpa_writes'] && array() === $GLOBALS['ewpa_rows'] );

	ewpa_reset();
	$id = ewpa_file();
	$GLOBALS['ewpa_orders'][50]['status'] = 'trash';
	$result = ewpa_order_request_decide( $id, $decision, 2 );
	ewpa_check( $decision . ' on a trashed order writes nothing and consumes the request', $code === ewpa_error_code( $result ) && array() === $GLOBALS['ewpa_writes'] && array() === $GLOBALS['ewpa_rows'] );
}

ewpa_reset();
$id = ewpa_file();
$GLOBALS['ewpa_orders'][50]['type'] = 'shop_order_refund';
ewpa_check( 'a request never applies to a refund', 'not_found' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && array() === $GLOBALS['ewpa_writes'] );

ewpa_reset();
$id = ewpa_file();
unset( $GLOBALS['ewpa_orders'][50], $GLOBALS['ewpa_posts'][50] );
ewpa_check( 'limited staff cannot clear a request for a deleted order', 'forbidden' === ewpa_error_code( ewpa_order_request_decide( $id, 'reject', 3 ) ) && 1 === count( $GLOBALS['ewpa_rows'] ) );

// Permissions at decision time.
foreach ( EWPA_MODES as $mode ) {
	ewpa_reset( $mode );
	$id     = ewpa_file();
	$denied = true;
	foreach ( array( 3, 4, 5 ) as $user_id ) {
		foreach ( array( 'approve', 'reject' ) as $decision ) {
			$denied = $denied && 'forbidden' === ewpa_error_code( ewpa_order_request_decide( $id, $decision, $user_id ) );
		}
	}
	ewpa_check( $mode . ': reviewers without permission for the order can neither approve nor reject', $denied && ewpa_untouched() );
	ewpa_check( $mode . ': refused reviewers do not consume the request', '' !== $id && ewpa_request_id() === $id );
	ewpa_check( $mode . ': a shop manager can approve', 'updated' === ewpa_status( ewpa_order_request_decide( $id, 'approve', 2 ) ) );
}

ewpa_reset();
$id = ewpa_file();
$GLOBALS['ewpa_user_caps'][2] = array( 'edit_others_shop_orders' );
ewpa_check( 'the reviewer always needs edit_shop_orders', 'forbidden' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && ewpa_request_id() === $id );

ewpa_check( 'a subscriber cannot find out which requests exist', 'forbidden' === ewpa_error_code( ewpa_order_request_decide( 'nope', 'reject', 4 ) ) );

foreach ( array(
	'lost every capability'            => array(),
	'lost permission for this order'    => array( 'edit_shop_orders' ),
	'lost the general order capability' => array( 'edit_others_shop_orders' ),
) as $label => $caps ) {
	ewpa_reset();
	$id = ewpa_file();
	$GLOBALS['ewpa_user_caps'][7] = $caps;
	ewpa_check( 'a requester who ' . $label . ' cannot change the order', 'requester_not_allowed' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && ewpa_untouched() );
}
ewpa_reset();
$id = ewpa_file();
unset( $GLOBALS['ewpa_users'][7] );
ewpa_check( 'a requester who no longer exists cannot change the order', 'requester_not_allowed' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && ewpa_untouched() );

// Concurrency, expiry, limits and malformed IDs.
ewpa_reset();
$id                        = ewpa_file();
$GLOBALS['ewpa_lose_race'] = true;
ewpa_check( 'the request that loses a race changes nothing', 'request_not_found' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && ewpa_untouched() );

ewpa_reset();
$id  = ewpa_file();
$ttl = $GLOBALS['ewpa_rows'][ 'ewpa_order_request_' . $id ]['expires'] - time();
ewpa_check( 'a request expires after 7 days', $ttl <= 604800 && $ttl > 604790 );
$GLOBALS['ewpa_rows'][ 'ewpa_order_request_' . $id ]['expires'] = time() - 1;
ewpa_check( 'an expired request cannot be approved', 'request_not_found' === ewpa_error_code( ewpa_order_request_decide( $id, 'approve', 2 ) ) && ewpa_untouched() );
ewpa_check( 'an expired request is not listed', array() === ewpa_order_request_list() );
$new = ewpa_file();
ewpa_check( 'filing a request removes expired ones', $new !== $id && 1 === count( $GLOBALS['ewpa_rows'] ) );

ewpa_reset();
ewpa_file();
ewpa_file( 'wc-completed' );
ewpa_check( 'an identical request is reused, with or without the prefix', 1 === count( $GLOBALS['ewpa_rows'] ) );
for ( $i = 1; $i < EWPA_ORDER_REQUEST_MAX; $i++ ) {
	ewpa_file( 'completed', 'Note ' . $i );
}
$before = $GLOBALS['ewpa_rows'];
$result = ewpa_run( array( 'order_id' => 51, 'status' => 'completed' ) );
ewpa_check( 'a full queue refuses new requests and keeps the existing ones', 100 === count( $before ) && 'too_many_requests' === ewpa_error_code( $result ) && $before === $GLOBALS['ewpa_rows'] );
$GLOBALS['ewpa_current_user'] = 7;
$result                       = ewpa_run( array( 'order_id' => 50, 'status' => 'completed' ) );
ewpa_check( 'a full queue still reports an identical pending request', 'pending_confirmation' === ewpa_status( $result ) && $before === $GLOBALS['ewpa_rows'] );
foreach ( array( '', 'nope', '../x' ) as $bad ) {
	ewpa_check( 'malformed ID is refused: "' . $bad . '"', 'request_not_found' === ewpa_error_code( ewpa_order_request_decide( $bad, 'approve', 2 ) ) );
}

ewpa_reset();
ewpa_file();
$GLOBALS['ewpa_rows']['ewpa_comment_request_abc'] = array(
	'user_id'     => 7,
	'type'        => 'approve',
	'comment_id'  => 1,
	'data'        => array(),
	'target_hash' => 'x',
	'expires'     => time() + 60,
);
ewpa_check( 'order and comment requests do not mix', 1 === count( ewpa_order_request_list() ) && 1 === count( ewpa_comment_requests() ) );

/*
 * ==========================================================================
 * THE WP-ADMIN SCREEN AND FORM
 * ==========================================================================
 */

function ewpa_post_decision( string $id, ?string $decision, string $nonce, int $user_id ): string {
	$GLOBALS['ewpa_current_user'] = $user_id;

	$_POST = array(
		'ewpa_request' => $id,
		'_wpnonce'     => $nonce,
	);
	if ( null !== $decision ) {
		$_POST['ewpa_decision'] = $decision;
	}
	try {
		ewpa_order_request_handle_post();
	} catch ( Ewpa_Redirect $e ) {
		return 'redirect';
	} catch ( Ewpa_Died $e ) {
		return 'died';
	}
	return 'returned';
}

function ewpa_render( string $callback, int $user_id ): string {
	$GLOBALS['ewpa_current_user'] = $user_id;
	ob_start();
	$callback();
	return (string) ob_get_clean();
}

ewpa_reset();
$id    = ewpa_file();
$other = ewpa_file( 'completed', '', 51 );
$nonce = 'nonce:ewpa_order_request_';
ewpa_check( 'the form needs a nonce', 'died' === ewpa_post_decision( $id, 'approve', '', 2 ) );
ewpa_check( 'the nonce of another request is refused', 'died' === ewpa_post_decision( $id, 'approve', $nonce . $other, 2 ) );
ewpa_check( 'the nonce of a comment request is refused', 'died' === ewpa_post_decision( $id, 'approve', 'nonce:ewpa_comment_request_' . $id, 2 ) );
ewpa_check( 'the form needs edit_shop_orders', 'died' === ewpa_post_decision( $id, 'approve', $nonce . $id, 4 ) );
ewpa_check( 'the form also checks the order', 'redirect' === ewpa_post_decision( $id, 'approve', $nonce . $id, 3 ) && 'error' === get_transient( 'ewpa_order_notice_3' )['type'] );
ewpa_check( 'refused submissions change nothing', ewpa_untouched() && 2 === count( $GLOBALS['ewpa_rows'] ) );
ewpa_check( 'a missing decision is never an approval', 'redirect' === ewpa_post_decision( $other, null, $nonce . $other, 2 ) && array() === $GLOBALS['ewpa_writes'] && 1 === count( $GLOBALS['ewpa_rows'] ) );
ewpa_check( 'a valid submission changes the status', 'redirect' === ewpa_post_decision( $id, 'approve', $nonce . $id, 2 ) && 'completed' === $GLOBALS['ewpa_orders'][50]['status'] && 'success' === get_transient( 'ewpa_order_notice_2' )['type'] );

ewpa_reset();
$GLOBALS['ewpa_orders'][50]['customer_note']      = '<img src=x onerror=alert(1)>';
$GLOBALS['ewpa_orders'][50]['billing_first_name'] = '&lt;i&gt;Ann';
$GLOBALS['ewpa_orders'][50]['items'][5]['name']   = '<a href="https://evil.test">Shirt</a>';

$id   = ewpa_file( 'completed', 'Ship &lt;b&gt;now' );
$html = ewpa_render( 'ewpa_order_request_render_page', 2 );
ewpa_check( 'the screen shows customer text and item names as source', false === strpos( $html, '<img src=x' ) && false !== strpos( $html, '&lt;img src=x' ) && false === strpos( $html, '<a href="https://evil.test"' ) && false !== strpos( $html, '&lt;a href=&quot;https://evil.test' ) );
ewpa_check( 'escaped markup and live markup look different', false !== strpos( $html, 'Ship &amp;lt;b&amp;gt;now' ) && false !== strpos( $html, '&amp;lt;i&amp;gt;Ann' ) );
ewpa_check( 'the screen shows both statuses', false !== strpos( $html, 'Pending payment (pending)' ) && false !== strpos( $html, 'Completed (completed)' ) );
$missing = array();
foreach ( array( '#50', 'N-50', '2026-11-01 10:00:00 UTC', '40.00', 'EUR', 'bacs', 'Bank transfer', '>9<', 'Lee', 'ann@example.test', 'SUMMER', '35.00', '5.00', '12', '13', 'Requested by Agent' ) as $text ) {
	if ( false === strpos( $html, $text ) ) {
		$missing[] = $text;
	}
}
ewpa_check( 'the screen shows the order data' . ( $missing ? ' (missing: ' . implode( ', ', $missing ) . ')' : '' ), array() === $missing );
ewpa_check( 'the screen offers both decisions with the nonce of the request', false !== strpos( $html, 'value="approve"' ) && false !== strpos( $html, 'value="reject"' ) && false !== strpos( $html, 'value="nonce:ewpa_order_request_' . $id . '"' ) );
ewpa_check( 'the form posts to its own action', false !== strpos( $html, 'name="action" value="ewpa_order_request"' ) );
foreach ( array( 3, 5 ) as $user_id ) {
	$denied = ewpa_render( 'ewpa_order_request_render_page', $user_id );
	ewpa_check( $GLOBALS['ewpa_users'][ $user_id ]->display_name . ' does not see orders they cannot edit', false !== strpos( $denied, 'There are no requests to review.' ) && false === strpos( $denied, 'ann@example.test' ) && false === strpos( $denied, '<form' ) );
}
ewpa_check( 'a subscriber sees nothing', '' === ewpa_render( 'ewpa_order_request_render_page', 4 ) );

$GLOBALS['ewpa_orders'][50]['total'] = '1.00';
$html = ewpa_render( 'ewpa_order_request_render_page', 2 );
ewpa_check( 'a stale request can only be rejected', false === strpos( $html, 'value="approve"' ) && false !== strpos( $html, 'value="reject"' ) );
unset( $GLOBALS['ewpa_orders'][50], $GLOBALS['ewpa_posts'][50] );
$html = ewpa_render( 'ewpa_order_request_render_page', 2 );
ewpa_check( 'a request for a deleted order can only be rejected', false === strpos( $html, 'value="approve"' ) && false !== strpos( $html, 'value="reject"' ) );

// Limited staff cannot open the WooCommerce menu, so the page cannot hang from it.
foreach ( array( 2 => 'woocommerce', 3 => 'admin.php' ) as $user_id => $parent ) {
	ewpa_reset();
	$GLOBALS['ewpa_current_user'] = $user_id;
	ewpa_order_request_menu();
	$page = $GLOBALS['ewpa_menu'][0] ?? array();
	ewpa_check( 'the page of ' . $GLOBALS['ewpa_users'][ $user_id ]->display_name . ' is under ' . $parent, array( $parent, 'edit_shop_orders', 'ewpa-order-requests' ) === array( $page[0] ?? '', $page[3] ?? '', $page[4] ?? '' ) );
}

foreach ( array( 'dashboard' => true, 'edit-shop_order' => true, 'shop_order' => true, 'woocommerce_page_wc-orders' => true, 'admin_page_wc-orders' => true, 'plugins' => false ) as $screen => $shown ) {
	ewpa_reset();
	ewpa_file();
	$GLOBALS['ewpa_screen'] = $screen;

	$html = ewpa_render( 'ewpa_order_request_pending_notice', 2 );
	ewpa_check( 'pending notice on ' . $screen . ': ' . ( $shown ? 'yes' : 'no' ), $shown ? false !== strpos( $html, '1 order request is waiting' ) : '' === $html );
}
$GLOBALS['ewpa_screen'] = 'woocommerce_page_wc-orders';
ewpa_check( 'the notice only counts requests the user can review', '' === ewpa_render( 'ewpa_order_request_pending_notice', 3 ) && '' === ewpa_render( 'ewpa_order_request_pending_notice', 4 ) );

echo PHP_EOL;
if ( $ewpa_failures > 0 ) {
	echo $ewpa_failures . ' check(s) FAILED out of ' . $ewpa_checks . '.' . PHP_EOL;
	exit( 1 );
}
echo $ewpa_checks . ' check(s) passed.' . PHP_EOL;
