<?php
/**
 * Plugin Name: WP Backup
 * Description: A starter template for a WordPress plugin.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-3.0-or-later
 * Text Domain: wp-backup
 *
 * @package WP_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the starter plugin page to the WordPress admin menu.
 *
 * @return void
 */
function wp_backup_add_admin_menu() {
	add_options_page(
		__( 'WP Backup', 'wp-backup' ),
		__( 'WP Backup', 'wp-backup' ),
		'manage_options',
		'wp-backup',
		'wp_backup_render_admin_page'
	);
}
add_action( 'admin_menu', 'wp_backup_add_admin_menu' );

/**
 * Renders the starter plugin settings page.
 *
 * @return void
 */
function wp_backup_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'WP Backup', 'wp-backup' ); ?></h1>
		<p><?php esc_html_e( 'Your plugin is ready for you to add functionality.', 'wp-backup' ); ?></p>
	</div>
	<?php
}
