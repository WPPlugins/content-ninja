<?php
/**
 * SEO title and description written into the active SEO plugin (Yoast SEO or Rank Math).
 *
 * WordPress does not expose these fields through the REST API, so Content Ninja sends one plugin-independent
 * field (`content_ninja_seo: { title, description }`) and this class stores it where the SEO plugin reads it.
 *
 * @package ContentNinja
 */

defined( 'ABSPATH' ) || exit;

/**
 * The `content_ninja_seo` REST field on posts, WooCommerce products and WooCommerce product categories.
 */
final class Content_Ninja_Seo {

	/**
	 * The WooCommerce product category taxonomy.
	 */
	const PRODUCT_CAT = 'product_cat';

	/**
	 * The post meta keys per SEO plugin.
	 *
	 * @var array<string, array{title:string, description:string}>
	 */
	const META_KEYS = array(
		'yoast'    => array(
			'title'       => '_yoast_wpseo_title',
			'description' => '_yoast_wpseo_metadesc',
		),
		'rankmath' => array(
			'title'       => 'rank_math_title',
			'description' => 'rank_math_description',
		),
	);

	/**
	 * The term keys per SEO plugin. Rank Math stores them as term meta, Yoast in its shared
	 * `wpseo_taxonomy_meta` option (per taxonomy and term).
	 *
	 * @var array<string, array{title:string, description:string}>
	 */
	const TERM_KEYS = array(
		'yoast'    => array(
			'title'       => 'wpseo_title',
			'description' => 'wpseo_desc',
		),
		'rankmath' => self::META_KEYS['rankmath'], // Rank Math uses the same keys for terms.
	);

	/**
	 * Which SEO plugin is active ('yoast', 'rankmath' or null).
	 *
	 * @return string|null
	 */
	public static function active_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			return 'rankmath';
		}
		return null;
	}

	/**
	 * Registers the REST field (on `rest_api_init`).
	 */
	public static function register_field() {
		$types = array( 'post' );
		if ( post_type_exists( 'product' ) ) {
			$types[] = 'product';
		}
		register_rest_field(
			$types,
			'content_ninja_seo',
			array(
				'get_callback'    => array( __CLASS__, 'get_field' ),
				'update_callback' => array( __CLASS__, 'update_field' ),
				'schema'          => self::schema(),
			)
		);
		// The WooCommerce product categories endpoint (wc/v3, batch too) uses the taxonomy name as object type.
		if ( taxonomy_exists( self::PRODUCT_CAT ) ) {
			register_rest_field(
				self::PRODUCT_CAT,
				'content_ninja_seo',
				array(
					'get_callback'    => array( __CLASS__, 'get_term_field' ),
					'update_callback' => array( __CLASS__, 'update_term_field' ),
					'schema'          => self::schema(),
				)
			);
		}
	}

	/**
	 * The field schema (shared by posts and terms).
	 *
	 * @return array
	 */
	private static function schema() {
		return array(
			'description' => __( 'SEO title and description, written into the active SEO plugin.', 'content-ninja' ),
			'type'        => 'object',
			'context'     => array( 'edit' ),
			'properties'  => array(
				'title'       => array( 'type' => 'string' ),
				'description' => array( 'type' => 'string' ),
				'plugin'      => array(
					'type'     => array( 'string', 'null' ),
					'readonly' => true,
				),
			),
		);
	}

	/**
	 * The field value.
	 *
	 * @param string|null $plugin      The active SEO plugin.
	 * @param string      $title       The SEO title.
	 * @param string      $description The SEO description.
	 * @return array
	 */
	private static function value( $plugin, $title = '', $description = '' ) {
		return array(
			'plugin'      => $plugin,
			'title'       => (string) $title,
			'description' => (string) $description,
		);
	}

	/**
	 * The sent values, sanitized (only the sent keys).
	 *
	 * @param array $value The sent field value.
	 * @return array{title?:string, description?:string}
	 */
	private static function clean_input( array $value ) {
		$clean = array();
		if ( isset( $value['title'] ) ) {
			$clean['title'] = sanitize_text_field( (string) $value['title'] );
		}
		if ( isset( $value['description'] ) ) {
			$clean['description'] = sanitize_textarea_field( (string) $value['description'] );
		}
		return $clean;
	}

	/**
	 * The current values (only for users who may edit the post).
	 *
	 * @param array $post Prepared post data.
	 * @return array|null
	 */
	public static function get_field( $post ) {
		$post_id = isset( $post['id'] ) ? (int) $post['id'] : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		$plugin = self::active_plugin();
		if ( ! $plugin ) {
			return self::value( null );
		}
		$keys = self::META_KEYS[ $plugin ];
		return self::value(
			$plugin,
			get_post_meta( $post_id, $keys['title'], true ),
			get_post_meta( $post_id, $keys['description'], true )
		);
	}

	/**
	 * The post ID of the object being saved. The WordPress posts endpoint passes a WP_Post, the WooCommerce
	 * products endpoint (wc/v3) passes a WC_Product — both are accepted.
	 *
	 * @param mixed $post The object being saved.
	 * @return int
	 */
	private static function object_id( $post ) {
		if ( $post instanceof WP_Post ) {
			return (int) $post->ID;
		}
		if ( is_object( $post ) && method_exists( $post, 'get_id' ) ) {
			return (int) $post->get_id();
		}
		return 0;
	}

	/**
	 * Stores the values in the active SEO plugin's fields.
	 *
	 * @param mixed $value The sent field value.
	 * @param mixed $post  The post being saved (WP_Post, or WC_Product on the WooCommerce endpoint).
	 * @return true|WP_Error
	 */
	public static function update_field( $value, $post ) {
		$post_id = self::object_id( $post );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'rest_cannot_edit',
				__( 'You are not allowed to edit this post.', 'content-ninja' ),
				array( 'status' => 403 )
			);
		}
		$plugin = self::active_plugin();
		if ( ! $plugin || ! is_array( $value ) ) {
			return true; // No SEO plugin: nothing to write — the post itself still saves.
		}
		$keys = self::META_KEYS[ $plugin ];
		foreach ( self::clean_input( $value ) as $field => $text ) {
			update_post_meta( $post_id, $keys[ $field ], wp_slash( $text ) ); // The meta API unslashes.
		}
		return true;
	}

	/**
	 * The current values of a product category (only for users who may edit the term).
	 *
	 * @param array $term Prepared term data.
	 * @return array|null
	 */
	public static function get_term_field( $term ) {
		$term_id = isset( $term['id'] ) ? (int) $term['id'] : 0;
		if ( ! $term_id || ! current_user_can( 'edit_term', $term_id ) ) {
			return null;
		}
		$plugin = self::active_plugin();
		if ( ! $plugin ) {
			return self::value( null );
		}
		$keys = self::TERM_KEYS[ $plugin ];
		if ( 'rankmath' === $plugin ) {
			return self::value(
				$plugin,
				get_term_meta( $term_id, $keys['title'], true ),
				get_term_meta( $term_id, $keys['description'], true )
			);
		}
		$meta = self::yoast_term_meta( $term_id );
		return self::value(
			$plugin,
			isset( $meta[ $keys['title'] ] ) ? $meta[ $keys['title'] ] : '',
			isset( $meta[ $keys['description'] ] ) ? $meta[ $keys['description'] ] : ''
		);
	}

	/**
	 * Stores the values of a product category in the active SEO plugin. An empty value deletes the field, so
	 * the SEO plugin falls back to its own template again.
	 *
	 * @param mixed $value The sent field value.
	 * @param mixed $term  The term being saved (WP_Term).
	 * @return true|WP_Error
	 */
	public static function update_term_field( $value, $term ) {
		$term_id = ( $term instanceof WP_Term && self::PRODUCT_CAT === $term->taxonomy ) ? (int) $term->term_id : 0;
		if ( ! $term_id || ! current_user_can( 'edit_term', $term_id ) ) {
			return new WP_Error(
				'rest_cannot_edit',
				__( 'You are not allowed to edit this category.', 'content-ninja' ),
				array( 'status' => 403 )
			);
		}
		$plugin = self::active_plugin();
		if ( ! $plugin || ! is_array( $value ) ) {
			return true;
		}
		$clean = self::clean_input( $value );
		if ( ! $clean ) {
			return true;
		}
		$keys = self::TERM_KEYS[ $plugin ];
		if ( 'rankmath' === $plugin ) {
			foreach ( $clean as $field => $text ) {
				if ( '' === $text ) {
					delete_term_meta( $term_id, $keys[ $field ] );
				} else {
					update_term_meta( $term_id, $keys[ $field ], wp_slash( $text ) ); // The meta API unslashes.
				}
			}
			return true;
		}
		$new = array();
		foreach ( $clean as $field => $text ) {
			$new[ $keys[ $field ] ] = $text;
		}
		self::yoast_save_term_meta( $term_id, $new );
		return true;
	}

	/**
	 * The Yoast values of a product category (without Yoast's defaults).
	 *
	 * @param int $term_id The term ID.
	 * @return array
	 */
	private static function yoast_term_meta( $term_id ) {
		$all = get_option( 'wpseo_taxonomy_meta' );
		return isset( $all[ self::PRODUCT_CAT ][ $term_id ] ) && is_array( $all[ self::PRODUCT_CAT ][ $term_id ] )
			? $all[ self::PRODUCT_CAT ][ $term_id ]
			: array();
	}

	/**
	 * Saves Yoast values of a product category, then refreshes Yoast's page cache (indexable) for it.
	 *
	 * Yoast's own saver resets every field it is not given, so the stored values are passed along. Without that
	 * saver (a very old Yoast) nothing is written — Content Ninja reads the field back and reports it.
	 *
	 * @param int                   $term_id The term ID.
	 * @param array<string, string> $new     The new values (Yoast keys).
	 */
	private static function yoast_save_term_meta( $term_id, array $new ) {
		if ( ! class_exists( 'WPSEO_Taxonomy_Meta' ) || ! method_exists( 'WPSEO_Taxonomy_Meta', 'set_values' ) ) {
			return;
		}
		$current = WPSEO_Taxonomy_Meta::get_term_meta( (int) $term_id, self::PRODUCT_CAT );
		WPSEO_Taxonomy_Meta::set_values(
			(int) $term_id,
			self::PRODUCT_CAT,
			array_merge( is_array( $current ) ? $current : array(), $new )
		);
		self::yoast_refresh_indexable( $term_id );
	}

	/**
	 * Yoast renders the public page from its own cache (indexable), which it only rebuilds when the term itself
	 * is saved — before this field is written. Rebuild it now so the new title shows up on the site.
	 *
	 * @param int $term_id The term ID.
	 */
	private static function yoast_refresh_indexable( $term_id ) {
		$watcher = 'Yoast\WP\SEO\Integrations\Watchers\Indexable_Term_Watcher';
		if ( ! function_exists( 'YoastSEO' ) || ! class_exists( $watcher ) ) {
			return;
		}
		try {
			$instance = YoastSEO()->classes->get( $watcher );
			if ( $instance && method_exists( $instance, 'build_indexable' ) ) {
				$instance->build_indexable( (int) $term_id );
			}
		} catch ( Throwable $e ) {
			// The values are saved; Yoast refreshes its cache on the next category save.
			return;
		}
	}
}
