<?php
/**
 * The plugin's admin page: approving a connection, the list of connections, disconnecting.
 *
 * The connection handshake (only ever started by the user):
 *   1. In Content Ninja the user clicks "Connect to WordPress" and lands here with a one-time ticket.
 *   2. The user approves. The plugin creates a key of its own for Content Ninja (never an account password)
 *      and sends it server-to-server to Content Ninja's fixed address. The key never appears in a URL.
 *   3. Content Ninja checks the key against this site, then the browser goes back to Content Ninja.
 *
 * @package ContentNinja
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin page + handshake.
 */
final class Content_Ninja_Admin {

	const PAGE_SLUG      = 'content-ninja';
	const CAPABILITY     = 'edit_posts';
	const CONNECT_ACTION = 'content_ninja_connect';
	const REVOKE_ACTION  = 'content_ninja_disconnect';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_post_' . self::CONNECT_ACTION, array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_' . self::REVOKE_ACTION, array( __CLASS__, 'handle_disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CONTENT_NINJA_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * The admin menu entry.
	 */
	public static function register_page() {
		add_menu_page(
			__( 'Content Ninja', 'content-ninja' ),
			__( 'Content Ninja', 'content-ninja' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-edit-page',
			81
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'content-ninja' ) . '</a>' );
		return $links;
	}

	/**
	 * A one-time ticket is letters, digits, `-` and `_` only.
	 *
	 * @param string $ticket Raw value.
	 * @return bool
	 */
	private static function is_valid_ticket( $ticket ) {
		return (bool) preg_match( '/^[A-Za-z0-9_-]{20,128}$/', $ticket );
	}

	/**
	 * The page: approval screen (with a ticket) or the connection overview.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'content-ninja' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the ticket only selects the screen; the approval itself is nonce-protected.
		$ticket = isset( $_GET['cn_connect'] ) ? sanitize_text_field( wp_unslash( $_GET['cn_connect'] ) ) : '';

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Content Ninja', 'content-ninja' ) . '</h1>';
		self::render_notice();

		if ( '' !== $ticket ) {
			self::render_approval( $ticket );
		} else {
			self::render_overview();
		}
		echo '</div>';
	}

	/**
	 * Result notice after a redirect (connected / disconnected / error).
	 */
	private static function render_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$notice = isset( $_GET['cn_notice'] ) ? sanitize_key( wp_unslash( $_GET['cn_notice'] ) ) : '';
		if ( 'disconnected' === $notice ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Disconnected. Content Ninja can no longer access this site with your user.', 'content-ninja' ) . '</p></div>';
		}
		if ( 'error' === $notice ) {
			$message = get_transient( 'content_ninja_error_' . get_current_user_id() );
			delete_transient( 'content_ninja_error_' . get_current_user_id() );
			if ( $message ) {
				/* translators: %s: the reason returned by Content Ninja. */
				$text = sprintf( __( 'The connection failed: %s', 'content-ninja' ), $message );
				echo '<div class="notice notice-error"><p>' . esc_html( $text ) . '</p></div>';
			}
		}
	}

	/**
	 * The approval screen.
	 *
	 * @param string $ticket The one-time ticket from Content Ninja.
	 */
	private static function render_approval( $ticket ) {
		if ( ! self::is_valid_ticket( $ticket ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This connection link is invalid or has expired. Start again from Content Ninja.', 'content-ninja' ) . '</p></div>';
			return;
		}
		$user = wp_get_current_user();
		// WHO is asking: without this, anyone could start a connection to this site from their own Content Ninja
		// workspace and trick the owner into approving it. Unknown / expired tickets cannot be approved.
		$info = self::requester_info( $ticket );
		if ( is_wp_error( $info ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $info->get_error_message() ) . '</p></div>';
			return;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		/* translators: 1: site address, 2: user display name. */
		$intro = sprintf( __( 'Content Ninja is requesting access to %1$s on behalf of the user "%2$s":', 'content-ninja' ), $host, $user->display_name );
		/* translators: 1: Content Ninja workspace name, 2: masked e-mail address of the person who started the connection. */
		$requester = sprintf( __( 'Requested by the "%1$s" workspace (%2$s).', 'content-ninja' ), $info['workspace'], $info['requester'] );

		echo '<div class="card" style="max-width:640px">';
		echo '<h2>' . esc_html__( 'Connect to Content Ninja', 'content-ninja' ) . '</h2>';
		echo '<p><strong>' . esc_html( $requester ) . '</strong></p>';
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Only approve if you started this connection in Content Ninja yourself. If you do not recognise the requester, click Cancel.', 'content-ninja' ) . '</p></div>';
		echo '<p>' . esc_html( $intro ) . '</p><ul style="list-style:disc;padding-left:1.5em">';
		echo '<li>' . esc_html__( 'write and publish blog posts', 'content-ninja' ) . '</li>';
		echo '<li>' . esc_html__( 'upload images to the media library', 'content-ninja' ) . '</li>';
		if ( Content_Ninja_Seo::active_plugin() ) {
			echo '<li>' . esc_html__( 'fill in the SEO title and description', 'content-ninja' ) . '</li>';
		}
		if ( defined( 'WC_VERSION' ) ) {
			echo '<li>' . esc_html__( 'read and update WooCommerce products', 'content-ninja' ) . '</li>';
		}
		echo '</ul>';
		echo '<p>' . esc_html__( 'Content only: this access cannot install, change or remove plugins or themes, manage users, change settings or run updates, even if your user is an administrator.', 'content-ninja' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Content Ninja gets a key that belongs to this site only — never your account password. The key works through this plugin: deactivate it and the access stops at once. You can disconnect here at any time.', 'content-ninja' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::CONNECT_ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::CONNECT_ACTION ) . '">';
		echo '<input type="hidden" name="cn_ticket" value="' . esc_attr( $ticket ) . '">';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Approve', 'content-ninja' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( CONTENT_NINJA_APP_URL . '/integrations?wp=cancelled' ) . '">' . esc_html__( 'Cancel', 'content-ninja' ) . '</a></p>';
		echo '</form></div>';
	}

	/**
	 * Asks Content Ninja who started this connection (workspace name + masked e-mail). Does not use up the ticket.
	 *
	 * @param string $ticket The one-time ticket.
	 * @return array{workspace:string,requester:string}|WP_Error
	 */
	private static function requester_info( $ticket ) {
		$response = wp_remote_post(
			CONTENT_NINJA_APP_URL . '/api/integrations/wordpress/connect/info',
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( array( 'ticket' => $ticket ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'cn_unreachable', __( 'Content Ninja did not respond. Please try again in a few minutes.', 'content-ninja' ) );
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $body ) || empty( $body['ok'] ) ) {
			return new WP_Error( 'cn_ticket', __( 'This connection link is invalid or has expired. Start again from Content Ninja.', 'content-ninja' ) );
		}
		return array(
			'workspace' => isset( $body['workspace'] ) ? sanitize_text_field( (string) $body['workspace'] ) : '—',
			'requester' => isset( $body['requester'] ) ? sanitize_text_field( (string) $body['requester'] ) : '—',
		);
	}

	/**
	 * The overview: this user's Content Ninja connections + disconnect.
	 */
	private static function render_overview() {
		$keys  = Content_Ninja_Key::all();
		$items = $keys ? array() : Content_Ninja_Auth::own_passwords( get_current_user_id() );
		if ( $keys ) {
			echo '<p><strong>' . esc_html__( 'Connected.', 'content-ninja' ) . '</strong> ' . esc_html__( 'Content Ninja can write content on this site with its own key.', 'content-ninja' ) . '</p>';
			echo '<table class="widefat striped" style="max-width:640px"><thead><tr>';
			echo '<th>' . esc_html__( 'Approved by', 'content-ninja' ) . '</th><th>' . esc_html__( 'Connected on', 'content-ninja' ) . '</th><th>' . esc_html__( 'Key', 'content-ninja' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $keys as $key_id => $item ) {
				$owner   = get_user_by( 'id', $item['user_id'] );
				$created = $item['created'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $item['created'] ) : '—';
				echo '<tr><td>' . esc_html( $owner ? $owner->display_name : '—' ) . '</td>';
				echo '<td>' . esc_html( $created ) . '</td>';
				echo '<td>' . esc_html( substr( (string) $key_id, 0, 8 ) ) . '…</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'The key only works through this plugin and only for content. Deactivating the plugin stops the access immediately.', 'content-ninja' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:1em">';
			wp_nonce_field( self::REVOKE_ACTION );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::REVOKE_ACTION ) . '">';
			echo '<button type="submit" class="button">' . esc_html__( 'Disconnect', 'content-ninja' ) . '</button>';
			echo '</form>';
			return;
		}
		if ( empty( $items ) ) {
			echo '<p><strong>' . esc_html__( 'Not connected yet.', 'content-ninja' ) . '</strong></p>';
			echo '<p>' . esc_html__( 'To connect, open Content Ninja → Integrations → WordPress / WooCommerce, enter this site\'s address and click "Connect to WordPress".', 'content-ninja' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( CONTENT_NINJA_APP_URL . '/integrations' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open Content Ninja', 'content-ninja' ) . '</a></p>';
			return;
		}
		// A connection made before 1.4.0: still on an application password until Content Ninja swaps it for a key.
		echo '<p><strong>' . esc_html__( 'Connected.', 'content-ninja' ) . '</strong> ' . esc_html__( 'Content Ninja can publish to this site with your user. The access is switched to a key of this plugin the next time Content Ninja works on the site.', 'content-ninja' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:640px"><thead><tr>';
		echo '<th>' . esc_html__( 'Created', 'content-ninja' ) . '</th><th>' . esc_html__( 'Last used', 'content-ninja' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $items as $item ) {
			$created = ! empty( $item['created'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $item['created'] ) : '—';
			$used    = ! empty( $item['last_used'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $item['last_used'] ) : __( 'Never', 'content-ninja' );
			echo '<tr><td>' . esc_html( $created ) . '</td><td>' . esc_html( $used ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:1em">';
		wp_nonce_field( self::REVOKE_ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::REVOKE_ACTION ) . '">';
		echo '<button type="submit" class="button">' . esc_html__( 'Disconnect', 'content-ninja' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Redirects back to the admin page with an error message.
	 *
	 * @param string $message Human readable reason.
	 */
	private static function fail( $message ) {
		set_transient( 'content_ninja_error_' . get_current_user_id(), $message, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&cn_notice=error' ) );
		exit;
	}

	/**
	 * Approve: create the site key and hand it to Content Ninja (server to server).
	 */
	public static function handle_connect() {
		check_admin_referer( self::CONNECT_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'content-ninja' ) );
		}
		$ticket = isset( $_POST['cn_ticket'] ) ? sanitize_text_field( wp_unslash( $_POST['cn_ticket'] ) ) : '';
		if ( ! self::is_valid_ticket( $ticket ) ) {
			self::fail( __( 'This connection link is invalid or has expired. Start again from Content Ninja.', 'content-ninja' ) );
		}
		$user = wp_get_current_user();
		$key  = Content_Ninja_Key::create( $user->ID );

		$response = wp_remote_post(
			CONTENT_NINJA_APP_URL . '/api/integrations/wordpress/connect',
			array(
				'timeout'     => 45,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode(
					array(
						'ticket'         => $ticket,
						'site_url'       => home_url(),
						'user_login'     => $user->user_login,
						'key_id'         => $key['key_id'],
						'secret'         => $key['secret'],
						'plugin_version' => CONTENT_NINJA_VERSION,
						'wp_version'     => get_bloginfo( 'version' ),
					)
				),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['ok'] ) ) {
			// The new key is useless without Content Ninja — drop it (other connections keep theirs).
			Content_Ninja_Key::delete( $key['key_id'] );
			$reason = is_array( $body ) && isset( $body['error']['message'] ) ? sanitize_text_field( $body['error']['message'] ) : '';
			self::fail( '' !== $reason ? $reason : __( 'Content Ninja did not respond. Please try again in a few minutes.', 'content-ninja' ) );
		}

		// A connection made before 1.4.0 left an application password behind: it is not needed any more.
		Content_Ninja_Auth::revoke_own_passwords( $user->ID );

		// Back to Content Ninja: its fixed address is the only external host this redirect allows.
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) {
				$hosts[] = (string) wp_parse_url( CONTENT_NINJA_APP_URL, PHP_URL_HOST );
				return $hosts;
			}
		);
		wp_safe_redirect( CONTENT_NINJA_APP_URL . '/integrations?wp=connected' );
		exit;
	}

	/**
	 * Disconnect: delete the site key (and any application password left from an older connection).
	 */
	public static function handle_disconnect() {
		check_admin_referer( self::REVOKE_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'content-ninja' ) );
		}
		Content_Ninja_Key::delete();
		Content_Ninja_Auth::revoke_own_passwords( get_current_user_id() );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&cn_notice=disconnected' ) );
		exit;
	}

}
