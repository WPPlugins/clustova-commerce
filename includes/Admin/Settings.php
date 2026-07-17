<?php
/**
 * Admin settings page registration — General tab.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Admin;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class Settings {

	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	public function register_settings(): void {
		register_setting(
			'clustova_commerce_general',
			'clustova_feed_config',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_feed_config' ),
				'default'           => array(
					'max_products'    => 100,
					'cache_ttl'       => 3600,
					'enable_acp_feed' => true,
				),
			)
		);

		register_setting(
			'clustova_commerce_general',
			'clustova_health_score_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_health_score_settings' ),
				'default'           => array(
					'min_description_length' => 50,
					'require_attributes'     => true,
					'require_images'         => true,
				),
			)
		);

		add_settings_section(
			'clustova_feed_section',
			__( 'Agent Feed Settings', 'clustova-commerce' ),
			array( $this, 'render_feed_section' ),
			'clustova-commerce-general'
		);

		add_settings_field(
			'clustova_feed_max_products',
			__( 'Max products in feed', 'clustova-commerce' ),
			array( $this, 'render_max_products_field' ),
			'clustova-commerce-general',
			'clustova_feed_section'
		);

		add_settings_field(
			'clustova_feed_cache_ttl',
			__( 'Feed cache TTL (seconds)', 'clustova-commerce' ),
			array( $this, 'render_cache_ttl_field' ),
			'clustova-commerce-general',
			'clustova_feed_section'
		);

		add_settings_field(
			'clustova_feed_enable_acp',
			__( 'Enable ACP feed', 'clustova-commerce' ),
			array( $this, 'render_enable_acp_field' ),
			'clustova-commerce-general',
			'clustova_feed_section'
		);

		add_settings_section(
			'clustova_health_section',
			__( 'Health Score Settings', 'clustova-commerce' ),
			array( $this, 'render_health_section' ),
			'clustova-commerce-general'
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string, mixed>
	 */
	public function sanitize_feed_config( $input ): array {
		if ( ! is_array( $input ) ) {
			return array(
				'max_products'    => 100,
				'cache_ttl'       => 3600,
				'enable_acp_feed' => true,
			);
		}

		return array(
			'max_products'    => absint( $input['max_products'] ?? 100 ),
			'cache_ttl'       => absint( $input['cache_ttl'] ?? 3600 ),
			'enable_acp_feed' => ! empty( $input['enable_acp_feed'] ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string, mixed>
	 */
	public function sanitize_health_score_settings( $input ): array {
		if ( ! is_array( $input ) ) {
			return array(
				'min_description_length' => 50,
				'require_attributes'     => true,
				'require_images'         => true,
			);
		}

		return array(
			'min_description_length' => absint( $input['min_description_length'] ?? 50 ),
			'require_attributes'     => ! empty( $input['require_attributes'] ),
			'require_images'         => ! empty( $input['require_images'] ),
		);
	}

	public function render_feed_section(): void {
		echo '<p>' . esc_html__( 'Configure how your product catalog is exposed to AI agents.', 'clustova-commerce' ) . '</p>';
	}

	public function render_health_section(): void {
		echo '<p>' . esc_html__( 'Rule-based thresholds for product health scoring.', 'clustova-commerce' ) . '</p>';
	}

	public function render_max_products_field(): void {
		$config = get_option( 'clustova_feed_config', array( 'max_products' => 100 ) );
		$value  = absint( $config['max_products'] ?? 100 );
		printf(
			'<input type="number" name="clustova_feed_config[max_products]" value="%d" min="1" max="1000" class="small-text">',
			esc_attr( $value )
		);
		echo '<p class="description">' . esc_html__( 'Maximum number of products to include in the ACP catalogue feed. AI agents read this feed to discover your products.', 'clustova-commerce' ) . '</p>';
	}

	public function render_cache_ttl_field(): void {
		$config = get_option( 'clustova_feed_config', array( 'cache_ttl' => 3600 ) );
		$value  = absint( $config['cache_ttl'] ?? 3600 );
		printf(
			'<input type="number" name="clustova_feed_config[cache_ttl]" value="%d" min="60" max="86400" class="small-text">',
			esc_attr( $value )
		);
		echo '<p class="description">' . esc_html__( 'How long (in seconds) the ACP feed cache remains valid before regenerating. Longer TTLs reduce server load but delay feed updates.', 'clustova-commerce' ) . '</p>';
	}

	public function render_enable_acp_field(): void {
		$config  = get_option( 'clustova_feed_config', array( 'enable_acp_feed' => true ) );
		$checked = ! empty( $config['enable_acp_feed'] ) ? 'checked' : '';
		printf(
			'<input type="checkbox" name="clustova_feed_config[enable_acp_feed]" value="1" %s>',
			esc_attr( $checked )
		);
		echo '<p class="description">' . esc_html__( 'The Agent Commerce Protocol (ACP) feed publishes your product catalogue in a machine-readable format that AI shopping agents understand. Disable only if you do not want AI agents to discover your products.', 'clustova-commerce' ) . '</p>';
	}

	public function render_discovery_endpoints(): void {
		$config     = get_option( 'clustova_feed_config', array( 'enable_acp_feed' => true ) );
		$acp_active = ! empty( $config['enable_acp_feed'] );

		$free_endpoints = array(
			array(
				'endpoint' => __( 'ACP Product Feed', 'clustova-commerce' ),
				'url'      => rest_url( 'clustova/v1/feed/acp' ),
				'status'   => $acp_active ? __( 'Active', 'clustova-commerce' ) : __( 'Disabled in settings', 'clustova-commerce' ),
			),
			array(
				'endpoint' => 'llms.txt',
				'url'      => home_url( '/.well-known/llms.txt' ),
				'status'   => __( 'Active', 'clustova-commerce' ),
			),
		);

		/**
		 * Filter discovery endpoints displayed on the settings page.
		 *
		 * @param array $endpoints Array of endpoint arrays, each with keys: endpoint, url, status.
		 * @return array
		 */
		$endpoints = apply_filters( 'clustova/discovery_endpoints', $free_endpoints );

		echo '<p>' . esc_html__( 'These are the URLs AI agents use to discover and read this store.', 'clustova-commerce' ) . '</p>';

		echo '<p class="description">' . esc_html__( 'If your site does not use pretty permalinks, .well-known URLs may need the /index.php/.well-known/... form.', 'clustova-commerce' ) . '</p>';

		echo '<table class="widefat">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Endpoint', 'clustova-commerce' ) . '</th>';
		echo '<th>' . esc_html__( 'URL', 'clustova-commerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'clustova-commerce' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $endpoints as $i => $row ) {
			$endpoint = esc_html( $row['endpoint'] );
			$url      = esc_url( $row['url'] );
			$status   = esc_html( $row['status'] );

			$is_active = true;
			if ( false !== stripos( $row['status'], 'disabled' ) || false !== stripos( $row['status'], 'requires' ) ) {
				$is_active = false;
			}

			$badge = $is_active
				? '<span class="cc-badge cc-badge-active">' . esc_html( $status ) . '</span>'
				: '<span class="cc-badge cc-badge-inactive">' . esc_html( $status ) . '</span>';

			$url_id = 'cc-url-' . absint( $i );

			echo '<tr>';
			echo '<td><strong>' . esc_html( $endpoint ) . '</strong></td>';
			echo '<td><code class="cc-mono">' . esc_url( $url ) . '</code>';
			echo ' <button type="button" class="cc-copy-btn" data-copy-target="#' . esc_attr( $url_id ) . '"><span class="dashicons dashicons-clipboard"></span> Copy</button>';
			echo '<span id="' . esc_attr( $url_id ) . '" style="position:absolute;left:-9999px;">' . esc_url( $url ) . '</span>';
			echo '</td>';
			echo '<td>' . wp_kses_post( $badge ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}
}
