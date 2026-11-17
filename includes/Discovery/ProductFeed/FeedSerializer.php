<?php
/**
 * Serialises feed rows as CSV and JSON Lines.
 *
 * CSV follows RFC 4180 quoting: a cell containing a comma, quote, CR, or LF
 * (or leading/trailing whitespace) is quoted and embedded quotes are doubled.
 * Booleans are lowercase "true"/"false"; JSON objects are serialised as JSON;
 * lists are comma-separated with commas inside values percent-encoded, as
 * the OpenAI product feed schema describes for additional_image_urls.
 *
 * JSON Lines rows omit empty values, so an absent field supplies no value.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\ProductFeed;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class FeedSerializer {

	public const FORMAT_CSV   = 'csv';
	public const FORMAT_JSONL = 'jsonl';

	private const EOL = "\n";

	/**
	 * @return string[]
	 */
	public static function formats(): array {
		return array( self::FORMAT_CSV, self::FORMAT_JSONL );
	}

	/**
	 * @param string[] $columns
	 */
	public static function csv_header( array $columns ): string {
		return implode( ',', array_map( array( self::class, 'escape_csv' ), $columns ) ) . self::EOL;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param string[]             $columns
	 */
	public static function csv_line( array $row, array $columns ): string {
		$cells = array();
		foreach ( $columns as $column ) {
			$cells[] = self::escape_csv( self::csv_value( $row[ $column ] ?? null ) );
		}
		return implode( ',', $cells ) . self::EOL;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function jsonl_line( array $row ): string {
		$clean = array();
		foreach ( $row as $key => $value ) {
			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}
			$clean[ $key ] = $value;
		}

		$json = wp_json_encode(
			$clean,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		);

		return ( false === $json ? '{}' : (string) $json ) . self::EOL;
	}

	public static function content_type( string $format ): string {
		return self::FORMAT_JSONL === $format
			? 'application/x-ndjson; charset=utf-8'
			: 'text/csv; charset=utf-8';
	}

	/**
	 * @param mixed $value
	 */
	private static function csv_value( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_array( $value ) ) {
			if ( self::is_list( $value ) ) {
				$parts = array();
				foreach ( $value as $part ) {
					$parts[] = str_replace( ',', '%2C', (string) $part );
				}
				return implode( ',', $parts );
			}
			$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
			return false === $json ? '' : (string) $json;
		}
		return (string) $value;
	}

	private static function escape_csv( string $cell ): string {
		$needs_quotes = 1 === preg_match( '/[",\r\n]/', $cell ) || trim( $cell ) !== $cell;

		return $needs_quotes ? '"' . str_replace( '"', '""', $cell ) . '"' : $cell;
	}

	/**
	 * PHP 8.0-compatible array_is_list().
	 *
	 * @param array<mixed> $value
	 */
	private static function is_list( array $value ): bool {
		$expected = 0;
		foreach ( array_keys( $value ) as $key ) {
			if ( $key !== $expected ) {
				return false;
			}
			++$expected;
		}
		return true;
	}
}
