<?php
/**
 * Human confirmation for comment changes requested through MCP.
 *
 * Comments are written by anonymous visitors and read by AI agents, so their
 * text can carry instructions aimed at the agent (indirect prompt injection).
 * For that reason an MCP client can never publish a reply, approve a comment or
 * edit one directly: the abilities only file a request, and a logged-in
 * moderator has to review and approve it in wp-admin.
 *
 * - The approval form carries a WordPress nonce, which neither an Application
 *   Password, the Bearer token nor an OAuth session can produce.
 * - A request stores the exact change and a hash of the comment it refers to. If
 *   that comment changes before the decision, the request is cancelled.
 * - Each request is its own options row and is consumed with an atomic DELETE,
 *   so it can be applied at most once. The storage helpers are the ones upload
 *   links use (includes/upload-links.php).
 *
 * @package EnableAbilitiesForMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'EWPA_COMMENT_REQUEST_PREFIX' ) ) {
	define( 'EWPA_COMMENT_REQUEST_PREFIX', 'ewpa_comment_request_' );
}
if ( ! defined( 'EWPA_COMMENT_REQUEST_TTL' ) ) {
	define( 'EWPA_COMMENT_REQUEST_TTL', 604800 );
}
if ( ! defined( 'EWPA_COMMENT_REQUEST_MAX' ) ) {
	define( 'EWPA_COMMENT_REQUEST_MAX', 100 );
}

// ─── Requests ────────────────────────────────────────────────────────────────

/**
 * Returns the pending requests, oldest first.
 *
 * @return array<string,array> Request ID => record.
 */
function ewpa_comment_requests(): array {
	$now      = time();
	$requests = array_filter(
		ewpa_upload_link_list( EWPA_COMMENT_REQUEST_PREFIX ),
		static function ( $record ) use ( $now ) {
			return isset( $record['type'], $record['comment_id'], $record['data'], $record['target_hash'] ) && (int) $record['expires'] > $now;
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
 * Hashes the comment a request refers to, as the reviewer will see it.
 *
 * The status only counts for approvals: a later decision such as marking the
 * comment as spam must win, while approving a comment must not cancel a reply
 * or an edit that is waiting for review.
 *
 * @param object $comment Comment.
 * @param string $type    Request type: reply, approve or update.
 * @return string
 */
function ewpa_comment_request_target_hash( $comment, string $type ): string {
	$parts = array(
		(string) $comment->comment_ID,
		(string) $comment->comment_post_ID,
		(string) $comment->comment_author,
		(string) $comment->comment_author_email,
		(string) $comment->comment_author_url,
		(string) $comment->comment_content,
		(string) $comment->user_id,
	);
	if ( 'approve' === $type ) {
		$parts[] = (string) $comment->comment_approved;
	}

	// serialize() is length-prefixed and, unlike JSON, accepts invalid UTF-8.
	return hash( 'sha256', serialize( $parts ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only, never unserialized.
}

/**
 * Files a request, or reuses an identical pending one.
 *
 * @param string $type    Request type: reply, approve or update.
 * @param object $comment Comment being approved, edited or replied to.
 * @param array  $data    Unslashed comment fields to write on approval.
 * @param int    $user_id User who asked for the change.
 * @return array|WP_Error Ability response fields.
 */
function ewpa_comment_request_create( string $type, $comment, array $data, int $user_id ) {
	$now = time();
	foreach ( ewpa_upload_link_list( EWPA_COMMENT_REQUEST_PREFIX ) as $id => $record ) {
		if ( (int) $record['expires'] <= $now ) {
			ewpa_upload_link_take( EWPA_COMMENT_REQUEST_PREFIX . $id );
		}
	}

	$request = array(
		'user_id'     => $user_id,
		'type'        => $type,
		'comment_id'  => (int) $comment->comment_ID,
		'data'        => $data,
		'target_hash' => ewpa_comment_request_target_hash( $comment, $type ),
	);

	$pending = ewpa_comment_requests();
	foreach ( $pending as $record ) {
		if ( array_intersect_key( $record, $request ) === $request ) {
			return ewpa_comment_request_response( $record );
		}
	}

	// Refuse instead of evicting: new requests must not push out the ones waiting for review.
	if ( count( $pending ) >= EWPA_COMMENT_REQUEST_MAX ) {
		return new WP_Error( 'too_many_requests', 'Too many comment requests are waiting for review. Ask a moderator to review them in wp-admin under Comments > MCP Requests.' );
	}

	$request['expires'] = $now + EWPA_COMMENT_REQUEST_TTL;
	if ( ! ewpa_upload_link_write( EWPA_COMMENT_REQUEST_PREFIX . bin2hex( random_bytes( 16 ) ), $request ) ) {
		return new WP_Error( 'request_failed', 'Could not save the request for review.' );
	}

	return ewpa_comment_request_response( $request );
}

/**
 * Works out the values an edit would save, so the reviewer sees exactly those.
 *
 * Runs the same filters as wp_update_comment() on the same merged row, including
 * its KSES rule for authors without unfiltered_html, and keeps only the requested
 * fields whose value really changes.
 *
 * @param int   $comment_id Comment ID.
 * @param array $data       Requested, unslashed comment fields.
 * @return array Fields to change, with their final unslashed values.
 */
function ewpa_comment_request_final_values( int $comment_id, array $data ): array {
	$row = get_comment( $comment_id, ARRAY_A );
	if ( ! $row ) {
		return array();
	}

	$add_kses = ! has_filter( 'pre_comment_content', 'wp_filter_kses' ) && ! user_can( (int) $row['user_id'], 'unfiltered_html' );
	if ( $add_kses ) {
		add_filter( 'pre_comment_content', 'wp_filter_kses' );
	}

	$final = wp_unslash( wp_filter_comment( wp_slash( array_merge( $row, $data ) ) ) );

	if ( $add_kses ) {
		remove_filter( 'pre_comment_content', 'wp_filter_kses' );
	}

	$final['comment_content'] = apply_filters( 'comment_save_pre', $final['comment_content'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, applied as wp_update_comment() does.

	$changes = array();
	foreach ( array_keys( $data ) as $field ) {
		if ( (string) $final[ $field ] !== (string) $row[ $field ] ) {
			$changes[ $field ] = $final[ $field ];
		}
	}

	return $changes;
}

/**
 * Builds the part of the ability response that describes a pending request.
 *
 * @param array $request Request record.
 * @return array
 */
function ewpa_comment_request_response( array $request ): array {
	$url = admin_url( 'edit-comments.php?page=ewpa-comment-requests' );

	return array(
		'status'      => 'pending_confirmation',
		'confirm_url' => $url,
		'expires_at'  => gmdate( 'c', (int) $request['expires'] ),
		'message'     => sprintf( 'Nothing has changed yet. A human moderator must review and approve this request at %s. The request is cancelled if the original comment changes.', $url ),
	);
}

/**
 * Checks that a request can still be applied exactly as it was filed.
 *
 * @param array $request Request record.
 * @return object|WP_Error The comment the request refers to.
 */
function ewpa_comment_request_check( array $request ) {
	$comment = get_comment( (int) $request['comment_id'] );
	if ( ! $comment ) {
		return new WP_Error( 'not_found', __( 'The original comment no longer exists.', 'enable-abilities-for-mcp' ) );
	}

	if ( ! hash_equals( (string) $request['target_hash'], ewpa_comment_request_target_hash( $comment, (string) $request['type'] ) ) ) {
		return new WP_Error( 'comment_changed', __( 'The original comment changed after this request was made, so the request can no longer be approved.', 'enable-abilities-for-mcp' ) );
	}

	if ( ! get_userdata( (int) $request['user_id'] ) || ! user_can( (int) $request['user_id'], 'moderate_comments' ) ) {
		return new WP_Error( 'requester_not_allowed', __( 'The user who made this request can no longer moderate comments.', 'enable-abilities-for-mcp' ) );
	}

	if ( 'update' === $request['type'] && ! empty( $request['data']['user_id'] ) && ! get_userdata( (int) $request['data']['user_id'] ) ) {
		return new WP_Error( 'invalid_user', __( 'The user chosen as the comment author no longer exists.', 'enable-abilities-for-mcp' ) );
	}

	return $comment;
}

/**
 * Applies a moderator's decision on a request.
 *
 * @param string $id          Request ID.
 * @param string $decision    "approve"; any other value rejects the request.
 * @param int    $reviewer_id User deciding.
 * @return array|WP_Error Outcome with "status" and "comment_id" keys.
 */
function ewpa_comment_request_decide( string $id, string $decision, int $reviewer_id ) {
	if ( ! user_can( $reviewer_id, 'moderate_comments' ) ) {
		return new WP_Error( 'forbidden', __( 'You are not allowed to review comment requests.', 'enable-abilities-for-mcp' ) );
	}

	$not_found = new WP_Error( 'request_not_found', __( 'This request does not exist, has expired or was already reviewed.', 'enable-abilities-for-mcp' ) );
	$requests  = ewpa_comment_requests();
	if ( ! isset( $requests[ $id ] ) ) {
		return $not_found;
	}

	$request    = $requests[ $id ];
	$comment_id = (int) $request['comment_id'];
	$approve    = 'approve' === $decision;

	// Same per-comment check as wp-admin. A deleted comment is reported further down.
	if ( $approve && get_comment( $comment_id ) && ! user_can( $reviewer_id, 'edit_comment', $comment_id ) ) {
		return new WP_Error( 'forbidden', __( 'You are not allowed to edit this comment.', 'enable-abilities-for-mcp' ) );
	}

	// Consume the request before writing, so two submissions can never both apply it.
	if ( ! ewpa_upload_link_take( EWPA_COMMENT_REQUEST_PREFIX . $id ) ) {
		return $not_found;
	}

	if ( ! $approve ) {
		return array(
			'status'     => 'rejected',
			'comment_id' => $comment_id,
		);
	}

	$comment = ewpa_comment_request_check( $request );
	if ( is_wp_error( $comment ) ) {
		return $comment;
	}

	return ewpa_comment_request_apply( $request, $comment );
}

/**
 * Writes an approved change. Only ewpa_comment_request_decide() may call this.
 *
 * Core unslashes what wp_insert_comment() and wp_update_comment() receive, so the
 * data is slashed first; otherwise the stored text would lose its backslashes.
 *
 * @param array  $request Approved request.
 * @param object $comment Comment the request refers to.
 * @return array|WP_Error
 */
function ewpa_comment_request_apply( array $request, $comment ) {
	$comment_id = (int) $comment->comment_ID;
	$failed     = new WP_Error( 'write_failed', __( 'WordPress could not save the change. Ask the MCP client to request it again.', 'enable-abilities-for-mcp' ) );

	switch ( $request['type'] ) {
		case 'reply':
			$reply_id = wp_insert_comment(
				wp_slash(
					array_merge(
						$request['data'],
						array(
							'comment_post_ID'  => (int) $comment->comment_post_ID,
							'comment_parent'   => $comment_id,
							'comment_approved' => 1,
						)
					)
				)
			);
			return $reply_id ? array(
				'status'     => 'replied',
				'comment_id' => (int) $reply_id,
			) : $failed;

		case 'approve':
			$result = wp_set_comment_status( $comment_id, 'approve', true );
			break;

		case 'update':
			$result = ewpa_comment_request_save_update( $comment, $request['data'] );
			break;

		default:
			return $failed;
	}

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return $result ? array(
		'status'     => 'approve' === $request['type'] ? 'approved' : 'updated',
		'comment_id' => $comment_id,
	) : $failed;
}

/**
 * Saves an approved edit exactly as it was reviewed.
 *
 * Given any field, wp_update_comment() filters the whole row again, so it could
 * rewrite text the reviewer saw as unchanged. The last wp_update_comment_data
 * callback restores every text field: approved values (already filtered when the
 * request was filed) for the edited ones, stored values for the rest. A WP_Error
 * from another callback still cancels the edit.
 *
 * @param object $comment Comment as reviewed.
 * @param array  $changes Approved fields and their final values.
 * @return int|false|WP_Error Result of wp_update_comment().
 */
function ewpa_comment_request_save_update( $comment, array $changes ) {
	$keep = static function ( $data ) use ( $comment, $changes ) {
		if ( ! is_array( $data ) || (int) ( $data['comment_ID'] ?? 0 ) !== (int) $comment->comment_ID ) {
			return $data;
		}

		foreach ( array( 'comment_author', 'comment_author_email', 'comment_author_url', 'comment_author_IP', 'comment_agent', 'comment_content', 'user_id' ) as $field ) {
			if ( array_key_exists( $field, $changes ) ) {
				$data[ $field ] = $changes[ $field ];
			} elseif ( isset( $comment->$field ) ) {
				$data[ $field ] = $comment->$field;
			}
		}

		return $data;
	};

	add_filter( 'wp_update_comment_data', $keep, PHP_INT_MAX );
	try {
		return wp_update_comment( wp_slash( array_merge( $changes, array( 'comment_ID' => (int) $comment->comment_ID ) ) ), true );
	} finally {
		remove_filter( 'wp_update_comment_data', $keep, PHP_INT_MAX );
	}
}

// ─── Review screen ───────────────────────────────────────────────────────────

add_action( 'admin_menu', 'ewpa_comment_request_menu' );
add_action( 'admin_notices', 'ewpa_comment_request_pending_notice' );
add_action( 'admin_post_ewpa_comment_request', 'ewpa_comment_request_handle_post' );

/**
 * Adds the review screen under Comments, where moderators who are not
 * administrators can reach it.
 *
 * @return void
 */
function ewpa_comment_request_menu(): void {
	add_comments_page(
		__( 'MCP Comment Requests', 'enable-abilities-for-mcp' ),
		__( 'MCP Requests', 'enable-abilities-for-mcp' ),
		'moderate_comments',
		'ewpa-comment-requests',
		'ewpa_comment_request_render_page'
	);
}

/**
 * Tells moderators on the dashboard and the comments list that requests are waiting.
 *
 * @return void
 */
function ewpa_comment_request_pending_notice(): void {
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'edit-comments' ), true ) || ! current_user_can( 'moderate_comments' ) ) {
		return;
	}

	$count = count( ewpa_comment_requests() );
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
				esc_html( _n( '%d comment request is waiting for review.', '%d comment requests are waiting for review.', $count, 'enable-abilities-for-mcp' ) ),
				(int) $count
			);
			?>
			<a href="<?php echo esc_url( admin_url( 'edit-comments.php?page=ewpa-comment-requests' ) ); ?>"><?php esc_html_e( 'Review requests', 'enable-abilities-for-mcp' ); ?></a>
		</p>
	</div>
	<?php
}

/**
 * Handles the approve/reject form.
 *
 * @return void
 */
function ewpa_comment_request_handle_post(): void {
	if ( ! current_user_can( 'moderate_comments' ) ) {
		wp_die( esc_html__( 'You are not allowed to review comment requests.', 'enable-abilities-for-mcp' ), 403 );
	}

	$id = isset( $_POST['ewpa_request'] ) ? sanitize_key( wp_unslash( $_POST['ewpa_request'] ) ) : '';
	check_admin_referer( 'ewpa_comment_request_' . $id );

	$decision = isset( $_POST['ewpa_decision'] ) && 'approve' === $_POST['ewpa_decision'] ? 'approve' : 'reject';
	$outcome  = ewpa_comment_request_decide( $id, $decision, get_current_user_id() );
	$messages = array(
		'replied'  => __( 'The reply was published.', 'enable-abilities-for-mcp' ),
		'approved' => __( 'The comment was approved.', 'enable-abilities-for-mcp' ),
		'updated'  => __( 'The comment was updated.', 'enable-abilities-for-mcp' ),
		'rejected' => __( 'The request was rejected. Nothing was changed.', 'enable-abilities-for-mcp' ),
	);

	set_transient(
		'ewpa_comment_notice_' . get_current_user_id(),
		array(
			'type'    => is_wp_error( $outcome ) ? 'error' : 'success',
			'message' => is_wp_error( $outcome ) ? $outcome->get_error_message() : $messages[ $outcome['status'] ],
		),
		60
	);
	wp_safe_redirect( admin_url( 'edit-comments.php?page=ewpa-comment-requests' ) );
	exit;
}

/**
 * Renders the review screen.
 *
 * @return void
 */
function ewpa_comment_request_render_page(): void {
	if ( ! current_user_can( 'moderate_comments' ) ) {
		return;
	}

	$notice_key = 'ewpa_comment_notice_' . get_current_user_id();
	$notice     = get_transient( $notice_key );
	$requests   = ewpa_comment_requests();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'MCP Comment Requests', 'enable-abilities-for-mcp' ); ?></h1>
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
		<p><?php esc_html_e( 'An MCP client asked for these changes. Visitor comments can contain instructions meant to trick AI agents, so read the full text before you approve. HTML is shown as source code.', 'enable-abilities-for-mcp' ); ?></p>
		<?php
		if ( empty( $requests ) ) {
			echo '<p>' . esc_html__( 'There are no requests to review.', 'enable-abilities-for-mcp' ) . '</p>';
		}
		foreach ( $requests as $id => $request ) {
			ewpa_comment_request_render_card( (string) $id, $request );
		}
		?>
	</div>
	<?php
}

/**
 * Renders one request with its current and proposed values.
 *
 * @param string $id      Request ID.
 * @param array  $request Request record.
 * @return void
 */
function ewpa_comment_request_render_card( string $id, array $request ): void {
	$titles    = array(
		'reply'   => __( 'Publish a reply', 'enable-abilities-for-mcp' ),
		'approve' => __( 'Approve a comment', 'enable-abilities-for-mcp' ),
		'update'  => __( 'Edit a comment', 'enable-abilities-for-mcp' ),
	);
	$labels    = array(
		'comment_author'       => __( 'Author', 'enable-abilities-for-mcp' ),
		'comment_author_email' => __( 'Author email', 'enable-abilities-for-mcp' ),
		'comment_author_url'   => __( 'Author URL', 'enable-abilities-for-mcp' ),
		'user_id'              => __( 'User ID', 'enable-abilities-for-mcp' ),
		'comment_content'      => __( 'Text', 'enable-abilities-for-mcp' ),
	);
	$comment   = get_comment( (int) $request['comment_id'] );
	$check     = ewpa_comment_request_check( $request );
	$requester = get_userdata( (int) $request['user_id'] );
	$can_edit  = $comment && current_user_can( 'edit_comment', (int) $request['comment_id'] );
	?>
	<div class="card" style="max-width: 900px;">
		<h2><?php echo esc_html( $titles[ $request['type'] ] ?? (string) $request['type'] ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: 1: user name, 2: expiry date */
				esc_html__( 'Requested by %1$s. Expires %2$s.', 'enable-abilities-for-mcp' ),
				esc_html( $requester ? $requester->display_name : '#' . (int) $request['user_id'] ),
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $request['expires'] ) )
			);
			if ( $comment ) {
				echo '<br>';
				printf(
					/* translators: 1: comment ID, 2: post title, 3: comment status */
					esc_html__( 'Original comment #%1$d on "%2$s". Status: %3$s.', 'enable-abilities-for-mcp' ),
					(int) $comment->comment_ID,
					esc_html( get_the_title( (int) $comment->comment_post_ID ) ),
					esc_html( ewpa_comment_request_status_label( (string) $comment->comment_approved ) )
				);
			}
			?>
		</p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Field', 'enable-abilities-for-mcp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Original comment', 'enable-abilities-for-mcp' ); ?></th>
					<?php if ( 'approve' !== $request['type'] ) : ?>
						<th scope="col"><?php echo esc_html( 'reply' === $request['type'] ? __( 'Proposed reply', 'enable-abilities-for-mcp' ) : __( 'Proposed change', 'enable-abilities-for-mcp' ) ); ?></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $labels as $field => $label ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $label ); ?></th>
						<td><?php ewpa_comment_request_render_source( $comment ? (string) $comment->$field : '' ); ?></td>
						<?php if ( 'approve' !== $request['type'] ) : ?>
							<td>
								<?php
								if ( array_key_exists( $field, $request['data'] ) ) {
									ewpa_comment_request_render_source( (string) $request['data'][ $field ] );
								} elseif ( 'update' === $request['type'] ) {
									echo '<em>' . esc_html__( 'No change', 'enable-abilities-for-mcp' ) . '</em>';
								}
								?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( is_wp_error( $check ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $check->get_error_message() ); ?></p></div>
		<?php elseif ( ! $can_edit ) : ?>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'You are not allowed to edit this comment.', 'enable-abilities-for-mcp' ); ?></p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin: 12px 0;">
			<input type="hidden" name="action" value="ewpa_comment_request" />
			<input type="hidden" name="ewpa_request" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'ewpa_comment_request_' . $id ); ?>
			<?php if ( $can_edit && ! is_wp_error( $check ) ) : ?>
				<button type="submit" name="ewpa_decision" value="approve" class="button button-primary"><?php esc_html_e( 'Approve', 'enable-abilities-for-mcp' ); ?></button>
			<?php endif; ?>
			<button type="submit" name="ewpa_decision" value="reject" class="button"><?php esc_html_e( 'Reject', 'enable-abilities-for-mcp' ); ?></button>
		</form>
	</div>
	<?php
}

/**
 * Prints a stored value as source code.
 *
 * Uses esc_textarea() because esc_html() does not encode existing entities again:
 * inert text such as &lt;a&gt; would look the same as a live <a> tag.
 *
 * @param string $value Raw value.
 * @return void
 */
function ewpa_comment_request_render_source( string $value ): void {
	echo '<pre style="white-space: pre-wrap; overflow-wrap: anywhere; margin: 0;">' . esc_textarea( $value ) . '</pre>';
}

/**
 * Returns a readable label for a stored comment status.
 *
 * @param string $status Value of comment_approved.
 * @return string
 */
function ewpa_comment_request_status_label( string $status ): string {
	$labels = array(
		'1'     => __( 'Approved', 'enable-abilities-for-mcp' ),
		'0'     => __( 'Pending', 'enable-abilities-for-mcp' ),
		'spam'  => __( 'Spam', 'enable-abilities-for-mcp' ),
		'trash' => __( 'Trash', 'enable-abilities-for-mcp' ),
	);

	return $labels[ $status ] ?? $status;
}
