<?php
/**
 * Encryption support for locally stored Pro service credentials.
 *
 * Uses a randomly generated, plugin-specific encryption key (stored in options).
 * It is deliberately NOT derived from WordPress authentication keys/salts — those
 * must never be read, persisted, or repurposed by a plugin. Secrets are encrypted
 * at rest and never logged. In Phase 1 this is a stub ready for Pro enrichment.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Support;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class Encryption {

	private const OPTION_KEY = 'clustova_encryption_key';
	private const CIPHER      = 'aes-256-ctr';
	// Version marker prefixed to ciphertext. Lets callers tell an already-
	// encrypted value apart from plaintext (the cipher is unauthenticated, so
	// a failed decrypt is indistinguishable from success). Values stored before
	// this marker existed are still decrypted via the legacy path below.
	private const PREFIX      = 'ccenc:v1:';

	private string $key = '';

	public function __construct() {
		$this->ensure_key();
	}

	public function encrypt( string $plaintext ): string {
		if ( '' === $plaintext ) {
			return '';
		}

		$ivlen   = openssl_cipher_iv_length( self::CIPHER );
		$iv      = openssl_random_pseudo_bytes( $ivlen );
		$crypted = openssl_encrypt( $plaintext, self::CIPHER, $this->key, 0, $iv );

		if ( false === $crypted ) {
			return '';
		}

		return self::PREFIX . base64_encode( $iv . $crypted );
	}

	public function decrypt( string $ciphertext ): string {
		if ( '' === $ciphertext ) {
			return '';
		}

		// Strip the version marker when present; legacy values (stored before the
		// marker was introduced) have no prefix and are decoded as-is.
		if ( str_starts_with( $ciphertext, self::PREFIX ) ) {
			$ciphertext = substr( $ciphertext, strlen( self::PREFIX ) );
		}

		$decoded  = base64_decode( $ciphertext, true );
		if ( false === $decoded ) {
			return '';
		}

		$ivlen    = openssl_cipher_iv_length( self::CIPHER );
		$iv       = substr( $decoded, 0, $ivlen );
		$enc_data = substr( $decoded, $ivlen );

		$result = openssl_decrypt( $enc_data, self::CIPHER, $this->key, 0, $iv );
		return false !== $result ? $result : '';
	}

	/**
	 * Whether a value is already in our encrypted form (carries the version
	 * marker). Lets callers avoid re-encrypting an already-encrypted value — for
	 * example when WordPress runs a settings sanitize callback more than once
	 * during a single save, which would otherwise double-encrypt the value.
	 */
	public function is_encrypted( string $value ): bool {
		return str_starts_with( $value, self::PREFIX );
	}

	private function ensure_key(): void {
		$stored = get_option( self::OPTION_KEY, '' );
		if ( ! empty( $stored ) ) {
			$this->key = $stored;
			return;
		}

		// Generate a fresh, random 256-bit key. We never derive this from
		// WordPress's authentication secrets: those belong to WordPress's
		// authentication system and must not be read, persisted, or reused by a
		// plugin.
		try {
			$raw = random_bytes( 32 );
		} catch ( \Exception $e ) {
			$raw = openssl_random_pseudo_bytes( 32 );
		}

		$encoded = base64_encode( $raw );

		add_option( self::OPTION_KEY, $encoded, '', false );
		$this->key = $encoded;
	}
}
