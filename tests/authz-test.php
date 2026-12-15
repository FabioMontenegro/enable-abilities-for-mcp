<?php
/**
 * Regression tests for object-level authorization in the write abilities.
 *
 * Covers duplicate-post, update-post, create-post, create-cpt-item,
 * update-cpt-item and tec-update-event: a capability held globally must not
 * grant access to a specific object, and publishing needs the publish
 * capability of the post type. It also covers the data-exposure readers
 * (listings, Tutor student records, single-object readers, SEO readers,
 * upload-image, accessibility snapshot). The translation ability is covered in
 * tests/multilanguage-backend-test.php.
 *
 * Run with: php tests/authz-test.php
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

class Tribe__Events__Main {
	const POSTTYPE = 'tribe_events';
}

// The WooCommerce abilities only register when this class exists, so without the
// stub none of them reached this harness and their capabilities went unchecked.
class WooCommerce {}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function __( $text, $domain = '' ) {
	return $text;
}

function esc_html__( $text, $domain = '' ) {
	return $text;
}

function add_action( ...$args ) {}

/*
 * Real enough to test a filter the plugin exposes. Nothing the plugin registers
 * at load time lands on a hook this harness applies, so recording callbacks
 * changes no existing check.
 */
$GLOBALS['ewpa_filters'] = array();

function add_filter( $hook, $callback = null, $priority = 10, $accepted_args = 1 ) {
	if ( is_callable( $callback ) ) {
		$GLOBALS['ewpa_filters'][ $hook ][] = array( $callback, $accepted_args );
	}
}

/**
 * Drops every callback on one hook, so each check starts clean.
 *
 * @param string $hook Hook name.
 * @return void
 */
function ewpa_reset_filter( string $hook ): void {
	unset( $GLOBALS['ewpa_filters'][ $hook ] );
}

function do_action( $hook, ...$args ) {}

function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['ewpa_filters'][ $hook ] ?? array() as $registered ) {
		list( $callback, $accepted_args ) = $registered;

		$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, max( 1, (int) $accepted_args ) ) );
	}

	return $value;
}

function sanitize_key( $key ) {
	return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) );
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_textarea_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_title( $value ) {
	return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '-', (string) $value ) );
}

function esc_url_raw( $value ) {
	return (string) $value;
}

function wp_slash( $value ) {
	return $value;
}

function absint( $value ) {
	return abs( (int) $value );
}

function post_type_exists( $post_type ) {
	return isset( $GLOBALS['ewpa_post_types'][ $post_type ] );
}

function get_post_type_object( $post_type ) {
	return $GLOBALS['ewpa_post_types'][ $post_type ] ?? null;
}

function get_post_types( ...$args ) {
	return array_keys( $GLOBALS['ewpa_post_types'] );
}

function get_object_taxonomies( $post_type, $output = 'names' ) {
	$out = array();
	foreach ( $GLOBALS['ewpa_taxonomies'] ?? array() as $slug => $taxonomy ) {
		if ( in_array( $post_type, $taxonomy->object_type, true ) ) {
			$out[ $slug ] = $taxonomy;
		}
	}
	return 'objects' === $output ? $out : array_keys( $out );
}

function wp_get_object_terms( ...$args ) {
	return array();
}

function wp_set_object_terms( $post_id, $terms, $taxonomy, $append = false ) {
	$GLOBALS['ewpa_set_terms'][] = array( $post_id, $terms, $taxonomy, $append );
	return array();
}

function taxonomy_exists( $taxonomy ) {
	return isset( $GLOBALS['ewpa_taxonomies'][ $taxonomy ] );
}

function get_taxonomy( $taxonomy ) {
	return $GLOBALS['ewpa_taxonomies'][ $taxonomy ] ?? false;
}

/**
 * Models term_exists(): an integer is a term ID, a string is a slug or name.
 */
function term_exists( $term, $taxonomy = '' ) {
	if ( is_int( $term ) ) {
		return in_array( $term, $GLOBALS['ewpa_term_ids'][ $taxonomy ] ?? array(), true ) ? array( 'term_id' => $term ) : null;
	}
	return in_array( $term, $GLOBALS['ewpa_terms'][ $taxonomy ] ?? array(), true ) ? array( 'term_id' => 1 ) : null;
}

function get_post_stati( $args = array(), $output = 'names' ) {
	return $GLOBALS['ewpa_post_stati'];
}

function get_comments( $args = array() ) {
	return array();
}

function get_option( $name, $default = false ) {
	return $GLOBALS['ewpa_options'][ $name ] ?? $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['ewpa_options'][ $name ] = $value;
	return true;
}

function wp_delete_post( $post_id, $force = false ) {
	$GLOBALS['ewpa_deleted'][] = $post_id;
	unset( $GLOBALS['ewpa_posts'][ absint( $post_id ) ], $GLOBALS['ewpa_meta'][ absint( $post_id ) ] );
	return true;
}

function get_post( $post_id ) {
	return $GLOBALS['ewpa_posts'][ absint( $post_id ) ] ?? null;
}

function get_permalink( $post_id ) {
	return 'https://example.test/?p=' . absint( $post_id );
}

function get_edit_post_link( $post_id, $context = 'display' ) {
	return 'https://example.test/wp-admin/post.php?post=' . absint( $post_id ) . '&action=edit';
}

function get_userdata( $user_id ) {
	return in_array( (int) $user_id, array( 1, 2, 3 ), true ) ? (object) array( 'ID' => (int) $user_id ) : false;
}

function get_current_user_id() {
	return $GLOBALS['ewpa_current_user'];
}

function wp_insert_post( $data, $wp_error = false ) {
	$post_id                           = $GLOBALS['ewpa_next_id']++;
	$GLOBALS['ewpa_inserted'][]        = $data;
	$GLOBALS['ewpa_posts'][ $post_id ] = (object) array_merge(
		array(
			'ID'          => $post_id,
			'post_author' => $GLOBALS['ewpa_current_user'],
			'post_parent' => 0,
			'menu_order'  => 0,
		),
		$data
	);
	return $post_id;
}

function wp_update_post( $data, $wp_error = false ) {
	$post_id = absint( $data['ID'] );
	$post    = $GLOBALS['ewpa_posts'][ $post_id ] ?? null;
	if ( ! $post ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.' ) : 0;
	}
	foreach ( $data as $field => $value ) {
		if ( 'ID' !== $field ) {
			$post->{$field} = $value;
		}
	}
	return $post_id;
}

function update_post_meta( $post_id, $key, $value ) {
	$GLOBALS['ewpa_meta'][ absint( $post_id ) ][ $key ] = $value;
	return true;
}

function add_post_meta( $post_id, $key, $value ) {
	$GLOBALS['ewpa_meta'][ absint( $post_id ) ][ $key ] = $value;
	return true;
}

function delete_post_meta( $post_id, $key, $value = '' ) {
	unset( $GLOBALS['ewpa_meta'][ absint( $post_id ) ][ $key ] );
	return true;
}

function did_action( $hook ) {
	return 0;
}

function get_post_meta( $post_id, $key = '', $single = false ) {
	if ( '' === $key ) {
		$out = array();
		foreach ( $GLOBALS['ewpa_meta'][ absint( $post_id ) ] ?? array() as $meta_key => $value ) {
			$out[ $meta_key ] = array( $value );
		}
		return $out;
	}
	return $GLOBALS['ewpa_meta'][ absint( $post_id ) ][ $key ] ?? '';
}

function set_post_thumbnail( $post_id, $thumbnail_id ) {
	$GLOBALS['ewpa_thumbnails'][ absint( $post_id ) ] = $thumbnail_id;
	return true;
}

function delete_post_thumbnail( $post_id ) {
	return true;
}

/**
 * Models WordPress meta capability mapping closely enough for these checks.
 *
 * Object caps map to the post type's own capabilities, as map_meta_cap() does:
 * editing someone else's post needs edit_others_*, publishing needs publish_*.
 *
 * @param string $capability Capability or meta capability.
 * @param mixed  ...$args    Optional object ID.
 * @return bool
 */
function current_user_can( $capability, ...$args ) {
	$caps = $GLOBALS['ewpa_caps'];

	if ( 'edit_post_meta' === $capability ) {
		// Core maps it to edit_post and, for a protected key, to a capability named after the key.
		$key = (string) ( $args[1] ?? '' );
		return current_user_can( 'edit_post', $args[0] ?? 0 ) && ( ! is_protected_meta( $key, 'post' ) || in_array( $key, $caps, true ) );
	}

	if ( ! in_array( $capability, array( 'edit_post', 'read_post', 'publish_post' ), true ) ) {
		/*
		 * Three behaviours of WP_User::has_cap() that a plain in_array() misses, and
		 * that decide whether a capability gate is really closed:
		 *
		 *   wp-includes/class-wp-user.php:788  a numeric capability is rewritten
		 *                                      into translate_level_to_cap(), i.e.
		 *                                      'level_N' — and schema.php:833-834
		 *                                      gives every Subscriber level_0
		 *   wp-includes/class-wp-user.php:827  everyone is allowed to 'exist'
		 *   wp-includes/class-wp-user.php:830  nobody is allowed 'do_not_allow'
		 */
		if ( is_numeric( $capability ) ) {
			$capability = 'level_' . $capability;
		}

		if ( 'exist' === $capability ) {
			return true;
		}

		if ( 'do_not_allow' === $capability ) {
			return false;
		}

		return in_array( $capability, $caps, true );
	}

	$post = get_post( $args[0] ?? 0 );
	if ( ! $post ) {
		return false;
	}
	$type = get_post_type_object( $post->post_type );
	$own  = (int) $post->post_author === (int) $GLOBALS['ewpa_current_user'];

	switch ( $capability ) {
		case 'read_post':
			if ( 'publish' === $post->post_status || $own ) {
				return true;
			}
			// map_meta_cap(): someone else's private post needs read_private_*, any
			// other non-public status falls back to edit_others_*.
			return 'private' === $post->post_status
				? in_array( $type->cap->read_private_posts, $caps, true )
				: in_array( $type->cap->edit_others_posts, $caps, true );
		case 'publish_post':
			return in_array( $type->cap->publish_posts, $caps, true )
				&& ( $own || in_array( $type->cap->edit_others_posts, $caps, true ) );
		default:
			return in_array( $type->cap->edit_posts, $caps, true )
				&& ( $own || in_array( $type->cap->edit_others_posts, $caps, true ) );
	}
}

function ewpa_is_ability_enabled( $key ) {
	return true;
}

function ewpa_run_migrations() {}

function current_theme_supports( $feature, ...$args ) {
	return false;
}

function wp_is_block_theme() {
	return false;
}

function ewpa_get_seo_meta_keys() {
	return array(
		'title'       => 'seo_title',
		'description' => 'seo_description',
	);
}

class SFWD_LMS {
}

class Ewpa_Test_Tutor_Utils {
	public function get_topics( $course_id ) {
		return null;
	}

	public function get_course_completed_percent( $course_id, $user_id, $stats = false ) {
		return array(
			'completed_percent' => 40,
			'completed_count'   => 2,
			'total_count'       => 5,
		);
	}

	public function get_all_quiz_attempts_by_user( $user_id ) {
		return array(
			(object) array(
				'attempt_id'          => 1,
				'quiz_id'             => 7,
				'course_id'           => 110,
				'total_questions'     => 4,
				'earned_marks'        => 3,
				'total_marks'         => 4,
				'result'              => 'pass',
				'attempt_status'      => 'attempt_ended',
				'attempt_started_at'  => '2026-01-01 10:00:00',
				'attempt_ended_at'    => '2026-01-01 10:10:00',
			),
		);
	}
}

function tutor_utils() {
	return new Ewpa_Test_Tutor_Utils();
}

function tutor() {
	return (object) array( 'course_post_type' => 'courses' );
}

eval( 'namespace Tutor\Models; class EnrollmentModel { public static function is_enrolled( $course_id, $user_id, $a = false ) { return (object) array( "ID" => 900, "post_date" => "2026-01-01 00:00:00" ); } } class QuizModel { public function quiz_attempts( $quiz_id, $user_id ) { return array(); } }' );

class WP_Query {
	public $posts         = array( 300, 301 );
	public $found_posts   = 2;
	public $max_num_pages = 1;

	public function __construct( $args = array() ) {
		$GLOBALS['ewpa_wp_query_args'][] = $args;
	}
}

function get_posts( $args = array() ) {
	$GLOBALS['ewpa_get_posts_args'][] = $args;
	$type                             = $args['post_type'] ?? 'post';
	$status                           = $args['post_status'] ?? 'publish';
	$out                              = array();
	foreach ( $GLOBALS['ewpa_posts'] as $post ) {
		if ( $post->post_type !== $type || ( 'any' !== $status && $post->post_status !== $status ) ) {
			continue;
		}
		// meta_key alone keeps posts that have the key; with meta_value the value must match exactly.
		if ( isset( $args['meta_key'] ) ) {
			$meta = $GLOBALS['ewpa_meta'][ $post->ID ] ?? array();
			if ( ! array_key_exists( $args['meta_key'], $meta ) ) {
				continue;
			}
			if ( isset( $args['meta_value'] ) && (string) $meta[ $args['meta_key'] ] !== (string) $args['meta_value'] ) {
				continue;
			}
		}
		$out[] = $post;
	}
	return $out;
}

function wp_get_post_categories( $post_id, $args = array() ) {
	return array();
}

function wp_get_post_tags( $post_id, $args = array() ) {
	return array();
}

function get_the_author_meta( $field, $user_id = 0 ) {
	return 'Author ' . $user_id;
}

function maybe_unserialize( $value ) {
	return $value;
}

function is_protected_meta( $key, $type = '' ) {
	return 0 === strpos( (string) $key, '_' );
}

function get_post_thumbnail_id( $post_id ) {
	return 0;
}

function wp_get_attachment_url( $attachment_id ) {
	return 'https://example.test/uploads/' . absint( $attachment_id ) . '.jpg';
}

function wp_strip_all_tags( $text ) {
	return strip_tags( (string) $text );
}

function get_the_post_thumbnail_url( $post_id, $size = 'post-thumbnail' ) {
	return false;
}

function get_page_template_slug( $post_id ) {
	return '';
}

function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
	return json_encode( $value, $flags, $depth );
}

/**
 * Keeps what wp_kses_post() does to the payloads these checks send: it drops
 * script and style elements and event-handler attributes, and leaves allowed
 * markup such as <p> alone.
 *
 * @param string $value HTML.
 * @return string
 */
function wp_kses_post( $value ) {
	$value = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) $value );
	return preg_replace( '#\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $value );
}

function learndash_get_course_lessons_list( $course ) {
	return array();
}

function learndash_get_topic_list( $lesson_id, $course_id ) {
	return array();
}

function learndash_get_course_quiz_list( $course ) {
	return array();
}

function get_the_title( $post_id ) {
	return 'Title ' . $post_id;
}

function get_attached_file( $attachment_id ) {
	return '/uploads/file-' . $attachment_id . '.jpg';
}

function wp_basename( $path ) {
	return basename( $path );
}

function media_sideload_image() {}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function sanitize_file_name( $name ) {
	return preg_replace( '/[^a-zA-Z0-9._\-]/', '', (string) $name );
}

function download_url( $url, $timeout = 300 ) {
	$GLOBALS['ewpa_downloads'][] = $url;
	return '/tmp/ewpa-download.jpg';
}

function media_handle_sideload( $file_array, $parent_post_id ) {
	$id                                = $GLOBALS['ewpa_next_id']++;
	$GLOBALS['ewpa_posts'][ $id ]      = (object) array(
		'ID'             => $id,
		'post_type'      => 'attachment',
		'post_author'    => $GLOBALS['ewpa_current_user'],
		'post_status'    => 'inherit',
		'post_parent'    => $parent_post_id,
		'post_title'     => 'Upload',
		'post_mime_type' => 'image/jpeg',
	);
	$GLOBALS['ewpa_sideloads'][]       = $parent_post_id;
	return $id;
}

function wp_delete_file( $file ) {}

/**
 * Captures ability definitions instead of registering them with WordPress.
 *
 * @param string $name Ability name.
 * @param array  $args Ability definition.
 */
function ewpa_register_ability_with_log( $name, $args ) {
	$GLOBALS['ewpa_registered'][ $name ] = $args;
}

require dirname( __DIR__ ) . '/includes/multilanguage.php';
require dirname( __DIR__ ) . '/includes/thirdparty.php';
require dirname( __DIR__ ) . '/includes/ability-guards.php';
require dirname( __DIR__ ) . '/includes/abilities.php';
require __DIR__ . '/doubles/elementor.php';

/**
 * $wpdb double: update() writes post fields to the post fixtures.
 */
class Ewpa_Test_Wpdb {
	/** @var string */
	public $posts = 'wp_posts';

	public function update( $table, $data, $where ) {
		foreach ( $data as $field => $value ) {
			$GLOBALS['ewpa_posts'][ $where['ID'] ]->{$field} = $value;
		}
		return 1;
	}
}
$GLOBALS['wpdb'] = new Ewpa_Test_Wpdb();

function clean_post_cache( $post ) {}

/*
 * ==========================================================================
 * TEST HARNESS
 * ==========================================================================
 */

$ewpa_checks   = 0;
$ewpa_failures = 0;

/**
 * Records one assertion.
 *
 * @param string $label     What is being checked.
 * @param bool   $condition Result of the check.
 */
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

/**
 * Builds a post type object double with its own capability names.
 *
 * @param string $name   Post type slug.
 * @param string $suffix Suffix of the type's capabilities.
 * @param bool   $plain  True for the built-in "post" capability names.
 * @return object
 */
function ewpa_fake_post_type( string $name, string $suffix, bool $plain = false ) {
	return (object) array(
		'name'         => $name,
		'public'       => true,
		'show_in_rest' => true,
		'cap'          => (object) array(
			'edit_posts'         => $plain ? 'edit_posts' : 'edit_' . $suffix,
			'create_posts'       => $plain ? 'edit_posts' : 'edit_' . $suffix,
			'edit_others_posts'  => $plain ? 'edit_others_posts' : 'edit_others_' . $suffix,
			'publish_posts'      => $plain ? 'publish_posts' : 'publish_' . $suffix,
			'read_private_posts' => $plain ? 'read_private_posts' : 'read_private_' . $suffix,
		),
		'labels'       => (object) array( 'singular_name' => ucfirst( $name ) ),
	);
}

/**
 * Builds a post double.
 *
 * @param int    $id     Post ID.
 * @param string $type   Post type.
 * @param int    $author Author user ID.
 * @param string $status Post status.
 * @return object
 */
function ewpa_fake_post( int $id, string $type, int $author, string $status ) {
	return (object) array(
		'ID'             => $id,
		'post_title'     => 'Post ' . $id,
		'post_content'   => 'Body ' . $id,
		'post_excerpt'   => '',
		'post_type'      => $type,
		'post_author'    => $author,
		'post_status'    => $status,
		'post_date'      => '2026-01-01 00:00:00',
		'post_modified'  => '2026-01-01 00:00:00',
		'post_password'  => '',
		'post_parent'    => 0,
		'menu_order'     => 0,
		'comment_status' => 'open',
		'ping_status'    => 'open',
	);
}

/**
 * Resets every double. The current user is a Contributor (ID 2): it can edit
 * its own posts but cannot publish or touch other people's posts.
 *
 * Posts: 100 draft by user 3, 101 published by user 3, 102 draft by user 2,
 * 110 published course by user 3, 111 draft course by user 2,
 * 200 draft event by user 3, 201 draft event by user 2.
 */
function ewpa_reset(): void {
	$GLOBALS['ewpa_post_types'] = array(
		'post'         => ewpa_fake_post_type( 'post', 'posts', true ),
		'courses'      => ewpa_fake_post_type( 'courses', 'courses' ),
		'tribe_events' => ewpa_fake_post_type( 'tribe_events', 'tribe_events' ),
		'page'         => ewpa_fake_post_type( 'page', 'pages' ),
		'sfwd-courses' => ewpa_fake_post_type( 'sfwd-courses', 'courses' ),
	);
	$GLOBALS['ewpa_posts']      = array(
		100 => ewpa_fake_post( 100, 'post', 3, 'draft' ),
		101 => ewpa_fake_post( 101, 'post', 3, 'publish' ),
		102 => ewpa_fake_post( 102, 'post', 2, 'draft' ),
		110 => ewpa_fake_post( 110, 'courses', 3, 'publish' ),
		111 => ewpa_fake_post( 111, 'courses', 2, 'draft' ),
		200 => ewpa_fake_post( 200, 'tribe_events', 3, 'draft' ),
		201 => ewpa_fake_post( 201, 'tribe_events', 2, 'draft' ),
		112 => ewpa_fake_post( 112, 'courses', 3, 'draft' ),
		202 => ewpa_fake_post( 202, 'tribe_events', 3, 'publish' ),
		120 => ewpa_fake_post( 120, 'sfwd-courses', 3, 'draft' ),
		121 => ewpa_fake_post( 121, 'sfwd-courses', 3, 'publish' ),
		130 => ewpa_fake_post( 130, 'page', 3, 'draft' ),
		131 => ewpa_fake_post( 131, 'page', 3, 'publish' ),
	);
	$GLOBALS['ewpa_meta']       = array(
		101 => array( 'seo_title' => 'Source SEO' ),
		110 => array(
			'subtitle'         => 'Public subtitle',
			'_internal_secret' => 'Protected value',
		),
		111 => array(
			'subtitle'         => 'Own subtitle',
			'_internal_secret' => 'Own protected value',
		),
	);
	$GLOBALS['ewpa_get_posts_args'] = array();
	$GLOBALS['ewpa_set_terms']      = array();
	$GLOBALS['ewpa_deleted']        = array();
	$GLOBALS['ewpa_options']        = array();
	$GLOBALS['ewpa_post_stati']     = array_combine( $std = array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit' ), $std );
	$GLOBALS['ewpa_taxonomies']     = array(
		'genre' => (object) array(
			'name'        => 'genre',
			'label'       => 'Genre',
			'object_type' => array( 'post', 'courses' ),
			'cap'         => (object) array(
				'assign_terms' => 'edit_posts',
				'edit_terms'   => 'manage_categories',
			),
		),
	);
	$GLOBALS['ewpa_terms']          = array( 'genre' => array( 'drama' ) );
	$GLOBALS['ewpa_term_ids']       = array( 'genre' => array( 7 ) );
	$GLOBALS['ewpa_wp_query_args']  = array();
	$GLOBALS['ewpa_thumbnails']     = array();
	$GLOBALS['ewpa_downloads']      = array();
	$GLOBALS['ewpa_sideloads']      = array();
	$GLOBALS['ewpa_inserted']   = array();
	$GLOBALS['ewpa_next_id']    = 500;
	$GLOBALS['ewpa_current_user'] = 2;
	$GLOBALS['ewpa_caps']       = ewpa_contributor_caps();
}

/**
 * Capabilities of a Contributor on posts, courses and events.
 *
 * @return string[]
 */
function ewpa_contributor_caps(): array {
	return array( 'read', 'edit_posts', 'edit_courses', 'edit_tribe_events' );
}

/**
 * Capabilities of an Administrator: everything the abilities check.
 *
 * @return string[]
 */
function ewpa_admin_caps(): array {
	return array(
		'read',
		'edit_posts',
		'edit_others_posts',
		'publish_posts',
		'edit_courses',
		'edit_others_courses',
		'publish_courses',
		'edit_tribe_events',
		'edit_others_tribe_events',
		'publish_tribe_events',
		'edit_pages',
		'edit_others_pages',
		'publish_pages',
		'edit_users',
		'manage_options',
		'upload_files',
		'manage_categories',
		'moderate_comments',
	);
}

/**
 * Switches to a user with full capabilities.
 */
function ewpa_become_admin(): void {
	$GLOBALS['ewpa_current_user'] = 1;
	$GLOBALS['ewpa_caps']        = ewpa_admin_caps();
}

/**
 * Returns the execute callback of a registered ability.
 *
 * @param string $ability Ability name.
 * @return callable
 */
function ewpa_callback( string $ability ): callable {
	return $GLOBALS['ewpa_registered'][ $ability ]['execute_callback'];
}

/**
 * Runs the permission callback of a registered ability.
 *
 * @param string $ability Ability name.
 * @param mixed  $input   Ability input.
 * @return mixed
 */
function ewpa_callback_permission( string $ability, $input = array() ) {
	return $GLOBALS['ewpa_registered'][ $ability ]['permission_callback']( $input );
}

/**
 * Tells whether a result is a WP_Error with the given code.
 *
 * @param mixed  $result Result to inspect.
 * @param string $code   Expected error code.
 * @return bool
 */
function ewpa_is_error( $result, string $code ): bool {
	return is_wp_error( $result ) && $code === $result->get_error_code();
}

/**
 * Extracts the IDs from a list result.
 *
 * @param mixed $result Ability result.
 * @return int[]
 */
function ewpa_ids( $result ): array {
	if ( ! is_array( $result ) ) {
		return array();
	}
	$ids = array_map(
		function ( $row ) {
			return (int) $row['ID'];
		},
		$result
	);
	sort( $ids );
	return $ids;
}

/**
 * Builds the input of the listing abilities with every optional field present.
 *
 * @param array $overrides Fields to override.
 * @return array
 */
function ewpa_list_input( array $overrides = array() ): array {
	return array_merge(
		array(
			'status'  => 'publish',
			'orderby' => 'date',
			'order'   => 'DESC',
		),
		$overrides
	);
}

/**
 * Returns the arguments of the last get_posts() call.
 *
 * @return array
 */
function ewpa_last_get_posts_args(): array {
	$calls = $GLOBALS['ewpa_get_posts_args'];
	return $calls ? end( $calls ) : array();
}

ewpa_reset();
ewpa_register_custom_abilities();

/*
 * ==========================================================================
 * T1.1 — ewpa/duplicate-post
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 100 ) );
ewpa_check( 'duplicate_refuses_source_the_user_cannot_read', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'duplicate_does_not_insert_when_source_is_unreadable', array() === $GLOBALS['ewpa_inserted'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 101 ) );
ewpa_check( 'duplicate_allows_reading_a_published_source', ! is_wp_error( $result ) );
ewpa_check(
	'duplicate_defaults_to_draft',
	! is_wp_error( $result ) && 'draft' === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_status && 'draft' === $result['status']
);
ewpa_check(
	'duplicate_belongs_to_current_user_without_edit_others',
	! is_wp_error( $result ) && 2 === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_author
);

// Part A: a refused status is an error, as in the core REST controller, never a silent draft.
foreach ( array( 'publish', 'private', 'future' ) as $refused_status ) {
	ewpa_reset();
	$result = ewpa_callback( 'ewpa/duplicate-post' )(
		array(
			'post_id' => 101,
			'status'  => $refused_status,
		)
	);
	ewpa_check( 'duplicate_refuses_' . $refused_status . '_without_publish_capability', ewpa_is_error( $result, 'forbidden' ) );
	ewpa_check( 'duplicate_does_not_insert_when_' . $refused_status . '_is_refused', array() === $GLOBALS['ewpa_inserted'] );
}

ewpa_reset();
$result = ewpa_callback( 'ewpa/duplicate-post' )(
	array(
		'post_id' => 102,
		'status'  => 'private',
	)
);
ewpa_check(
	'duplicate_private_refusal_says_the_status_was_refused',
	is_wp_error( $result ) && false !== strpos( $result->get_error_message(), 'private' ) && false !== stripos( $result->get_error_message(), 'refused' )
);

ewpa_reset();
$result = ewpa_callback( 'ewpa/duplicate-post' )(
	array(
		'post_id' => 102,
		'status'  => 'pending',
	)
);
ewpa_check(
	'duplicate_allows_pending_without_publish_capability',
	! is_wp_error( $result ) && 'pending' === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_status
);

ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read', 'edit_posts' );
$result               = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 110 ) );
ewpa_check( 'duplicate_refuses_post_type_the_user_cannot_create', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'publish_posts' ) );
$result               = ewpa_callback( 'ewpa/duplicate-post' )(
	array(
		'post_id' => 101,
		'status'  => 'publish',
	)
);
ewpa_check(
	'duplicate_honours_publish_with_publish_capability',
	! is_wp_error( $result ) && 'publish' === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_status
);
ewpa_check(
	'duplicate_still_assigns_current_user_with_publish_but_not_edit_others',
	! is_wp_error( $result ) && 2 === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_author
);

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'edit_others_posts' ) );
$result               = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 100 ) );
ewpa_check(
	'duplicate_keeps_original_author_with_edit_others',
	! is_wp_error( $result ) && 3 === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_author
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/duplicate-post' )(
	array(
		'post_id' => 101,
		'status'  => 'publish',
	)
);
ewpa_check( 'admin_duplicate_succeeds', ! is_wp_error( $result ) );
ewpa_check(
	'admin_duplicate_keeps_status_and_author',
	! is_wp_error( $result )
		&& 'publish' === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_status
		&& 3 === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_author
);
ewpa_check(
	'admin_duplicate_copies_meta',
	! is_wp_error( $result ) && 'Source SEO' === ( $GLOBALS['ewpa_meta'][ $result['new_post_id'] ]['seo_title'] ?? '' )
);
$result = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 110 ) );
ewpa_check(
	'admin_duplicate_of_unpublished_cpt_keeps_draft_default',
	! is_wp_error( $result ) && 'draft' === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_status
);

/*
 * ==========================================================================
 * T1.2 — ewpa/update-post
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-post' )(
	array(
		'post_id' => 102,
		'status'  => 'publish',
	)
);
ewpa_check( 'update_post_refuses_publish_without_capability', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'update_post_leaves_status_untouched_when_refused', 'draft' === $GLOBALS['ewpa_posts'][102]->post_status );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-post' )(
	array(
		'post_id' => 102,
		'status'  => 'private',
	)
);
ewpa_check( 'update_post_refuses_private_without_capability', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-post' )(
	array(
		'post_id' => 102,
		'status'  => 'pending',
		'title'   => 'Renamed',
	)
);
ewpa_check(
	'update_post_allows_pending_without_publish_capability',
	! is_wp_error( $result ) && 'pending' === $GLOBALS['ewpa_posts'][102]->post_status && 'Renamed' === $GLOBALS['ewpa_posts'][102]->post_title
);

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'publish_posts' ) );
$result               = ewpa_callback( 'ewpa/update-post' )(
	array(
		'post_id' => 102,
		'status'  => 'publish',
	)
);
ewpa_check(
	'update_post_allows_publish_with_capability',
	! is_wp_error( $result ) && 'publish' === $GLOBALS['ewpa_posts'][102]->post_status
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/update-post' )(
	array(
		'post_id' => 100,
		'status'  => 'publish',
		'title'   => 'Admin edit',
	)
);
ewpa_check(
	'admin_update_post_publishes_anyones_post',
	! is_wp_error( $result ) && 'publish' === $GLOBALS['ewpa_posts'][100]->post_status
);

/*
 * ==========================================================================
 * T1.3 — ewpa/create-post
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'     => 'Spoofed',
		'content'   => 'x',
		'author_id' => 3,
	)
);
ewpa_check( 'create_post_refuses_other_author_without_edit_others', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'create_post_does_not_insert_when_author_refused', array() === $GLOBALS['ewpa_inserted'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'     => 'Mine',
		'content'   => 'x',
		'author_id' => 2,
	)
);
ewpa_check( 'create_post_allows_own_author_id', ! is_wp_error( $result ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'edit_others_posts' ) );
$result               = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'     => 'On behalf',
		'content'   => 'x',
		'author_id' => 3,
	)
);
ewpa_check(
	'create_post_allows_other_author_with_edit_others',
	! is_wp_error( $result ) && 3 === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_author
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'     => 'Admin',
		'content'   => 'x',
		'status'    => 'publish',
		'author_id' => 3,
	)
);
ewpa_check(
	'admin_create_post_sets_author_and_status',
	! is_wp_error( $result ) && 3 === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_author && 'publish' === $result['status']
);

/*
 * Create without publishing: like core, edit_posts is enough to create a post,
 * and only a status that publishes needs publish_posts. A refused status is an
 * error, never a silent downgrade, and nothing is inserted.
 */
ewpa_reset();
ewpa_check( 'create_post_is_open_to_a_contributor', true === ewpa_callback_permission( 'ewpa/create-post' ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read' );
ewpa_check( 'create_post_is_denied_to_a_subscriber', false === ewpa_callback_permission( 'ewpa/create-post' ) );

foreach ( array( 'draft', 'pending' ) as $new_status ) {
	ewpa_reset();
	$result = ewpa_callback( 'ewpa/create-post' )(
		array(
			'title'   => 'Contributor ' . $new_status,
			'content' => 'x',
			'status'  => $new_status,
		)
	);
	ewpa_check(
		'contributor_create_post_saves_' . $new_status,
		! is_wp_error( $result ) && $new_status === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_status
	);
}

foreach ( array( 'publish', 'private', 'future' ) as $new_status ) {
	ewpa_reset();
	$result = ewpa_callback( 'ewpa/create-post' )(
		array(
			'title'   => 'Contributor ' . $new_status,
			'content' => 'x',
			'status'  => $new_status,
		)
	);
	ewpa_check( 'contributor_create_post_refuses_' . $new_status, ewpa_is_error( $result, 'forbidden' ) );
	ewpa_check( 'contributor_create_post_inserts_nothing_for_' . $new_status, array() === $GLOBALS['ewpa_inserted'] );
}

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'   => 'Unknown status',
		'content' => 'x',
		'status'  => 'bogus',
	)
);
ewpa_check(
	'contributor_create_post_still_turns_an_unknown_status_into_a_draft',
	! is_wp_error( $result ) && 'draft' === $result['status']
);

// meta: written in the same request that creates the post, so a caller that
// loses the response can still find the post by that meta afterwards.
ewpa_reset();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'   => 'With meta',
		'content' => 'x',
		'meta'    => array(
			'pdc_run_id'         => 'run-42',
			'pdc_target_country' => 'co',
		),
	)
);
ewpa_check(
	'create_post_writes_meta_input',
	! is_wp_error( $result )
		&& 'run-42' === ( $GLOBALS['ewpa_meta'][ $result['post_id'] ]['pdc_run_id'] ?? null )
		&& 'co' === ( $GLOBALS['ewpa_meta'][ $result['post_id'] ]['pdc_target_country'] ?? null )
);

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'   => 'Protected meta',
		'content' => 'x',
		'meta'    => array(
			'pdc_run_id'       => 'run-43',
			'_internal_secret' => 'nope',
		),
	)
);
$created = $GLOBALS['ewpa_next_id'] - 1;
ewpa_check( 'create_post_refuses_protected_meta_key', ewpa_is_error( $result, 'protected_meta' ) );
ewpa_check(
	'create_post_undoes_creation_when_a_meta_key_is_refused',
	in_array( $created, $GLOBALS['ewpa_deleted'], true ) && ! isset( $GLOBALS['ewpa_posts'][ $created ] ) && ! isset( $GLOBALS['ewpa_meta'][ $created ] )
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'   => 'Admin protected meta',
		'content' => 'x',
		'meta'    => array( '_internal_secret' => 'allowed' ),
	)
);
ewpa_check(
	'admin_create_post_writes_protected_meta',
	! is_wp_error( $result ) && 'allowed' === ( $GLOBALS['ewpa_meta'][ $result['post_id'] ]['_internal_secret'] ?? null )
);

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'   => 'No meta',
		'content' => 'x',
	)
);
ewpa_check(
	'create_post_without_meta_writes_no_meta',
	! is_wp_error( $result ) && array() === ( $GLOBALS['ewpa_meta'][ $result['post_id'] ] ?? array() )
);

/*
 * ==========================================================================
 * ewpa/create-page — create without publishing
 * ==========================================================================
 */

ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read', 'edit_pages' );
ewpa_check( 'create_page_is_open_to_a_user_who_can_edit_pages', true === ewpa_callback_permission( 'ewpa/create-page' ) );

ewpa_reset();
ewpa_check( 'create_page_is_denied_without_edit_pages', false === ewpa_callback_permission( 'ewpa/create-page' ) );

foreach ( array( 'draft', 'pending' ) as $new_status ) {
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read', 'edit_pages' );
	$result               = ewpa_callback( 'ewpa/create-page' )(
		array(
			'title'   => 'Page ' . $new_status,
			'content' => 'x',
			'status'  => $new_status,
		)
	);
	ewpa_check(
		'page_editor_without_publish_saves_' . $new_status,
		! is_wp_error( $result ) && $new_status === $GLOBALS['ewpa_posts'][ $result['page_id'] ]->post_status
	);
}

foreach ( array( 'publish', 'private' ) as $new_status ) {
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read', 'edit_pages' );
	$result               = ewpa_callback( 'ewpa/create-page' )(
		array(
			'title'   => 'Page ' . $new_status,
			'content' => 'x',
			'status'  => $new_status,
		)
	);
	ewpa_check( 'page_editor_without_publish_is_refused_' . $new_status, ewpa_is_error( $result, 'forbidden' ) );
	ewpa_check( 'page_editor_without_publish_inserts_nothing_for_' . $new_status, array() === $GLOBALS['ewpa_inserted'] );
}

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/create-page' )(
	array(
		'title'   => 'Admin page',
		'content' => 'x',
		'status'  => 'publish',
	)
);
ewpa_check(
	'admin_create_page_still_publishes',
	! is_wp_error( $result ) && 'publish' === $GLOBALS['ewpa_posts'][ $result['page_id'] ]->post_status
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/create-page' )(
	array(
		'title'   => 'Future page',
		'content' => 'x',
		'status'  => 'future',
	)
);
ewpa_check( 'create_page_still_turns_future_into_a_draft', ! is_wp_error( $result ) && 'draft' === $result['status'] );

/*
 * ==========================================================================
 * T1.4 — ewpa/create-cpt-item and ewpa/update-cpt-item
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'status'    => 'publish',
	)
);
ewpa_check( 'create_cpt_refuses_publish_without_the_types_publish_capability', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'create_cpt_does_not_insert_when_publish_is_refused', array() === $GLOBALS['ewpa_inserted'] );

// 'future' is not part of this ability's status enum, so it is not a case here.
foreach ( array( 'private' ) as $refused_status ) {
	ewpa_reset();
	$result = ewpa_callback( 'ewpa/create-cpt-item' )(
		array(
			'post_type' => 'courses',
			'title'     => 'Course',
			'status'    => $refused_status,
		)
	);
	ewpa_check( 'create_cpt_refuses_' . $refused_status . '_without_the_types_publish_capability', ewpa_is_error( $result, 'forbidden' ) );
}

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'status'    => 'pending',
	)
);
ewpa_check(
	'create_cpt_allows_pending_without_publish_capability',
	! is_wp_error( $result ) && 'pending' === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_status
);

// A global publish_posts must not publish a type that has its own capability.
ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'publish_posts' ) );
$result               = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'status'    => 'publish',
	)
);
ewpa_check( 'create_cpt_checks_the_types_own_publish_capability', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'publish_courses' ) );
$result               = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'status'    => 'publish',
	)
);
ewpa_check(
	'create_cpt_allows_publish_with_the_types_capability',
	! is_wp_error( $result ) && 'publish' === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_status
);

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'author_id' => 3,
	)
);
ewpa_check( 'create_cpt_refuses_other_author_without_edit_others', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'author_id' => 999,
	)
);
ewpa_check( 'create_cpt_rejects_author_that_does_not_exist', ewpa_is_error( $result, 'invalid_author' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type'   => 'courses',
		'title'       => 'Child',
		'post_parent' => 110,
	)
);
ewpa_check( 'create_cpt_refuses_parent_the_user_cannot_edit', ewpa_is_error( $result, 'invalid_parent' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type'   => 'courses',
		'title'       => 'Child',
		'post_parent' => 999,
	)
);
ewpa_check( 'create_cpt_refuses_missing_parent', ewpa_is_error( $result, 'invalid_parent' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type'   => 'courses',
		'title'       => 'Child',
		'post_parent' => 111,
	)
);
ewpa_check(
	'create_cpt_allows_parent_the_user_can_edit',
	! is_wp_error( $result ) && 111 === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_parent
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type'   => 'courses',
		'title'       => 'Admin item',
		'status'      => 'publish',
		'author_id'   => 3,
		'post_parent' => 110,
	)
);
ewpa_check(
	'admin_create_cpt_keeps_status_author_and_parent',
	! is_wp_error( $result )
		&& 'publish' === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_status
		&& 3 === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_author
		&& 110 === $GLOBALS['ewpa_posts'][ $result['post_id'] ]->post_parent
);

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'status'  => 'publish',
	)
);
ewpa_check( 'update_cpt_refuses_publish_without_the_types_capability', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'update_cpt_leaves_status_untouched_when_refused', 'draft' === $GLOBALS['ewpa_posts'][111]->post_status );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'publish_posts' ) );
$result               = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'status'  => 'publish',
	)
);
ewpa_check( 'update_cpt_ignores_a_global_publish_capability', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'publish_courses' ) );
$result               = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'status'  => 'publish',
	)
);
ewpa_check(
	'update_cpt_allows_publish_with_the_types_capability',
	! is_wp_error( $result ) && 'publish' === $GLOBALS['ewpa_posts'][111]->post_status
);

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id'     => 111,
		'post_parent' => 110,
	)
);
ewpa_check( 'update_cpt_refuses_parent_the_user_cannot_edit', ewpa_is_error( $result, 'invalid_parent' ) );
ewpa_check( 'update_cpt_leaves_parent_untouched_when_refused', 0 === $GLOBALS['ewpa_posts'][111]->post_parent );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id'     => 111,
		'status'      => 'publish',
		'post_parent' => 110,
		'title'       => 'Admin edit',
	)
);
ewpa_check(
	'admin_update_cpt_publishes_and_reparents',
	! is_wp_error( $result )
		&& 'publish' === $GLOBALS['ewpa_posts'][111]->post_status
		&& 110 === $GLOBALS['ewpa_posts'][111]->post_parent
		&& 'Admin edit' === $GLOBALS['ewpa_posts'][111]->post_title
);

/*
 * ==========================================================================
 * T1.6 — ewpa/tec-update-event
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/tec-update-event' )(
	array(
		'event_id' => 200,
		'title'    => 'Hijacked',
	)
);
ewpa_check( 'tec_update_refuses_event_the_user_cannot_edit', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'tec_update_leaves_title_untouched_when_refused', 'Post 200' === $GLOBALS['ewpa_posts'][200]->post_title );

ewpa_reset();
$result = ewpa_callback( 'ewpa/tec-update-event' )(
	array(
		'event_id' => 201,
		'status'   => 'publish',
	)
);
ewpa_check( 'tec_update_refuses_publish_without_capability', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'tec_update_leaves_status_untouched_when_refused', 'draft' === $GLOBALS['ewpa_posts'][201]->post_status );

ewpa_reset();
$result = ewpa_callback( 'ewpa/tec-update-event' )(
	array(
		'event_id' => 201,
		'title'    => 'Own event',
		'status'   => 'draft',
	)
);
ewpa_check(
	'tec_update_allows_own_event_without_publishing',
	! is_wp_error( $result ) && 'Own event' === $GLOBALS['ewpa_posts'][201]->post_title
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/tec-update-event' )(
	array(
		'event_id' => 200,
		'title'    => 'Admin edit',
		'status'   => 'publish',
	)
);
ewpa_check(
	'admin_tec_update_edits_and_publishes',
	! is_wp_error( $result ) && 'publish' === $GLOBALS['ewpa_posts'][200]->post_status && 'Admin edit' === $GLOBALS['ewpa_posts'][200]->post_title
);

/*
 * ==========================================================================
 * T2.1 — get-posts, get-pages, get-cpt-items
 * ==========================================================================
 */

foreach ( array( 'draft', 'private', 'any', 'trash' ) as $status ) {
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read' );
	$result               = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => $status ) ) );
	ewpa_check( 'get_posts_refuses_' . $status . '_without_editing_capability', ewpa_is_error( $result, 'forbidden' ) );
}

ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read' );
$result               = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input() );
ewpa_check( 'get_posts_still_lists_published_for_a_reader', array( 101 ) === ewpa_ids( $result ) );
ewpa_check( 'get_posts_asks_wordpress_for_readable_posts_only', 'readable' === ( ewpa_last_get_posts_args()['perm'] ?? '' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'any' ) ) );
ewpa_check( 'get_posts_hides_other_authors_drafts_from_a_contributor', array( 101, 102 ) === ewpa_ids( $result ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'any' ) ) );
ewpa_check( 'admin_get_posts_lists_every_status', array( 100, 101, 102 ) === ewpa_ids( $result ) );
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'draft' ) ) );
ewpa_check( 'admin_get_posts_lists_drafts', array( 100, 102 ) === ewpa_ids( $result ) );

// Meta filter: lets a publishing agent find the post a previous attempt created.
$ewpa_seed_run_meta = function (): void {
	$GLOBALS['ewpa_meta'][100]['pdc_run_id'] = 'run-1';
	$GLOBALS['ewpa_meta'][101]['pdc_run_id'] = 'run-2';
	$GLOBALS['ewpa_meta'][102]['pdc_run_id'] = 'run-1';
	$GLOBALS['ewpa_meta'][100]['_internal']  = 'x';
};

ewpa_reset();
ewpa_become_admin();
$ewpa_seed_run_meta();
$result = ewpa_callback( 'ewpa/get-posts' )(
	ewpa_list_input(
		array(
			'status'     => 'any',
			'meta_key'   => 'pdc_run_id',
			'meta_value' => 'run-1',
		)
	)
);
ewpa_check( 'get_posts_filters_by_meta_key_and_value', array( 100, 102 ) === ewpa_ids( $result ) );
ewpa_check(
	'get_posts_passes_meta_filter_to_wordpress',
	'pdc_run_id' === ( ewpa_last_get_posts_args()['meta_key'] ?? null ) && 'run-1' === ( ewpa_last_get_posts_args()['meta_value'] ?? null )
);

ewpa_reset();
ewpa_become_admin();
$ewpa_seed_run_meta();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'any', 'meta_key' => 'pdc_run_id' ) ) );
ewpa_check( 'get_posts_filters_by_meta_key_only', array( 100, 101, 102 ) === ewpa_ids( $result ) );
ewpa_check( 'get_posts_meta_key_only_sends_no_meta_value', ! array_key_exists( 'meta_value', ewpa_last_get_posts_args() ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'meta_value' => 'run-1' ) ) );
ewpa_check( 'get_posts_refuses_meta_value_without_meta_key', ewpa_is_error( $result, 'invalid_meta_filter' ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read' );
$ewpa_seed_run_meta();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'meta_key' => 'pdc_run_id', 'meta_value' => 'run-2' ) ) );
ewpa_check( 'get_posts_meta_filter_needs_an_editing_capability', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$ewpa_seed_run_meta();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'any', 'meta_key' => '_internal' ) ) );
ewpa_check( 'get_posts_meta_filter_refuses_protected_key_for_non_admin', ewpa_is_error( $result, 'protected_meta' ) );

ewpa_reset();
ewpa_become_admin();
$ewpa_seed_run_meta();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'any', 'meta_key' => '_internal' ) ) );
ewpa_check( 'admin_get_posts_meta_filter_allows_protected_key', array( 100 ) === ewpa_ids( $result ) );

ewpa_reset();
$ewpa_seed_run_meta();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'any', 'meta_key' => 'pdc_run_id', 'meta_value' => 'run-1' ) ) );
ewpa_check( 'get_posts_meta_filter_still_hides_other_authors_drafts', array( 102 ) === ewpa_ids( $result ) );

ewpa_reset();
ewpa_become_admin();
ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input() );
ewpa_check(
	'get_posts_without_meta_filter_sends_no_meta_args',
	! array_key_exists( 'meta_key', ewpa_last_get_posts_args() ) && ! array_key_exists( 'meta_value', ewpa_last_get_posts_args() )
);

foreach ( array( 'draft', 'private', 'any' ) as $status ) {
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read' );
	$result               = ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input( array( 'status' => $status ) ) );
	ewpa_check( 'get_pages_refuses_' . $status . '_without_editing_capability', ewpa_is_error( $result, 'forbidden' ) );
}

ewpa_reset();
$result = ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input( array( 'status' => 'draft' ) ) );
ewpa_check( 'get_pages_refuses_drafts_to_a_user_who_cannot_edit_pages', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read' );
$result               = ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input() );
ewpa_check( 'get_pages_still_lists_published_for_a_reader', array( 131 ) === ewpa_ids( $result ) );
ewpa_check( 'get_pages_asks_wordpress_for_readable_pages_only', 'readable' === ( ewpa_last_get_posts_args()['perm'] ?? '' ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input( array( 'status' => 'any' ) ) );
ewpa_check( 'admin_get_pages_lists_every_status', array( 130, 131 ) === ewpa_ids( $result ) );

// Pagination: past the 100-page cap, the next pages are reached with "page".
ewpa_reset();
ewpa_become_admin();
ewpa_callback( 'ewpa/get-pages' )(
	ewpa_list_input(
		array(
			'numberposts' => 100,
			'page'        => 3,
		)
	)
);
ewpa_check( 'get_pages_requests_the_given_page', 3 === ( ewpa_last_get_posts_args()['paged'] ?? null ) );
ewpa_check( 'get_pages_keeps_the_page_size_while_paging', 100 === ( ewpa_last_get_posts_args()['numberposts'] ?? null ) );
// Pages share menu_order 0 by default; without a unique tiebreaker MySQL may repeat or skip rows across pages.
ewpa_check(
	'get_pages_orders_by_menu_order_then_id_for_stable_paging',
	array(
		'menu_order' => 'ASC',
		'ID'         => 'ASC',
	) === ( ewpa_last_get_posts_args()['orderby'] ?? null )
);

ewpa_reset();
ewpa_become_admin();
ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input() );
ewpa_check( 'get_pages_defaults_to_the_first_page', 1 === ( ewpa_last_get_posts_args()['paged'] ?? null ) );

foreach ( array( 0, -2, 'abc' ) as $bad_page ) {
	ewpa_reset();
	ewpa_become_admin();
	ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input( array( 'page' => $bad_page ) ) );
	$requested_page = ewpa_last_get_posts_args()['paged'] ?? null;
	ewpa_check( 'get_pages_treats_an_invalid_page_as_the_first_' . $bad_page, 1 === $requested_page );
}

ewpa_reset();
ewpa_become_admin();
ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input( array( 'numberposts' => 500 ) ) );
ewpa_check( 'get_pages_still_caps_the_page_size_at_100', 100 === ( ewpa_last_get_posts_args()['numberposts'] ?? null ) );

foreach ( array( 'draft', 'private', 'any' ) as $status ) {
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read' );
	$result               = ewpa_callback( 'ewpa/get-cpt-items' )(
		array(
			'post_type' => 'courses',
			'order'     => 'DESC',
			'status'    => $status,
		)
	);
	ewpa_check( 'get_cpt_items_refuses_' . $status . '_without_editing_capability', ewpa_is_error( $result, 'forbidden' ) );
}

ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read' );
$result               = ewpa_callback( 'ewpa/get-cpt-items' )( array( 'post_type' => 'courses', 'order' => 'DESC' ) );
ewpa_check( 'get_cpt_items_still_lists_published_for_a_reader', ! is_wp_error( $result ) && array( 110 ) === ewpa_ids( $result ) );
ewpa_check( 'get_cpt_items_asks_wordpress_for_readable_items_only', 'readable' === ( ewpa_last_get_posts_args()['perm'] ?? '' ) );

ewpa_reset();
ewpa_callback( 'ewpa/get-cpt-items' )(
	array(
		'post_type' => 'courses',
		'order'     => 'DESC',
		'status'    => 'not-a-status',
	)
);
ewpa_check( 'get_cpt_items_refuses_an_unknown_status_instead_of_resolving_it_to_publish', array() === $GLOBALS['ewpa_get_posts_args'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/get-cpt-items' )(
	array(
		'post_type' => 'courses',
		'order'     => 'DESC',
		'status'    => 'any',
	)
);
ewpa_check( 'get_cpt_items_hides_other_authors_drafts_from_an_editor_of_the_type', array( 110, 111 ) === ewpa_ids( $result ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-cpt-items' )(
	array(
		'post_type' => 'courses',
		'order'     => 'DESC',
		'status'    => 'any',
	)
);
ewpa_check( 'admin_get_cpt_items_lists_every_status', array( 110, 111, 112 ) === ewpa_ids( $result ) );
$result = ewpa_callback( 'ewpa/get-cpt-items' )( array( 'post_type' => 'courses', 'order' => 'DESC' ) );
ewpa_check( 'admin_get_cpt_items_lists_published_by_default', array( 110 ) === ewpa_ids( $result ) );

/*
 * ==========================================================================
 * T2.2 — tutor-get-user-progress and tutor-get-quiz-results
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/tutor-get-user-progress' )(
	array(
		'user_id'   => 3,
		'course_id' => 110,
	)
);
ewpa_check( 'tutor_progress_refuses_another_students_record_to_an_editor', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/tutor-get-user-progress' )(
	array(
		'user_id'   => 2,
		'course_id' => 110,
	)
);
ewpa_check( 'tutor_progress_allows_reading_ones_own_record', ! is_wp_error( $result ) && 40 === $result['completed_percent'] );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/tutor-get-user-progress' )(
	array(
		'user_id'   => 3,
		'course_id' => 110,
	)
);
ewpa_check( 'admin_tutor_progress_reads_any_student', ! is_wp_error( $result ) && 40 === $result['completed_percent'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/tutor-get-quiz-results' )( array( 'user_id' => 3 ) );
ewpa_check( 'tutor_quiz_results_refuse_another_students_record_to_an_editor', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/tutor-get-quiz-results' )( array( 'user_id' => 2 ) );
ewpa_check( 'tutor_quiz_results_allow_reading_ones_own_record', ! is_wp_error( $result ) && 1 === $result['total'] );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/tutor-get-quiz-results' )( array( 'user_id' => 3 ) );
ewpa_check( 'admin_tutor_quiz_results_read_any_student', ! is_wp_error( $result ) && 1 === $result['total'] );

/*
 * ==========================================================================
 * T2.3 — tec-get-event and ld-get-course
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/tec-get-event' )( array( 'event_id' => 200 ) );
ewpa_check( 'tec_get_event_refuses_a_draft_the_user_cannot_read', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/tec-get-event' )( array( 'event_id' => 201 ) );
ewpa_check( 'tec_get_event_allows_ones_own_draft', ! is_wp_error( $result ) && 201 === $result['id'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/tec-get-event' )( array( 'event_id' => 202 ) );
ewpa_check( 'tec_get_event_allows_a_published_event', ! is_wp_error( $result ) && 202 === $result['id'] );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/tec-get-event' )( array( 'event_id' => 200 ) );
ewpa_check( 'admin_tec_get_event_reads_any_event', ! is_wp_error( $result ) && 200 === $result['id'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/ld-get-course' )( array( 'course_id' => 120 ) );
ewpa_check( 'ld_get_course_refuses_a_draft_the_user_cannot_read', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/ld-get-course' )( array( 'course_id' => 121 ) );
ewpa_check( 'ld_get_course_allows_a_published_course', ! is_wp_error( $result ) && 121 === $result['id'] );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/ld-get-course' )( array( 'course_id' => 120 ) );
ewpa_check( 'admin_ld_get_course_reads_any_course', ! is_wp_error( $result ) && 120 === $result['id'] );

/*
 * ==========================================================================
 * T2.4 — SEO readers
 * ==========================================================================
 */

foreach ( array( 'ewpa/get-rankmath', 'ewpa/get-seopress', 'ewpa/yoast-get-seo' ) as $ability ) {
	$slug = str_replace( '/', '_', $ability );

	ewpa_reset();
	$permission = ewpa_callback_permission( $ability, array( 'post_id' => 100 ) );
	ewpa_check( $slug . '_refuses_a_post_the_user_cannot_edit', ewpa_is_error( $permission, 'forbidden' ) );

	ewpa_reset();
	$permission = ewpa_callback_permission( $ability, array( 'post_id' => 102 ) );
	ewpa_check( $slug . '_allows_a_post_the_user_can_edit', true === $permission );

	ewpa_reset();
	ewpa_become_admin();
	$permission = ewpa_callback_permission( $ability, array( 'post_id' => 100 ) );
	ewpa_check( 'admin_' . $slug . '_reads_any_post', true === $permission );
}

/*
 * ==========================================================================
 * T2.5 — upload-image
 * ==========================================================================
 */

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'upload_files' ) );
$result               = ewpa_callback( 'ewpa/upload-image' )(
	array(
		'url'     => 'https://cdn.example.test/pic.jpg',
		'post_id' => 100,
	)
);
ewpa_check( 'upload_image_refuses_attaching_to_a_post_the_user_cannot_edit', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'upload_image_downloads_nothing_when_refused', array() === $GLOBALS['ewpa_downloads'] );
ewpa_check( 'upload_image_sets_no_thumbnail_when_refused', array() === $GLOBALS['ewpa_thumbnails'] );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'upload_files' ) );
$result               = ewpa_callback( 'ewpa/upload-image' )(
	array(
		'url'     => 'https://cdn.example.test/pic.jpg',
		'post_id' => 102,
	)
);
ewpa_check( 'upload_image_allows_attaching_to_an_own_post', ! is_wp_error( $result ) && isset( $GLOBALS['ewpa_thumbnails'][102] ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'upload_files' ) );
$result               = ewpa_callback( 'ewpa/upload-image' )( array( 'url' => 'https://cdn.example.test/pic.jpg' ) );
ewpa_check( 'upload_image_without_a_post_still_works', ! is_wp_error( $result ) && array() === $GLOBALS['ewpa_thumbnails'] );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/upload-image' )(
	array(
		'url'     => 'https://cdn.example.test/pic.jpg',
		'post_id' => 100,
	)
);
ewpa_check( 'admin_upload_image_attaches_to_any_post', ! is_wp_error( $result ) && isset( $GLOBALS['ewpa_thumbnails'][100] ) );

/*
 * ==========================================================================
 * T2.6 — get-cpt-item protected meta
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/get-cpt-item' )( array( 'post_id' => 110 ) );
ewpa_check(
	'get_cpt_item_gives_a_reader_the_public_meta',
	! is_wp_error( $result ) && 'Public subtitle' === ( $result['meta']['subtitle'] ?? '' )
);
ewpa_check(
	'get_cpt_item_hides_protected_meta_from_a_reader',
	! is_wp_error( $result ) && ! array_key_exists( '_internal_secret', $result['meta'] )
);

ewpa_reset();
$result = ewpa_callback( 'ewpa/get-cpt-item' )( array( 'post_id' => 111 ) );
ewpa_check(
	'get_cpt_item_keeps_protected_meta_for_a_user_who_can_edit_the_item',
	! is_wp_error( $result ) && 'Own protected value' === ( $result['meta']['_internal_secret'] ?? '' )
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-cpt-item' )( array( 'post_id' => 110 ) );
ewpa_check(
	'admin_get_cpt_item_keeps_protected_meta',
	! is_wp_error( $result ) && 'Protected value' === ( $result['meta']['_internal_secret'] ?? '' ) && 'Public subtitle' === ( $result['meta']['subtitle'] ?? '' )
);

/*
 * ==========================================================================
 * T2.7 — get-accessibility-snapshot
 * ==========================================================================
 */

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'upload_files' ) );
ewpa_callback( 'ewpa/get-accessibility-snapshot' )( array() );
$limited = array_filter(
	$GLOBALS['ewpa_wp_query_args'],
	function ( $args ) {
		return 2 === ( $args['author'] ?? null );
	}
);
ewpa_check( 'accessibility_snapshot_limits_both_queries_to_own_uploads_without_edit_others', 2 === count( $GLOBALS['ewpa_wp_query_args'] ) && 2 === count( $limited ) );

ewpa_reset();
$GLOBALS['ewpa_caps'] = array_merge( ewpa_contributor_caps(), array( 'upload_files', 'edit_others_posts' ) );
ewpa_callback( 'ewpa/get-accessibility-snapshot' )( array() );
$limited = array_filter(
	$GLOBALS['ewpa_wp_query_args'],
	function ( $args ) {
		return isset( $args['author'] );
	}
);
ewpa_check( 'accessibility_snapshot_lists_every_attachment_with_edit_others', 2 === count( $GLOBALS['ewpa_wp_query_args'] ) && array() === $limited );

ewpa_reset();
ewpa_become_admin();
$result  = ewpa_callback( 'ewpa/get-accessibility-snapshot' )( array() );
$limited = array_filter(
	$GLOBALS['ewpa_wp_query_args'],
	function ( $args ) {
		return isset( $args['author'] );
	}
);
ewpa_check(
	'admin_accessibility_snapshot_lists_every_attachment',
	array() === $limited && 2 === $result['total_images'] && 2 === count( $result['missing_alt_items'] )
);

/*
 * ==========================================================================
 * Part A — listing statuses come from the registry, not from a fixed list
 * ==========================================================================
 */

/**
 * Registers a custom post status the way WooCommerce or any plugin would.
 *
 * @param string $status Status slug.
 */
function ewpa_register_status( string $status ): void {
	$GLOBALS['ewpa_post_stati'][ $status ] = $status;
}

/**
 * Adds posts in a custom status: 113 own and 114 foreign courses, 103 own and
 * 104 foreign posts, 132 foreign page.
 */
function ewpa_add_custom_status_posts(): void {
	$GLOBALS['ewpa_posts'][113] = ewpa_fake_post( 113, 'courses', 2, 'wc-processing' );
	$GLOBALS['ewpa_posts'][114] = ewpa_fake_post( 114, 'courses', 3, 'wc-processing' );
	$GLOBALS['ewpa_posts'][103] = ewpa_fake_post( 103, 'post', 2, 'wc-processing' );
	$GLOBALS['ewpa_posts'][104] = ewpa_fake_post( 104, 'post', 3, 'wc-processing' );
	$GLOBALS['ewpa_posts'][132] = ewpa_fake_post( 132, 'page', 3, 'wc-processing' );
}

/**
 * Builds the input of get-cpt-items for the courses type.
 *
 * @param string $status Requested status.
 * @return array
 */
function ewpa_cpt_list_input( string $status ): array {
	return array(
		'post_type' => 'courses',
		'status'    => $status,
		'order'     => 'DESC',
		'orderby'   => 'date',
	);
}

ewpa_reset();
ewpa_add_custom_status_posts();
$result = ewpa_callback( 'ewpa/get-cpt-items' )( ewpa_cpt_list_input( 'wc-processing' ) );
ewpa_check( 'get_cpt_items_refuses_an_unregistered_status_with_an_error', ewpa_is_error( $result, 'invalid_status' ) );
ewpa_check( 'get_cpt_items_does_not_query_for_an_unregistered_status', array() === $GLOBALS['ewpa_get_posts_args'] );

ewpa_reset();
ewpa_add_custom_status_posts();
ewpa_register_status( 'wc-processing' );
$result = ewpa_callback( 'ewpa/get-cpt-items' )( ewpa_cpt_list_input( 'wc-processing' ) );
ewpa_check( 'get_cpt_items_accepts_a_registered_custom_status', ! is_wp_error( $result ) && 'wc-processing' === ( ewpa_last_get_posts_args()['post_status'] ?? '' ) );
ewpa_check( 'get_cpt_items_custom_status_keeps_the_per_post_filter', array( 113 ) === ewpa_ids( $result ) );

ewpa_reset();
ewpa_add_custom_status_posts();
ewpa_register_status( 'wc-processing' );
$GLOBALS['ewpa_caps'] = array( 'read' );
$result               = ewpa_callback( 'ewpa/get-cpt-items' )( ewpa_cpt_list_input( 'wc-processing' ) );
ewpa_check( 'get_cpt_items_custom_status_still_needs_the_editing_capability', ewpa_is_error( $result, 'forbidden' ) );

ewpa_reset();
ewpa_add_custom_status_posts();
ewpa_register_status( 'wc-processing' );
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-cpt-items' )( ewpa_cpt_list_input( 'wc-processing' ) );
ewpa_check( 'admin_get_cpt_items_lists_a_registered_custom_status', array( 113, 114 ) === ewpa_ids( $result ) );
$result = ewpa_callback( 'ewpa/get-cpt-items' )( ewpa_cpt_list_input( 'trash' ) );
ewpa_check( 'admin_get_cpt_items_still_accepts_standard_statuses', ! is_wp_error( $result ) );
$result = ewpa_callback( 'ewpa/get-cpt-items' )( ewpa_cpt_list_input( 'any' ) );
ewpa_check( 'admin_get_cpt_items_still_accepts_any', ! is_wp_error( $result ) && 'any' === ( ewpa_last_get_posts_args()['post_status'] ?? '' ) );
$result = ewpa_callback( 'ewpa/get-cpt-items' )( ewpa_cpt_list_input( 'bogus' ) );
ewpa_check( 'admin_get_cpt_items_refuses_an_unregistered_status', ewpa_is_error( $result, 'invalid_status' ) );

ewpa_reset();
ewpa_add_custom_status_posts();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'wc-processing' ) ) );
ewpa_check( 'get_posts_refuses_an_unregistered_status_with_an_error', ewpa_is_error( $result, 'invalid_status' ) );
ewpa_register_status( 'wc-processing' );
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'wc-processing' ) ) );
ewpa_check( 'get_posts_accepts_a_registered_custom_status_and_filters_per_post', ! is_wp_error( $result ) && array( 103 ) === ewpa_ids( $result ) );
$GLOBALS['ewpa_caps'] = array( 'read' );
$result               = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'wc-processing' ) ) );
ewpa_check( 'get_posts_custom_status_still_needs_the_editing_capability', ewpa_is_error( $result, 'forbidden' ) );
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-posts' )( ewpa_list_input( array( 'status' => 'wc-processing' ) ) );
ewpa_check( 'admin_get_posts_lists_a_registered_custom_status', array( 103, 104 ) === ewpa_ids( $result ) );

ewpa_reset();
ewpa_add_custom_status_posts();
$result = ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input( array( 'status' => 'wc-processing' ) ) );
ewpa_check( 'get_pages_refuses_an_unregistered_status_with_an_error', ewpa_is_error( $result, 'invalid_status' ) );
ewpa_register_status( 'wc-processing' );
$GLOBALS['ewpa_caps'] = array( 'read' );
$result               = ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input( array( 'status' => 'wc-processing' ) ) );
ewpa_check( 'get_pages_custom_status_still_needs_the_editing_capability', ewpa_is_error( $result, 'forbidden' ) );
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-pages' )( ewpa_list_input( array( 'status' => 'wc-processing' ) ) );
ewpa_check( 'admin_get_pages_lists_a_registered_custom_status', array( 132 ) === ewpa_ids( $result ) );

foreach ( array( 'ewpa/get-posts', 'ewpa/get-pages', 'ewpa/get-cpt-items' ) as $ability ) {
	$status_schema = $GLOBALS['ewpa_registered'][ $ability ]['input_schema']['properties']['status'];
	ewpa_check( 'schema_of_' . $ability . '_does_not_promise_a_fixed_status_list', ! isset( $status_schema['enum'] ) );
}

/*
 * ==========================================================================
 * T3.2 — no PHP notices when optional input is absent
 * ==========================================================================
 */

/**
 * Runs a callback and returns the warnings and notices it raised.
 *
 * @param callable $callback Code to run.
 * @return string[]
 */
function ewpa_collect_notices( callable $callback ): array {
	$notices = array();
	set_error_handler(
		function ( $errno, $errstr ) use ( &$notices ) {
			$notices[] = $errstr;
			return true;
		}
	);
	try {
		$callback();
	} catch ( Throwable $e ) {
		$notices[] = 'Uncaught ' . get_class( $e ) . ': ' . $e->getMessage();
	}
	restore_error_handler();
	return $notices;
}

ewpa_reset();
ewpa_become_admin();
$notices = ewpa_collect_notices(
	function () {
		ewpa_callback( 'ewpa/get-posts' )( array() );
	}
);
ewpa_check( 'get_posts_emits_no_notice_without_optional_input', array() === $notices );

$notices = ewpa_collect_notices(
	function () {
		ewpa_callback( 'ewpa/get-pages' )( array() );
	}
);
ewpa_check( 'get_pages_emits_no_notice_without_optional_input', array() === $notices );

$notices = ewpa_collect_notices(
	function () {
		ewpa_callback( 'ewpa/get-cpt-items' )( array( 'post_type' => 'courses' ) );
	}
);
ewpa_check( 'get_cpt_items_emits_no_notice_without_optional_input', array() === $notices );

$notices = ewpa_collect_notices(
	function () {
		ewpa_callback( 'ewpa/get-cpt-items' )(
			array(
				'post_type' => 'courses',
				'tax_query' => array(
					array(
						'taxonomy' => 'genre',
						'terms'    => array( 'drama' ),
					),
				),
			)
		);
	}
);
ewpa_check( 'get_cpt_items_emits_no_notice_for_a_tax_query_without_field_or_operator', array() === $notices );

$notices = ewpa_collect_notices(
	function () {
		ewpa_callback( 'ewpa/get-comments' )( array() );
	}
);
ewpa_check( 'get_comments_emits_no_notice_without_optional_input', array() === $notices );

$notices = ewpa_collect_notices(
	function () {
		ewpa_callback( 'ewpa/create-page' )(
			array(
				'title'   => 'Page',
				'content' => 'Body',
			)
		);
	}
);
ewpa_check( 'create_page_emits_no_notice_without_a_status', array() === $notices );
ewpa_check( 'create_page_still_defaults_to_draft', 'draft' === ( end( $GLOBALS['ewpa_inserted'] )['post_status'] ?? '' ) );

ewpa_reset();
ewpa_become_admin();
ewpa_callback( 'ewpa/get-posts' )(
	array(
		'status'  => 'publish',
		'orderby' => 'title',
		'order'   => 'ASC',
	)
);
$args = ewpa_last_get_posts_args();
ewpa_check( 'get_posts_still_honours_a_valid_orderby_and_order', 'title' === $args['orderby'] && 'ASC' === $args['order'] );
ewpa_callback( 'ewpa/get-posts' )(
	array(
		'status'  => 'publish',
		'orderby' => 'bogus',
		'order'   => 'sideways',
	)
);
$args = ewpa_last_get_posts_args();
ewpa_check( 'get_posts_still_falls_back_on_an_invalid_orderby_and_order', 'date' === $args['orderby'] && 'DESC' === $args['order'] );

/*
 * ==========================================================================
 * T3.1 — protected meta on write
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-post-meta' )(
	array(
		'post_id'    => 102,
		'meta_key'   => '_thumbnail_id',
		'meta_value' => '5',
	)
);
ewpa_check( 'update_post_meta_refuses_a_protected_key_without_edit_post_meta', ewpa_is_error( $result, 'protected_meta' ) );
ewpa_check( 'update_post_meta_error_names_the_refused_key', is_wp_error( $result ) && false !== strpos( $result->get_error_message(), '_thumbnail_id' ) );
ewpa_check( 'update_post_meta_writes_nothing_for_a_refused_key', ! isset( $GLOBALS['ewpa_meta'][102]['_thumbnail_id'] ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-post-meta' )(
	array(
		'post_id'    => 102,
		'meta_key'   => 'subtitle',
		'meta_value' => 'Hello',
	)
);
ewpa_check( 'update_post_meta_still_writes_an_unprotected_key', ! is_wp_error( $result ) && 'Hello' === ( $GLOBALS['ewpa_meta'][102]['subtitle'] ?? '' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-post-meta' )(
	array(
		'post_id'    => 102,
		'meta_key'   => '_edit_lock',
		'meta_value' => 'x',
	)
);
ewpa_check( 'update_post_meta_keeps_the_hard_denylist', ewpa_is_error( $result, 'blocked_key' ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/update-post-meta' )(
	array(
		'post_id'    => 102,
		'meta_key'   => 'subtitle',
		'meta_value' => 'Admin',
	)
);
ewpa_check( 'admin_update_post_meta_writes_an_unprotected_key', ! is_wp_error( $result ) && 'Admin' === ( $GLOBALS['ewpa_meta'][102]['subtitle'] ?? '' ) );
$result = ewpa_callback( 'ewpa/update-post-meta' )(
	array(
		'post_id'    => 102,
		'meta_key'   => '_genesis_title',
		'meta_value' => 'SEO',
	)
);
ewpa_check( 'admin_update_post_meta_writes_a_protected_seo_key_without_a_site_grant', ! is_wp_error( $result ) && 'SEO' === ( $GLOBALS['ewpa_meta'][102]['_genesis_title'] ?? '' ) );
$result = ewpa_callback( 'ewpa/update-post-meta' )(
	array(
		'post_id'    => 102,
		'meta_key'   => '_edit_lock',
		'meta_value' => 'x',
	)
);
ewpa_check( 'admin_update_post_meta_keeps_the_hard_denylist', ewpa_is_error( $result, 'blocked_key' ) );
// A Contributor has no manage_options, so the site's own authorization is the only way in.
ewpa_reset();
$GLOBALS['ewpa_caps'][] = '_genesis_title'; // Models an auth_post_meta_{key} / register_post_meta auth_callback grant.
$result                 = ewpa_callback( 'ewpa/update-post-meta' )(
	array(
		'post_id'    => 102,
		'meta_key'   => '_genesis_title',
		'meta_value' => 'SEO',
	)
);
ewpa_check( 'contributor_update_post_meta_writes_a_protected_key_the_site_authorized', ! is_wp_error( $result ) && 'SEO' === ( $GLOBALS['ewpa_meta'][102]['_genesis_title'] ?? '' ) );

// An authorized key is still not a way around the object check.
ewpa_reset();
$GLOBALS['ewpa_caps'][] = '_genesis_title';
$result                 = ewpa_callback( 'ewpa/update-post-meta' )(
	array(
		'post_id'    => 110,
		'meta_key'   => '_genesis_title',
		'meta_value' => 'SEO',
	)
);
ewpa_check( 'contributor_update_post_meta_still_needs_edit_post_for_an_authorized_key', is_wp_error( $result ) && ! isset( $GLOBALS['ewpa_meta'][110]['_genesis_title'] ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'meta'      => array(
			'subtitle'         => 'Fine',
			'_internal_secret' => 'Nope',
		),
	)
);
ewpa_check( 'create_cpt_item_refuses_a_protected_meta_key_with_an_error', ewpa_is_error( $result, 'protected_meta' ) );
ewpa_check( 'create_cpt_item_error_names_the_refused_key', is_wp_error( $result ) && false !== strpos( $result->get_error_message(), '_internal_secret' ) );
ewpa_check( 'create_cpt_item_leaves_no_post_and_no_meta_behind_on_a_refused_key', array( 500 ) === $GLOBALS['ewpa_deleted'] && ! isset( $GLOBALS['ewpa_posts'][500] ) && ! isset( $GLOBALS['ewpa_meta'][500] ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'meta'      => array( '_edit_lock' => 'x' ),
	)
);
ewpa_check( 'create_cpt_item_refuses_a_denylisted_key_instead_of_skipping_it', ewpa_is_error( $result, 'blocked_key' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Course',
		'meta'      => array( 'subtitle' => 'Fine' ),
	)
);
ewpa_check( 'create_cpt_item_still_writes_unprotected_meta', ! is_wp_error( $result ) && 'Fine' === ( $GLOBALS['ewpa_meta'][500]['subtitle'] ?? '' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'meta'    => array( '_internal_secret' => 'Changed' ),
	)
);
ewpa_check( 'update_cpt_item_refuses_a_protected_meta_key_with_an_error', ewpa_is_error( $result, 'protected_meta' ) );
ewpa_check( 'update_cpt_item_leaves_the_protected_meta_untouched', 'Own protected value' === $GLOBALS['ewpa_meta'][111]['_internal_secret'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'title'   => 'Renamed',
		'meta'    => array( '_edit_lock' => 'x' ),
	)
);
ewpa_check( 'update_cpt_item_refuses_a_denylisted_key_instead_of_skipping_it', ewpa_is_error( $result, 'blocked_key' ) );
ewpa_check( 'update_cpt_item_does_not_update_the_post_when_a_meta_key_is_refused', 'Post 111' === $GLOBALS['ewpa_posts'][111]->post_title );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'meta'    => array( 'subtitle' => 'New' ),
	)
);
ewpa_check( 'update_cpt_item_still_writes_unprotected_meta', ! is_wp_error( $result ) && 'New' === $GLOBALS['ewpa_meta'][111]['subtitle'] );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Admin course',
		'meta'      => array( 'subtitle' => 'A' ),
	)
);
ewpa_check( 'admin_create_cpt_item_writes_unprotected_meta', ! is_wp_error( $result ) && 'A' === ( $GLOBALS['ewpa_meta'][500]['subtitle'] ?? '' ) );
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'meta'    => array( 'subtitle' => 'B' ),
	)
);
ewpa_check( 'admin_update_cpt_item_writes_unprotected_meta', ! is_wp_error( $result ) && 'B' === $GLOBALS['ewpa_meta'][111]['subtitle'] );
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'meta'    => array( '_internal_secret' => 'C' ),
	)
);
ewpa_check( 'admin_update_cpt_item_writes_a_protected_key_without_a_site_grant', ! is_wp_error( $result ) && 'C' === $GLOBALS['ewpa_meta'][111]['_internal_secret'] );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type' => 'courses',
		'title'     => 'Admin course',
		'meta'      => array( '_internal_secret' => 'D' ),
	)
);
ewpa_check( 'admin_create_cpt_item_writes_a_protected_key_without_a_site_grant', ! is_wp_error( $result ) && 'D' === ( $GLOBALS['ewpa_meta'][500]['_internal_secret'] ?? '' ) );
ewpa_check( 'admin_create_cpt_item_keeps_the_new_post', isset( $GLOBALS['ewpa_posts'][500] ) && array() === $GLOBALS['ewpa_deleted'] );

// A Contributor on their own item still needs the site's grant.
ewpa_reset();
$GLOBALS['ewpa_caps'][] = '_internal_secret';
$result                 = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id' => 111,
		'meta'    => array( '_internal_secret' => 'E' ),
	)
);
ewpa_check( 'contributor_update_cpt_item_writes_a_protected_key_the_site_authorized', ! is_wp_error( $result ) && 'E' === $GLOBALS['ewpa_meta'][111]['_internal_secret'] );

/*
 * ==========================================================================
 * T3.3 — third-party denylist must not drop entries that were not offered
 * ==========================================================================
 */

ewpa_check( 'tp_merge_functions_exist', function_exists( 'ewpa_tp_merge_disabled' ) && function_exists( 'ewpa_tp_save_submission' ) );

if ( function_exists( 'ewpa_tp_merge_disabled' ) ) {
	$merged = ewpa_tp_merge_disabled( array( 'a/x', 'b/y' ), array( 'a/x' ), array( 'a/x' ) );
	ewpa_check( 'tp_merge_keeps_a_disabled_entry_that_was_not_offered', in_array( 'b/y', $merged, true ) );
	ewpa_check( 'tp_merge_re_enables_an_offered_entry_that_was_checked', ! in_array( 'a/x', $merged, true ) );

	$merged = ewpa_tp_merge_disabled( array(), array( 'a/x', 'a/z' ), array( 'a/x' ) );
	ewpa_check( 'tp_merge_disables_an_offered_entry_that_was_unchecked', array( 'a/z' ) === $merged );

	$merged = ewpa_tp_merge_disabled( array( 'a/z' ), array( 'a/z' ), array( 'a/z' ) );
	ewpa_check( 'tp_merge_empties_the_list_when_everything_offered_is_checked', array() === $merged );

	$merged = ewpa_tp_merge_disabled( array( 'a/z', 'a/z' ), array( 'a/z' ), array() );
	ewpa_check( 'tp_merge_does_not_duplicate_entries', array( 'a/z' ) === $merged );
}

if ( function_exists( 'ewpa_tp_save_submission' ) ) {
	$tp_info = array(
		'label'    => 'Label',
		'desc'     => '',
		'category' => 'c',
	);

	// Disabled earlier, then absent from the snapshot (its plugin was inactive when the page rendered).
	ewpa_reset();
	$GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'] = array( 'gone/ability' );
	$GLOBALS['ewpa_options']['ewpa_thirdparty_seen']     = array( 'a/x' => $tp_info );
	ewpa_tp_save_submission( array( 'a/x' ), array( 'a/x' ) );
	ewpa_check( 'tp_save_keeps_a_disabled_ability_absent_from_the_snapshot', array( 'gone/ability' ) === $GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'] );

	ewpa_reset();
	$GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'] = array( 'a/x' );
	$GLOBALS['ewpa_options']['ewpa_thirdparty_seen']     = array();
	ewpa_tp_save_submission( array(), array() );
	ewpa_check( 'tp_save_keeps_the_denylist_when_the_snapshot_is_empty', array( 'a/x' ) === $GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'] );

	ewpa_reset();
	$GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'] = array( 'a/x' );
	$GLOBALS['ewpa_options']['ewpa_thirdparty_seen']     = array(
		'a/x' => $tp_info,
		'a/y' => $tp_info,
	);
	ewpa_tp_save_submission( null, array( 'a/x' ) );
	ewpa_check( 'tp_save_without_an_offered_list_falls_back_to_the_snapshot', array( 'a/y' ) === $GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'] );

	// The form marker is present but no third-party plugin was active, so the form offered
	// nothing and the submission decides nothing. Without the marker this reached the null
	// path instead and disabled every ability in the snapshot.
	ewpa_reset();
	$GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'] = array( 'a/x' );
	$GLOBALS['ewpa_options']['ewpa_thirdparty_seen']     = array(
		'a/x' => $tp_info,
		'a/y' => $tp_info,
	);
	ewpa_tp_save_submission( array(), array() );
	ewpa_check( 'tp_save_with_an_empty_offered_list_leaves_the_denylist_untouched', array( 'a/x' ) === $GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'] );
	ewpa_check( 'tp_save_with_an_empty_offered_list_does_not_disable_the_snapshot', ! in_array( 'a/y', $GLOBALS['ewpa_options']['ewpa_thirdparty_disabled'], true ) );
}

/*
 * ==========================================================================
 * T3.4 — creating a term by name needs edit_terms
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/assign-post-terms' )(
	array(
		'post_id'  => 102,
		'taxonomy' => 'genre',
		'terms'    => array( 'brand-new' ),
	)
);
ewpa_check( 'assign_post_terms_refuses_to_create_a_term_without_edit_terms', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'assign_post_terms_error_names_the_term', is_wp_error( $result ) && false !== strpos( $result->get_error_message(), 'brand-new' ) );
ewpa_check( 'assign_post_terms_assigns_nothing_when_a_term_would_be_created', array() === $GLOBALS['ewpa_set_terms'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/assign-post-terms' )(
	array(
		'post_id'  => 102,
		'taxonomy' => 'genre',
		'terms'    => array( 'drama', 'brand-new' ),
	)
);
ewpa_check( 'assign_post_terms_refuses_the_whole_request_when_one_term_is_new', ewpa_is_error( $result, 'forbidden' ) && array() === $GLOBALS['ewpa_set_terms'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/assign-post-terms' )(
	array(
		'post_id'  => 102,
		'taxonomy' => 'genre',
		'terms'    => array( 'drama', 7 ),
	)
);
ewpa_check( 'assign_post_terms_still_assigns_existing_terms_with_assign_terms_only', ! is_wp_error( $result ) && 1 === count( $GLOBALS['ewpa_set_terms'] ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/assign-post-terms' )(
	array(
		'post_id'  => 102,
		'taxonomy' => 'genre',
		'terms'    => array( 'brand-new' ),
	)
);
ewpa_check( 'admin_assign_post_terms_creates_a_new_term', ! is_wp_error( $result ) && array( 'brand-new' ) === ( $GLOBALS['ewpa_set_terms'][0][1] ?? null ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/assign-cpt-terms' )(
	array(
		'post_id'  => 111,
		'taxonomy' => 'genre',
		'terms'    => array( 'brand-new' ),
	)
);
ewpa_check( 'assign_cpt_terms_refuses_to_create_a_term_without_edit_terms', ewpa_is_error( $result, 'forbidden' ) && array() === $GLOBALS['ewpa_set_terms'] );
ewpa_check( 'assign_cpt_terms_error_names_the_term', is_wp_error( $result ) && false !== strpos( $result->get_error_message(), 'brand-new' ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/assign-cpt-terms' )(
	array(
		'post_id'  => 111,
		'taxonomy' => 'genre',
		'terms'    => array( 'drama' ),
	)
);
ewpa_check( 'assign_cpt_terms_still_assigns_existing_terms_with_assign_terms_only', ! is_wp_error( $result ) && 1 === count( $GLOBALS['ewpa_set_terms'] ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/assign-cpt-terms' )(
	array(
		'post_id'  => 111,
		'taxonomy' => 'genre',
		'terms'    => array( 'brand-new' ),
	)
);
ewpa_check( 'admin_assign_cpt_terms_creates_a_new_term', ! is_wp_error( $result ) && array( 'brand-new' ) === ( $GLOBALS['ewpa_set_terms'][0][1] ?? null ) );

ewpa_reset();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type'  => 'courses',
		'title'      => 'Course',
		'taxonomies' => array( 'genre' => array( 'brand-new' ) ),
	)
);
ewpa_check( 'create_cpt_item_refuses_to_create_a_term_without_edit_terms', ewpa_is_error( $result, 'forbidden' ) && array() === $GLOBALS['ewpa_inserted'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id'    => 111,
		'taxonomies' => array( 'genre' => array( 'brand-new' ) ),
	)
);
ewpa_check( 'update_cpt_item_refuses_to_create_a_term_without_edit_terms', ewpa_is_error( $result, 'forbidden' ) && array() === $GLOBALS['ewpa_set_terms'] );

ewpa_reset();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id'    => 111,
		'taxonomies' => array( 'genre' => array( 'drama' ) ),
	)
);
ewpa_check( 'update_cpt_item_still_assigns_existing_terms', ! is_wp_error( $result ) && 1 === count( $GLOBALS['ewpa_set_terms'] ) );

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id'    => 111,
		'taxonomies' => array( 'genre' => array( 'brand-new' ) ),
	)
);
ewpa_check( 'admin_update_cpt_item_creates_a_new_term', ! is_wp_error( $result ) && 1 === count( $GLOBALS['ewpa_set_terms'] ) );

/*
 * ==========================================================================
 * WOOCOMMERCE READ ABILITIES
 * ==========================================================================
 * Reported by @petis: a dedicated read-only MCP user could not read orders or
 * products, because these four abilities asked for edit_shop_orders and
 * edit_products. Reading should not require permission to write.
 *
 * The capability is read_private_* rather than plain read_*, because orders
 * live in private post statuses and these abilities can list draft and pending
 * products, so what they expose is exactly what read_private_* governs in
 * WordPress. WooCommerce grants both to Shop Manager and Administrator
 * (class-wc-install.php, get_core_capabilities()).
 */

$ewpa_wc_reads = array(
	'ewpa/wc-get-orders'   => 'read_private_shop_orders',
	'ewpa/wc-get-order'    => 'read_private_shop_orders',
	'ewpa/wc-get-products' => 'read_private_products',
	'ewpa/wc-get-product'  => 'read_private_products',
);

foreach ( $ewpa_wc_reads as $ewpa_wc_ability => $ewpa_wc_cap ) {
	$ewpa_wc_label = str_replace( array( 'ewpa/', '-' ), array( '', '_' ), $ewpa_wc_ability );

	// The read capability alone is enough: no write permission required.
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read', $ewpa_wc_cap );
	ewpa_check(
		$ewpa_wc_label . '_allows_a_read_only_user',
		true === ewpa_callback_permission( $ewpa_wc_ability )
	);

	// An editor of the other WooCommerce type must not get in through the side.
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read', 'edit_posts' );
	ewpa_check(
		$ewpa_wc_label . '_refuses_a_user_without_the_capability',
		true !== ewpa_callback_permission( $ewpa_wc_ability )
	);

	// A site can still tighten or loosen it per ability.
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read', 'manage_options' );
	ewpa_reset_filter( 'ewpa_ability_capability' );
	add_filter(
		'ewpa_ability_capability',
		function ( $capability, $ability ) use ( $ewpa_wc_ability ) {
			return $ability === $ewpa_wc_ability ? 'manage_options' : $capability;
		},
		10,
		2
	);
	ewpa_check(
		$ewpa_wc_label . '_honours_the_capability_filter',
		true === ewpa_callback_permission( $ewpa_wc_ability )
	);
	ewpa_reset_filter( 'ewpa_ability_capability' );

	// And the filter must not leave the ability open to everyone.
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read' );
	ewpa_check(
		$ewpa_wc_label . '_still_refuses_after_the_filter_is_removed',
		true !== ewpa_callback_permission( $ewpa_wc_ability )
	);
}

/*
 * Nobody may lose access. Swapping a capability narrows as easily as it widens:
 * a hand-built role granted only the capability these abilities used to require
 * would have been locked out the day the requirement changed.
 */
foreach ( array( 'ewpa/wc-get-orders', 'ewpa/wc-get-order' ) as $ewpa_wc_ability ) {
	// Orders belong to customers, so the previous capability only ever reached
	// them together with edit_others_shop_orders (3.1.1, vendor report).
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read', 'edit_shop_orders', 'edit_others_shop_orders' );
	ewpa_check(
		str_replace( array( 'ewpa/', '-' ), array( '', '_' ), $ewpa_wc_ability ) . '_still_allows_the_previous_capability',
		true === ewpa_callback_permission( $ewpa_wc_ability )
	);
}

foreach ( array( 'ewpa/wc-get-products', 'ewpa/wc-get-product' ) as $ewpa_wc_ability ) {
	// wc-get-product checks the product for this capability (T5), so it gets a
	// published one, which the previous capability always reached.
	ewpa_product_fixtures();
	ewpa_check(
		str_replace( array( 'ewpa/', '-' ), array( '', '_' ), $ewpa_wc_ability ) . '_still_allows_the_previous_capability',
		true === ewpa_callback_permission( $ewpa_wc_ability, array( 'product_id' => 300 ) )
	);
}

// A site that tightens the gate must not be undone by the capability the
// ability used to accept.
ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read', 'edit_shop_orders' );
ewpa_reset_filter( 'ewpa_ability_capability' );
add_filter(
	'ewpa_ability_capability',
	function () {
		return 'manage_options';
	},
	10,
	2
);
ewpa_check(
	'a_tightening_filter_overrides_the_previous_capability',
	true !== ewpa_callback_permission( 'ewpa/wc-get-orders' )
);
ewpa_reset_filter( 'ewpa_ability_capability' );

/*
 * The capability the filter returns goes straight to current_user_can(), and
 * WordPress does not take every string at face value: a numeric one becomes
 * 'level_N', which every stock role holds at level_0. A site returning '0' to
 * close this gate would otherwise open it to every Subscriber.
 */
$ewpa_bad_capabilities = array(
	'the_string_zero'   => '0',
	'the_string_one'    => '1',
	'a_padded_number'   => ' 0 ',
	'an_empty_string'   => '',
	'only_whitespace'   => '   ',
	'null'              => null,
	'a_boolean'         => true,
	'an_array'          => array( 'read' ),
);

foreach ( $ewpa_bad_capabilities as $ewpa_bad_name => $ewpa_bad_value ) {
	ewpa_reset();
	// A Subscriber: 'read' and the level WordPress grants every stock role.
	$GLOBALS['ewpa_caps'] = array( 'read', 'level_0' );
	ewpa_reset_filter( 'ewpa_ability_capability' );
	add_filter(
		'ewpa_ability_capability',
		function () use ( $ewpa_bad_value ) {
			return $ewpa_bad_value;
		},
		10,
		2
	);
	ewpa_check(
		'a_filter_returning_' . $ewpa_bad_name . '_does_not_open_orders_to_a_subscriber',
		true !== ewpa_callback_permission( 'ewpa/wc-get-order' )
	);
	ewpa_reset_filter( 'ewpa_ability_capability' );
}

// Customers were already gated on a read capability; this pins that it stays,
// in both directions.
ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read', 'list_users' );
ewpa_check(
	'wc_get_customers_still_asks_only_for_list_users',
	true === ewpa_callback_permission( 'ewpa/wc-get-customers' )
);

ewpa_reset();
$GLOBALS['ewpa_caps'] = array( 'read' );
ewpa_check(
	'wc_get_customers_refuses_a_user_without_list_users',
	true !== ewpa_callback_permission( 'ewpa/wc-get-customers' )
);

// The WooCommerce write abilities only became reachable in this harness when the
// stub above was added. Pin their capabilities so a later edit cannot lower one.
foreach ( array( 'ewpa/wc-update-order-status' => 'edit_shop_orders', 'ewpa/wc-update-product' => 'edit_products' ) as $ewpa_wc_ability => $ewpa_wc_cap ) {
	$ewpa_wc_label = str_replace( array( 'ewpa/', '-' ), array( '', '_' ), $ewpa_wc_ability );

	// wc-update-product checks the product itself (T4.1), so it gets one the user owns.
	// The schema requires product_id, and core validates the input before this check.
	$ewpa_wc_input = 'ewpa/wc-update-product' === $ewpa_wc_ability ? array( 'product_id' => 301 ) : array();

	ewpa_product_fixtures();
	$GLOBALS['ewpa_caps'] = array( 'read', $ewpa_wc_cap );
	ewpa_check( $ewpa_wc_label . '_requires_its_write_capability', true === ewpa_callback_permission( $ewpa_wc_ability, $ewpa_wc_input ) );

	ewpa_product_fixtures();
	$GLOBALS['ewpa_caps'] = array( 'read', 'read_private_products', 'read_private_shop_orders' );
	ewpa_check( $ewpa_wc_label . '_refuses_a_read_only_user', true !== ewpa_callback_permission( $ewpa_wc_ability, $ewpa_wc_input ) );
}

/*
 * ==========================================================================
 * T3.1 — password-protected content (audit C2, 2.16.0)
 *
 * As in the core REST posts controller, a password-protected post keeps its
 * content and excerpt hidden from a user who cannot edit it. Post 101, page 131,
 * course 110, event 202 and LearnDash course 121 are published by user 3, so the
 * Contributor (user 2) can read them but not edit them.
 * ==========================================================================
 */

/**
 * Puts a password and an excerpt on the given posts.
 *
 * @param int[] $ids Post IDs.
 */
function ewpa_protect_posts( array $ids ): void {
	foreach ( $ids as $id ) {
		$GLOBALS['ewpa_posts'][ $id ]->post_password = 'secret';
		$GLOBALS['ewpa_posts'][ $id ]->post_excerpt  = 'Teaser ' . $id;
	}
}

$ewpa_single_readers = array(
	'get_post'        => array( 'ewpa/get-post', array( 'post_id' => 101 ), 101 ),
	'get_page'        => array( 'ewpa/get-page', array( 'page_id' => 131 ), 131 ),
	'get_cpt_item'    => array( 'ewpa/get-cpt-item', array( 'post_id' => 110 ), 110 ),
);

foreach ( $ewpa_single_readers as $ewpa_label => list( $ewpa_ability, $ewpa_input, $ewpa_id ) ) {
	ewpa_reset();
	ewpa_protect_posts( array( $ewpa_id ) );
	$result = ewpa_callback( $ewpa_ability )( $ewpa_input );
	ewpa_check(
		$ewpa_label . '_hides_protected_content_from_a_reader_who_cannot_edit',
		! is_wp_error( $result ) && '' === $result['post_content'] && '' === $result['post_excerpt'] && true === ( $result['password_protected'] ?? null )
	);
	ewpa_check(
		$ewpa_label . '_still_returns_the_title_of_a_protected_post',
		! is_wp_error( $result ) && 'Post ' . $ewpa_id === $result['post_title']
	);

	ewpa_reset();
	ewpa_become_admin();
	ewpa_protect_posts( array( $ewpa_id ) );
	$result = ewpa_callback( $ewpa_ability )( $ewpa_input );
	ewpa_check(
		$ewpa_label . '_returns_protected_content_to_a_user_who_can_edit',
		! is_wp_error( $result ) && 'Body ' . $ewpa_id === $result['post_content'] && 'Teaser ' . $ewpa_id === $result['post_excerpt'] && true === ( $result['password_protected'] ?? null )
	);

	// Previous behavior: a post without a password is returned in full.
	ewpa_reset();
	$result = ewpa_callback( $ewpa_ability )( $ewpa_input );
	ewpa_check(
		$ewpa_label . '_returns_unprotected_content_to_a_reader',
		! is_wp_error( $result ) && 'Body ' . $ewpa_id === $result['post_content'] && false === ( $result['password_protected'] ?? null )
	);
}

$ewpa_description_readers = array(
	'tec_get_event'    => array( 'ewpa/tec-get-event', array( 'event_id' => 202 ), 202 ),
	'ld_get_course'    => array( 'ewpa/ld-get-course', array( 'course_id' => 121 ), 121 ),
	'tutor_get_course' => array( 'ewpa/tutor-get-course', array( 'course_id' => 110 ), 110 ),
);

foreach ( $ewpa_description_readers as $ewpa_label => list( $ewpa_ability, $ewpa_input, $ewpa_id ) ) {
	ewpa_reset();
	ewpa_protect_posts( array( $ewpa_id ) );
	$result = ewpa_callback( $ewpa_ability )( $ewpa_input );
	ewpa_check(
		$ewpa_label . '_hides_a_protected_description_from_a_reader_who_cannot_edit',
		! is_wp_error( $result ) && '' === $result['description']
	);

	ewpa_reset();
	ewpa_become_admin();
	ewpa_protect_posts( array( $ewpa_id ) );
	$result = ewpa_callback( $ewpa_ability )( $ewpa_input );
	ewpa_check(
		$ewpa_label . '_returns_a_protected_description_to_a_user_who_can_edit',
		! is_wp_error( $result ) && 'Body ' . $ewpa_id === $result['description']
	);

	// Previous behavior: an unprotected description is returned.
	ewpa_reset();
	$result = ewpa_callback( $ewpa_ability )( $ewpa_input );
	ewpa_check(
		$ewpa_label . '_returns_an_unprotected_description_to_a_reader',
		! is_wp_error( $result ) && 'Body ' . $ewpa_id === $result['description']
	);
}

/**
 * Finds one row of a listing result by ID.
 *
 * @param mixed $result Listing result.
 * @param int   $id     Post ID.
 * @return array|null
 */
function ewpa_row( $result, int $id ) {
	foreach ( is_array( $result ) ? $result : array() as $row ) {
		if ( (int) $row['ID'] === $id ) {
			return $row;
		}
	}
	return null;
}

$ewpa_listings = array(
	'get_posts'     => array( 'ewpa/get-posts', ewpa_list_input(), 101 ),
	'get_cpt_items' => array(
		'ewpa/get-cpt-items',
		array(
			'post_type' => 'courses',
			'order'     => 'DESC',
		),
		110,
	),
);

foreach ( $ewpa_listings as $ewpa_label => list( $ewpa_ability, $ewpa_input, $ewpa_id ) ) {
	ewpa_reset();
	ewpa_protect_posts( array( $ewpa_id ) );
	$ewpa_found = ewpa_row( ewpa_callback( $ewpa_ability )( $ewpa_input ), $ewpa_id );
	ewpa_check(
		$ewpa_label . '_hides_the_excerpt_of_a_protected_post_from_a_reader',
		null !== $ewpa_found && '' === $ewpa_found['post_excerpt']
	);

	ewpa_reset();
	ewpa_become_admin();
	ewpa_protect_posts( array( $ewpa_id ) );
	$ewpa_found = ewpa_row( ewpa_callback( $ewpa_ability )( $ewpa_input ), $ewpa_id );
	ewpa_check(
		$ewpa_label . '_returns_the_excerpt_of_a_protected_post_to_a_user_who_can_edit',
		null !== $ewpa_found && 'Teaser ' . $ewpa_id === $ewpa_found['post_excerpt']
	);

	// Previous behavior: an unprotected excerpt is listed.
	ewpa_reset();
	$GLOBALS['ewpa_posts'][ $ewpa_id ]->post_excerpt = 'Open teaser';
	$ewpa_found = ewpa_row( ewpa_callback( $ewpa_ability )( $ewpa_input ), $ewpa_id );
	ewpa_check(
		$ewpa_label . '_lists_an_unprotected_excerpt',
		null !== $ewpa_found && 'Open teaser' === $ewpa_found['post_excerpt']
	);
}

ewpa_reset();
ewpa_protect_posts( array( 101 ) );
$result = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 101 ) );
ewpa_check( 'duplicate_refuses_a_protected_source_the_user_cannot_edit', ewpa_is_error( $result, 'forbidden' ) );
ewpa_check( 'duplicate_does_not_insert_a_copy_of_a_protected_source', array() === $GLOBALS['ewpa_inserted'] );

ewpa_reset();
ewpa_become_admin();
ewpa_protect_posts( array( 101 ) );
$result = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 101 ) );
ewpa_check(
	'duplicate_copies_a_protected_source_for_a_user_who_can_edit_it',
	! is_wp_error( $result ) && 'Body 101' === $GLOBALS['ewpa_posts'][ $result['new_post_id'] ]->post_content
);

/*
 * ==========================================================================
 * T3.2 — elementor-update-element HTML (audit C1, 2.16.0)
 *
 * Settings from a user without unfiltered_html go through wp_kses_post(), at
 * every depth; non-string values and users with unfiltered_html are untouched.
 * Post 102 is the Contributor's own draft.
 * ==========================================================================
 */

/**
 * Gives post 102 one Elementor text-editor element and sends it an update.
 *
 * @return array Settings stored for the element after the call, or [] on error.
 */
function ewpa_update_elementor_element(): array {
	$GLOBALS['ewpa_meta'][102]['_elementor_data'] = json_encode(
		array(
			array(
				'id'       => 'sec1',
				'elements' => array(
					array(
						'id'       => 'abc',
						'settings' => array( 'editor' => '<p>Old</p>' ),
					),
				),
			),
		)
	);

	$result = ewpa_callback( 'ewpa/elementor-update-element' )(
		array(
			'post_id'    => 102,
			'element_id' => 'abc',
			'settings'   => array(
				'editor' => '<p>Hi</p><script>alert(1)</script>',
				'size'   => 12,
				'items'  => array(
					array( 'html' => '<img src="x.png" onerror="alert(2)">' ),
				),
			),
		)
	);
	if ( is_wp_error( $result ) ) {
		return array();
	}

	$data = json_decode( $GLOBALS['ewpa_meta'][102]['_elementor_data'], true );
	return $data[0]['elements'][0]['settings'] ?? array();
}

ewpa_reset();
$ewpa_settings = ewpa_update_elementor_element();
ewpa_check(
	'elementor_update_strips_script_from_a_user_without_unfiltered_html',
	'<p>Hi</p>' === ( $ewpa_settings['editor'] ?? null )
);
ewpa_check(
	'elementor_update_strips_nested_event_handlers_from_a_user_without_unfiltered_html',
	'<img src="x.png">' === ( $ewpa_settings['items'][0]['html'] ?? null )
);
ewpa_check(
	'elementor_update_keeps_non_string_settings',
	12 === ( $ewpa_settings['size'] ?? null )
);

ewpa_reset();
$GLOBALS['ewpa_caps'][] = 'unfiltered_html';
$ewpa_settings          = ewpa_update_elementor_element();
ewpa_check(
	'elementor_update_keeps_raw_html_for_a_user_with_unfiltered_html',
	'<p>Hi</p><script>alert(1)</script>' === ( $ewpa_settings['editor'] ?? null )
		&& '<img src="x.png" onerror="alert(2)">' === ( $ewpa_settings['items'][0]['html'] ?? null )
);

/*
 * ==========================================================================
 * T4.1 — wc-update-product checks the product, not only the role (audit W7, 2.16.1)
 *
 * edit_products alone let a user edit every product. A vendor role (edit_products
 * without edit_others_products, as multi-vendor plugins grant) must reach only its
 * own products, and a status that publishes needs publish_products, as in core.
 * Product 300 belongs to user 3; product 301 is the current user's (2) own draft.
 * ==========================================================================
 */

if ( ! function_exists( 'wc_get_product' ) ) {
	/**
	 * Product double backed by the post fixtures. save() writes the status back.
	 */
	class Ewpa_Test_Product {
		/** @var object */
		public $post;
		/** @var array */
		public $changes = array();

		public function __construct( $post ) {
			$this->post = $post;
		}
		public function get_id() {
			return $this->post->ID;
		}
		public function __call( $name, $args ) {
			if ( 0 === strpos( $name, 'set_' ) ) {
				$this->changes[ substr( $name, 4 ) ] = $args[0] ?? null;
				return null;
			}
			if ( 'get_status' === $name ) {
				return $this->post->post_status;
			}
			if ( 'get_description' === $name ) {
				return $this->post->post_content;
			}
			if ( 'get_short_description' === $name ) {
				return $this->post->post_excerpt;
			}
			if ( in_array( $name, array( 'get_category_ids', 'get_tag_ids', 'get_attributes' ), true ) ) {
				return array();
			}
			return $this->changes[ substr( $name, 4 ) ] ?? '';
		}
		public function save() {
			if ( isset( $this->changes['status'] ) ) {
				$this->post->post_status = $this->changes['status'];
			}
			$GLOBALS['ewpa_saved_products'][] = $this->post->ID;
			return $this->post->ID;
		}
	}

	/**
	 * @param int $id Product ID.
	 * @return Ewpa_Test_Product|false
	 */
	function wc_get_product( $id ) {
		$post = $GLOBALS['ewpa_posts'][ (int) $id ] ?? null;
		return ( $post && 'product' === $post->post_type ) ? new Ewpa_Test_Product( $post ) : false;
	}

	/**
	 * @param mixed $number Number.
	 * @return string
	 */
	function wc_format_decimal( $number ) {
		return (string) $number;
	}
}

/**
 * Adds the product fixtures and switches to a vendor.
 *
 * @param string[] $extra Capabilities to add to the vendor.
 * @return void
 */
function ewpa_product_fixtures( array $extra = array() ): void {
	ewpa_reset();
	$GLOBALS['ewpa_post_types']['product'] = ewpa_fake_post_type( 'product', 'products' );
	$GLOBALS['ewpa_posts'][300]            = ewpa_fake_post( 300, 'product', 3, 'publish' );
	$GLOBALS['ewpa_posts'][301]            = ewpa_fake_post( 301, 'product', 2, 'draft' );
	$GLOBALS['ewpa_saved_products']        = array();
	$GLOBALS['ewpa_caps']                  = array_merge( array( 'read', 'edit_products' ), $extra );
}

ewpa_product_fixtures();
ewpa_check(
	'wc_update_product_refuses_a_vendor_on_another_users_product',
	true !== ewpa_callback_permission( 'ewpa/wc-update-product', array( 'product_id' => 300 ) )
);

ewpa_product_fixtures();
ewpa_check(
	'wc_update_product_allows_a_vendor_on_its_own_product',
	true === ewpa_callback_permission( 'ewpa/wc-update-product', array( 'product_id' => 301 ) )
);

ewpa_product_fixtures( array( 'edit_others_products', 'publish_products' ) );
ewpa_check(
	'wc_update_product_allows_a_shop_manager_on_any_product',
	true === ewpa_callback_permission( 'ewpa/wc-update-product', array( 'product_id' => 300 ) )
);

ewpa_product_fixtures();
$ewpa_result = ewpa_callback( 'ewpa/wc-update-product' )( array( 'product_id' => 301, 'status' => 'publish' ) );
ewpa_check(
	'wc_update_product_refuses_to_publish_without_publish_products',
	is_wp_error( $ewpa_result )
		&& 'draft' === $GLOBALS['ewpa_posts'][301]->post_status
		&& array() === $GLOBALS['ewpa_saved_products'],
	is_wp_error( $ewpa_result ) ? $ewpa_result->get_error_code() : 'status=' . $GLOBALS['ewpa_posts'][301]->post_status
);

ewpa_product_fixtures( array( 'publish_products' ) );
$ewpa_result = ewpa_callback( 'ewpa/wc-update-product' )( array( 'product_id' => 301, 'status' => 'publish' ) );
ewpa_check(
	'wc_update_product_publishes_with_publish_products',
	! is_wp_error( $ewpa_result ) && 'publish' === $GLOBALS['ewpa_posts'][301]->post_status
);

ewpa_product_fixtures();
$ewpa_result = ewpa_callback( 'ewpa/wc-update-product' )( array( 'product_id' => 301, 'status' => 'pending', 'regular_price' => '9.5' ) );
ewpa_check(
	'wc_update_product_still_saves_a_non_publishing_change_for_a_vendor',
	! is_wp_error( $ewpa_result ) && 'pending' === $GLOBALS['ewpa_posts'][301]->post_status && array( 301 ) === $GLOBALS['ewpa_saved_products']
);

/*
 * ==========================================================================
 * T4.2 — CPT create/update check assign_terms (audit W8, 2.16.1)
 *
 * The CPT abilities only checked edit_terms for terms they would create. Assigning
 * existing terms needs the taxonomy's assign_terms, as in the core REST API and in
 * ewpa/assign-cpt-terms. "level" is a course taxonomy whose assign_terms is a
 * capability of its own (like WooCommerce's product_cat), and the Contributor
 * does not hold it. Course 111 is the Contributor's own draft.
 * ==========================================================================
 */

/**
 * Adds the "level" taxonomy with one existing term, "beginner".
 *
 * @return void
 */
function ewpa_restricted_taxonomy(): void {
	ewpa_reset();
	$GLOBALS['ewpa_taxonomies']['level'] = (object) array(
		'name'        => 'level',
		'label'       => 'Level',
		'object_type' => array( 'courses' ),
		'cap'         => (object) array(
			'assign_terms' => 'assign_levels',
			'edit_terms'   => 'manage_levels',
		),
	);
	$GLOBALS['ewpa_terms']['level']    = array( 'beginner' );
	$GLOBALS['ewpa_term_ids']['level'] = array( 9 );
}

ewpa_restricted_taxonomy();
$result = ewpa_callback( 'ewpa/create-cpt-item' )(
	array(
		'post_type'  => 'courses',
		'title'      => 'Course',
		'taxonomies' => array( 'level' => array( 'beginner' ) ),
	)
);
ewpa_check(
	'create_cpt_item_refuses_existing_terms_without_assign_terms',
	ewpa_is_error( $result, 'forbidden' ) && array() === $GLOBALS['ewpa_inserted'] && array() === $GLOBALS['ewpa_set_terms']
);

ewpa_restricted_taxonomy();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id'    => 111,
		'taxonomies' => array( 'level' => array( 9 ) ),
	)
);
ewpa_check(
	'update_cpt_item_refuses_existing_terms_without_assign_terms',
	ewpa_is_error( $result, 'forbidden' ) && array() === $GLOBALS['ewpa_set_terms']
);

ewpa_restricted_taxonomy();
$GLOBALS['ewpa_caps'][] = 'assign_levels';
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id'    => 111,
		'taxonomies' => array( 'level' => array( 9 ) ),
	)
);
ewpa_check(
	'update_cpt_item_assigns_existing_terms_with_assign_terms',
	! is_wp_error( $result ) && 'level' === ( $GLOBALS['ewpa_set_terms'][0][2] ?? null )
);

// Taxonomies whose assign_terms the user holds keep working as before.
ewpa_restricted_taxonomy();
$result = ewpa_callback( 'ewpa/update-cpt-item' )(
	array(
		'post_id'    => 111,
		'taxonomies' => array( 'genre' => array( 'drama' ) ),
	)
);
ewpa_check(
	'update_cpt_item_still_assigns_terms_of_a_taxonomy_the_user_may_assign',
	! is_wp_error( $result ) && 'genre' === ( $GLOBALS['ewpa_set_terms'][0][2] ?? null )
);

/*
 * ==========================================================================
 * T4.3 — create-post translation_of needs edit rights on the original (audit W3, 2.16.1)
 *
 * Linking a post into another post's translation group changes that group: in
 * Polylang it replaces the original's translation for that language, so the
 * language switcher of someone else's post points at the new one.
 * ewpa/link-post-translation asks for edit_post on both posts; create-post's
 * translation_of asked for nothing. Polylang is modelled from here on only, so
 * the sections above keep running with no translation plugin. The current user
 * (2) is an Author; post 101 belongs to user 3, post 102 to the Author.
 * ==========================================================================
 */

if ( ! function_exists( 'pll_set_post_language' ) ) {
	function pll_set_post_language( $post_id, $lang ) {
		$GLOBALS['ewpa_pll_languages'][ (int) $post_id ] = $lang;
	}
	function pll_get_post_translations( $post_id ) {
		return $GLOBALS['ewpa_pll_groups'][ (int) $post_id ] ?? array();
	}
	function pll_save_post_translations( $translations ) {
		$GLOBALS['ewpa_pll_saved'][] = $translations;
		foreach ( $translations as $id ) {
			$GLOBALS['ewpa_pll_groups'][ (int) $id ] = $translations;
		}
	}
	function pll_get_post_language( $post_id, $field = 'slug' ) {
		return $GLOBALS['ewpa_pll_languages'][ (int) $post_id ] ?? '';
	}
	function pll_languages_list( $args = array() ) {
		return array( 'en', 'es' );
	}
}

/**
 * Resets the fixtures and makes the current user an Author with Polylang data.
 *
 * @return void
 */
function ewpa_translation_fixtures(): void {
	ewpa_reset();
	$GLOBALS['ewpa_caps']          = array( 'read', 'edit_posts', 'publish_posts' );
	$GLOBALS['ewpa_pll_languages'] = array( 101 => 'en', 102 => 'en' );
	// As in Polylang, a post with a language is in its own group.
	$GLOBALS['ewpa_pll_groups']    = array(
		101 => array( 'en' => 101, 'es' => 900 ),
		102 => array( 'en' => 102 ),
	);
	$GLOBALS['ewpa_pll_saved']     = array();
}

ewpa_translation_fixtures();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'          => 'Hijack',
		'content'        => 'Body',
		'status'         => 'publish',
		'language'       => 'es',
		'translation_of' => 101,
	)
);
ewpa_check(
	'create_post_refuses_translation_of_a_post_the_user_cannot_edit',
	is_wp_error( $result ) && array() === $GLOBALS['ewpa_inserted'] && array() === $GLOBALS['ewpa_pll_saved'],
	is_wp_error( $result ) ? $result->get_error_code() : 'saved=' . wp_json_encode( $GLOBALS['ewpa_pll_saved'] )
);

ewpa_translation_fixtures();
$result = ewpa_callback( 'ewpa/create-post' )(
	array(
		'title'          => 'Own translation',
		'content'        => 'Body',
		'language'       => 'es',
		'translation_of' => 102,
	)
);
ewpa_check(
	'create_post_still_links_a_translation_of_the_users_own_post',
	! is_wp_error( $result ) && 1 === count( $GLOBALS['ewpa_pll_saved'] ) && 102 === ( $GLOBALS['ewpa_pll_saved'][0]['en'] ?? null ),
	wp_json_encode( array( is_wp_error( $result ) ? $result->get_error_code() : $result, $GLOBALS['ewpa_pll_saved'] ) )
);

/*
 * ==========================================================================
 * T4.4 — get-cpt-item meta of a password-protected item (audit W5, 2.16.1)
 *
 * W5 as reported (a reader gets the public meta) is the design pinned by
 * get_cpt_item_gives_a_reader_the_public_meta. What is left open is the
 * password: C2 hides the content of a protected item from a reader who cannot
 * edit it, but its meta was still returned. Course 110 belongs to user 3; the
 * current user (2) only reads it.
 * ==========================================================================
 */

ewpa_reset();
$GLOBALS['ewpa_posts'][110]->post_password = 'secret';
$result = ewpa_callback( 'ewpa/get-cpt-item' )( array( 'post_id' => 110 ) );
ewpa_check(
	'get_cpt_item_hides_the_meta_of_a_password_protected_item_from_a_reader',
	! is_wp_error( $result ) && array() === ( $result['meta'] ?? null ) && true === ( $result['password_protected'] ?? null )
);

ewpa_reset();
$GLOBALS['ewpa_posts'][110]->post_password = 'secret';
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/get-cpt-item' )( array( 'post_id' => 110 ) );
ewpa_check(
	'get_cpt_item_keeps_the_meta_of_a_password_protected_item_for_an_editor',
	! is_wp_error( $result ) && 'Public subtitle' === ( $result['meta']['subtitle'] ?? null )
);

/*
 * ==========================================================================
 * T4.5 — duplicate-post and protected meta (audit W6, 2.16.1)
 *
 * duplicate-post lets a reader copy a published post they cannot edit, and the
 * copy is theirs, so get-post-meta (edit_post) then reads every key of it. The
 * protected meta of someone else's post went through that chain. As decided for
 * translations (T4), protected meta is not copied when the user cannot edit the
 * source. Course 110 belongs to user 3 and carries a public and a protected key.
 * ==========================================================================
 */

ewpa_reset();
$result = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 110 ) );
$ewpa_copy_meta = is_wp_error( $result ) ? null : ( $GLOBALS['ewpa_meta'][ $result['new_post_id'] ] ?? array() );
ewpa_check(
	'duplicate_does_not_copy_protected_meta_of_a_post_the_user_cannot_edit',
	is_array( $ewpa_copy_meta ) && ! array_key_exists( '_internal_secret', $ewpa_copy_meta )
);
ewpa_check(
	'duplicate_still_copies_public_meta_of_a_post_the_user_cannot_edit',
	is_array( $ewpa_copy_meta ) && 'Public subtitle' === ( $ewpa_copy_meta['subtitle'] ?? null )
);

ewpa_reset();
ewpa_become_admin();
$result = ewpa_callback( 'ewpa/duplicate-post' )( array( 'post_id' => 110 ) );
ewpa_check(
	'duplicate_copies_protected_meta_for_a_user_who_can_edit_the_source',
	! is_wp_error( $result ) && 'Protected value' === ( $GLOBALS['ewpa_meta'][ $result['new_post_id'] ]['_internal_secret'] ?? null )
);

/*
 * ==========================================================================
 * T4.6 — wc-get-product and password-protected products (verifier advisory, 2.16.1)
 *
 * As C2 did for posts: a password-protected product keeps its description and
 * short description hidden from a user who cannot edit it. Product 300 belongs
 * to user 3; the current user (2) is a vendor or a read-only role.
 * ==========================================================================
 */

/**
 * Puts a password and a short description on product 300 and reads it.
 *
 * @param string[] $caps Capabilities of the current user.
 * @return mixed
 */
function ewpa_read_protected_product( array $caps ) {
	ewpa_product_fixtures();
	$GLOBALS['ewpa_caps']                     = $caps;
	$GLOBALS['ewpa_posts'][300]->post_password = 'secret';
	$GLOBALS['ewpa_posts'][300]->post_excerpt  = 'Short 300';
	return ewpa_callback( 'ewpa/wc-get-product' )( array( 'product_id' => 300 ) );
}

foreach ( array(
	'vendor'    => array( 'read', 'edit_products' ),
	'read_only' => array( 'read', 'read_private_products' ),
) as $ewpa_role => $ewpa_role_caps ) {
	$result = ewpa_read_protected_product( $ewpa_role_caps );
	ewpa_check(
		'wc_get_product_hides_a_protected_description_from_a_' . $ewpa_role . '_role',
		! is_wp_error( $result ) && '' === ( $result['description'] ?? null ) && '' === ( $result['short_description'] ?? null ) && true === ( $result['password_protected'] ?? null )
	);
}

$result = ewpa_read_protected_product( array( 'read', 'edit_products', 'edit_others_products' ) );
ewpa_check(
	'wc_get_product_keeps_a_protected_description_for_a_user_who_can_edit_it',
	! is_wp_error( $result ) && 'Body 300' === ( $result['description'] ?? null ) && 'Short 300' === ( $result['short_description'] ?? null )
);

ewpa_product_fixtures( array( 'read_private_products' ) );
$result = ewpa_callback( 'ewpa/wc-get-product' )( array( 'product_id' => 300 ) );
ewpa_check(
	'wc_get_product_still_returns_an_unprotected_description_to_a_reader',
	! is_wp_error( $result ) && 'Body 300' === ( $result['description'] ?? null ) && false === ( $result['password_protected'] ?? null )
);

/*
 * ==========================================================================
 * T5 — WooCommerce reads check the object for the grandfathered capability (3.1.1)
 *
 * Private report against 3.1.0: a WC Vendors vendor (edit_products, no
 * read_private_products) read another vendor's private product through
 * wc-get-product, while the WooCommerce REST API answered 403. edit_products is
 * kept for compatibility, but it covers the whole type; on its own it must only
 * reach what WordPress lets the user read, product by product.
 *
 * Product 300 is user 3's and published; 302 is user 3's and private; 303 is
 * user 3's draft; 304 is the current user's (2) own private product.
 * ==========================================================================
 */

if ( ! function_exists( 'wc_get_products' ) ) {
	/**
	 * Records the query and returns no products: these checks read the query.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	function wc_get_products( $args = array() ) {
		$GLOBALS['ewpa_wc_products_query'] = $args;
		return array();
	}
}

/**
 * Adds private and draft products of another vendor to the product fixtures.
 *
 * @param string[] $caps Capabilities of the current user.
 * @return void
 */
function ewpa_vendor_read_fixtures( array $caps ): void {
	ewpa_product_fixtures();
	$GLOBALS['ewpa_posts'][302]        = ewpa_fake_post( 302, 'product', 3, 'private' );
	$GLOBALS['ewpa_posts'][303]        = ewpa_fake_post( 303, 'product', 3, 'draft' );
	$GLOBALS['ewpa_posts'][304]        = ewpa_fake_post( 304, 'product', 2, 'private' );
	$GLOBALS['ewpa_caps']              = $caps;
	$GLOBALS['ewpa_wc_products_query'] = null;
}

$ewpa_vendor = array( 'read', 'edit_products' );

ewpa_vendor_read_fixtures( $ewpa_vendor );
ewpa_check(
	'wc_get_product_refuses_a_vendor_on_another_vendors_private_product',
	ewpa_is_error( ewpa_callback_permission( 'ewpa/wc-get-product', array( 'product_id' => 302 ) ), 'forbidden' )
);

ewpa_vendor_read_fixtures( $ewpa_vendor );
ewpa_check(
	'wc_get_product_refuses_a_vendor_on_another_vendors_draft',
	ewpa_is_error( ewpa_callback_permission( 'ewpa/wc-get-product', array( 'product_id' => 303 ) ), 'forbidden' )
);

ewpa_vendor_read_fixtures( $ewpa_vendor );
ewpa_check(
	'wc_get_product_allows_a_vendor_on_its_own_private_product',
	true === ewpa_callback_permission( 'ewpa/wc-get-product', array( 'product_id' => 304 ) )
);

ewpa_vendor_read_fixtures( $ewpa_vendor );
ewpa_check(
	'wc_get_product_still_allows_a_vendor_on_a_published_product',
	true === ewpa_callback_permission( 'ewpa/wc-get-product', array( 'product_id' => 300 ) )
);

// The read capability still covers every product, drafts included (@petis).
ewpa_vendor_read_fixtures( array( 'read', 'read_private_products' ) );
ewpa_check(
	'wc_get_product_still_allows_a_reader_on_any_product',
	true === ewpa_callback_permission( 'ewpa/wc-get-product', array( 'product_id' => 302 ) )
		&& true === ewpa_callback_permission( 'ewpa/wc-get-product', array( 'product_id' => 303 ) )
);

// Without any WooCommerce capability, a published product is still out of reach.
ewpa_vendor_read_fixtures( array( 'read' ) );
ewpa_check(
	'wc_get_product_still_refuses_a_subscriber_on_a_published_product',
	true !== ewpa_callback_permission( 'ewpa/wc-get-product', array( 'product_id' => 300 ) )
);

// The list: a vendor asking for non-public statuses only gets its own products.
foreach ( array( 'private', 'draft', 'pending', 'any' ) as $ewpa_status ) {
	ewpa_vendor_read_fixtures( $ewpa_vendor );
	ewpa_callback( 'ewpa/wc-get-products' )( array( 'status' => $ewpa_status ) );
	ewpa_check(
		'wc_get_products_limits_a_vendor_to_its_own_products_for_status_' . $ewpa_status,
		2 === ( $GLOBALS['ewpa_wc_products_query']['author'] ?? null ),
		wp_json_encode( $GLOBALS['ewpa_wc_products_query'] )
	);
}

ewpa_vendor_read_fixtures( $ewpa_vendor );
ewpa_callback( 'ewpa/wc-get-products' )( array() );
ewpa_check(
	'wc_get_products_still_lists_every_published_product_for_a_vendor',
	is_array( $GLOBALS['ewpa_wc_products_query'] )
		&& 'publish' === $GLOBALS['ewpa_wc_products_query']['status']
		&& ! isset( $GLOBALS['ewpa_wc_products_query']['author'] )
);

ewpa_vendor_read_fixtures( array( 'read', 'read_private_products' ) );
ewpa_callback( 'ewpa/wc-get-products' )( array( 'status' => 'private' ) );
ewpa_check(
	'wc_get_products_still_lists_every_private_product_for_a_reader',
	is_array( $GLOBALS['ewpa_wc_products_query'] ) && ! isset( $GLOBALS['ewpa_wc_products_query']['author'] )
);

// Orders: edit_shop_orders alone is a vendor-style capability; reading orders
// that belong to customers takes edit_others_shop_orders, as in the REST API.
foreach ( array( 'ewpa/wc-get-orders', 'ewpa/wc-get-order' ) as $ewpa_wc_ability ) {
	ewpa_reset();
	$GLOBALS['ewpa_caps'] = array( 'read', 'edit_shop_orders' );
	ewpa_check(
		str_replace( array( 'ewpa/', '-' ), array( '', '_' ), $ewpa_wc_ability ) . '_refuses_edit_shop_orders_alone',
		true !== ewpa_callback_permission( $ewpa_wc_ability, array( 'order_id' => 1 ) )
	);
}

/*
 * ==========================================================================
 * T5.1 — Elementor edits refresh only the edited document (GitHub issue #6, 3.2.1)
 *
 * The Elementor abilities used to call files_manager->clear_cache(), which
 * deletes the CSS of every page and makes cache plugins purge the whole site.
 * They now save through Elementor's Document::save(). When Elementor drops an
 * element (an unregistered widget type), refuses the save, or throws, the
 * previous _elementor_data is kept and the ability returns an error.
 * Post 102 is the Contributor's own draft.
 * ==========================================================================
 */

/**
 * Gives post 102 a section with a text widget and a widget from another plugin, and makes Elementor active.
 *
 * @param string   $mode    Document double mode: save, refuse or throw.
 * @param string[] $unknown Widget types Elementor has not registered.
 * @return Ewpa_Fake_Elementor_Document
 */
function ewpa_elementor_fixture( string $mode = 'save', array $unknown = array() ): Ewpa_Fake_Elementor_Document {
	$GLOBALS['ewpa_meta'][102]['_elementor_data']          = json_encode(
		array(
			array(
				'id'       => 'sec1',
				'elType'   => 'section',
				'elements' => array(
					array(
						'id'         => 'abc',
						'elType'     => 'widget',
						'widgetType' => 'text-editor',
						'settings'   => array( 'editor' => '<p>Old</p>' ),
					),
					array(
						'id'         => 'def',
						'elType'     => 'widget',
						'widgetType' => 'jet-listing-grid',
						'settings'   => array(),
					),
				),
			),
		)
	);
	$GLOBALS['ewpa_meta'][102]['_elementor_element_cache'] = 'cached';
	$GLOBALS['ewpa_posts'][102]->post_content              = 'Original text';

	$document                  = new Ewpa_Fake_Elementor_Document( 102 );
	$document->mode            = $mode;
	$document->unknown_widgets = $unknown;

	$documents                  = new Ewpa_Fake_Elementor_Documents();
	$documents->documents[102] = $document;

	$plugin                = new \Elementor\Plugin();
	$plugin->documents     = $documents;
	$plugin->files_manager = new Ewpa_Fake_Elementor_Files_Manager();
	$plugin->dynamic_tags  = new Ewpa_Fake_Elementor_Dynamic_Tags();

	\Elementor\Plugin::$instance              = $plugin;
	\Elementor\Core\Files\CSS\Post::$deleted = array();

	return $document;
}

/**
 * Number of site-wide cache purges since the fixture was built.
 *
 * @return int
 */
function ewpa_elementor_site_clears(): int {
	return \Elementor\Plugin::$instance->files_manager->clears;
}

/**
 * Settings stored for element abc of post 102.
 *
 * @return array
 */
function ewpa_elementor_abc_settings(): array {
	$data = json_decode( (string) $GLOBALS['ewpa_meta'][102]['_elementor_data'], true );
	return $data[0]['elements'][0]['settings'] ?? array();
}

$ewpa_update_input = array(
	'post_id'    => 102,
	'element_id' => 'abc',
	'settings'   => array( 'editor' => '<p>New</p>' ),
);
$ewpa_bind_input   = array(
	'post_id'    => 102,
	'element_id' => 'abc',
	'setting'    => 'editor',
	'source'     => 'post_title',
);

// Update element: saved through the document, no site-wide purge.
ewpa_reset();
$ewpa_document = ewpa_elementor_fixture();
$ewpa_result   = ewpa_callback( 'ewpa/elementor-update-element' )( $ewpa_update_input );
ewpa_check( 'elementor_update_succeeds_through_the_document_api', ! is_wp_error( $ewpa_result ) && array( 'abc' ) === ( $ewpa_result['updated'] ?? null ) );
ewpa_check(
	'elementor_update_saves_through_document_save',
	1 === count( $ewpa_document->saves )
		&& '<p>New</p>' === ( $ewpa_document->saves[0]['elements'][0]['elements'][0]['settings']['editor'] ?? null )
		&& '<p>New</p>' === ( ewpa_elementor_abc_settings()['editor'] ?? null )
);
ewpa_check( 'elementor_update_does_not_clear_the_whole_site_cache', 0 === ewpa_elementor_site_clears() );

// Bind dynamic field: same path.
ewpa_reset();
$ewpa_document = ewpa_elementor_fixture();
$ewpa_result   = ewpa_callback( 'ewpa/elementor-bind-dynamic-field' )( $ewpa_bind_input );
ewpa_check(
	'elementor_bind_saves_through_document_save',
	! is_wp_error( $ewpa_result )
		&& 1 === count( $ewpa_document->saves )
		&& false !== strpos( (string) ( ewpa_elementor_abc_settings()['__dynamic__']['editor'] ?? '' ), 'name="post-title"' )
);
ewpa_check( 'elementor_bind_does_not_clear_the_whole_site_cache', 0 === ewpa_elementor_site_clears() );

// Elementor drops an element whose widget type is not registered: the previous data is kept.
foreach ( array( 'ewpa/elementor-update-element' => $ewpa_update_input, 'ewpa/elementor-bind-dynamic-field' => $ewpa_bind_input ) as $ewpa_ability => $ewpa_input ) {
	$ewpa_label = str_replace( array( 'ewpa/elementor-', '-' ), array( '', '_' ), $ewpa_ability );
	ewpa_reset();
	ewpa_elementor_fixture( 'save', array( 'jet-listing-grid' ) );
	$ewpa_before = $GLOBALS['ewpa_meta'][102]['_elementor_data'];
	$ewpa_result = ewpa_callback( $ewpa_ability )( $ewpa_input );
	ewpa_check(
		"elementor_{$ewpa_label}_refuses_to_drop_an_unregistered_widget",
		is_wp_error( $ewpa_result ) && 'elementor_elements_dropped' === $ewpa_result->get_error_code()
			&& false !== strpos( $ewpa_result->get_error_message(), 'def' )
	);
	ewpa_check( "elementor_{$ewpa_label}_keeps_the_previous_data_when_a_widget_is_dropped", $ewpa_before === $GLOBALS['ewpa_meta'][102]['_elementor_data'] );
	ewpa_check( "elementor_{$ewpa_label}_keeps_the_previous_post_content_when_a_widget_is_dropped", 'Original text' === $GLOBALS['ewpa_posts'][102]->post_content );
}

// Two elements share an id and Elementor drops one of them: still caught.
ewpa_reset();
ewpa_elementor_fixture( 'save', array( 'jet-listing-grid' ) );
$GLOBALS['ewpa_meta'][102]['_elementor_data'] = str_replace( '"id":"def"', '"id":"abc"', $GLOBALS['ewpa_meta'][102]['_elementor_data'] );
$ewpa_before                                  = $GLOBALS['ewpa_meta'][102]['_elementor_data'];
$ewpa_result                                  = ewpa_callback( 'ewpa/elementor-update-element' )( $ewpa_update_input );
ewpa_check(
	'elementor_update_catches_a_dropped_element_that_shares_its_id',
	is_wp_error( $ewpa_result ) && 'elementor_elements_dropped' === $ewpa_result->get_error_code()
		&& $ewpa_before === $GLOBALS['ewpa_meta'][102]['_elementor_data']
);

// Elementor refuses the save (Document::save() returns false): nothing is written.
ewpa_reset();
ewpa_elementor_fixture( 'refuse' );
$ewpa_before = $GLOBALS['ewpa_meta'][102]['_elementor_data'];
$ewpa_result = ewpa_callback( 'ewpa/elementor-update-element' )( $ewpa_update_input );
ewpa_check(
	'elementor_update_reports_a_refused_save',
	is_wp_error( $ewpa_result ) && 'elementor_save_refused' === $ewpa_result->get_error_code()
		&& $ewpa_before === $GLOBALS['ewpa_meta'][102]['_elementor_data']
);

// Elementor throws halfway: the previous data is put back.
ewpa_reset();
ewpa_elementor_fixture( 'throw' );
$ewpa_before = $GLOBALS['ewpa_meta'][102]['_elementor_data'];
$ewpa_result = ewpa_callback( 'ewpa/elementor-update-element' )( $ewpa_update_input );
ewpa_check(
	'elementor_update_restores_the_data_when_elementor_throws',
	is_wp_error( $ewpa_result ) && 'elementor_save_failed' === $ewpa_result->get_error_code()
		&& $ewpa_before === $GLOBALS['ewpa_meta'][102]['_elementor_data']
		&& 'Original text' === $GLOBALS['ewpa_posts'][102]->post_content
);

// No document API for this post: written directly, and only this post's cache is refreshed.
ewpa_reset();
ewpa_elementor_fixture();
\Elementor\Plugin::$instance->documents->documents = array();
$ewpa_result = ewpa_callback( 'ewpa/elementor-update-element' )( $ewpa_update_input );
ewpa_check(
	'elementor_update_without_a_document_refreshes_only_this_post',
	! is_wp_error( $ewpa_result )
		&& '<p>New</p>' === ( ewpa_elementor_abc_settings()['editor'] ?? null )
		&& array( 102 ) === \Elementor\Core\Files\CSS\Post::$deleted
		&& ! isset( $GLOBALS['ewpa_meta'][102]['_elementor_element_cache'] )
		&& 0 === ewpa_elementor_site_clears()
);

\Elementor\Plugin::$instance = null;

echo PHP_EOL;
if ( $ewpa_failures > 0 ) {
	echo $ewpa_failures . ' check(s) FAILED out of ' . $ewpa_checks . '.' . PHP_EOL;
	exit( 1 );
}
echo $ewpa_checks . ' check(s) passed.' . PHP_EOL;
