<?php
/**
 * Plugin Name: WP Backup
 * Description: Export selected or all WordPress database tables as an SQL or Gzipped SQL file.
 * Version: 1.3.0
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

		private const VERSION                  = '1.2.0';
		private const ACTION                   = 'sdb_export_database';
		private const NONCE_NAME               = 'sdb_backup_nonce';
		private const RESTORE_ACTION           = 'sdb_restore_database';
		private const RESTORE_NONCE            = 'sdb_restore_nonce';
		private const RESTORE_TRANSIENT_PREFIX = 'sdb_restore_notice_';
		private const CHUNK_SIZE               = 500;
		private const MAX_INSERT_BYTES         = 524288; // 512 KiB per INSERT statement.

		/** @var string */
		private $page_hook = '';

		public function __construct() {
			add_action( 'admin_menu', array( $this, 'register_menu' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
			add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_export' ) );
			add_action( 'admin_post_' . self::RESTORE_ACTION, array( $this, 'handle_restore' ) );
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
			$this->page_hook = (string) add_management_page(
				__( 'Database Backup', 'wp-backup' ),
				__( 'DB Backup', 'wp-backup' ),
				$this->get_required_capability(),
				'simple-db-backup',
				array( $this, 'render_admin_page' )
			);
		}

		/**
		 * Enqueue admin stylesheet only on the plugin's Tools page.
		 */
		public function enqueue_assets( string $hook_suffix ): void {
			if ( '' === $this->page_hook || $hook_suffix !== $this->page_hook ) {
				return;
			}

			wp_enqueue_style(
				'wp-backup-admin',
				plugins_url( 'assets/admin.css', __FILE__ ),
				array(),
				self::VERSION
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
			$gunzip_ready = function_exists( 'gzopen' );
			$action_url   = admin_url( 'admin-post.php' );
			$notice_key   = self::RESTORE_TRANSIENT_PREFIX . get_current_user_id();
			$notice       = get_transient( $notice_key );
			if ( is_array( $notice ) ) {
				delete_transient( $notice_key );
			} else {
				$notice = null;
			}
			?>
			<div class="wrap sdb-wrap">
				<div class="sdb-header">
					<h1><?php esc_html_e( 'WP Backup', 'wp-backup' ); ?></h1>
					<p class="sdb-subtitle"><?php esc_html_e( 'Export selected or all WordPress database tables, or restore a previously exported SQL backup.', 'wp-backup' ); ?></p>
				</div>

				<?php if ( null !== $notice && ! empty( $notice['message'] ) ) : ?>
					<div class="notice <?php echo 'success' === ( $notice['type'] ?? '' ) ? 'notice-success' : 'notice-error'; ?> is-dismissible">
						<p><?php echo esc_html( (string) $notice['message'] ); ?></p>
					</div>
				<?php elseif ( isset( $_GET['sdb_restored'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-success is-dismissible">
						<p>
							<?php
							printf(
								/* translators: %d: number of SQL statements executed */
								esc_html__( 'Database restored successfully (%d statements executed).', 'wp-backup' ),
								absint( $_GET['sdb_restored'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
							);
							?>
						</p>
					</div>
				<?php endif; ?>

				<?php if ( ! is_ssl() ) : ?>
					<div class="notice notice-warning">
						<p><?php esc_html_e( 'Warning: You are not connected over HTTPS. Database backups contain sensitive data and should only be downloaded or uploaded over an encrypted connection.', 'wp-backup' ); ?></p>
					</div>
				<?php endif; ?>

				<div class="sdb-grid">
					<section class="sdb-card">
						<div class="sdb-card-header">
							<h2><?php esc_html_e( 'Export Backup', 'wp-backup' ); ?></h2>
							<p><?php esc_html_e( 'Download a streamed SQL dump of your selected tables.', 'wp-backup' ); ?></p>
						</div>
						<div class="sdb-card-body">
							<form method="post" action="<?php echo esc_url( $action_url ); ?>">
								<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
								<?php wp_nonce_field( self::ACTION, self::NONCE_NAME ); ?>

								<div class="sdb-field">
									<span class="sdb-field-label"><?php esc_html_e( 'Compression', 'wp-backup' ); ?></span>
									<label class="sdb-checkbox-card">
										<input type="checkbox" name="sdb_gzip" value="1" <?php checked( $gzip_enabled ); ?> <?php disabled( ! $gzip_enabled ); ?> />
										<span>
											<?php
											if ( $gzip_enabled ) {
												esc_html_e( 'Compress output using Gzip (.sql.gz)', 'wp-backup' );
											} else {
												esc_html_e( 'Gzip unavailable (PHP zlib extension is not enabled)', 'wp-backup' );
											}
											?>
										</span>
									</label>
								</div>

								<div class="sdb-field">
									<span class="sdb-field-label"><?php esc_html_e( 'Tables to Export', 'wp-backup' ); ?></span>
									<div class="sdb-table-toolbar">
										<div class="sdb-toolbar-actions">
											<button type="button" class="button button-secondary" id="sdb-select-all"><?php esc_html_e( 'Select All', 'wp-backup' ); ?></button>
											<button type="button" class="button button-secondary" id="sdb-deselect-all"><?php esc_html_e( 'Deselect All', 'wp-backup' ); ?></button>
										</div>
										<span class="sdb-table-count" id="sdb-table-count"></span>
									</div>
									<fieldset class="sdb-table-list">
										<?php if ( empty( $tables ) ) : ?>
											<p class="sdb-empty-tables"><?php esc_html_e( 'No matching database tables found.', 'wp-backup' ); ?></p>
										<?php else : ?>
											<?php foreach ( $tables as $table ) : ?>
												<label class="sdb-table-item">
													<input type="checkbox" class="sdb-table-checkbox" name="sdb_tables[]" value="<?php echo esc_attr( $table ); ?>" checked="checked" />
													<code><?php echo esc_html( $table ); ?></code>
												</label>
											<?php endforeach; ?>
										<?php endif; ?>
									</fieldset>
								</div>

								<div class="sdb-actions">
									<?php submit_button( __( 'Download Database Backup', 'wp-backup' ), 'primary', 'submit', false ); ?>
								</div>
							</form>
						</div>
					</section>

					<section class="sdb-card">
						<div class="sdb-card-header">
							<h2><?php esc_html_e( 'Restore Backup', 'wp-backup' ); ?></h2>
							<p><?php esc_html_e( 'Upload an .sql or .sql.gz file to replace matching tables.', 'wp-backup' ); ?></p>
						</div>
						<div class="sdb-card-body">
							<form method="post" action="<?php echo esc_url( $action_url ); ?>" enctype="multipart/form-data" id="sdb-restore-form">
								<input type="hidden" name="action" value="<?php echo esc_attr( self::RESTORE_ACTION ); ?>" />
								<?php wp_nonce_field( self::RESTORE_ACTION, self::RESTORE_NONCE ); ?>

								<div class="sdb-field">
									<label class="sdb-field-label" for="sdb-backup-file"><?php esc_html_e( 'Backup File', 'wp-backup' ); ?></label>
									<div class="sdb-upload-box">
										<input type="file" id="sdb-backup-file" name="sdb_backup_file" accept="<?php echo esc_attr( $gunzip_ready ? '.sql,.gz,.sql.gz' : '.sql' ); ?>" required="required" />
										<p class="description">
											<?php
											printf(
												/* translators: %1$s: accepted extensions, %2$s: formatted maximum upload size */
												esc_html__( 'Accepted formats: %1$s. Maximum upload size: %2$s.', 'wp-backup' ),
												$gunzip_ready ? '.sql, .sql.gz' : '.sql',
												esc_html( size_format( wp_max_upload_size() ) )
											);
											?>
										</p>
									</div>
								</div>

								<div class="sdb-danger-box">
									<label>
										<input type="checkbox" name="sdb_confirm_restore" value="1" required="required" />
										<span><?php esc_html_e( 'I understand this will drop and overwrite matching database tables and cannot be undone.', 'wp-backup' ); ?></span>
									</label>
								</div>

								<div class="sdb-actions">
									<?php submit_button( __( 'Restore Database Backup', 'wp-backup' ), 'secondary sdb-button-danger', 'sdb_restore_submit', false ); ?>
								</div>
							</form>
						</div>
					</section>
				</div>
			</div>

			<script>
				(function () {
					const checkboxes = document.querySelectorAll('.sdb-table-checkbox');
					const countEl = document.getElementById('sdb-table-count');
					const updateCount = function () {
						if (!countEl) {
							return;
						}
						let selected = 0;
						checkboxes.forEach(function (cb) {
							if (cb.checked) {
								selected++;
							}
						});
						countEl.textContent = selected + ' / ' + checkboxes.length + ' <?php echo esc_js( __( 'selected', 'wp-backup' ) ); ?>';
					};

					updateCount();
					checkboxes.forEach(function (cb) {
						cb.addEventListener('change', updateCount);
					});
					document.getElementById('sdb-select-all').addEventListener('click', function () {
						checkboxes.forEach(function (cb) { cb.checked = true; });
						updateCount();
					});
					document.getElementById('sdb-deselect-all').addEventListener('click', function () {
						checkboxes.forEach(function (cb) { cb.checked = false; });
						updateCount();
					});
					document.getElementById('sdb-restore-form').addEventListener('submit', function (event) {
						if (!window.confirm('<?php echo esc_js( __( 'Are you sure you want to restore this backup? Matching database tables will be overwritten.', 'wp-backup' ) ); ?>')) {
							event.preventDefault();
						}
					});
				})();
			</script>
			<?php
		}

		/**
		 * Verify POST method, capability, and nonce for admin-post handlers.
		 */
		private function verify_post_request( string $action, string $nonce_name ): void {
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

			check_admin_referer( $action, $nonce_name );
		}

		/**
		 * Handle form submission and stream the SQL dump to the browser.
		 */
		public function handle_export(): void {
			global $wpdb;

			$this->verify_post_request( self::ACTION, self::NONCE_NAME );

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
		 * Redirect back to the plugin admin page with a restore status notice.
		 */
		private function redirect_with_restore_notice( string $type, string $message, ?int $executed_count = null ): void {
			set_transient(
				self::RESTORE_TRANSIENT_PREFIX . get_current_user_id(),
				array(
					'type'    => $type,
					'message' => $message,
				),
				60
			);

			$redirect_url = admin_url( 'tools.php?page=simple-db-backup' );
			if ( 'success' === $type && null !== $executed_count ) {
				$redirect_url = add_query_arg( 'sdb_restored', $executed_count, $redirect_url );
			}

			wp_safe_redirect( $redirect_url );
			exit;
		}

		/**
		 * Handle backup upload and restore database tables from .sql or .sql.gz.
		 */
		public function handle_restore(): void {
			$this->verify_post_request( self::RESTORE_ACTION, self::RESTORE_NONCE );

			if ( empty( $_POST['sdb_confirm_restore'] ) ) {
				$this->redirect_with_restore_notice(
					'error',
					__( 'Please check the confirmation box before restoring the database.', 'wp-backup' )
				);
			}

			if ( ! isset( $_FILES['sdb_backup_file'] ) || ! is_array( $_FILES['sdb_backup_file'] ) ) {
				$this->redirect_with_restore_notice(
					'error',
					__( 'No backup file was uploaded.', 'wp-backup' )
				);
			}

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$file       = $_FILES['sdb_backup_file'];
			$error_code = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
			if ( UPLOAD_ERR_OK !== $error_code ) {
				$upload_errors = array(
					UPLOAD_ERR_INI_SIZE   => __( 'The uploaded file exceeds the server upload_max_filesize limit.', 'wp-backup' ),
					UPLOAD_ERR_FORM_SIZE  => __( 'The uploaded file exceeds the form MAX_FILE_SIZE limit.', 'wp-backup' ),
					UPLOAD_ERR_PARTIAL    => __( 'The uploaded file was only partially uploaded.', 'wp-backup' ),
					UPLOAD_ERR_NO_FILE    => __( 'Please select a backup file to upload.', 'wp-backup' ),
					UPLOAD_ERR_NO_TMP_DIR => __( 'Missing a temporary folder on the server.', 'wp-backup' ),
					UPLOAD_ERR_CANT_WRITE => __( 'Failed to write uploaded file to disk.', 'wp-backup' ),
					UPLOAD_ERR_EXTENSION  => __( 'A PHP extension stopped the file upload.', 'wp-backup' ),
				);
				$message = $upload_errors[ $error_code ] ?? __( 'File upload failed.', 'wp-backup' );
				$this->redirect_with_restore_notice( 'error', $message );
			}

			$tmp_path      = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
			$original_name = isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : '';

			if ( '' === $tmp_path || ! is_uploaded_file( $tmp_path ) || 0 === (int) filesize( $tmp_path ) ) {
				$this->redirect_with_restore_notice(
					'error',
					__( 'The uploaded backup file is invalid or empty.', 'wp-backup' )
				);
			}

			$lower_name = strtolower( $original_name );
			if ( '.sql.gz' === substr( $lower_name, -7 ) ) {
				$is_gzip = true;
			} elseif ( '.sql' === substr( $lower_name, -4 ) ) {
				$is_gzip = false;
			} else {
				$this->redirect_with_restore_notice(
					'error',
					__( 'Unsupported file type. Please upload an .sql or .sql.gz file.', 'wp-backup' )
				);
				return;
			}

			$probe = fopen( $tmp_path, 'rb' );
			$magic = false !== $probe ? fread( $probe, 2 ) : '';
			if ( false !== $probe ) {
				fclose( $probe );
			}
			$has_gzip_magic = ( "\x1f\x8b" === $magic );

			if ( $is_gzip && ! $has_gzip_magic ) {
				$this->redirect_with_restore_notice(
					'error',
					__( 'The uploaded .sql.gz file is not a valid Gzip archive.', 'wp-backup' )
				);
			}
			if ( ! $is_gzip && $has_gzip_magic ) {
				$this->redirect_with_restore_notice(
					'error',
					__( 'The uploaded .sql file appears to be Gzip-compressed. Rename it to .sql.gz and try again.', 'wp-backup' )
				);
			}
			if ( $is_gzip && ! function_exists( 'gzopen' ) ) {
				$this->redirect_with_restore_notice(
					'error',
					__( 'Gzip restore is unavailable because the PHP zlib extension is not enabled.', 'wp-backup' )
				);
			}

			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			$handle = $is_gzip ? gzopen( $tmp_path, 'rb' ) : fopen( $tmp_path, 'rb' );
			if ( false === $handle ) {
				$this->redirect_with_restore_notice(
					'error',
					__( 'Failed to open the uploaded backup file.', 'wp-backup' )
				);
			}

			$result = $this->restore_sql_stream( $handle, $is_gzip );

			if ( $is_gzip ) {
				gzclose( $handle );
			} else {
				fclose( $handle );
			}

			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}

			if ( $result['ok'] ) {
				$this->redirect_with_restore_notice(
					'success',
					sprintf(
						/* translators: %d: number of SQL statements executed */
						__( 'Database restored successfully (%d SQL statements executed).', 'wp-backup' ),
						$result['count']
					),
					$result['count']
				);
			}

			$this->redirect_with_restore_notice( 'error', $result['error'] );
		}

		/**
		 * Read a complete line from a plain or gzipped stream.
		 *
		 * @param resource $handle  Open file or gz pointer.
		 * @param bool     $is_gzip Whether the stream is gzip-compressed.
		 */
		private function read_sql_line( $handle, bool $is_gzip ): ?string {
			$line = '';
			while ( true ) {
				$chunk = $is_gzip ? gzgets( $handle, 65536 ) : fgets( $handle, 65536 );
				if ( false === $chunk ) {
					return '' === $line ? null : $line;
				}
				$line .= $chunk;
				if ( "\n" === substr( $chunk, -1 ) ) {
					return $line;
				}
			}
		}

		/**
		 * Validate that a parsed SQL statement is safe to execute during restore
		 * and targets only tables belonging to this WordPress prefix.
		 *
		 * @return string|null Error message if disallowed, null if allowed.
		 */
		private function validate_restore_statement( string $sql ): ?string {
			global $wpdb;

			$check_sql = trim( $sql );
			// Unwrap MySQL conditional comments (e.g., /*!40101 SET NAMES utf8mb4 */).
			if ( preg_match( '/^\/\*!\d*\s*(.*?)\s*\*\/$/s', $check_sql, $matches ) ) {
				$check_sql = trim( $matches[1] );
			}

			if ( '' === $check_sql ) {
				return null;
			}

			if ( preg_match( '/^SET\b/i', $check_sql ) ) {
				if ( preg_match( '/^SET\s+(?:GLOBAL|PERSIST|PERSIST_ONLY|PASSWORD|@@GLOBAL\.|@@PERSIST\.)\b/i', $check_sql ) ) {
					return __( 'Disallowed SET statement in backup file.', 'wp-backup' );
				}
				return null;
			}

			if ( preg_match( '/^UNLOCK\s+TABLES\s*$/i', $check_sql ) ) {
				return null;
			}

			$table_patterns = array(
				'/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?/i',
				'/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?/i',
				'/^INSERT\s+(?:IGNORE\s+)?INTO\s+/i',
				'/^REPLACE\s+(?:INTO\s+)?/i',
				'/^TRUNCATE\s+(?:TABLE\s+)?/i',
				'/^LOCK\s+TABLES\s+/i',
			);

			$matched_rest = null;
			foreach ( $table_patterns as $pattern ) {
				if ( preg_match( $pattern, $check_sql, $m, PREG_OFFSET_CAPTURE ) ) {
					$matched_rest = substr( $check_sql, strlen( $m[0][0] ) );
					break;
				}
			}

			if ( null === $matched_rest ) {
				return __( 'Unsupported or disallowed SQL statement in backup file.', 'wp-backup' );
			}

			// Extract single-part table identifier (disallow db.table cross-database qualifiers).
			if ( preg_match( '/^`((?:[^`]|``)+)`(.*)$/s', $matched_rest, $id_match ) ) {
				$table_name = str_replace( '``', '`', $id_match[1] );
				$after      = ltrim( $id_match[2] );
			} elseif ( preg_match( '/^([a-zA-Z0-9_$]+)(.*)$/s', $matched_rest, $id_match ) ) {
				$table_name = $id_match[1];
				$after      = ltrim( $id_match[2] );
			} else {
				return __( 'Could not parse target table name in SQL statement.', 'wp-backup' );
			}

			if ( isset( $after[0] ) && '.' === $after[0] ) {
				return __( 'Cross-database table qualifiers are not allowed during restore.', 'wp-backup' );
			}

			$prefix = is_multisite() ? (string) $wpdb->base_prefix : (string) $wpdb->prefix;
			if ( '' !== $prefix && 0 !== strpos( $table_name, $prefix ) ) {
				return sprintf(
					/* translators: 1: table name, 2: expected WordPress table prefix */
					__( 'Refused to modify table "%1$s" because it does not match the WordPress table prefix "%2$s".', 'wp-backup' ),
					$table_name,
					$prefix
				);
			}

			return null;
		}

		/**
		 * Stream, parse, validate, and execute SQL statements from an uploaded backup.
		 *
		 * @param resource $handle  Open file or gz pointer.
		 * @param bool     $is_gzip Whether the stream is gzip-compressed.
		 * @return array{ok: bool, count: int, error: string}
		 */
		private function restore_sql_stream( $handle, bool $is_gzip ): array {
			global $wpdb;

			$was_showing = $wpdb->hide_errors();
			$executed    = 0;
			$statement   = '';
			$state       = 'normal';
			$escaped     = false;
			$first_line  = true;

			$execute_statement = function ( string $sql ) use ( $wpdb, &$executed ): ?string {
				$trimmed = trim( $sql );
				if ( '' === $trimmed ) {
					return null;
				}

				$validation_error = $this->validate_restore_statement( $trimmed );
				if ( null !== $validation_error ) {
					return $validation_error;
				}

				$wpdb->last_error = '';
				$result           = $wpdb->query( $trimmed ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$last_error       = $wpdb->last_error;
				$wpdb->flush();

				if ( false === $result || '' !== $last_error ) {
					return sprintf(
						/* translators: 1: statement index, 2: database error */
						__( 'SQL error at statement #%1$d: %2$s', 'wp-backup' ),
						$executed + 1,
						'' !== $last_error ? $last_error : __( 'Query failed.', 'wp-backup' )
					);
				}

				$executed++;
				return null;
			};

			try {
				while ( null !== ( $line = $this->read_sql_line( $handle, $is_gzip ) ) ) {
					if ( $first_line ) {
						$first_line = false;
						if ( "\xEF\xBB\xBF" === substr( $line, 0, 3 ) ) {
							$line = substr( $line, 3 );
						}
					}

					$len = strlen( $line );
					$pos = 0;

					while ( $pos < $len ) {
						if ( 'normal' === $state ) {
							if ( '' === $statement ) {
								$ws = strspn( $line, " \t\r\n", $pos );
								$pos += $ws;
								if ( $pos >= $len ) {
									break;
								}
							}

							$span = strcspn( $line, "'\"`-#/;", $pos );
							if ( $span > 0 ) {
								$statement .= substr( $line, $pos, $span );
								$pos       += $span;
							}
							if ( $pos >= $len ) {
								break;
							}

							$ch = $line[ $pos ];
							if ( "'" === $ch ) {
								$statement .= "'";
								$state      = 'single_quote';
								$escaped    = false;
								$pos++;
							} elseif ( '"' === $ch ) {
								$statement .= '"';
								$state      = 'double_quote';
								$escaped    = false;
								$pos++;
							} elseif ( '`' === $ch ) {
								$statement .= '`';
								$state      = 'backtick';
								$pos++;
							} elseif ( '#' === $ch ) {
								if ( '' !== $statement ) {
									$statement .= "\n";
								}
								break;
							} elseif ( '-' === $ch ) {
								if ( $pos + 1 < $len && '-' === $line[ $pos + 1 ] && ( $pos + 2 >= $len || false !== strpos( " \t\r\n", $line[ $pos + 2 ] ) ) ) {
									if ( '' !== $statement ) {
										$statement .= "\n";
									}
									break;
								}
								$statement .= '-';
								$pos++;
							} elseif ( '/' === $ch ) {
								if ( $pos + 1 < $len && '*' === $line[ $pos + 1 ] ) {
									if ( $pos + 2 < $len && '!' === $line[ $pos + 2 ] ) {
										$statement .= '/*!';
										$state      = 'conditional_comment';
										$pos       += 3;
									} else {
										if ( '' !== $statement ) {
											$statement .= ' ';
										}
										$state = 'block_comment';
										$pos  += 2;
									}
								} else {
									$statement .= '/';
									$pos++;
								}
							} elseif ( ';' === $ch ) {
								$err       = $execute_statement( $statement );
								$statement = '';
								$pos++;
								if ( null !== $err ) {
									return array(
										'ok'    => false,
										'count' => $executed,
										'error' => $err,
									);
								}
							}
						} elseif ( 'single_quote' === $state || 'double_quote' === $state ) {
							$quote = ( 'single_quote' === $state ) ? "'" : '"';
							if ( $escaped ) {
								$statement .= $line[ $pos ];
								$escaped    = false;
								$pos++;
								continue;
							}

							$span = strcspn( $line, $quote . '\\', $pos );
							if ( $span > 0 ) {
								$statement .= substr( $line, $pos, $span );
								$pos       += $span;
							}
							if ( $pos >= $len ) {
								break;
							}

							if ( '\\' === $line[ $pos ] ) {
								$statement .= '\\';
								$escaped    = true;
								$pos++;
							} else {
								$statement .= $quote;
								$state      = 'normal';
								$pos++;
							}
						} elseif ( 'backtick' === $state ) {
							$span = strcspn( $line, '`', $pos );
							if ( $span > 0 ) {
								$statement .= substr( $line, $pos, $span );
								$pos       += $span;
							}
							if ( $pos >= $len ) {
								break;
							}

							$statement .= '`';
							$state      = 'normal';
							$pos++;
						} elseif ( 'block_comment' === $state ) {
							$end = strpos( $line, '*/', $pos );
							if ( false === $end ) {
								break;
							}
							$state = 'normal';
							$pos   = $end + 2;
						} elseif ( 'conditional_comment' === $state ) {
							$end = strpos( $line, '*/', $pos );
							if ( false === $end ) {
								$statement .= substr( $line, $pos );
								break;
							}
							$statement .= substr( $line, $pos, ( $end + 2 ) - $pos );
							$state      = 'normal';
							$pos        = $end + 2;
						}
					}
				}

				if ( 'normal' !== $state ) {
					return array(
						'ok'    => false,
						'count' => $executed,
						'error' => __( 'Unexpected end of SQL file (unterminated string or comment).', 'wp-backup' ),
					);
				}

				if ( '' !== trim( $statement ) ) {
					$err = $execute_statement( $statement );
					if ( null !== $err ) {
						return array(
							'ok'    => false,
							'count' => $executed,
							'error' => $err,
						);
					}
				}

				if ( 0 === $executed ) {
					return array(
						'ok'    => false,
						'count' => 0,
						'error' => __( 'The uploaded file did not contain any SQL statements.', 'wp-backup' ),
					);
				}

				return array(
					'ok'    => true,
					'count' => $executed,
					'error' => '',
				);
			} finally {
				$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
				$wpdb->show_errors( $was_showing );
			}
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
