<?php
/**
 * llms.txt generator.
 *
 * Serves at /.well-known/llms.txt and optionally at root.
 * Describes the store and catalog for AI discovery.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class LlmsTxt {

	public function get_content(): string {
		$lines   = array();
		$name    = get_bloginfo( 'name' );
		$desc    = get_bloginfo( 'description' );
		$url     = home_url();

		$lines[] = '# ' . $name;
		$lines[] = '> ' . $desc;
		$lines[] = '';
		$lines[] = '## Store';
		$lines[] = '- Name: ' . $name;
		$lines[] = '- URL: ' . $url;
		$lines[] = '- Platform: WooCommerce';
		$lines[] = '- Currency: ' . get_woocommerce_currency();
		$lines[] = '';

		$lines[] = '## Product Feeds';
		$lines[] = '- ACP: ' . rest_url( 'clustova/v1/feed/acp' );
		$lines[] = '';

		$lines[] = '## Categories';
		$cats = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'number'     => 50,
			)
		);
		if ( is_array( $cats ) ) {
			foreach ( $cats as $cat ) {
				$lines[] = '- ' . $cat->name . ': ' . get_term_link( $cat );
			}
		}
		$lines[] = '';

		$lines[] = '## Recent Products';
		$query = new \WC_Product_Query(
			array(
				'limit'  => 20,
				'status' => 'publish',
				'orderby' => 'date',
				'order'  => 'DESC',
			)
		);
		$products = $query->get_products();
		foreach ( $products as $product ) {
			if ( $product instanceof \WC_Product ) {
				$price  = wp_strip_all_tags( $product->get_price_html() );
				$lines[] = '- ' . $product->get_name() . ' (' . $price . '): ' . get_permalink( $product->get_id() );
			}
		}

		return implode( "\n", $lines );
	}
}
