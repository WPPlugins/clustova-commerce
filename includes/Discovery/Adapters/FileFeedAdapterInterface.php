<?php
/**
 * Contract for file-based product feed adapters.
 *
 * File feeds (for example the OpenAI product feed that ChatGPT Business Hub
 * fetches from a hosted URL) are written one row per purchasable item and are
 * generated in batches, so they convert a single normalised FeedItem at a
 * time instead of a whole catalog like AdapterInterface.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\Adapters;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\ProductFeed\FeedItem;

interface FileFeedAdapterInterface {

	/**
	 * Stable machine name of the output format.
	 */
	public function get_format_name(): string;

	/**
	 * Dated identifier of the specification revision this adapter targets.
	 */
	public function get_spec_version(): string;

	/**
	 * Ordered column names used for delimited (CSV) output.
	 *
	 * @return string[]
	 */
	public function get_columns(): array;

	/**
	 * Convert one item into a feed row.
	 *
	 * @param FeedItem             $item    Normalised purchasable item.
	 * @param array<string, mixed> $context Store-level values (seller, markets, policies).
	 * @return array{row: array<string, mixed>|null, skip: string|null, warnings: string[]}
	 *         `row` is null when the item cannot be represented; `skip` then holds the reason code.
	 */
	public function convert_item( FeedItem $item, array $context ): array;
}
