<?php
/**
 * Tests for the guards shared by the generic abilities.
 *
 * Covers trash-only deletion, LearnDash essays, password-protected sources,
 * dedicated abilities that are turned off, and JetEngine SQL queries.
 *
 * Trash settings are constants and LearnDash is a set of functions, so each
 * variant of them runs in its own PHP process.
 *
 * Run with: php tests/ability-guards-test.php
 *
 * @package EnableAbilitiesForMCP
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'EWPA_TESTING', true );

$ewpa_case = isset( $argv[1], $argv[2] ) && '--case' === $argv[1] ? $argv[2] : 'main';

define( 'EMPTY_TRASH_DAYS', array( 'no-trash' => 0, 'negative-trash' => -1 )[ $ewpa_case ] ?? 30 );
define( 'MEDIA_TRASH', 'media-trash' === $ewpa_case || 'no-trash' === $ewpa_case );

/*
 * ==========================================================================
 * WORDPRESS DOUBLES
 *
 * Posts and meta live in "database" rows, with an object cache in front of the
 * posts. Meta keys are matched the way MySQL's *_ci collations do, and key and
 * value are unslashed on write, because both decide whether a guard holds.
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

class WooCommerce {}
class Tribe__Events__Main {
	const POSTTYPE = 'tribe_events';
}
class WP_Term {
	public $term_id = 9;
	public $name    = 'Main';
}
class SFWD_LMS {}

/**
 * Serves the one query the guards send: stored keys equal to a given key.
 */
class Ewpa_Test_Wpdb {
	public $postmeta = 'wp_postmeta';

	public function prepare( $query, ...$args ) {
		return $args;
	}

	public function get_col( $args ) {
		$found = array();
		foreach ( $GLOBALS['ewpa_meta'] as $row ) {
			if ( (int) $args[0] === $row['post_id'] && ewpa_collation( $args[1] ) === ewpa_collation( $row['key'] ) ) {
				$found[] = $row['key'];
			}
		}
		return array_values( array_unique( $found ) );
	}
}
$GLOBALS['wpdb'] = new Ewpa_Test_Wpdb();

/**
 * Reduces a string to what a utf8mb4_unicode_ci comparison sees.
 *
 * Case and trailing spaces do not count, full-width letters equal their ASCII
 * form, and control or zero-width characters are ignored.
 *
 * @param string $text Text.
 * @return string
 */
function ewpa_collation( string $text ): string {
	$text = preg_replace( '/[\x00-\x1F\x7F]|\xE2\x80[\x8B-\x8D]/', '', $text );
	$text = preg_replace_callback(
		'/\xEF\xBC([\x81-\xBF])|\xEF\xBD([\x80-\x9E])/',
		static function ( $match ) {
			return '' !== $match[1] ? chr( ord( $match[1] ) - 0x60 ) : chr( ord( $match[2] ) - 0x20 );
		},
		$text
	);
	return rtrim( strtolower( $text ), ' ' );
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function __( $text, $domain = '' ) {
	return $text;
}

function add_action( ...$args ) {}

function add_filter( ...$args ) {}

function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['ewpa_hooks'][ $hook ] ?? array() as $callback ) {
		$callback( ...$args );
	}
}

function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['ewpa_hooks'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

function sanitize_key( $key ) {
	return is_scalar( $key ) ? preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) : '';
}

function sanitize_text_field( $value ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
}

function sanitize_textarea_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_title( $value ) {
	return trim( preg_replace( '/[^a-z0-9_\-]+/', '-', strtolower( (string) $value ) ), '-' );
}

function esc_url_raw( $value ) {
	return (string) $value;
}

function wp_slash( $value ) {
	return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value );
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}

function wp_list_pluck( $list, $field ) {
	return array_column( $list, $field );
}

function wp_json_encode( $value, ...$args ) {
	return json_encode( $value );
}

function wp_strip_all_tags( $value ) {
	return strip_tags( (string) $value );
}

function absint( $value ) {
	return abs( (int) $value );
}

/**
 * Same test as core: a string that holds a serialized value.
 */
function is_serialized( $data ) {
	return is_string( $data ) && ( 'N;' === trim( $data ) || 1 === preg_match( '/^([adObis]):|^b:[01];/', trim( $data ) ) ) && false !== @unserialize( trim( $data ), array( 'allowed_classes' => false ) ); // phpcs:ignore
}

function maybe_unserialize( $value ) {
	return is_serialized( $value ) ? unserialize( trim( $value ), array( 'allowed_classes' => false ) ) : $value; // phpcs:ignore
}

/**
 * Same as core: arrays and objects are serialized, and so is a string that is already serialized.
 */
function maybe_serialize( $value ) {
	return is_array( $value ) || is_object( $value ) || is_serialized( $value ) ? serialize( $value ) : $value; // phpcs:ignore
}

/**
 * Stores meta values the way the database does: serialized, and read back raw
 * by get_post_meta() without a key. Off unless a test turns it on.
 *
 * @param mixed $value Unslashed value.
 * @return mixed
 */
function ewpa_stored_meta_value( $value ) {
	return empty( $GLOBALS['ewpa_real_meta'] ) ? $value : maybe_serialize( $value );
}

function get_option( $name, $default = false ) {
	return 'posts_per_page' === $name ? 10 : $default;
}

function get_current_user_id() {
	return $GLOBALS['ewpa_user'];
}

function get_userdata( $user_id ) {
	return (object) array( 'ID' => $user_id );
}

function get_the_author_meta( $field, $user_id = 0 ) {
	return 'Author ' . $user_id;
}

function post_type_exists( $type ) {
	return isset( $GLOBALS['ewpa_types'][ $type ] );
}

function get_post_type_object( $type ) {
	return $GLOBALS['ewpa_types'][ $type ] ?? null;
}

function get_post_types( $args = array(), $output = 'names' ) {
	$types = array_filter(
		$GLOBALS['ewpa_types'],
		static function ( $type ) use ( $args ) {
			foreach ( $args as $key => $value ) {
				if ( $type->$key !== $value ) {
					return false;
				}
			}
			return true;
		}
	);
	return 'objects' === $output ? $types : array_keys( $types );
}

function get_all_post_type_supports( $type ) {
	return array( 'title' => true );
}

function get_post_stati( ...$args ) {
	$stati = array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit', 'graded', 'not_graded' );
	return array_combine( $stati, $stati );
}

function wp_count_posts( $type = 'post' ) {
	$counts = array_fill_keys( get_post_stati(), 0 );
	foreach ( $GLOBALS['ewpa_db'] as $row ) {
		if ( $row['post_type'] === $type ) {
			++$counts[ $row['post_status'] ];
		}
	}
	return (object) $counts;
}

function wp_count_comments() {
	return (object) array(
		'approved'  => 0,
		'moderated' => 0,
		'spam'      => 0,
	);
}

function wp_count_terms( $taxonomy ) {
	return 0;
}

function count_users() {
	return array( 'total_users' => 1 );
}

function get_object_taxonomies( $type, $output = 'names' ) {
	return array();
}

function taxonomy_exists( $taxonomy ) {
	return false;
}

function get_taxonomy( $taxonomy ) {
	return false;
}

function wp_get_post_categories( ...$args ) {
	return array();
}

function wp_get_post_tags( ...$args ) {
	return array();
}

function wp_set_post_tags( ...$args ) {
	return array();
}

function get_post( $post = null ) {
	$id = is_object( $post ) ? $post->ID : absint( $post );
	if ( ! isset( $GLOBALS['ewpa_cache'][ $id ] ) && isset( $GLOBALS['ewpa_db'][ $id ] ) ) {
		$GLOBALS['ewpa_cache'][ $id ] = $GLOBALS['ewpa_db'][ $id ];
	}
	return isset( $GLOBALS['ewpa_cache'][ $id ] ) ? (object) $GLOBALS['ewpa_cache'][ $id ] : null;
}

function clean_post_cache( $post ) {
	unset( $GLOBALS['ewpa_cache'][ is_object( $post ) ? $post->ID : absint( $post ) ] );
}

function get_post_type( $post = null ) {
	$post = get_post( $post );
	return $post ? $post->post_type : false;
}

function get_post_status( $post = null ) {
	$post = get_post( $post );
	return $post ? $post->post_status : false;
}

function get_the_title( $post_id ) {
	$post = get_post( $post_id );
	return $post ? $post->post_title : '';
}

function get_term( $term, $taxonomy = '' ) {
	$GLOBALS['ewpa_term_reads'][] = array( $term, $taxonomy );
	return null;
}

function get_comments( $args = array() ) {
	return $GLOBALS['ewpa_comments'] ?? array();
}

function get_permalink( $post_id ) {
	return 'https://example.test/' . ( get_post( $post_id )->post_name ?? '' );
}

function get_edit_post_link( $post_id, $context = 'display' ) {
	return 'https://example.test/wp-admin/post.php?post=' . $post_id;
}

function get_post_thumbnail_id( $post_id ) {
	return 0;
}

function get_the_post_thumbnail_url( ...$args ) {
	return false;
}

function set_post_thumbnail( ...$args ) {
	return true;
}

function wp_is_post_revision( $post_id ) {
	$post = get_post( $post_id );
	return $post && 'revision' === $post->post_type ? (int) $post->post_parent : false;
}

function wp_insert_post( $data, $wp_error = false ) {
	$id = $GLOBALS['ewpa_next_id']++;

	$GLOBALS['ewpa_db'][ $id ] = array_merge(
		ewpa_row( $id, $data['post_type'], $GLOBALS['ewpa_user'] ),
		wp_unslash( $data )
	);
	return $id;
}

function wp_update_post( $data, $wp_error = false ) {
	$id = absint( $data['ID'] );
	if ( ! isset( $GLOBALS['ewpa_db'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post' ) : 0;
	}
	$GLOBALS['ewpa_db'][ $id ] = apply_filters( 'wp_insert_post_data', array_merge( $GLOBALS['ewpa_db'][ $id ], wp_unslash( $data ) ) );
	clean_post_cache( $id );
	return $id;
}

/**
 * Same decisions as core 7.1.5: without trash it deletes permanently.
 */
function wp_trash_post( $post_id = 0 ) {
	if ( ! EMPTY_TRASH_DAYS ) {
		return wp_delete_post( $post_id, true );
	}
	$post = get_post( $post_id );
	if ( ! $post ) {
		return $post;
	}
	if ( 'trash' === $post->post_status ) {
		return false;
	}
	$check = apply_filters( 'pre_trash_post', null, $post, $post->post_status );
	if ( null !== $check ) {
		return $check;
	}
	do_action( 'wp_trash_post', $post_id, $post->post_status );
	if ( ! wp_update_post( array( 'ID' => $post_id, 'post_status' => 'trash' ) ) ) {
		return false;
	}
	do_action( 'trashed_post', $post_id, $post->post_status );
	return $post;
}

/**
 * Same decisions as core 7.1.5: only posts and pages go through the trash.
 */
function wp_delete_post( $post_id = 0, $force_delete = false ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return $post;
	}
	if ( ! $force_delete && in_array( $post->post_type, array( 'post', 'page' ), true ) && 'trash' !== $post->post_status && EMPTY_TRASH_DAYS ) {
		return wp_trash_post( $post_id );
	}
	if ( 'attachment' === $post->post_type && ! $force_delete && EMPTY_TRASH_DAYS && MEDIA_TRASH && 'trash' !== $post->post_status ) {
		return wp_trash_post( $post_id );
	}
	$check = apply_filters( 'pre_delete_post', null, $post, $force_delete );
	if ( null !== $check ) {
		return $check;
	}
	unset( $GLOBALS['ewpa_db'][ (int) $post_id ] );
	clean_post_cache( $post_id );
	return $post;
}

function add_post_meta( $post_id, $key, $value ) {
	$parent = wp_is_post_revision( $post_id );

	$GLOBALS['ewpa_meta'][] = array(
		'post_id' => (int) ( $parent ? $parent : $post_id ),
		'key'     => wp_unslash( $key ),
		'value'   => ewpa_stored_meta_value( wp_unslash( $value ) ),
	);
	return true;
}

function update_post_meta( $post_id, $key, $value ) {
	$parent  = wp_is_post_revision( $post_id );
	$post_id = (int) ( $parent ? $parent : $post_id );
	$updated = false;
	foreach ( $GLOBALS['ewpa_meta'] as $index => $row ) {
		if ( $row['post_id'] === $post_id && ewpa_collation( $row['key'] ) === ewpa_collation( wp_unslash( $key ) ) ) {
			$GLOBALS['ewpa_meta'][ $index ]['value'] = ewpa_stored_meta_value( wp_unslash( $value ) );
			$updated                                 = true;
		}
	}
	return $updated ? true : add_post_meta( $post_id, $key, $value );
}

function get_post_meta( $post_id, $key = '', $single = false ) {
	$all = array();
	foreach ( $GLOBALS['ewpa_meta'] as $row ) {
		if ( $row['post_id'] === (int) $post_id ) {
			$all[ $row['key'] ][] = $row['value'];
		}
	}
	if ( '' === $key ) {
		return $all;
	}
	$values = $all[ $key ] ?? array();
	if ( ! empty( $GLOBALS['ewpa_real_meta'] ) ) {
		$values = array_map( 'maybe_unserialize', $values );
	}
	return $single ? ( $values[0] ?? '' ) : $values;
}

/**
 * Same test as core, which looks at the first byte only.
 */
function is_protected_meta( $key, $type = '' ) {
	$clean = preg_replace( '/[^\x20-\x7E\p{L}]/', '', $key );
	return strlen( $clean ) > 0 && '_' === $clean[0];
}

/**
 * Supports the arguments the listings send, applied in the order SQL applies them.
 */
function get_posts( $args = array() ) {
	$args = array_merge(
		array(
			'post_type'   => 'post',
			'post_status' => 'publish',
			'numberposts' => 5,
		),
		$args
	);
	$rows = array_filter(
		$GLOBALS['ewpa_db'],
		static function ( $row ) use ( $args ) {
			return $row['post_type'] === $args['post_type']
				&& ( 'any' === $args['post_status'] || $row['post_status'] === $args['post_status'] )
				&& ( empty( $args['author'] ) || (int) $row['post_author'] === (int) $args['author'] )
				&& ( empty( $args['post__in'] ) || in_array( $row['ID'], $args['post__in'], true ) )
				&& ( empty( $args['s'] ) || false !== stripos( $row['post_title'] . ' ' . $row['post_content'], $args['s'] ) );
		}
	);
	usort(
		$rows,
		static function ( $a, $b ) use ( $args ) {
			$order = 'title' === ( $args['orderby'] ?? '' ) ? strcmp( $a['post_title'], $b['post_title'] ) : $a['ID'] - $b['ID'];
			return 'ASC' === ( $args['order'] ?? 'DESC' ) ? $order : -$order;
		}
	);
	$limit = (int) $args['numberposts'];
	if ( 0 === $limit ) {
		$limit = 10;
	}
	$rows = $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
	return array_map(
		static function ( $row ) {
			return (object) $row;
		},
		$rows
	);
}

/**
 * Maps per-post capabilities the way map_meta_cap() does, revisions included.
 */
function current_user_can( $capability, ...$args ) {
	$caps = $GLOBALS['ewpa_caps'];

	if ( 'edit_post_meta' === $capability ) {
		return current_user_can( 'edit_post', $args[0] )
			&& ( ! is_protected_meta( $args[1], 'post' ) || in_array( $args[1], $caps, true ) );
	}
	if ( ! in_array( $capability, array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ), true ) ) {
		return in_array( $capability, $caps, true );
	}

	$post = get_post( $args[0] ?? 0 );
	if ( $post && 'revision' === $post->post_type ) {
		$post = get_post( $post->post_parent );
	}
	$type = $post ? get_post_type_object( $post->post_type ) : null;
	if ( ! $type ) {
		return false;
	}
	$own = $GLOBALS['ewpa_user'] && (int) $post->post_author === $GLOBALS['ewpa_user'];
	if ( 'read_post' === $capability && ( $own || ! in_array( $post->post_status, array( 'draft', 'pending', 'private', 'trash' ), true ) ) ) {
		return in_array( 'read', $caps, true );
	}
	if ( 'publish_post' === $capability ) {
		return in_array( $type->cap->publish_posts, $caps, true );
	}
	return in_array( $own ? $type->cap->edit_posts : $type->cap->edit_others_posts, $caps, true );
}

function current_theme_supports( ...$args ) {
	return false;
}

function wp_is_block_theme() {
	return false;
}

function wp_get_nav_menu_object( $menu ) {
	return new WP_Term();
}

function wp_get_nav_menu_items( $menu_id ) {
	return $GLOBALS['ewpa_menu_items'];
}

function wp_update_nav_menu_item( $menu_id, $item_id, $args ) {
	$GLOBALS['ewpa_menu_args'] = $args;
	return 900;
}

function wp_setup_nav_menu_item( $item ) {
	// Core falls back to the title of the linked post.
	return (object) array( 'title' => get_the_title( $GLOBALS['ewpa_menu_args']['menu-item-object-id'] ?? 0 ) );
}

/*
 * Plugin doubles.
 */

if ( 'hpos' === $ewpa_case ) {
	class Ewpa_Test_Order_Util {
		public static function custom_orders_table_usage_is_enabled() {
			return true;
		}
	}
	class_alias( 'Ewpa_Test_Order_Util', 'Automattic\WooCommerce\Utilities\OrderUtil' );
}

function wc_get_order_types( $for = '' ) {
	return array( 'shop_order', 'shop_order_refund', 'shop_custom_order' );
}

if ( 'no-learndash' !== $ewpa_case ) {
	// As in LearnDash, user 0 means "the current user" and is never an admin or a leader when logged out.
	function learndash_is_admin_user( $user = 0 ) {
		return $user && 1 === (int) $user ? true : null;
	}
	function learndash_is_group_leader_user( $user = 0 ) {
		return $user && 5 === (int) $user ? true : null;
	}
}
if ( 'no-learndash' !== $ewpa_case && 'partial-learndash' !== $ewpa_case ) {
	function learndash_check_group_leader_course_user_intersect( $leader = 0, $user = 0, $course = 0 ) {
		// Leader 5 shares a group with student 3, and only for course 70.
		return 5 === $leader && 3 === (int) $user && 70 === $course;
	}
}

class Ewpa_Test_Je_Data {
	public function get_item_for_edit( $id ) {
		return $GLOBALS['ewpa_je_items'][ $id ] ?? false;
	}
	public function set_request( $request ) {
		$GLOBALS['ewpa_je_request'] = $request;
	}
	public function edit_item( $redirect = true ) {
		return true;
	}
}
class Ewpa_Test_Je_Manager {
	public $data;
	public static function instance() {
		$manager       = new self();
		$manager->data = new Ewpa_Test_Je_Data();
		return $manager;
	}
}
class Ewpa_Test_Je_Controller {
	public static function get_converter( $type ) {
		$GLOBALS['ewpa_je_converters'][] = $type;
		return null;
	}
}
class Ewpa_Test_Je {
	// The ability requires this file to load the converters; this test is already loaded.
	public function plugin_path( $path ) {
		$GLOBALS['ewpa_je_converters'][] = $path;
		return __FILE__;
	}
}
class_alias( 'Ewpa_Test_Je_Manager', 'Jet_Engine\Query_Builder\Manager' );
class_alias( 'Ewpa_Test_Je_Controller', 'Jet_Engine\Query_Builder\MCP\Controller' );
function jet_engine() {
	return new Ewpa_Test_Je();
}

function pll_set_post_language( $post_id, $language ) {}
function pll_get_post_language( $post_id, $field = 'slug' ) {
	return 'en';
}
function pll_get_post_translations( $post_id ) {
	return $GLOBALS['ewpa_translations'];
}
function pll_save_post_translations( $translations ) {
	$GLOBALS['ewpa_translations'] = $translations;
}

/*
 * Plugin functions from the main file.
 */

function ewpa_is_ability_enabled( $key ) {
	return ! in_array( $key, $GLOBALS['ewpa_off'], true );
}

function ewpa_get_seo_meta_keys() {
	return apply_filters(
		'ewpa_seo_meta_keys',
		array(
			'title'       => 'seo_title',
			'description' => 'seo_desc',
		)
	);
}

function ewpa_run_migrations() {}

function ewpa_register_ability_with_log( $name, $args ) {
	$GLOBALS['ewpa_registered'][ $name ] = $args;
}

$GLOBALS['ewpa_off'] = array();
require dirname( __DIR__ ) . '/includes/multilanguage.php';
if ( file_exists( dirname( __DIR__ ) . '/includes/ability-guards.php' ) ) {
	require dirname( __DIR__ ) . '/includes/ability-guards.php';
}
require dirname( __DIR__ ) . '/includes/abilities.php';

/*
 * ==========================================================================
 * HARNESS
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
	global $ewpa_checks, $ewpa_failures;
	++$ewpa_checks;
	if ( ! $condition ) {
		++$ewpa_failures;
	}
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
}

/**
 * Builds a post row.
 *
 * @param int    $id     Post ID.
 * @param string $type   Post type.
 * @param int    $author Author ID.
 * @param array  $fields Other fields.
 * @return array
 */
function ewpa_row( int $id, string $type, int $author, array $fields = array() ): array {
	return array_merge(
		array(
			'ID'             => $id,
			'post_type'      => $type,
			'post_author'    => $author,
			'post_status'    => 'publish',
			'post_title'     => 'Title ' . $id,
			'post_name'      => 'slug-' . $id,
			'post_content'   => 'Content ' . $id,
			'post_excerpt'   => 'Excerpt ' . $id,
			'post_password'  => '',
			'post_parent'    => 0,
			'menu_order'     => 0,
			'post_date'      => '2026-01-01 00:00:00',
			'post_modified'  => '2026-01-01 00:00:00',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		),
		$fields
	);
}

/**
 * Resets the site and logs in an administrator (user 1) with every ability on.
 */
function ewpa_reset(): void {
	$GLOBALS['ewpa_types'] = array();
	$suffixes              = array(
		// Type => array( capability suffix or single capability, built in, public ).
		'post'                 => array( 'posts', true, true ),
		'page'                 => array( 'pages', true, true ),
		'attachment'           => array( 'posts', true, true ),
		'revision'             => array( 'posts', true, false ),
		'nav_menu_item'        => array( 'edit_theme_options', true, false ),
		'wp_template'          => array( 'edit_theme_options', true, false ),
		'wp_template_part'     => array( 'edit_theme_options', true, false ),
		'wp_font_face'         => array( 'edit_theme_options', true, false ),
		'custom_css'           => array( 'edit_theme_options', true, false ),
		'book'                 => array( 'posts', false, true ),
		'shop_order'           => array( 'posts', false, false ),
		'shop_order_placehold' => array( 'posts', false, false ),
		'tribe_events'         => array( 'posts', false, true ),
		'sfwd-essays'          => array( 'essays', false, true ),
		'elementor_library'    => array( 'posts', false, true ),
		// Elementor Pro registers it as not public but shown in REST, so the CPT abilities accept it.
		'elementor_snippet'    => array( 'manage_options', false, false ),
	);
	foreach ( $suffixes as $name => $config ) {
		list( $suffix, $builtin, $public ) = $config;

		$caps = array();
		foreach ( array( 'edit_posts', 'edit_others_posts', 'publish_posts', 'create_posts', 'delete_posts' ) as $cap ) {
			$caps[ $cap ] = strpos( $suffix, '_' ) ? $suffix : str_replace( array( 'create', 'posts' ), array( 'edit', $suffix ), $cap );
		}
		$GLOBALS['ewpa_types'][ $name ] = (object) array(
			'name'         => $name,
			'label'        => $name,
			'description'  => '',
			'hierarchical' => false,
			'rest_base'    => '',
			'menu_icon'    => '',
			'public'       => $public,
			'show_in_rest' => $public || 'elementor_snippet' === $name,
			'_builtin'     => $builtin,
			'cap'          => (object) $caps,
			'labels'       => (object) array( 'singular_name' => $name ),
		);
	}

	$rows = array(
		ewpa_row( 10, 'post', 2 ),
		ewpa_row( 11, 'page', 2 ),
		ewpa_row( 12, 'book', 2 ),
		ewpa_row( 13, 'attachment', 2, array( 'post_status' => 'inherit' ) ),
		ewpa_row( 14, 'post', 2, array( 'post_status' => 'trash' ) ),
		ewpa_row( 15, 'book', 2, array( 'post_status' => 'trash' ) ),
		ewpa_row( 16, 'revision', 2, array( 'post_parent' => 10, 'post_status' => 'inherit' ) ),
		ewpa_row( 17, 'wp_font_face', 2 ),
		ewpa_row( 18, 'custom_css', 2 ),
		ewpa_row( 19, 'gone_type', 2 ),
		ewpa_row( 20, 'wp_template', 1 ),
		ewpa_row( 21, 'wp_template_part', 1 ),
		ewpa_row( 22, 'nav_menu_item', 1 ),
		ewpa_row( 23, 'elementor_snippet', 1 ),
		ewpa_row( 24, 'elementor_library', 1 ),
		ewpa_row( 25, 'page', 1 ),
		ewpa_row( 26, 'revision', 1, array( 'post_parent' => 20, 'post_status' => 'inherit' ) ),
		ewpa_row( 27, 'revision', 1, array( 'post_parent' => 23, 'post_status' => 'inherit' ) ),
		ewpa_row( 28, 'revision', 1, array( 'post_parent' => 25, 'post_status' => 'inherit' ) ),
		ewpa_row( 29, 'nav_menu_item', 1, array( 'post_status' => 'draft' ) ),
		ewpa_row( 30, 'shop_order', 1 ),
		ewpa_row( 31, 'shop_order_placehold', 1 ),
		// Essays: 40 and 41 by student 3 (courses 70 and 71), 42 by student 4 (course 70), 43 graded.
		ewpa_row( 40, 'sfwd-essays', 3, array( 'post_title' => 'M own essay' ) ),
		ewpa_row( 41, 'sfwd-essays', 3, array( 'post_title' => 'N own essay' ) ),
		ewpa_row( 42, 'sfwd-essays', 4, array( 'post_title' => 'A secret essay' ) ),
		ewpa_row( 43, 'sfwd-essays', 4, array( 'post_title' => 'B secret graded', 'post_status' => 'graded' ) ),
		ewpa_row( 44, 'revision', 4, array( 'post_parent' => 42, 'post_status' => 'inherit' ) ),
		ewpa_row( 50, 'post', 2, array( 'post_password' => 'pw' ) ),
		ewpa_row( 51, 'revision', 2, array( 'post_parent' => 50, 'post_status' => 'inherit' ) ),
		ewpa_row( 60, 'tribe_events', 3 ),
		ewpa_row( 61, 'book', 3, array( 'post_title' => 'A venue' ) ),
	);
	$GLOBALS['ewpa_db']    = array_column( $rows, null, 'ID' );
	$GLOBALS['ewpa_cache'] = array();
	$GLOBALS['ewpa_meta']  = array();
	foreach ( array( 40 => 70, 41 => 71, 42 => 70, 43 => 70 ) as $essay => $course ) {
		add_post_meta( $essay, 'course_id', (string) $course );
		add_post_meta( $essay, 'upload', 'https://example.test/secret-upload.pdf' );
	}
	add_post_meta( 25, '_elementor_data', '[]' );
	add_post_meta( 23, '_elementor_code', '<script>old()</script>' );

	$GLOBALS['ewpa_hooks']         = array();
	$GLOBALS['ewpa_next_id']       = 500;
	$GLOBALS['ewpa_off']           = array();
	$GLOBALS['ewpa_translations']  = array();
	$GLOBALS['ewpa_menu_items']    = array();
	$GLOBALS['ewpa_menu_args']     = array();
	$GLOBALS['ewpa_je_request']    = null;
	$GLOBALS['ewpa_je_converters'] = array();
	$GLOBALS['ewpa_je_items']      = array();
	ewpa_login( 1 );
}

/**
 * Logs in a user.
 *
 * 1 administrator, 2 editor who cannot see essays, 3 and 4 students,
 * 5 LearnDash group leader, 6 contributor, 7 staff who edit every essay but
 * have no LearnDash role.
 *
 * @param int $user_id User ID.
 */
function ewpa_login( int $user_id ): void {
	$staff  = array( 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'delete_posts', 'edit_pages', 'edit_others_pages', 'publish_pages' );
	$essays = array( 'edit_essays', 'edit_others_essays', 'publish_essays', 'delete_essays' );

	$GLOBALS['ewpa_user'] = $user_id;
	$GLOBALS['ewpa_caps'] = array(
		1 => array_merge( $staff, $essays, array( 'manage_options', 'edit_theme_options', 'edit_tribe_events' ) ),
		2 => $staff,
		5 => array_merge( array( 'read' ), $essays ),
		6 => array( 'read', 'edit_posts', 'delete_posts' ),
		7 => array_merge( $staff, $essays, array( 'edit_theme_options', 'edit_tribe_events' ) ),
	)[ $user_id ] ?? ( $user_id ? array( 'read' ) : array() );
}

/**
 * Runs an ability the way core does: permission check first, then the callback.
 *
 * @param string $ability Ability name without the ewpa/ prefix.
 * @param array  $input   Input.
 * @return mixed
 */
function ewpa_run( string $ability, array $input = array() ) {
	$definition = $GLOBALS['ewpa_registered'][ 'ewpa/' . $ability ];
	$allowed    = $definition['permission_callback']( $input );
	if ( true !== $allowed ) {
		return is_wp_error( $allowed ) ? $allowed : new WP_Error( 'ability_invalid_permissions' );
	}
	return $definition['execute_callback']( $input );
}

/**
 * Tells whether a result is an error with one code and, optionally, some text.
 *
 * @param mixed  $result Result.
 * @param string $code   Expected code.
 * @param string $text   Text the message must contain.
 * @return bool
 */
function ewpa_is_error( $result, string $code, string $text = '' ): bool {
	return is_wp_error( $result ) && $result->get_error_code() === $code
		&& ( '' === $text || false !== strpos( $result->get_error_message(), $text ) );
}

/**
 * Tells whether neither posts nor meta changed since the last reset.
 *
 * @return bool
 */
function ewpa_unchanged(): bool {
	$now   = array( $GLOBALS['ewpa_db'], $GLOBALS['ewpa_meta'] );
	$user  = $GLOBALS['ewpa_user'];
	$off   = $GLOBALS['ewpa_off'];
	$hooks = $GLOBALS['ewpa_hooks'];
	ewpa_reset();
	$same                  = array( $GLOBALS['ewpa_db'], $GLOBALS['ewpa_meta'] ) === $now;
	$GLOBALS['ewpa_off']   = $off;
	$GLOBALS['ewpa_hooks'] = $hooks;
	ewpa_login( $user );
	return $same;
}

/**
 * Checks that a deletion is refused with a code and leaves everything as it was.
 *
 * @param string $label   Label.
 * @param string $ability Ability.
 * @param int    $post_id Post ID.
 * @param string $code    Expected code.
 * @param array  $input   Other input.
 * @param string $text    Text the message must contain.
 */
function ewpa_check_not_deleted( string $label, string $ability, int $post_id, string $code, array $input = array(), string $text = '' ): void {
	$result = ewpa_run( $ability, array_merge( array( 'post_id' => $post_id ), $input ) );
	$same   = ewpa_unchanged(); // Also resets the site, so a failed check does not affect the next one.
	ewpa_check( $label, $same && ewpa_is_error( $result, $code, $text ) );
}

ewpa_reset();
ewpa_register_custom_abilities();
ewpa_register_menu_abilities();

// Other suites reuse these doubles and helpers without running the cases below.
if ( defined( 'EWPA_HARNESS_ONLY' ) ) {
	return;
}

/*
 * ==========================================================================
 * CASES THAT NEED THEIR OWN PROCESS
 * ==========================================================================
 */

if ( 'no-trash' === $ewpa_case || 'negative-trash' === $ewpa_case ) {
	// EMPTY_TRASH_DAYS = 0 makes wp_trash_post() delete permanently; a negative value empties the trash on the next cron run.
	foreach ( array( 10 => 'delete-post', 11 => 'delete-post', 13 => 'delete-post', 12 => 'delete-cpt-item' ) as $id => $ability ) {
		ewpa_reset();
		ewpa_check_not_deleted( "{$ability}_{$id}_is_refused", $ability, $id, 'trash_disabled' );
	}
} elseif ( 'media-trash' === $ewpa_case ) {
	$result = ewpa_run( 'delete-post', array( 'post_id' => 13 ) );
	ewpa_check( 'attachment_goes_to_the_media_trash', true === ( $result['deleted'] ?? null ) && 'trash' === ( $GLOBALS['ewpa_db'][13]['post_status'] ?? '' ) );
	$result = ewpa_run( 'delete-post', array( 'post_id' => 13 ) );
	ewpa_check( 'trashed_attachment_is_not_deleted', ewpa_is_error( $result, 'already_trashed' ) && isset( $GLOBALS['ewpa_db'][13] ) );
} elseif ( 'hpos' === $ewpa_case ) {
	// With HPOS the order is not its post, so trashing the post would not trash the order.
	ewpa_check_not_deleted( 'order_post_is_refused', 'delete-post', 30, 'trash_not_supported' );
	ewpa_check_not_deleted( 'placeholder_is_refused', 'delete-post', 31, 'trash_not_supported' );
	$result = ewpa_run( 'delete-post', array( 'post_id' => 10 ) );
	ewpa_check( 'other_posts_still_go_to_the_trash', true === ( $result['deleted'] ?? null ) );
} elseif ( 'no-learndash' === $ewpa_case || 'partial-learndash' === $ewpa_case ) {
	ewpa_login( 5 );
	ewpa_check( 'leader_is_refused', ewpa_is_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 40 ) ), 'forbidden' ) );
	ewpa_check( 'leader_lists_nothing', array() === ewpa_run( 'get-cpt-items', array( 'post_type' => 'sfwd-essays' ) ) );
	ewpa_login( 3 );
	ewpa_check( 'student_is_refused', ewpa_is_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 42 ) ), 'forbidden' ) );
	ewpa_check( 'author_still_reads', ! is_wp_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 40 ) ) ) );
	ewpa_check( 'other_types_are_not_affected', ! is_wp_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 12 ) ) ) );
	if ( 'no-learndash' === $ewpa_case ) {
		ewpa_login( 1 );
		ewpa_check( 'administrator_cannot_be_confirmed_and_is_refused', ewpa_is_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 40 ) ), 'forbidden' ) );
	}
}

if ( 'main' !== $ewpa_case ) {
	exit( $ewpa_failures > 0 ? 1 : 0 );
}

foreach ( array( 'no-trash', 'negative-trash', 'media-trash', 'hpos', 'no-learndash', 'partial-learndash' ) as $ewpa_child ) {
	$ewpa_output = array();
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --case ' . escapeshellarg( $ewpa_child ) . ' 2>&1', $ewpa_output, $ewpa_code );
	foreach ( preg_grep( '/^(PASS|FAIL) /', $ewpa_output ) as $ewpa_line ) {
		ewpa_check( $ewpa_child . ': ' . substr( $ewpa_line, 5 ), 'PASS' === substr( $ewpa_line, 0, 4 ) );
	}
	if ( 0 !== $ewpa_code && ! preg_grep( '/^FAIL /', $ewpa_output ) ) {
		ewpa_check( $ewpa_child . ': ' . implode( ' ', $ewpa_output ), false );
	}
}

/*
 * ==========================================================================
 * S3 — DELETION USES THE TRASH ONLY
 * ==========================================================================
 */

foreach ( array( 10 => 'delete-post', 11 => 'delete-post', 12 => 'delete-cpt-item' ) as $id => $ability ) {
	foreach ( array( true, 1, 'true', 'TRUE', '1', ' true ', 'yes', array( 1 ) ) as $value ) {
		ewpa_reset();
		ewpa_check_not_deleted( "s3_{$ability}_{$id}_refuses_force_delete_" . json_encode( $value ), $ability, $id, 'force_delete_not_allowed', array( 'force_delete' => $value ) );
	}
	foreach ( array( null, false, 0, '0', 'false', 'False', '' ) as $value ) {
		ewpa_reset();
		$result = ewpa_run( $ability, array( 'post_id' => $id, 'force_delete' => $value ) );
		ewpa_check( "s3_{$ability}_{$id}_trashes_with_force_delete_" . json_encode( $value ), true === ( $result['deleted'] ?? null ) && 'trash' === ( $GLOBALS['ewpa_db'][ $id ]['post_status'] ?? '' ) );
	}
}

// wp_delete_post() without force deletes every type but posts and pages permanently.
ewpa_reset();
$result = ewpa_run( 'delete-post', array( 'post_id' => 12 ) );
ewpa_check( 's3_delete_post_moves_a_custom_type_to_the_trash', true === ( $result['deleted'] ?? null ) && 'trash' === ( $GLOBALS['ewpa_db'][12]['post_status'] ?? '' ) );

ewpa_reset();
$result = ewpa_run( 'delete-post', array( 'post_id' => 20 ) );
ewpa_check( 's3_template_goes_to_the_trash', true === ( $result['deleted'] ?? null ) && 'trash' === ( $GLOBALS['ewpa_db'][20]['post_status'] ?? '' ) );

// Without HPOS an order is its post, so these would change its status without the human confirmation.
ewpa_reset();
ewpa_check_not_deleted( 's2_order_cannot_be_trashed_without_hpos', 'delete-post', 30, 'trash_not_supported' );
foreach ( array( 'draft', 'pending', 'private' ) as $ewpa_status ) {
	ewpa_reset();
	$result = ewpa_run( 'update-post', array( 'post_id' => 30, 'title' => 'New', 'status' => $ewpa_status ) );
	ewpa_check( "s2_update_post_cannot_set_an_order_to_{$ewpa_status}", ewpa_unchanged() && ewpa_is_error( $result, 'order_status_not_allowed', 'ewpa/wc-update-order-status' ) );
}
ewpa_reset();
$result = ewpa_run( 'update-post', array( 'post_id' => 30, 'title' => 'New title' ) );
ewpa_check( 's2_update_post_without_a_status_still_works_on_an_order', ! is_wp_error( $result ) && 'New title' === $GLOBALS['ewpa_db'][30]['post_title'] && 'publish' === $GLOBALS['ewpa_db'][30]['post_status'] );
ewpa_reset();
$result = ewpa_run( 'update-post', array( 'post_id' => 10, 'status' => 'draft' ) );
ewpa_check( 's2_update_post_still_changes_the_status_of_a_post', ! is_wp_error( $result ) && 'draft' === $GLOBALS['ewpa_db'][10]['post_status'] );

// Real order statuses are not the ones of posts, so "publish" is a change too.
foreach ( array( 'publish', 'draft' ) as $ewpa_status ) {
	ewpa_reset();
	$GLOBALS['ewpa_db'][30]['post_status'] = 'wc-processing';
	clean_post_cache( 30 );
	$result = ewpa_run( 'update-post', array( 'post_id' => 30, 'status' => $ewpa_status ) );
	ewpa_check( "s2_update_post_cannot_set_a_processing_order_to_{$ewpa_status}", 'wc-processing' === $GLOBALS['ewpa_db'][30]['post_status'] && ewpa_is_error( $result, 'order_status_not_allowed' ) );
}

// Order types added by other plugins.
foreach ( array(
	'delete-post' => array( array(), 'trash_not_supported' ),
	'update-post' => array( array( 'status' => 'draft' ), 'order_status_not_allowed' ),
) as $ability => $case ) {
	ewpa_reset();
	$GLOBALS['ewpa_types']['shop_custom_order'] = $GLOBALS['ewpa_types']['shop_order'];
	$GLOBALS['ewpa_db'][32]                     = ewpa_row( 32, 'shop_custom_order', 1 );
	$result                                     = ewpa_run( $ability, array_merge( array( 'post_id' => 32 ), $case[0] ) );
	ewpa_check( "s2_{$ability}_refuses_other_order_types", 'publish' === ( $GLOBALS['ewpa_db'][32]['post_status'] ?? '' ) && ewpa_is_error( $result, $case[1] ) );
}

// A site can open private types to the CPT abilities with a filter.
$ewpa_allow_orders = static function ( $types ) {
	return array_merge( $types, array( 'shop_order' ) );
};
ewpa_reset();
$GLOBALS['ewpa_hooks']['ewpa_manageable_private_post_types'] = array( $ewpa_allow_orders );
$result = ewpa_run( 'update-cpt-item', array( 'post_id' => 30, 'status' => 'draft' ) );
ewpa_check( 's2_update_cpt_item_cannot_change_an_order_status', ewpa_unchanged() && ewpa_is_error( $result, 'order_status_not_allowed' ) );
ewpa_reset();
$GLOBALS['ewpa_hooks']['ewpa_manageable_private_post_types'] = array( $ewpa_allow_orders );
$result = ewpa_run( 'delete-cpt-item', array( 'post_id' => 30 ) );
ewpa_check( 's2_delete_cpt_item_cannot_trash_an_order', ewpa_unchanged() && ewpa_is_error( $result, 'trash_not_supported' ) );
ewpa_reset();
$result = ewpa_run( 'update-cpt-item', array( 'post_id' => 12, 'status' => 'draft' ) );
ewpa_check( 's2_update_cpt_item_still_changes_other_statuses', ! is_wp_error( $result ) && 'draft' === $GLOBALS['ewpa_db'][12]['post_status'] );

// Comments on an essay must not reveal its title. Leader 5 may read essay 40, but not 42.
foreach ( array( array( 1, 42, 'A secret essay' ), array( 2, 42, '' ), array( 5, 42, '' ), array( 5, 40, 'M own essay' ) ) as list( $ewpa_reader, $ewpa_essay, $ewpa_title ) ) {
	ewpa_reset();
	ewpa_login( $ewpa_reader );
	$GLOBALS['ewpa_caps'][]   = 'moderate_comments';
	$GLOBALS['ewpa_comments'] = array();
	foreach ( array( $ewpa_essay, 10 ) as $ewpa_post_id ) {
		$GLOBALS['ewpa_comments'][] = (object) array(
			'comment_ID'       => $ewpa_post_id,
			'comment_post_ID'  => $ewpa_post_id,
			'comment_author'   => 'Visitor',
			'comment_content'  => 'Text',
			'comment_date'     => '2026-01-01 00:00:00',
			'comment_approved' => '1',
		);
	}
	$result = ewpa_run( 'get-comments' );
	ewpa_check( "s4a_get_comments_title_of_essay_{$ewpa_essay}_for_user_{$ewpa_reader}", is_array( $result ) && $ewpa_title === $result[0]['post_title'] && 'Text' === $result[0]['comment_content'] );
	ewpa_check( "s4a_get_comments_keeps_other_titles_with_essay_{$ewpa_essay}_for_user_{$ewpa_reader}", is_array( $result ) && 'Title 10' === $result[1]['post_title'] );
}

ewpa_reset();
ewpa_check_not_deleted( 's3_post_already_in_the_trash_is_kept', 'delete-post', 14, 'already_trashed' );
ewpa_check_not_deleted( 's3_item_already_in_the_trash_is_kept', 'delete-cpt-item', 15, 'already_trashed' );
ewpa_check_not_deleted( 's3_attachment_is_kept_without_media_trash', 'delete-post', 13, 'trash_disabled' );
ewpa_check_not_deleted( 's3_revision_is_kept', 'delete-post', 16, 'trash_not_supported' );
ewpa_check_not_deleted( 's3_font_face_is_kept', 'delete-post', 17, 'trash_not_supported' );
ewpa_check_not_deleted( 's3_custom_css_is_kept', 'delete-post', 18, 'trash_not_supported' );
ewpa_check_not_deleted( 's3_placeholder_order_is_kept', 'delete-post', 31, 'trash_not_supported' );
ewpa_check_not_deleted( 's3_menu_item_points_to_its_own_ability', 'delete-post', 22, 'trash_not_supported', array(), 'ewpa/remove-menu-item' );
ewpa_check_not_deleted( 's3_unregistered_type_keeps_its_error', 'delete-post', 19, 'forbidden' );
ewpa_check_not_deleted( 's3_missing_post_keeps_its_error', 'delete-post', 999, 'not_found' );
ewpa_check_not_deleted( 's3_builtin_type_keeps_its_error', 'delete-cpt-item', 10, 'builtin_type' );

ewpa_login( 6 );
ewpa_check_not_deleted( 's3_permission_still_comes_first', 'delete-post', 10, 'forbidden', array( 'force_delete' => true ) );

foreach ( array( 'object' => (object) array( 'ID' => 12 ), 'true' => true, 'false' => false ) as $name => $value ) {
	foreach ( array( 10 => 'delete-post', 12 => 'delete-cpt-item' ) as $id => $ability ) {
		ewpa_reset();
		$GLOBALS['ewpa_hooks']['pre_trash_post'][] = static function () use ( $value ) {
			return $value;
		};
		ewpa_check_not_deleted( "s3_{$ability}_reports_a_trash_stopped_by_a_filter_returning_{$name}", $ability, $id, 'delete_failed' );
	}
}

// A type whose status is put back on save never reaches the trash, even though core returns the post.
ewpa_reset();
$GLOBALS['ewpa_hooks']['wp_insert_post_data'][] = static function ( $data ) {
	$data['post_status'] = 'publish';
	return $data;
};
ewpa_check_not_deleted( 's3_reports_a_trash_status_that_did_not_stick', 'delete-cpt-item', 12, 'delete_failed' );

// The real status counts, not a cached one.
ewpa_reset();
$GLOBALS['ewpa_hooks']['trashed_post'][] = static function ( $id ) {
	get_post( $id );
	$GLOBALS['ewpa_db'][ $id ]['post_status'] = 'publish';
};
$result = ewpa_run( 'delete-cpt-item', array( 'post_id' => 12 ) );
ewpa_check( 's3_checks_the_stored_status', ewpa_is_error( $result, 'delete_failed' ) );

ewpa_reset();
$GLOBALS['ewpa_hooks']['trashed_post'][] = static function ( $id ) {
	wp_delete_post( $id, true );
};
$result = ewpa_run( 'delete-cpt-item', array( 'post_id' => 12 ) );
ewpa_check( 's3_does_not_report_success_when_another_plugin_deletes_it', ewpa_is_error( $result, 'delete_failed' ) );

ewpa_check( 's3_force_delete_stays_in_both_schemas', isset( $GLOBALS['ewpa_registered']['ewpa/delete-post']['input_schema']['properties']['force_delete'], $GLOBALS['ewpa_registered']['ewpa/delete-cpt-item']['input_schema']['properties']['force_delete'] ) );

/*
 * ==========================================================================
 * S4a — LEARNDASH ESSAYS
 * ==========================================================================
 */

foreach ( array( 0, 2, 4 ) as $user ) {
	ewpa_reset();
	ewpa_login( $user );
	$GLOBALS['ewpa_caps'][] = 'read';
	ewpa_check( "s4a_user_{$user}_cannot_read_the_essay_of_student_3", ewpa_is_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 40 ) ), 'forbidden' ) );
}
foreach ( array( 1, 3, 5 ) as $user ) {
	ewpa_reset();
	ewpa_login( $user );
	$result = ewpa_run( 'get-cpt-item', array( 'post_id' => 40 ) );
	ewpa_check( "s4a_user_{$user}_reads_the_essay", 'Content 40' === ( $result['post_content'] ?? '' ) && isset( $result['meta']['upload'] ) );
}
ewpa_reset();
ewpa_login( 5 );
ewpa_check( 's4a_leader_needs_the_course', ewpa_is_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 41 ) ), 'forbidden' ) );
ewpa_check( 's4a_leader_needs_the_student', ewpa_is_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 42 ) ), 'forbidden' ) );

// An essay saved without an author has author 0, which must not match a logged-out user.
ewpa_reset();
$GLOBALS['ewpa_db'][40]['post_author'] = 0;
clean_post_cache( 40 );
ewpa_login( 0 );
$GLOBALS['ewpa_caps'] = array( 'read' );
ewpa_check( 's4a_author_zero_is_nobody', ewpa_is_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 40 ) ), 'forbidden' ) );
ewpa_check( 's4a_logged_out_list_is_empty', array() === ewpa_run( 'get-cpt-items', array( 'post_type' => 'sfwd-essays' ) ) );

/**
 * Lists essay IDs.
 *
 * @param array $input Other input.
 * @return int[]
 */
function ewpa_essays( array $input = array() ): array {
	$result = ewpa_run( 'get-cpt-items', array_merge( array( 'post_type' => 'sfwd-essays', 'orderby' => 'title', 'order' => 'ASC' ), $input ) );
	return is_array( $result ) ? array_column( $result, 'ID' ) : array();
}

ewpa_reset();
ewpa_login( 3 );
ewpa_check( 's4a_student_lists_only_own_essays', array( 40, 41 ) === ewpa_essays() );
// If the filter ran after the limit, a hidden essay would take a place and show that it matches the search.
ewpa_check( 's4a_hidden_essays_take_no_place_in_the_list', array( 40 ) === ewpa_essays( array( 'numberposts' => 1, 's' => 'essay' ) ) );
ewpa_check( 's4a_search_does_not_reveal_hidden_essays', array() === ewpa_essays( array( 's' => 'secret' ) ) );
ewpa_login( 5 );
ewpa_check( 's4a_leader_lists_allowed_essays', array( 40 ) === ewpa_essays() );
ewpa_check( 's4a_leader_limit_counts_allowed_essays_only', array( 40 ) === ewpa_essays( array( 'numberposts' => 1 ) ) );
$GLOBALS['ewpa_db'][45] = ewpa_row( 45, 'sfwd-essays', 3, array( 'post_title' => 'Z own essay' ) );
add_post_meta( 45, 'course_id', '70' );
ewpa_check( 's4a_leader_limit_is_applied', array( 40 ) === ewpa_essays( array( 'numberposts' => 1 ) ) && array( 40, 45 ) === ewpa_essays() );
unset( $GLOBALS['ewpa_db'][45] );
ewpa_check( 's4a_leader_status_filter_still_applies', array() === ewpa_essays( array( 'status' => 'graded' ) ) );
ewpa_login( 7 );
ewpa_check( 's4a_staff_with_essay_capabilities_list_nothing', array() === ewpa_essays( array( 'status' => 'any' ) ) );
ewpa_login( 1 );
ewpa_check( 's4a_administrator_lists_all', array( 42, 40, 41 ) === ewpa_essays() );
ewpa_check( 's4a_administrator_limit_is_unchanged', array( 42 ) === ewpa_essays( array( 'numberposts' => 1 ) ) );
ewpa_check( 's4a_other_types_are_listed_as_before', array( 12, 61 ) === array_column( ewpa_run( 'get-cpt-items', array( 'post_type' => 'book', 'order' => 'ASC' ) ), 'ID' ) );

/**
 * Returns the essay total shown by an ability.
 *
 * @param string $ability Ability.
 * @return int|null
 */
function ewpa_essay_total( string $ability ): ?int {
	$result = ewpa_run( $ability );
	return 'site-stats' === $ability
		? $result['custom_post_types']['sfwd-essays']['published']
		: array_column( $result, 'count', 'name' )['sfwd-essays'];
}
ewpa_login( 3 );
ewpa_check( 's4a_type_total_counts_visible_essays', 2 === ewpa_essay_total( 'list-post-types' ) );
ewpa_login( 7 );
ewpa_check( 's4a_stats_total_counts_visible_essays', 0 === ewpa_essay_total( 'site-stats' ) );
ewpa_login( 1 );
ewpa_check( 's4a_administrator_totals_are_unchanged', 3 === ewpa_essay_total( 'list-post-types' ) && 3 === ewpa_essay_total( 'site-stats' ) );

// These readers ask for edit_post, which LearnDash gives group leaders (and a site may give staff) on every essay.
foreach ( array( 5 => 42, 7 => 40 ) as $user => $essay ) {
	foreach ( array( 'get-post-meta', 'get-rankmath', 'get-seopress', 'get-seopress-content-analysis', 'yoast-get-seo', 'elementor-get-structure' ) as $ability ) {
		ewpa_reset();
		ewpa_login( $user );
		$GLOBALS['ewpa_caps'][] = 'edit_posts';
		ewpa_check( "s4a_{$ability}_refuses_user_{$user}", ewpa_is_error( ewpa_run( $ability, array( 'post_id' => $essay, 'meta_key' => 'upload' ) ), 'forbidden' ) );
	}
}
ewpa_reset();
ewpa_login( 5 );
$result = ewpa_run( 'get-post-meta', array( 'post_id' => 40, 'meta_key' => 'upload' ) );
ewpa_check( 's4a_leader_reads_the_meta_of_an_allowed_essay', true === ( $result['found'] ?? null ) );

// Writers: LearnDash lets leaders edit every essay, and the course decides which ones they may read.
// Essay 41 is for course 71, so leader 5 may not read it, even though the student is in the group.
foreach ( array(
	'update-post-meta' => array( 'post_id' => 41, 'meta_key' => 'course_id', 'meta_value' => '70' ),
	'update-cpt-item'  => array( 'post_id' => 41, 'meta' => array( 'course_id' => '70' ) ),
	'search-replace'   => array( 'post_id' => 41, 'search' => 'Content', 'replace' => 'Text' ),
) as $ability => $input ) {
	ewpa_reset();
	ewpa_login( 5 );
	$GLOBALS['ewpa_caps'][] = 'edit_posts';
	$result                 = ewpa_run( $ability, $input );
	ewpa_check( "s4a_{$ability}_cannot_change_a_hidden_essay", '70' !== get_post_meta( 41, 'course_id', true ) && 'Content 41' === $GLOBALS['ewpa_db'][41]['post_content'] && ewpa_is_error( $result, 'forbidden' ) );
	ewpa_check( "s4a_{$ability}_does_not_open_a_hidden_essay", ewpa_is_error( ewpa_run( 'get-cpt-item', array( 'post_id' => 41 ) ), 'forbidden' ) );
}
ewpa_reset();
ewpa_login( 5 );
ewpa_check( 's4a_an_empty_update_does_not_return_the_permalink', ewpa_is_error( ewpa_run( 'update-cpt-item', array( 'post_id' => 41 ) ), 'forbidden' ) );
$result = ewpa_run( 'update-cpt-item', array( 'post_id' => 40, 'title' => 'Reviewed' ) );
ewpa_check( 's4a_leader_still_edits_an_allowed_essay', ! is_wp_error( $result ) && 'Reviewed' === $GLOBALS['ewpa_db'][40]['post_title'] );

// Linking a hidden essay to a readable one would let the translation plugin copy course_id between them.
foreach ( array( array( 40, 41 ), array( 41, 40 ) ) as list( $ewpa_from, $ewpa_to ) ) {
	ewpa_reset();
	ewpa_login( 5 );
	$result = ewpa_run( 'link-post-translation', array( 'original_post_id' => $ewpa_from, 'translated_post_id' => $ewpa_to, 'translated_language' => 'it' ) );
	ewpa_check( "s4a_hidden_essay_cannot_be_linked_{$ewpa_from}_to_{$ewpa_to}", ewpa_is_error( $result, 'forbidden' ) && array() === $GLOBALS['ewpa_translations'] );
	ewpa_check( "s4a_link_helper_refuses_{$ewpa_from}_to_{$ewpa_to}", ewpa_is_error( ewpa_multilanguage_link_post_translation( $ewpa_from, $ewpa_to, 'it' ), 'forbidden' ) && array() === $GLOBALS['ewpa_translations'] );
}
ewpa_reset();
ewpa_login( 5 );
$GLOBALS['ewpa_caps'][] = 'edit_posts';
$result                 = ewpa_run( 'create-post', array( 'title' => 'T', 'content' => 'C', 'language' => 'it', 'translation_of' => 41 ) );
ewpa_check( 's4a_create_post_cannot_join_a_hidden_essay', ewpa_is_error( $result, 'forbidden' ) && ewpa_unchanged() && array() === $GLOBALS['ewpa_translations'] );
ewpa_reset();
$result = ewpa_run( 'link-post-translation', array( 'original_post_id' => 40, 'translated_post_id' => 41, 'translated_language' => 'it' ) );
ewpa_check( 's4a_administrator_still_links_essays', ! is_wp_error( $result ) && 41 === ( $GLOBALS['ewpa_translations']['it'] ?? null ) );

// The translation group is stored as a term, so assigning it would also link posts.
foreach ( array( 'post_translations', 'language', 'lmat_post_translations', 'LMAT_LANGUAGE' ) as $ewpa_tax ) {
	foreach ( array(
		'assign-cpt-terms' => array( 'post_id' => 40, 'taxonomy' => $ewpa_tax, 'terms' => array( 'pll_group' ) ),
		'update-cpt-item'  => array( 'post_id' => 40, 'title' => 'New', 'taxonomies' => array( $ewpa_tax => array( 'pll_group' ) ) ),
		'create-cpt-item'  => array( 'post_type' => 'book', 'title' => 'New', 'taxonomies' => array( $ewpa_tax => array( 'pll_group' ) ) ),
	) as $ability => $input ) {
		ewpa_reset();
		$result = ewpa_run( $ability, $input );
		ewpa_check( "s4a_{$ability}_refuses_{$ewpa_tax}", ewpa_is_error( $result, 'language_taxonomy' ) && ewpa_unchanged() );
	}
}
ewpa_reset();
ewpa_check( 's4a_other_taxonomies_keep_their_error', ewpa_is_error( ewpa_run( 'assign-cpt-terms', array( 'post_id' => 40, 'taxonomy' => 'genre', 'terms' => array( 'x' ) ) ), 'invalid_taxonomy' ) );
$result = ewpa_run( 'update-cpt-item', array( 'post_id' => 12, 'title' => 'Renamed', 'taxonomies' => array( 'genre' => array( 'x' ) ) ) );
ewpa_check( 's4a_other_taxonomies_do_not_block_an_update', ! is_wp_error( $result ) && 'Renamed' === $GLOBALS['ewpa_db'][12]['post_title'] );

// A translation group term holds the list of linked posts, so the term abilities leave it alone.
foreach ( array( 'update-term' => array( 'description' => 'a:0:{}' ), 'update-term-meta' => array( 'meta_key' => 'k', 'meta_value' => 'v' ), 'get-term-meta' => array() ) as $ability => $extra ) {
	foreach ( array( 'post_translations', 'LANGUAGE', 'lmat_term_translations' ) as $ewpa_tax ) {
		ewpa_reset();
		$GLOBALS['ewpa_term_reads'] = array();
		$result                     = $GLOBALS['ewpa_registered'][ 'ewpa/' . $ability ]['execute_callback']( array( 'taxonomy' => $ewpa_tax, 'term_id' => 5 ) + $extra );
		ewpa_check( "s4a_{$ability}_refuses_{$ewpa_tax}", ewpa_is_error( $result, 'language_taxonomy' ) && array() === $GLOBALS['ewpa_term_reads'] );
	}
	ewpa_reset();
	$result = $GLOBALS['ewpa_registered'][ 'ewpa/' . $ability ]['execute_callback']( array( 'taxonomy' => 'genre', 'term_id' => 5 ) + $extra );
	ewpa_check( "s4a_{$ability}_other_taxonomies_keep_their_error", ewpa_is_error( $result, 'not_found' ) );
}

// Copies: these users may create essays and read_post lets them read any.
ewpa_reset();
ewpa_login( 7 );
ewpa_check( 's4a_duplicate_is_refused', ewpa_is_error( ewpa_run( 'duplicate-post', array( 'post_id' => 40 ) ), 'forbidden' ) && ewpa_unchanged() );
ewpa_check( 's4a_translation_is_refused', ewpa_is_error( ewpa_run( 'create-post-translation', array( 'post_id' => 40, 'target_language' => 'it' ) ), 'forbidden' ) && ewpa_unchanged() );
ewpa_check( 's4a_translation_helper_is_refused', ewpa_is_error( ewpa_multilanguage_create_post_translation( 40, 'it' ), 'forbidden' ) && ewpa_unchanged() );
ewpa_check( 's4a_translation_of_a_revision_is_refused', ewpa_is_error( ewpa_run( 'create-post-translation', array( 'post_id' => 44, 'target_language' => 'it' ) ), 'forbidden' ) && ewpa_unchanged() );
$GLOBALS['ewpa_translations'] = array( 'en' => 10, 'it' => 40 );
$result                       = ewpa_run( 'get-post-translations', array( 'post_id' => 10 ) );
ewpa_check( 's4a_translation_titles_omit_essays', array( 10 ) === array_column( $result['translations'], 'post_id' ) );

// Titles that reach other abilities through a link.
ewpa_reset();
ewpa_login( 7 );
ewpa_check( 's4a_add_menu_item_refuses_a_hidden_essay', ewpa_is_error( ewpa_run( 'add-menu-item', array( 'menu' => 9, 'object' => 'sfwd-essays', 'object_id' => 40 ) ), 'post_not_found' ) && array() === $GLOBALS['ewpa_menu_args'] );
$ewpa_menu_item             = array(
	'ID'               => 22,
	'title'            => 'M own essay',
	'url'              => 'https://example.test/slug-40',
	'type'             => 'post_type',
	'object'           => 'sfwd-essays',
	'object_id'        => 40,
	'menu_item_parent' => 0,
	'menu_order'       => 1,
);
$GLOBALS['ewpa_menu_items'] = array( (object) $ewpa_menu_item );
$result                     = ewpa_run( 'get-menu', array( 'menu' => 9 ) );
ewpa_check( 's4a_get_menu_withholds_the_title_and_url', array( '', '' ) === array( $result['items'][0]['title'] ?? null, $result['items'][0]['url'] ?? null ) );
add_post_meta( 60, '_EventVenueID', '40' );
add_post_meta( 60, '_EventOrganizerID', '40' );
$result = ewpa_run( 'tec-get-event', array( 'event_id' => 60 ) );
ewpa_check( 's4a_event_venue_and_organizer_withhold_essays', is_array( $result ) && array() === $result['venue'] && array() === $result['organizer'] );

ewpa_login( 1 );
$result = ewpa_run( 'get-menu', array( 'menu' => 9 ) );
ewpa_check( 's4a_get_menu_is_unchanged_for_an_administrator', 'M own essay' === ( $result['items'][0]['title'] ?? '' ) );
ewpa_check( 's4a_add_menu_item_still_works', ! is_wp_error( ewpa_run( 'add-menu-item', array( 'menu' => 9, 'object' => 'sfwd-essays', 'object_id' => 40 ) ) ) );
ewpa_reset();
add_post_meta( 60, '_EventVenueID', '61' );
$result = ewpa_run( 'tec-get-event', array( 'event_id' => 60 ) );
ewpa_check( 's4a_event_venue_still_shows', 'A venue' === ( $result['venue']['name'] ?? '' ) );

/*
 * ==========================================================================
 * S4b — PASSWORD-PROTECTED SOURCES
 * ==========================================================================
 */

$ewpa_translated = array( 'target_language' => 'it', 'title' => 'T', 'content' => 'C', 'excerpt' => 'E' );
ewpa_reset();
ewpa_login( 6 );
ewpa_check( 's4b_translation_of_a_protected_post_is_refused', ewpa_is_error( ewpa_run( 'create-post-translation', array( 'post_id' => 50, 'target_language' => 'it' ) ), 'forbidden', 'password' ) && ewpa_unchanged() );
ewpa_check( 's4b_supplying_every_text_does_not_help', ewpa_is_error( ewpa_run( 'create-post-translation', array( 'post_id' => 50 ) + $ewpa_translated ), 'forbidden', 'password' ) && ewpa_unchanged() );
// A revision holds the same text but not the password.
ewpa_check( 's4b_revision_of_a_protected_post_is_refused', ewpa_is_error( ewpa_run( 'create-post-translation', array( 'post_id' => 51, 'target_language' => 'it' ) ), 'forbidden', 'password' ) && ewpa_unchanged() );
ewpa_check( 's4b_unprotected_source_is_still_copied', ! is_wp_error( ewpa_run( 'create-post-translation', array( 'post_id' => 10, 'target_language' => 'it' ) ) ) );
ewpa_reset();
ewpa_login( 2 );
ewpa_check( 's4b_editor_still_translates_a_protected_post', ! is_wp_error( ewpa_run( 'create-post-translation', array( 'post_id' => 50, 'target_language' => 'it' ) ) ) );

/*
 * ==========================================================================
 * S4c — ABILITIES THAT ARE TURNED OFF
 * ==========================================================================
 */

/**
 * Checks that a call is refused and changes nothing while an ability is off.
 *
 * @param string $label   Label.
 * @param array  $off     Abilities that are off, without the prefix. The message must name the first.
 * @param string $ability Generic ability.
 * @param array  $input   Input.
 * @param string $code    Expected code.
 */
function ewpa_check_off( string $label, array $off, string $ability, array $input, string $code = 'ability_disabled' ): void {
	ewpa_reset();
	$GLOBALS['ewpa_off'] = array_map(
		static function ( $name ) {
			return 'ewpa/' . $name;
		},
		$off
	);
	$result = ewpa_run( $ability, $input );
	ewpa_check( "s4c_{$label}", ewpa_is_error( $result, $code, $GLOBALS['ewpa_off'][0] ?? '' ) && ewpa_unchanged() );
}

/**
 * Checks that a call still works with the given abilities off.
 *
 * @param string   $label   Label.
 * @param array    $off     Abilities that are off.
 * @param string   $ability Generic ability.
 * @param array    $input   Input.
 * @param callable $check   Receives the result and checks the stored data.
 */
function ewpa_check_on( string $label, array $off, string $ability, array $input, ?callable $check = null ): void {
	ewpa_reset();
	$GLOBALS['ewpa_off'] = array_map(
		static function ( $name ) {
			return 'ewpa/' . $name;
		},
		$off
	);
	$result = ewpa_run( $ability, $input );
	ewpa_check( "s4c_{$label}", ! is_wp_error( $result ) && ( ! $check || $check( $result ) ) );
}

// Every generic ability that writes posts or their meta, as calls on one post.
$ewpa_writes = static function ( int $id ): array {
	return array(
		'update-post'             => array( 'post_id' => $id, 'title' => 'New' ),
		'search-replace'          => array( 'post_id' => $id, 'search' => 'Content', 'replace' => 'Evil' ),
		'update-post-meta'        => array( 'post_id' => $id, 'meta_key' => 'some_key', 'meta_value' => 'x' ),
		'duplicate-post'          => array( 'post_id' => $id, 'status' => 'publish' ),
		'create-post-translation' => array( 'post_id' => $id, 'target_language' => 'it', 'content' => 'Evil', 'status' => 'publish' ),
		'delete-post'             => array( 'post_id' => $id ),
	);
};

foreach ( array( 20, 21 ) as $id ) {
	foreach ( $ewpa_writes( $id ) as $ability => $input ) {
		ewpa_check_off( "template_{$id}_{$ability}_needs_fse_update_template", array( 'fse-update-template' ), $ability, $input );
		ewpa_check_on( "template_{$id}_{$ability}_works_when_it_is_on", array(), $ability, $input );
	}
}
foreach ( $ewpa_writes( 23 ) as $ability => $input ) {
	ewpa_check_off( "snippet_{$ability}_is_always_refused", array(), $ability, $input, 'blocked_type' );
}
ewpa_check_off( 'snippet_cannot_be_created', array(), 'create-cpt-item', array( 'post_type' => 'elementor_snippet', 'title' => 'X', 'status' => 'publish', 'meta' => array( '_elementor_location' => 'elementor_head' ) ), 'blocked_type' );
ewpa_check_off( 'snippet_cannot_be_created_without_meta', array(), 'create-cpt-item', array( 'post_type' => 'elementor_snippet', 'title' => 'X' ), 'blocked_type' );
ewpa_check_off( 'snippet_terms_cannot_be_assigned', array(), 'assign-cpt-terms', array( 'post_id' => 23, 'taxonomy' => 'category', 'terms' => array( 1 ) ), 'blocked_type' );
ewpa_check_off( 'snippet_cannot_be_updated_as_a_cpt_item', array(), 'update-cpt-item', array( 'post_id' => 23, 'status' => 'draft' ), 'blocked_type' );
ewpa_check_off( 'snippet_cannot_be_deleted_as_a_cpt_item', array(), 'delete-cpt-item', array( 'post_id' => 23 ), 'blocked_type' );
ewpa_check_on( 'snippet_can_still_be_read', array(), 'get-cpt-item', array( 'post_id' => 23 ) );

// Revisions: update_post_meta() writes to the parent, and a revision can be restored.
ewpa_check_off( 'template_revision_update_is_refused', array( 'fse-update-template' ), 'update-post', array( 'post_id' => 26, 'content' => 'Evil' ) );
ewpa_check_off( 'template_revision_replace_is_refused', array( 'fse-update-template' ), 'search-replace', array( 'post_id' => 26, 'search' => 'Content', 'replace' => 'Evil' ) );
ewpa_check_off( 'template_revision_meta_is_refused', array( 'fse-update-template' ), 'update-post-meta', array( 'post_id' => 26, 'meta_key' => 'k', 'meta_value' => 'x' ) );
ewpa_check_off( 'template_revision_translation_is_refused', array( 'fse-update-template' ), 'create-post-translation', array( 'post_id' => 26, 'target_language' => 'it' ) );
ewpa_check_off( 'snippet_revision_meta_is_refused', array(), 'update-post-meta', array( 'post_id' => 27, 'meta_key' => '_elementor_location', 'meta_value' => 'x' ), 'blocked_type' );

// Menu items: editing, adding and removing have one ability each.
foreach ( array( 'update-post', 'search-replace', 'update-post-meta' ) as $ability ) {
	ewpa_check_off( "menu_item_{$ability}_needs_update_menu_item", array( 'update-menu-item' ), $ability, $ewpa_writes( 22 )[ $ability ] );
	ewpa_check_on( "menu_item_{$ability}_works_when_it_is_on", array( 'remove-menu-item', 'add-menu-item' ), $ability, $ewpa_writes( 22 )[ $ability ] );
}
foreach ( array( 'duplicate-post', 'create-post-translation' ) as $ability ) {
	ewpa_check_off( "menu_item_{$ability}_needs_add_menu_item", array( 'add-menu-item' ), $ability, $ewpa_writes( 22 )[ $ability ] );
	ewpa_check_on( "menu_item_{$ability}_works_when_it_is_on", array( 'remove-menu-item' ), $ability, $ewpa_writes( 22 )[ $ability ] );
}
ewpa_check_off( 'menu_item_delete_names_remove_menu_item', array( 'remove-menu-item' ), 'delete-post', array( 'post_id' => 22 ) );
foreach ( array( 'draft', 'pending', 'private' ) as $status ) {
	// The front end shows published items only, so any other status removes the item.
	ewpa_check_off( "menu_item_status_{$status}_needs_remove_menu_item", array( 'remove-menu-item' ), 'update-post', array( 'post_id' => 22, 'status' => $status ) );
}
ewpa_check_on( 'menu_item_status_works_when_remove_is_on', array(), 'update-post', array( 'post_id' => 22, 'status' => 'draft' ) );
ewpa_check_on( 'menu_item_same_status_is_an_edit', array( 'remove-menu-item' ), 'update-post', array( 'post_id' => 29, 'status' => 'draft', 'title' => 'New' ) );
foreach ( array( '_menu_item_type', '_menu_item_object', '_menu_item_object_id', '_MENU_ITEM_TYPE' ) as $key ) {
	// Pointing an item at nothing makes it invalid, which also removes it.
	ewpa_check_off( "menu_item_{$key}_needs_remove_menu_item", array( 'remove-menu-item' ), 'update-post-meta', array( 'post_id' => 22, 'meta_key' => $key, 'meta_value' => '0' ) );
}
ewpa_check_on( 'menu_item_url_is_an_edit', array( 'remove-menu-item' ), 'update-post-meta', array( 'post_id' => 22, 'meta_key' => '_menu_item_url', 'meta_value' => 'https://example.test' ) );

// An existing translation is updated, not created.
foreach ( array( 'wp_template' => 'fse-update-template', 'nav_menu_item' => 'update-menu-item' ) as $type => $needed ) {
	$existing = 'wp_template' === $type ? 20 : 22;
	ewpa_reset();
	$GLOBALS['ewpa_off']          = array( 'ewpa/' . $needed );
	$GLOBALS['ewpa_translations'] = array( 'it' => $existing );
	ewpa_check( "s4c_existing_{$type}_translation_needs_{$needed}", ewpa_is_error( ewpa_run( 'create-post-translation', array( 'post_id' => 10 ) + $ewpa_translated ), 'ability_disabled', $needed ) && ewpa_unchanged() );
}
ewpa_reset();
$GLOBALS['ewpa_off']          = array( 'ewpa/remove-menu-item' );
$GLOBALS['ewpa_translations'] = array( 'it' => 22 );
ewpa_check( 's4c_existing_menu_item_translation_cannot_be_unpublished', ewpa_is_error( ewpa_run( 'create-post-translation', array( 'post_id' => 10, 'status' => 'draft' ) + $ewpa_translated ), 'ability_disabled', 'remove-menu-item' ) && ewpa_unchanged() );

// Elementor data. elementor-update-element can change any setting, dynamic tags included, so it is the one that decides.
$ewpa_elementor = array(
	'_elementor_data',
	'_elementor_page_settings',
	'_elementor_edit_mode',
	'_elementor_conditions',
	'_ELEMENTOR_DATA',
	'_Elementor_Data',
	"_elementor\u{200B}_data",
	"_elementor\x01_data",
	"_\u{FF45}lementor_data",
);
$ewpa_meta_calls = static function ( string $key ): array {
	return array(
		'update-post-meta' => array( 'post_id' => 25, 'meta_key' => $key, 'meta_value' => '[{"evil":1}]' ),
		'create-post'      => array( 'title' => 'T', 'content' => 'C', 'meta' => array( 'ok' => '1', $key => '[]' ) ),
		'create-cpt-item'  => array( 'post_type' => 'elementor_library', 'title' => 'T', 'meta' => array( $key => '[]' ) ),
		'update-cpt-item'  => array( 'post_id' => 24, 'title' => 'New', 'meta' => array( $key => '[]' ) ),
	);
};
foreach ( $ewpa_elementor as $key ) {
	foreach ( $ewpa_meta_calls( $key ) as $ability => $input ) {
		if ( preg_match( '/[^\x20-\x7E]/', $key ) && 'update-post-meta' !== $ability ) {
			continue; // Without a stored key to match, such a key is just another key.
		}
		// Keys with invisible, control or full-width characters are refused even with every ability on.
		$ewpa_special = 1 === preg_match( '/[^\x20-\x7E]/', $key );
		ewpa_check_off( "elementor_{$ability}_" . rawurlencode( $key ) . '_is_refused', $ewpa_special ? array() : array( 'elementor-update-element' ), $ability, $input, $ewpa_special ? 'blocked_key' : 'ability_disabled' );
	}
}
ewpa_check_off( 'elementor_bind_does_not_open_the_generic_path', array( 'elementor-update-element' ), 'update-post-meta', $ewpa_meta_calls( '_elementor_data' )['update-post-meta'] );
ewpa_check_off( 'elementor_data_is_refused_through_a_revision', array( 'elementor-update-element' ), 'update-post-meta', array( 'post_id' => 28, 'meta_key' => '_elementor_data', 'meta_value' => 'x' ) );
ewpa_check_off( 'special_key_is_refused_through_a_revision', array(), 'update-post-meta', array( 'post_id' => 28, 'meta_key' => "_elementor\x01_data", 'meta_value' => 'x' ), 'blocked_key' );
foreach ( $ewpa_meta_calls( '_elementor_data' ) as $ability => $input ) {
	ewpa_check_on( "elementor_{$ability}_works_when_update_is_on", array( 'elementor-bind-dynamic-field' ), $ability, $input );
}
foreach ( array( '_elementor_code', '_ELEMENTOR_code' ) as $key ) {
	foreach ( $ewpa_meta_calls( $key ) as $ability => $input ) {
		ewpa_check_off( "elementor_{$ability}_{$key}_is_always_refused", array(), $ability, $input, 'blocked_key' );
	}
}

// WordPress removes slashes from the key when it writes, so the key that is checked must have none.
foreach ( array( '\\_elementor_data', '_elementor\\_data', '\\\\_elementor_data' ) as $key ) {
	foreach ( $ewpa_meta_calls( $key ) as $ability => $input ) {
		ewpa_check_off( "slashed_{$ability}_{$key}_is_refused", array(), $ability, $input, 'blocked_key' );
	}
}
ewpa_reset();
ewpa_login( 6 );
$GLOBALS['ewpa_db'][10]['post_author'] = 6;
clean_post_cache( 10 );
add_post_meta( 10, '_internal', 'old' );
$result = ewpa_run( 'update-post-meta', array( 'post_id' => 10, 'meta_key' => '\\_internal', 'meta_value' => 'new' ) );
ewpa_check( 's4c_a_slash_does_not_unprotect_a_key', is_wp_error( $result ) && 'old' === get_post_meta( 10, '_internal', true ) );
$result = ewpa_run( 'update-post-meta', array( 'post_id' => 10, 'meta_key' => "\u{FF3F}internal", 'meta_value' => 'new' ) );
ewpa_check( 's4c_another_spelling_does_not_unprotect_a_key', ewpa_is_error( $result, 'blocked_key' ) && 'old' === get_post_meta( 10, '_internal', true ) );

ewpa_reset();
add_post_meta( 10, '_wp_old_slug', 'old' );
$result = ewpa_run( 'update-post-meta', array( 'post_id' => 10, 'meta_key' => "\u{FF3F}wp_old_slug", 'meta_value' => 'new' ) );
ewpa_check( 's4c_another_spelling_of_a_reserved_key_is_refused', ewpa_is_error( $result, 'blocked_key' ) && 'old' === get_post_meta( 10, '_wp_old_slug', true ) );

// MySQL matches these keys to other keys, so a new one could take over a protected key later.
foreach ( array(
	'fullwidth'     => "_\u{FF45}lementor_code",
	'fullwidth_bs'  => "ewpa\u{FF3C}key",
	'zero_width'    => "\u{200B}_elementor_code",
	'control'       => "_elementor_code\x01",
	'invalid_utf8'  => "_elementor\xC3_code",
) as $ewpa_case_name => $ewpa_key ) {
	ewpa_reset();
	$result = ewpa_run( 'update-post-meta', array( 'post_id' => 10, 'meta_key' => $ewpa_key, 'meta_value' => 'x' ) );
	ewpa_check( "s4c_new_{$ewpa_case_name}_meta_key_is_refused", ewpa_is_error( $result, 'blocked_key' ) && ewpa_unchanged() );
	$result = ewpa_run( 'update-cpt-item', array( 'post_id' => 12, 'meta' => array( $ewpa_key => 'x' ) ) );
	ewpa_check( "s4c_new_{$ewpa_case_name}_meta_key_is_refused_in_cpt_writes", ewpa_is_error( $result, 'blocked_key' ) && ewpa_unchanged() );
}
ewpa_reset();
$result = ewpa_run( 'update-post-meta', array( 'post_id' => 10, 'meta_key' => 'año', 'meta_value' => 'x' ) );
ewpa_check( 's4c_accented_meta_key_still_works', ! is_wp_error( $result ) && 'x' === get_post_meta( 10, 'año', true ) );

// Normal editing with every dedicated ability off.
$ewpa_all_off = array( 'fse-update-template', 'update-menu-item', 'remove-menu-item', 'add-menu-item', 'elementor-update-element', 'elementor-bind-dynamic-field' );
foreach ( array( 10, 11, 25 ) as $id ) {
	foreach ( $ewpa_writes( $id ) as $ability => $input ) {
		ewpa_check_on( "normal_{$ability}_{$id}_still_works", $ewpa_all_off, $ability, $input );
	}
}
ewpa_check_on(
	'elementor_page_title_and_status_still_change',
	$ewpa_all_off,
	'update-post',
	array( 'post_id' => 25, 'title' => 'New', 'status' => 'draft' ),
	static function () {
		return 'New' === $GLOBALS['ewpa_db'][25]['post_title'] && 'draft' === $GLOBALS['ewpa_db'][25]['post_status'];
	}
);
ewpa_check_on(
	'elementor_page_duplicate_keeps_its_data_as_a_draft',
	$ewpa_all_off,
	'duplicate-post',
	array( 'post_id' => 25 ),
	static function ( $result ) {
		return 'draft' === $result['status'] && '[]' === get_post_meta( $result['new_post_id'], '_elementor_data', true );
	}
);
ewpa_check_on( 'elementor_library_item_still_changes', $ewpa_all_off, 'update-cpt-item', array( 'post_id' => 24, 'title' => 'New', 'meta' => array( 'k' => 'v' ) ) );
ewpa_check_on( 'elementor_library_item_still_goes_to_the_trash', $ewpa_all_off, 'delete-cpt-item', array( 'post_id' => 24 ) );
foreach ( array( '_yoast_wpseo_title', 'Precio_Año', 'elementor_data', '_elementorish', '_menu_item_type' ) as $key ) {
	ewpa_check_on( "normal_meta_{$key}_is_written", $ewpa_all_off, 'update-post-meta', array( 'post_id' => 10, 'meta_key' => $key, 'meta_value' => 'v' ) );
}

/*
 * ==========================================================================
 * S5 — JETENGINE SQL QUERIES
 * ==========================================================================
 */

/**
 * Updates a query whose stored item is given.
 *
 * @param array|null $item  Stored item, without id and name.
 * @param array      $input Other input.
 * @return mixed
 */
function ewpa_update_query( array $item, array $input ) {
	ewpa_reset();
	$GLOBALS['ewpa_je_items'][7] = array( 'id' => 7, 'name' => 'Q' ) + $item;
	return ewpa_run( 'je-update-query', array( 'query_id' => 7 ) + $input );
}

/**
 * Tells whether JetEngine was reached: its converters or a save.
 *
 * @return bool
 */
function ewpa_je_untouched(): bool {
	return null === $GLOBALS['ewpa_je_request'] && array() === $GLOBALS['ewpa_je_converters'];
}

$ewpa_sql = array( 'query_args' => array( 'sql' => 'SELECT 1' ) );
foreach ( array( 'sql', 'SQL', ' Sql ', "sql\n", 's ql' ) as $type ) {
	foreach ( array( 'args' => $ewpa_sql, 'name' => array( 'name' => 'New' ), 'type' => array( 'query_type' => 'posts' ) ) as $name => $input ) {
		$result = ewpa_update_query( array( 'query_type' => $type ), $input );
		ewpa_check( 's5_stored_' . json_encode( $type ) . "_refuses_{$name}", ewpa_is_error( $result, 'sql_query_not_allowed' ) && ewpa_je_untouched() );
	}
	$result = ewpa_update_query( array( 'query_type' => 'posts' ), array( 'query_type' => $type ) + $ewpa_sql );
	ewpa_check( 's5_posts_query_cannot_become_' . json_encode( $type ), ewpa_is_error( $result, 'sql_query_not_allowed' ) && ewpa_je_untouched() );
}
foreach ( array( array(), array( 'query_type' => null ), array( 'query_type' => '' ), array( 'query_type' => false ), array( 'query_type' => true ), array( 'query_type' => array( 'sql' ) ), array( 'query_type' => "\u{FF33}\u{FF31}\u{FF2C}" ) ) as $item ) {
	$result = ewpa_update_query( $item, array( 'query_type' => 'posts', 'query_args' => array( 'post_type' => 'post' ) ) );
	ewpa_check( 's5_unknown_stored_type_is_refused_' . json_encode( $item ), ewpa_is_error( $result, 'invalid_type' ) && ewpa_je_untouched() );
}
foreach ( array( 'posts', 'terms', 'merged-query', 'custom-content-type', 'mysql_report' ) as $type ) {
	$result = ewpa_update_query( array( 'query_type' => $type, $type => array( 'a' => 1 ), 'cache_query' => true ), array( 'name' => 'New', 'query_args' => array( 'b' => 2 ) ) );
	$sent   = $GLOBALS['ewpa_je_request'];
	ewpa_check( "s5_{$type}_is_updated_as_before", ! is_wp_error( $result ) && 'New' === $sent['name'] && $type === $sent['args']['query_type'] && array( 'b' => 2 ) === $sent['args'][ $type ] && true === $sent['args']['cache_query'] );
}
$result = ewpa_update_query( array( 'query_type' => 'posts' ), array( 'query_type' => 'terms' ) );
ewpa_check( 's5_other_types_can_still_change', ! is_wp_error( $result ) && 'terms' === $GLOBALS['ewpa_je_request']['args']['query_type'] );
ewpa_reset();
ewpa_check( 's5_missing_query_keeps_its_error', ewpa_is_error( ewpa_run( 'je-update-query', array( 'query_id' => 8 ) ), 'not_found' ) );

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
