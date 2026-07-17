<?php
/**
 * REST route registrar for Clustova Commerce.
 *
 * Registers all agent-facing and discovery REST endpoints.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Rest;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\FeedBuilder;
use Clustova\Commerce\Discovery\ProtocolManager;
use Clustova\Commerce\Geo\HealthScorer;

final class RouteRegistrar {

	private ProtocolManager $protocol_manager;
	private FeedBuilder $feed_builder;
	private HealthScorer $health_scorer;

	public function __construct(
		ProtocolManager $protocol_manager,
		FeedBuilder $feed_builder,
		HealthScorer $health_scorer
	) {
		$this->protocol_manager = $protocol_manager;
		$this->feed_builder     = $feed_builder;
		$this->health_scorer    = $health_scorer;
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			'clustova/v1',
			'/feed/acp',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'serve_acp_feed' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'clustova/v1',
			'/feed/acp/rebuild',
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'rebuild_acp_feed' ),
				'permission_callback' => function (): bool {
					return current_user_can( 'manage_woocommerce' );
				},
			)
		);

		register_rest_route(
			'clustova/v1',
			'/health/(?P<product_id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'serve_health_score' ),
				// Health scores are admin-oriented product-quality data (grades,
				// "thin description" style issues), not public information — gate
				// behind the same capability as the /health list endpoint.
				'permission_callback' => function (): bool {
					return current_user_can( 'manage_woocommerce' );
				},
				'args'                => array(
					'product_id' => array(
						'required'          => true,
						'validate_callback' => function ( $param ): bool {
							return is_numeric( $param );
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'clustova/v1',
			'/health',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'serve_all_health_scores' ),
				'permission_callback' => function (): bool {
					return current_user_can( 'manage_woocommerce' );
				},
			)
		);
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function serve_acp_feed( \WP_REST_Request $request ): \WP_REST_Response {
		$feed = $this->feed_builder->build( 'acp' );

		if ( isset( $feed['error'] ) ) {
			return new \WP_REST_Response(
				$feed,
				503
			);
		}

		$response = new \WP_REST_Response( $feed, 200 );
		$response->header( 'Cache-Control', 'public, max-age=300, s-maxage=600' );
		$response->header( 'X-Clustova-Protocol', 'acp' );

		return $response;
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function rebuild_acp_feed( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ) ?? '', 'wp_rest' ) ) {
			return new \WP_REST_Response(
				array( 'error' => 'invalid_nonce' ),
				403
			);
		}

		$this->feed_builder->invalidate_cache();
		$feed = $this->feed_builder->build( 'acp' );

		return new \WP_REST_Response(
			array(
				'rebuilt' => true,
				'count'   => count( $feed['products'] ?? array() ),
			),
			200
		);
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function serve_health_score( \WP_REST_Request $request ): \WP_REST_Response {
		$product_id = $request->get_param( 'product_id' );
		$result     = $this->health_scorer->score_product( (int) $product_id );

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function serve_all_health_scores( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ) ?? '', 'wp_rest' ) ) {
			return new \WP_REST_Response(
				array( 'error' => 'invalid_nonce' ),
				403
			);
		}

		$limit   = absint( $request->get_param( 'limit' ) ?? 100 );
		$results = $this->health_scorer->score_all_products( min( $limit, 500 ) );

		return new \WP_REST_Response( $results, 200 );
	}
}
