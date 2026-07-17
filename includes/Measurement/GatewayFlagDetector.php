<?php
/**
 * GatewayFlagDetector — hooks WC order lifecycle to detect
 * orders placed through the agentic_commerce gateway flag.
 *
 * Stores HPOS-safe order meta via WC CRUD — never raw post meta.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Measurement;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Support\Logger;

final class GatewayFlagDetector {

	private Logger $logger;

	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	public function register(): void {
		add_action( 'woocommerce_checkout_order_created', array( $this, 'detect_on_order' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'detect_on_order' ), 10, 1 );
		add_action( 'woocommerce_thankyou', array( $this, 'detect_on_thankyou' ), 5, 1 );
	}

	/**
	 * @param \WC_Order $order
	 */
	public function detect_on_order( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$is_agentic = $this->is_agentic_order( $order );

		if ( $is_agentic ) {
			$order->update_meta_data( '_clustova_gateway_agentic', true );
			$order->update_meta_data( '_clustova_agent_surface', $this->infer_surface( $order ) );

			$this->logger->info(
				'Agentic commerce order detected',
				array(
					'order_id' => $order->get_id(),
					'surface'  => $order->get_meta( '_clustova_agent_surface' ),
				)
			);
		} else {
			$order->update_meta_data( '_clustova_gateway_agentic', false );
		}

		$order->save();
	}

	/**
	 * @param int $order_id
	 */
	public function detect_on_thankyou( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$already = $order->get_meta( '_clustova_gateway_agentic' );
		if ( '' !== $already ) {
			return;
		}

		$this->detect_on_order( $order );
	}

	/**
	 * @param \WC_Order $order
	 */
	private function is_agentic_order( \WC_Order $order ): bool {
		$payment_method = $order->get_payment_method();

		if ( 'agentic_commerce' === $payment_method ) {
			return true;
		}

		$agentic_token = $order->get_meta( '_agentic_commerce_token' );
		if ( ! empty( $agentic_token ) ) {
			return true;
		}

		$user_agent = $order->get_customer_user_agent();
		if ( ! empty( $user_agent ) ) {
			$ua_lower = strtolower( $user_agent );
			$agent_patterns = array( 'chatgpt', 'gptbot', 'openai', 'anthropic', 'claude', 'gemini', 'copilot' );
			foreach ( $agent_patterns as $pattern ) {
				if ( str_contains( $ua_lower, $pattern ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param \WC_Order $order
	 */
	private function infer_surface( \WC_Order $order ): string {
		$ua = strtolower( (string) $order->get_customer_user_agent() );

		if ( str_contains( $ua, 'chatgpt' ) || str_contains( $ua, 'gptbot' ) || str_contains( $ua, 'openai' ) ) {
			return 'chatgpt';
		}
		if ( str_contains( $ua, 'anthropic' ) || str_contains( $ua, 'claude' ) ) {
			return 'claude';
		}
		if ( str_contains( $ua, 'gemini' ) ) {
			return 'gemini';
		}
		if ( str_contains( $ua, 'copilot' ) ) {
			return 'copilot';
		}
		if ( str_contains( $ua, 'perplexity' ) ) {
			return 'perplexity';
		}

		return 'unknown_agent';
	}
}
