<?php
/**
 * ACP Ingestion Export — generates a gzipped .jsonl product feed
 * ready for upload to OpenAI's ACP ingestion endpoint.
 *
 * The live ACP spec ingests a PUSHED gzip .jsonl file (one JSON object
 * per line).  This exporter writes that file to the WordPress uploads
 * directory and regenerates it daily via Action Scheduler.
 *
 * // SPEC: the actual upload to OpenAI's ingestion endpoint requires
 *    an OpenAI-provided endpoint + credentials (partner onboarding) —
 *    out of scope.  Merchants download the .jsonl.gz and submit per
 *    OpenAI's instructions.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\Adapters\AcpAdapter;

final class AcpExporter {

	private ProtocolManager $protocol_manager;

	public function __construct( ProtocolManager $protocol_manager ) {
		$this->protocol_manager = $protocol_manager;
	}

	/**
	 * Register hooks and schedule the recurring export.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( 'clustova/acp_export', array( $this, 'generate' ) );
		add_action( 'admin_post_clustova_acp_export', array( $this, 'handle_manual_export' ) );
	}

	/**
	 * Generate the .jsonl and .jsonl.gz export files.
	 *
	 * Reuses ProtocolManager → AcpAdapter for normalisation — no duplicate
	 * product conversion logic.
	 *
	 * // SPEC: the file is publicly reachable under uploads.  Use the
	 *    `clustova/acp_export_dir` filter to relocate the export directory.
	 *
	 * @return array<string, mixed>
	 */
	public function generate(): array {
		$catalog = $this->fetch_catalog();

		$feed = $this->protocol_manager->generate_feed( 'acp', $catalog );

		if ( isset( $feed['error'] ) ) {
			return array(
				'status'  => 'error',
				'message' => $feed['error'] ?? __( 'Feed generation failed.', 'clustova-commerce' ),
			);
		}

		$products = $feed['products'] ?? array();

		$export_dir = $this->export_dir();

		// Use WP_Filesystem for all writes (WordPress.org guideline). The gzip
		// variant is built in memory with gzencode() and written as bytes, since
		// WP_Filesystem has no streaming gzip API.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			return array(
				'status'  => 'error',
				'message' => __( 'Could not initialize the filesystem.', 'clustova-commerce' ),
			);
		}

		if ( ! $wp_filesystem->is_dir( $export_dir ) ) {
			wp_mkdir_p( $export_dir );
			$wp_filesystem->put_contents( $export_dir . '/index.html', '<!-- Silence is golden. -->', FS_CHMOD_FILE );
		}

		$jsonl_path = $export_dir . '/acp-feed.jsonl';
		$gz_path    = $jsonl_path . '.gz';

		$jsonl_url = $this->export_url() . '/acp-feed.jsonl';
		$gz_url    = $jsonl_url . '.gz';

		$lines = '';
		foreach ( $products as $product ) {
			$lines .= wp_json_encode( $product ) . "\n";
		}

		if ( false === $wp_filesystem->put_contents( $jsonl_path, $lines, FS_CHMOD_FILE ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'Could not write the .jsonl file.', 'clustova-commerce' ),
			);
		}

		if ( false === $wp_filesystem->put_contents( $gz_path, gzencode( $lines, 9 ), FS_CHMOD_FILE ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'Could not write the .gz file.', 'clustova-commerce' ),
			);
		}

		$meta = array(
			'count'        => count( $products ),
			'generated_at' => gmdate( 'c' ),
			'jsonl_path'   => $jsonl_path,
			'gz_path'      => $gz_path,
			'jsonl_url'    => $jsonl_url,
			'gz_url'       => $gz_url,
		);
		update_option( 'clustova_acp_export_meta', $meta );

		return array_merge(
			array( 'status' => 'success' ),
			$meta
		);
	}

	/**
	 * Schedule daily recurring export via Action Scheduler (not WP-Cron).
	 *
	 * Guarded with function_exists so the file parses if AS is not yet loaded.
	 * Scheduled on `init`.  The live ACP spec accepts daily updates.
	 */
	public function schedule(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		$hook  = 'clustova/acp_export';
		$group = 'clustova-commerce';

		if ( false === as_next_scheduled_action( $hook, array(), $group ) ) {
			as_schedule_recurring_action(
				strtotime( 'tomorrow 02:00' ),
				DAY_IN_SECONDS,
				$hook,
				array(),
				$group
			);
		}
	}

	/**
	 * Handle the admin-post "Generate now" request.
	 *
	 * Requires manage_woocommerce capability + nonce verification.
	 * Redirects back to the settings page with a status parameter.
	 */
	public function handle_manual_export(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'clustova-commerce' ) );
		}

		check_admin_referer( 'clustova_acp_export' );

		$result = $this->generate();

		$status = ( 'success' === $result['status'] ) ? '1' : '0';
		$count  = $result['count'] ?? 0;

		wp_safe_redirect(
			add_query_arg(
				array(
					'clustova_acp_export'        => $status,
					'clustova_acp_export_count'  => absint( $count ),
					'clustova_acp_export_msg'    => 'success' === $result['status']
						? ''
						: rawurlencode( $result['message'] ?? __( 'Export failed.', 'clustova-commerce' ) ),
				),
				wp_get_referer()
			)
		);
		exit;
	}

	/**
	 * Render the ACP Ingestion Export admin section.
	 *
	 * Called from Menu::render_page() after the settings form.
	 */
	public function render_admin_section(): void {
		$meta = get_option( 'clustova_acp_export_meta', array() );

		$generated_at = $meta['generated_at'] ?? '';
		$count        = absint( $meta['count'] ?? 0 );
		$jsonl_url    = $meta['jsonl_url'] ?? '';
		$gz_url       = $meta['gz_url'] ?? '';

		?>

		<?php
		// Read-only admin notice after a redirect from the nonce-checked export
		// action; these GET params only drive the message text (escaped/absint'd
		// on output), so no nonce is verified here.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['clustova_acp_export'] ) ) {
			if ( '1' === $_GET['clustova_acp_export'] ) {
				$notice_count = absint( wp_unslash( $_GET['clustova_acp_export_count'] ?? 0 ) );
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %d: number of products exported */
							__( 'ACP export generated successfully with %d products.', 'clustova-commerce' ),
							$notice_count
						)
					)
				);
			} else {
				$notice_msg = isset( $_GET['clustova_acp_export_msg'] )
					? sanitize_text_field( wp_unslash( $_GET['clustova_acp_export_msg'] ) )
					: __( 'Export failed.', 'clustova-commerce' );
				printf(
					'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
					esc_html( $notice_msg )
				);
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>

		<p><?php echo esc_html__( 'Generates a gzipped .jsonl product catalogue ready for the ACP ingestion endpoint. One JSON object per line with the standard ACP field names.', 'clustova-commerce' ); ?></p>

		<?php if ( '' !== $generated_at ) : ?>
			<table class="widefat">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Field', 'clustova-commerce' ); ?></th>
						<th><?php echo esc_html__( 'Value', 'clustova-commerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td><?php echo esc_html__( 'Last generated', 'clustova-commerce' ); ?></td>
						<td>
							<?php
							$dt = \DateTime::createFromFormat( \DateTime::ATOM, $generated_at );
							echo esc_html(
								$dt
									? $dt->format( 'Y-m-d H:i:s T' )
									: $generated_at
							);
							?>
						</td>
					</tr>
					<tr>
						<td><?php echo esc_html__( 'Product count', 'clustova-commerce' ); ?></td>
						<td><strong><?php echo absint( $count ); ?></strong></td>
					</tr>
					<?php if ( '' !== $jsonl_url ) : ?>
					<tr>
						<td><?php echo esc_html__( 'Download (.jsonl)', 'clustova-commerce' ); ?></td>
						<td><a href="<?php echo esc_url( $jsonl_url ); ?>" class="button" download><?php echo esc_html__( 'Download JSONL', 'clustova-commerce' ); ?></a></td>
					</tr>
					<?php endif; ?>
					<?php if ( '' !== $gz_url ) : ?>
					<tr>
						<td><?php echo esc_html__( 'Download (.jsonl.gz)', 'clustova-commerce' ); ?></td>
						<td><a href="<?php echo esc_url( $gz_url ); ?>" class="button" download><?php echo esc_html__( 'Download Gzipped', 'clustova-commerce' ); ?></a></td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="cc-text-muted"><?php echo esc_html__( 'No export has been generated yet. Use the button below to create the first export, or wait for the scheduled daily generation.', 'clustova-commerce' ); ?></p>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em;">
			<input type="hidden" name="action" value="clustova_acp_export">
			<?php wp_nonce_field( 'clustova_acp_export' ); ?>
			<?php submit_button( __( 'Generate now', 'clustova-commerce' ), 'secondary' ); ?>
		</form>
		<?php
	}

	/**
	 * @return CatalogModel[]
	 */
	private function fetch_catalog(): array {
		$catalog = array();

		$query = new \WC_Product_Query(
			array(
				'limit'   => -1,
				'status'  => 'publish',
				'type'    => array( 'simple', 'variable' ),
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		$products = $query->get_products();

		foreach ( $products as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$catalog[] = CatalogModel::from_wc_product( $product );
		}

		return $catalog;
	}

	/**
	 * Get the export directory path.
	 *
	 * // SPEC: the file is publicly reachable under uploads.  Use the
	 *    `clustova/acp_export_dir` filter to relocate the directory
	 *    (e.g. to a non-public path requiring authenticated downloads).
	 *
	 * @return string
	 */
	private function export_dir(): string {
		$upload_dir = wp_upload_dir();

		/**
		 * Filter the ACP export directory.
		 *
		 * @param string $dir  The directory path for JSONL/JSONL.GZ files.
		 * @return string
		 */
		return apply_filters( 'clustova/acp_export_dir', $upload_dir['basedir'] . '/clustova-commerce' );
	}

	/**
	 * Get the export directory URL (corresponds to export_dir()).
	 *
	 * @return string
	 */
	private function export_url(): string {
		$upload_dir = wp_upload_dir();
		return $upload_dir['baseurl'] . '/clustova-commerce';
	}
}
