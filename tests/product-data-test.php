<?php
/**
 * Tests for WooCommerce product data in the generic abilities.
 *
 * WooCommerce keeps prices, stock, SKU and visibility in sync (lookup table,
 * the derived _price, transients) only when a product is saved through
 * WC_Product. The generic meta writers refuse those keys on products and point
 * to ewpa/wc-update-product, which saves through WooCommerce.
 *
 * The WordPress doubles are the ones of ability-guards-test.php.
 *
 * Run with: php tests/product-data-test.php
 *
 * @package EnableAbilitiesForMCP
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'EWPA_TESTING', true );
define( 'EMPTY_TRASH_DAYS', 30 );
define( 'MEDIA_TRASH', false );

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

function maybe_unserialize( $value ) {
	return $value;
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
		'value'   => wp_unslash( $value ),
	);
	return true;
}

function update_post_meta( $post_id, $key, $value ) {
	$parent  = wp_is_post_revision( $post_id );
	$post_id = (int) ( $parent ? $parent : $post_id );
	$updated = false;
	foreach ( $GLOBALS['ewpa_meta'] as $index => $row ) {
		if ( $row['post_id'] === $post_id && ewpa_collation( $row['key'] ) === ewpa_collation( wp_unslash( $key ) ) ) {
			$GLOBALS['ewpa_meta'][ $index ]['value'] = wp_unslash( $value );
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
	return $single ? ( $all[ $key ][0] ?? '' ) : ( $all[ $key ] ?? array() );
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

function wc_get_order_types( $for = '' ) {
	return array( 'shop_order', 'shop_order_refund', 'shop_custom_order' );
}

class Ewpa_Test_Date {
	public $ts;

	public function __construct( $ts ) {
		$this->ts = $ts;
	}

	public function date( $format ) {
		return gmdate( $format, $this->ts );
	}
}

class WC_Data_Exception extends Exception {
	private $error_code;

	public function __construct( $code, $message ) {
		$this->error_code = $code;
		parent::__construct( $message );
	}

	public function getErrorCode() {
		return $this->error_code;
	}
}

/**
 * The props wc-update-product touches, with WooCommerce's validation of the SKU
 * and the sale dates. save() writes them as WooCommerce does and records the call.
 */
class WC_Product {
	public $props;
	private $id;

	public function __construct( $id ) {
		$this->id    = $id;
		$meta        = get_post_meta( $id );
		$this->props = array(
			'sku'               => $meta['_sku'][0] ?? '',
			'regular_price'     => $meta['_regular_price'][0] ?? '',
			'sale_price'        => $meta['_sale_price'][0] ?? '',
			'date_on_sale_from' => null,
			'date_on_sale_to'   => null,
			'stock_quantity'    => null,
			'stock_status'      => 'instock',
			'manage_stock'      => false,
			'status'            => get_post( $id )->post_status,
			'description'       => get_post( $id )->post_content,
		);
	}

	public function __call( $name, $args ) {
		if ( 0 === strpos( $name, 'get_' ) ) {
			return $this->props[ substr( $name, 4 ) ] ?? null;
		}
		$this->props[ substr( $name, 4 ) ] = $args[0];
	}

	public function get_id() {
		return $this->id;
	}

	public function set_sku( $sku ) {
		foreach ( $GLOBALS['ewpa_meta'] as $row ) {
			if ( '_sku' === $row['key'] && '' !== (string) $sku && (string) $sku === $row['value'] && $row['post_id'] !== $this->id ) {
				throw new WC_Data_Exception( 'product_invalid_sku', 'Invalid or duplicated SKU.' );
			}
		}
		$this->props['sku'] = (string) $sku;
	}

	public function set_date_on_sale_from( $date ) {
		$this->set_date( 'date_on_sale_from', $date );
	}

	public function set_date_on_sale_to( $date ) {
		$this->set_date( 'date_on_sale_to', $date );
	}

	private function set_date( $prop, $date ) {
		$this->props[ $prop ] = '' === (string) $date ? null : new Ewpa_Test_Date( strtotime( (string) $date ) );
	}

	public function save() {
		$GLOBALS['ewpa_wc_saves'][] = $this->props;
		$keys                       = array(
			'sku'               => '_sku',
			'regular_price'     => '_regular_price',
			'sale_price'        => '_sale_price',
			'date_on_sale_from' => '_sale_price_dates_from',
			'date_on_sale_to'   => '_sale_price_dates_to',
		);
		foreach ( $keys as $prop => $key ) {
			$value = $this->props[ $prop ];
			update_post_meta( $this->id, $key, is_object( $value ) ? (string) $value->ts : (string) $value );
		}
		return $this->id;
	}
}

function wc_get_product( $id ) {
	$post = get_post( $id );
	return $post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ? new WC_Product( (int) $id ) : false;
}

function wc_format_decimal( $value ) {
	return (string) $value;
}

function wp_kses_post( $value ) {
	return (string) $value;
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
	return array(
		'title'       => 'seo_title',
		'description' => 'seo_desc',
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
		'product'              => array( 'products', false, true ),
		'product_variation'    => array( 'products', false, false ),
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
		// Products: 80 with a variation 81, and 82 that owns the SKU "TAKEN".
		ewpa_row( 80, 'product', 1 ),
		ewpa_row( 81, 'product_variation', 1, array( 'post_parent' => 80 ) ),
		ewpa_row( 82, 'product', 1 ),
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
	add_post_meta( 80, '_sku', 'A-1' );
	add_post_meta( 80, '_price', '10' );
	add_post_meta( 80, '_regular_price', '10' );
	add_post_meta( 80, 'note', 'keep' );
	add_post_meta( 82, '_sku', 'TAKEN' );

	$GLOBALS['ewpa_hooks']         = array();
	$GLOBALS['ewpa_next_id']       = 500;
	$GLOBALS['ewpa_off']           = array();
	$GLOBALS['ewpa_translations']  = array();
	$GLOBALS['ewpa_menu_items']    = array();
	$GLOBALS['ewpa_menu_args']     = array();
	$GLOBALS['ewpa_wc_saves']      = array();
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
		1 => array_merge( $staff, $essays, array( 'manage_options', 'edit_theme_options', 'edit_tribe_events', 'edit_products', 'edit_others_products', 'publish_products' ) ),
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

/*
 * ==========================================================================
 * S2 — PRODUCT DATA GOES THROUGH WC-UPDATE-PRODUCT
 * ==========================================================================
 */

$ewpa_product_keys = array( '_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_sku', '_stock', '_manage_stock', '_stock_status', '_backorders', '_visibility', '_featured', 'total_sales', '_wc_average_rating', '_wc_rating_count', '_wc_review_count' );

/**
 * Checks that a write is refused as product data and changes nothing.
 *
 * @param string $label   Label.
 * @param string $ability Ability.
 * @param array  $input   Input.
 */
function ewpa_check_product_data_refused( string $label, string $ability, array $input ): void {
	ewpa_reset();
	$result = ewpa_run( $ability, $input );
	ewpa_check( $label, ewpa_is_error( $result, 'wc_product_data', 'ewpa/wc-update-product' ) && ewpa_unchanged() );
}

foreach ( $ewpa_product_keys as $key ) {
	ewpa_check_product_data_refused( "update_post_meta_refuses_{$key}_on_a_product", 'update-post-meta', array( 'post_id' => 80, 'meta_key' => $key, 'meta_value' => '1' ) );
}
foreach ( array( '_PRICE', '_Sku', 'Total_Sales', '_Stock_Status' ) as $key ) {
	ewpa_check_product_data_refused( "update_post_meta_refuses_{$key}_in_any_case", 'update-post-meta', array( 'post_id' => 80, 'meta_key' => $key, 'meta_value' => '1' ) );
}
ewpa_check_product_data_refused( 'update_post_meta_refuses_a_variation_price', 'update-post-meta', array( 'post_id' => 81, 'meta_key' => '_regular_price', 'meta_value' => '5' ) );
ewpa_check_product_data_refused( 'create_cpt_item_refuses_a_product_price', 'create-cpt-item', array( 'post_type' => 'product', 'title' => 'New', 'meta' => array( 'color' => 'red', '_price' => '5' ) ) );
ewpa_check_product_data_refused( 'update_cpt_item_refuses_a_product_stock_status', 'update-cpt-item', array( 'post_id' => 80, 'title' => 'Renamed', 'meta' => array( '_stock_status' => 'outofstock' ) ) );
ewpa_check_product_data_refused( 'update_cpt_item_refuses_a_product_sku_in_any_case', 'update-cpt-item', array( 'post_id' => 80, 'meta' => array( '_SKU' => 'Z' ) ) );

// A variation's status decides the parent's price range, which WooCommerce syncs only when it saves the variation.
ewpa_reset();
$ewpa_before = $GLOBALS['ewpa_db'][81]['post_status'];
$result      = ewpa_run( 'update-post', array( 'post_id' => 81, 'status' => 'draft' ) );
ewpa_check( 'update_post_refuses_a_variation_status_change', ewpa_is_error( $result, 'wc_product_data', 'ewpa/wc-update-product' ) && $ewpa_before === $GLOBALS['ewpa_db'][81]['post_status'] );
ewpa_reset();
$result = ewpa_run( 'update-post', array( 'post_id' => 81, 'title' => 'Blue' ) );
ewpa_check( 'update_post_still_edits_a_variation_without_a_status_change', ! is_wp_error( $result ) && 'Blue' === $GLOBALS['ewpa_db'][81]['post_title'] );
ewpa_reset();
$result = ewpa_run( 'update-post', array( 'post_id' => 80, 'status' => 'draft' ) );
ewpa_check( 'update_post_still_changes_a_product_status', ! is_wp_error( $result ) && 'draft' === $GLOBALS['ewpa_db'][80]['post_status'] );

// Other meta of a product, and the same keys on other types, are written as before.
ewpa_reset();
$result = ewpa_run( 'update-post-meta', array( 'post_id' => 80, 'meta_key' => 'note', 'meta_value' => 'changed' ) );
ewpa_check( 'update_post_meta_still_writes_ordinary_product_meta', ! is_wp_error( $result ) && 'changed' === get_post_meta( 80, 'note', true ) );
ewpa_reset();
$result = ewpa_run( 'update-cpt-item', array( 'post_id' => 80, 'meta' => array( 'color' => 'red' ) ) );
ewpa_check( 'update_cpt_item_still_writes_ordinary_product_meta', ! is_wp_error( $result ) && 'red' === get_post_meta( 80, 'color', true ) );
ewpa_reset();
$result = ewpa_run( 'update-post-meta', array( 'post_id' => 12, 'meta_key' => '_price', 'meta_value' => '7' ) );
ewpa_check( 'update_post_meta_still_writes_price_keys_on_other_types', ! is_wp_error( $result ) && '7' === get_post_meta( 12, '_price', true ) );

// A duplicate of a product does not share its SKU, as in WooCommerce's own duplicate.
ewpa_reset();
$result = ewpa_run( 'duplicate-post', array( 'post_id' => 80 ) );
$ewpa_copy = (int) ( $result['new_post_id'] ?? 0 );
ewpa_check( 'duplicate_of_a_product_clears_the_sku', $ewpa_copy > 0 && array() === get_post_meta( $ewpa_copy, '_sku' ) && '10' === get_post_meta( $ewpa_copy, '_price', true ) && 'keep' === get_post_meta( $ewpa_copy, 'note', true ) );
ewpa_reset();
add_post_meta( 12, '_sku', 'BOOK' );
$result = ewpa_run( 'duplicate-post', array( 'post_id' => 12 ) );
ewpa_check( 'duplicate_of_another_type_keeps_the_sku', 'BOOK' === get_post_meta( (int) ( $result['new_post_id'] ?? 0 ), '_sku', true ) );

// wc-update-product takes the SKU and the sale dates through WC_Product.
ewpa_reset();
$result = ewpa_run( 'wc-update-product', array( 'product_id' => 80, 'sku' => 'NEW-1', 'date_on_sale_from' => '2026-12-24', 'date_on_sale_to' => '2026-12-31' ) );
$ewpa_saved = $GLOBALS['ewpa_wc_saves'][0] ?? array();
ewpa_check(
	'wc_update_product_sets_sku_and_sale_dates',
	! is_wp_error( $result ) && 1 === count( $GLOBALS['ewpa_wc_saves'] ) && 'NEW-1' === $ewpa_saved['sku']
		&& '2026-12-24' === gmdate( 'Y-m-d', $ewpa_saved['date_on_sale_from']->ts ) && '2026-12-31 23:59:59' === gmdate( 'Y-m-d H:i:s', $ewpa_saved['date_on_sale_to']->ts )
		&& 'NEW-1' === ( $result['sku'] ?? '' ) && 0 === strpos( (string) ( $result['date_on_sale_from'] ?? '' ), '2026-12-24' )
);
ewpa_reset();
$result = ewpa_run( 'wc-update-product', array( 'product_id' => 80, 'sku' => 'TAKEN', 'regular_price' => '99' ) );
ewpa_check( 'wc_update_product_returns_the_duplicate_sku_error', ewpa_is_error( $result, 'product_invalid_sku' ) && array() === $GLOBALS['ewpa_wc_saves'] && ewpa_unchanged() );
foreach ( array( 'date_on_sale_from', 'date_on_sale_to' ) as $field ) {
	ewpa_reset();
	$result = ewpa_run( 'wc-update-product', array( 'product_id' => 80, $field => 'not a date', 'regular_price' => '99' ) );
	ewpa_check( "wc_update_product_refuses_an_invalid_{$field}", ewpa_is_error( $result, 'invalid_date' ) && array() === $GLOBALS['ewpa_wc_saves'] && ewpa_unchanged() );
}
ewpa_reset();
$result = ewpa_run( 'wc-update-product', array( 'product_id' => 80, 'sku' => '', 'date_on_sale_from' => '' ) );
ewpa_check( 'wc_update_product_clears_sku_and_dates_with_empty_strings', ! is_wp_error( $result ) && '' === $GLOBALS['ewpa_wc_saves'][0]['sku'] && null === $GLOBALS['ewpa_wc_saves'][0]['date_on_sale_from'] );
ewpa_reset();
$result = ewpa_run( 'wc-update-product', array( 'product_id' => 80, 'regular_price' => '12' ) );
ewpa_check( 'wc_update_product_still_updates_the_price_alone', ! is_wp_error( $result ) && '12' === $GLOBALS['ewpa_wc_saves'][0]['regular_price'] && 'A-1' === $GLOBALS['ewpa_wc_saves'][0]['sku'] );

// The schemas advertise the new fields and no longer suggest product keys for CPT meta.
$ewpa_props = $GLOBALS['ewpa_registered']['ewpa/wc-update-product']['input_schema']['properties'];
ewpa_check( 'wc_update_product_schema_has_sku_and_sale_dates', isset( $ewpa_props['sku'], $ewpa_props['date_on_sale_from'], $ewpa_props['date_on_sale_to'] ) );
foreach ( array( 'create-cpt-item', 'update-cpt-item' ) as $ability ) {
	$ewpa_meta_description = $GLOBALS['ewpa_registered'][ 'ewpa/' . $ability ]['input_schema']['properties']['meta']['description'];
	ewpa_check( "{$ability}_meta_schema_does_not_suggest_product_keys", false === strpos( $ewpa_meta_description, '_price' ) && false === strpos( $ewpa_meta_description, '_sku' ) && false !== strpos( $ewpa_meta_description, 'wc-update-product' ) );
}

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
