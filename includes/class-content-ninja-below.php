<?php
/**
 * The long category text BELOW the products (WooCommerce product categories).
 *
 * A WooCommerce product category has a single description, shown ABOVE the products. Content Ninja writes a short
 * text there and a longer, structured text into a hidden field of its own (`_content_ninja_below`). This class
 * shows that text on the category page below the product list and the pagination — on the first page only, like
 * WooCommerce's own description. The text is part of the page source, so search engines see it.
 *
 * The text is managed in Content Ninja: the category edit screen shows it read-only.
 *
 * @package ContentNinja
 */

defined( 'ABSPATH' ) || exit;

/**
 * The `content_ninja_below` REST field on WooCommerce product categories and its output on the category page.
 */
final class Content_Ninja_Below {

	/**
	 * The WooCommerce product category taxonomy.
	 */
	const PRODUCT_CAT = 'product_cat';

	/**
	 * The term meta key (protected: the leading underscore hides it from the custom fields UI).
	 */
	const META_KEY = '_content_ninja_below';

	/**
	 * The REST field name.
	 */
	const FIELD = 'content_ninja_below';

	/**
	 * Printed already on this request? Other shop loops on the same page (e.g. a paginated [products] shortcode in
	 * the category description) fire the same hook — the text must appear once.
	 *
	 * @var bool
	 */
	private static $rendered = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_field' ) );
		// After the pagination (WooCommerce hooks it at priority 10). Block themes call this hook too, through
		// WooCommerce's compatibility layer for the product catalog templates.
		add_action( 'woocommerce_after_shop_loop', array( __CLASS__, 'render' ), 20 );
		add_action( self::PRODUCT_CAT . '_edit_form_fields', array( __CLASS__, 'admin_row' ), 20 );
	}

	/**
	 * Registers the term meta (sanitized, never exposed on its own in REST).
	 */
	public static function register_meta() {
		if ( ! taxonomy_exists( self::PRODUCT_CAT ) ) {
			return;
		}
		register_term_meta(
			self::PRODUCT_CAT,
			self::META_KEY,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'wp_kses_post',
				'auth_callback'     => static function ( $allowed, $meta_key, $term_id ) {
					return current_user_can( 'edit_term', (int) $term_id );
				},
			)
		);
	}

	/**
	 * Registers the REST field on the WooCommerce product categories endpoint (on `rest_api_init`).
	 */
	public static function register_field() {
		if ( ! taxonomy_exists( self::PRODUCT_CAT ) ) {
			return;
		}
		register_rest_field(
			self::PRODUCT_CAT,
			self::FIELD,
			array(
				'get_callback'    => array( __CLASS__, 'get_field' ),
				'update_callback' => array( __CLASS__, 'update_field' ),
				'schema'          => array(
					'description' => __( 'The category text shown below the products (managed by Content Ninja).', 'content-ninja' ),
					'type'        => 'string',
					'context'     => array( 'edit' ),
				),
			)
		);
	}

	/**
	 * The stored text (only for users who may edit the term).
	 *
	 * @param array $term Prepared term data.
	 * @return string|null
	 */
	public static function get_field( $term ) {
		$term_id = isset( $term['id'] ) ? (int) $term['id'] : 0;
		if ( ! $term_id || ! current_user_can( 'edit_term', $term_id ) ) {
			return null;
		}
		return (string) get_term_meta( $term_id, self::META_KEY, true );
	}

	/**
	 * Stores the text. An empty text deletes the field, so nothing is shown on the page.
	 *
	 * @param mixed $value The sent text.
	 * @param mixed $term  The term being saved (WP_Term).
	 * @return true|WP_Error
	 */
	public static function update_field( $value, $term ) {
		$term_id = ( $term instanceof WP_Term && self::PRODUCT_CAT === $term->taxonomy ) ? (int) $term->term_id : 0;
		if ( ! $term_id || ! current_user_can( 'edit_term', $term_id ) ) {
			return new WP_Error(
				'rest_cannot_edit',
				__( 'You are not allowed to edit this category.', 'content-ninja' ),
				array( 'status' => 403 )
			);
		}
		if ( ! is_string( $value ) ) {
			return true;
		}
		$clean = wp_kses_post( $value );
		if ( '' === trim( $clean ) ) {
			delete_term_meta( $term_id, self::META_KEY );
		} else {
			update_term_meta( $term_id, self::META_KEY, wp_slash( $clean ) ); // The meta API unslashes.
		}
		return true;
	}

	/**
	 * The text of the product category being viewed (first page only), or ''.
	 *
	 * @return string
	 */
	private static function current_text() {
		if ( ! function_exists( 'is_product_category' ) || ! is_product_category() ) {
			return '';
		}
		// WooCommerce shows its own category description on the first page only — the same here, so paginated
		// pages do not repeat the text.
		if ( absint( get_query_var( 'paged' ) ) > 1 ) {
			return '';
		}
		$term = get_queried_object();
		if ( ! $term instanceof WP_Term || self::PRODUCT_CAT !== $term->taxonomy ) {
			return '';
		}
		return trim( (string) get_term_meta( $term->term_id, self::META_KEY, true ) );
	}

	/**
	 * Prints the text below the product list. The `term-description` class lets the theme style it like the
	 * category description.
	 */
	public static function render() {
		if ( self::$rendered || ! is_main_query() ) {
			return;
		}
		$text = self::current_text();
		if ( '' === $text ) {
			return;
		}
		self::$rendered = true;
		// Paragraphs and typography like the category description, but no shortcodes: the text is written by
		// Content Ninja, and a bracketed word in it must stay text.
		$html = wpautop( wptexturize( wp_kses_post( $text ) ) );
		echo '<div class="term-description content-ninja-below" data-cn="long-desc">' . wp_kses_post( $html ) . '</div>';
	}

	/**
	 * Shows the text read-only on the category edit screen, so the shop owner sees where it comes from.
	 *
	 * @param WP_Term $term The category being edited.
	 */
	public static function admin_row( $term ) {
		if ( ! $term instanceof WP_Term ) {
			return;
		}
		$text = trim( (string) get_term_meta( $term->term_id, self::META_KEY, true ) );
		if ( '' === $text ) {
			return;
		}
		?>
		<tr class="form-field content-ninja-below-row">
			<th scope="row"><?php esc_html_e( 'Text below the products', 'content-ninja' ); ?></th>
			<td>
				<div class="content-ninja-below-preview" style="max-height:20em;overflow:auto;">
					<?php echo wp_kses_post( wpautop( $text ) ); ?>
				</div>
				<p class="description">
					<?php esc_html_e( 'This text is managed by Content Ninja and appears on the category page below the products. To change or remove it, use Content Ninja.', 'content-ninja' ); ?>
				</p>
			</td>
		</tr>
		<?php
	}
}
