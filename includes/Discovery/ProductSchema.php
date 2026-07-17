<?php
/**
 * Product Schema output.
 *
 * Extends (does not duplicate) any existing schema plugin output.
 * Detects conflicts with known schema plugins before injecting.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class ProductSchema {

	public function register(): void {
		add_action( 'wp_head', array( $this, 'maybe_output_schema' ), 20 );
	}

	public function maybe_output_schema(): void {
		if ( ! is_singular( 'product' ) ) {
			return;
		}

		if ( $this->has_existing_schema() ) {
			return;
		}

		$product = wc_get_product( get_the_ID() );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$schema = $this->build_schema( $product );
		if ( empty( $schema ) ) {
			return;
		}

		// JSON_HEX_TAG hex-escapes < and > (to < / >) so product data
		// containing "</script>" cannot break out of the JSON-LD block. This is the
		// same escaping WooCommerce core applies to its own structured-data output.
		printf(
			"\n<!-- Clustova Commerce Product Schema -->\n<script type=\"application/ld+json\">\n%s\n</script>\n",
			wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG )
		);
	}

	private function has_existing_schema(): bool {
		$detectors = array(
			'wpseo'        => has_action( 'wpseo_head' ),
			'rank_math'    => class_exists( '\RankMath' ),
			'seopress'     => class_exists( '\SEOPress' ),
			'all_in_one'   => class_exists( '\AIOSEO\Plugin\AIOSEO' ),
			'wc_structured' => get_option( 'woocommerce_enable_structured_data' ),
		);

		foreach ( $detectors as $name => $detected ) {
			if ( $detected ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Strip HTML, decode entities, and collapse whitespace (incl. \r\n and
	 * non-breaking spaces) so the schema.org description is clean plain text.
	 */
	private function normalize_text( string $html ): string {
		$text = wp_strip_all_tags( $html );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );

		return trim( (string) $text );
	}

	/**
	 * @param \WC_Product $product
	 * @return array<string, mixed>
	 */
	private function build_schema( \WC_Product $product ): array {
		$schema = array(
			'@context'    => 'https://schema.org',
			'@type'       => 'Product',
			'@id'         => get_permalink( $product->get_id() ) . '#product',
			'name'        => $product->get_name(),
			'description' => $this->normalize_text( $product->get_description() ),
			'sku'         => $product->get_sku(),
			'url'         => get_permalink( $product->get_id() ),
		);

		$image_id = $product->get_image_id();
		if ( $image_id ) {
			$img_url = wp_get_attachment_url( $image_id );
			if ( $img_url ) {
				$schema['image'] = $img_url;
			}
		}

		$price = $product->get_price();
		if ( '' !== $price && null !== $price ) {
			$schema['offers'] = array(
				'@type'         => 'Offer',
				'price'         => (string) $price,
				'priceCurrency' => get_woocommerce_currency(),
				'availability'  => $product->is_in_stock()
					? 'https://schema.org/InStock'
					: 'https://schema.org/OutOfStock',
				'url' => get_permalink( $product->get_id() ),
			);
		}

		$categories = get_the_terms( $product->get_id(), 'product_cat' );
		if ( is_array( $categories ) && ! empty( $categories ) ) {
			$schema['category'] = $categories[0]->name;
		}

		$reviews_allowed = 'yes' === get_option( 'woocommerce_enable_reviews' );
		$rating_count    = $product->get_rating_count();
		if ( $reviews_allowed && $rating_count > 0 ) {
			$schema['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => (string) $product->get_average_rating(),
				'reviewCount' => (string) $rating_count,
			);
		}

		return $schema;
	}
}
