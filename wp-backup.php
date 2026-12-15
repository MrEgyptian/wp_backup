<?php
/**
 * Plugin Name: WP Backup
 * Description: Export selected or all WordPress database tables as an SQL or Gzipped SQL file.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: MrEgyptian
 * Author URI: https://t.me/mrahmed
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'Simple_DB_Backup_Plugin' ) ) {

	class Simple_DB_Backup_Plugin {

		private const ACTION           = 'sdb_export_database';
		private const NONCE_NAME       = 'sdb_backup_nonce';
		private const CHUNK_SIZE       = 500;
		private const MAX_INSERT_BYTES = 524288; // 512 KiB per INSERT statement.

		public function __construct() {
			add_action( 'admin_menu', array( $this, 'register_menu' ) );
			add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_export' ) );
		}

		/**
		 * Check whether streaming Gzip compression is available.
		 */
		private function is_gzip_supported(): bool {
			return function_exists( 'deflate_init' )
				&& function_exists( 'deflate_add' )
				&& defined( 'ZLIB_ENCODING_GZIP' )
				&& defined( 'ZLIB_NO_FLUSH' )
				&& defined( 'ZLIB_FINISH' );
		}

		/**
		 * Escape a MySQL identifier (table or column name) with backticks.
		 */
		private function escape_identifier( string $identifier ): string {
			return '`' . str_replace( '`', '``', $identifier ) . '`';
		}

		/**
		 * Required capability for viewing or exporting database backups.
		 * On Multisite, only Network Super Admins can dump shared/network tables.
		 */
		private function get_required_capability(): string {
			return is_multisite() ? 'manage_network' : 'manage_options';
		}

		/**
		 * Register submenu page under Tools.
		 */
		public function register_menu(): void {
			add_management_page(
				__( 'Database Backup', 'wp-backup' ),
				__( 'DB Backup', 'wp-backup' ),
				$this->get_required_capability(),
				'simple-db-backup',
				array( $this, 'render_admin_page' )
			);
		}

		/**
		 * Fetch base tables belonging to this WordPress installation.
		 *
		 * @return string[]
		 */
		private function get_database_tables(): array {
			global $wpdb;

			$results = $wpdb->get_results( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'", ARRAY_N );
			if ( empty( $results ) ) {
				return array();
			}

			$prefix = is_multisite() ? (string) $wpdb->base_prefix : (string) $wpdb->prefix;
			$tables = array();

			foreach ( $results as $row ) {
				$table = (string) $row[0];
				if ( '' !== $prefix && 0 !== strpos( $table, $prefix ) ) {
					continue;
				}
				$tables[] = $table;
			}

			return $tables;
		}

		/**
		 * Render the admin interface.
		 */
		public function render_admin_page(): void {
			if ( ! current_user_can( $this->get_required_capability() ) ) {
				wp_die(
					esc_html__( 'You do not have sufficient permissions to access this page.', 'wp-backup' ),
					'',
					array( 'response' => 403 )
				);
			}

			$tables       = $this->get_database_tables();
			$gzip_enabled = $this->is_gzip_supported();
			$action_url   = admin_url( 'admin-post.php' );
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'WP Backup', 'wp-backup' ); ?></h1>
				<p><?php esc_html_e( 'Select the tables you want to export and download a backup directly to your computer.', 'wp-backup' ); ?></p>

				<?php if ( ! is_ssl() ) : ?>
					<div class="notice notice-warning">
						<p><?php esc_html_e( 'Warning: You are not connected over HTTPS. Database backups contain sensitive data and should only be downloaded over an encrypted connection.', 'wp-backup' ); ?></p>
					</div>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( $action_url ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<?php wp_nonce_field( self::ACTION, self::NONCE_NAME ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Compression', 'wp-backup' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="sdb_gzip" value="1" <?php checked( $gzip_enabled ); ?> <?php disabled( ! $gzip_enabled ); ?> />
									<?php
									if ( $gzip_enabled ) {
										esc_html_e( 'Compress output using Gzip (.sql.gz)', 'wp-backup' );
									} else {
										esc_html_e( 'Gzip unavailable (PHP zlib extension is not enabled)', 'wp-backup' );
									}
									?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Tables to Export', 'wp-backup' ); ?></th>
							<td>
								<p style="margin-bottom: 8px;">
									<button type="button" class="button button-secondary" id="sdb-select-all"><?php esc_html_e( 'Select All', 'wp-backup' ); ?></button>
									<button type="button" class="button button-secondary" id="sdb-deselect-all"><?php esc_html_e( 'Deselect All', 'wp-backup' ); ?></button>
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

					<?php submit_button( __( 'Download Database Backup', 'wp-backup' ) ); ?>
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
			global $wpdb;

			if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
				wp_die(
					esc_html__( 'Method not allowed.', 'wp-backup' ),
					'',
					array( 'response' => 405 )
				);
			}

			if ( ! current_user_can( $this->get_required_capability() ) ) {
				wp_die(
					esc_html__( 'Unauthorized request.', 'wp-backup' ),
					'',
					array( 'response' => 403 )
				);
			}

			check_admin_referer( self::ACTION, self::NONCE_NAME );

			$valid_tables = $this->get_database_tables();
			$raw_tables   = isset( $_POST['sdb_tables'] ) && is_array( $_POST['sdb_tables'] )
				? wp_unslash( $_POST['sdb_tables'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				: array();
			$requested_tables = array_filter( $raw_tables, 'is_string' );

			// Whitelist strictly against actual database tables to prevent SQL injection.
			$tables_to_export = array_values( array_intersect( $valid_tables, $requested_tables ) );

			if ( empty( $tables_to_export ) ) {
				wp_die( esc_html__( 'Please select at least one valid database table to back up.', 'wp-backup' ) );
			}

			$use_gzip = ! empty( $_POST['sdb_gzip'] ) && $this->is_gzip_supported();

			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			// Disable transparent zlib compression so raw .sql.gz output is not double-compressed.
			if ( function_exists( 'ini_set' ) ) {
				@ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky
			}

			// Clear any removable output buffers so the download stream stays clean.
			while ( ob_get_level() > 0 && @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				// Deliberately empty; ob_end_clean() removes one buffer per iteration.
			}

			if ( headers_sent() ) {
				wp_die( esc_html__( 'Cannot start download because output has already been sent.', 'wp-backup' ) );
			}

			$stream = fopen( 'php://output', 'wb' );
			if ( false === $stream ) {
				wp_die( esc_html__( 'Failed to open output stream.', 'wp-backup' ) );
			}

			$deflate_ctx = null;
			if ( $use_gzip ) {
				$deflate_ctx = deflate_init( ZLIB_ENCODING_GZIP, array( 'level' => 9 ) );
				if ( false === $deflate_ctx ) {
					fclose( $stream );
					wp_die( esc_html__( 'Failed to initialize Gzip compression.', 'wp-backup' ) );
				}
			}

			$site_slug = sanitize_file_name( sanitize_title( get_bloginfo( 'name' ) ) );
			$timestamp = gmdate( 'Y-m-d_H-i-s' );
			$extension = $use_gzip ? 'sql.gz' : 'sql';
			$filename  = sprintf( '%s-db-backup-%s.%s', $site_slug ? $site_slug : 'wordpress', $timestamp, $extension );

			nocache_headers();
			header( 'Content-Description: File Transfer' );
			header( 'Content-Type: ' . ( $use_gzip ? 'application/gzip' : 'application/sql; charset=utf-8' ) );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

			// Prevent wpdb from printing SQL error HTML directly into the download stream.
			$wpdb->hide_errors();

			$write = static function ( string $data ) use ( $stream, $use_gzip, $deflate_ctx ): void {
				if ( '' === $data ) {
					return;
				}
				if ( $use_gzip ) {
					$compressed = deflate_add( $deflate_ctx, $data, ZLIB_NO_FLUSH );
					if ( false !== $compressed && '' !== $compressed ) {
						fwrite( $stream, $compressed );
					}
				} else {
					fwrite( $stream, $data );
				}
			};

			$this->stream_sql_dump( $tables_to_export, $write );

			if ( $use_gzip ) {
				$tail = deflate_add( $deflate_ctx, '', ZLIB_FINISH );
				if ( false !== $tail && '' !== $tail ) {
					fwrite( $stream, $tail );
				}
			}

			fclose( $stream );
			exit;
		}

		/**
		 * Inspect table columns and primary/unique index for deterministic ordering
		 * and safe value serialization.
		 *
		 * @return array{
		 *     columns: array<string, string>,
		 *     order_by_sql: string
		 * }|null Null if metadata could not be queried.
		 */
		private function get_table_metadata( string $escaped_table ): ?array {
			global $wpdb;

			$wpdb->last_error = '';
			$columns_info     = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$escaped_table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( '' !== $wpdb->last_error || ! is_array( $columns_info ) ) {
				return null;
			}

			$export_columns = array();
			$non_null_cols  = array();
			foreach ( $columns_info as $col ) {
				$field = (string) ( $col['Field'] ?? '' );
				if ( '' === $field ) {
					continue;
				}
				if ( 'NO' === ( $col['Null'] ?? '' ) ) {
					$non_null_cols[ $field ] = true;
				}
				// Generated columns cannot be supplied in INSERT statements.
				if ( false !== stripos( (string) ( $col['Extra'] ?? '' ), 'GENERATED' ) ) {
					continue;
				}
				$export_columns[ $field ] = (string) ( $col['Type'] ?? '' );
			}

			$wpdb->last_error = '';
			$index_rows       = $wpdb->get_results( "SHOW INDEX FROM {$escaped_table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( '' !== $wpdb->last_error ) {
				return null;
			}

			$indexes = array();
			if ( is_array( $index_rows ) ) {
				foreach ( $index_rows as $idx ) {
					$key_name   = (string) ( $idx['Key_name'] ?? '' );
					$col_name   = (string) ( $idx['Column_name'] ?? '' );
					$seq        = (int) ( $idx['Seq_in_index'] ?? 0 );
					$non_unique = (int) ( $idx['Non_unique'] ?? 1 );
					if ( '' === $key_name || '' === $col_name ) {
						continue;
					}
					if ( ! isset( $indexes[ $key_name ] ) ) {
						$indexes[ $key_name ] = array(
							'non_unique' => $non_unique,
							'cols'       => array(),
						);
					}
					$indexes[ $key_name ]['cols'][ $seq ] = $col_name;
				}
			}

			$order_cols = array();
			if ( isset( $indexes['PRIMARY'] ) ) {
				ksort( $indexes['PRIMARY']['cols'] );
				$order_cols = array_values( $indexes['PRIMARY']['cols'] );
			} else {
				foreach ( $indexes as $idx ) {
					if ( 0 !== $idx['non_unique'] || empty( $idx['cols'] ) ) {
						continue;
					}
					ksort( $idx['cols'] );
					$all_not_null = true;
					foreach ( $idx['cols'] as $col_name ) {
						if ( ! isset( $non_null_cols[ $col_name ] ) ) {
							$all_not_null = false;
							break;
						}
					}
					if ( $all_not_null ) {
						$order_cols = array_values( $idx['cols'] );
						break;
					}
				}
			}

			$order_by_sql = '';
			if ( ! empty( $order_cols ) ) {
				$escaped_order = array_map(
					function ( string $col ): string {
						return $this->escape_identifier( $col ) . ' ASC';
					},
					$order_cols
				);
				$order_by_sql = ' ORDER BY ' . implode( ', ', $escaped_order );
			}

			return array(
				'columns'      => $export_columns,
				'order_by_sql' => $order_by_sql,
			);
		}

		/**
		 * Format a single column value as a SQL literal.
		 *
		 * @param mixed  $value       Column value from wpdb.
		 * @param string $column_type MySQL column type definition.
		 */
		private function format_sql_value( $value, string $column_type ): string {
			global $wpdb;

			if ( null === $value ) {
				return 'NULL';
			}

			$str = (string) $value;

			if ( preg_match( '/^bit(?:\(\d+\))?$/i', $column_type ) ) {
				return '' === $str ? '0x00' : '0x' . bin2hex( $str );
			}

			if ( preg_match( '/^(?:tinyblob|blob|mediumblob|longblob|binary|varbinary)\b/i', $column_type ) ) {
				return '' === $str ? "''" : '0x' . bin2hex( $str );
			}

			return "'" . $wpdb->_real_escape( $str ) . "'";
		}

		/**
		 * Generate and stream SQL statements for the selected tables.
		 *
		 * @param string[] $tables List of validated table names.
		 * @param callable $write  Stream writer callback.
		 */
		private function stream_sql_dump( array $tables, callable $write ): void {
			global $wpdb;

			$client_charset = $wpdb->get_var( 'SELECT @@character_set_client' );
			$raw_charset    = ! empty( $client_charset ) ? (string) $client_charset : (string) $wpdb->charset;
			$charset        = '' !== $raw_charset && preg_match( '/^[a-z0-9_]+$/i', $raw_charset )
				? $raw_charset
				: 'utf8mb4';

			$safe_db_name = str_replace( array( "\r", "\n" ), ' ', (string) DB_NAME );

			$header  = "-- WP Backup Database Dump\n";
			$header .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
			$header .= '-- Database: ' . $safe_db_name . "\n\n";
			$header .= "SET NAMES {$charset};\n";
			$header .= "SET time_zone = \"+00:00\";\n";
			$header .= "SET @OLD_FOREIGN_KEY_CHECKS = @@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS = 0;\n";
			$header .= "SET @OLD_SQL_MODE = @@SQL_MODE, SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n\n";
			$write( $header );

			foreach ( $tables as $table ) {
				$escaped_table = $this->escape_identifier( $table );

				// Export table structure.
				$wpdb->last_error = '';
				$create_row       = $wpdb->get_row( "SHOW CREATE TABLE {$escaped_table}", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( '' !== $wpdb->last_error || empty( $create_row[1] ) ) {
					$error_msg = str_replace( array( "\r", "\n" ), ' ', $wpdb->last_error );
					$write( "-- ERROR: Failed to inspect table {$escaped_table}: {$error_msg}\n" );
					return;
				}

				$metadata = $this->get_table_metadata( $escaped_table );
				if ( null === $metadata ) {
					$error_msg = str_replace( array( "\r", "\n" ), ' ', $wpdb->last_error );
					$write( "-- ERROR: Failed to inspect columns for table {$escaped_table}: {$error_msg}\n" );
					return;
				}

				$write( "-- --------------------------------------------------------\n" );
				$write( "-- Table structure for table {$escaped_table}\n" );
				$write( "-- --------------------------------------------------------\n\n" );
				$write( "DROP TABLE IF EXISTS {$escaped_table};\n" );
				$write( $create_row[1] . ";\n\n" );

				$export_columns = $metadata['columns'];
				if ( empty( $export_columns ) ) {
					continue;
				}

				$column_names       = array_keys( $export_columns );
				$escaped_col_list   = array_map( array( $this, 'escape_identifier' ), $column_names );
				$column_list_sql    = implode( ', ', $escaped_col_list );
				$insert_prefix      = "INSERT INTO {$escaped_table} ({$column_list_sql}) VALUES\n";
				$insert_prefix_len  = strlen( $insert_prefix );
				$order_by_sql       = $metadata['order_by_sql'];

				// Export table rows in chunks, splitting INSERT statements to stay under max_allowed_packet.
				$offset = 0;
				while ( true ) {
					$select_sql = sprintf(
						'SELECT %s FROM %s%s LIMIT %d OFFSET %d',
						$column_list_sql,
						$escaped_table,
						$order_by_sql,
						self::CHUNK_SIZE,
						$offset
					);

					$wpdb->last_error = '';
					$rows             = $wpdb->get_results( $select_sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
						$error_msg = str_replace( array( "\r", "\n" ), ' ', $wpdb->last_error );
						$write( "\n-- ERROR: Failed to export rows from {$escaped_table}: {$error_msg}\n" );
						return;
					}

					if ( empty( $rows ) ) {
						break;
					}

					$value_sets  = array();
					$batch_bytes = $insert_prefix_len;

					foreach ( $rows as $row ) {
						$values = array();
						foreach ( $export_columns as $col_name => $col_type ) {
							$values[] = $this->format_sql_value( $row[ $col_name ] ?? null, $col_type );
						}
						$tuple     = '(' . implode( ', ', $values ) . ')';
						$tuple_len = strlen( $tuple ) + 2; // Account for ",\n".

						if ( ! empty( $value_sets ) && ( $batch_bytes + $tuple_len ) > self::MAX_INSERT_BYTES ) {
							$write( $insert_prefix . implode( ",\n", $value_sets ) . ";\n\n" );
							$value_sets  = array();
							$batch_bytes = $insert_prefix_len;
						}

						$value_sets[] = $tuple;
						$batch_bytes += $tuple_len;
					}

					if ( ! empty( $value_sets ) ) {
						$write( $insert_prefix . implode( ",\n", $value_sets ) . ";\n\n" );
					}

					if ( count( $rows ) < self::CHUNK_SIZE ) {
						break;
					}

					$offset += self::CHUNK_SIZE;
				}
			}

			$footer  = "SET SQL_MODE = @OLD_SQL_MODE;\n";
			$footer .= "SET FOREIGN_KEY_CHECKS = @OLD_FOREIGN_KEY_CHECKS;\n";
			$write( $footer );
		}
	}

	new Simple_DB_Backup_Plugin();
}
