<?php
/**
 * Guards shared by the generic abilities.
 *
 * The generic abilities reach any post by ID, so each rule that protects one
 * kind of content lives here once and every ability that can reach that content
 * calls it.
 *
 * @package EnableAbilitiesForMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns the post a revision belongs to, or the post itself.
 *
 * A revision holds the text of its parent but not its type or password, and
 * update_post_meta() on a revision writes to the parent, so every rule below
 * looks at the parent.
 *
 * @param object|null $post Post object.
 * @return object|null
 */
function ewpa_resolve_revision( $post ) {
	if ( is_object( $post ) && 'revision' === $post->post_type ) {
		$parent = get_post( (int) $post->post_parent );

		return $parent ? $parent : $post;
	}

	return $post;
}

/*
 * ==========================================================================
 * DELETION
 * ==========================================================================
 */

/**
 * Moves a post to the trash, or refuses. It never deletes permanently.
 *
 * Everything is checked before wp_trash_post(), which deletes permanently when
 * the trash is disabled. Afterwards only the stored status counts: a filter can
 * stop the trashing and still make that function return a post.
 *
 * @param object $post         Post object. The caller checks delete_post.
 * @param mixed  $force_delete The force_delete input.
 * @return true|WP_Error
 */
function ewpa_trash_post( $post, $force_delete = false ) {
	// JSON clients may send "true" or "1", so anything but an explicit false is refused.
	$force_delete = is_string( $force_delete ) ? strtolower( trim( $force_delete ) ) : $force_delete;
	if ( ! in_array( $force_delete, array( null, false, 0, '', '0', 'false' ), true ) ) {
		return new WP_Error( 'force_delete_not_allowed', __( 'force_delete is not allowed: this ability only moves items to the trash. Delete items permanently in wp-admin.', 'enable-abilities-for-mcp' ) );
	}

	$check = ewpa_check_generic_write( (string) $post->post_type, 'remove' );
	if ( is_wp_error( $check ) ) {
		return $check;
	}

	if ( 'nav_menu_item' === $post->post_type ) {
		return new WP_Error( 'trash_not_supported', __( 'Menu items have no trash, so this ability cannot delete them. Use ewpa/remove-menu-item.', 'enable-abilities-for-mcp' ) );
	}
	if ( ! ewpa_post_supports_trash( $post ) ) {
		return new WP_Error(
			'trash_not_supported',
			sprintf(
				/* translators: %s: post type slug */
				__( 'Items of type "%s" cannot be moved to the trash, so this ability cannot delete them. Delete them in wp-admin.', 'enable-abilities-for-mcp' ),
				$post->post_type
			)
		);
	}

	if ( 'trash' === $post->post_status ) {
		return new WP_Error( 'already_trashed', __( 'This item is already in the trash. Delete it permanently in wp-admin.', 'enable-abilities-for-mcp' ) );
	}

	// Same test as the REST API. With a negative value the next cron run would empty the trash.
	if ( ! defined( 'EMPTY_TRASH_DAYS' ) || EMPTY_TRASH_DAYS <= 0 ) {
		return new WP_Error( 'trash_disabled', __( 'The trash is disabled on this site, so nothing was deleted. Delete the item in wp-admin.', 'enable-abilities-for-mcp' ) );
	}
	if ( 'attachment' === $post->post_type && ( ! defined( 'MEDIA_TRASH' ) || ! MEDIA_TRASH ) ) {
		return new WP_Error( 'trash_disabled', __( 'The media trash is disabled on this site, so nothing was deleted. Delete the file in wp-admin.', 'enable-abilities-for-mcp' ) );
	}

	wp_trash_post( $post->ID );

	// Read the status again from the database, not from a cached copy.
	clean_post_cache( $post->ID );
	$trashed = get_post( $post->ID );
	if ( ! $trashed || 'trash' !== $trashed->post_status ) {
		return new WP_Error(
			'delete_failed',
			$trashed
				? __( 'The item could not be moved to the trash.', 'enable-abilities-for-mcp' )
				: __( 'The item is no longer on the site and is not in the trash: another plugin may have deleted it.', 'enable-abilities-for-mcp' )
		);
	}

	return true;
}

/**
 * Tells whether the trash works for a post's type.
 *
 * Built-in types are listed one by one because the rest (revisions, fonts,
 * custom CSS and others) have no trash to restore an item from. Custom types use
 * the standard one. Orders are refused: without HPOS, trashing one changes its
 * status without the human confirmation, and with HPOS it would only trash the
 * post and not the order.
 *
 * @param object $post Post object.
 * @return bool
 */
function ewpa_post_supports_trash( $post ): bool {
	$type = get_post_type_object( $post->post_type );
	if ( ! $type || ewpa_is_order_post_type( $post->post_type ) ) {
		return false;
	}
	if ( ! empty( $type->_builtin ) ) {
		return in_array( $post->post_type, array( 'post', 'page', 'attachment', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part' ), true );
	}

	return true;
}

/**
 * Tells whether a post type stores WooCommerce orders, refunds or similar.
 *
 * @param string $post_type Post type slug.
 * @return bool
 */
function ewpa_is_order_post_type( string $post_type ): bool {
	return in_array( $post_type, array( 'shop_order', 'shop_order_refund', 'shop_order_placehold' ), true )
		|| ( function_exists( 'wc_get_order_types' ) && in_array( $post_type, wc_get_order_types(), true ) );
}

/*
 * ==========================================================================
 * LEARNDASH ESSAYS
 * ==========================================================================
 */

/**
 * Tells whether the current user is a LearnDash administrator.
 *
 * @return bool False when LearnDash cannot confirm it.
 */
function ewpa_is_learndash_admin(): bool {
	$user_id = get_current_user_id();

	return $user_id && function_exists( 'learndash_is_admin_user' ) && learndash_is_admin_user( $user_id );
}

/**
 * Tells whether a post is a LearnDash essay the current user must not read.
 *
 * Mirrors learndash_essay_permissions(), which only guards the essay page:
 * read_post alone lets any logged-in user read a published or graded essay. Its
 * author, a LearnDash administrator, and a group leader LearnDash allows to see
 * that author and course may read it. A missing LearnDash function denies.
 *
 * @param object|null $post Post object; a revision counts as its parent.
 * @return bool
 */
function ewpa_is_essay_hidden( $post ): bool {
	$post = ewpa_resolve_revision( $post );
	if ( ! is_object( $post ) || 'sfwd-essays' !== $post->post_type ) {
		return false;
	}

	$user_id   = get_current_user_id();
	$author_id = (int) $post->post_author;
	if ( ! $user_id ) {
		return true;
	}
	if ( $user_id === $author_id || ewpa_is_learndash_admin() ) {
		return false;
	}

	return ! function_exists( 'learndash_is_group_leader_user' )
		|| ! function_exists( 'learndash_check_group_leader_course_user_intersect' )
		|| ! learndash_is_group_leader_user( $user_id )
		|| ! learndash_check_group_leader_course_user_intersect( $user_id, $author_id, absint( get_post_meta( $post->ID, 'course_id', true ) ) );
}

/**
 * Refuses a LearnDash essay the current user must not read.
 *
 * @param object|null $post Post object.
 * @return true|WP_Error
 */
function ewpa_check_essay_access( $post ) {
	if ( ! ewpa_is_essay_hidden( $post ) ) {
		return true;
	}

	return new WP_Error( 'forbidden', __( 'Only its author, a LearnDash administrator or the group leader of its author and course can read this essay.', 'enable-abilities-for-mcp' ) );
}

/**
 * Permission check for an ability that reads a post but asks for edit_post.
 *
 * LearnDash lets group leaders edit every essay, so edit_post does not show
 * that they may read it. With read_post, ewpa_check_post_permission() already
 * checks this.
 *
 * @param mixed $input The ability input, with post_id.
 * @return true|WP_Error
 */
function ewpa_check_post_editor_read( $input ) {
	$check = ewpa_check_post_permission( $input, 'edit_post' );

	return true === $check ? ewpa_check_essay_access( get_post( absint( $input['post_id'] ) ) ) : $check;
}

/**
 * Returns the posts of a listing that the current user may read.
 *
 * Hidden essays are left out before the limit is applied. Otherwise each one
 * would take a place in the list, which shows that it matches the search.
 *
 * @param array $args Arguments for get_posts(), with post_type and numberposts.
 * @return array Post objects.
 */
function ewpa_get_readable_posts( array $args ): array {
	if ( 'sfwd-essays' !== $args['post_type'] || ewpa_is_learndash_admin() ) {
		return ewpa_filter_readable_posts( get_posts( $args ) );
	}

	$user_id = get_current_user_id();
	if ( ! $user_id ) {
		return array();
	}

	if ( ! function_exists( 'learndash_is_group_leader_user' ) || ! learndash_is_group_leader_user( $user_id ) ) {
		$args['author'] = $user_id;

		return ewpa_filter_readable_posts( get_posts( $args ) );
	}

	// LearnDash decides for a group leader essay by essay, so this cannot be part of the query.
	$limit               = (int) $args['numberposts'];
	$limit               = 0 === $limit ? (int) get_option( 'posts_per_page', 10 ) : $limit;
	$args['numberposts'] = -1;
	$posts               = ewpa_filter_readable_posts( get_posts( $args ) );

	return $limit > 0 ? array_slice( $posts, 0, $limit ) : $posts;
}

/**
 * Returns how many published posts of a type the current user may know about.
 *
 * @param string $post_type Post type slug.
 * @param object $counts    Result of wp_count_posts().
 * @return int
 */
function ewpa_visible_published_count( string $post_type, $counts ): int {
	if ( 'sfwd-essays' !== $post_type || ewpa_is_learndash_admin() ) {
		return (int) ( $counts->publish ?? 0 );
	}

	return count(
		ewpa_get_readable_posts(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'numberposts' => -1,
			)
		)
	);
}

/*
 * ==========================================================================
 * ABILITIES THAT ARE TURNED OFF
 * ==========================================================================
 */

/**
 * Refuses a generic change while the ability dedicated to it is off.
 *
 * @param string $ability Dedicated ability.
 * @return true|WP_Error
 */
function ewpa_require_dedicated_ability( string $ability ) {
	if ( ewpa_is_ability_enabled( $ability ) ) {
		return true;
	}

	return new WP_Error(
		'ability_disabled',
		sprintf(
			/* translators: %s: ability name */
			__( 'This change needs the ability "%s", which is turned off in the plugin settings. A generic ability cannot make it instead.', 'enable-abilities-for-mcp' ),
			$ability
		)
	);
}

/**
 * Checks that a generic ability may change a post type.
 *
 * Block templates and menu items have dedicated abilities, and turning one off
 * must also close the generic way to make the same change. Elementor Pro custom
 * code can run JavaScript on every page and has no dedicated ability, so it is
 * always refused. The types in ewpa_dedicated_data_map() follow the same rule.
 *
 * @param string $post_type Post type slug.
 * @param string $operation create, update or remove.
 * @return true|WP_Error
 */
function ewpa_check_generic_write( string $post_type, string $operation ) {
	if ( 'elementor_snippet' === $post_type ) {
		return new WP_Error( 'blocked_type', __( 'Elementor custom code can run on every page of the site, so abilities cannot change it. Edit it in wp-admin.', 'enable-abilities-for-mcp' ) );
	}
	if ( 'wp_template' === $post_type || 'wp_template_part' === $post_type ) {
		return ewpa_require_dedicated_ability( 'ewpa/fse-update-template' );
	}
	if ( 'nav_menu_item' === $post_type ) {
		$abilities = array(
			'create' => 'ewpa/add-menu-item',
			'update' => 'ewpa/update-menu-item',
			'remove' => 'ewpa/remove-menu-item',
		);

		return ewpa_require_dedicated_ability( $abilities[ $operation ] );
	}

	return ewpa_check_dedicated_post_type( $post_type, $operation );
}

/**
 * Checks that a generic ability may update a post.
 *
 * LearnDash lets group leaders edit every essay, and the course of an essay
 * decides who may read it. Users who cannot read an essay cannot write to it
 * either, or they could move it to one of their courses and then read it.
 *
 * @param object $post   Post object; a revision counts as its parent.
 * @param string $status Requested status, empty to keep the current one.
 * @return true|WP_Error
 */
function ewpa_check_generic_update( $post, string $status = '' ) {
	$check = ewpa_check_essay_access( $post );
	if ( true !== $check ) {
		return $check;
	}

	$target = ewpa_resolve_revision( $post );
	$check  = ewpa_check_generic_write( (string) $target->post_type, 'update' );

	// Menus show published items only, so any other status takes the item off the site.
	if ( true === $check && 'nav_menu_item' === $target->post_type && ! in_array( $status, array( '', 'publish', $post->post_status ), true ) ) {
		$check = ewpa_check_generic_write( 'nav_menu_item', 'remove' );
	}

	// Some status changes belong to a dedicated ability, such as unenrolling a Tutor LMS student.
	if ( true === $check && ! in_array( $status, array( '', $post->post_status ), true ) ) {
		$check = ewpa_check_dedicated_post_type( (string) $target->post_type, 'status' );
	}

	// A variation's status sets the parent's price range, which WooCommerce syncs only when it saves the variation.
	if ( true === $check && 'product_variation' === $target->post_type && ! in_array( $status, array( '', $post->post_status ), true ) ) {
		$check = new WP_Error( 'wc_product_data', __( 'The status of a product variation decides the price range of its product, which WooCommerce keeps in sync only when it saves the variation itself. Use the ewpa/wc-update-product ability to change it.', 'enable-abilities-for-mcp' ) );
	}

	// Without HPOS the post status is the order status, which only changes with human confirmation.
	if ( true === $check && ewpa_is_order_post_type( $target->post_type ) && ! in_array( $status, array( '', $post->post_status ), true ) ) {
		$check = new WP_Error( 'order_status_not_allowed', __( 'This ability cannot change the status of an order. Use ewpa/wc-update-order-status, which asks a person to confirm the change, or edit the order in wp-admin.', 'enable-abilities-for-mcp' ) );
	}

	return $check;
}

/**
 * Refuses the taxonomies that translation plugins use for languages and links.
 *
 * Polylang and Linguator keep each translation group in a term, so assigning
 * one links the post to other posts, and saving it can then copy meta between
 * them, such as the course_id that decides who may read a LearnDash essay. The
 * multilanguage abilities manage these links with their own checks.
 *
 * @param string $taxonomy Taxonomy slug as given.
 * @return true|WP_Error
 */
function ewpa_check_language_taxonomy( string $taxonomy ) {
	if ( ! in_array( sanitize_key( $taxonomy ), ewpa_multilanguage_language_taxonomies(), true ) ) {
		return true;
	}

	return new WP_Error(
		'language_taxonomy',
		sprintf(
			/* translators: %s: taxonomy slug */
			__( 'The "%s" taxonomy belongs to the translation plugin. Use the multilanguage abilities to set languages and link translations.', 'enable-abilities-for-mcp' ),
			sanitize_key( $taxonomy )
		)
	);
}

/**
 * Returns every spelling under which the database would find a meta key.
 *
 * The meta functions match keys in SQL, where the collation treats some
 * different characters as equal and ignores others. Writing such a spelling
 * changes the stored key, so a check must look at that key too.
 *
 * @param int    $post_id Post that receives the meta; for a revision, its parent does.
 * @param string $key     Meta key.
 * @return string[] The key first, then the stored keys that match it.
 */
function ewpa_meta_key_spellings( int $post_id, string $key ): array {
	// Within printable ASCII only the case can differ; the checks that need it ignore it.
	if ( ! preg_match( '/[^\x20-\x7E]/', $key ) ) {
		return array( $key );
	}

	global $wpdb;

	$post   = ewpa_resolve_revision( get_post( $post_id ) );
	$stored = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the database knows which keys its collation treats as equal, and the stored keys must be current.
		$wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $post ? (int) $post->ID : $post_id, $key )
	);

	return array_merge( array( $key ), array_map( 'strval', (array) $stored ) );
}

/**
 * Checks that a generic ability may write one meta key.
 *
 * Elementor keeps the whole page in its meta, not in the post content.
 * ewpa/elementor-update-element can change any setting of an element, dynamic
 * tags included, so it covers what ewpa/elementor-bind-dynamic-field does and
 * is the one that decides. The code of Elementor Pro custom code is always
 * refused. Keys in ewpa_dedicated_data_map() need their dedicated ability.
 *
 * @param int      $post_id   Post that receives the meta.
 * @param string[] $spellings Result of ewpa_meta_key_spellings().
 * @return true|WP_Error
 */
function ewpa_check_generic_meta( int $post_id, array $spellings ) {
	$post = get_post( $post_id );
	if ( $post ) {
		$check = ewpa_check_generic_update( $post );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$post = ewpa_resolve_revision( $post );
	}

	foreach ( array_map( 'strtolower', $spellings ) as $key ) {
		$check = true;

		if ( '_elementor_code' === $key ) {
			$check = new WP_Error( 'blocked_key', __( 'The meta key "_elementor_code" holds Elementor custom code, so abilities cannot write it.', 'enable-abilities-for-mcp' ) );
		} elseif ( 0 === strpos( $key, '_elementor_' ) ) {
			$check = ewpa_require_dedicated_ability( 'ewpa/elementor-update-element' );
		} elseif ( $post && 'nav_menu_item' === $post->post_type && in_array( $key, array( '_menu_item_type', '_menu_item_object', '_menu_item_object_id' ), true ) ) {
			// update-menu-item cannot change what an item points to. Pointing it at nothing takes it off the site.
			$check = ewpa_check_generic_write( 'nav_menu_item', 'remove' );
		}
		if ( true === $check ) {
			// Schemas are refused whatever update-rankmath says, so they keep their own code.
			$check = ewpa_check_rank_math_schema_key( $key );
		}
		if ( true === $check ) {
			$check = ewpa_check_dedicated_meta_key( $key );
		}

		if ( is_wp_error( $check ) ) {
			return $check;
		}
	}

	return true;
}

/*
 * ==========================================================================
 * JETENGINE SQL QUERIES
 * ==========================================================================
 */

/**
 * Refuses a change to a JetEngine query that is, or would become, an SQL query.
 *
 * JetEngine 3.8.2 checks a copy of the SQL without its comments but keeps the
 * original, so its filter cannot be relied on. Types are compared by their
 * letters and digits only. A stored type that cannot be read is refused too,
 * because the query could be an SQL one; JetEngine also looks up other kinds of
 * items by the same ID, and those have no query type.
 *
 * @param mixed  $stored_type    Stored query type.
 * @param string $resulting_type Query type after the change.
 * @return true|WP_Error
 */
function ewpa_check_je_query_type( $stored_type, string $resulting_type ) {
	$normalize = static function ( $type ): string {
		return is_string( $type ) ? (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $type ) ) : '';
	};

	$stored    = $normalize( $stored_type );
	$resulting = $normalize( $resulting_type );

	if ( 'sql' === $stored || 'sql' === $resulting ) {
		return new WP_Error( 'sql_query_not_allowed', __( 'SQL queries cannot be changed with this ability, and other queries cannot be turned into SQL ones. Edit them in JetEngine.', 'enable-abilities-for-mcp' ) );
	}
	if ( '' === $stored || '' === $resulting ) {
		return new WP_Error( 'invalid_type', __( 'Could not determine the current type of this query, so it was not changed. Edit it in JetEngine.', 'enable-abilities-for-mcp' ) );
	}

	return true;
}

/*
 * ==========================================================================
 * DATA OWNED BY DEDICATED ABILITIES
 * ==========================================================================
 */

/**
 * Returns the post types and meta keys that belong to a dedicated ability.
 *
 * A generic ability writes them only while that ability is on, because the
 * dedicated one keeps the plugin's own data in sync or checks more than the
 * generic one does. Post types are matched exactly and meta key prefixes
 * without case, both in lowercase here.
 *
 * - post_types: type => operation => ability. Operations are create, update,
 *   status (an update that changes the status) and remove (trash).
 *   The meta of an event goes through update, so its _Event* keys need
 *   ewpa/tec-update-event too.
 * - meta_prefixes: prefix => ability, and optionally a capability the user
 *   needs as well.
 *
 * @return array{post_types: array, meta_prefixes: array}
 */
function ewpa_dedicated_data_map(): array {
	$map = array(
		'post_types'    => array(
			'tribe_events'   => array(
				'create' => 'ewpa/tec-create-event',
				'update' => 'ewpa/tec-update-event',
			),
			'tutor_enrolled' => array(
				'status' => 'ewpa/tutor-unenroll-user',
				'remove' => 'ewpa/tutor-unenroll-user',
			),
		),
		'meta_prefixes' => array(
			'rank_math_'                => array( 'ability' => 'ewpa/update-rankmath' ),
			'_seopress_'                => array( 'ability' => 'ewpa/update-seopress' ),
			'_yoast_wpseo_'             => array( 'ability' => 'ewpa/yoast-update-seo' ),
			'learndash_group_enrolled_' => array(
				'ability'    => 'ewpa/ld-enroll-user',
				'capability' => 'manage_options',
			),
		),
	);

	/**
	 * Filters the data that generic abilities write only while its dedicated ability is on.
	 *
	 * @param array $map See ewpa_dedicated_data_map().
	 */
	$map = apply_filters( 'ewpa_dedicated_data_map', $map );

	return array(
		'post_types'    => is_array( $map['post_types'] ?? null ) ? array_change_key_case( $map['post_types'] ) : array(),
		'meta_prefixes' => is_array( $map['meta_prefixes'] ?? null ) ? array_change_key_case( $map['meta_prefixes'] ) : array(),
	);
}

/**
 * Refuses a generic change to a post type while its dedicated ability is off.
 *
 * @param string $post_type Post type slug.
 * @param string $operation create, update, status or remove.
 * @return true|WP_Error
 */
function ewpa_check_dedicated_post_type( string $post_type, string $operation ) {
	$abilities = ewpa_dedicated_data_map()['post_types'][ strtolower( $post_type ) ] ?? array();
	$ability   = is_array( $abilities ) ? ( $abilities[ $operation ] ?? '' ) : '';

	return is_string( $ability ) && '' !== $ability ? ewpa_require_dedicated_ability( $ability ) : true;
}

/**
 * Refuses a generic write of a meta key that belongs to a dedicated ability.
 *
 * @param string $key Meta key, in any case.
 * @return true|WP_Error
 */
function ewpa_check_dedicated_meta_key( string $key ) {
	$key = strtolower( $key );

	foreach ( ewpa_dedicated_data_map()['meta_prefixes'] as $prefix => $owner ) {
		$prefix = (string) $prefix;
		if ( '' === $prefix || 0 !== strpos( $key, $prefix ) ) {
			continue;
		}

		$owner = is_array( $owner ) ? $owner : array( 'ability' => (string) $owner );
		if ( ! empty( $owner['ability'] ) ) {
			$check = ewpa_require_dedicated_ability( (string) $owner['ability'] );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}
		if ( ! empty( $owner['capability'] ) && ! current_user_can( (string) $owner['capability'] ) ) {
			return new WP_Error(
				'forbidden',
				sprintf(
					/* translators: 1: meta key, 2: capability, 3: ability name */
					__( 'Writing the meta key "%1$s" needs the %2$s capability, as the ability "%3$s" does.', 'enable-abilities-for-mcp' ),
					$key,
					(string) $owner['capability'],
					(string) ( $owner['ability'] ?? '' )
				)
			);
		}
	}

	return true;
}

/**
 * Refuses Rank Math schema keys, which hold serialized arrays.
 *
 * @param string $key Meta key, in any case.
 * @return true|WP_Error
 */
function ewpa_check_rank_math_schema_key( string $key ) {
	if ( 0 !== strpos( strtolower( $key ), 'rank_math_schema' ) ) {
		return true;
	}

	return new WP_Error(
		'blocked_key',
		'rank_math_schema_* keys require PHP-serialized arrays. Use ewpa/update-rankmath-schema to write Rank Math schemas safely.'
	);
}

/**
 * Checks the SEO and language fields of create-post and update-post.
 *
 * The meta_title and meta_description fields write the keys of the active SEO plugin,
 * and the language fields of create-post do what ewpa/set-post-language and
 * ewpa/link-post-translation do. Everything is checked before the post is
 * written.
 *
 * With no SEO plugin active, ewpa_get_seo_meta_keys() falls back to the Yoast
 * keys. No plugin reads them then, so they are not Yoast's data and stay open.
 *
 * @param array $input          Ability input.
 * @param bool  $check_language Whether the input can set a language (create-post only).
 * @return true|WP_Error
 */
function ewpa_check_post_dedicated_fields( array $input, bool $check_language = true ) {
	$seo_keys = ewpa_get_seo_meta_keys();
	foreach ( array(
		'meta_title'       => 'title',
		'meta_description' => 'description',
	) as $field => $slot ) {
		if ( empty( $input[ $field ] ) || empty( $seo_keys[ $slot ] ) ) {
			continue;
		}
		if ( 0 === strpos( strtolower( (string) $seo_keys[ $slot ] ), '_yoast_wpseo_' ) && ! defined( 'WPSEO_VERSION' ) ) {
			continue;
		}
		$check = ewpa_check_dedicated_meta_key( (string) $seo_keys[ $slot ] );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
	}

	// Same condition as create-post uses to set the language.
	if ( $check_language && ! empty( $input['language'] ) && ewpa_get_translation_plugin() ) {
		return ewpa_require_dedicated_ability( empty( $input['translation_of'] ) ? 'ewpa/set-post-language' : 'ewpa/link-post-translation' );
	}

	return true;
}

/*
 * ==========================================================================
 * WOOCOMMERCE PRODUCT DATA
 * ==========================================================================
 */

/**
 * Returns the product meta keys that only WooCommerce may write, in lower case.
 *
 * WooCommerce keeps these in sync (the derived _price, the product lookup
 * table, stock and visibility transients) only when a product is saved through
 * WC_Product, so a raw meta write leaves the store inconsistent. The list comes
 * from the internal meta keys of WC_Product_Data_Store_CPT: prices, sale dates,
 * SKU, stock, visibility, and the totals WooCommerce computes itself.
 *
 * @return string[]
 */
function ewpa_wc_product_data_keys(): array {
	return array(
		'_price',
		'_regular_price',
		'_sale_price',
		'_sale_price_dates_from',
		'_sale_price_dates_to',
		'_sku',
		'_stock',
		'_manage_stock',
		'_stock_status',
		'_backorders',
		'_visibility',
		'_featured',
		'total_sales',
		'_wc_average_rating',
		'_wc_rating_count',
		'_wc_review_count',
	);
}

/**
 * Tells whether a post type holds WooCommerce products.
 *
 * @param string $post_type Post type.
 * @return bool
 */
function ewpa_is_wc_product_type( string $post_type ): bool {
	return in_array( $post_type, array( 'product', 'product_variation' ), true );
}

/**
 * Refuses WooCommerce product data in the generic meta writers.
 *
 * Keys are compared without case, as the database does.
 *
 * @param int      $post_id   Post that receives the meta.
 * @param string[] $spellings Result of ewpa_meta_key_spellings().
 * @return true|WP_Error
 */
function ewpa_check_wc_product_meta( int $post_id, array $spellings ) {
	$post = ewpa_resolve_revision( get_post( $post_id ) );
	if ( ! $post || ! ewpa_is_wc_product_type( (string) $post->post_type ) ) {
		return true;
	}

	foreach ( $spellings as $spelling ) {
		if ( in_array( rtrim( strtolower( $spelling ), ' ' ), ewpa_wc_product_data_keys(), true ) ) {
			return new WP_Error(
				'wc_product_data',
				sprintf(
					/* translators: %s: meta key */
					__( 'The meta key "%s" is WooCommerce product data, which WooCommerce keeps in sync only when it saves the product itself. Use the ewpa/wc-update-product ability for prices, sale dates, SKU, stock and status; change other product settings in WooCommerce.', 'enable-abilities-for-mcp' ),
					$spelling
				)
			);
		}
	}

	return true;
}

/**
 * Tells whether a duplicate must leave out one meta key of its source.
 *
 * As in WooCommerce's own duplicate, a copy of a product does not share its
 * unique identifiers and starts without sales or ratings.
 *
 * @param string $post_type Post type of the source.
 * @param string $key       Meta key.
 * @return bool
 */
function ewpa_wc_duplicate_skips_key( string $post_type, string $key ): bool {
	return ewpa_is_wc_product_type( $post_type )
		&& in_array( strtolower( $key ), array( '_sku', '_global_unique_id', 'total_sales', '_wc_average_rating', '_wc_rating_count', '_wc_review_count' ), true );
}

/**
 * Adds a duplicated product to WooCommerce's product lookup table.
 *
 * The duplicate is written as a post with raw meta, which WooCommerce does not
 * index by itself. Without WooCommerce, or before 10.8, nothing happens.
 *
 * @param int $product_id Product ID.
 */
function ewpa_wc_refresh_duplicate( int $product_id ): void {
	if ( ! function_exists( 'wc_get_product' ) ) {
		return;
	}

	$product = wc_get_product( $product_id );
	$store   = $product && is_callable( array( $product, 'get_data_store' ) ) ? $product->get_data_store() : null;
	// WC_Data_Store forwards every method call, so ask it whether the method exists.
	if ( $store && is_callable( array( $store, 'has_callable' ) ) && $store->has_callable( 'refresh_product_lookup_table' ) ) {
		$store->refresh_product_lookup_table( $product_id );
	}
	if ( function_exists( 'wc_delete_product_transients' ) ) {
		wc_delete_product_transients( $product_id );
	}
}
