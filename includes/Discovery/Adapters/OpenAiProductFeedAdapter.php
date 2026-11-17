<?php
/**
 * OpenAI product feed adapter (ChatGPT Business Hub "hosted URL" upload).
 *
 * Converts one normalised FeedItem into one row of the OpenAI product feed
 * file-upload schema: one row per purchasable item or variation.
 *
 * // SPEC (reviewed 2026-11-17): https://developers.openai.com/commerce/specs/file-upload/products
 *    Required on every row: item_id, title, description, url, brand,
 *    seller_name, image_url, availability, price, target_countries,
 *    store_country. Money is "amount CURRENCY" (e.g. "79.99 USD") with the
 *    currency's ISO 4217 minor-unit precision. Variants share group_id, set
 *    listing_has_variations=true and carry variant_dict. Search eligibility
 *    defaults to true; checkout requires a separately enabled integration,
 *    so is_eligible_checkout is never emitted. The standard upload targets
 *    the US; CA and MX are the other values the shared format represents.
 *    Delivery is a full snapshot by manual upload, hosted HTTPS URL, or SFTP:
 *    https://developers.openai.com/commerce/guides/submit-product-feeds
 *
 * This class is deliberately free of WordPress calls so it stays unit-testable
 * and deterministic; store lookups happen in FeedItemFactory / FeedSettings.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\Adapters;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\ProductFeed\FeedItem;

final class OpenAiProductFeedAdapter implements FileFeedAdapterInterface {

	public const TITLE_MAX_CHARS       = 150;
	public const DESCRIPTION_MAX_CHARS = 5000;
	public const MAX_ADDITIONAL_IMAGES = 20;

	/**
	 * Market used only when the context names no valid country.
	 *
	 * SPEC: target_countries takes ISO 3166-1 alpha-2 codes "configured for
	 * your feed" and Business Hub validates rows against that configuration,
	 * so any well-formed code is passed through rather than a fixed list.
	 */
	public const FALLBACK_COUNTRY = 'US';

	/**
	 * Column order for CSV output. Every key a row may contain appears here.
	 */
	private const COLUMNS = array(
		'item_id',
		'title',
		'description',
		'url',
		'brand',
		'seller_name',
		'image_url',
		'availability',
		'price',
		'sale_price',
		'target_countries',
		'store_country',
		'is_eligible_search',
		'group_id',
		'listing_has_variations',
		'variant_dict',
		'gtin',
		'mpn',
		'condition',
		'product_category',
		'color',
		'size',
		'material',
		'dimensions',
		'weight',
		'item_weight_unit',
		'additional_image_urls',
		'seller_url',
		'shipping_price',
		'accepts_returns',
		'return_deadline_in_days',
		'return_policy',
		'review_count',
		'star_rating',
		'seller_privacy_policy',
		'seller_tos',
	);

	/** ISO 4217 currencies with no minor unit. */
	private const ZERO_DECIMAL_CURRENCIES = array(
		'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG',
		'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
	);

	/** ISO 4217 currencies with three minor-unit digits. */
	private const THREE_DECIMAL_CURRENCIES = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );

	private const AVAILABILITY_MAP = array(
		'instock'     => 'in_stock',
		'outofstock'  => 'out_of_stock',
		'onbackorder' => 'backorder',
	);

	private const CONDITIONS = array( 'new', 'refurbished', 'used' );

	private const WEIGHT_UNITS = array(
		'kg'  => 'kg',
		'g'   => 'g',
		'lbs' => 'lb',
		'lb'  => 'lb',
		'oz'  => 'oz',
	);

	private const DIMENSION_UNITS = array( 'in', 'cm', 'ft', 'm', 'mm' );

	public function get_format_name(): string {
		return 'openai-product-feed';
	}

	public function get_spec_version(): string {
		return 'openai-product-feed-2026-11-17';
	}

	/**
	 * @return string[]
	 */
	public function get_columns(): array {
		return self::COLUMNS;
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array{row: array<string, mixed>|null, skip: string|null, warnings: string[]}
	 */
	public function convert_item( FeedItem $item, array $context ): array {
		$warnings = array();

		// ── Required fields ────────────────────────────────────────────
		$name = trim( $item->name );
		if ( '' === $name ) {
			return self::skipped( 'missing_title' );
		}

		$url = self::valid_url( $item->url );
		if ( '' === $url ) {
			return self::skipped( 'missing_url' );
		}

		$image_url = self::valid_url( $item->image_url );
		if ( '' === $image_url ) {
			return self::skipped( 'missing_image' );
		}

		// Any ISO 4217 code: Business Hub checks it against the feed's configured currency.
		$currency = strtoupper( trim( $item->currency ) );
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return self::skipped( 'missing_currency' );
		}

		$store_country = self::store_country( (string) ( $context['store_country'] ?? '' ) );

		$regular = ( null !== $item->regular_price && $item->regular_price > 0 ) ? $item->regular_price : null;
		$sale    = ( null !== $item->sale_price && $item->sale_price > 0 ) ? $item->sale_price : null;
		if ( null === $regular ) {
			// No regular price but an active sale price: the sale price is the
			// only payable amount, so it becomes the regular price.
			$regular = $sale;
			$sale    = null;
		}
		if ( null === $regular ) {
			return self::skipped( 'missing_price' );
		}

		$seller_name = trim( (string) ( $context['seller_name'] ?? '' ) );
		if ( '' === $seller_name ) {
			return self::skipped( 'missing_seller_name' );
		}

		$brand = trim( $item->brand );
		if ( '' === $brand ) {
			$brand = trim( (string) ( $context['default_brand'] ?? '' ) );
			if ( '' === $brand ) {
				return self::skipped( 'missing_brand' );
			}
			$warnings[] = 'brand_fallback';
		}

		$title = self::build_title( $name, $item->variant_options );
		if ( self::str_length( $title ) > self::TITLE_MAX_CHARS ) {
			$title      = self::truncate( $title, self::TITLE_MAX_CHARS );
			$warnings[] = 'title_truncated';
		}

		$description = trim( $item->description );
		if ( '' === $description ) {
			$description = trim( $item->short_description );
		}
		if ( '' === $description ) {
			$description = $title;
			$warnings[]  = 'description_missing';
		}
		if ( self::str_length( $description ) > self::DESCRIPTION_MAX_CHARS ) {
			$description = self::truncate( $description, self::DESCRIPTION_MAX_CHARS );
			$warnings[]  = 'description_truncated';
		}

		$item_id_source = (string) ( $context['item_id_source'] ?? 'id' );
		$item_id        = ( 'sku' === $item_id_source && '' !== trim( $item->sku ) )
			? trim( $item->sku )
			: (string) $item->product_id;

		$row = array(
			'item_id'            => $item_id,
			'title'              => $title,
			'description'        => $description,
			'url'                => $url,
			'brand'              => $brand,
			'seller_name'        => $seller_name,
			'image_url'          => $image_url,
			'availability'       => self::map_availability( $item->stock_status ),
			'price'              => self::format_money( $regular, $currency ),
			'target_countries'   => self::target_countries( $context['target_countries'] ?? array(), $store_country ),
			'store_country'      => $store_country,
			'is_eligible_search' => true,
		);

		if ( null !== $sale && $sale < $regular ) {
			$row['sale_price'] = self::format_money( $sale, $currency );
		}

		// ── Variants ───────────────────────────────────────────────────
		if ( $item->is_variation() ) {
			$group_id = ( 'sku' === $item_id_source && '' !== trim( $item->parent_sku ) )
				? trim( $item->parent_sku )
				: (string) $item->parent_id;
			if ( $group_id === $item_id ) {
				// SPEC: group_id must differ from every item_id in the group.
				$group_id = 'group-' . $item->parent_id;
			}

			$row['group_id']               = $group_id;
			$row['listing_has_variations'] = true;

			$variant_dict = array();
			foreach ( $item->variant_options as $option => $value ) {
				$option = trim( (string) $option );
				$value  = trim( (string) $value );
				if ( '' !== $option && '' !== $value ) {
					$variant_dict[ $option ] = $value;
				}
			}
			if ( ! empty( $variant_dict ) ) {
				$row['variant_dict'] = $variant_dict;
			}
		}

		// ── Identifiers ────────────────────────────────────────────────
		if ( '' !== trim( $item->gtin ) ) {
			$gtin = self::normalize_gtin( $item->gtin );
			if ( '' !== $gtin ) {
				$row['gtin'] = $gtin;
			} else {
				$warnings[] = 'invalid_gtin';
			}
		}
		if ( '' !== trim( $item->mpn ) ) {
			$row['mpn'] = trim( $item->mpn );
		}

		// ── Item information ───────────────────────────────────────────
		$condition = '' !== $item->condition ? $item->condition : (string) ( $context['default_condition'] ?? 'new' );
		if ( in_array( $condition, self::CONDITIONS, true ) ) {
			$row['condition'] = $condition;
		}

		foreach ( array(
			'product_category' => $item->category_path,
			'color'            => $item->color,
			'size'             => $item->size,
			'material'         => $item->material,
		) as $key => $value ) {
			$value = trim( $value );
			if ( '' !== $value ) {
				$row[ $key ] = $value;
			}
		}

		if ( ! empty( $context['include_dimensions'] ) ) {
			$dimensions = self::build_dimensions( $item );
			if ( null !== $dimensions ) {
				$row['dimensions'] = $dimensions;
			}

			$weight_unit = self::WEIGHT_UNITS[ strtolower( $item->weight_unit ) ] ?? '';
			if ( null !== $item->weight && $item->weight > 0 && '' !== $weight_unit ) {
				$row['weight']           = self::format_decimal( $item->weight );
				$row['item_weight_unit'] = $weight_unit;
			}
		}

		// ── Media ──────────────────────────────────────────────────────
		$additional = array();
		foreach ( $item->additional_image_urls as $candidate ) {
			$candidate = self::valid_url( (string) $candidate );
			if ( '' === $candidate || $candidate === $image_url || in_array( $candidate, $additional, true ) ) {
				continue;
			}
			$additional[] = $candidate;
			if ( count( $additional ) >= self::MAX_ADDITIONAL_IMAGES ) {
				break;
			}
		}
		if ( ! empty( $additional ) ) {
			$row['additional_image_urls'] = $additional;
		}

		// ── Merchant, fulfillment, returns ─────────────────────────────
		$seller_url = self::valid_url( (string) ( $context['seller_url'] ?? '' ) );
		if ( '' !== $seller_url ) {
			$row['seller_url'] = $seller_url;
		}

		$shipping = $context['shipping_price'] ?? null;
		if ( null !== $shipping && is_numeric( $shipping ) && (float) $shipping >= 0 ) {
			$row['shipping_price'] = self::format_money( (float) $shipping, $currency );
		}

		$accepts_returns = (string) ( $context['accepts_returns'] ?? '' );
		if ( 'yes' === $accepts_returns ) {
			$row['accepts_returns'] = true;
			$return_days            = (int) ( $context['return_days'] ?? 0 );
			if ( $return_days > 0 ) {
				$row['return_deadline_in_days'] = $return_days;
			}
		} elseif ( 'no' === $accepts_returns ) {
			$row['accepts_returns'] = false;
		}

		$return_policy = self::valid_url( (string) ( $context['return_policy_url'] ?? '' ) );
		if ( '' !== $return_policy ) {
			$row['return_policy'] = $return_policy;
		}

		// ── Reviews ────────────────────────────────────────────────────
		if ( null !== $item->review_count ) {
			$count               = max( 0, $item->review_count );
			$row['review_count'] = $count;
			if ( $count > 0 && null !== $item->average_rating && $item->average_rating > 0 ) {
				$row['star_rating'] = number_format( min( 5.0, $item->average_rating ), 2, '.', '' );
			}
		}

		// ── Checkout-readiness links (harmless for discovery) ──────────
		$privacy = self::valid_url( (string) ( $context['privacy_policy_url'] ?? '' ) );
		if ( '' !== $privacy ) {
			$row['seller_privacy_policy'] = $privacy;
		}
		$terms = self::valid_url( (string) ( $context['terms_url'] ?? '' ) );
		if ( '' !== $terms ) {
			$row['seller_tos'] = $terms;
		}

		return array(
			'row'      => $row,
			'skip'     => null,
			'warnings' => $warnings,
		);
	}

	/**
	 * Format money as "amount CURRENCY" using the currency's minor-unit precision.
	 */
	public static function format_money( float $amount, string $currency ): string {
		$currency = strtoupper( $currency );
		$decimals = self::currency_decimals( $currency );

		return number_format( round( $amount, $decimals ), $decimals, '.', '' ) . ' ' . $currency;
	}

	public static function currency_decimals( string $currency ): int {
		$currency = strtoupper( $currency );
		if ( in_array( $currency, self::ZERO_DECIMAL_CURRENCIES, true ) ) {
			return 0;
		}
		if ( in_array( $currency, self::THREE_DECIMAL_CURRENCIES, true ) ) {
			return 3;
		}
		return 2;
	}

	/**
	 * Return a GTIN-8/12/13/14 with a valid check digit, or '' when invalid.
	 * Spaces and dashes typed by merchants are removed; leading zeros kept.
	 */
	public static function normalize_gtin( string $raw ): string {
		$digits = (string) preg_replace( '/[\s\-]+/', '', trim( $raw ) );
		if ( 1 !== preg_match( '/^\d+$/', $digits ) ) {
			return '';
		}
		if ( ! in_array( strlen( $digits ), array( 8, 12, 13, 14 ), true ) ) {
			return '';
		}

		$body   = substr( $digits, 0, -1 );
		$check  = (int) substr( $digits, -1 );
		$sum    = 0;
		$weight = 3;
		for ( $i = strlen( $body ) - 1; $i >= 0; $i-- ) {
			$sum   += (int) $body[ $i ] * $weight;
			$weight = 4 - $weight; // Alternate 3, 1, 3, 1 … from the right.
		}

		return ( ( 10 - ( $sum % 10 ) ) % 10 ) === $check ? $digits : '';
	}

	public static function map_availability( string $stock_status ): string {
		return self::AVAILABILITY_MAP[ $stock_status ] ?? 'unknown';
	}

	/**
	 * @param array<string, string> $options
	 */
	private static function build_title( string $name, array $options ): string {
		$values = array();
		foreach ( $options as $value ) {
			$value = trim( (string) $value );
			if ( '' === $value ) {
				continue;
			}
			// Skip a value the product name already states as a whole word,
			// e.g. "Blue Mug" + Blue (but not "Shirt" + S).
			$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $value, '/' ) . '(?![\p{L}\p{N}])/iu';
			if ( 1 !== preg_match( $pattern, $name ) ) {
				$values[] = $value;
			}
		}

		return empty( $values ) ? $name : $name . ' - ' . implode( ', ', $values );
	}

	/**
	 * @return array<string, string>|null
	 */
	private static function build_dimensions( FeedItem $item ): ?array {
		$unit = strtolower( $item->dimension_unit );
		if ( ! in_array( $unit, self::DIMENSION_UNITS, true ) ) {
			return null;
		}

		$axes = array();
		foreach ( array(
			'length' => $item->length,
			'width'  => $item->width,
			'height' => $item->height,
		) as $axis => $value ) {
			if ( null !== $value && $value > 0 ) {
				$axes[ $axis ] = self::format_decimal( $value );
			}
		}

		// SPEC: at least two positive axes plus a unit; never an empty object.
		if ( count( $axes ) < 2 ) {
			return null;
		}

		$axes['unit'] = $unit;
		return $axes;
	}

	/**
	 * @param mixed  $countries     Destination countries from the context.
	 * @param string $store_country Already-validated store country (the fallback market).
	 * @return string[]
	 */
	private static function target_countries( $countries, string $store_country ): array {
		$valid = array();
		foreach ( (array) $countries as $country ) {
			$country = strtoupper( trim( (string) $country ) );
			if ( self::is_country_code( $country ) && ! in_array( $country, $valid, true ) ) {
				$valid[] = $country;
			}
		}

		// SPEC: required; an empty list does not mean worldwide.
		return empty( $valid ) ? array( $store_country ) : $valid;
	}

	private static function store_country( string $country ): string {
		$country = strtoupper( trim( $country ) );
		return self::is_country_code( $country ) ? $country : self::FALLBACK_COUNTRY;
	}

	/**
	 * Well-formed ISO 3166-1 alpha-2 code (two uppercase letters).
	 */
	private static function is_country_code( string $country ): bool {
		return 1 === preg_match( '/^[A-Z]{2}$/', $country );
	}

	private static function valid_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || 1 !== preg_match( '#^https?://[^\s/$.?\#][^\s]*$#i', $url ) ) {
			return '';
		}
		return $url;
	}

	private static function format_decimal( float $value ): string {
		$formatted = rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
		return '' === $formatted ? '0' : $formatted;
	}

	private static function str_length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/**
	 * Truncate on a word boundary when one is reasonably close, appending an ellipsis.
	 */
	private static function truncate( string $text, int $max ): string {
		$limit = $max - 1; // Room for the ellipsis.
		$cut   = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit, 'UTF-8' ) : substr( $text, 0, $limit );
		$space = function_exists( 'mb_strrpos' ) ? mb_strrpos( $cut, ' ', 0, 'UTF-8' ) : strrpos( $cut, ' ' );

		if ( false !== $space && $space > (int) ( $limit * 0.6 ) ) {
			$cut = function_exists( 'mb_substr' ) ? mb_substr( $cut, 0, $space, 'UTF-8' ) : substr( $cut, 0, $space );
		}

		return rtrim( $cut, " \t\n\r\0\x0B,;:-" ) . '…';
	}

	/**
	 * @return array{row: null, skip: string, warnings: string[]}
	 */
	private static function skipped( string $reason ): array {
		return array(
			'row'      => null,
			'skip'     => $reason,
			'warnings' => array(),
		);
	}
}
