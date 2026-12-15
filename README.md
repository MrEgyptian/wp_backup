# WP Backup

Export selected or all WordPress database tables as an `.sql` or Gzipped `.sql.gz` file.

## Requirements

- WordPress 6.0 or higher
- PHP 7.4 or higher (`zlib` extension required for Gzip compression)

## Installation

1. Copy this directory to `wp-content/plugins/wp-backup`.
2. Activate **WP Backup** from the WordPress Plugins screen.
3. Open **Tools → DB Backup** to select tables and download a backup.

## Notes

The plugin entry point is `wp-backup.php`. The admin page is registered through `add_management_page()` under the `admin_menu` hook and exports via `POST` to `admin_post_sdb_export_database`. Access is restricted to `manage_options` on single-site installs (`manage_network` on Multisite), protected by a WordPress nonce, and scoped to tables matching the WordPress table prefix.
