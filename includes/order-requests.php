<?php
/**
 * Human confirmation for WooCommerce order status changes requested through MCP.
 *
 * Orders carry text written by customers (names, notes), which can hold
 * instructions aimed at an AI agent, and a status change can send emails, move
 * stock, capture payments or grant downloads. An MCP client can therefore only
 * file a request: someone who can edit that order has to approve it in wp-admin.
 *
 * This follows the same design as includes/comment-requests.php:
 *
 * - The approval form carries a WordPress nonce, which neither an Application
 *   Password, the Bearer token nor an OAuth session can produce.
 * - A request stores the exact status and note, and a hash of everything the
 *   reviewer sees about the order. If any of it changes, the request is cancelled.
 * - Each request is its own options row and is consumed with an atomic DELETE,
 *   through the storage helpers in includes/upload-links.php.
 *
 * This file is loaded without WooCommerce too, so nothing here may assume that
 * its functions or classes exist.
 *
 * @package EnableAbilitiesForMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'EWPA_ORDER_REQUEST_PREFIX' ) ) {
	define( 'EWPA_ORDER_REQUEST_PREFIX', 'ewpa_order_request_' );
}
if ( ! defined( 'EWPA_ORDER_REQUEST_TTL' ) ) {
	define( 'EWPA_ORDER_REQUEST_TTL', 604800 );
}
if ( ! defined( 'EWPA_ORDER_REQUEST_MAX' ) ) {
	define( 'EWPA_ORDER_REQUEST_MAX', 100 );
}

// ─── Orders ──────────────────────────────────────────────────────────────────

/**
 * Loads a regular order.
 *
 * The function wc_get_order() also returns refunds, which have no status to
 * manage, and the order types of other plugins, such as subscriptions, whose
 * statuses work differently. Neither is accepted here.
 *
 * @param int $order_id Order ID.
 * @return object|null WC_Order, or null.
 */
function ewpa_order_request_get_order( int $order_id ) {
	$order = $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

	return $order instanceof WC_Order && 'shop_order' === $order->get_type() ? $order : null;
}

/**
 * Checks that a status is one that a placed order can have.
 *
 * Trashed orders and auto-drafts use statuses that WooCommerce does not list.
 * Unfinished checkouts (checkout-draft) are listed, but they still belong to the
 * customer, and WooCommerce deletes them for good after a day. Its own MCP
 * abilities leave that status out as well.
 *
 * @param string $status Status without the "wc-" prefix.
 * @return bool
 */
function ewpa_order_request_is_status( string $status ): bool {
	return 'checkout-draft' !== $status && array_key_exists( 'wc-' . $status, wc_get_order_statuses() );
}

/**
 * Checks that a user may edit one order, in every storage mode of WooCommerce.
 *
 * WooCommerce checks orders with the edit_post capability of their post type
 * (edit_shop_order), which core resolves from the post with the same ID. The
 * result depends on what that post is:
 *
 * - HPOS off, or on with sync: it is the order, or a copy of it. Core asks for
 *   edit_others_shop_orders, or only edit_shop_orders from the post author.
 * - HPOS without sync: it is a placeholder (shop_order_placehold) that uses the
 *   capabilities of posts, so edit_others_posts would be enough to edit any
 *   order. If it is missing, core refuses everyone, administrators included.
 *   Since 10.7 WooCommerce fixes this in map_meta_cap, at priority 0.
 * - That fix does not cover older versions, orders that sync has not copied yet,
 *   or IDs shared with unrelated content.
 *
 * So, when the post is not the order, a filter that runs before WooCommerce's
 * makes edit_others_shop_orders the requirement. WooCommerce can still apply its
 * own rule, including the one for the author of the order, and plugins that
 * restrict single orders keep the last word. Administrators and shop managers
 * have edit_others_shop_orders. Where WooCommerce has no rule of its own, users
 * without that capability are refused, even for orders they created.
 *
 * The general edit_shop_orders capability is always required. If there is no
 * regular order to check, only users who manage every order are accepted.
 *
 * @param int $user_id  User ID.
 * @param int $order_id Order ID.
 * @return bool
 */
function ewpa_order_request_user_can( int $user_id, int $order_id ): bool {
	if ( ! user_can( $user_id, 'edit_shop_orders' ) ) {
		return false;
	}

	$order = ewpa_order_request_get_order( $order_id );
	if ( ! $order ) {
		return user_can( $user_id, 'edit_others_shop_orders' );
	}

	$type = get_post_type_object( $order->get_type() );
	if ( ! $type ) {
		return false;
	}

	if ( get_post_type( $order_id ) === $order->get_type() ) {
		return user_can( $user_id, $type->cap->edit_post, $order_id );
	}

	$use_order_caps = static function ( $caps, $cap, $checked_user, $args ) use ( $type, $order_id ) {
		return 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $order_id ? array( $type->cap->edit_others_posts ) : $caps;
	};

	add_filter( 'map_meta_cap', $use_order_caps, PHP_INT_MIN, 4 );
	try {
		return user_can( $user_id, $type->cap->edit_post, $order_id );
	} finally {
		remove_filter( 'map_meta_cap', $use_order_caps, PHP_INT_MIN );
	}
}

/**
 * Returns the order data shown to the reviewer.
 *
 * Requests are bound to a hash of this array and the review screen prints only
 * this array, so everything shown is checked again on approval. The values are
 * the stored ones ("edit" context), not translated or formatted: the requester
 * and the reviewer can use different languages.
 *
 * @param object $order WC_Order.
 * @return array<string,mixed> Strings, plus the list of items.
 */
function ewpa_order_request_details( $order ): array {
	$created = $order->get_date_created( 'edit' );
	$paid    = $order->get_date_paid( 'edit' );
	$items   = array();

	foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee', 'coupon' ) ) as $item_id => $item ) {
		$is_product = 'line_item' === $item->get_type();

		$items[ (int) $item_id ] = array(
			'type'         => (string) $item->get_type(),
			'name'         => (string) $item->get_name( 'edit' ),
			'quantity'     => (string) $item->get_quantity(),
			'total'        => (string) ( 'coupon' === $item->get_type() ? $item->get_discount( 'edit' ) : $item->get_total( 'edit' ) ),
			'product_id'   => $is_product ? (string) $item->get_product_id( 'edit' ) : '',
			'variation_id' => $is_product ? (string) $item->get_variation_id( 'edit' ) : '',
		);
	}

	return array(
		'status'               => (string) $order->get_status( 'edit' ),
		'order_number'         => (string) $order->get_order_number(),
		'date_created'         => $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) . ' UTC' : '',
		'date_paid'            => $paid ? gmdate( 'Y-m-d H:i:s', $paid->getTimestamp() ) . ' UTC' : '',
		'total'                => (string) $order->get_total( 'edit' ),
		// Cached as a number or a string, so compare its value.
		'total_refunded'       => (string) (float) $order->get_total_refunded(),
		'currency'             => (string) $order->get_currency( 'edit' ),
		'payment_method'       => (string) $order->get_payment_method( 'edit' ),
		'payment_method_title' => (string) $order->get_payment_method_title( 'edit' ),
		'customer_id'          => (string) $order->get_customer_id( 'edit' ),
		'billing_first_name'   => (string) $order->get_billing_first_name( 'edit' ),
		'billing_last_name'    => (string) $order->get_billing_last_name( 'edit' ),
		'billing_email'        => (string) $order->get_billing_email( 'edit' ),
		'customer_note'        => (string) $order->get_customer_note( 'edit' ),
		'items'                => $items,
	);
}

/**
 * Hashes the order data shown to the reviewer.
 *
 * @param object $order WC_Order.
 * @return string
 */
function ewpa_order_request_target_hash( $order ): string {
	// serialize() is length-prefixed and, unlike JSON, accepts invalid UTF-8.
	return hash( 'sha256', serialize( array( (int) $order->get_id(), ewpa_order_request_details( $order ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only, never unserialized.
}

// ─── Requests ────────────────────────────────────────────────────────────────

/**
 * Returns the pending requests, oldest first.
 *
 * @return array<string,array> Request ID => record.
 */
function ewpa_order_request_list(): array {
	$now      = time();
	$requests = array_filter(
		ewpa_upload_link_list( EWPA_ORDER_REQUEST_PREFIX ),
		static function ( $record ) use ( $now ) {
			return isset( $record['order_id'], $record['status'], $record['note'], $record['target_hash'] ) && (int) $record['expires'] > $now;
		}
	);

	uasort(
		$requests,
		static function ( $a, $b ) {
			return (int) $a['expires'] <=> (int) $b['expires'];
		}
	);

	return $requests;
}

/**
 * Returns the pending requests a user may review, oldest first.
 *
 * The others stay hidden: a request shows the customer's details.
 *
 * @param int $user_id User ID.
 * @return array<string,array> Request ID => record.
 */
function ewpa_order_request_list_for( int $user_id ): array {
	if ( ! function_exists( 'wc_get_order' ) || ! user_can( $user_id, 'edit_shop_orders' ) ) {
		return array();
	}

	return array_filter(
		ewpa_order_request_list(),
		static function ( $request ) use ( $user_id ) {
			return ewpa_order_request_user_can( $user_id, (int) $request['order_id'] );
		}
	);
}

/**
 * Validates a status change asked for over MCP and files it for review.
 *
 * Never changes the order and never adds a note.
 *
 * @param int    $order_id Order ID.
 * @param string $status   Requested status, with or without the "wc-" prefix.
 * @param string $note     Sanitized note to add to the order on approval.
 * @param int    $user_id  User who asked for the change.
 * @return array|WP_Error Ability response.
 */
function ewpa_order_request_submit( int $order_id, string $status, string $note, int $user_id ) {
	$order = ewpa_order_request_get_order( $order_id );
	if ( ! $order || ! ewpa_order_request_is_status( (string) $order->get_status( 'edit' ) ) ) {
		return new WP_Error( 'not_found', __( 'Order not found.', 'enable-abilities-for-mcp' ), array( 'status' => 404 ) );
	}

	if ( ! ewpa_order_request_user_can( $user_id, $order_id ) ) {
		return new WP_Error( 'forbidden', __( 'You do not have permission to edit this order.', 'enable-abilities-for-mcp' ), array( 'status' => 403 ) );
	}

	$status = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	if ( ! ewpa_order_request_is_status( $status ) ) {
		return new WP_Error( 'invalid_status', __( 'Invalid order status.', 'enable-abilities-for-mcp' ), array( 'status' => 400 ) );
	}

	$response = array(
		'order_id'         => $order_id,
		'old_status'       => (string) $order->get_status( 'edit' ),
		'requested_status' => $status,
	);

	if ( $response['old_status'] === $status ) {
		return array_merge(
			$response,
			array(
				'status'  => 'already_set',
				'message' => 'The order already has this status. Nothing was changed, no note was added and no request was filed.',
			)
		);
	}

	$request = ewpa_order_request_create( $order, $status, $note, $user_id );

	return is_wp_error( $request ) ? $request : array_merge( $response, $request );
}

/**
 * Files a request, or reuses an identical pending one.
 *
 * @param object $order   WC_Order.
 * @param string $status  Requested status, without the "wc-" prefix.
 * @param string $note    Sanitized note.
 * @param int    $user_id User who asked for the change.
 * @return array|WP_Error Ability response fields.
 */
function ewpa_order_request_create( $order, string $status, string $note, int $user_id ) {
	$now = time();
	foreach ( ewpa_upload_link_list( EWPA_ORDER_REQUEST_PREFIX ) as $id => $record ) {
		if ( (int) $record['expires'] <= $now ) {
			ewpa_upload_link_take( EWPA_ORDER_REQUEST_PREFIX . $id );
		}
	}

	$request = array(
		'user_id'     => $user_id,
		'order_id'    => (int) $order->get_id(),
		'status'      => $status,
		'note'        => $note,
		'target_hash' => ewpa_order_request_target_hash( $order ),
	);

	$pending = ewpa_order_request_list();
	foreach ( $pending as $record ) {
		if ( array_intersect_key( $record, $request ) === $request ) {
			return ewpa_order_request_response( $record );
		}
	}

	// Refuse instead of evicting: new requests must not push out the ones waiting for review.
	if ( count( $pending ) >= EWPA_ORDER_REQUEST_MAX ) {
		return new WP_Error( 'too_many_requests', 'Too many order requests are waiting for review. Ask a shop manager to review them in wp-admin under WooCommerce > MCP Requests.' );
	}

	$request['expires'] = $now + EWPA_ORDER_REQUEST_TTL;
	if ( ! ewpa_upload_link_write( EWPA_ORDER_REQUEST_PREFIX . bin2hex( random_bytes( 16 ) ), $request ) ) {
		return new WP_Error( 'request_failed', 'Could not save the request for review.' );
	}

	return ewpa_order_request_response( $request );
}

/**
 * Builds the part of the ability response that describes a pending request.
 *
 * @param array $request Request record.
 * @return array
 */
function ewpa_order_request_response( array $request ): array {
	$url = admin_url( 'admin.php?page=ewpa-order-requests' );

	return array(
		'status'      => 'pending_confirmation',
		'confirm_url' => $url,
		'expires_at'  => gmdate( 'c', (int) $request['expires'] ),
		'message'     => sprintf( 'Nothing has changed yet. A person who can edit this order must review and approve this request at %s. The request is cancelled if the order changes.', $url ),
	);
}

/**
 * Checks that a request can still be applied exactly as it was filed.
 *
 * @param array $request Request record.
 * @return object|WP_Error The WC_Order to change.
 */
function ewpa_order_request_check( array $request ) {
	$order = ewpa_order_request_get_order( (int) $request['order_id'] );
	if ( ! $order || ! ewpa_order_request_is_status( (string) $order->get_status( 'edit' ) ) ) {
		return new WP_Error( 'not_found', __( 'This order no longer exists, is in the trash or cannot be changed here.', 'enable-abilities-for-mcp' ) );
	}

	if ( ! hash_equals( (string) $request['target_hash'], ewpa_order_request_target_hash( $order ) ) ) {
		return new WP_Error( 'order_changed', __( 'The order changed after this request was made, so the request can no longer be approved.', 'enable-abilities-for-mcp' ) );
	}

	// WooCommerce would silently save an unknown status as "pending".
	if ( ! ewpa_order_request_is_status( (string) $request['status'] ) ) {
		return new WP_Error( 'invalid_status', __( 'The requested order status no longer exists.', 'enable-abilities-for-mcp' ) );
	}

	$requester = (int) $request['user_id'];
	if ( ! get_userdata( $requester ) || ! ewpa_order_request_user_can( $requester, (int) $request['order_id'] ) ) {
		return new WP_Error( 'requester_not_allowed', __( 'The user who made this request can no longer edit this order.', 'enable-abilities-for-mcp' ) );
	}

	return $order;
}

/**
 * Applies a reviewer's decision on a request.
 *
 * @param string $id          Request ID.
 * @param string $decision    "approve"; any other value rejects the request.
 * @param int    $reviewer_id User deciding.
 * @return array|WP_Error Outcome with "status" and "order_id" keys.
 */
function ewpa_order_request_decide( string $id, string $decision, int $reviewer_id ) {
	if ( ! user_can( $reviewer_id, 'edit_shop_orders' ) ) {
		return new WP_Error( 'forbidden', __( 'You are not allowed to review order requests.', 'enable-abilities-for-mcp' ) );
	}

	// Without WooCommerce every order would look deleted.
	if ( ! function_exists( 'wc_get_order' ) ) {
		return new WP_Error( 'woocommerce_inactive', __( 'WooCommerce must be active to review order requests.', 'enable-abilities-for-mcp' ) );
	}

	$not_found = new WP_Error( 'request_not_found', __( 'This request does not exist, has expired or was already reviewed.', 'enable-abilities-for-mcp' ) );
	$requests  = ewpa_order_request_list();
	if ( ! isset( $requests[ $id ] ) ) {
		return $not_found;
	}

	$request  = $requests[ $id ];
	$order_id = (int) $request['order_id'];

	// Rejecting needs the same permission, so nobody can discard requests for orders they cannot edit.
	if ( ! ewpa_order_request_user_can( $reviewer_id, $order_id ) ) {
		return new WP_Error( 'forbidden', __( 'You do not have permission to edit this order.', 'enable-abilities-for-mcp' ) );
	}

	// Consume the request before writing, so two submissions can never both apply it.
	if ( ! ewpa_upload_link_take( EWPA_ORDER_REQUEST_PREFIX . $id ) ) {
		return $not_found;
	}

	if ( 'approve' !== $decision ) {
		return array(
			'status'   => 'rejected',
			'order_id' => $order_id,
		);
	}

	$order = ewpa_order_request_check( $request );
	if ( is_wp_error( $order ) ) {
		return $order;
	}

	return ewpa_order_request_apply( $order, (string) $request['status'], (string) $request['note'] );
}

/**
 * Changes the status as approved. Only ewpa_order_request_decide() may call this.
 *
 * The change is made the way wp-admin makes it. The payment gateways are loaded
 * first, because some of them react to the new status, and the change is marked
 * as manual. All the usual WooCommerce hooks run, and the order note is credited
 * to the reviewer, who made the decision.
 *
 * WooCommerce saves the note and its own text about the change as a single order
 * note. It does not slash that text, but core unslashes it on save, so the note
 * would lose its backslashes. They are protected at the last moment, so the hooks
 * still get the note as it was approved, and only for that order note.
 *
 * The boolean from update_status() is not enough: some versions return true even
 * if saving failed, and other plugins can change the status again. The order is
 * loaded again and the change counts only if it has the approved status.
 *
 * @param object $order  WC_Order.
 * @param string $status Approved status, without the "wc-" prefix.
 * @param string $note   Approved note.
 * @return array|WP_Error
 */
function ewpa_order_request_apply( $order, string $status, string $note ) {
	$order_id  = (int) $order->get_id();
	$keep_note = static function ( $data ) use ( $order_id, $note ) {
		if ( '' !== $note && is_array( $data ) && (int) ( $data['comment_post_ID'] ?? 0 ) === $order_id && 0 === strpos( (string) ( $data['comment_content'] ?? '' ), $note ) ) {
			$data['comment_content'] = wp_slash( $data['comment_content'] );
		}

		return $data;
	};

	WC()->payment_gateways();

	add_filter( 'woocommerce_new_order_note_data', $keep_note, PHP_INT_MAX );
	try {
		$saved = $order->update_status( $status, $note, true );
	} finally {
		remove_filter( 'woocommerce_new_order_note_data', $keep_note, PHP_INT_MAX );
	}

	$order   = ewpa_order_request_get_order( $order_id );
	$current = $order ? (string) $order->get_status( 'edit' ) : '';

	if ( ! $saved || $current !== $status ) {
		return new WP_Error(
			'write_failed',
			sprintf(
				/* translators: %s: order status */
				__( 'WooCommerce did not confirm the change. The order status is now: %s. Check the order and its notes before you ask for the change again.', 'enable-abilities-for-mcp' ),
				$order ? wc_get_order_status_name( $current ) : __( 'unknown', 'enable-abilities-for-mcp' )
			)
		);
	}

	return array(
		'status'   => 'updated',
		'order_id' => $order_id,
	);
}

// ─── Review screen ───────────────────────────────────────────────────────────

add_action( 'admin_menu', 'ewpa_order_request_menu' );
add_action( 'admin_notices', 'ewpa_order_request_pending_notice' );
add_action( 'admin_post_ewpa_order_request', 'ewpa_order_request_handle_post' );

/**
 * Adds the review screen under WooCommerce.
 *
 * The WooCommerce menu needs edit_others_shop_orders. For users without it the
 * page is added to admin.php, as WooCommerce does with its own orders page: it
 * has no menu item, but its link works.
 *
 * @return void
 */
function ewpa_order_request_menu(): void {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return;
	}

	add_submenu_page(
		current_user_can( 'edit_others_shop_orders' ) ? 'woocommerce' : 'admin.php',
		__( 'MCP Order Requests', 'enable-abilities-for-mcp' ),
		__( 'MCP Requests', 'enable-abilities-for-mcp' ),
		'edit_shop_orders',
		'ewpa-order-requests',
		'ewpa_order_request_render_page'
	);
}

/**
 * Tells reviewers on the dashboard and the order screens that requests are waiting.
 *
 * The order screens are "edit-shop_order" and "shop_order" with legacy storage,
 * and "wc-orders" with HPOS, whose prefix depends on the parent menu.
 *
 * @return void
 */
function ewpa_order_request_pending_notice(): void {
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders', 'admin_page_wc-orders' ), true ) ) {
		return;
	}

	$count = count( ewpa_order_request_list_for( get_current_user_id() ) );
	if ( 0 === $count ) {
		return;
	}
	?>
	<div class="notice notice-warning">
		<p>
			<strong><?php esc_html_e( 'Enable Abilities for MCP:', 'enable-abilities-for-mcp' ); ?></strong>
			<?php
			printf(
				/* translators: %d: number of pending requests */
				esc_html( _n( '%d order request is waiting for review.', '%d order requests are waiting for review.', $count, 'enable-abilities-for-mcp' ) ),
				(int) $count
			);
			?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=ewpa-order-requests' ) ); ?>"><?php esc_html_e( 'Review requests', 'enable-abilities-for-mcp' ); ?></a>
		</p>
	</div>
	<?php
}

/**
 * Handles the approve/reject form.
 *
 * @return void
 */
function ewpa_order_request_handle_post(): void {
	if ( ! current_user_can( 'edit_shop_orders' ) ) {
		wp_die( esc_html__( 'You are not allowed to review order requests.', 'enable-abilities-for-mcp' ), 403 );
	}

	$id = isset( $_POST['ewpa_request'] ) ? sanitize_key( wp_unslash( $_POST['ewpa_request'] ) ) : '';
	check_admin_referer( 'ewpa_order_request_' . $id );

	$decision = isset( $_POST['ewpa_decision'] ) && 'approve' === $_POST['ewpa_decision'] ? 'approve' : 'reject';
	$outcome  = ewpa_order_request_decide( $id, $decision, get_current_user_id() );
	$messages = array(
		'updated'  => __( 'The order status was changed.', 'enable-abilities-for-mcp' ),
		'rejected' => __( 'The request was rejected. Nothing was changed.', 'enable-abilities-for-mcp' ),
	);

	set_transient(
		'ewpa_order_notice_' . get_current_user_id(),
		array(
			'type'    => is_wp_error( $outcome ) ? 'error' : 'success',
			'message' => is_wp_error( $outcome ) ? $outcome->get_error_message() : $messages[ $outcome['status'] ],
		),
		60
	);
	wp_safe_redirect( admin_url( 'admin.php?page=ewpa-order-requests' ) );
	exit;
}

/**
 * Renders the review screen.
 *
 * @return void
 */
function ewpa_order_request_render_page(): void {
	if ( ! function_exists( 'wc_get_order' ) || ! current_user_can( 'edit_shop_orders' ) ) {
		return;
	}

	$notice_key = 'ewpa_order_notice_' . get_current_user_id();
	$notice     = get_transient( $notice_key );
	$requests   = ewpa_order_request_list_for( get_current_user_id() );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'MCP Order Requests', 'enable-abilities-for-mcp' ); ?></h1>
		<?php
		if ( is_array( $notice ) ) {
			delete_transient( $notice_key );
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( 'error' === $notice['type'] ? 'error' : 'success' ),
				esc_html( (string) $notice['message'] )
			);
		}
		?>
		<p><?php esc_html_e( 'An MCP client asked for these status changes. Customer text can contain instructions meant to trick AI agents, so check the order before you approve. A status change can send emails, update stock, trigger payment actions or give access to downloads. Text is shown as source code.', 'enable-abilities-for-mcp' ); ?></p>
		<?php
		if ( empty( $requests ) ) {
			echo '<p>' . esc_html__( 'There are no requests to review.', 'enable-abilities-for-mcp' ) . '</p>';
		}
		foreach ( $requests as $id => $request ) {
			ewpa_order_request_render_card( (string) $id, $request );
		}
		?>
	</div>
	<?php
}

/**
 * Renders one request. The caller has checked that the user can edit the order.
 *
 * @param string $id      Request ID.
 * @param array  $request Request record.
 * @return void
 */
function ewpa_order_request_render_card( string $id, array $request ): void {
	$order     = ewpa_order_request_get_order( (int) $request['order_id'] );
	$check     = ewpa_order_request_check( $request );
	$requester = get_userdata( (int) $request['user_id'] );
	$details   = $order ? ewpa_order_request_details( $order ) : array();
	$labels    = array(
		'order_number'         => __( 'Order number', 'enable-abilities-for-mcp' ),
		'date_created'         => __( 'Created', 'enable-abilities-for-mcp' ),
		'date_paid'            => __( 'Paid', 'enable-abilities-for-mcp' ),
		'total'                => __( 'Total', 'enable-abilities-for-mcp' ),
		'total_refunded'       => __( 'Refunded', 'enable-abilities-for-mcp' ),
		'currency'             => __( 'Currency', 'enable-abilities-for-mcp' ),
		'payment_method'       => __( 'Payment method ID', 'enable-abilities-for-mcp' ),
		'payment_method_title' => __( 'Payment method', 'enable-abilities-for-mcp' ),
		'customer_id'          => __( 'Customer ID', 'enable-abilities-for-mcp' ),
		'billing_first_name'   => __( 'First name', 'enable-abilities-for-mcp' ),
		'billing_last_name'    => __( 'Last name', 'enable-abilities-for-mcp' ),
		'billing_email'        => __( 'Email', 'enable-abilities-for-mcp' ),
		'customer_note'        => __( 'Customer note', 'enable-abilities-for-mcp' ),
	);
	?>
	<div class="card" style="max-width: 900px;">
		<h2>
			<?php
			/* translators: %d: order ID */
			printf( esc_html__( 'Change the status of order #%d', 'enable-abilities-for-mcp' ), (int) $request['order_id'] );
			?>
		</h2>
		<p>
			<?php
			printf(
				/* translators: 1: user name, 2: expiry date */
				esc_html__( 'Requested by %1$s. Expires %2$s.', 'enable-abilities-for-mcp' ),
				esc_html( $requester ? $requester->display_name : '#' . (int) $request['user_id'] ),
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $request['expires'] ) )
			);
			?>
		</p>
		<table class="widefat striped">
			<tbody>
				<?php if ( $order ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Current status', 'enable-abilities-for-mcp' ); ?></th>
						<td><?php ewpa_comment_request_render_source( ewpa_order_request_status_label( $details['status'] ) ); ?></td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Requested status', 'enable-abilities-for-mcp' ); ?></th>
					<td><?php ewpa_comment_request_render_source( ewpa_order_request_status_label( (string) $request['status'] ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Note to add to the order', 'enable-abilities-for-mcp' ); ?></th>
					<td><?php ewpa_comment_request_render_source( (string) $request['note'] ); ?></td>
				</tr>
				<?php if ( $order ) : ?>
					<?php foreach ( $labels as $field => $label ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $label ); ?></th>
							<td><?php ewpa_comment_request_render_source( $details[ $field ] ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php if ( ! empty( $details['items'] ) ) : ?>
			<table class="widefat striped" style="margin-top: 12px;">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Item type', 'enable-abilities-for-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Item', 'enable-abilities-for-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Quantity', 'enable-abilities-for-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Total or discount', 'enable-abilities-for-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Product ID', 'enable-abilities-for-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Variation ID', 'enable-abilities-for-mcp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $details['items'] as $item ) : ?>
						<tr>
							<?php foreach ( $item as $value ) : ?>
								<td><?php ewpa_comment_request_render_source( $value ); ?></td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php if ( is_wp_error( $check ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $check->get_error_message() ); ?></p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin: 12px 0;">
			<input type="hidden" name="action" value="ewpa_order_request" />
			<input type="hidden" name="ewpa_request" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'ewpa_order_request_' . $id ); ?>
			<?php if ( ! is_wp_error( $check ) ) : ?>
				<button type="submit" name="ewpa_decision" value="approve" class="button button-primary"><?php esc_html_e( 'Approve', 'enable-abilities-for-mcp' ); ?></button>
			<?php endif; ?>
			<button type="submit" name="ewpa_decision" value="reject" class="button"><?php esc_html_e( 'Reject', 'enable-abilities-for-mcp' ); ?></button>
		</form>
	</div>
	<?php
}

/**
 * Returns the name of a status followed by its slug.
 *
 * @param string $status Status without the "wc-" prefix.
 * @return string
 */
function ewpa_order_request_status_label( string $status ): string {
	return wc_get_order_status_name( $status ) . ' (' . $status . ')';
}
