<?php
/**
 * REST endpoints of the plugin.
 *
 *  - The public REST index gets a `content_ninja: { version }` entry, so Content Ninja can see — without
 *    logging in — that the plugin is installed and which version runs.
 *  - `GET /content-ninja/v1/status` (logged in): versions, WooCommerce, SEO plugin, the connected user and
 *    their capabilities. Content Ninja's connection test reads this.
 *
 * @package ContentNinja
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the plugin's REST routes and fields.
 */
final class Content_Ninja_Rest {

	const NAMESPACE_V1 = 'content-ninja/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'rest_api_init', array( 'Content_Ninja_Seo', 'register_field' ) );
		add_filter( 'rest_index', array( __CLASS__, 'add_to_index' ) );
	}

	/**
	 * Adds the plugin version to the public REST index.
	 *
	 * @param WP_REST_Response $response The index response.
	 * @return WP_REST_Response
	 */
	public static function add_to_index( $response ) {
		$data                  = $response->get_data();
		$data['content_ninja'] = array( 'version' => CONTENT_NINJA_VERSION );
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => static function () {
					return is_user_logged_in();
				},
			)
		);
		// Connections made before 1.4.0: swap the application password for a site key. Only callable WITH that
		// password, and it never hands out anything else.
		register_rest_route(
			self::NAMESPACE_V1,
			'/key/migrate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'migrate_key' ),
				'permission_callback' => static function () {
					return Content_Ninja_Scope::is_legacy_password();
				},
			)
		);
		// Disconnecting from Content Ninja's side.
		register_rest_route(
			self::NAMESPACE_V1,
			'/key',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( __CLASS__, 'delete_key' ),
				'permission_callback' => static function () {
					return Content_Ninja_Key::$authenticated;
				},
			)
		);
	}

	/**
	 * Gives Content Ninja a site key in exchange for the old application password. Idempotent: if a key
	 * already exists, the same one comes back — a repeated call never locks the connection out.
	 *
	 * @return WP_REST_Response
	 */
	public static function migrate_key() {
		$user_id = get_current_user_id();
		// WHICH password is asking: a site can hold one per connected Content Ninja workspace, and each must
		// get its OWN key — otherwise two workspaces would share one, and disconnecting one would cut both.
		$uuid   = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		$mapped = $uuid ? Content_Ninja_Key::migrated_key_id( $uuid ) : null;
		$key    = $mapped ? Content_Ninja_Key::get( $mapped ) : null;
		if ( ! $key ) {
			$key = Content_Ninja_Key::create( $user_id );
		}
		// The old password stays alive until this key is actually used (see Content_Ninja_Key).
		if ( $uuid ) {
			Content_Ninja_Key::start_legacy_cleanup( $uuid, $user_id, $key['key_id'] );
		}
		return rest_ensure_response(
			array(
				'key_id'         => $key['key_id'],
				'secret'         => $key['secret'],
				'user_login'     => wp_get_current_user()->user_login,
				'plugin_version' => CONTENT_NINJA_VERSION,
			)
		);
	}

	/**
	 * Deletes the key this request came with (one Content Ninja workspace disconnecting) — other workspaces'
	 * keys stay. Any application password left from a pre-1.4.0 connection goes with it, otherwise it would
	 * keep working on the site after the disconnect.
	 *
	 * @return WP_REST_Response
	 */
	public static function delete_key() {
		$user_id = get_current_user_id();
		Content_Ninja_Key::delete( Content_Ninja_Key::$key_id );
		Content_Ninja_Auth::revoke_own_passwords( $user_id );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * The status of the site and of the connected user.
	 *
	 * @return WP_REST_Response
	 */
	public static function status() {
		$user = wp_get_current_user();
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		$key  = Content_Ninja_Key::get();
		return rest_ensure_response(
			array(
				'auth_mode'       => Content_Ninja_Key::$authenticated ? 'key' : 'password',
				'key_id'          => Content_Ninja_Key::$authenticated ? Content_Ninja_Key::$key_id : ( $key ? $key['key_id'] : null ),
				'connections'     => count( Content_Ninja_Key::all() ),
				'plugin_version'  => CONTENT_NINJA_VERSION,
				'wp_version'      => get_bloginfo( 'version' ),
				'woo_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : null,
				// The store's weight and dimension units (1.4.1): WooCommerce stores only the number on the
				// product ("48"); the unit ("kg", "cm") is a store setting, and the settings route is not exposed.
				'units'           => defined( 'WC_VERSION' )
					? array(
						'weight'    => (string) get_option( 'woocommerce_weight_unit', '' ),
						'dimension' => (string) get_option( 'woocommerce_dimension_unit', '' ),
					)
					: null,
				'seo_plugin'      => Content_Ninja_Seo::active_plugin(),
				'site_url'        => home_url(),
				'site_name'       => get_bloginfo( 'name' ),
				'user'            => array(
					'login' => $user->user_login,
					'name'  => $user->display_name,
					'roles' => array_values( (array) $user->roles ),
					'caps'  => array(
						'publish_posts'     => current_user_can( 'publish_posts' ),
						'upload_files'      => current_user_can( 'upload_files' ),
						'manage_categories' => current_user_can( 'manage_categories' ),
						'edit_products'     => current_user_can( 'edit_products' ),
					),
				),
				'app_password'    => array(
					'uuid' => $uuid ? $uuid : null,
					'ours' => Content_Ninja_Auth::is_own_password( $user->ID, $uuid ),
				),
				'safety_net_used' => Content_Ninja_Auth::$safety_net_used,
			)
		);
	}
}
