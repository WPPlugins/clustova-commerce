<?php
/**
 * Builds normalised FeedItems from WooCommerce products.
 *
 * A simple product yields one item; a variable product yields one item per
 * enabled variation (its own price, stock, image, URL, and selected options).
 * Products are read exclusively through WooCommerce CRUD objects.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\ProductFeed;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class FeedItemFactory {

	/** Product/variation meta: "yes" removes the item from the ChatGPT feed. */
	public const META_EXCLUDE = '_clustova_chatgpt_exclude';

	/** Product meta: brand override. */
	public const META_BRAND = '_clustova_brand';

	/** Product/variation meta: manufacturer part number. */
	public const META_MPN = '_clustova_mpn';

	/** Product meta: condition override (new, refurbished, used). */
	public const META_CONDITION = '_clustova_condition';

	/** Brand taxonomies: WooCommerce core Brands first, then common brand plugins. */
	private const BRAND_TAXONOMIES = array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' );

	private const COLOR_NAMES    = array( 'color', 'colour', 'pa_color', 'pa_colour' );
	private const SIZE_NAMES     = array( 'size', 'pa_size' );
	private const MATERIAL_NAMES = array( 'material', 'pa_material' );

	private bool $include_out_of_stock;

	private string $currency;

	private bool $reviews_enabled;

	private string $weight_unit;

	private string $dimension_unit;

	private int $default_category;

	/** @var array<int, string> Category ID => path, memoised for the batch. */
	private array $category_paths = array();

	/**
	 * @param array<string, mixed> $settings FeedSettings::get() output.
	 */
	public function __construct( array $settings ) {
		$this->include_out_of_stock = ! empty( $settings['include_out_of_stock'] );
		$this->currency             = (string) get_woocommerce_currency();
		$this->reviews_enabled      = 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' );
		$this->weight_unit          = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		$this->dimension_unit       = (string) get_option( 'woocommerce_dimension_unit', 'cm' );
		$this->default_category     = (int) get_option( 'default_product_cat', 0 );
	}

	/**
	 * Product types that produce feed rows. Variable products contribute their variations.
	 *
	 * @return string[]
	 */
	public static function supported_types(): array {
		/**
		 * Filter the WooCommerce product types included in the ChatGPT product feed.
		 *
		 * Grouped and external/affiliate products are excluded by default: grouped
		 * parents are not purchasable themselves and external products are sold
		 * by another seller. A custom type must behave like a simple product.
		 *
		 * @param string[] $types Product type slugs.
		 */
		return (array) apply_filters( 'clustova/chatgpt/feed/product_types', array( 'simple', 'variable' ) );
	}

	/**
	 * @return FeedItem[]
	 */
	public function build( \WC_Product $product, FeedReport $report ): array {
		if ( 'publish' !== $product->get_status() ) {
			$report->exclude( 'not_published' );
			return array();
		}
		if ( '' !== (string) $product->get_post_password() ) {
			$report->exclude( 'password_protected' );
			return array();
		}
		if ( 'hidden' === $product->get_catalog_visibility() ) {
			$report->exclude( 'hidden_from_catalog' );
			return array();
		}
		if ( 'yes' === $product->get_meta( self::META_EXCLUDE ) ) {
			$report->exclude( 'excluded_manually' );
			return array();
		}
		if ( ! in_array( $product->get_type(), self::supported_types(), true ) ) {
			$report->exclude( 'unsupported_type' );
			return array();
		}

		$shared = $this->shared_data( $product );

		if ( ! $product->is_type( 'variable' ) ) {
			if ( ! $this->include_out_of_stock && 'outofstock' === $product->get_stock_status() ) {
				$report->exclude( 'out_of_stock' );
				return array();
			}
			return array( $this->build_item( $product, null, $shared ) );
		}

		$items = array();
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation instanceof \WC_Product_Variation ) {
				continue;
			}
			if ( 'publish' !== $variation->get_status() ) {
				$report->exclude( 'variation_disabled' );
				continue;
			}
			if ( 'yes' === $variation->get_meta( self::META_EXCLUDE ) ) {
				$report->exclude( 'excluded_manually' );
				continue;
			}
			if ( ! $this->include_out_of_stock && 'outofstock' === $variation->get_stock_status() ) {
				$report->exclude( 'out_of_stock' );
				continue;
			}
			$items[] = $this->build_item( $variation, $product, $shared );
		}

		return $items;
	}

	/**
	 * Data shared by a product and all of its variations.
	 *
	 * @return array<string, mixed>
	 */
	private function shared_data( \WC_Product $product ): array {
		$gallery = array();
		foreach ( $product->get_gallery_image_ids() as $image_id ) {
			$url = $this->image_url( (int) $image_id );
			if ( '' !== $url ) {
				$gallery[] = $url;
			}
		}

		$review_count   = null;
		$average_rating = null;
		if ( $this->reviews_enabled && $product->get_reviews_allowed() ) {
			$review_count   = (int) $product->get_review_count();
			$average_rating = (float) $product->get_average_rating();
		}

		$condition = (string) $product->get_meta( self::META_CONDITION );

		return array(
			'name'              => self::plain_text( $product->get_name() ),
			'description'       => self::plain_text( $product->get_description() ),
			'short_description' => self::plain_text( $product->get_short_description() ),
			'brand'             => $this->brand( $product ),
			'category_path'     => $this->category_path( $product ),
			'gallery'           => $gallery,
			'review_count'      => $review_count,
			'average_rating'    => $average_rating,
			'condition'         => in_array( $condition, array( 'new', 'refurbished', 'used' ), true ) ? $condition : '',
			'color'             => $this->single_attribute( $product, self::COLOR_NAMES ),
			'size'              => $this->single_attribute( $product, self::SIZE_NAMES ),
			'material'          => $this->single_attribute( $product, self::MATERIAL_NAMES ),
		);
	}

	/**
	 * @param \WC_Product          $item_product Simple product or variation.
	 * @param \WC_Product|null     $parent       Parent product for a variation.
	 * @param array<string, mixed> $shared       Output of shared_data().
	 */
	private function build_item( \WC_Product $item_product, ?\WC_Product $parent, array $shared ): FeedItem {
		$item             = new FeedItem();
		$item->product_id = $item_product->get_id();
		$item->sku        = (string) $item_product->get_sku( 'edit' );
		$item->name       = (string) $shared['name'];
		$item->url        = (string) $item_product->get_permalink();
		$item->currency   = $this->currency;

		$item->description       = (string) $shared['description'];
		$item->short_description = (string) $shared['short_description'];
		$item->brand             = (string) $shared['brand'];
		$item->category_path     = (string) $shared['category_path'];
		$item->review_count      = $shared['review_count'];
		$item->average_rating    = $shared['average_rating'];
		$item->condition         = (string) $shared['condition'];
		$item->color             = (string) $shared['color'];
		$item->size              = (string) $shared['size'];
		$item->material          = (string) $shared['material'];

		if ( null !== $parent ) {
			$item->parent_id  = $parent->get_id();
			$item->parent_sku = (string) $parent->get_sku( 'edit' );

			$own_description = self::plain_text( $item_product->get_description() );
			if ( '' !== $own_description ) {
				$item->description = $own_description;
			}

			$item->variant_options = $this->variant_options( $item_product, $parent );
			foreach ( $item->variant_options as $label => $value ) {
				$key = strtolower( (string) $label );
				if ( in_array( $key, self::COLOR_NAMES, true ) ) {
					$item->color = $value;
				} elseif ( in_array( $key, self::SIZE_NAMES, true ) ) {
					$item->size = $value;
				} elseif ( in_array( $key, self::MATERIAL_NAMES, true ) ) {
					$item->material = $value;
				}
			}
		}

		// Prices as shoppers see them (honours the "display prices in the shop" tax setting).
		$regular = (string) $item_product->get_regular_price();
		$active  = (string) $item_product->get_price();
		$sale    = $item_product->is_on_sale() ? (string) $item_product->get_sale_price() : '';

		if ( '' !== $regular ) {
			$item->regular_price = $this->display_price( $item_product, $regular );
		} elseif ( '' !== $active ) {
			$item->regular_price = $this->display_price( $item_product, $active );
		}
		if ( '' !== $sale ) {
			$item->sale_price = $this->display_price( $item_product, $sale );
		}

		$item->stock_status = (string) $item_product->get_stock_status();

		// A variation without its own image inherits the parent image in "view" context.
		$image_id = (int) $item_product->get_image_id();
		$gallery  = (array) $shared['gallery'];
		$main     = $image_id > 0 ? $this->image_url( $image_id ) : '';
		if ( '' === $main && ! empty( $gallery ) ) {
			$main = (string) array_shift( $gallery );
		}
		$item->image_url             = $main;
		$item->additional_image_urls = array_values( array_diff( $gallery, array( $main ) ) );

		$item->gtin = method_exists( $item_product, 'get_global_unique_id' )
			? (string) $item_product->get_global_unique_id( 'edit' )
			: '';
		$item->mpn  = trim( (string) $item_product->get_meta( self::META_MPN ) );

		$item->weight         = self::positive_float( $item_product->get_weight() );
		$item->length         = self::positive_float( $item_product->get_length() );
		$item->width          = self::positive_float( $item_product->get_width() );
		$item->height         = self::positive_float( $item_product->get_height() );
		$item->weight_unit    = $this->weight_unit;
		$item->dimension_unit = $this->dimension_unit;

		return $item;
	}

	/**
	 * Selected options of a variation: attribute label => term name / value.
	 * "Any" attributes (empty value) are omitted because they select nothing.
	 *
	 * @return array<string, string>
	 */
	private function variant_options( \WC_Product_Variation $variation, \WC_Product $parent ): array {
		$options = array();
		foreach ( $variation->get_variation_attributes( false ) as $attribute => $value ) {
			$value = (string) $value;
			if ( '' === $value ) {
				continue;
			}

			$label = self::plain_text( wc_attribute_label( (string) $attribute, $parent ) );
			if ( taxonomy_exists( (string) $attribute ) ) {
				$term  = get_term_by( 'slug', $value, (string) $attribute );
				$value = $term instanceof \WP_Term ? $term->name : $value;
			}

			$value = self::plain_text( $value );
			if ( '' !== $label && '' !== $value ) {
				$options[ $label ] = $value;
			}
		}
		return $options;
	}

	private function brand( \WC_Product $product ): string {
		$override = self::plain_text( (string) $product->get_meta( self::META_BRAND ) );
		if ( '' !== $override ) {
			return $override;
		}

		foreach ( self::BRAND_TAXONOMIES as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$terms = get_the_terms( $product->get_id(), $taxonomy );
			if ( is_array( $terms ) && ! empty( $terms ) && $terms[0] instanceof \WP_Term ) {
				return self::plain_text( $terms[0]->name );
			}
		}

		foreach ( array( 'pa_brand', 'brand' ) as $attribute ) {
			$value = (string) $product->get_attribute( $attribute );
			if ( '' !== $value ) {
				$first = explode( ',', $value )[0];
				return self::plain_text( $first );
			}
		}

		return '';
	}

	/**
	 * A product attribute with exactly one value, e.g. a simple product's colour.
	 *
	 * @param string[] $names Accepted attribute names/slugs (lowercase).
	 */
	private function single_attribute( \WC_Product $product, array $names ): string {
		foreach ( $product->get_attributes() as $key => $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute ) {
				continue;
			}
			$name  = strtolower( (string) $attribute->get_name() );
			$label = strtolower( self::plain_text( wc_attribute_label( $attribute->get_name(), $product ) ) );
			if ( ! in_array( $name, $names, true ) && ! in_array( $label, $names, true ) ) {
				continue;
			}

			$value = (string) $product->get_attribute( (string) $key );
			if ( '' !== $value && false === strpos( $value, ',' ) ) {
				return self::plain_text( $value );
			}
		}
		return '';
	}

	/**
	 * Category path from broad to specific, e.g. "Clothing > Shoes > Trail".
	 * Prefers the SEO plugin's primary category, else the deepest category.
	 */
	private function category_path( \WC_Product $product ): string {
		$ids = array_map( 'intval', $product->get_category_ids() );
		if ( count( $ids ) > 1 ) {
			$ids = array_values( array_diff( $ids, array( $this->default_category ) ) );
		}
		if ( empty( $ids ) ) {
			return '';
		}

		$chosen = 0;
		foreach ( array( '_yoast_wpseo_primary_product_cat', 'rank_math_primary_product_cat' ) as $meta_key ) {
			$primary = (int) $product->get_meta( $meta_key );
			if ( $primary > 0 && in_array( $primary, $ids, true ) ) {
				$chosen = $primary;
				break;
			}
		}

		if ( 0 === $chosen ) {
			$depth = -1;
			foreach ( $ids as $id ) {
				$ancestors = count( get_ancestors( $id, 'product_cat', 'taxonomy' ) );
				if ( $ancestors > $depth ) {
					$depth  = $ancestors;
					$chosen = $id;
				}
			}
		}

		// The default "Uncategorized" category carries no meaning for shoppers.
		if ( $chosen === $this->default_category ) {
			return '';
		}

		if ( ! isset( $this->category_paths[ $chosen ] ) ) {
			$names = array();
			foreach ( array_merge( array_reverse( get_ancestors( $chosen, 'product_cat', 'taxonomy' ) ), array( $chosen ) ) as $term_id ) {
				$term = get_term( (int) $term_id, 'product_cat' );
				if ( $term instanceof \WP_Term ) {
					$names[] = str_replace( '>', '-', self::plain_text( $term->name ) );
				}
			}
			$this->category_paths[ $chosen ] = implode( ' > ', $names );
		}

		return $this->category_paths[ $chosen ];
	}

	private function display_price( \WC_Product $product, string $price ): float {
		return (float) wc_get_price_to_display(
			$product,
			array(
				'price' => (float) $price,
				'qty'   => 1,
			)
		);
	}

	private function image_url( int $attachment_id ): string {
		$url = wp_get_attachment_image_url( $attachment_id, 'full' );
		if ( ! is_string( $url ) || '' === $url ) {
			$url = wp_get_attachment_url( $attachment_id );
		}
		return is_string( $url ) ? $url : '';
	}

	/**
	 * @param mixed $value
	 */
	private static function positive_float( $value ): ?float {
		if ( '' === $value || null === $value || ! is_numeric( $value ) ) {
			return null;
		}
		$number = (float) $value;
		return $number > 0 ? $number : null;
	}

	/**
	 * Plain text for machine-readable feeds: no shortcodes, tags, or entities,
	 * and every whitespace run (including non-breaking spaces) collapsed.
	 */
	private static function plain_text( string $html ): string {
		$text = wp_strip_all_tags( strip_shortcodes( $html ) );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );

		return trim( (string) $text );
	}
}
