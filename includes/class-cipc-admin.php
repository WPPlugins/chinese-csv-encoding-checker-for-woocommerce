<?php
/**
 * Admin UI: upload a product CSV, see a pre-flight report, download it.
 *
 * Security notes:
 * - Access requires the same capability as product importing
 *   (manage_woocommerce when WooCommerce is active, otherwise
 *   manage_options), because catalogue files are commercially sensitive.
 * - Upload and download are nonce-protected.
 * - The uploaded file is read from PHP's temporary upload location and is
 *   never moved, stored, or sent anywhere; PHP deletes the temp file at
 *   the end of the request.
 * - The report is kept in a short-lived transient (15 minutes) keyed to
 *   the current user so it can be downloaded as CSV, then expires.
 * - No external network calls, no tracking, no product changes.
 *
 * @package Csv_Import_Preflight_Checker_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the admin page and handles upload/download requests.
 */
class CIPC_Admin {

	const MENU_SLUG    = 'csv-import-preflight-checker';
	const MAX_BYTES    = 10485760; // 10 MB.
	const TRANSIENT_TTL = 900;     // 15 minutes.

	/**
	 * Hook everything up.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_cipc_download_report', array( $this, 'download_report' ) );
	}

	/**
	 * Capability required to use the checker.
	 *
	 * @return string
	 */
	private function capability() {
		// Product catalogue data is sensitive; mirror WooCommerce's own
		// import permission when available.
		return class_exists( 'WooCommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	/**
	 * Add the submenu page (under WooCommerce when active, else Tools).
	 *
	 * @return void
	 */
	public function add_menu_page() {
		$title = __( 'Chinese CSV Checker', 'chinese-csv-encoding-checker-for-woocommerce' );
		if ( class_exists( 'WooCommerce' ) ) {
			add_submenu_page( 'woocommerce', $title, $title, $this->capability(), self::MENU_SLUG, array( $this, 'render_page' ) );
		} else {
			add_management_page( $title, $title, $this->capability(), self::MENU_SLUG, array( $this, 'render_page' ) );
		}
	}

	/**
	 * Load the small admin stylesheet on our page only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( false === strpos( $hook, self::MENU_SLUG ) ) {
			return;
		}
		wp_enqueue_style(
			'cipc-admin',
			plugins_url( 'assets/admin.css', CIPC_PLUGIN_FILE ),
			array(),
			CIPC_VERSION
		);
	}

	/**
	 * Render the page, handling an upload submission if present.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( $this->capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to use this tool.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}

		$report = null;
		$error  = '';

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['cipc_action'] ) ) {
			check_admin_referer( 'cipc_check_csv' );
			$result = $this->handle_upload();
			if ( is_wp_error( $result ) ) {
				$error = $result->get_error_message();
			} else {
				$report = $result;
			}
		}

		?>
		<div class="wrap cipc-wrap">
			<h1><?php esc_html_e( 'Chinese CSV Encoding Checker for WooCommerce', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></h1>
			<p>
				<?php esc_html_e( 'Chinese supplier CSV garbling on import? Upload the file to detect Big5/GBK/Shift-JIS encoding, preview the decoded product names, and download a repaired UTF-8 version. It also checks duplicate or missing SKUs, orphan variations, and price/stock mistakes. Nothing is imported or changed in your store, and nothing is sent anywhere.', 'chinese-csv-encoding-checker-for-woocommerce' ); ?>
			</p>

			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<form method="post" enctype="multipart/form-data" class="cipc-form">
				<?php wp_nonce_field( 'cipc_check_csv' ); ?>
				<input type="hidden" name="cipc_action" value="check" />
				<p>
					<label for="cipc_csv_file"><strong><?php esc_html_e( 'Product CSV file (max 10 MB)', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></strong></label><br />
					<input type="file" id="cipc_csv_file" name="cipc_csv_file" accept=".csv,text/csv" required />
				</p>
				<?php submit_button( __( 'Check this file', 'chinese-csv-encoding-checker-for-woocommerce' ) ); ?>
			</form>

			<?php
			if ( null !== $report ) {
				$this->render_report( $report );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Validate the uploaded file and run the checker.
	 *
	 * @return array|WP_Error Report array (with download token) or error.
	 */
	private function handle_upload() {
		if ( ! isset( $_FILES['cipc_csv_file'] ) || ! is_array( $_FILES['cipc_csv_file'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated field by field below.
			return new WP_Error( 'cipc_no_file', __( 'No file was uploaded.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}

		$file = $_FILES['cipc_csv_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated field by field below.

		if ( ! isset( $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return new WP_Error( 'cipc_upload_error', __( 'The upload failed. Please try again with a smaller CSV file.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}
		if ( ! isset( $file['size'] ) || (int) $file['size'] <= 0 || (int) $file['size'] > self::MAX_BYTES ) {
			return new WP_Error( 'cipc_file_size', __( 'File is empty or larger than 10 MB.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}
		if ( ! isset( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'cipc_not_uploaded', __( 'The uploaded file could not be verified.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}

		$name = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
		if ( 'csv' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'cipc_file_type', __( 'Please upload a .csv file.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}

		// Read from PHP's temp upload location; never move or store the file.
		$contents = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp upload, size-checked above.
		if ( false === $contents || '' === $contents ) {
			return new WP_Error( 'cipc_read_error', __( 'The file could not be read.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}

		$validator = new CIPC_Validator();
		$report    = $validator->validate( $contents );
		$report['file_name'] = $name;
		// The repaired file is kept only in the 15-minute report transient
		// so it can be downloaded, and only when small enough to store
		// safely. Larger files: report still works, repair download is off.
		if ( isset( $report['cleaned_csv'] ) && strlen( $report['cleaned_csv'] ) > 2097152 ) {
			unset( $report['cleaned_csv'] );
			$report['cleaned_too_large'] = true;
		}

		// Keep the report briefly so it can be downloaded as CSV.
		$token = wp_generate_password( 20, false );
		set_transient( $this->transient_key( $token ), $report, self::TRANSIENT_TTL );
		$report['token'] = $token;

		return $report;
	}

	/**
	 * Transient key scoped to the current user.
	 *
	 * @param string $token Random report token.
	 * @return string
	 */
	private function transient_key( $token ) {
		return 'cipc_report_' . get_current_user_id() . '_' . md5( $token );
	}

	/**
	 * Render the report summary and issue table.
	 *
	 * @param array $report Validator report.
	 * @return void
	 */
	private function render_report( $report ) {
		$errors   = (int) $report['counts']['error'];
		$warnings = (int) $report['counts']['warning'];
		?>
		<h2>
			<?php
			printf(
				/* translators: %s: uploaded file name. */
				esc_html__( 'Report for %s', 'chinese-csv-encoding-checker-for-woocommerce' ),
				esc_html( $report['file_name'] )
			);
			?>
		</h2>

		<?php if ( 0 === $errors && 0 === $warnings ) : ?>
			<div class="notice notice-success"><p>
				<?php esc_html_e( 'No problems found. This file looks safe to import.', 'chinese-csv-encoding-checker-for-woocommerce' ); ?>
			</p></div>
		<?php elseif ( 0 === $errors ) : ?>
			<div class="notice notice-warning"><p>
				<?php esc_html_e( 'No blocking errors, but please review the warnings before importing.', 'chinese-csv-encoding-checker-for-woocommerce' ); ?>
			</p></div>
		<?php else : ?>
			<div class="notice notice-error"><p>
				<?php esc_html_e( 'Fix the errors below before importing, or the import will fail or create broken products.', 'chinese-csv-encoding-checker-for-woocommerce' ); ?>
			</p></div>
		<?php endif; ?>

		<table class="widefat striped cipc-summary">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Detected encoding', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></th>
					<td>
						<?php echo esc_html( $report['encoding']['name'] ); ?>
						(<?php echo esc_html( $report['encoding']['confidence'] ); ?>)
						<br /><span class="description"><?php echo esc_html( $report['encoding']['note'] ); ?></span>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Product rows checked', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></th>
					<td><?php echo esc_html( number_format_i18n( (int) $report['rows_checked'] ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Errors / warnings', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></th>
					<td>
						<?php
						printf(
							/* translators: 1: error count, 2: warning count. */
							esc_html__( '%1$s errors, %2$s warnings', 'chinese-csv-encoding-checker-for-woocommerce' ),
							esc_html( number_format_i18n( $errors ) ),
							esc_html( number_format_i18n( $warnings ) )
						);
						?>
					</td>
				</tr>
				<?php if ( ! empty( $report['preview_names'] ) ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'First product names (check for garbling)', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></th>
					<td>
						<?php foreach ( $report['preview_names'] as $preview ) : ?>
							<div><?php echo esc_html( $preview ); ?></div>
						<?php endforeach; ?>
					</td>
				</tr>
				<?php endif; ?>
			</tbody>
		</table>

		<?php if ( ! empty( $report['issues'] ) ) : ?>
			<p>
				<a class="button" href="<?php echo esc_url( $this->download_url( $report['token'], 'report' ) ); ?>">
					<?php esc_html_e( 'Download error report (CSV)', 'chinese-csv-encoding-checker-for-woocommerce' ); ?>
				</a>
				<?php if ( ! empty( $report['cleaned_csv'] ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( $this->download_url( $report['token'], 'cleaned' ) ); ?>">
						<?php esc_html_e( 'Download repaired UTF-8 CSV', 'chinese-csv-encoding-checker-for-woocommerce' ); ?>
					</a>
					<span class="description"><?php esc_html_e( 'Encoding repaired only — fix any errors in the report before importing. Download links expire in 15 minutes.', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></span>
				<?php elseif ( ! empty( $report['cleaned_too_large'] ) ) : ?>
					<span class="description"><?php esc_html_e( 'Repaired-file download is unavailable for files over 2 MB; re-save the file as CSV UTF-8 in your spreadsheet app instead.', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></span>
				<?php endif; ?>
			</p>
			<table class="widefat striped cipc-issues">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Severity', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'CSV line', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'SKU', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Problem', 'chinese-csv-encoding-checker-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $report['issues'] as $issue ) : ?>
						<tr class="cipc-severity-<?php echo esc_attr( $issue['severity'] ); ?>">
							<td><?php echo esc_html( ucfirst( $issue['severity'] ) ); ?></td>
							<td><?php echo $issue['row'] > 0 ? esc_html( number_format_i18n( (int) $issue['row'] ) ) : '—'; ?></td>
							<td><?php echo esc_html( $issue['sku'] ); ?></td>
							<td><?php echo esc_html( $issue['message'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * Nonce-protected download URL for a report token.
	 *
	 * @param string $token Report token.
	 * @return string
	 */
	private function download_url( $token, $type = 'report' ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'cipc_download_report',
					'token'  => $token,
					'type'   => $type,
				),
				admin_url( 'admin-post.php' )
			),
			'cipc_download_report'
		);
	}

	/**
	 * Stream the stored report as a CSV download, then delete it.
	 *
	 * @return void
	 */
	public function download_report() {
		if ( ! current_user_can( $this->capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to download this report.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}
		check_admin_referer( 'cipc_download_report' );

		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified above.
		$key   = $this->transient_key( $token );
		$report = get_transient( $key );
		if ( false === $report || ! isset( $report['issues'] ) ) {
			wp_die( esc_html__( 'This report has expired. Please check the file again.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
		}
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'report'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified above.
		if ( 'cleaned' === $type ) {
			if ( empty( $report['cleaned_csv'] ) ) {
				wp_die( esc_html__( 'The repaired file is no longer available. Please check the file again.', 'chinese-csv-encoding-checker-for-woocommerce' ) );
			}
			delete_transient( $key );
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="repaired-utf8.csv"' );
			echo $report['cleaned_csv']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file download, transcoded user file content.
			exit;
		}
		delete_transient( $key );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="csv-preflight-report.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming download.
		// UTF-8 BOM so Excel shows non-English text correctly.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming download.
		fputcsv( $out, array( 'severity', 'csv_line', 'sku', 'code', 'problem' ) );
		foreach ( $report['issues'] as $issue ) {
			fputcsv(
				$out,
				array(
					$issue['severity'],
					$issue['row'],
					$this->csv_safe_cell( $issue['sku'] ),
					$issue['code'],
					$this->csv_safe_cell( $issue['message'] ),
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming download.
		exit;
	}

	/**
	 * Neutralise spreadsheet formula injection in downloaded CSV cells.
	 *
	 * Issue messages embed attacker-controlled CSV content (SKUs, names);
	 * a cell starting with =, +, -, @ or a tab/CR could execute as a
	 * formula when the report is opened in Excel/Sheets.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	private function csv_safe_cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && false !== strpos( "=+@\t\r", $value[0] ) ) {
			return "'" . $value;
		}
		if ( '' !== $value && '-' === $value[0] && ! is_numeric( $value ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
