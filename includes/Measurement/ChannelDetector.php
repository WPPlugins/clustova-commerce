<?php
/**
 * ChannelDetector — basic AI-referral detection, read-only.
 *
 * Inspects request signals (User-Agent, Referer) to identify
 * traffic from AI agents and assistants.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Measurement;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

final class ChannelDetector {

	/** @var array<int, array{pattern: string, name: string}> */
	private const KNOWN_PATTERNS = array(
		array( 'pattern' => 'chatgpt',        'name' => 'ChatGPT' ),
		array( 'pattern' => 'gptbot',         'name' => 'ChatGPT' ),
		array( 'pattern' => 'oai-searchbot',  'name' => 'ChatGPT Search' ),
		array( 'pattern' => 'openai',         'name' => 'OpenAI' ),
		array( 'pattern' => 'anthropic',      'name' => 'Claude' ),
		array( 'pattern' => 'claude',         'name' => 'Claude' ),
		array( 'pattern' => 'claude-web',     'name' => 'Claude' ),
		array( 'pattern' => 'gemini',         'name' => 'Gemini' ),
		array( 'pattern' => 'google-extended', 'name' => 'Gemini' ),
		array( 'pattern' => 'copilot',        'name' => 'Copilot' ),
		array( 'pattern' => 'bingbot',        'name' => 'Copilot' ),
		array( 'pattern' => 'perplexity',     'name' => 'Perplexity' ),
		array( 'pattern' => 'perplexitybot',  'name' => 'Perplexity' ),
		array( 'pattern' => 'meta-external',  'name' => 'Meta AI' ),
		array( 'pattern' => 'meta-externalagent', 'name' => 'Meta AI' ),
	);

	/** @var array<string, bool> */
	private array $detected = array();

	public function register(): void {
		add_action( 'init', array( $this, 'scan_current_request' ), 0 );
	}

	public function scan_current_request(): void {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) )
			: '';
		if ( '' === $ua ) {
			return;
		}

		foreach ( self::KNOWN_PATTERNS as $entry ) {
			if ( str_contains( $ua, $entry['pattern'] ) ) {
				$this->detected[ $entry['name'] ] = true;
			}
		}
	}

	/**
	 * @return string[]
	 */
	public function get_detected_channels(): array {
		return array_keys( $this->detected );
	}

	public function is_ai_traffic(): bool {
		return ! empty( $this->detected );
	}

	/**
	 * @return string
	 */
	public function get_primary_channel(): string {
		$channels = $this->get_detected_channels();
		return ! empty( $channels ) ? $channels[0] : 'direct';
	}
}
