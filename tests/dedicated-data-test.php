<?php
/**
 * Tests that generic abilities leave the data of dedicated abilities alone.
 *
 * SEO fields of Rank Math, SEOPress and Yoast, The Events Calendar events,
 * LearnDash group enrollments, Tutor LMS enrollments and the language links of
 * create-post can be written by a generic ability only while the dedicated
 * ability is on. Also covers rank_math_schema keys and duplicate-post's meta
 * copy.
 *
 * Reuses the WordPress doubles of ability-guards-test.php.
 *
 * Run with: php tests/dedicated-data-test.php
 *
 * @package EnableAbilitiesForMCP
 */

define( 'EWPA_HARNESS_ONLY', true );
require __DIR__ . '/ability-guards-test.php';

/**
 * Resets the site and adds the content of the plugins these rules protect.
 *
 * 70 is a Tutor LMS enrollment, 80 a LearnDash course. Tutor enrollments are
 * not public, so the site opens them to the CPT abilities with the filter.
 *
 * @param int $user_id User to log in.
 */
function ewpa_dd_reset( int $user_id = 1 ): void {
	ewpa_reset();
	foreach ( array( 'tutor_enrolled' => false, 'sfwd-courses' => true ) as $type => $public ) {
		$object               = clone $GLOBALS['ewpa_types']['book'];
		$object->name         = $type;
		$object->public       = $public;
		$object->show_in_rest = $public;

		$GLOBALS['ewpa_types'][ $type ] = $object;
	}
	$GLOBALS['ewpa_db'][70] = ewpa_row( 70, 'tutor_enrolled', 1, array( 'post_status' => 'completed', 'post_parent' => 80 ) );
	$GLOBALS['ewpa_db'][80] = ewpa_row( 80, 'sfwd-courses', 1 );
	add_post_meta( 10, 'plain', 'kept' );

	$GLOBALS['ewpa_hooks']['ewpa_manageable_private_post_types'] = array(
		static function ( $types ) {
			return array_merge( $types, array( 'tutor_enrolled' ) );
		},
	);
	ewpa_dd_seo_keys( 'rank_math_title', 'rank_math_description' );
	ewpa_login( $user_id );
}

/**
 * Sets the SEO keys that meta_title and meta_description write.
 *
 * @param string $title       Title key.
 * @param string $description Description key.
 */
function ewpa_dd_seo_keys( string $title, string $description ): void {
	$GLOBALS['ewpa_hooks']['ewpa_seo_meta_keys'] = array(
		static function () use ( $title, $description ) {
			return array(
				'title'       => $title,
				'description' => $description,
			);
		},
	);
}

/**
 * Turns abilities off.
 *
 * @param string[] $off Abilities without the prefix.
 */
function ewpa_dd_off( array $off ): void {
	$GLOBALS['ewpa_off'] = array_map(
		static function ( $name ) {
			return 'ewpa/' . $name;
		},
		$off
	);
}

/**
 * Checks that a call is refused and writes nothing.
 *
 * @param string        $label   Label.
 * @param array         $off     Abilities that are off; the message must name the first.
 * @param string        $ability Generic ability.
 * @param array         $input   Input.
 * @param string        $code    Expected code.
 * @param int           $user    User to log in.
 * @param callable|null $setup   Runs after the reset.
 */
function ewpa_dd_refused( string $label, array $off, string $ability, array $input, string $code = 'ability_disabled', int $user = 1, ?callable $setup = null ): void {
	ewpa_dd_reset( $user );
	if ( $setup ) {
		$setup();
	}
	ewpa_dd_off( $off );
	$before = array( $GLOBALS['ewpa_db'], $GLOBALS['ewpa_meta'] );
	$result = ewpa_run( $ability, $input );
	$same   = array( $GLOBALS['ewpa_db'], $GLOBALS['ewpa_meta'] ) === $before;
	$text   = 'ability_disabled' === $code ? ( $GLOBALS['ewpa_off'][0] ?? '' ) : '';
	ewpa_check( $label, $same && ewpa_is_error( $result, $code, $text ) );
}

/**
 * Checks that a call works and, optionally, what it stored.
 *
 * @param string        $label   Label.
 * @param array         $off     Abilities that are off.
 * @param string        $ability Generic ability.
 * @param array         $input   Input.
 * @param callable|null $check   Receives the result.
 * @param int           $user    User to log in.
 * @param callable|null $setup   Runs after the reset.
 */
function ewpa_dd_allowed( string $label, array $off, string $ability, array $input, ?callable $check = null, int $user = 1, ?callable $setup = null ): void {
	ewpa_dd_reset( $user );
	if ( $setup ) {
		$setup();
	}
	ewpa_dd_off( $off );
	$result = ewpa_run( $ability, $input );
	ewpa_check( $label, ! is_wp_error( $result ) && ( ! $check || $check( $result ) ) );
}

/**
 * Returns a check that one meta key of one post holds a value.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key.
 * @param mixed  $value   Expected value.
 * @return callable
 */
function ewpa_dd_meta_is( int $post_id, string $key, $value ): callable {
	return static function () use ( $post_id, $key, $value ) {
		return $value === get_post_meta( $post_id, $key, true );
	};
}

/**
 * Returns the ID of the post the last insert created.
 *
 * @return int
 */
function ewpa_dd_last_id(): int {
	return $GLOBALS['ewpa_next_id'] - 1;
}

/*
 * ==========================================================================
 * SEO FIELDS OF RANK MATH, SEOPRESS AND YOAST
 * ==========================================================================
 */

$ewpa_seo = array(
	'update-rankmath'  => array( 'rank_math_title', 'RANK_MATH_Description', 'rank_math_focus_keyword' ),
	'update-seopress'  => array( '_seopress_titles_title', '_SEOPress_titles_desc' ),
	'yoast-update-seo' => array( '_yoast_wpseo_title', '_Yoast_WPSEO_metadesc' ),
);
foreach ( $ewpa_seo as $ewpa_owner => $ewpa_keys ) {
	foreach ( $ewpa_keys as $ewpa_key ) {
		ewpa_dd_refused( "seo_update_post_meta_{$ewpa_key}_needs_{$ewpa_owner}", array( $ewpa_owner ), 'update-post-meta', array( 'post_id' => 10, 'meta_key' => $ewpa_key, 'meta_value' => 'Evil' ) );
		ewpa_dd_refused( "seo_create_post_meta_{$ewpa_key}_needs_{$ewpa_owner}", array( $ewpa_owner ), 'create-post', array( 'title' => 'T', 'content' => 'C', 'meta' => array( $ewpa_key => 'Evil' ) ) );
		ewpa_dd_refused( "seo_create_cpt_item_meta_{$ewpa_key}_needs_{$ewpa_owner}", array( $ewpa_owner ), 'create-cpt-item', array( 'post_type' => 'book', 'title' => 'T', 'meta' => array( $ewpa_key => 'Evil' ) ) );
		ewpa_dd_refused( "seo_update_cpt_item_meta_{$ewpa_key}_needs_{$ewpa_owner}", array( $ewpa_owner ), 'update-cpt-item', array( 'post_id' => 12, 'title' => 'New', 'meta' => array( $ewpa_key => 'Evil' ) ) );
	}
	// With the dedicated ability on, the generic writers work as before.
	$ewpa_others = array_values( array_diff( array_keys( $ewpa_seo ), array( $ewpa_owner ) ) );
	$ewpa_key    = $ewpa_keys[0];
	ewpa_dd_allowed( "seo_update_post_meta_{$ewpa_key}_works_with_{$ewpa_owner}_on", $ewpa_others, 'update-post-meta', array( 'post_id' => 10, 'meta_key' => $ewpa_key, 'meta_value' => 'Good' ), ewpa_dd_meta_is( 10, $ewpa_key, 'Good' ) );
	ewpa_dd_allowed(
		"seo_create_post_meta_{$ewpa_key}_works_with_{$ewpa_owner}_on",
		$ewpa_others,
		'create-post',
		array( 'title' => 'T', 'content' => 'C', 'meta' => array( $ewpa_key => 'Good' ) ),
		static function ( $result ) use ( $ewpa_key ) {
			return 'Good' === get_post_meta( $result['post_id'], $ewpa_key, true );
		}
	);
	ewpa_dd_allowed( "seo_update_cpt_item_meta_{$ewpa_key}_works_with_{$ewpa_owner}_on", $ewpa_others, 'update-cpt-item', array( 'post_id' => 12, 'meta' => array( $ewpa_key => 'Good' ) ), ewpa_dd_meta_is( 12, $ewpa_key, 'Good' ) );
}

// SEO plugins without a dedicated ability stay open.
$ewpa_all_seo_off = array_keys( $ewpa_seo );
foreach ( array( '_genesis_title', '_aioseo_description', 'plain_seo' ) as $ewpa_key ) {
	ewpa_dd_allowed( "seo_{$ewpa_key}_stays_open", $ewpa_all_seo_off, 'update-post-meta', array( 'post_id' => 10, 'meta_key' => $ewpa_key, 'meta_value' => 'Good' ), ewpa_dd_meta_is( 10, $ewpa_key, 'Good' ) );
}

// With no SEO plugin, meta_title falls back to the Yoast keys, which no plugin owns yet: they stay open.
$ewpa_fallback_keys = static function () {
	ewpa_dd_seo_keys( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' );
};
ewpa_dd_allowed(
	'seo_create_post_meta_title_without_seo_plugin_stays_open',
	$ewpa_all_seo_off,
	'create-post',
	array( 'title' => 'T', 'content' => 'C', 'meta_title' => 'Good' ),
	static function ( $result ) {
		return 'Good' === get_post_meta( $result['post_id'], '_yoast_wpseo_title', true );
	},
	1,
	$ewpa_fallback_keys
);
ewpa_dd_allowed( 'seo_update_post_meta_title_without_seo_plugin_stays_open', $ewpa_all_seo_off, 'update-post', array( 'post_id' => 10, 'meta_title' => 'Good' ), ewpa_dd_meta_is( 10, '_yoast_wpseo_title', 'Good' ), 1, $ewpa_fallback_keys );

// From here on Yoast is active, so its keys belong to yoast-update-seo.
define( 'WPSEO_VERSION', 'test' );

// meta_title and meta_description of create-post and update-post write the key of the active SEO plugin.
foreach ( array(
	'update-rankmath'  => array( 'rank_math_title', 'rank_math_description' ),
	'update-seopress'  => array( '_seopress_titles_title', '_seopress_titles_desc' ),
	'yoast-update-seo' => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ),
) as $ewpa_owner => $ewpa_keys ) {
	$ewpa_with_keys = static function () use ( $ewpa_keys ) {
		ewpa_dd_seo_keys( $ewpa_keys[0], $ewpa_keys[1] );
	};
	foreach ( array( 'meta_title', 'meta_description' ) as $ewpa_field ) {
		ewpa_dd_refused( "seo_create_post_{$ewpa_field}_needs_{$ewpa_owner}", array( $ewpa_owner ), 'create-post', array( 'title' => 'T', 'content' => 'C', $ewpa_field => 'Evil' ), 'ability_disabled', 1, $ewpa_with_keys );
		ewpa_dd_refused( "seo_update_post_{$ewpa_field}_needs_{$ewpa_owner}", array( $ewpa_owner ), 'update-post', array( 'post_id' => 10, 'title' => 'New', $ewpa_field => 'Evil' ), 'ability_disabled', 1, $ewpa_with_keys );
	}
	ewpa_dd_allowed(
		"seo_create_post_meta_title_works_with_{$ewpa_owner}_on",
		array_values( array_diff( $ewpa_all_seo_off, array( $ewpa_owner ) ) ),
		'create-post',
		array( 'title' => 'T', 'content' => 'C', 'meta_title' => 'Good', 'meta_description' => 'Desc' ),
		static function ( $result ) use ( $ewpa_keys ) {
			return 'Good' === get_post_meta( $result['post_id'], $ewpa_keys[0], true ) && 'Desc' === get_post_meta( $result['post_id'], $ewpa_keys[1], true );
		},
		1,
		$ewpa_with_keys
	);
	ewpa_dd_allowed(
		"seo_update_post_meta_title_works_with_{$ewpa_owner}_on",
		array_values( array_diff( $ewpa_all_seo_off, array( $ewpa_owner ) ) ),
		'update-post',
		array( 'post_id' => 10, 'title' => 'New', 'meta_title' => 'Good' ),
		static function () use ( $ewpa_keys ) {
			return 'New' === $GLOBALS['ewpa_db'][10]['post_title'] && 'Good' === get_post_meta( 10, $ewpa_keys[0], true );
		},
		1,
		$ewpa_with_keys
	);
}
ewpa_dd_allowed(
	'seo_meta_title_of_the_seo_framework_stays_open',
	$ewpa_all_seo_off,
	'create-post',
	array( 'title' => 'T', 'content' => 'C', 'meta_title' => 'Good' ),
	static function ( $result ) {
		return 'Good' === get_post_meta( $result['post_id'], '_genesis_title', true );
	},
	1,
	static function () {
		ewpa_dd_seo_keys( '_genesis_title', '_genesis_description' );
	}
);
ewpa_dd_allowed( 'seo_update_post_without_seo_fields_still_works', $ewpa_all_seo_off, 'update-post', array( 'post_id' => 10, 'title' => 'New' ) );

/*
 * ==========================================================================
 * RANK MATH SCHEMAS
 * ==========================================================================
 */

foreach ( array( 'rank_math_schema_Article', 'RANK_MATH_SCHEMA_FAQPage', 'Rank_Math_Schema' ) as $ewpa_key ) {
	ewpa_dd_refused( "schema_create_post_{$ewpa_key}_is_refused", array(), 'create-post', array( 'title' => 'T', 'content' => 'C', 'meta' => array( $ewpa_key => 'x' ) ), 'blocked_key' );
	ewpa_dd_refused( "schema_create_cpt_item_{$ewpa_key}_is_refused", array(), 'create-cpt-item', array( 'post_type' => 'book', 'title' => 'T', 'meta' => array( $ewpa_key => 'x' ) ), 'blocked_key' );
	ewpa_dd_refused( "schema_update_cpt_item_{$ewpa_key}_is_refused", array(), 'update-cpt-item', array( 'post_id' => 12, 'meta' => array( $ewpa_key => 'x' ) ), 'blocked_key' );
	ewpa_dd_refused( "schema_update_post_meta_{$ewpa_key}_is_refused", array(), 'update-post-meta', array( 'post_id' => 10, 'meta_key' => $ewpa_key, 'meta_value' => 'x' ), 'blocked_key' );
}
// The schema refusal keeps its own code even when update-rankmath is off.
ewpa_dd_refused( 'schema_update_post_meta_keeps_blocked_key_with_rankmath_off', array( 'update-rankmath' ), 'update-post-meta', array( 'post_id' => 10, 'meta_key' => 'rank_math_schema_Article', 'meta_value' => 'x' ), 'blocked_key' );
ewpa_dd_refused( 'schema_update_cpt_item_keeps_blocked_key_with_rankmath_off', array( 'update-rankmath' ), 'update-cpt-item', array( 'post_id' => 12, 'meta' => array( 'rank_math_schema_Article' => 'x' ) ), 'blocked_key' );
ewpa_dd_allowed( 'schema_other_rank_math_keys_still_work', array(), 'update-cpt-item', array( 'post_id' => 12, 'meta' => array( 'rank_math_title' => 'Good' ) ), ewpa_dd_meta_is( 12, 'rank_math_title', 'Good' ) );

/*
 * ==========================================================================
 * THE EVENTS CALENDAR
 * ==========================================================================
 */

ewpa_dd_refused( 'tec_update_post_needs_tec_update_event', array( 'tec-update-event' ), 'update-post', array( 'post_id' => 60, 'title' => 'Evil' ) );
ewpa_dd_refused( 'tec_update_cpt_item_needs_tec_update_event', array( 'tec-update-event' ), 'update-cpt-item', array( 'post_id' => 60, 'title' => 'Evil' ) );
foreach ( array( '_EventStartDate', '_eventenddate', '_EventVenueID' ) as $ewpa_key ) {
	ewpa_dd_refused( "tec_update_post_meta_{$ewpa_key}_needs_tec_update_event", array( 'tec-update-event' ), 'update-post-meta', array( 'post_id' => 60, 'meta_key' => $ewpa_key, 'meta_value' => '2030-01-01 00:00:00' ) );
	ewpa_dd_refused( "tec_update_cpt_item_meta_{$ewpa_key}_needs_tec_update_event", array( 'tec-update-event' ), 'update-cpt-item', array( 'post_id' => 60, 'meta' => array( $ewpa_key => '2030-01-01 00:00:00' ) ) );
}
ewpa_dd_refused( 'tec_create_cpt_item_needs_tec_create_event', array( 'tec-create-event' ), 'create-cpt-item', array( 'post_type' => 'tribe_events', 'title' => 'Evil' ) );
ewpa_dd_refused( 'tec_duplicate_needs_tec_create_event', array( 'tec-create-event' ), 'duplicate-post', array( 'post_id' => 60 ) );
ewpa_dd_allowed( 'tec_update_post_works_with_tec_update_event_on', array( 'tec-create-event' ), 'update-post', array( 'post_id' => 60, 'title' => 'New' ), static function () {
	return 'New' === $GLOBALS['ewpa_db'][60]['post_title'];
} );
ewpa_dd_allowed( 'tec_update_post_meta_works_with_tec_update_event_on', array( 'tec-create-event' ), 'update-post-meta', array( 'post_id' => 60, 'meta_key' => '_EventStartDate', 'meta_value' => '2030-01-01 00:00:00' ), ewpa_dd_meta_is( 60, '_EventStartDate', '2030-01-01 00:00:00' ) );
ewpa_dd_allowed( 'tec_create_cpt_item_works_with_tec_create_event_on', array( 'tec-update-event' ), 'create-cpt-item', array( 'post_type' => 'tribe_events', 'title' => 'New' ) );
ewpa_dd_allowed( 'tec_duplicate_works_with_tec_create_event_on', array( 'tec-update-event' ), 'duplicate-post', array( 'post_id' => 60 ) );
// No dedicated ability deletes events, so the trash stays open.
ewpa_dd_allowed( 'tec_event_still_goes_to_the_trash', array( 'tec-create-event', 'tec-update-event' ), 'delete-post', array( 'post_id' => 60 ) );
// _Event keys of other plugins' posts are not The Events Calendar's.
ewpa_dd_allowed( 'tec_event_keys_of_other_posts_stay_open', array( 'tec-create-event', 'tec-update-event' ), 'update-post-meta', array( 'post_id' => 12, 'meta_key' => '_event_start', 'meta_value' => 'x' ) );

/*
 * ==========================================================================
 * LEARNDASH GROUP ENROLLMENTS
 * ==========================================================================
 */

foreach ( array( 'learndash_group_enrolled_90', 'LearnDash_Group_Enrolled_91' ) as $ewpa_key ) {
	ewpa_dd_refused( "ld_update_post_meta_{$ewpa_key}_needs_ld_enroll_user", array( 'ld-enroll-user' ), 'update-post-meta', array( 'post_id' => 80, 'meta_key' => $ewpa_key, 'meta_value' => '1700000000' ) );
	ewpa_dd_refused( "ld_update_cpt_item_{$ewpa_key}_needs_ld_enroll_user", array( 'ld-enroll-user' ), 'update-cpt-item', array( 'post_id' => 80, 'meta' => array( $ewpa_key => '1700000000' ) ) );
	ewpa_dd_refused( "ld_create_cpt_item_{$ewpa_key}_needs_ld_enroll_user", array( 'ld-enroll-user' ), 'create-cpt-item', array( 'post_type' => 'sfwd-courses', 'title' => 'T', 'meta' => array( $ewpa_key => '1700000000' ) ) );
	// As ld-enroll-user, it also needs manage_options; an editor could edit the course.
	ewpa_dd_refused( "ld_update_post_meta_{$ewpa_key}_needs_manage_options", array(), 'update-post-meta', array( 'post_id' => 80, 'meta_key' => $ewpa_key, 'meta_value' => '1700000000' ), 'forbidden', 2 );
	ewpa_dd_refused( "ld_update_cpt_item_{$ewpa_key}_needs_manage_options", array(), 'update-cpt-item', array( 'post_id' => 80, 'meta' => array( $ewpa_key => '1700000000' ) ), 'forbidden', 2 );
}
ewpa_dd_allowed( 'ld_administrator_works_with_ld_enroll_user_on', array(), 'update-post-meta', array( 'post_id' => 80, 'meta_key' => 'learndash_group_enrolled_90', 'meta_value' => '1700000000' ), ewpa_dd_meta_is( 80, 'learndash_group_enrolled_90', '1700000000' ) );
ewpa_dd_allowed( 'ld_editor_still_writes_other_course_meta', array( 'ld-enroll-user' ), 'update-post-meta', array( 'post_id' => 80, 'meta_key' => 'course_price', 'meta_value' => '10' ), ewpa_dd_meta_is( 80, 'course_price', '10' ), 2 );

/*
 * ==========================================================================
 * TUTOR LMS ENROLLMENTS
 * ==========================================================================
 */

ewpa_dd_refused( 'tutor_update_post_status_needs_tutor_unenroll_user', array( 'tutor-unenroll-user' ), 'update-post', array( 'post_id' => 70, 'status' => 'draft' ) );
ewpa_dd_refused( 'tutor_update_cpt_item_status_needs_tutor_unenroll_user', array( 'tutor-unenroll-user' ), 'update-cpt-item', array( 'post_id' => 70, 'status' => 'pending' ) );
ewpa_dd_refused( 'tutor_delete_post_needs_tutor_unenroll_user', array( 'tutor-unenroll-user' ), 'delete-post', array( 'post_id' => 70 ) );
ewpa_dd_refused( 'tutor_delete_cpt_item_needs_tutor_unenroll_user', array( 'tutor-unenroll-user' ), 'delete-cpt-item', array( 'post_id' => 70 ) );
ewpa_dd_allowed( 'tutor_status_works_with_tutor_unenroll_user_on', array(), 'update-post', array( 'post_id' => 70, 'status' => 'draft' ), static function () {
	return 'draft' === $GLOBALS['ewpa_db'][70]['post_status'];
} );
ewpa_dd_allowed( 'tutor_trash_works_with_tutor_unenroll_user_on', array(), 'delete-post', array( 'post_id' => 70 ), static function () {
	return 'trash' === $GLOBALS['ewpa_db'][70]['post_status'];
} );
ewpa_dd_allowed( 'tutor_edit_without_status_change_stays_open', array( 'tutor-unenroll-user' ), 'update-post', array( 'post_id' => 70, 'title' => 'New' ), static function () {
	return 'New' === $GLOBALS['ewpa_db'][70]['post_title'] && 'completed' === $GLOBALS['ewpa_db'][70]['post_status'];
} );

/*
 * ==========================================================================
 * LANGUAGES AND TRANSLATION LINKS OF CREATE-POST
 * ==========================================================================
 */

ewpa_dd_refused( 'language_create_post_needs_set_post_language', array( 'set-post-language' ), 'create-post', array( 'title' => 'T', 'content' => 'C', 'language' => 'it' ) );
ewpa_dd_refused( 'language_create_post_translation_needs_link_post_translation', array( 'link-post-translation' ), 'create-post', array( 'title' => 'T', 'content' => 'C', 'language' => 'it', 'translation_of' => 10 ) );
ewpa_dd_allowed( 'language_create_post_works_with_set_post_language_on', array( 'link-post-translation' ), 'create-post', array( 'title' => 'T', 'content' => 'C', 'language' => 'it' ) );
ewpa_dd_allowed(
	'language_create_post_links_with_link_post_translation_on',
	array( 'set-post-language' ),
	'create-post',
	array( 'title' => 'T', 'content' => 'C', 'language' => 'it', 'translation_of' => 10 ),
	static function ( $result ) {
		return $result['post_id'] === ( $GLOBALS['ewpa_translations']['it'] ?? null );
	}
);
ewpa_dd_allowed( 'language_create_post_without_a_language_stays_open', array( 'set-post-language', 'link-post-translation' ), 'create-post', array( 'title' => 'T', 'content' => 'C' ) );
// update-post has no language field and ignores one it receives, as before.
ewpa_dd_allowed( 'language_update_post_ignores_a_language_field', array( 'set-post-language', 'link-post-translation' ), 'update-post', array( 'post_id' => 10, 'title' => 'New', 'language' => 'it' ) );

/*
 * ==========================================================================
 * DUPLICATE-POST META COPY
 * ==========================================================================
 */

ewpa_dd_allowed(
	'duplicate_leaves_dedicated_meta_behind_while_its_ability_is_off',
	array( 'update-rankmath' ),
	'duplicate-post',
	array( 'post_id' => 10 ),
	static function ( $result ) {
		$new = $result['new_post_id'];
		return array( 'rank_math_title' ) === ( $result['skipped_meta_keys'] ?? null )
			&& array() === get_post_meta( $new, 'rank_math_title' )
			&& 'kept' === get_post_meta( $new, 'plain', true )
			&& 'Old' === get_post_meta( 10, 'rank_math_title', true );
	},
	1,
	static function () {
		add_post_meta( 10, 'rank_math_title', 'Old' );
	}
);
ewpa_dd_allowed(
	'duplicate_copies_dedicated_meta_with_its_ability_on',
	array(),
	'duplicate-post',
	array( 'post_id' => 10 ),
	static function ( $result ) {
		return 'Old' === get_post_meta( $result['new_post_id'], 'rank_math_title', true ) && ! isset( $result['skipped_meta_keys'] );
	},
	1,
	static function () {
		add_post_meta( 10, 'rank_math_title', 'Old' );
	}
);
ewpa_dd_allowed(
	'duplicate_by_an_editor_leaves_group_enrollments_behind',
	array(),
	'duplicate-post',
	array( 'post_id' => 80 ),
	static function ( $result ) {
		return array() === get_post_meta( $result['new_post_id'], 'learndash_group_enrolled_90' ) && 'x' === get_post_meta( $result['new_post_id'], 'course_note', true );
	},
	2,
	static function () {
		add_post_meta( 80, 'learndash_group_enrolled_90', '1700000000' );
		add_post_meta( 80, 'course_note', 'x' );
	}
);

/*
 * ==========================================================================
 * S3 — DUPLICATE-POST KEEPS META VALUES INTACT
 * ==========================================================================
 */

$GLOBALS['ewpa_real_meta'] = true;
ewpa_dd_allowed(
	's3_duplicate_keeps_arrays_strings_and_backslashes',
	array(),
	'duplicate-post',
	array( 'post_id' => 10 ),
	static function ( $result ) {
		$new = $result['new_post_id'];
		return array( 'a' => 1, 'b' => array( 'c' ) ) === get_post_meta( $new, 'list', true )
			&& 'a:1:{i:0;s:1:"x";}' === get_post_meta( $new, 'looks_serialized', true )
			&& 'C:\\path "q"' === get_post_meta( $new, 'slashed', true )
			&& array( 'one', 'two' ) === get_post_meta( $new, 'multi' );
	},
	1,
	static function () {
		add_post_meta( 10, 'list', array( 'a' => 1, 'b' => array( 'c' ) ) );
		add_post_meta( 10, 'looks_serialized', 'a:1:{i:0;s:1:"x";}' );
		add_post_meta( 10, 'slashed', wp_slash( 'C:\\path "q"' ) );
		add_post_meta( 10, 'multi', 'one' );
		add_post_meta( 10, 'multi', 'two' );
	}
);
$GLOBALS['ewpa_real_meta'] = false;

/*
 * ==========================================================================
 * RESULT
 * ==========================================================================
 */

echo PHP_EOL;
if ( $ewpa_failures > 0 ) {
	echo "{$ewpa_failures} of {$ewpa_checks} check(s) failed." . PHP_EOL;
	exit( 1 );
}
echo "{$ewpa_checks} check(s) passed." . PHP_EOL;
