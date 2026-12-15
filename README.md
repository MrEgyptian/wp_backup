# WP Backup

A minimal starter template for a WordPress plugin.

## Installation

1. Copy this directory to `wp-content/plugins/wp-backup`.
2. Activate **WP Backup** from the WordPress Plugins screen.
3. Open **Settings → WP Backup** to see the starter admin page.

## Customizing

The plugin entry point is `wp-backup.php`. Add plugin functionality there or
split it into additional files as the plugin grows. The starter page is
registered through the `admin_menu` hook and is restricted to users with the
`manage_options` capability.
