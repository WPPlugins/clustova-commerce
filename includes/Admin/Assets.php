<?php
/**
 * Admin assets registration — enqueue CSS only on Clustova Commerce screens.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Admin;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class Assets {

	public function __construct() {}

	public function register(): void {
		// Priority 20: after WooCommerce registers its admin styles (priority 10),
		// so the feed tab can reuse its searchable country select.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	public function enqueue( string $hook_suffix ): void {
		$is_ours = false;

		// Parent page (top-level)
		if ( 'toplevel_page_clustova-commerce' === $hook_suffix ) {
			$is_ours = true;
		}

		// Any submenu page under clustova-commerce (prefix-agnostic)
		if ( str_ends_with( $hook_suffix, '_page_clustova-commerce' )
			|| str_starts_with( $hook_suffix, 'clustova-commerce_page_' )
		) {
			$is_ours = true;
		}

		if ( ! $is_ours ) {
			return;
		}

		$css_path = CLUSTOVA_COMMERCE_DIR . '/assets/css/admin.css';
		$js_path  = CLUSTOVA_COMMERCE_DIR . '/assets/js/admin.js';
		// Cache-bust on file change: use filemtime when available, else plugin version.
		$css_ver = file_exists( $css_path ) ? (string) filemtime( $css_path ) : CLUSTOVA_COMMERCE_VERSION;
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : CLUSTOVA_COMMERCE_VERSION;

		wp_enqueue_style(
			'clustova-commerce-admin',
			plugin_dir_url( CLUSTOVA_COMMERCE_FILE ) . 'assets/css/admin.css',
			array( 'dashicons' ),
			$css_ver
		);

		wp_enqueue_script(
			'clustova-commerce-admin',
			plugin_dir_url( CLUSTOVA_COMMERCE_FILE ) . 'assets/js/admin.js',
			array(),
			$js_ver,
			true
		);

		// ChatGPT feed tab: WooCommerce's searchable select for the country
		// pickers. Without it the pickers stay plain (multi-)select boxes.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab key used to choose assets.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( ProductFeedPage::TAB === $tab ) {
			if ( wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
				wp_enqueue_script( 'wc-enhanced-select' );
			}
			if ( wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
				wp_enqueue_style( 'woocommerce_admin_styles' );
			}
		}

		wp_localize_script(
			'clustova-commerce-admin',
			'clustovaCommerce',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'healthNonce' => wp_create_nonce( 'clustova_health_filter' ),
				'i18n'        => array(
					'loading' => __( 'Loading…', 'clustova-commerce' ),
				),
			)
		);
	}
}
