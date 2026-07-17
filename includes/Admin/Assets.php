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
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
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
