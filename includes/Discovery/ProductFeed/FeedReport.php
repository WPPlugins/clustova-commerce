<?php
/**
 * Accumulates per-run feed statistics: rows written, rows skipped by reason,
 * products excluded by rule, and data-quality warnings.
 *
 * Serialised into the run state between Action Scheduler batches.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\ProductFeed;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class FeedReport {

	/** Sample product IDs kept per reason, for links in the admin UI. */
	public const MAX_SAMPLES = 20;

	private int $products = 0;

	private int $rows = 0;

	/** @var array<string, array{count: int, samples: int[]}> */
	private array $skipped = array();

	/** @var array<string, array{count: int, samples: int[]}> */
	private array $warnings = array();

	/** @var array<string, int> */
	private array $excluded = array();

	/**
	 * @param array<string, mixed> $data
	 */
	public static function from_array( array $data ): self {
		$report           = new self();
		$report->products = absint( $data['products'] ?? 0 );
		$report->rows     = absint( $data['rows'] ?? 0 );
		$report->skipped  = self::clean_buckets( $data['skipped'] ?? array() );
		$report->warnings = self::clean_buckets( $data['warnings'] ?? array() );

		foreach ( (array) ( $data['excluded'] ?? array() ) as $code => $count ) {
			$report->excluded[ (string) $code ] = absint( $count );
		}

		return $report;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'products' => $this->products,
			'rows'     => $this->rows,
			'skipped'  => $this->skipped,
			'warnings' => $this->warnings,
			'excluded' => $this->excluded,
		);
	}

	public function add_product(): void {
		++$this->products;
	}

	public function add_row(): void {
		++$this->rows;
	}

	public function skip( string $reason, int $product_id ): void {
		self::bump( $this->skipped, $reason, $product_id );
	}

	public function warn( string $code, int $product_id ): void {
		self::bump( $this->warnings, $code, $product_id );
	}

	public function exclude( string $reason ): void {
		$this->excluded[ $reason ] = ( $this->excluded[ $reason ] ?? 0 ) + 1;
	}

	public function products(): int {
		return $this->products;
	}

	public function rows(): int {
		return $this->rows;
	}

	public function skipped_total(): int {
		return array_sum( array_column( $this->skipped, 'count' ) );
	}

	public function excluded_total(): int {
		return array_sum( $this->excluded );
	}

	/**
	 * @param array<string, array{count: int, samples: int[]}> $bucket
	 */
	private static function bump( array &$bucket, string $code, int $product_id ): void {
		if ( ! isset( $bucket[ $code ] ) ) {
			$bucket[ $code ] = array(
				'count'   => 0,
				'samples' => array(),
			);
		}

		++$bucket[ $code ]['count'];

		if ( $product_id > 0
			&& count( $bucket[ $code ]['samples'] ) < self::MAX_SAMPLES
			&& ! in_array( $product_id, $bucket[ $code ]['samples'], true )
		) {
			$bucket[ $code ]['samples'][] = $product_id;
		}
	}

	/**
	 * @param mixed $raw
	 * @return array<string, array{count: int, samples: int[]}>
	 */
	private static function clean_buckets( $raw ): array {
		$clean = array();
		foreach ( (array) $raw as $code => $entry ) {
			$entry                    = (array) $entry;
			$clean[ (string) $code ] = array(
				'count'   => absint( $entry['count'] ?? 0 ),
				'samples' => array_slice( array_map( 'absint', (array) ( $entry['samples'] ?? array() ) ), 0, self::MAX_SAMPLES ),
			);
		}
		return $clean;
	}
}
