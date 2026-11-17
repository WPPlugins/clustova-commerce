<?php
/**
 * Normalised, protocol-agnostic purchasable item.
 *
 * One FeedItem represents exactly one purchasable row: a simple product or a
 * single variation of a variable product. It carries raw store data only —
 * protocol formatting (money strings, enum names, column layout) belongs to a
 * file-feed adapter such as OpenAiProductFeedAdapter.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\ProductFeed;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class FeedItem {

	/** WooCommerce product or variation ID. */
	public int $product_id = 0;

	/** Parent product ID for a variation; 0 for a standalone product. */
	public int $parent_id = 0;

	/** The item's own SKU (a variation's SKU without inheritance). */
	public string $sku = '';

	/** The parent product's SKU (variations only). */
	public string $parent_sku = '';

	/** Base product name, without variant options. */
	public string $name = '';

	/**
	 * Selected variant options: attribute label => selected value.
	 *
	 * @var array<string, string>
	 */
	public array $variant_options = array();

	/** Plain-text description (already stripped of HTML). */
	public string $description = '';

	/** Plain-text short description (fallback when description is empty). */
	public string $short_description = '';

	/** Product page URL (variation URLs carry the selected attributes). */
	public string $url = '';

	/** Brand found on the product; empty when none was found. */
	public string $brand = '';

	/** Main image URL for this item. */
	public string $image_url = '';

	/** @var string[] Additional image URLs. */
	public array $additional_image_urls = array();

	/** ISO 4217 currency code. */
	public string $currency = '';

	/** Regular price as displayed to shoppers; null when not set. */
	public ?float $regular_price = null;

	/** Sale price as displayed to shoppers; null when not on sale. */
	public ?float $sale_price = null;

	/** WooCommerce stock status: instock, outofstock, onbackorder, or a custom value. */
	public string $stock_status = '';

	/** Category path from broad to specific, e.g. "Apparel > Shoes". */
	public string $category_path = '';

	public string $color = '';

	public string $size = '';

	public string $material = '';

	/** Assigned GTIN/UPC/EAN/ISBN as entered by the merchant (unvalidated). */
	public string $gtin = '';

	public string $mpn = '';

	/** Per-product condition override: '', new, refurbished, or used. */
	public string $condition = '';

	/** Positive weight in $weight_unit; null when unknown. */
	public ?float $weight = null;

	/** WooCommerce weight unit: kg, g, lbs, oz. */
	public string $weight_unit = '';

	public ?float $length = null;

	public ?float $width = null;

	public ?float $height = null;

	/** WooCommerce dimension unit: m, cm, mm, in, yd. */
	public string $dimension_unit = '';

	/** Approved product review count; null when reviews are disabled. */
	public ?int $review_count = null;

	/** Average product rating 0–5; null when unknown. */
	public ?float $average_rating = null;

	/**
	 * @param array<string, mixed> $data Property values keyed by property name.
	 */
	public static function from_array( array $data ): self {
		$item = new self();
		foreach ( $data as $key => $value ) {
			if ( property_exists( $item, $key ) ) {
				$item->{$key} = $value;
			}
		}
		return $item;
	}

	public function is_variation(): bool {
		return $this->parent_id > 0;
	}
}
