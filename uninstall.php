<?php
/**
 * Uninstall: delete the site key and revoke every application password Content Ninja created on this site
 * (older connections) — and nothing else.
 *
 * @package ContentNinja
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'content_ninja_key' );
delete_option( 'content_ninja_legacy_pending' );
wp_clear_scheduled_hook( 'content_ninja_revoke_legacy' );

if ( ! class_exists( 'WP_Application_Passwords' ) ) {
	return;
}

$content_ninja_app_id = '6f3c2a9e-5b41-4d7a-9c0e-2f8d1b7a4e63';

$content_ninja_users = get_users(
	array(
		'fields'   => 'ID',
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off query on uninstall.
		'meta_key' => WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS,
	)
);

foreach ( $content_ninja_users as $content_ninja_user_id ) {
	$content_ninja_items = WP_Application_Passwords::get_user_application_passwords( (int) $content_ninja_user_id );
	foreach ( (array) $content_ninja_items as $content_ninja_item ) {
		if ( isset( $content_ninja_item['app_id'], $content_ninja_item['uuid'] ) && $content_ninja_app_id === $content_ninja_item['app_id'] ) {
			WP_Application_Passwords::delete_application_password( (int) $content_ninja_user_id, $content_ninja_item['uuid'] );
		}
	}
}
