<?php
/**
 * Elementor doubles (namespaced, like the real plugin).
 *
 * Only what the Elementor abilities touch: Plugin::$instance with its
 * documents, files_manager and dynamic_tags components, and the per-post CSS
 * file. Tests set Plugin::$instance; while it is null, Elementor is inactive.
 *
 * @package EnableAbilitiesForMCP
 */

// phpcs:disable

namespace Elementor {

	/**
	 * Stand-in for Elementor\Plugin.
	 */
	class Plugin {
		/** @var Plugin|null */
		public static $instance;
		/** @var object|null */
		public $documents;
		/** @var object|null */
		public $files_manager;
		/** @var object|null */
		public $dynamic_tags;
	}
}

namespace Elementor\Core\Files\CSS {

	/**
	 * Stand-in for Elementor\Core\Files\CSS\Post: records which posts had their CSS file deleted.
	 */
	class Post {
		/** @var int[] */
		public static $deleted = array();
		/** @var int */
		private $post_id;

		public function __construct( $post_id ) {
			$this->post_id = (int) $post_id;
		}

		public static function create( $post_id ) {
			return new self( $post_id );
		}

		public function delete() {
			self::$deleted[] = $this->post_id;
		}
	}
}

namespace {

	/**
	 * Counts calls to files_manager->clear_cache(), the site-wide purge.
	 */
	class Ewpa_Fake_Elementor_Files_Manager {
		/** @var int */
		public $clears = 0;

		public function clear_cache() {
			++$this->clears;
		}
	}

	/**
	 * Elementor document double.
	 *
	 * Mode "save" writes the elements to _elementor_data, skipping any widget
	 * whose widgetType is listed in $unknown_widgets, as Elementor does with
	 * widget types it has not registered. Mode "refuse" returns false, as
	 * Document::save() does for a user who may not edit the document. Mode
	 * "throw" throws, as Elementor does for malformed elements.
	 */
	class Ewpa_Fake_Elementor_Document {
		/** @var int */
		public $post_id;
		/** @var string */
		public $mode = 'save';
		/** @var string[] */
		public $unknown_widgets = array();
		/** @var array[] Data passed to each save() call. */
		public $saves = array();

		public function __construct( $post_id ) {
			$this->post_id = (int) $post_id;
		}

		public function save( $data ) {
			$this->saves[] = $data;
			if ( 'refuse' === $this->mode ) {
				return false;
			}
			$this->write_plain_text( 'Saved by Elementor' );
			if ( 'throw' === $this->mode ) {
				update_post_meta( $this->post_id, '_elementor_data', '[{"id":"half-written"}]' );
				throw new \Exception( 'Item instance is not an array.' );
			}
			$elements = $this->keep_known( $data['elements'] );
			update_post_meta( $this->post_id, '_elementor_data', wp_slash( json_encode( $elements ) ) );
			\Elementor\Core\Files\CSS\Post::create( $this->post_id )->delete();
			return true;
		}

		/**
		 * Mirrors DB::save_plain_text(), which rewrites post_content on every save.
		 */
		private function write_plain_text( $text ) {
			if ( isset( $GLOBALS['ewpa_posts'][ $this->post_id ] ) ) {
				$GLOBALS['ewpa_posts'][ $this->post_id ]->post_content = $text;
			}
		}

		private function keep_known( array $elements ) {
			$kept = array();
			foreach ( $elements as $element ) {
				if ( isset( $element['widgetType'] ) && in_array( $element['widgetType'], $this->unknown_widgets, true ) ) {
					continue;
				}
				if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
					$element['elements'] = $this->keep_known( $element['elements'] );
				}
				$kept[] = $element;
			}
			return $kept;
		}
	}

	/**
	 * Documents manager double: get() returns the document set for a post, or false.
	 */
	class Ewpa_Fake_Elementor_Documents {
		/** @var array<int, Ewpa_Fake_Elementor_Document> */
		public $documents = array();

		public function get( $post_id ) {
			return $this->documents[ (int) $post_id ] ?? false;
		}
	}

	/**
	 * Dynamic tags manager double.
	 */
	class Ewpa_Fake_Elementor_Dynamic_Tags {
		public function tag_data_to_tag_text( $tag_id, $tag_name, array $settings = array() ) {
			return sprintf( '[elementor-tag id="%s" name="%s" settings="%s"]', $tag_id, $tag_name, urlencode( json_encode( $settings ) ) );
		}

		public function get_tags_config() {
			return array( 'post-title' => array( 'title' => 'Post Title' ) );
		}
	}
}
