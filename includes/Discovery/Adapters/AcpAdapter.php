<?php
/**
 * ACP (Agent Commerce Protocol) feed adapter.
 *
 * Converts normalised CatalogModel to an ACP-style product feed JSON shape.
 *
 * // SPEC (reviewed 2026-06, see docs/SPEC-REVIEW.md): The live ACP spec
 *    (OpenAI/Stripe/Meta) uses DATED versions — latest 2026-04-17 — and its
 *    native feed is a PUSH/file-upload (gzip .jsonl/.csv/.xml that OpenAI
 *    ingests), not a served JSON endpoint. This adapter emits a discovery-PULL
 *    JSON feed. Per-product field names now match the live feed spec
 *    (item_id/title/brand/seller_name/seller_url/is_eligible_search/
 *    is_eligible_checkout, etc.) so that agents parsing ACP shapes recognise them.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\Adapters;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\CatalogModel;

final class AcpAdapter implements AdapterInterface {

	public function get_protocol_name(): string {
		return 'acp';
	}

	public function get_spec_version(): string {
		// SPEC: Targets ACP spec 2026-04-17 (latest reviewed). ACP uses dated
		// versions: 2025-09-29, 2025-12-12, 2026-01-16, 2026-01-30, 2026-04-17.
		return 'acp-2026-04-17';
	}

	/**
	 * @param CatalogModel[] $catalog
	 * @return array<string, mixed>
	 */
	public function convert( array $catalog ): array {
		$products = array();

		foreach ( $catalog as $item ) {
			if ( ! $item instanceof CatalogModel ) {
				continue;
			}

			$products[] = $this->convert_one( $item );
		}

		return array(
			'protocol'  => $this->get_protocol_name(),
			'version'   => $this->get_spec_version(),
			'generated' => gmdate( 'c' ),
			'store'     => array(
				'name'        => get_bloginfo( 'name' ),
				'url'         => home_url(),
				'currency'    => get_woocommerce_currency(),
				'description' => get_bloginfo( 'description' ),
			),
			'products'  => $products,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function convert_one( CatalogModel $item ): array {
		$variations = array();
		foreach ( $item->variations as $var ) {
			$variations[] = array(
				'id'           => (int) ( $var['variation_id'] ?? 0 ),
				'price'        => array(
					'amount'   => (int) round( (float) ( $var['price'] ?? 0 ) * 100 ),
					'currency' => $item->currency,
				),
				'attributes'   => (array) ( $var['attributes'] ?? array() ),
				'availability' => $var['availability'] ?? 'out_of_stock',
			);
		}

		$attr_flat = array();
		foreach ( $item->attributes as $name => $values ) {
			$attr_flat[] = array(
				'name'   => $name,
				'values' => is_array( $values ) ? $values : array( $values ),
			);
		}

		// Derive brand from product attributes: case-insensitive match for
		// "brand" or "pa_brand"; use the first value.
		$brand = '';
		foreach ( $item->attributes as $attr_name => $attr_values ) {
			$lower = strtolower( $attr_name );
			if ( $lower === 'brand' || $lower === 'pa_brand' ) {
				$brand = is_array( $attr_values ) && count( $attr_values ) > 0
					? (string) reset( $attr_values )
					: '';
				break;
			}
		}

		$images     = $item->images;
		$image_url  = ! empty( $images ) ? (string) $images[0] : '';
		$additional = array_slice( $images, 1 );

		$product = array(
			'item_id'               => (string) $item->product_id,
			'title'                 => $item->name,
			'description'           => $item->description,
			'url'                   => $item->permalink,
			'brand'                 => $brand,
			'image_url'             => $image_url,
			// SPEC: The live ACP spec refers to the gallery field as
			// additional_image_urls.
			'additional_image_urls' => $additional,
			// SPEC: The live feed may expect price as a decimal string;
			// we emit minor-units int for precision. Revisit when the
			// ingestion tooling is confirmed.
			'price'                 => array(
				'amount'   => (int) round( $item->price * 100 ),
				'currency' => $item->currency,
			),
			'availability'          => $item->availability,
			'stock'                 => $item->stock_quantity,
			'seller_name'           => get_bloginfo( 'name' ),
			'seller_url'            => home_url(),
			// Search is always eligible; delegated checkout is not implemented.
			'is_eligible_search'    => true,
			'is_eligible_checkout'  => false,
			'sku'                   => $item->sku,
			'categories'            => $item->categories,
			'attributes'            => $attr_flat,
			'variations'            => $variations,
		);

		// seller_privacy_policy is optional when checkout is false; include it
		// when the site has a privacy policy page. seller_tos is deliberately
		// omitted — WordPress has no canonical ToS page and a privacy policy
		// is not a terms-of-service document.
		if ( function_exists( 'get_privacy_policy_url' ) ) {
			$privacy_url = get_privacy_policy_url();
			if ( $privacy_url && is_string( $privacy_url ) && $privacy_url !== '' ) {
				$product['seller_privacy_policy'] = $privacy_url;
			}
		}

		return $product;
	}
}
