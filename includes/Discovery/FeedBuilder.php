<?php
/**
 * FeedBuilder: fetches products, normalises to CatalogModel,
 * passes through ProtocolManager for protocol-specific formatting,
 * and manages feed caching with event-driven invalidation.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class FeedBuilder {

	private ProtocolManager $protocol_manager;

	public function __construct( ProtocolManager $protocol_manager ) {
		$this->protocol_manager = $protocol_manager;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function build( string $protocol ): array {
		$config = wp_parse_args(
			get_option( 'clustova_feed_config', array() ),
			array(
				'max_products'    => 100,
				'cache_ttl'       => 3600,
				'enable_acp_feed' => true,
			)
		);

		if ( 'acp' === $protocol && empty( $config['enable_acp_feed'] ) ) {
			return array( 'error' => 'acp_feed_disabled' );
		}

		$cache_key = 'clustova_feed_' . $protocol;
		$cache_ttl = absint( $config['cache_ttl'] ?? 3600 );

		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$max_products = absint( $config['max_products'] ?? 100 );
		$catalog      = $this->fetch_catalog( $max_products );
		$feed         = $this->protocol_manager->generate_feed( $protocol, $catalog );

		if ( ! isset( $feed['error'] ) ) {
			set_transient( $cache_key, $feed, $cache_ttl );
		}

		return $feed;
	}

	/**
	 * Register hooks for cache invalidation.
	 */
	public function register_cache_hooks(): void {
		add_action( 'woocommerce_update_product', array( $this, 'invalidate_cache' ), 10 );
		add_action( 'woocommerce_new_product', array( $this, 'invalidate_cache' ), 10 );
		add_action( 'woocommerce_delete_product', array( $this, 'invalidate_cache' ), 10 );
		add_action( 'woocommerce_product_set_stock', array( $this, 'invalidate_cache' ), 10 );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'invalidate_cache' ), 10 );

		add_action( 'clustova/full_feed_rebuild', array( $this, 'invalidate_cache' ) );

		add_action( 'init', array( $this, 'schedule_recurring_rebuild' ) );
	}

	/**
	 * Schedule full feed rebuild via Action Scheduler (not WP-Cron).
	 * Guarded by function_exists so the file parses if AS is not yet loaded.
	 */
	public function schedule_recurring_rebuild(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		$hook  = 'clustova/full_feed_rebuild';
		$group = 'clustova-commerce';

		if ( false === as_next_scheduled_action( $hook, array(), $group ) ) {
			as_schedule_recurring_action( time(), 3600, $hook, array(), $group );
		}
	}

	public function invalidate_cache(): void {
		delete_transient( 'clustova_feed_acp' );

		if ( $this->protocol_manager->has_adapter( 'ucp' ) ) {
			delete_transient( 'clustova_feed_ucp' );
		}
	}

	/**
	 * @return CatalogModel[]
	 */
	private function fetch_catalog( int $limit ): array {
		$catalog = array();

		$query = new \WC_Product_Query(
			array(
				'limit'  => $limit,
				'status' => 'publish',
				'type'   => array( 'simple', 'variable' ),
				'orderby' => 'date',
				'order'  => 'DESC',
			)
		);

		$products = $query->get_products();

		foreach ( $products as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$catalog[] = CatalogModel::from_wc_product( $product );
		}

		return $catalog;
	}
}
