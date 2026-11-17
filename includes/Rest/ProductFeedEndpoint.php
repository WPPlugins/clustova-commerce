<?php
/**
 * Serves the generated ChatGPT product feed at a private, token-protected URL
 * that merchants paste into ChatGPT Business Hub ("hosted URL" delivery).
 *
 *   Pretty permalinks: {home}/clustova-feed/{token}/products.csv  (or .jsonl)
 *   PATHINFO permalinks: {home}/index.php/clustova-feed/{token}/products.csv
 *   Any permalink setting: {home}/?clustova_feed={token}&clustova_feed_format=csv
 *
 * Requests are matched on `init` from the request path, so no rewrite rules
 * (and no rewrite flush) are needed; the request only has to reach WordPress.
 * The response streams the last *published* run, never a run in progress.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Rest;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\ProductFeed\FeedGenerator;
use Clustova\Commerce\Discovery\ProductFeed\FeedSerializer;
use Clustova\Commerce\Discovery\ProductFeed\FeedSettings;

final class ProductFeedEndpoint {

	public const PATH_PREFIX  = 'clustova-feed';
	public const QUERY_TOKEN  = 'clustova_feed';
	public const QUERY_FORMAT = 'clustova_feed_format';

	private FeedGenerator $generator;

	public function __construct( FeedGenerator $generator ) {
		$this->generator = $generator;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'handle_request' ), 5 );
	}

	/**
	 * Public feed URL for a format.
	 *
	 * @param bool $pretty Use the path form when permalinks allow it.
	 */
	public function url( string $format, bool $pretty = true ): string {
		$format = in_array( $format, FeedSerializer::formats(), true ) ? $format : FeedSerializer::FORMAT_CSV;
		$token  = $this->generator->token();

		global $wp_rewrite;
		if ( $pretty && '' !== (string) get_option( 'permalink_structure' ) ) {
			$index = ( $wp_rewrite instanceof \WP_Rewrite && $wp_rewrite->using_index_permalinks() ) ? 'index.php/' : '';
			return home_url( $index . self::PATH_PREFIX . '/' . $token . '/products.' . $format );
		}

		return add_query_arg(
			array(
				self::QUERY_TOKEN  => $token,
				self::QUERY_FORMAT => $format,
			),
			home_url( '/' )
		);
	}

	public function handle_request(): void {
		$match = $this->match_request();
		if ( null === $match ) {
			return;
		}
		$this->serve( $match['token'], $match['format'] );
	}

	/**
	 * @return array{token: string, format: string}|null
	 */
	private function match_request(): ?array {
		// The token is a capability secret compared with hash_equals(); no nonce applies to a feed fetch.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET[ self::QUERY_TOKEN ] ) ) {
			$token  = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET[ self::QUERY_TOKEN ] ) ) );
			$format = isset( $_GET[ self::QUERY_FORMAT ] ) ? sanitize_key( wp_unslash( $_GET[ self::QUERY_FORMAT ] ) ) : FeedSerializer::FORMAT_CSV;
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			return array(
				'token'  => (string) $token,
				'format' => in_array( $format, FeedSerializer::formats(), true ) ? $format : FeedSerializer::FORMAT_CSV,
			);
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path        = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		if ( false === strpos( $path, '/' . self::PATH_PREFIX . '/' ) ) {
			return null;
		}

		$home_path = '/' . trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '/' !== $home_path && 0 === strpos( $path, $home_path ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}
		if ( 0 === strpos( $path, '/index.php' ) ) {
			$path = substr( $path, strlen( '/index.php' ) );
		}

		if ( 1 !== preg_match( '#^/' . preg_quote( self::PATH_PREFIX, '#' ) . '/([A-Za-z0-9]{20,64})/products\.(csv|jsonl)$#', $path, $m ) ) {
			return null;
		}

		return array(
			'token'  => $m[1],
			'format' => $m[2],
		);
	}

	private function serve( string $token, string $format ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// DONOTCACHEPAGE is the shared page-cache opt-out constant (WP Super Cache,
			// W3 Total Cache, LiteSpeed Cache …); its name cannot carry our prefix.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
			define( 'DONOTCACHEPAGE', true );
		}

		$expected = $this->generator->token();
		if ( ! FeedSettings::is_enabled() || '' === $token || ! hash_equals( $expected, $token ) ) {
			$this->plain_response( 404, 'Feed not found.' );
		}

		$published = $this->generator->get_published();
		$run_id    = (string) ( $published['run_id'] ?? '' );
		$parts     = (int) ( $published['parts'] ?? 0 );
		$storage   = $this->generator->storage();

		if ( '' === $run_id || ! $storage->is_complete( $run_id, $parts, $format ) ) {
			header( 'Retry-After: 600' );
			$this->plain_response( 503, 'The product feed is being generated. Try again in a few minutes.' );
		}

		$generated_at = (int) ( $published['generated_at'] ?? time() );
		$etag         = '"' . $run_id . '-' . $format . '"';

		status_header( 200 );
		header( 'Content-Type: ' . FeedSerializer::content_type( $format ) );
		header( 'Content-Disposition: inline; filename="products.' . $format . '"' );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $generated_at ) . ' GMT' );
		header( 'ETag: ' . $etag );
		header( 'Cache-Control: no-cache' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Clustova-Feed-Rows: ' . absint( $published['rows'] ?? 0 ) );

		$if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
		if ( '' !== $if_none_match && in_array( $etag, array_map( 'trim', explode( ',', $if_none_match ) ), true ) ) {
			status_header( 304 );
			exit;
		}

		if ( ! ini_get( 'zlib.output_compression' ) ) {
			header( 'Content-Length: ' . $storage->size( $run_id, $parts, $format ) );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'HEAD' !== $method ) {
			$storage->output( $run_id, $parts, $format );
		}
		exit;
	}

	/**
	 * @return never
	 */
	private function plain_response( int $status, string $message ): void {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo esc_html( $message );
		exit;
	}
}
