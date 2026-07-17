<?php
/**
 * Protocol Adapter interface.
 *
 * Every protocol lives behind this interface. The rest of the plugin
 * works with the normalised CatalogModel, never raw ACP/UCP shapes.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\Adapters;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\CatalogModel;

interface AdapterInterface {

	/**
	 * @param CatalogModel[] $catalog
	 * @return array<string, mixed>
	 */
	public function convert( array $catalog ): array;

	public function get_protocol_name(): string;

	public function get_spec_version(): string;
}
