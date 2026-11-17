<?php
/**
 * Clustova Commerce — Free
 *
 * @package           ClustovaCommerce
 * @author            Clustova (Muhammad Afzal)
 * @copyright         2026 Clustova
 * @license           GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       Clustova Commerce – AI Product Feed for WooCommerce
 * Plugin URI:        https://clustova.com/commerce
 * Description:       Make your WooCommerce store discoverable by AI agents and track every agent-driven sale. ChatGPT Business Hub product feed, ACP feed, llms.txt, GEO health scoring — free forever.
 * Version:           1.2.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * Author:            Clustova
 * Author URI:        https://clustova.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       clustova-commerce
 */

defined( 'ABSPATH' ) || exit;

const CLUSTOVA_COMMERCE_VERSION = '1.2.0';
const CLUSTOVA_COMMERCE_FILE    = __FILE__;
const CLUSTOVA_COMMERCE_DIR     = __DIR__;

require_once CLUSTOVA_COMMERCE_DIR . '/vendor/autoload.php';

add_action(
	'before_woocommerce_init',
	function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

register_activation_hook(
	__FILE__,
	static function (): void {
		add_rewrite_rule(
			'^\.well-known/llms\.txt$',
			'index.php?clustova_llms_txt=1',
			'top'
		);
		add_rewrite_rule(
			'^llms\.txt$',
			'index.php?clustova_llms_txt=1',
			'top'
		);
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		flush_rewrite_rules();
	}
);

add_action(
	'plugins_loaded',
	function (): void {
		Clustova\Commerce\Plugin::instance()->boot();
	}
);
