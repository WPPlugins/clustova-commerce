<?php
/**
 * Rule-based GEO HealthScorer — deterministic, no LLM.
 *
 * Flags thin descriptions, missing attributes, incomplete schema.
 * Read-only score from 0-100. Phase 1 is free, rule-based only.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Geo;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Support\Logger;

final class HealthScorer {

	private Logger $logger;

	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * @param int $product_id
	 * @return array<string, mixed>
	 */
	public function score_product( int $product_id ): array {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return $this->empty_result( $product_id, 'Product not found' );
		}

		$settings = get_option( 'clustova_health_score_settings', array() );
		$min_desc = absint( $settings['min_description_length'] ?? 50 );

		$checks    = array();
		$issues    = array();
		$max_score = 0;

		$desc_check = $this->check_description( $product, $min_desc );
		$checks[]   = $desc_check;
		$max_score += $desc_check['max_points'];
		if ( ! empty( $desc_check['issues'] ) ) {
			$issues = array_merge( $issues, $desc_check['issues'] );
		}

		$img_check = $this->check_images( $product );
		$checks[]  = $img_check;
		$max_score += $img_check['max_points'];
		if ( ! empty( $img_check['issues'] ) ) {
			$issues = array_merge( $issues, $img_check['issues'] );
		}

		$attr_check = $this->check_attributes( $product );
		$checks[]   = $attr_check;
		$max_score += $attr_check['max_points'];
		if ( ! empty( $attr_check['issues'] ) ) {
			$issues = array_merge( $issues, $attr_check['issues'] );
		}

		$price_check = $this->check_price( $product );
		$checks[]    = $price_check;
		$max_score  += $price_check['max_points'];
		if ( ! empty( $price_check['issues'] ) ) {
			$issues = array_merge( $issues, $price_check['issues'] );
		}

		$sku_check = $this->check_sku( $product );
		$checks[]  = $sku_check;
		$max_score += $sku_check['max_points'];
		if ( ! empty( $sku_check['issues'] ) ) {
			$issues = array_merge( $issues, $sku_check['issues'] );
		}

		$cat_check = $this->check_categories( $product );
		$checks[]  = $cat_check;
		$max_score += $cat_check['max_points'];
		if ( ! empty( $cat_check['issues'] ) ) {
			$issues = array_merge( $issues, $cat_check['issues'] );
		}

		$score = 0;
		foreach ( $checks as $check ) {
			$score += $check['score'];
		}

		$percentage = $max_score > 0 ? round( ( $score / $max_score ) * 100, 1 ) : 0;

		return array(
			'product_id' => $product_id,
			'score'      => $score,
			'max_score'  => $max_score,
			'percentage' => $percentage,
			'issues'     => $issues,
			'checks'     => $checks,
			'grade'      => $this->grade( $percentage ),
		);
	}

	/**
	 * @param int $limit
	 * @return array<int, array<string, mixed>>
	 */
	public function score_all_products( int $limit = 100 ): array {
		$results = array();

		$query = new \WC_Product_Query(
			array(
				'limit'  => $limit,
				'status' => 'publish',
			)
		);

		foreach ( $query->get_products() as $product ) {
			if ( $product instanceof \WC_Product ) {
				$results[] = $this->score_product( $product->get_id() );
			}
		}

		return $results;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function check_description( \WC_Product $product, int $min_length ): array {
		$desc       = wp_strip_all_tags( (string) $product->get_description() );
		$short_desc = wp_strip_all_tags( (string) $product->get_short_description() );
		$combined   = trim( $desc . ' ' . $short_desc );
		$length     = mb_strlen( $combined );

		$issues = array();

		// Graded by length: AI agents need rich, attribute-dense copy. ~600+
		// chars scores full marks; shorter descriptions score proportionally
		// lower so thin copy is flagged for enrichment.
		$rich_target = 600;

		if ( '' === $desc && '' === $short_desc ) {
			$issues[] = __( 'Product has no description. AI agents rely on text to understand your product.', 'clustova-commerce' );
			$score = 0;
		} elseif ( $length < $min_length ) {
			$issues[] = sprintf(
				/* translators: 1: current length, 2: minimum recommended */
				__( 'Description is very short (%1$d chars). At least %2$d characters recommended for AI agents.', 'clustova-commerce' ),
				$length,
				$min_length
			);
			$score = (int) round( ( $length / max( 1, $min_length ) ) * 8 );
		} elseif ( $length < 150 ) {
			$issues[] = __( 'Description is thin. Add more detail and product attributes so AI agents can match it to shopper queries.', 'clustova-commerce' );
			$score = 12;
		} elseif ( $length < 300 ) {
			$issues[] = __( 'Description could be richer. Aim for attribute-dense copy (materials, dimensions, use cases).', 'clustova-commerce' );
			$score = 18;
		} elseif ( $length < $rich_target ) {
			$score = 24;
		} else {
			$score = 30;
		}

		return array(
			'name'       => 'description',
			'score'      => $score,
			'max_points' => 30,
			'issues'     => $issues,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function check_images( \WC_Product $product ): array {
		$image_id = $product->get_image_id();
		$gallery  = $product->get_gallery_image_ids();
		$total    = ( $image_id ? 1 : 0 ) + count( $gallery );

		$issues = array();
		$score  = 20;

		if ( $total === 0 ) {
			$issues[] = __( 'Product has no images. Images improve AI agent understanding and purchase likelihood.', 'clustova-commerce' );
			$score = 0;
		} elseif ( $total === 1 ) {
			$issues[] = __( 'Only one image. Multiple images help AI agents describe your product accurately.', 'clustova-commerce' );
			$score = 10;
		}

		return array(
			'name'       => 'images',
			'score'      => $score,
			'max_points' => 20,
			'issues'     => $issues,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function check_attributes( \WC_Product $product ): array {
		$attributes = $product->get_attributes();
		$total      = count( $attributes );

		$issues = array();
		$score  = 20;

		if ( $total === 0 ) {
			$issues[] = __( 'No product attributes. Attributes help AI agents match products to customer queries.', 'clustova-commerce' );
			$score = 0;
		} elseif ( $total < 3 ) {
			$issues[] = __( 'Few attributes. More attributes improve discoverability by AI agents.', 'clustova-commerce' );
			$score = 10;
		}

		return array(
			'name'       => 'attributes',
			'score'      => $score,
			'max_points' => 20,
			'issues'     => $issues,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function check_price( \WC_Product $product ): array {
		$price  = $product->get_price();
		$issues = array();
		$score  = 15;

		if ( '' === $price || null === $price || (float) $price <= 0 ) {
			$issues[] = __( 'Product has no price set. AI agents cannot surface products without prices.', 'clustova-commerce' );
			$score = 0;
		}

		return array(
			'name'       => 'price',
			'score'      => $score,
			'max_points' => 15,
			'issues'     => $issues,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function check_sku( \WC_Product $product ): array {
		$sku    = $product->get_sku();
		$issues = array();
		$score  = 5;

		if ( '' === $sku ) {
			$issues[] = __( 'No SKU set. SKUs help AI agents uniquely identify your products across platforms.', 'clustova-commerce' );
			$score = 0;
		}

		return array(
			'name'       => 'sku',
			'score'      => $score,
			'max_points' => 5,
			'issues'     => $issues,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function check_categories( \WC_Product $product ): array {
		$terms  = get_the_terms( $product->get_id(), 'product_cat' );
		$count  = is_array( $terms ) ? count( $terms ) : 0;
		$issues = array();
		$score  = 10;

		if ( $count === 0 ) {
			$issues[] = __( 'No categories assigned. Categories help AI agents browse and recommend your products.', 'clustova-commerce' );
			$score = 0;
		}

		return array(
			'name'       => 'categories',
			'score'      => $score,
			'max_points' => 10,
			'issues'     => $issues,
		);
	}

	private function grade( float $percentage ): string {
		if ( $percentage >= 90 ) {
			return 'A';
		}
		if ( $percentage >= 75 ) {
			return 'B';
		}
		if ( $percentage >= 50 ) {
			return 'C';
		}
		if ( $percentage >= 25 ) {
			return 'D';
		}
		return 'F';
	}

	/**
	 * @return array<string, mixed>
	 */
	private function empty_result( int $product_id, string $error ): array {
		return array(
			'product_id' => $product_id,
			'score'      => 0,
			'max_score'  => 100,
			'percentage' => 0,
			'issues'     => array( $error ),
			'checks'     => array(),
			'grade'      => 'F',
		);
	}
}
