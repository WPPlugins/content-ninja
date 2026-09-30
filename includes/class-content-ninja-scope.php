<?php
/**
 * Content-only scope for Content Ninja's requests (site key — and, until it is migrated, the old application
 * password).
 *
 * A request authenticated with Content Ninja's site key can ONLY do content work:
 * posts, pages, categories, media, WooCommerce products and product categories, SEO fields — nothing
 * administrative. Three locks, all of them only for Content Ninja's passwords (the user's own logins and
 * other applications are not affected):
 *
 *  1. Route allowlist: only the REST routes Content Ninja actually uses; everything else gets a 403.
 *  2. Capability lock: administrative capabilities (plugins, themes, users, options, updates, files, raw HTML,
 *     unfiltered uploads) are removed for the whole request — even inside the allowed routes.
 *  3. REST only: the old password is refused on XML-RPC (the key only ever works on the REST front controller).
 *
 * So even if the Content Ninja service were compromised, a stolen key could not install code, create users or
 * change settings on this site — and it stops working the moment this plugin is deactivated.
 *
 * Sites connected before 1.4.0 still hold an application password of ours. It is accepted for the migration
 * route and for reading the connection's own status only (`LEGACY_ROUTES`) — nothing can be written with it.
 *
 * @package ContentNinja
 */

defined( 'ABSPATH' ) || exit;

/**
 * Restricts what Content Ninja's requests can do.
 */
final class Content_Ninja_Scope {

	/**
	 * Allowed routes: method => route regexes (matched against the whole route).
	 *
	 * @var array<string,string[]>
	 */
	const ALLOWED_ROUTES = array(
		'GET'    => array(
			'/',
			'/content-ninja/v1/status',
			'/wp/v2/users/me',
			'/wp/v2/users/me/application-passwords/introspect',
			'/wp/v2/(posts|pages|categories|media|product_cat)(/\d+)?',
			'/wc/v3/products(/\d+)?',
			'/wc/v3/products/categories(/\d+)?',
			'/wc/v3/data/currencies/current',
		),
		'POST'   => array(
			'/wp/v2/posts(/\d+)?',
			'/wp/v2/media',
			'/wc/v3/products(/\d+)?',
			'/wc/v3/products/batch',
			'/wc/v3/products/categories(/\d+)?',
			'/wc/v3/products/categories/batch',
		),
		// Revoking the connection's own password (checked below: only Content Ninja's own passwords) and the key.
		'DELETE' => array(
			'/wp/v2/users/me/application-passwords/[0-9a-fA-F-]{36}',
			'/content-ninja/v1/key',
		),
	);

	/**
	 * What the OLD application password may still do (connections made before 1.4.0): ask for the site key,
	 * read the connection's own status and revoke itself. Nothing can be written with it.
	 *
	 * @var array<string,string[]>
	 */
	const LEGACY_ROUTES = array(
		'GET'    => array(
			'/',
			'/content-ninja/v1/status',
			'/wp/v2/users/me',
			'/wp/v2/users/me/application-passwords/introspect',
		),
		'POST'   => array(
			'/content-ninja/v1/key/migrate',
		),
		'DELETE' => array(
			'/wp/v2/users/me/application-passwords/[0-9a-fA-F-]{36}',
		),
	);

	/**
	 * Capabilities a Content Ninja request never has.
	 *
	 * @var string[]
	 */
	const DENIED_CAPS = array(
		'activate_plugins',
		'install_plugins',
		'update_plugins',
		'delete_plugins',
		'edit_plugins',
		'resume_plugins',
		'install_themes',
		'update_themes',
		'delete_themes',
		'edit_themes',
		'switch_themes',
		'resume_themes',
		'edit_theme_options',
		'customize',
		'update_core',
		'install_languages',
		'update_languages',
		'manage_options',
		'create_users',
		'add_users',
		'edit_users',
		'delete_users',
		'remove_users',
		'promote_users',
		'list_users',
		'edit_files',
		'import',
		'export',
		'unfiltered_html',
		'unfiltered_upload',
		'manage_network',
		'manage_sites',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_network_options',
		'upgrade_network',
		'setup_network',
		'delete_site',
		'delete_sites',
		'create_sites',
	);

	/**
	 * Hooks.
	 */
	public static function init() {
		// The locks only ever apply to Content Ninja's own REST requests. Front-end page loads run hundreds of
		// capability checks — none of them ours, so the filters are not even registered there.
		if ( Content_Ninja_Auth::is_rest_front_controller() ) {
			add_filter( 'user_has_cap', array( __CLASS__, 'strip_caps' ), PHP_INT_MAX, 4 );
			add_filter( 'rest_pre_dispatch', array( __CLASS__, 'check_route' ), 5, 3 );
		}
		add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'rest_only' ), 10, 3 );
	}

	/**
	 * Is the current request Content Ninja's? (Site key, or — on connections made before 1.4.0 — one of our
	 * own application passwords.)
	 *
	 * @return bool
	 */
	public static function is_scoped() {
		return Content_Ninja_Key::$authenticated || self::is_legacy_password();
	}

	/**
	 * Is the current request authenticated with one of Content Ninja's own application passwords?
	 *
	 * @return bool
	 */
	public static function is_legacy_password() {
		if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return false;
		}
		$uuid = rest_get_authenticated_app_password();
		if ( ! $uuid ) {
			return false;
		}
		// Called on every capability check: remember the answer per user + password for this request.
		static $known = array();
		$key = get_current_user_id() . ':' . $uuid;
		if ( ! isset( $known[ $key ] ) ) {
			$known[ $key ] = Content_Ninja_Auth::is_own_password( get_current_user_id(), $uuid );
		}
		return $known[ $key ];
	}

	/**
	 * Lock 2 — removes the administrative capabilities of a Content Ninja request.
	 *
	 * @param bool[]   $allcaps All capabilities of the user.
	 * @param string[] $caps    Required primitive capabilities.
	 * @param array    $args    The requested capability and its arguments.
	 * @param WP_User  $user    The user being checked.
	 * @return bool[]
	 */
	public static function strip_caps( $allcaps, $caps, $args, $user ) {
		if ( ! ( $user instanceof WP_User ) || $user->ID !== get_current_user_id() || ! self::is_scoped() ) {
			return $allcaps;
		}
		foreach ( self::DENIED_CAPS as $cap ) {
			unset( $allcaps[ $cap ] );
		}
		return $allcaps;
	}

	/**
	 * Lock 1 — only the routes Content Ninja uses.
	 *
	 * @param mixed           $result  Response to replace the requested one with (null = none yet).
	 * @param WP_REST_Server  $server  Server instance.
	 * @param WP_REST_Request $request The request.
	 * @return mixed
	 */
	public static function check_route( $result, $server, $request ) {
		if ( null !== $result || ! self::is_scoped() ) {
			return $result;
		}
		$method = strtoupper( $request->get_method() );
		$method = in_array( $method, array( 'PUT', 'PATCH' ), true ) ? 'POST' : $method;
		$method = 'HEAD' === $method ? 'GET' : $method;
		$route  = untrailingslashit( $request->get_route() );
		$route  = '' === $route ? '/' : $route;

		$routes = Content_Ninja_Key::$authenticated ? self::ALLOWED_ROUTES : self::LEGACY_ROUTES;
		if ( self::route_allowed( $routes, $method, $route ) && self::payload_allowed( $method, $route, $request ) ) {
			return $result;
		}
		return new WP_Error(
			'content_ninja_forbidden',
			__( 'Content Ninja can only manage content on this site.', 'content-ninja' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Is the method + route on the given allowlist?
	 *
	 * @param array<string,string[]> $routes The allowlist (key or legacy password).
	 * @param string                 $method Normalized method.
	 * @param string                 $route  Route without trailing slash.
	 * @return bool
	 */
	private static function route_allowed( $routes, $method, $route ) {
		$patterns = isset( $routes[ $method ] ) ? $routes[ $method ] : array();
		foreach ( $patterns as $pattern ) {
			if ( preg_match( '#^' . $pattern . '$#', $route ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Extra checks inside allowed routes: batches never delete, and only Content Ninja's own password can be revoked.
	 *
	 * @param string          $method  Normalized method.
	 * @param string          $route   Route.
	 * @param WP_REST_Request $request The request.
	 * @return bool
	 */
	private static function payload_allowed( $method, $route, $request ) {
		if ( 'DELETE' === $method && false !== strpos( $route, '/application-passwords/' ) ) {
			return Content_Ninja_Auth::is_own_password( get_current_user_id(), basename( $route ) );
		}
		if ( '/batch' === substr( $route, -6 ) ) {
			$delete = $request->get_param( 'delete' );
			return empty( $delete );
		}
		return true;
	}

	/**
	 * Lock 3 — Content Ninja's passwords work on the REST API only (never on XML-RPC).
	 *
	 * @param WP_Error $error The authentication errors so far.
	 * @param WP_User  $user  The user.
	 * @param array    $item  The application password being used.
	 */
	public static function rest_only( $error, $user, $item ) {
		if ( ! isset( $item['app_id'] ) || CONTENT_NINJA_APP_ID !== $item['app_id'] ) {
			return;
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			$error->add(
				'content_ninja_rest_only',
				__( 'This application password only works on the REST API.', 'content-ninja' )
			);
		}
	}
}
