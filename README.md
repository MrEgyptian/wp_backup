# WP Backup

Export selected or all WordPress database tables as an `.sql` or Gzipped `.sql.gz` file, and restore `.sql` / `.sql.gz` backups from **Tools → DB Backup**.

## Screenshot

![WP Backup Admin Interface](assets/screenshot-1.png)

## Requirements

- WordPress 6.0 or higher
- PHP 7.4 or higher (`zlib` extension required for Gzip export/restore)

## Installation

1. Copy this directory to `wp-content/plugins/wp-backup`.
2. Activate **WP Backup** from the WordPress Plugins screen.
3. Open **Tools → DB Backup** to export or restore database backups.

## Notes

The plugin entry point is `wp-backup.php`. The admin page is registered through `add_management_page()` under `admin_menu`, exporting via `POST` to `admin_post_sdb_export_database` and restoring via `POST` to `admin_post_sdb_restore_database`. Access is restricted to `manage_options` on single-site installs (`manage_network` on Multisite), protected by WordPress nonces, and scoped to tables matching the WordPress table prefix.
