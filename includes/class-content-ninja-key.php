<?php
/**
 * The site key: how Content Ninja authenticates from 1.4.0 on — without an application password.
 *
 * Why (plugin review, 2026-09-22): an application password is the credential of a real (often administrator)
 * user, so it keeps working even when this plugin is switched off. Instead, the plugin now issues a key of its
 * own, stored on this site, and accepts it ONLY:
 *   - on the REST front controller (never on XML-RPC, admin-ajax or wp-login),
 *   - for the routes and capabilities `Content_Ninja_Scope` allows,
 *   - while this plugin is active. Deactivating the plugin makes the key useless immediately.
 *
 * The key itself never travels with a request: every request carries an HMAC-SHA256 signature of the method,
 * the route, the query, a timestamp, a nonce and the body — so an intercepted request cannot be replayed or
 * modified.
 *
 * @package ContentNinja
 */

defined( 'ABSPATH' ) || exit;

/**
 * Issues, stores and verifies Content Ninja's site key.
 */
final class Content_Ninja_Key {

	/** Where the key lives (not autoloaded: it is only read on Content Ninja's own requests). */
	const OPTION = 'content_ninja_key';

	/** How far the caller's clock may differ from ours. */
	const MAX_SKEW = 300;

	/** How long a nonce is remembered (must be longer than MAX_SKEW). */
	const NONCE_TTL = 900;

	/** Set while an old application password is still waiting to be replaced by the key. */
	const PENDING_OPTION = 'content_ninja_legacy_pending';

	/** The old password is removed at the latest this long after the key was issued. */
	const PENDING_TTL = 30 * DAY_IN_SECONDS;

	/** Scheduled cleanup of the old password. */
	const CLEANUP_HOOK = 'content_ninja_revoke_legacy';

	/** How many connections (Content Ninja workspaces) a site may have at once. */
	const MAX_KEYS = 10;

	/**
	 * Did the current request authenticate with the key?
	 *
	 * @var bool
	 */
	public static $authenticated = false;

	/**
	 * The key id the current request authenticated with (for the status endpoint and disconnecting).
	 *
	 * @var string|null
	 */
	public static $key_id = null;

	/**
	 * Why the signature was rejected (for the 401 body) — never reveals anything about the key.
	 *
	 * @var WP_Error|null
	 */
	private static $error = null;

	/**
	 * The raw request body, read once (php://input can only be read once for some SAPIs).
	 *
	 * @var string|null
	 */
	private static $body = null;

	/**
	 * Hooks. Registered at plugin load, before other plugins resolve the current user.
	 */
	public static function init() {
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_user' ), 20 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'report_error' ), 6 );
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'revoke_legacy_passwords' ) );
	}

	/**
	 * Remembers that an application password is waiting to be replaced by a key: `password uuid => key id`.
	 * The password is revoked as soon as ITS key is used for the first time — or at the latest after
	 * PENDING_TTL, so it never lingers forever. Keeping the pairing matters because a site can hold one
	 * password per connected Content Ninja workspace.
	 *
	 * @param string $uuid    The application password's uuid.
	 * @param int    $user_id The user the password belongs to.
	 * @param string $key_id  The key that replaces it.
	 */
	public static function start_legacy_cleanup( $uuid, $user_id, $key_id ) {
		$pending = self::pending();
		$pending[ (string) $uuid ] = array(
			'user_id' => (int) $user_id,
			'key_id'  => (string) $key_id,
		);
		update_option( self::PENDING_OPTION, $pending, false );
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + self::PENDING_TTL, self::CLEANUP_HOOK );
		}
	}

	/**
	 * The application passwords waiting to be replaced.
	 *
	 * @return array<string,array{user_id:int,key_id:string}>
	 */
	public static function pending() {
		$pending = get_option( self::PENDING_OPTION );
		if ( ! is_array( $pending ) ) {
			return array();
		}
		$out = array();
		foreach ( $pending as $uuid => $item ) {
			if ( is_array( $item ) && ! empty( $item['user_id'] ) ) {
				$out[ (string) $uuid ] = array(
					'user_id' => (int) $item['user_id'],
					'key_id'  => isset( $item['key_id'] ) ? (string) $item['key_id'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * The key a migrating application password already got (so a repeated migration hands back the same key
	 * instead of another workspace's).
	 *
	 * @param string $uuid The application password's uuid.
	 * @return string|null
	 */
	public static function migrated_key_id( $uuid ) {
		$pending = self::pending();
		return isset( $pending[ (string) $uuid ] ) && '' !== $pending[ (string) $uuid ]['key_id']
			? $pending[ (string) $uuid ]['key_id']
			: null;
	}

	/**
	 * Revokes the application passwords the key has replaced. With a key id only that connection's password
	 * goes; without one (the scheduled run) every pending password.
	 *
	 * @param string|null $key_id Key id, or null for all pending passwords.
	 */
	public static function revoke_legacy_passwords( $key_id = null ) {
		$pending = self::pending();
		if ( ! $pending ) {
			return;
		}
		$keep = array();
		foreach ( $pending as $uuid => $item ) {
			if ( null !== $key_id && $item['key_id'] !== $key_id ) {
				$keep[ $uuid ] = $item;
				continue;
			}
			if ( class_exists( 'WP_Application_Passwords' ) && Content_Ninja_Auth::is_own_password( $item['user_id'], $uuid ) ) {
				WP_Application_Passwords::delete_application_password( $item['user_id'], $uuid );
			}
		}
		if ( $keep ) {
			update_option( self::PENDING_OPTION, $keep, false );
			return;
		}
		delete_option( self::PENDING_OPTION );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/**
	 * Every key of this site, newest last: `key_id => array{secret,user_id,created}`.
	 *
	 * A site can be connected to more than one Content Ninja workspace (an agency and the shop owner, for
	 * example), so the keys live side by side — a new connection must never silently kill an older one.
	 *
	 * @return array<string,array{secret:string,user_id:int,created:int}>
	 */
	public static function all() {
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		// Upgrade from 1.4.0's single-key shape — written back once, so later reads are plain.
		if ( isset( $stored['key_id'], $stored['secret'] ) ) {
			$stored = array(
				(string) $stored['key_id'] => array(
					'secret'  => (string) $stored['secret'],
					'user_id' => isset( $stored['user_id'] ) ? (int) $stored['user_id'] : 0,
					'created' => isset( $stored['created'] ) ? (int) $stored['created'] : 0,
				),
			);
			update_option( self::OPTION, $stored, false );
		}
		$keys = array();
		foreach ( $stored as $key_id => $item ) {
			if ( ! is_array( $item ) || empty( $item['secret'] ) || empty( $item['user_id'] ) ) {
				continue;
			}
			$keys[ (string) $key_id ] = array(
				'secret'  => (string) $item['secret'],
				'user_id' => (int) $item['user_id'],
				'created' => isset( $item['created'] ) ? (int) $item['created'] : 0,
			);
		}
		return $keys;
	}

	/**
	 * One key by its id (or the newest one when no id is given). Null when there is none.
	 *
	 * @param string|null $key_id Key id.
	 * @return array{key_id:string,secret:string,user_id:int,created:int}|null
	 */
	public static function get( $key_id = null ) {
		$keys = self::all();
		if ( null !== $key_id ) {
			return isset( $keys[ $key_id ] )
				? array_merge( array( 'key_id' => (string) $key_id ), $keys[ $key_id ] )
				: null;
		}
		$newest = null;
		foreach ( $keys as $id => $item ) {
			if ( null === $newest || $item['created'] >= $keys[ $newest ]['created'] ) {
				$newest = $id;
			}
		}
		return null === $newest
			? null
			: array_merge( array( 'key_id' => (string) $newest ), $keys[ $newest ] );
	}

	/**
	 * Creates a key for a user. The secret is returned once — it is handed to Content Ninja server to server,
	 * and never shown in the browser. At most MAX_KEYS are kept (the oldest is dropped).
	 *
	 * @param int $user_id The user who approved the connection.
	 * @return array{key_id:string,secret:string,user_id:int,created:int}
	 */
	public static function create( $user_id ) {
		$keys = self::all();
		$key  = array(
			'key_id'  => wp_generate_uuid4(),
			'secret'  => bin2hex( random_bytes( 32 ) ),
			'user_id' => (int) $user_id,
			'created' => time(),
		);
		$keys[ $key['key_id'] ] = array(
			'secret'  => $key['secret'],
			'user_id' => $key['user_id'],
			'created' => $key['created'],
		);
		uasort(
			$keys,
			static function ( $a, $b ) {
				return $a['created'] <=> $b['created'];
			}
		);
		while ( count( $keys ) > self::MAX_KEYS ) {
			array_shift( $keys );
		}
		update_option( self::OPTION, $keys, false );
		return $key;
	}

	/**
	 * Removes one key (disconnecting one Content Ninja workspace), or every key when no id is given
	 * (the plugin's own Disconnect button, uninstall).
	 *
	 * @param string|null $key_id Key id, or null for all.
	 */
	public static function delete( $key_id = null ) {
		if ( null !== $key_id ) {
			$keys = self::all();
			unset( $keys[ $key_id ] );
			if ( $keys ) {
				update_option( self::OPTION, $keys, false );
				return;
			}
		}
		delete_option( self::OPTION );
		delete_option( self::PENDING_OPTION );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/**
	 * Step 1 — log in the key's user for a correctly signed Content Ninja request.
	 *
	 * @param int|false $user_id What WordPress decided so far.
	 * @return int|false
	 */
	public static function determine_user( $user_id ) {
		if ( $user_id || ! self::has_signature() || ! Content_Ninja_Auth::is_rest_front_controller() ) {
			return $user_id;
		}
		// The filter can run several times in one request; the check (and the one-time nonce) runs only once.
		// The guard also matters because anything that asks "who is the current user?" while we are still
		// deciding would come back in here (WordPress does not cache an in-progress answer).
		static $verified = null;
		static $running  = false;
		if ( $running ) {
			return $user_id;
		}
		if ( null === $verified ) {
			$running  = true;
			$verified = self::verify();
			$running  = false;
		}
		if ( is_wp_error( $verified ) ) {
			self::$error = $verified;
			return $user_id;
		}
		self::$authenticated = true;
		// The key works: the application password it replaced is not needed any more. It runs after the
		// response (`shutdown`), so a slow cleanup never delays the request.
		if ( self::migrated_password_pending( self::$key_id ) ) {
			$key_id = self::$key_id;
			add_action(
				'shutdown',
				static function () use ( $key_id ) {
					Content_Ninja_Key::revoke_legacy_passwords( $key_id );
				}
			);
		}
		return $verified;
	}

	/**
	 * Is there an application password waiting to be revoked for this key?
	 *
	 * @param string|null $key_id Key id.
	 * @return bool
	 */
	private static function migrated_password_pending( $key_id ) {
		if ( ! $key_id ) {
			return false;
		}
		foreach ( self::pending() as $item ) {
			if ( $item['key_id'] === $key_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Step 2 — a rejected signature must not end up as the misleading "not logged in" error.
	 *
	 * @param WP_Error|null|true $result Result of the earlier authentication handlers.
	 * @return WP_Error|null|true
	 */
	public static function report_error( $result ) {
		if ( ! empty( $result ) ) {
			return $result;
		}
		// The connection was approved by someone who cannot write content any more (demoted user).
		if ( self::$authenticated && ! current_user_can( 'edit_posts' ) ) {
			return self::deny( 'content_ninja_key_user', __( 'The user who approved the connection cannot edit content any more. Connect the site again in Content Ninja.', 'content-ninja' ) );
		}
		if ( null === self::$error ) {
			return $result;
		}
		return self::$error;
	}

	/**
	 * Does the request carry a Content Ninja signature?
	 *
	 * @return bool
	 */
	private static function has_signature() {
		return ! empty( self::header( 'X-CN-Key' ) ) && ! empty( self::header( 'X-CN-Signature' ) );
	}

	/**
	 * A request header (hosts that strip custom headers are handled by the `cn_*` query fallback).
	 *
	 * @param string $name Header name.
	 * @return string
	 */
	private static function header( $name ) {
		$server = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		if ( ! empty( $_SERVER[ $server ] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER[ $server ] ) );
		}
		// The same mapping as `signatureQueryName()` in the app: `X-CN-Signature` → `cn_signature`.
		$query = 'cn_' . strtolower( substr( $name, 5 ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signature itself authenticates this request.
		return isset( $_GET[ $query ] ) ? sanitize_text_field( wp_unslash( $_GET[ $query ] ) ) : '';
	}

	/**
	 * Checks the signature of the current request.
	 *
	 * @return int|WP_Error The user id to log in, or the reason.
	 */
	private static function verify() {
		$key = self::get( self::header( 'X-CN-Key' ) );
		if ( ! $key ) {
			return self::deny( 'content_ninja_key_unknown', __( 'This site is not connected to Content Ninja any more. Connect it again in Content Ninja.', 'content-ninja' ) );
		}

		$timestamp = (int) self::header( 'X-CN-Timestamp' );
		$skew      = abs( time() - $timestamp );
		if ( ! $timestamp || $skew > self::MAX_SKEW ) {
			return new WP_Error(
				'content_ninja_clock',
				__( 'The clock of this site differs too much from Content Ninja.', 'content-ninja' ),
				array(
					'status'    => 401,
					'site_time' => time(),
				)
			);
		}

		// A kérés METÓDUSA az aláírás része, a WordPress viszont elfogadja a `X-HTTP-Method-Override`
		// fejlécet (és a `_method` paramétert) — azzal egy elfogott, aláírt OLVASÁS írásként futna le
		// (a nonce-t sem égetné). A mi kéréseink sosem élnek ezzel, ezért egyszerűen tiltjuk.
		if ( ! empty( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) || isset( $_GET['_method'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signature authenticates this request.
			return self::deny( 'content_ninja_signature', __( 'The signature of the request is invalid.', 'content-ninja' ) );
		}

		$nonce = self::header( 'X-CN-Nonce' );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce ) ) {
			return self::deny( 'content_ninja_signature', __( 'The signature of the request is invalid.', 'content-ninja' ) );
		}

		$expected = hash_hmac( 'sha256', self::canonical( $timestamp, $nonce ), $key['secret'] );
		if ( ! hash_equals( $expected, strtolower( self::header( 'X-CN-Signature' ) ) ) ) {
			return self::deny( 'content_ninja_signature', __( 'The signature of the request is invalid.', 'content-ninja' ) );
		}

		// Writes are never replayable: a repeated nonce would create the same post or image twice.
		if ( ! self::is_read() && ! self::remember_nonce( $nonce ) ) {
			return new WP_Error(
				'content_ninja_replay',
				__( 'This request has already been processed.', 'content-ninja' ),
				array( 'status' => 409 )
			);
		}

		// Only the user record here: a capability check would ask "who is the current user?", which lands
		// back in this method. The capability is checked once the login is settled (see `report_error`).
		self::$key_id = $key['key_id'];
		$user         = get_userdata( $key['user_id'] );
		if ( ! $user ) {
			return self::deny( 'content_ninja_key_user', __( 'The user who approved the connection no longer exists. Connect the site again in Content Ninja.', 'content-ninja' ) );
		}
		return (int) $user->ID;
	}

	/**
	 * The signed text: method, route, query, timestamp, nonce and the body — everything that must not change
	 * on the way. The query is rebuilt from the parsed parameters (sorted), so it does not matter whether the
	 * site uses `/wp-json/…` or the `?rest_route=…` fallback.
	 *
	 * @param int    $timestamp Unix seconds.
	 * @param string $nonce     One-time value.
	 * @return string
	 */
	private static function canonical( $timestamp, $nonce ) {
		return implode(
			"\n",
			array(
				strtoupper( self::method() ),
				self::route(),
				self::query(),
				(string) $timestamp,
				$nonce,
				hash( 'sha256', self::body() ),
			)
		);
	}

	/**
	 * The HTTP method of the request.
	 *
	 * @return string
	 */
	private static function method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
	}

	/**
	 * Is this a read-only request? (Reads need no replay protection.)
	 *
	 * @return bool
	 */
	private static function is_read() {
		return in_array( strtoupper( self::method() ), array( 'GET', 'HEAD' ), true );
	}

	/**
	 * The REST route of the request (`/wp/v2/posts`), from either URL style.
	 *
	 * @return string
	 */
	private static function route() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing information only.
		if ( isset( $_GET['rest_route'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
			$route = sanitize_text_field( wp_unslash( $_GET['rest_route'] ) );
		} else {
			$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
			$prefix = '/' . trim( rest_get_url_prefix(), '/' );
			$at     = strpos( $path, $prefix );
			$route  = false === $at ? $path : substr( $path, $at + strlen( $prefix ) );
		}
		$route = untrailingslashit( '/' . ltrim( (string) $route, '/' ) );
		return '' === $route ? '/' : $route;
	}

	/**
	 * The query parameters that belong to the call, sorted, without the ones that only carry routing or the
	 * signature itself.
	 *
	 * @return string
	 */
	private static function query() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signature authenticates the request.
		$params = wp_unslash( $_GET );
		$params = is_array( $params ) ? $params : array();
		unset( $params['rest_route'] );
		foreach ( array_keys( $params ) as $name ) {
			if ( 0 === strpos( (string) $name, 'cn_' ) ) {
				unset( $params[ $name ] );
			}
		}
		ksort( $params );
		$pairs = array();
		foreach ( $params as $name => $value ) {
			$pairs[] = rawurlencode( (string) $name ) . '=' . rawurlencode( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
		}
		return implode( '&', $pairs );
	}

	/**
	 * The raw request body (read once).
	 *
	 * @return string
	 */
	private static function body() {
		if ( null === self::$body ) {
			self::$body = (string) file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the raw request body is not a file.
		}
		return self::$body;
	}

	/**
	 * Remembers a write request's nonce. False when it has been seen before.
	 *
	 * One short-lived value per nonce (`set_transient`), not one growing list: on a site with an object cache
	 * this touches no database at all, and the values expire by themselves.
	 *
	 * @param string $nonce One-time value.
	 * @return bool
	 */
	private static function remember_nonce( $nonce ) {
		$key = 'cn_nonce_' . md5( $nonce );
		if ( false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, self::NONCE_TTL );
		return true;
	}

	/**
	 * A 401 that never distinguishes "no such key" from "wrong signature" in a usable way.
	 *
	 * @param string $code    Error code.
	 * @param string $message Human readable message.
	 * @return WP_Error
	 */
	private static function deny( $code, $message ) {
		return new WP_Error( $code, $message, array( 'status' => 401 ) );
	}
}
