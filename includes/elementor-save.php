<?php
/**
 * Saving Elementor data the way the Elementor editor does.
 *
 * The Elementor abilities used to write _elementor_data straight to post meta
 * and then call files_manager->clear_cache(), which deletes the generated CSS
 * of every page on the site and, through the elementor/core/files/clear_cache
 * hook, makes cache plugins purge the whole site. One small edit then cost a
 * full cache rebuild (GitHub issue #6).
 *
 * These helpers save through Elementor's document API instead, which refreshes
 * only the edited document: its CSS file, its element cache, its plain-text
 * post_content and a revision, exactly as a save from the editor would.
 *
 * @package EnableAbilitiesForMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns the Elementor document for a post, or null when Elementor's document API is unavailable.
 *
 * @param int $post_id Post ID.
 * @return object|null
 */
function ewpa_elementor_get_document( int $post_id ) {
	if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->documents ) ) {
		return null;
	}

	$documents = \Elementor\Plugin::$instance->documents;
	if ( ! is_object( $documents ) || ! method_exists( $documents, 'get' ) ) {
		return null;
	}

	$document = $documents->get( $post_id );
	if ( ! is_object( $document ) || ! method_exists( $document, 'save' ) ) {
		return null;
	}

	return $document;
}

/**
 * Collects every element id in an Elementor element tree.
 *
 * @param mixed $elements Element list, as stored in _elementor_data.
 * @return string[]
 */
function ewpa_elementor_element_ids( $elements ): array {
	$ids = array();
	if ( ! is_array( $elements ) ) {
		return $ids;
	}

	foreach ( $elements as $element ) {
		if ( ! is_array( $element ) ) {
			continue;
		}
		if ( isset( $element['id'] ) && is_scalar( $element['id'] ) ) {
			$ids[] = (string) $element['id'];
		}
		if ( isset( $element['elements'] ) ) {
			$ids = array_merge( $ids, ewpa_elementor_element_ids( $element['elements'] ) );
		}
	}

	return $ids;
}

/**
 * Returns the ids of elements that are in the submitted tree more times than in the stored one.
 *
 * Counts each id, so a dropped element is caught even when another element shares its id.
 *
 * @param array $submitted Element tree passed to Document::save().
 * @param mixed $stored    Element tree read back from _elementor_data.
 * @return string[]
 */
function ewpa_elementor_missing_ids( array $submitted, $stored ): array {
	$kept    = array_count_values( ewpa_elementor_element_ids( $stored ) );
	$missing = array();
	foreach ( array_count_values( ewpa_elementor_element_ids( $submitted ) ) as $id => $count ) {
		if ( ( $kept[ $id ] ?? 0 ) < $count ) {
			$missing[] = (string) $id;
		}
	}
	return $missing;
}

/**
 * Deletes the cached output of one Elementor document: its CSS file and its element cache.
 *
 * Never calls files_manager->clear_cache(), which would empty the cache of the whole site.
 *
 * @param int $post_id Post ID.
 */
function ewpa_elementor_flush_document_cache( int $post_id ): void {
	if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
		\Elementor\Core\Files\CSS\Post::create( $post_id )->delete();
	}
	delete_post_meta( $post_id, '_elementor_element_cache' );
}

/**
 * Writes _elementor_data straight to post meta and refreshes only this document's cache.
 *
 * Used when Elementor's document API is not available.
 *
 * @param int    $post_id Post ID.
 * @param string $json    Encoded element tree, unslashed.
 */
function ewpa_elementor_write_raw( int $post_id, string $json ): void {
	update_post_meta( $post_id, '_elementor_data', wp_slash( $json ) );
	ewpa_elementor_flush_document_cache( $post_id );
}

/**
 * Puts back the _elementor_data and post_content a failed Document::save() may have changed.
 *
 * Document::save() rewrites post_content with the plain text of the new elements before
 * the caller can see that elements were dropped. The original content is written back
 * directly, so restoring it does not create a revision or run save hooks again.
 *
 * @param int         $post_id          Post ID.
 * @param string      $original_raw     The _elementor_data value read before the edit, unslashed.
 * @param string|null $original_content post_content before the save, or null if unknown.
 */
function ewpa_elementor_restore( int $post_id, string $original_raw, ?string $original_content ): void {
	ewpa_elementor_write_raw( $post_id, $original_raw );

	$post = get_post( $post_id );
	if ( null === $original_content || ! $post || $post->post_content === $original_content ) {
		return;
	}

	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_content' => $original_content ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Exact restore without a new revision; the post cache is cleaned below.
	clean_post_cache( $post_id );
}

/**
 * Saves a modified Elementor element tree for a post.
 *
 * Goes through Elementor's Document::save() when it can. Elementor silently
 * skips an element whose widget type is not registered (for example a widget
 * from a plugin that is now inactive); when that happens the original data is
 * put back and an error is returned, so an edit never deletes content.
 *
 * @param int          $post_id      Post ID.
 * @param array        $elements     The full, modified element tree.
 * @param string|array $original_raw The _elementor_data value read before the edit, unslashed.
 * @return true|WP_Error
 */
function ewpa_elementor_save_data( int $post_id, array $elements, $original_raw ) {
	$json = wp_json_encode( $elements );
	if ( false === $json ) {
		return new WP_Error( 'encode_failed', __( 'Failed to encode the modified Elementor data.', 'enable-abilities-for-mcp' ) );
	}
	if ( ! is_string( $original_raw ) ) {
		$original_raw = (string) wp_json_encode( $original_raw );
	}

	$document = ewpa_elementor_get_document( $post_id );
	if ( null === $document ) {
		ewpa_elementor_write_raw( $post_id, $json );
		return true;
	}

	$post             = get_post( $post_id );
	$original_content = $post ? (string) $post->post_content : null;

	// Document::save() switches LC_NUMERIC to "C" and does not switch it back when it stops early.
	$locale = setlocale( LC_NUMERIC, 0 );
	try {
		$saved = $document->save( array( 'elements' => $elements ) );
	} catch ( \Throwable $e ) {
		$saved = $e;
	}
	if ( false !== $locale ) {
		setlocale( LC_NUMERIC, $locale ); // phpcs:ignore WordPress.WP.AlternativeFunctions.setlocale_setlocale -- Restores the value Elementor changed.
	}

	if ( $saved instanceof \Throwable ) {
		ewpa_elementor_restore( $post_id, $original_raw, $original_content );
		return new WP_Error(
			'elementor_save_failed',
			/* translators: %s: error message from Elementor */
			sprintf( __( 'Elementor could not save the document: %s The previous content was kept.', 'enable-abilities-for-mcp' ), $saved->getMessage() )
		);
	}

	if ( true !== $saved ) {
		return new WP_Error( 'elementor_save_refused', __( 'Elementor did not let the current user save this document.', 'enable-abilities-for-mcp' ) );
	}

	$stored  = json_decode( (string) get_post_meta( $post_id, '_elementor_data', true ), true );
	$missing = ewpa_elementor_missing_ids( $elements, $stored );
	if ( ! empty( $missing ) ) {
		ewpa_elementor_restore( $post_id, $original_raw, $original_content );
		return new WP_Error(
			'elementor_elements_dropped',
			sprintf(
				/* translators: %s: comma-separated element ids */
				__( 'Elementor did not save these elements, usually because their widget type is not registered (is the plugin that adds it active?): %s. The previous content was kept.', 'enable-abilities-for-mcp' ),
				implode( ', ', $missing )
			)
		);
	}

	return true;
}
