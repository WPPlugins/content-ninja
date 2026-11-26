<?php
/**
 * Plugin Name:       Content Ninja – AI Content for WooCommerce and Blogs
 * Description:       Connects your WordPress site to Content Ninja with one click: AI-written blog posts arrive with images, category and SEO title/description.
 * Version:           1.5.0
 * Requires at least: 5.7
 * Requires PHP:      7.4
 * Author:            Content Ninja
 * Author URI:        https://getcontentninja.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       content-ninja
 *
 * @package ContentNinja
 */

defined( 'ABSPATH' ) || exit;

define( 'CONTENT_NINJA_VERSION', '1.5.0' );
define( 'CONTENT_NINJA_FILE', __FILE__ );

/*
 * The fixed application id of Content Ninja. From 1.4.0 the plugin no longer creates application passwords —
 * this id only identifies the ones left behind by older connections, so cleanup never touches another app's.
 */
define( 'CONTENT_NINJA_APP_ID', '6f3c2a9e-5b41-4d7a-9c0e-2f8d1b7a4e63' );

/*
 * The only address this plugin ever sends data to (and only when the user approves a connection).
 * Developers can point it to a local instance from wp-config.php: define( 'CONTENT_NINJA_APP_URL', '…' ).
 */
if ( ! defined( 'CONTENT_NINJA_APP_URL' ) ) {
	define( 'CONTENT_NINJA_APP_URL', 'https://app.getcontentninja.com' );
}

require_once __DIR__ . '/includes/class-content-ninja-auth.php';
require_once __DIR__ . '/includes/class-content-ninja-key.php';
require_once __DIR__ . '/includes/class-content-ninja-scope.php';
require_once __DIR__ . '/includes/class-content-ninja-seo.php';
require_once __DIR__ . '/includes/class-content-ninja-below.php';
require_once __DIR__ . '/includes/class-content-ninja-rest.php';
require_once __DIR__ . '/includes/class-content-ninja-admin.php';

// The login safety net must be in place BEFORE any other plugin resolves the current user.
Content_Ninja_Auth::init();
// Content Ninja signs its requests with this site's own key (never an account password).
Content_Ninja_Key::init();
// Content Ninja's requests can only do content work — never administration (see the class).
Content_Ninja_Scope::init();
Content_Ninja_Rest::init();
// The long category text below the products (WooCommerce product categories).
Content_Ninja_Below::init();
Content_Ninja_Admin::init();
