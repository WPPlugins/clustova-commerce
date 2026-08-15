<?php
/**
 * Normalised internal catalog model.
 *
 * All adapters consume this model. Protocol-specific shapes
 * never leak outside the Adapters directory.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class CatalogModel {

	public int $product_id;
	public string $name;
	public string $description;
	public string $permalink;
	public string $sku;
	public float $price;
	public string $currency;
	public string $availability;
	public int $stock_quantity;
	public array $images;
	public array $categories;
	public array $attributes;
	public array $variations;

	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct( array $data = array() ) {
		$this->product_id     = absint( $data['product_id'] ?? 0 );
		$this->name           = (string) ( $data['name'] ?? '' );
		$this->description    = (string) ( $data['description'] ?? '' );
		$this->permalink      = (string) ( $data['permalink'] ?? '' );
		$this->sku            = (string) ( $data['sku'] ?? '' );
		$this->price          = (float) ( $data['price'] ?? 0.0 );
		$this->currency       = (string) ( $data['currency'] ?? 'USD' );
		$this->availability   = (string) ( $data['availability'] ?? 'out_of_stock' );
		$this->stock_quantity = absint( $data['stock_quantity'] ?? 0 );
		$this->images         = (array) ( $data['images'] ?? array() );
		$this->categories     = (array) ( $data['categories'] ?? array() );
		$this->attributes     = (array) ( $data['attributes'] ?? array() );
		$this->variations     = (array) ( $data['variations'] ?? array() );
	}

	/**
	 * Normalize product copy for machine-readable feeds: strip HTML, decode
	 * entities (so "&nbsp;" and friends become real characters), and collapse
	 * every run of whitespace — including \r\n and non-breaking spaces — into a
	 * single space. AI agents consume this text, so it must be clean plain text.
	 */
	private static function normalize_text( string $html ): string {
		$text = wp_strip_all_tags( $html );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );

		return trim( (string) $text );
	}

	/**
	 * @param \WC_Product $product
	 */
	public static function from_wc_product( $product ): self {
		$images = array();
		$image_id = $product->get_image_id();
		if ( $image_id ) {
			$img_url = wp_get_attachment_url( $image_id );
			if ( $img_url ) {
				$images[] = $img_url;
			}
		}
		foreach ( $product->get_gallery_image_ids() as $gallery_id ) {
			$url = wp_get_attachment_url( $gallery_id );
			if ( $url ) {
				$images[] = $url;
			}
		}

		$category_names = array();
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$category_names[] = $term->name;
			}
		}

		$attributes = array();
		foreach ( $product->get_attributes() as $attr ) {
			if ( $attr->get_visible() || $attr->get_variation() ) {
				$options = $attr->get_options();
				$attributes[ $attr->get_name() ] = ! empty( $options ) ? $options : array();
			}
		}

		$stock_qty = $product->get_stock_quantity();
		if ( null === $stock_qty ) {
			$stock_qty = $product->get_stock_status() === 'instock' ? 999 : 0;
		}

		$variations = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_available_variations() as $variation_data ) {
				$var = array(
					'variation_id' => absint( $variation_data['variation_id'] ?? 0 ),
					'sku'          => (string) ( $variation_data['sku'] ?? '' ),
					'attributes'   => (array) ( $variation_data['attributes'] ?? array() ),
					'price'        => (float) ( $variation_data['display_price'] ?? 0.0 ),
					'availability' => $variation_data['is_in_stock'] ? 'in_stock' : 'out_of_stock',
				);
				$variations[] = $var;
			}
		}

		return new self(
			array(
				'product_id'     => $product->get_id(),
				'name'           => $product->get_name(),
				'description'    => self::normalize_text( $product->get_description() ),
				'permalink'      => get_permalink( $product->get_id() ),
				'sku'            => $product->get_sku(),
				'price'          => (float) $product->get_price(),
				'currency'       => get_woocommerce_currency(),
				'availability'   => $product->is_in_stock() ? 'in_stock' : 'out_of_stock',
				'stock_quantity' => (int) $stock_qty,
				'images'         => $images,
				'categories'     => $category_names,
				'attributes'     => $attributes,
				'variations'     => $variations,
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'product_id'     => $this->product_id,
			'name'           => $this->name,
			'description'    => $this->description,
			'permalink'      => $this->permalink,
			'sku'            => $this->sku,
			'price'          => $this->price,
			'currency'       => $this->currency,
			'availability'   => $this->availability,
			'stock_quantity' => $this->stock_quantity,
			'images'         => $this->images,
			'categories'     => $this->categories,
			'attributes'     => $this->attributes,
			'variations'     => $this->variations,
		);
	}
}
