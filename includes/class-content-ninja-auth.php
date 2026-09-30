<?php
/**
 * Login safety net for Content Ninja's REST requests.
 *
 * Why this exists (measured on a live site): some plugins (e.g. Elementor Pro) resolve the current user very
 * early, on `plugins_loaded`. At that point WordPress does not yet know the request is a REST request, skips
 * the application password and caches the visitor as logged out — so every correct password gets
 * `rest_not_logged_in`. This class fixes that, but ONLY for requests that come from Content Ninja (they carry
 * the `X-CN-Authorization` header) and — in the fallback — only for Content Ninja's own application passwords.
 *
 * @package ContentNinja
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes application passwords work for Content Ninja's requests.
 */
final class Content_Ninja_Auth {

	/**
	 * Whether the fallback (step 3) had to log the user in — reported by the status endpoint.
	 *
	 * @var bool
	 */
	public static $safety_net_used = false;

	/**
	 * Registers the hooks. Called when the plugin file loads — before `plugins_loaded`.
	 */
	public static function init() {
		self::import_fallback_header();
		add_filter( 'application_password_is_api_request', array( __CLASS__, 'flag_api_request' ) );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'safety_net' ), 5 );
	}

	/**
	 * Is this a REST request sent by Content Ninja? (It always sends the `X-CN-Authorization` header.)
	 *
	 * @return bool
	 */
	public static function is_content_ninja_request() {
		if ( empty( $_SERVER['HTTP_X_CN_AUTHORIZATION'] ) ) {
			return false;
		}
		return self::is_rest_front_controller();
	}

	/**
	 * Is this request served by the REST front controller? Content Ninja's logins (password and key alike) are
	 * never accepted anywhere else — not on wp-login.php, admin-ajax.php or admin-post.php.
	 *
	 * @return bool
	 */
	public static function is_rest_front_controller() {
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
		if ( 'index.php' !== $script || is_admin() || wp_doing_ajax() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check, no state change.
		if ( isset( $_GET['rest_route'] ) ) {
			return true;
		}
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path   = (string) wp_parse_url( $uri, PHP_URL_PATH ); // The path only: a query string must not count.
		$prefix = '/' . trim( rest_get_url_prefix(), '/' ) . '/';
		return false !== strpos( $path, $prefix );
	}

	/**
	 * The Basic credentials of the request: the standard header, or — when the host strips it — ours.
	 *
	 * @return array{0:string,1:string} Username and password (empty strings when missing).
	 */
	private static function credentials() {
		if ( ! empty( $_SERVER['PHP_AUTH_USER'] ) ) {
			$user = sanitize_user( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) );
			$pass = isset( $_SERVER['PHP_AUTH_PW'] ) ? preg_replace( '/[^A-Za-z0-9 ]/', '', sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ) ) : '';
			return array( $user, $pass );
		}
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_CN_AUTHORIZATION' ) as $key ) {
			if ( empty( $_SERVER[ $key ] ) ) {
				continue;
			}
			$header = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			if ( 0 !== stripos( $header, 'basic ' ) ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding HTTP Basic credentials.
			$decoded = base64_decode( trim( substr( $header, 6 ) ), true );
			if ( false === $decoded || false === strpos( $decoded, ':' ) ) {
				continue;
			}
			list( $user, $pass ) = explode( ':', $decoded, 2 );
			return array( sanitize_user( $user ), preg_replace( '/[^A-Za-z0-9 ]/', '', $pass ) );
		}
		return array( '', '' );
	}

	/**
	 * Step 1 — fallback header: when the host strips `Authorization`, WordPress never sees the password. For
	 * Content Ninja's requests we copy our own header into the place WordPress reads it from.
	 */
	private static function import_fallback_header() {
		if ( ! self::is_content_ninja_request() || ! empty( $_SERVER['PHP_AUTH_USER'] ) ) {
			return;
		}
		list( $user, $pass ) = self::credentials();
		if ( '' !== $user && '' !== $pass ) {
			$_SERVER['PHP_AUTH_USER'] = $user;
			$_SERVER['PHP_AUTH_PW']   = $pass;
		}
	}

	/**
	 * Step 2 — tell WordPress early that Content Ninja's request IS an API request, so the application
	 * password is checked even if another plugin resolves the user before the REST API starts.
	 *
	 * @param bool $is_api_request What WordPress decided so far.
	 * @return bool
	 */
	public static function flag_api_request( $is_api_request ) {
		return $is_api_request || self::is_content_ninja_request();
	}

	/**
	 * Step 3 — safety net (the WooCommerce "authentication fallback" pattern): if the request still arrives
	 * logged out, check the application password again — and log in ONLY if it is Content Ninja's own password.
	 *
	 * @param WP_Error|null|true $result Result of the earlier authentication handlers.
	 * @return WP_Error|null|true
	 */
	public static function safety_net( $result ) {
		if ( ! empty( $result ) || ! self::is_content_ninja_request() || get_current_user_id() ) {
			return $result;
		}
		// WordPress already checked the password and rejected it: let core report that (with its 401).
		global $wp_rest_application_password_status;
		if ( is_wp_error( $wp_rest_application_password_status ) ) {
			return $result;
		}
		list( $user, $pass ) = self::credentials();
		if ( '' === $user || '' === $pass ) {
			return $result;
		}
		$authed = wp_authenticate_application_password( null, $user, $pass );
		if ( is_wp_error( $authed ) ) {
			// The real reason (e.g. incorrect_password) instead of the misleading rest_not_logged_in.
			return new WP_Error( $authed->get_error_code(), $authed->get_error_message(), array( 'status' => 401 ) );
		}
		if ( ! ( $authed instanceof WP_User ) ) {
			return $result;
		}
		if ( ! self::is_own_password( $authed->ID, rest_get_authenticated_app_password() ) ) {
			return $result;
		}
		wp_set_current_user( $authed->ID );
		self::$safety_net_used = true;
		return true;
	}

	/**
	 * Does the given application password belong to Content Ninja?
	 *
	 * @param int         $user_id User id.
	 * @param string|null $uuid    Application password uuid.
	 * @return bool
	 */
	public static function is_own_password( $user_id, $uuid ) {
		if ( ! $uuid || ! class_exists( 'WP_Application_Passwords' ) ) {
			return false;
		}
		$item = WP_Application_Passwords::get_user_application_password( $user_id, $uuid );
		return is_array( $item ) && isset( $item['app_id'] ) && CONTENT_NINJA_APP_ID === $item['app_id'];
	}

	/**
	 * Removes Content Ninja's own application passwords of a user (connections made before 1.4.0). One place,
	 * because both the plugin's Disconnect button and Content Ninja's own disconnect call it.
	 *
	 * @param int $user_id User id.
	 */
	public static function revoke_own_passwords( $user_id ) {
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return;
		}
		foreach ( self::own_passwords( $user_id ) as $item ) {
			WP_Application_Passwords::delete_application_password( $user_id, $item['uuid'] );
		}
	}

	/**
	 * Content Ninja's application passwords of a user.
	 *
	 * @param int $user_id User id.
	 * @return array[]
	 */
	public static function own_passwords( $user_id ) {
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return array();
		}
		$items = WP_Application_Passwords::get_user_application_passwords( $user_id );
		return array_values(
			array_filter(
				is_array( $items ) ? $items : array(),
				static function ( $item ) {
					return isset( $item['app_id'] ) && CONTENT_NINJA_APP_ID === $item['app_id'];
				}
			)
		);
	}
}
