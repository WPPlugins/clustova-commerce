<?php
/**
 * Simple PSR-like logger using WP error_log.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Support;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class Logger {

	public const LEVEL_DEBUG = 'debug';
	public const LEVEL_INFO  = 'info';
	public const LEVEL_WARN  = 'warn';
	public const LEVEL_ERROR = 'error';

	private static ?Logger $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function debug( string $message, array $context = array() ): void {
		$this->log( self::LEVEL_DEBUG, $message, $context );
	}

	public function info( string $message, array $context = array() ): void {
		$this->log( self::LEVEL_INFO, $message, $context );
	}

	public function warning( string $message, array $context = array() ): void {
		$this->log( self::LEVEL_WARN, $message, $context );
	}

	public function error( string $message, array $context = array() ): void {
		$this->log( self::LEVEL_ERROR, $message, $context );
	}

	private function log( string $level, string $message, array $context = array() ): void {
		if ( ! $this->should_log( $level ) ) {
			return;
		}

		$prefix = '[Clustova Commerce] [' . strtoupper( $level ) . ']';
		$entry  = $prefix . ' ' . $message;

		if ( ! empty( $context ) ) {
			$safe_context = array_map(
				static fn( $v ) => is_scalar( $v ) ? $v : wp_json_encode( $v ),
				$context
			);
			$entry .= ' ' . wp_json_encode( $safe_context );
		}

		// Only write to the PHP error log when debugging is enabled, so production
		// sites are not polluted (per WordPress.org plugin guidelines).
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( $entry ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	private function should_log( string $level ): bool {
		$threshold = get_option( 'clustova_log_level', self::LEVEL_INFO );

		$levels = array(
			self::LEVEL_DEBUG => 0,
			self::LEVEL_INFO  => 1,
			self::LEVEL_WARN  => 2,
			self::LEVEL_ERROR => 3,
		);

		$current  = $levels[ $level ] ?? 0;
		$min      = $levels[ $threshold ] ?? 1;

		return $current >= $min;
	}
}
