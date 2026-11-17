<?php
/**
 * ChatGPT product feed settings: defaults, sanitisation, and the store-level
 * context handed to the feed adapter.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\ProductFeed;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class FeedSettings {

	public const OPTION = 'clustova_chatgpt_feed_settings';

	/** Fallback market when neither the settings nor WooCommerce name a valid country. */
	public const FALLBACK_COUNTRY = 'US';

	/** Refresh interval keys => seconds. */
	public const INTERVALS = array(
		'hourly'       => 3600,
		'six_hours'    => 21600,
		'twelve_hours' => 43200,
		'daily'        => 86400,
	);

	private const CONDITIONS = array( 'new', 'refurbished', 'used' );

	/**
	 * Stored defaults. Empty values mean "derive from the store at runtime"
	 * (site title, WooCommerce base country, refund/returns page). An empty
	 * target-country list means "the store country", never "worldwide".
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'              => true,
			'item_id_source'       => 'id',
			'seller_name'          => '',
			'default_brand'        => '',
			'target_countries'     => array(),
			'store_country'        => '',
			'condition'            => 'new',
			'include_out_of_stock' => true,
			'accepts_returns'      => '',
			'return_days'          => 0,
			'return_policy_url'    => '',
			'shipping_price'       => '',
			'include_dimensions'   => false,
			'refresh_interval'     => 'twelve_hours',
		);
	}

	/**
	 * @param mixed $input Raw option value (form submission or programmatic update).
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		$defaults = self::defaults();
		if ( ! is_array( $input ) ) {
			return $defaults;
		}

		$countries = array();
		foreach ( (array) ( $input['target_countries'] ?? array() ) as $country ) {
			$country = strtoupper( sanitize_key( (string) $country ) );
			if ( self::is_country_code( $country ) && ! in_array( $country, $countries, true ) ) {
				$countries[] = $country;
			}
		}

		$store_country = strtoupper( sanitize_key( (string) ( $input['store_country'] ?? '' ) ) );

		$shipping = trim( str_replace( ',', '.', sanitize_text_field( (string) ( $input['shipping_price'] ?? '' ) ) ) );
		if ( '' !== $shipping && ( ! is_numeric( $shipping ) || (float) $shipping < 0 ) ) {
			$shipping = '';
		}

		$item_id_source  = (string) ( $input['item_id_source'] ?? 'id' );
		$condition       = (string) ( $input['condition'] ?? 'new' );
		$accepts_returns = (string) ( $input['accepts_returns'] ?? '' );
		$interval        = (string) ( $input['refresh_interval'] ?? $defaults['refresh_interval'] );

		return array(
			'enabled'              => ! empty( $input['enabled'] ),
			'item_id_source'       => in_array( $item_id_source, array( 'id', 'sku' ), true ) ? $item_id_source : 'id',
			'seller_name'          => sanitize_text_field( (string) ( $input['seller_name'] ?? '' ) ),
			'default_brand'        => sanitize_text_field( (string) ( $input['default_brand'] ?? '' ) ),
			'target_countries'     => $countries,
			'store_country'        => self::is_country_code( $store_country ) ? $store_country : '',
			'condition'            => in_array( $condition, self::CONDITIONS, true ) ? $condition : 'new',
			'include_out_of_stock' => ! empty( $input['include_out_of_stock'] ),
			'accepts_returns'      => in_array( $accepts_returns, array( '', 'yes', 'no' ), true ) ? $accepts_returns : '',
			'return_days'          => min( 3650, max( 0, (int) ( $input['return_days'] ?? 0 ) ) ),
			'return_policy_url'    => esc_url_raw( trim( (string) ( $input['return_policy_url'] ?? '' ) ) ),
			'shipping_price'       => '' === $shipping ? '' : (string) (float) $shipping,
			'include_dimensions'   => ! empty( $input['include_dimensions'] ),
			'refresh_interval'     => isset( self::INTERVALS[ $interval ] ) ? $interval : $defaults['refresh_interval'],
		);
	}

	/**
	 * Saved settings merged over defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	public static function is_enabled(): bool {
		return ! empty( self::get()['enabled'] );
	}

	public static function interval_seconds(): int {
		$interval = (string) self::get()['refresh_interval'];
		return self::INTERVALS[ $interval ] ?? self::INTERVALS['twelve_hours'];
	}

	public static function site_name(): string {
		return trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	/**
	 * Countries a feed may target, as WooCommerce lists them (code => name).
	 *
	 * Business Hub checks each row's target_countries against the countries
	 * configured for that feed, which can be any market OpenAI has enabled, so
	 * the plugin accepts every ISO 3166-1 alpha-2 code rather than a fixed list.
	 * Empty when WooCommerce is not loaded.
	 *
	 * @return array<string, string>
	 */
	public static function country_names(): array {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->countries ) || ! is_object( $wc->countries ) ) {
			return array();
		}
		$names = $wc->countries->get_countries();
		return is_array( $names ) ? $names : array();
	}

	/**
	 * Whether a value is an uppercase ISO 3166-1 alpha-2 code (and, when
	 * WooCommerce is loaded, one of its countries).
	 */
	public static function is_country_code( string $code ): bool {
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $code ) ) {
			return false;
		}
		$names = self::country_names();
		return empty( $names ) || isset( $names[ $code ] );
	}

	/**
	 * WooCommerce store base country ('' when unavailable or invalid).
	 */
	public static function base_country(): string {
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->countries ) || ! is_object( $wc->countries ) ) {
			return '';
		}
		$base = strtoupper( (string) $wc->countries->get_base_country() );
		return self::is_country_code( $base ) ? $base : '';
	}

	/**
	 * Effective store country: saved value, else the WooCommerce base
	 * country, else US.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function effective_store_country( array $settings ): string {
		$saved = (string) ( $settings['store_country'] ?? '' );
		if ( self::is_country_code( $saved ) ) {
			return $saved;
		}

		$base = self::base_country();
		return '' !== $base ? $base : self::FALLBACK_COUNTRY;
	}

	/**
	 * Effective target countries: the saved list, else the store country.
	 *
	 * @param array<string, mixed> $settings
	 * @return string[]
	 */
	public static function effective_target_countries( array $settings ): array {
		$countries = array();
		foreach ( (array) ( $settings['target_countries'] ?? array() ) as $country ) {
			$country = strtoupper( (string) $country );
			if ( self::is_country_code( $country ) && ! in_array( $country, $countries, true ) ) {
				$countries[] = $country;
			}
		}
		return empty( $countries ) ? array( self::effective_store_country( $settings ) ) : $countries;
	}

	/**
	 * Store-level values passed to the file-feed adapter for every row.
	 *
	 * @return array<string, mixed>
	 */
	public static function context(): array {
		$settings    = self::get();
		$seller_name = '' !== $settings['seller_name'] ? (string) $settings['seller_name'] : self::site_name();

		return array(
			'item_id_source'     => (string) $settings['item_id_source'],
			'seller_name'        => $seller_name,
			'seller_url'         => home_url( '/' ),
			'default_brand'      => '' !== $settings['default_brand'] ? (string) $settings['default_brand'] : $seller_name,
			'target_countries'   => self::effective_target_countries( $settings ),
			'store_country'      => self::effective_store_country( $settings ),
			'default_condition'  => (string) $settings['condition'],
			'accepts_returns'    => (string) $settings['accepts_returns'],
			'return_days'        => (int) $settings['return_days'],
			'return_policy_url'  => '' !== $settings['return_policy_url']
				? (string) $settings['return_policy_url']
				: self::page_url( (int) get_option( 'woocommerce_refund_returns_page_id', 0 ) ),
			'shipping_price'     => '' === $settings['shipping_price'] ? null : (float) $settings['shipping_price'],
			'include_dimensions' => ! empty( $settings['include_dimensions'] ),
			'privacy_policy_url' => function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '',
			'terms_url'          => function_exists( 'wc_terms_and_conditions_page_id' )
				? self::page_url( (int) wc_terms_and_conditions_page_id() )
				: '',
		);
	}

	/**
	 * Permalink of a published page, or '' when the page is missing/unpublished.
	 */
	private static function page_url( int $page_id ): string {
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}
		$url = get_permalink( $page_id );
		return is_string( $url ) ? $url : '';
	}
}
