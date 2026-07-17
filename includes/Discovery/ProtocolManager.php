<?php
/**
 * Protocol Abstraction Layer entrypoint.
 *
 * Registers protocol adapters and provides feed generation through
 * the normalised internal catalog model.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\Adapters\AdapterInterface;

final class ProtocolManager {

	/** @var array<string, AdapterInterface> */
	private array $adapters = array();

	public function register_adapter( AdapterInterface $adapter ): void {
		$this->adapters[ $adapter->get_protocol_name() ] = $adapter;
	}

	public function has_adapter( string $protocol ): bool {
		return isset( $this->adapters[ $protocol ] );
	}

	public function get_adapter( string $protocol ): ?AdapterInterface {
		return $this->adapters[ $protocol ] ?? null;
	}

	/**
	 * @param CatalogModel[] $catalog
	 * @return array<string, mixed>
	 */
	public function generate_feed( string $protocol, array $catalog ): array {
		$adapter = $this->get_adapter( $protocol );
		if ( null === $adapter ) {
			return array(
				'error'   => 'unsupported_protocol',
				'message' => sprintf( 'Protocol "%s" is not supported.', $protocol ),
			);
		}

		return $adapter->convert( $catalog );
	}
}
