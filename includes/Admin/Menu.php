<?php
/**
 * Admin menu registration with tabbed settings page.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Admin;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\AcpExporter;

final class Menu {

	private ?AcpExporter $acp_exporter = null;

	private Settings $settings;

	public function __construct( ?AcpExporter $acp_exporter = null, ?Settings $settings = null ) {
		$this->acp_exporter = $acp_exporter;
		$this->settings     = $settings ?? new Settings();
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
	}

	public function add_menu(): void {
		add_menu_page(
			__( 'Clustova Commerce', 'clustova-commerce' ),
			__( 'Clustova Commerce', 'clustova-commerce' ),
			'manage_woocommerce',
			'clustova-commerce',
			array( $this, 'render_page' ),
			'dashicons-store',
			56
		);

		add_submenu_page(
			'clustova-commerce',
			__( 'Settings', 'clustova-commerce' ),
			__( 'Settings', 'clustova-commerce' ),
			'manage_woocommerce',
			'clustova-commerce'
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'clustova-commerce' ) );
		}

		$free_tabs = array(
			'general'   => array(
				'label'    => __( 'Settings', 'clustova-commerce' ),
				'icon'     => 'dashicons-admin-settings',
				'priority' => 10,
				'render'   => array( $this, 'render_general_tab' ),
			),
			'discovery' => array(
				'label'    => __( 'Discovery Endpoints', 'clustova-commerce' ),
				'icon'     => 'dashicons-search',
				'priority' => 20,
				'render'   => array( $this, 'render_discovery_tab' ),
			),
			'acp'       => array(
				'label'    => __( 'ACP Ingestion Export', 'clustova-commerce' ),
				'icon'     => 'dashicons-download',
				'priority' => 50,
				'render'   => array( $this, 'render_acp_tab' ),
			),
		);

		/**
		 * Filter the settings page tabs.
		 *
		 * @param array $tabs Tab definitions keyed by slug, each with label, icon, priority, render.
		 * @return array
		 */
		$tabs = apply_filters( 'clustova/settings_tabs', $free_tabs );

		uasort( $tabs, function ( array $a, array $b ): int {
			return ( $a['priority'] ?? 10 ) <=> ( $b['priority'] ?? 10 );
		} );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $active || ! isset( $tabs[ $active ] ) ) {
			$first  = array_key_first( $tabs );
			$active = $first ?: 'general';
		}

		?>
		<div class="wrap clustova-commerce cc-page">
			<div class="cc-page-header">
				<h1 class="cc-page-title">
					<span class="dashicons dashicons-store"></span>
					<?php echo esc_html__( 'Clustova Commerce', 'clustova-commerce' ); ?>
				</h1>
				<p class="cc-page-subtitle">
					<?php echo esc_html__( 'Configure feeds, endpoints, and discovery settings for AI shopping agents.', 'clustova-commerce' ); ?>
				</p>
			</div>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $slug => $tab ) : ?>
					<a class="nav-tab <?php echo $slug === $active ? 'nav-tab-active' : ''; ?><?php echo empty( $tab['locked'] ) ? '' : ' cc-nav-tab-pro'; ?>"
						href="<?php echo esc_url( admin_url( 'admin.php?page=clustova-commerce&tab=' . $slug ) ); ?>">
						<span class="dashicons <?php echo esc_attr( $tab['icon'] ?? 'dashicons-admin-generic' ); ?>"></span>
						<?php echo esc_html( $tab['label'] ); ?>
						<?php if ( ! empty( $tab['locked'] ) ) : ?>
							<span class="cc-pro-badge"><span class="dashicons dashicons-lock"></span> <?php esc_html_e( 'Pro', 'clustova-commerce' ); ?></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			settings_errors();

			if ( isset( $tabs[ $active ]['render'] ) && is_callable( $tabs[ $active ]['render'] ) ) {
				call_user_func( $tabs[ $active ]['render'] );
			}
			?>
		</div>
		<?php
	}

	public function render_general_tab(): void {
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<h2 class="cc-card-title">
					<span class="dashicons dashicons-admin-settings"></span>
					<?php echo esc_html__( 'Settings', 'clustova-commerce' ); ?>
				</h2>
			</div>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'clustova_commerce_general' );
				do_settings_sections( 'clustova-commerce-general' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	public function render_discovery_tab(): void {
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<h2 class="cc-card-title">
					<span class="dashicons dashicons-search"></span>
					<?php echo esc_html__( 'Discovery Endpoints', 'clustova-commerce' ); ?>
				</h2>
			</div>
			<?php $this->settings->render_discovery_endpoints(); ?>
		</div>
		<?php
	}

	public function render_acp_tab(): void {
		if ( ! $this->acp_exporter ) {
			return;
		}
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<div>
					<h2 class="cc-card-title">
						<span class="dashicons dashicons-download"></span>
						<?php echo esc_html__( 'ACP Ingestion Export', 'clustova-commerce' ); ?>
					</h2>
					<p class="cc-card-desc">
						<?php echo esc_html__( 'Generate and download a gzipped JSONL product catalogue for ACP ingestion.', 'clustova-commerce' ); ?>
					</p>
				</div>
			</div>
			<?php $this->acp_exporter->render_admin_section(); ?>
		</div>
		<?php
	}
}
