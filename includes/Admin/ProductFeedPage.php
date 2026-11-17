<?php
/**
 * "ChatGPT Product Feed" settings tab: private feed URL for ChatGPT Business
 * Hub, generation status, rows that need attention, preview, and settings.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Admin;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\ProductFeed\FeedGenerator;
use Clustova\Commerce\Discovery\ProductFeed\FeedReport;
use Clustova\Commerce\Discovery\ProductFeed\FeedSerializer;
use Clustova\Commerce\Discovery\ProductFeed\FeedSettings;
use Clustova\Commerce\Rest\ProductFeedEndpoint;

final class ProductFeedPage {

	public const TAB          = 'chatgpt-feed';
	private const OPTION_GROUP = 'clustova_chatgpt_feed';
	private const NOTICE_ARG   = 'clustova_feed_notice';

	private FeedGenerator $generator;

	private ProductFeedEndpoint $endpoint;

	public function __construct( FeedGenerator $generator, ProductFeedEndpoint $endpoint ) {
		$this->generator = $generator;
		$this->endpoint  = $endpoint;
	}

	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		// options.php requires manage_options by default; the tab itself is for shop managers too.
		add_filter( 'option_page_capability_' . self::OPTION_GROUP, array( $this, 'settings_capability' ) );
		add_action( 'admin_post_clustova_chatgpt_feed_generate', array( $this, 'handle_generate' ) );
		add_action( 'admin_post_clustova_chatgpt_feed_rotate', array( $this, 'handle_rotate' ) );
	}

	public function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			FeedSettings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( FeedSettings::class, 'sanitize' ),
				'default'           => FeedSettings::defaults(),
			)
		);
	}

	public function settings_capability(): string {
		return 'manage_woocommerce';
	}

	public static function page_url( array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => 'clustova-commerce',
					'tab'  => self::TAB,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	// ── Actions ─────────────────────────────────────────────────────────

	public function handle_generate(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'clustova-commerce' ) );
		}
		check_admin_referer( 'clustova_chatgpt_feed_generate' );

		$run_id = $this->generator->start_run( true );
		if ( '' === $run_id ) {
			$notice = FeedSettings::is_enabled() ? 'failed' : 'disabled';
		} else {
			$result = $this->generator->run_synchronously( $run_id, 15.0 );
			$notice = 'done' === $result ? 'generated' : ( 'error' === $result ? 'failed' : 'queued' );
		}

		wp_safe_redirect( self::page_url( array( self::NOTICE_ARG => $notice ) ) );
		exit;
	}

	public function handle_rotate(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'clustova-commerce' ) );
		}
		check_admin_referer( 'clustova_chatgpt_feed_rotate' );

		$this->generator->rotate_token();

		wp_safe_redirect( self::page_url( array( self::NOTICE_ARG => 'rotated' ) ) );
		exit;
	}

	// ── Render ──────────────────────────────────────────────────────────

	public function render(): void {
		$settings  = FeedSettings::get();
		$state     = $this->generator->get_state();
		$published = $this->generator->get_published();

		$this->render_notices( $settings );
		$this->render_status_card( $settings, $state, $published );
		$this->render_connect_card();

		if ( ! empty( $published['run_id'] ) ) {
			$this->render_issues_card( FeedReport::from_array( (array) ( $published['report'] ?? array() ) ) );
			$this->render_preview_card( $published );
		}

		$this->render_settings_card( $settings );
		$this->render_private_url_card();
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function render_notices( array $settings ): void {
		// Read-only notice key set by our own nonce-checked redirects.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ) : '';

		$messages = array(
			'generated' => array( 'success', __( 'The ChatGPT product feed was regenerated.', 'clustova-commerce' ) ),
			'queued'    => array( 'info', __( 'Feed generation started and is continuing in the background. Refresh this page in a minute to see the result.', 'clustova-commerce' ) ),
			'failed'    => array( 'error', __( 'The feed could not be generated. Check that the uploads directory is writable.', 'clustova-commerce' ) ),
			'disabled'  => array( 'warning', __( 'The ChatGPT product feed is turned off. Turn it on in the settings below first.', 'clustova-commerce' ) ),
			'rotated'   => array( 'warning', __( 'A new private feed URL was created. Update the URL in ChatGPT Business Hub — the old URL no longer works.', 'clustova-commerce' ) ),
		);
		if ( isset( $messages[ $notice ] ) ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $messages[ $notice ][0] ),
				esc_html( $messages[ $notice ][1] )
			);
		}

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Action Scheduler is not available, so the feed cannot refresh automatically. Make sure WooCommerce is active and up to date.', 'clustova-commerce' )
			);
		}

		// Business Hub rejects every row whose target_countries do not match the
		// countries configured for the feed; the most common cause is a feed
		// that does not target the store's own country.
		$base    = FeedSettings::base_country();
		$targets = FeedSettings::effective_target_countries( $settings );
		if ( ! empty( $settings['enabled'] ) && '' !== $base && ! in_array( $base, $targets, true ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: comma-separated target country codes, 2: store country name, 3: store country code. */
						__( 'This feed targets %1$s, but your store is in %2$s (%3$s). ChatGPT Business Hub rejects every row whose countries differ from the countries you chose for the feed there, so set “Target countries” below to exactly those countries.', 'clustova-commerce' ),
						implode( ', ', $targets ),
						$this->country_name( $base ),
						$base
					)
				)
			);
		}
	}

	/**
	 * Country picker options: "Name (CODE)" for every WooCommerce country, plus
	 * any saved code WooCommerce does not list, so a saved value is never lost.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, string>
	 */
	private function country_options( array $settings ): array {
		$options = array();
		foreach ( FeedSettings::country_names() as $code => $label ) {
			$options[ (string) $code ] = html_entity_decode( (string) $label, ENT_QUOTES, 'UTF-8' ) . ' (' . $code . ')';
		}
		$saved = array_merge( (array) $settings['target_countries'], array( (string) $settings['store_country'] ) );
		foreach ( $saved as $code ) {
			$code = (string) $code;
			if ( '' !== $code && ! isset( $options[ $code ] ) ) {
				$options[ $code ] = $code;
			}
		}
		return $options;
	}

	private function country_name( string $code ): string {
		$names = FeedSettings::country_names();
		return isset( $names[ $code ] ) ? html_entity_decode( (string) $names[ $code ], ENT_QUOTES, 'UTF-8' ) : $code;
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $state
	 * @param array<string, mixed> $published
	 */
	private function render_status_card( array $settings, array $state, array $published ): void {
		$enabled  = ! empty( $settings['enabled'] );
		$has_feed = ! empty( $published['run_id'] );
		$running  = 'running' === $state['status'] && ! $this->generator->is_stale( $state );
		$report   = FeedReport::from_array( (array) ( $published['report'] ?? array() ) );

		if ( ! $enabled ) {
			$badge = array( 'muted', __( 'Turned off', 'clustova-commerce' ) );
		} elseif ( $running ) {
			$badge = array( 'processing', __( 'Generating…', 'clustova-commerce' ) );
		} elseif ( 'failed' === $state['status'] ) {
			$badge = array( 'danger', __( 'Last run failed', 'clustova-commerce' ) );
		} elseif ( $has_feed ) {
			$badge = array( 'success', __( 'Ready', 'clustova-commerce' ) );
		} else {
			$badge = array( 'warning', __( 'Not generated yet', 'clustova-commerce' ) );
		}

		$generated_at = (int) ( $published['generated_at'] ?? 0 );
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<div>
					<h2 class="cc-card-title">
						<span class="dashicons dashicons-cart"></span>
						<?php esc_html_e( 'ChatGPT Product Feed', 'clustova-commerce' ); ?>
					</h2>
					<p class="cc-card-desc">
						<?php esc_html_e( 'Your WooCommerce catalog converted to the OpenAI product feed format — one row per product or variation — at a private URL that ChatGPT Business Hub fetches.', 'clustova-commerce' ); ?>
					</p>
				</div>
				<span class="cc-badge cc-badge-<?php echo esc_attr( $badge[0] ); ?>"><?php echo esc_html( $badge[1] ); ?></span>
			</div>

			<?php if ( $running ) : ?>
				<p class="cc-notice-info-box">
					<?php
					$progress = FeedReport::from_array( (array) $state['report'] );
					echo esc_html(
						sprintf(
							$has_feed
								/* translators: 1: products processed so far, 2: feed rows written so far. */
								? __( 'Generating in the background: %1$d products processed, %2$d rows written so far. The previous feed keeps being served until this run finishes.', 'clustova-commerce' )
								/* translators: 1: products processed so far, 2: feed rows written so far. */
								: __( 'Generating the first feed in the background: %1$d products processed, %2$d rows written so far. The feed URL starts working when this run finishes — wait for the “Ready” status before validating it in ChatGPT Business Hub.', 'clustova-commerce' ),
							$progress->products(),
							$progress->rows()
						)
					);
					?>
					<a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Refresh', 'clustova-commerce' ); ?></a>
				</p>
			<?php elseif ( 'failed' === $state['status'] && '' !== (string) $state['error'] ) : ?>
				<p class="notice notice-error inline" style="padding:8px 12px;">
					<?php
					echo esc_html(
						'storage_unwritable' === $state['error'] || 'storage_write_failed' === $state['error']
							? __( 'Feed files could not be written. Make sure wp-content/uploads is writable by the web server.', 'clustova-commerce' )
							: __( 'Feed generation stopped unexpectedly. Try “Generate now” again.', 'clustova-commerce' )
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( $has_feed ) : ?>
				<div class="cc-stat-strip">
					<?php
					$this->stat_chip( 'dashicons-yes-alt', __( 'Rows in feed', 'clustova-commerce' ), number_format_i18n( (int) ( $published['rows'] ?? 0 ) ) );
					$this->stat_chip( 'dashicons-warning', __( 'Skipped (needs fixes)', 'clustova-commerce' ), number_format_i18n( $report->skipped_total() ) );
					$this->stat_chip( 'dashicons-hidden', __( 'Excluded by rules', 'clustova-commerce' ), number_format_i18n( $report->excluded_total() ) );
					$this->stat_chip(
						'dashicons-clock',
						__( 'Last generated', 'clustova-commerce' ),
						$generated_at > 0
							/* translators: %s: human-readable time difference, e.g. "5 mins". */
							? sprintf( __( '%s ago', 'clustova-commerce' ), human_time_diff( $generated_at ) )
							: '—'
					);
					?>
				</div>
			<?php endif; ?>

			<?php if ( $enabled ) : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Format', 'clustova-commerce' ); ?></th>
							<th><?php esc_html_e( 'Feed URL — paste into ChatGPT Business Hub', 'clustova-commerce' ); ?></th>
							<th><?php esc_html_e( 'Size', 'clustova-commerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( FeedSerializer::formats() as $format ) : ?>
							<?php
							$url    = $this->endpoint->url( $format );
							$url_id = 'cc-feed-url-' . $format;
							$size   = (int) ( $published['sizes'][ $format ] ?? 0 );
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( FeedSerializer::FORMAT_CSV === $format ? 'CSV' : 'JSON Lines' ); ?></strong>
									<?php if ( FeedSerializer::FORMAT_CSV === $format ) : ?>
										<br><span class="cc-text-muted"><?php esc_html_e( 'Recommended', 'clustova-commerce' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<code class="cc-mono" id="<?php echo esc_attr( $url_id ); ?>"><?php echo esc_html( $url ); ?></code>
									<button type="button" class="cc-copy-btn" data-copy-target="#<?php echo esc_attr( $url_id ); ?>">
										<span class="dashicons dashicons-clipboard"></span> <?php esc_html_e( 'Copy', 'clustova-commerce' ); ?>
									</button>
									<?php if ( $has_feed ) : ?>
										<a class="button button-small" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open', 'clustova-commerce' ); ?></a>
									<?php endif; ?>
								</td>
								<td><?php echo $size > 0 ? esc_html( size_format( $size, 1 ) ) : '—'; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="cc-help cc-mt-12">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: alternative feed URL using query parameters. */
							__( 'If the URL above does not open on your server, use this equivalent URL instead: %s', 'clustova-commerce' ),
							$this->endpoint->url( FeedSerializer::FORMAT_CSV, false )
						)
					);
					?>
				</p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cc-mt-16">
					<input type="hidden" name="action" value="clustova_chatgpt_feed_generate">
					<?php wp_nonce_field( 'clustova_chatgpt_feed_generate' ); ?>
					<?php submit_button( $has_feed ? __( 'Regenerate now', 'clustova-commerce' ) : __( 'Generate feed now', 'clustova-commerce' ), 'primary', 'submit', false ); ?>
					<span class="cc-text-muted" style="margin-left:8px;">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: refresh interval label, e.g. "every 12 hours". */
								__( 'Also refreshes automatically %s and a few minutes after any product, price, or stock change.', 'clustova-commerce' ),
								$this->interval_label( (string) $settings['refresh_interval'] )
							)
						);
						?>
					</span>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_connect_card(): void {
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<h2 class="cc-card-title">
					<span class="dashicons dashicons-admin-links"></span>
					<?php esc_html_e( 'Connect to ChatGPT Business Hub', 'clustova-commerce' ); ?>
				</h2>
			</div>
			<ol>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: link to ChatGPT Business Hub. */
							esc_html__( 'Open %s and claim your business if you have not already.', 'clustova-commerce' ),
							'<a href="https://chatgpt.com/business-hub/" target="_blank" rel="noopener noreferrer">ChatGPT Business Hub</a>'
						)
					);
					?>
				</li>
				<li><?php esc_html_e( 'In the Products section, verify your identity (required before you can upload products).', 'clustova-commerce' ); ?></li>
				<li><?php esc_html_e( 'Choose to upload products and select the countries and currency you sell in. Use the same countries as “Target countries” below and your store currency.', 'clustova-commerce' ); ?></li>
				<li><?php esc_html_e( 'Once the status above shows “Ready”, choose the hosted URL delivery method and paste the CSV feed URL above. Until the first feed is ready the URL answers “503 being generated”, which Business Hub reports as a fetch failure.', 'clustova-commerce' ); ?></li>
				<li><?php esc_html_e( 'Review the upload in Business Hub and fix any reported errors — rows skipped here are listed below.', 'clustova-commerce' ); ?></li>
			</ol>
			<p class="cc-help">
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: %s: link to the OpenAI product feed documentation. */
						esc_html__( 'Field rules follow the %s. The feed supplies product data for discovery; it does not enable ChatGPT checkout.', 'clustova-commerce' ),
						'<a href="https://developers.openai.com/commerce/specs/file-upload/products" target="_blank" rel="noopener noreferrer">' . esc_html__( 'OpenAI product feed schema', 'clustova-commerce' ) . '</a>'
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	private function render_issues_card( FeedReport $report ): void {
		$data     = $report->to_array();
		$skipped  = (array) $data['skipped'];
		$warnings = (array) $data['warnings'];
		$excluded = (array) $data['excluded'];

		if ( empty( $skipped ) && empty( $warnings ) && empty( $excluded ) ) {
			return;
		}

		$labels = $this->issue_labels();
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<div>
					<h2 class="cc-card-title">
						<span class="dashicons dashicons-flag"></span>
						<?php esc_html_e( 'Feed quality', 'clustova-commerce' ); ?>
					</h2>
					<p class="cc-card-desc"><?php esc_html_e( 'Skipped rows are missing a required field and are not in the feed. Warnings are in the feed but could be better.', 'clustova-commerce' ); ?></p>
				</div>
			</div>

			<?php if ( ! empty( $skipped ) || ! empty( $warnings ) ) : ?>
				<div class="cc-table-scroll">
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Issue', 'clustova-commerce' ); ?></th>
								<th><?php esc_html_e( 'Rows', 'clustova-commerce' ); ?></th>
								<th><?php esc_html_e( 'How to fix', 'clustova-commerce' ); ?></th>
								<th><?php esc_html_e( 'Examples', 'clustova-commerce' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( array(
								'danger'  => $skipped,
								'warning' => $warnings,
							) as $severity => $bucket ) :
								foreach ( $bucket as $code => $entry ) :
									$label = $labels[ $code ] ?? array( $code, '' );
									?>
									<tr>
										<td>
											<span class="cc-badge cc-badge-<?php echo esc_attr( $severity ); ?>">
												<?php echo esc_html( 'danger' === $severity ? __( 'Skipped', 'clustova-commerce' ) : __( 'Warning', 'clustova-commerce' ) ); ?>
											</span>
											<?php echo esc_html( $label[0] ); ?>
										</td>
										<td><?php echo esc_html( number_format_i18n( (int) $entry['count'] ) ); ?></td>
										<td><?php echo esc_html( $label[1] ); ?></td>
										<td>
											<?php
											$links = array();
											foreach ( array_slice( (array) $entry['samples'], 0, 5 ) as $product_id ) {
												$edit = get_edit_post_link( (int) $product_id );
												if ( $edit ) {
													$links[] = '<a href="' . esc_url( $edit ) . '">#' . absint( $product_id ) . '</a>';
												}
											}
											echo wp_kses_post( implode( ', ', $links ) );
											?>
										</td>
									</tr>
									<?php
								endforeach;
							endforeach;
							?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $excluded ) ) : ?>
				<p class="cc-help cc-mt-12">
					<?php
					$parts = array();
					foreach ( $excluded as $code => $count ) {
						$parts[] = sprintf( '%s: %s', $labels[ $code ][0] ?? $code, number_format_i18n( (int) $count ) );
					}
					echo esc_html( __( 'Excluded by rules (expected):', 'clustova-commerce' ) . ' ' . implode( ' · ', $parts ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $published
	 */
	private function render_preview_card( array $published ): void {
		$lines = $this->generator->storage()->preview_lines( (string) $published['run_id'], (int) $published['parts'], 3 );
		if ( empty( $lines ) ) {
			return;
		}

		$pretty = array();
		foreach ( $lines as $line ) {
			$decoded  = json_decode( $line, true );
			$pretty[] = is_array( $decoded )
				? (string) wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
				: $line;
		}
		?>
		<div class="cc-card">
			<details>
				<summary class="cc-card-title" style="cursor:pointer;">
					<span class="dashicons dashicons-visibility"></span>
					<?php esc_html_e( 'Preview the first rows', 'clustova-commerce' ); ?>
				</summary>
				<pre class="cc-mono cc-mt-12" style="max-height:420px;overflow:auto;white-space:pre-wrap;"><?php echo esc_html( implode( "\n\n", $pretty ) ); ?></pre>
			</details>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function render_settings_card( array $settings ): void {
		$name      = FeedSettings::OPTION;
		$site_name = FeedSettings::site_name();
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<h2 class="cc-card-title">
					<span class="dashicons dashicons-admin-settings"></span>
					<?php esc_html_e( 'Feed settings', 'clustova-commerce' ); ?>
				</h2>
			</div>
			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION_GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'ChatGPT product feed', 'clustova-commerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?>>
								<?php esc_html_e( 'Generate and serve the feed', 'clustova-commerce' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cc-feed-seller"><?php esc_html_e( 'Seller name', 'clustova-commerce' ); ?></label></th>
						<td>
							<input type="text" id="cc-feed-seller" class="regular-text" name="<?php echo esc_attr( $name ); ?>[seller_name]" value="<?php echo esc_attr( (string) $settings['seller_name'] ); ?>" placeholder="<?php echo esc_attr( $site_name ); ?>">
							<p class="description"><?php esc_html_e( 'The business name shoppers see as the seller. Leave empty to use your site title.', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cc-feed-brand"><?php esc_html_e( 'Default brand', 'clustova-commerce' ); ?></label></th>
						<td>
							<input type="text" id="cc-feed-brand" class="regular-text" name="<?php echo esc_attr( $name ); ?>[default_brand]" value="<?php echo esc_attr( (string) $settings['default_brand'] ); ?>" placeholder="<?php esc_attr_e( 'Seller name', 'clustova-commerce' ); ?>">
							<p class="description"><?php esc_html_e( 'Brand is required on every row. It is read from WooCommerce Brands, popular brand plugins, a “Brand” attribute, or the product’s ChatGPT Feed tab; this value is used only when none is set.', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Item ID', 'clustova-commerce' ); ?></th>
						<td>
							<fieldset>
								<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[item_id_source]" value="id" <?php checked( 'id', $settings['item_id_source'] ); ?>> <?php esc_html_e( 'WooCommerce product / variation ID (recommended — never changes)', 'clustova-commerce' ); ?></label><br>
								<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[item_id_source]" value="sku" <?php checked( 'sku', $settings['item_id_source'] ); ?>> <?php esc_html_e( 'SKU (items without a SKU use their ID)', 'clustova-commerce' ); ?></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'OpenAI requires stable IDs. Changing this after your first upload makes every product look new to ChatGPT.', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
					<?php
					$countries      = $this->country_options( $settings );
					$saved_targets  = (array) $settings['target_countries'];
					$auto_store     = FeedSettings::effective_store_country( array_merge( $settings, array( 'store_country' => '' ) ) );
					$store_currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
					?>
					<tr>
						<th scope="row"><label for="cc-feed-target-countries"><?php esc_html_e( 'Target countries', 'clustova-commerce' ); ?></label></th>
						<td>
							<select id="cc-feed-target-countries" class="wc-enhanced-select cc-feed-country-select" multiple="multiple" size="8" style="min-width:320px;" name="<?php echo esc_attr( $name ); ?>[target_countries][]" data-placeholder="<?php echo esc_attr( sprintf( /* translators: %s: store country code. */ __( 'Store country (%s)', 'clustova-commerce' ), $auto_store ) ); ?>">
								<?php foreach ( $countries as $code => $label ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( in_array( $code, $saved_targets, true ) ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: store country code, e.g. PK. */
										__( 'Choose exactly the countries you selected for this feed in ChatGPT Business Hub — rows for any other country are rejected. Leave empty to use your store country (%s).', 'clustova-commerce' ),
										$auto_store
									)
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cc-feed-store-country"><?php esc_html_e( 'Store country', 'clustova-commerce' ); ?></label></th>
						<td>
							<select id="cc-feed-store-country" class="wc-enhanced-select cc-feed-country-select" style="min-width:320px;" name="<?php echo esc_attr( $name ); ?>[store_country]">
								<option value="" <?php selected( '', $settings['store_country'] ); ?>>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: country the automatic choice resolves to, e.g. "Pakistan (PK)". */
											__( 'Automatic — WooCommerce store address: %s', 'clustova-commerce' ),
											$countries[ $auto_store ] ?? $auto_store
										)
									);
									?>
								</option>
								<?php foreach ( $countries as $code => $label ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $code, $settings['store_country'] ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Currency', 'clustova-commerce' ); ?></th>
						<td>
							<strong><?php echo esc_html( '' !== $store_currency ? $store_currency : '—' ); ?></strong>
							<p class="description"><?php esc_html_e( 'Prices use your WooCommerce store currency and are never converted. Choose the same currency for this feed in ChatGPT Business Hub; change it in WooCommerce → Settings → General.', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cc-feed-condition"><?php esc_html_e( 'Default condition', 'clustova-commerce' ); ?></label></th>
						<td>
							<select id="cc-feed-condition" name="<?php echo esc_attr( $name ); ?>[condition]">
								<option value="new" <?php selected( 'new', $settings['condition'] ); ?>><?php esc_html_e( 'New', 'clustova-commerce' ); ?></option>
								<option value="refurbished" <?php selected( 'refurbished', $settings['condition'] ); ?>><?php esc_html_e( 'Refurbished', 'clustova-commerce' ); ?></option>
								<option value="used" <?php selected( 'used', $settings['condition'] ); ?>><?php esc_html_e( 'Used', 'clustova-commerce' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Override per product on its ChatGPT Feed tab.', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Out-of-stock items', 'clustova-commerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[include_out_of_stock]" value="1" <?php checked( ! empty( $settings['include_out_of_stock'] ) ); ?>>
								<?php esc_html_e( 'Include them, marked out_of_stock', 'clustova-commerce' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cc-feed-returns"><?php esc_html_e( 'Returns', 'clustova-commerce' ); ?></label></th>
						<td>
							<select id="cc-feed-returns" name="<?php echo esc_attr( $name ); ?>[accepts_returns]">
								<option value="" <?php selected( '', $settings['accepts_returns'] ); ?>><?php esc_html_e( 'Not specified', 'clustova-commerce' ); ?></option>
								<option value="yes" <?php selected( 'yes', $settings['accepts_returns'] ); ?>><?php esc_html_e( 'Returns accepted', 'clustova-commerce' ); ?></option>
								<option value="no" <?php selected( 'no', $settings['accepts_returns'] ); ?>><?php esc_html_e( 'Final sale — no returns', 'clustova-commerce' ); ?></option>
							</select>
							<label style="margin-left:12px;">
								<?php esc_html_e( 'Return window (days)', 'clustova-commerce' ); ?>
								<input type="number" min="0" max="3650" class="small-text" name="<?php echo esc_attr( $name ); ?>[return_days]" value="<?php echo esc_attr( (string) (int) $settings['return_days'] ); ?>">
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cc-feed-return-url"><?php esc_html_e( 'Return policy URL', 'clustova-commerce' ); ?></label></th>
						<td>
							<input type="url" id="cc-feed-return-url" class="regular-text" name="<?php echo esc_attr( $name ); ?>[return_policy_url]" value="<?php echo esc_attr( (string) $settings['return_policy_url'] ); ?>" placeholder="https://">
							<p class="description"><?php esc_html_e( 'Leave empty to use your published WooCommerce “Refund and Returns Policy” page, if any.', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cc-feed-shipping"><?php esc_html_e( 'Shipping price', 'clustova-commerce' ); ?></label></th>
						<td>
							<input type="text" id="cc-feed-shipping" class="small-text" inputmode="decimal" name="<?php echo esc_attr( $name ); ?>[shipping_price]" value="<?php echo esc_attr( (string) $settings['shipping_price'] ); ?>">
							<?php echo esc_html( function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '' ); ?>
							<p class="description"><?php esc_html_e( 'Optional flat shipping charge per item. Enter 0 for free shipping; leave empty if it varies (empty means “unknown”, not free).', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Weight & dimensions', 'clustova-commerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[include_dimensions]" value="1" <?php checked( ! empty( $settings['include_dimensions'] ) ); ?>>
								<?php esc_html_e( 'Include WooCommerce weight and dimensions', 'clustova-commerce' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'OpenAI expects the product’s own size and net weight. Turn this on only if your WooCommerce values are not packaging/shipping measurements.', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cc-feed-interval"><?php esc_html_e( 'Scheduled refresh', 'clustova-commerce' ); ?></label></th>
						<td>
							<select id="cc-feed-interval" name="<?php echo esc_attr( $name ); ?>[refresh_interval]">
								<?php foreach ( array_keys( FeedSettings::INTERVALS ) as $interval ) : ?>
									<option value="<?php echo esc_attr( $interval ); ?>" <?php selected( $interval, $settings['refresh_interval'] ); ?>><?php echo esc_html( ucfirst( $this->interval_label( $interval ) ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'A full rebuild on a schedule, in addition to the automatic rebuild after product changes.', 'clustova-commerce' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save feed settings', 'clustova-commerce' ) ); ?>
			</form>
		</div>
		<?php
	}

	private function render_private_url_card(): void {
		?>
		<div class="cc-card">
			<div class="cc-card-header">
				<h2 class="cc-card-title">
					<span class="dashicons dashicons-lock"></span>
					<?php esc_html_e( 'Private feed URL', 'clustova-commerce' ); ?>
				</h2>
			</div>
			<p><?php esc_html_e( 'The feed URL contains a secret key so only services you give it to can download your full catalog. If the URL was shared by mistake, create a new one and update it in ChatGPT Business Hub.', 'clustova-commerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return window.confirm('<?php echo esc_js( __( 'The current feed URL will stop working immediately. Continue?', 'clustova-commerce' ) ); ?>');">
				<input type="hidden" name="action" value="clustova_chatgpt_feed_rotate">
				<?php wp_nonce_field( 'clustova_chatgpt_feed_rotate' ); ?>
				<?php submit_button( __( 'Create a new feed URL', 'clustova-commerce' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	private function stat_chip( string $icon, string $label, string $value ): void {
		?>
		<div class="cc-stat-chip">
			<span class="dashicons <?php echo esc_attr( $icon ); ?>"></span>
			<div class="cc-stat-content">
				<p class="cc-stat-label"><?php echo esc_html( $label ); ?></p>
				<p class="cc-stat-value"><?php echo esc_html( $value ); ?></p>
			</div>
		</div>
		<?php
	}

	private function interval_label( string $interval ): string {
		$labels = array(
			'hourly'       => __( 'every hour', 'clustova-commerce' ),
			'six_hours'    => __( 'every 6 hours', 'clustova-commerce' ),
			'twelve_hours' => __( 'every 12 hours', 'clustova-commerce' ),
			'daily'        => __( 'once a day', 'clustova-commerce' ),
		);
		return $labels[ $interval ] ?? $labels['twelve_hours'];
	}

	/**
	 * Issue code => [label, how to fix].
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private function issue_labels(): array {
		return array(
			// Skipped rows (required data missing).
			'missing_title'        => array( __( 'Missing product name', 'clustova-commerce' ), __( 'Give the product a name.', 'clustova-commerce' ) ),
			'missing_url'          => array( __( 'Missing product URL', 'clustova-commerce' ), __( 'Make sure the product is published and has a permalink.', 'clustova-commerce' ) ),
			'missing_image'        => array( __( 'Missing product image', 'clustova-commerce' ), __( 'Set a product image (or a variation image). An image is required on every row.', 'clustova-commerce' ) ),
			'missing_price'        => array( __( 'Missing or zero price', 'clustova-commerce' ), __( 'Set a regular price above zero. Free items cannot be listed.', 'clustova-commerce' ) ),
			'missing_currency'     => array( __( 'Missing store currency', 'clustova-commerce' ), __( 'Set a currency in WooCommerce → Settings → General.', 'clustova-commerce' ) ),
			'missing_brand'        => array( __( 'Missing brand', 'clustova-commerce' ), __( 'Set a brand on the product or a default brand in the settings below.', 'clustova-commerce' ) ),
			'missing_seller_name'  => array( __( 'Missing seller name', 'clustova-commerce' ), __( 'Set a seller name in the settings below.', 'clustova-commerce' ) ),
			'read_error'           => array( __( 'Product could not be read', 'clustova-commerce' ), __( 'Open and re-save the product; a plugin may be returning invalid data for it.', 'clustova-commerce' ) ),
			// Warnings (row included).
			'brand_fallback'       => array( __( 'Default brand used', 'clustova-commerce' ), __( 'Assign the real brand with WooCommerce Brands, a “Brand” attribute, or the product’s ChatGPT Feed tab.', 'clustova-commerce' ) ),
			'invalid_gtin'         => array( __( 'Invalid GTIN left out', 'clustova-commerce' ), __( 'Check the GTIN, UPC, EAN, or ISBN on the Inventory tab: 8, 12, 13, or 14 digits with a valid check digit.', 'clustova-commerce' ) ),
			'title_truncated'      => array( __( 'Title shortened', 'clustova-commerce' ), __( 'Keep product names under 150 characters, including variant options.', 'clustova-commerce' ) ),
			'description_missing'  => array( __( 'No description', 'clustova-commerce' ), __( 'Add a factual description; the product name was used instead.', 'clustova-commerce' ) ),
			'description_truncated' => array( __( 'Description shortened', 'clustova-commerce' ), __( 'Descriptions over 5,000 characters are cut.', 'clustova-commerce' ) ),
			// Exclusions (by rule).
			'not_published'        => array( __( 'Not published', 'clustova-commerce' ), '' ),
			'password_protected'   => array( __( 'Password protected', 'clustova-commerce' ), '' ),
			'hidden_from_catalog'  => array( __( 'Hidden from catalog', 'clustova-commerce' ), '' ),
			'excluded_manually'    => array( __( 'Excluded on the product', 'clustova-commerce' ), '' ),
			'unsupported_type'     => array( __( 'Grouped, external, or other product type', 'clustova-commerce' ), '' ),
			'variation_disabled'   => array( __( 'Disabled variation', 'clustova-commerce' ), '' ),
			'out_of_stock'         => array( __( 'Out of stock', 'clustova-commerce' ), '' ),
			'filtered'             => array( __( 'Removed by a filter', 'clustova-commerce' ), '' ),
		);
	}
}
