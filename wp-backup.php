<?php
/**
 * Plugin Name: Wp Backup
 * Description: Export selected or all WordPress database tables as an SQL or Gzipped SQL file.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Your Name
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: simple-db-backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'Simple_DB_Backup_Plugin' ) ) {

	class Simple_DB_Backup_Plugin {

		private const ACTION     = 'sdb_export_database';
		private const NONCE_NAME = 'sdb_backup_nonce';
		private const CHUNK_SIZE = 500;

		public function __construct() {
			add_action( 'admin_menu', array( $this, 'register_menu' ) );
			add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_export' ) );
		}

		/**
		 * Register submenu page under Tools.
		 */
		public function register_menu(): void {
			add_management_page(
				__( 'Database Backup', 'simple-db-backup' ),
				__( 'DB Backup', 'simple-db-backup' ),
				'manage_options',
				'simple-db-backup',
				array( $this, 'render_admin_page' )
			);
		}

		/**
		 * Fetch all base tables in the current WordPress database.
		 *
		 * @return string[]
		 */
		private function get_database_tables(): array {
			global $wpdb;

			$results = $wpdb->get_results( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'", ARRAY_N );
			if ( empty( $results ) ) {
				return array();
			}

			return array_map(
				static function ( $row ) {
					return (string) $row[0];
				},
				$results
			);
		}

		/**
		 * Render the admin interface.
		 */
		public function render_admin_page(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'simple-db-backup' ) );
			}

			$tables        = $this->get_database_tables();
			$gzip_enabled  = function_exists( 'gzopen' );
			$action_url    = admin_url( 'admin-post.php' );
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Simple Database Backup', 'simple-db-backup' ); ?></h1>
				<p><?php esc_html_e( 'Select the tables you want to export and download a backup directly to your computer.', 'simple-db-backup' ); ?></p>

				<form method="post" action="<?php echo esc_url( $action_url ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<?php wp_nonce_field( self::ACTION, self::NONCE_NAME ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Compression', 'simple-db-backup' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="sdb_gzip" value="1" <?php checked( $gzip_enabled ); ?> <?php disabled( ! $gzip_enabled ); ?> />
									<?php
									if ( $gzip_enabled ) {
										esc_html_e( 'Compress output using Gzip (.sql.gz)', 'simple-db-backup' );
									} else {
										esc_html_e( 'Gzip unavailable (PHP zlib extension is not enabled)', 'simple-db-backup' );
									}
									?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Tables to Export', 'simple-db-backup' ); ?></th>
							<td>
								<p style="margin-bottom: 8px;">
									<button type="button" class="button button-secondary" id="sdb-select-all"><?php esc_html_e( 'Select All', 'simple-db-backup' ); ?></button>
									<button type="button" class="button button-secondary" id="sdb-deselect-all"><?php esc_html_e( 'Deselect All', 'simple-db-backup' ); ?></button>
								</p>
								<fieldset style="max-height: 260px; overflow-y: auto; border: 1px solid #ccd0d4; padding: 10px; background: #fff; max-width: 480px;">
									<?php foreach ( $tables as $table ) : ?>
										<label style="display: block; margin-bottom: 4px;">
											<input type="checkbox" class="sdb-table-checkbox" name="sdb_tables[]" value="<?php echo esc_attr( $table ); ?>" checked="checked" />
											<code><?php echo esc_html( $table ); ?></code>
										</label>
									<?php endforeach; ?>
								</fieldset>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Download Database Backup', 'simple-db-backup' ) ); ?>
				</form>
			</div>

			<script>
				(function () {
					const checkboxes = document.querySelectorAll('.sdb-table-checkbox');
					document.getElementById('sdb-select-all').addEventListener('click', function () {
						checkboxes.forEach(function (cb) { cb.checked = true; });
					});
					document.getElementById('sdb-deselect-all').addEventListener('click', function () {
						checkboxes.forEach(function (cb) { cb.checked = false; });
					});
				})();
			</script>
			<?php
		}

		/**
		 * Handle form submission and stream the SQL dump to the browser.
		 */
		public function handle_export(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Unauthorized request.', 'simple-db-backup' ), 403 );
			}

			check_admin_referer( self::ACTION, self::NONCE_NAME );

			$valid_tables     = $this->get_database_tables();
			$requested_tables = isset( $_POST['sdb_tables'] ) && is_array( $_POST['sdb_tables'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['sdb_tables'] ) )
				: array();

			// Whitelist strictly against actual database tables to prevent SQL injection.
			$tables_to_export = array_values( array_intersect( $valid_tables, $requested_tables ) );

			if ( empty( $tables_to_export ) ) {
				wp_die( esc_html__( 'Please select at least one valid database table to back up.', 'simple-db-backup' ) );
			}

			$use_gzip = ! empty( $_POST['sdb_gzip'] ) && function_exists( 'gzopen' );

			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			// Clear any active output buffers so the download stream stays clean.
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}

			$site_slug = sanitize_title( get_bloginfo( 'name' ) );
			$timestamp = gmdate( 'Y-m-d_H-i-s' );
			$extension = $use_gzip ? 'sql.gz' : 'sql';
			$filename  = sprintf( '%s-db-backup-%s.%s', $site_slug ? $site_slug : 'wordpress', $timestamp, $extension );

			nocache_headers();
			header( 'Content-Description: File Transfer' );
			header( 'Content-Type: ' . ( $use_gzip ? 'application/gzip' : 'application/sql; charset=utf-8' ) );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

			$stream = $use_gzip ? gzopen( 'php://output', 'wb9' ) : fopen( 'php://output', 'wb' );
			if ( ! $stream ) {
				wp_die( esc_html__( 'Failed to open output stream.', 'simple-db-backup' ) );
			}

			$write = static function ( string $data ) use ( $stream, $use_gzip ): void {
				if ( $use_gzip ) {
					gzwrite( $stream, $data );
				} else {
					fwrite( $stream, $data );
				}
			};

			$this->stream_sql_dump( $tables_to_export, $write );

			if ( $use_gzip ) {
				gzclose( $stream );
			} else {
				fclose( $stream );
			}

			exit;
		}

		/**
		 * Generate and stream SQL statements for the selected tables.
		 *
		 * @param string[] $tables List of validated table names.
		 * @param callable $write  Stream writer callback.
		 */
		private function stream_sql_dump( array $tables, callable $write ): void {
			global $wpdb;

			$header  = "-- WordPress Database Backup\n";
			$header .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
			$header .= '-- Database: ' . DB_NAME . "\n\n";
			$header .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
			$header .= "SET time_zone = \"+00:00\";\n";
			$header .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";
			$write( $header );

			foreach ( $tables as $table ) {
				$escaped_table = '`' . str_replace( '`', '``', $table ) . '`';

				// Export table structure.
				$create_row = $wpdb->get_row( "SHOW CREATE TABLE {$escaped_table}", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( empty( $create_row[1] ) ) {
					continue;
				}

				$write( "-- --------------------------------------------------------\n" );
				$write( "-- Table structure for table {$escaped_table}\n" );
				$write( "-- --------------------------------------------------------\n\n" );
				$write( "DROP TABLE IF EXISTS {$escaped_table};\n" );
				$write( $create_row[1] . ";\n\n" );

				// Export table rows in chunks.
				$offset = 0;
				while ( true ) {
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT * FROM {$escaped_table} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							self::CHUNK_SIZE,
							$offset
						),
						ARRAY_A
					);

					if ( empty( $rows ) ) {
						break;
					}

					$columns     = array_keys( $rows[0] );
					$column_list = implode(
						', ',
						array_map(
							static function ( $col ) {
								return '`' . str_replace( '`', '``', (string) $col ) . '`';
							},
							$columns
						)
					);

					$value_sets = array();
					foreach ( $rows as $row ) {
						$values = array();
						foreach ( $row as $value ) {
							if ( null === $value ) {
								$values[] = 'NULL';
							} else {
								$values[] = "'" . $wpdb->_real_escape( (string) $value ) . "'";
							}
						}
						$value_sets[] = '(' . implode( ', ', $values ) . ')';
					}

					$write(
						"INSERT INTO {$escaped_table} ({$column_list}) VALUES\n"
						. implode( ",\n", $value_sets )
						. ";\n\n"
					);

					if ( count( $rows ) < self::CHUNK_SIZE ) {
						break;
					}

					$offset += self::CHUNK_SIZE;
				}
			}

			$write( "SET FOREIGN_KEY_CHECKS = 1;\n" );
		}
	}

	new Simple_DB_Backup_Plugin();
}
