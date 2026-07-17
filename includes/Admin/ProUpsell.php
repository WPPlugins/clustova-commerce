<?php
/**
 * Pro upsell — adds locked "teaser" tabs that mirror the Pro feature tabs when
 * the Pro plugin is not installed. Clicking a teaser shows a Free-vs-Pro
 * comparison and a call to action to upgrade at clustova.com.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Admin;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class ProUpsell {

	/**
	 * Landing / pricing page where visitors upgrade to Pro.
	 */
	private const UPGRADE_URL = 'https://www.clustova.com/commerce';

	/**
	 * Option that stores the license key (shared with the Pro plugin, which
	 * reads the same key to activate).
	 */
	private const LICENSE_KEY_OPTION = 'clustova_pro_license_key';

	/**
	 * License status string ('valid', 'inactive', 'expired', 'invalid', …).
	 * Shared with the Pro plugin, which overwrites it on activation/revalidation.
	 */
	private const LICENSE_STATUS_OPTION = 'clustova_pro_license_status';

	/**
	 * Unix timestamp of the last verification attempt from the free plugin.
	 */
	private const LICENSE_CHECKED_OPTION = 'clustova_pro_license_checked';

	/**
	 * Live Clustova licensing endpoint (EDD-compatible). The free plugin only
	 * *verifies* a key (check_license) — it never activates; activation is the
	 * Pro plugin's job. The backend resolves the Pro/Agency tier from the key.
	 */
	private const LICENSE_API_URL = 'https://api.clustova.com/api/v1/licensing/edd';

	/**
	 * Product slug sent to the licensing backend.
	 */
	private const LICENSE_ITEM_ID = 'clustova-commerce-pro';

	public function register(): void {
		add_filter( 'clustova/settings_tabs', array( $this, 'add_teaser_tabs' ), 60 );
		add_action( 'admin_init', array( $this, 'handle_license_save' ) );
		add_action( 'admin_menu', array( $this, 'add_revenue_page' ), 20 );
	}

	/**
	 * Register a standalone "AI Revenue" submenu page that shows the Pro teaser.
	 * Skipped when Pro is active — Pro registers the real dashboard at the same
	 * menu slot, so we must not shadow it.
	 */
	public function add_revenue_page(): void {
		if ( $this->pro_is_active() ) {
			return;
		}

		add_submenu_page(
			'clustova-commerce',
			__( 'AI Revenue', 'clustova-commerce' ),
			__( 'AI Revenue', 'clustova-commerce' ),
			'manage_woocommerce',
			'clustova-ai-revenue',
			array( $this, 'render_revenue_page' )
		);
	}

	/**
	 * Render the standalone AI Revenue page: page header + revenue Pro teaser.
	 */
	public function render_revenue_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'clustova-commerce' ) );
		}
		?>
		<div class="wrap clustova-commerce cc-page">
			<div class="cc-page-header">
				<h1 class="cc-page-title">
					<span class="dashicons dashicons-chart-area"></span>
					<?php echo esc_html__( 'AI Revenue', 'clustova-commerce' ); ?>
				</h1>
				<p class="cc-page-subtitle">
					<?php echo esc_html__( 'Track revenue and orders driven by AI shopping agents through your product catalogue feed.', 'clustova-commerce' ); ?>
				</p>
			</div>
			<?php $this->render_teaser( 'revenue' ); ?>
		</div>
		<?php
	}

	/**
	 * Whether the Pro plugin is active.
	 */
	private function pro_is_active(): bool {
		return class_exists( '\\Clustova\\Commerce\\Pro\\ProPlugin' );
	}

	/**
	 * Inject locked teaser tabs when Pro is not active.
	 *
	 * @param array<string, array<string, mixed>> $tabs
	 * @return array<string, array<string, mixed>>
	 */
	public function add_teaser_tabs( array $tabs ): array {
		if ( $this->pro_is_active() ) {
			return $tabs;
		}

		// Active License tab so a customer can enter their key before installing
		// the Pro plugin (Pro reads the same key option to activate).
		$tabs['license'] = array(
			'label'    => __( 'License', 'clustova-commerce' ),
			'icon'     => 'dashicons-admin-network',
			'priority' => 30,
			'render'   => array( $this, 'render_license' ),
		);

		$teasers = array(
			'pro-ads'      => array(
				'label'   => __( 'Ad Platforms', 'clustova-commerce' ),
				'icon'    => 'dashicons-chart-bar',
				'feature' => 'ads',
			),
			'pro-ai'       => array(
				'label'   => __( 'AI Product Enrichment', 'clustova-commerce' ),
				'icon'    => 'dashicons-superhero',
				'feature' => 'ai',
			),
		);

		$priority = 100;
		foreach ( $teasers as $slug => $teaser ) {
			$feature       = $teaser['feature'];
			$tabs[ $slug ] = array(
				'label'    => $teaser['label'],
				'icon'     => $teaser['icon'],
				'priority' => $priority,
				'locked'   => true,
				'render'   => function () use ( $feature ) {
					$this->render_teaser( $feature );
				},
			);
			$priority += 10;
		}

		return $tabs;
	}

	/**
	 * Persist and verify a license key entered on the free License tab.
	 *
	 * The key is checked against the Clustova licensing server (EDD check_license)
	 * so the merchant gets immediate feedback on whether it is valid, expired, or
	 * wrong — without consuming an activation slot (activation is Pro's job). The
	 * key carries over to the Pro plugin, which reads the same option.
	 */
	public function handle_license_save(): void {
		if ( ! isset( $_POST['clustova_free_license_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		check_admin_referer( 'clustova_free_license' );

		$key = isset( $_POST['clustova_license_key'] )
			? sanitize_text_field( wp_unslash( $_POST['clustova_license_key'] ) )
			: '';

		update_option( self::LICENSE_KEY_OPTION, $key );
		update_option( self::LICENSE_CHECKED_OPTION, time() );

		// No key entered: clear status and stop.
		if ( '' === $key ) {
			update_option( self::LICENSE_STATUS_OPTION, 'inactive' );
			add_settings_error(
				'clustova_free_license',
				'cleared',
				__( 'License key cleared.', 'clustova-commerce' ),
				'info'
			);
			return;
		}

		$result = $this->verify_license_key( $key );
		update_option( self::LICENSE_STATUS_OPTION, $result['status'] );

		list( $type, $message ) = $this->license_status_notice( $result );
		add_settings_error( 'clustova_free_license', 'status', $message, $type );
	}

	/**
	 * Verify a license key against the Clustova licensing server.
	 *
	 * @param string $key
	 * @return array{status:string, expires:string, api_ok:bool}
	 */
	private function verify_license_key( string $key ): array {
		$fallback = array(
			'status'  => 'unknown',
			'expires' => '',
			'api_ok'  => false,
		);

		if ( ! function_exists( 'wp_remote_post' ) ) {
			return $fallback;
		}

		$response = wp_remote_post(
			self::LICENSE_API_URL,
			array(
				'timeout'   => 15,
				'sslverify' => true,
				'body'      => array(
					'edd_action' => 'check_license',
					'license'    => $key,
					'item_id'    => self::LICENSE_ITEM_ID,
					'url'        => home_url(),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $fallback;
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $fallback;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['license'] ) ) {
			return $fallback;
		}

		return array(
			'status'  => sanitize_text_field( (string) $data['license'] ),
			'expires' => isset( $data['expires'] ) ? sanitize_text_field( (string) $data['expires'] ) : '',
			'api_ok'  => true,
		);
	}

	/**
	 * Map a verification result to an admin notice type + message.
	 *
	 * @param array{status:string, expires:string, api_ok:bool} $result
	 * @return array{0:string, 1:string} [ type, message ]
	 */
	private function license_status_notice( array $result ): array {
		if ( empty( $result['api_ok'] ) ) {
			return array(
				'warning',
				__( 'Your key was saved, but we could not reach the Clustova licensing server to verify it right now. It will be verified automatically once you install and activate Clustova Commerce Pro.', 'clustova-commerce' ),
			);
		}

		switch ( $result['status'] ) {
			case 'valid':
				return array(
					'success',
					__( 'License key verified — your Clustova Commerce Pro license is valid and active.', 'clustova-commerce' ),
				);

			case 'inactive':
			case 'site_inactive':
				return array(
					'success',
					__( 'License key verified. Install and activate Clustova Commerce Pro to unlock Pro features on this site.', 'clustova-commerce' ),
				);

			case 'expired':
				return array(
					'error',
					__( 'This license key has expired. Renew your subscription to use Pro features and continue receiving updates.', 'clustova-commerce' ),
				);

			case 'disabled':
				return array(
					'error',
					__( 'This license key has been disabled. Please contact Clustova support.', 'clustova-commerce' ),
				);

			case 'item_name_mismatch':
				return array(
					'error',
					__( 'This key belongs to a different product and cannot be used with Clustova Commerce Pro.', 'clustova-commerce' ),
				);

			case 'invalid':
			case 'missing':
			default:
				return array(
					'error',
					__( 'Invalid license key. Please double-check the key from your Clustova account and try again.', 'clustova-commerce' ),
				);
		}
	}

	/**
	 * Render the active free License tab — key entry + guidance.
	 */
	public function render_license(): void {
		$key    = (string) get_option( self::LICENSE_KEY_OPTION, '' );
		$status = (string) get_option( self::LICENSE_STATUS_OPTION, '' );
		$masked = $this->mask_key( $key );
		// Notices added in handle_license_save() are rendered by the page's own
		// settings_errors() call, so we don't repeat it here.
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<h2 class="cc-card-title">
					<span class="dashicons dashicons-admin-network"></span>
					<?php esc_html_e( 'License', 'clustova-commerce' ); ?>
				</h2>
			</div>
			<p><?php esc_html_e( 'Enter your Clustova Commerce Pro license key here. We verify it instantly with the Clustova licensing server. Then install and activate the Clustova Commerce Pro plugin to unlock Pro features — it uses the key you save below.', 'clustova-commerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=clustova-commerce&tab=license' ) ); ?>">
				<?php wp_nonce_field( 'clustova_free_license' ); ?>
				<input type="hidden" name="clustova_free_license_action" value="save">
				<div class="cc-field">
					<input type="text" name="clustova_license_key" value="<?php echo esc_attr( $key ); ?>" class="regular-text" placeholder="CLST-COM-XXXX-XXXX-XXXX-XXXX" autocomplete="off">
					<?php if ( '' !== $masked ) : ?>
						<p class="description">
							<?php esc_html_e( 'Saved key:', 'clustova-commerce' ); ?> <code><?php echo esc_html( $masked ); ?></code>
							<?php
							if ( '' !== $status ) {
								echo ' ';
								$this->render_license_badge( $status );
							}
							?>
						</p>
					<?php endif; ?>
				</div>
				<?php submit_button( __( 'Save & verify license key', 'clustova-commerce' ) ); ?>
			</form>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( self::UPGRADE_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Get Clustova Commerce Pro', 'clustova-commerce' ); ?>
					<span class="dashicons dashicons-external"></span>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Mask a license key for display (first 4 + last 4).
	 */
	private function mask_key( string $key ): string {
		$len = strlen( $key );
		if ( '' === $key ) {
			return '';
		}
		if ( $len <= 8 ) {
			return str_repeat( '*', $len );
		}
		return substr( $key, 0, 4 ) . str_repeat( '*', $len - 8 ) . substr( $key, -4 );
	}

	/**
	 * Echo a coloured status badge for the stored license status.
	 *
	 * @param string $status
	 */
	private function render_license_badge( string $status ): void {
		switch ( $status ) {
			case 'valid':
				$class = 'cc-badge-active';
				$label = __( 'Valid', 'clustova-commerce' );
				break;
			case 'inactive':
			case 'site_inactive':
				$class = 'cc-badge-active';
				$label = __( 'Verified', 'clustova-commerce' );
				break;
			case 'expired':
				$class = 'cc-badge-inactive';
				$label = __( 'Expired', 'clustova-commerce' );
				break;
			case 'disabled':
			case 'item_name_mismatch':
			case 'invalid':
			case 'missing':
				$class = 'cc-badge-inactive';
				$label = __( 'Invalid', 'clustova-commerce' );
				break;
			default:
				$class = 'cc-badge-inactive';
				$label = __( 'Unverified', 'clustova-commerce' );
				break;
		}

		printf(
			'<span class="cc-badge %s">%s</span>',
			esc_attr( $class ),
			esc_html( $label )
		);
	}

	/**
	 * Render a locked feature teaser: headline + Free-vs-Pro table + CTA.
	 *
	 * @param string $feature One of 'ads', 'ai', 'revenue'.
	 */
	private function render_teaser( string $feature ): void {
		$headlines = array(
			'ads'     => array(
				'title' => __( 'Track agent-driven conversions in your ad platforms', 'clustova-commerce' ),
				'body'  => __( 'Send AI-agent purchases to Google Analytics 4, Meta Conversions API, and Google Ads so Smart Bidding can optimise for them — server-side, with credentials encrypted at rest.', 'clustova-commerce' ),
			),
			'ai'      => array(
				'title' => __( 'Auto-enrich products for AI shopping agents', 'clustova-commerce' ),
				'body'  => __( 'Use your own AI provider key (OpenAI, Anthropic, Gemini, OpenRouter) to rewrite thin descriptions and auto-fix GEO issues in the background — no data sent to Clustova.', 'clustova-commerce' ),
			),
			'revenue' => array(
				'title' => __( 'See exactly how much revenue AI agents drive', 'clustova-commerce' ),
				'body'  => __( 'A revenue dashboard that reconciles agent-driven orders and attributes sales to each AI channel, so you can prove the ROI of agentic commerce.', 'clustova-commerce' ),
			),
		);

		$h = $headlines[ $feature ] ?? $headlines['ai'];
		?>
		<div class="cc-card cc-upsell">
			<div class="cc-upsell-hero">
				<span class="cc-upsell-badge"><span class="dashicons dashicons-lock"></span> <?php esc_html_e( 'Pro feature', 'clustova-commerce' ); ?></span>
				<h2 class="cc-upsell-title"><?php echo esc_html( $h['title'] ); ?></h2>
				<p class="cc-upsell-body"><?php echo esc_html( $h['body'] ); ?></p>
				<p>
					<a class="button button-primary button-hero" href="<?php echo esc_url( self::UPGRADE_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Upgrade to Pro', 'clustova-commerce' ); ?>
						<span class="dashicons dashicons-external"></span>
					</a>
				</p>
			</div>

			<h3 class="cc-upsell-compare-title"><?php esc_html_e( 'Free vs Pro', 'clustova-commerce' ); ?></h3>
			<table class="cc-compare-table widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Feature', 'clustova-commerce' ); ?></th>
						<th class="cc-col-plan"><?php esc_html_e( 'Free', 'clustova-commerce' ); ?></th>
						<th class="cc-col-plan cc-col-pro"><?php esc_html_e( 'Pro', 'clustova-commerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $this->comparison_rows() as $row ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $row['label'] ); ?></strong></td>
							<td class="cc-col-plan"><?php $this->render_cell( $row['free'] ); ?></td>
							<td class="cc-col-plan cc-col-pro"><?php $this->render_cell( $row['pro'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<div class="cc-upsell-pricing">
				<div class="cc-price-card">
					<h4><?php esc_html_e( 'Pro', 'clustova-commerce' ); ?></h4>
					<p class="cc-price"><?php echo esc_html__( '$129', 'clustova-commerce' ); ?><span>/<?php esc_html_e( 'year', 'clustova-commerce' ); ?></span></p>
					<p class="cc-price-meta"><?php esc_html_e( '1 site', 'clustova-commerce' ); ?></p>
				</div>
				<div class="cc-price-card">
					<h4><?php esc_html_e( 'Agency', 'clustova-commerce' ); ?></h4>
					<p class="cc-price"><?php echo esc_html__( '$480', 'clustova-commerce' ); ?><span>/<?php esc_html_e( 'year', 'clustova-commerce' ); ?></span></p>
					<p class="cc-price-meta"><?php esc_html_e( 'Up to 25 sites', 'clustova-commerce' ); ?></p>
				</div>
				<a class="button button-primary" href="<?php echo esc_url( self::UPGRADE_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Compare plans & upgrade', 'clustova-commerce' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a comparison cell: true = check, false = dash, string = text.
	 *
	 * @param bool|string $value
	 */
	private function render_cell( $value ): void {
		if ( true === $value ) {
			echo '<span class="cc-yes dashicons dashicons-yes-alt"></span>';
		} elseif ( false === $value ) {
			echo '<span class="cc-no">&mdash;</span>';
		} else {
			echo esc_html( (string) $value );
		}
	}

	/**
	 * Free-vs-Pro feature matrix.
	 *
	 * @return array<int, array{label:string, free:bool|string, pro:bool|string}>
	 */
	private function comparison_rows(): array {
		return array(
			array( 'label' => __( 'ACP product feed', 'clustova-commerce' ), 'free' => true, 'pro' => true ),
			array( 'label' => __( 'llms.txt + AI-readable schema', 'clustova-commerce' ), 'free' => true, 'pro' => true ),
			array( 'label' => __( 'GEO health scoring', 'clustova-commerce' ), 'free' => __( 'Rule-based', 'clustova-commerce' ), 'pro' => __( '+ AI auto-fix', 'clustova-commerce' ) ),
			array( 'label' => __( 'AI agent channel detection', 'clustova-commerce' ), 'free' => true, 'pro' => true ),
			array( 'label' => __( 'UCP feed + MCP discovery', 'clustova-commerce' ), 'free' => false, 'pro' => true ),
			array( 'label' => __( 'Ad-platform conversion tracking (GA4, Meta CAPI, Google Ads)', 'clustova-commerce' ), 'free' => false, 'pro' => true ),
			array( 'label' => __( 'AI product enrichment (bring your own key)', 'clustova-commerce' ), 'free' => false, 'pro' => true ),
			array( 'label' => __( 'AI-channel revenue dashboard & reconciliation', 'clustova-commerce' ), 'free' => false, 'pro' => true ),
			array( 'label' => __( 'Agent hardening + AEO auth', 'clustova-commerce' ), 'free' => false, 'pro' => true ),
			array( 'label' => __( 'Inventory sync', 'clustova-commerce' ), 'free' => false, 'pro' => true ),
			array( 'label' => __( 'Priority support', 'clustova-commerce' ), 'free' => false, 'pro' => true ),
		);
	}
}
