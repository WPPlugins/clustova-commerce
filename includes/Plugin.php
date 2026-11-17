<?php
/**
 * Plugin bootstrap — DI container, hook registration, module loading.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Admin\Assets;
use Clustova\Commerce\Admin\HealthPage;
use Clustova\Commerce\Admin\Menu;
use Clustova\Commerce\Admin\ProductFeedFields;
use Clustova\Commerce\Admin\ProductFeedPage;
use Clustova\Commerce\Admin\ProUpsell;
use Clustova\Commerce\Admin\Settings;
use Clustova\Commerce\Discovery\CatalogModel;
use Clustova\Commerce\Discovery\FeedBuilder;
use Clustova\Commerce\Discovery\LlmsTxt;
use Clustova\Commerce\Discovery\ProductSchema;
use Clustova\Commerce\Discovery\ProtocolManager;
use Clustova\Commerce\Discovery\Adapters\AcpAdapter;
use Clustova\Commerce\Discovery\Adapters\OpenAiProductFeedAdapter;
use Clustova\Commerce\Discovery\ProductFeed\FeedGenerator;
use Clustova\Commerce\Discovery\ProductFeed\FeedStorage;
use Clustova\Commerce\Geo\HealthScorer;
use Clustova\Commerce\Measurement\ChannelDetector;
use Clustova\Commerce\Measurement\GatewayFlagDetector;
use Clustova\Commerce\Rest\ProductFeedEndpoint;
use Clustova\Commerce\Rest\RouteRegistrar;
use Clustova\Commerce\Rest\WellKnownController;
use Clustova\Commerce\Support\Encryption;
use Clustova\Commerce\Support\Logger;

final class Plugin {

	private static ?self $instance = null;

	/** @var array<string, object> */
	private array $container = array();

	private function __construct() {}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		$this->register_services();
		$this->init_modules();
	}

	private function register_services(): void {
		$this->container[ Logger::class ]      = new Logger();
		$this->container[ Encryption::class ]  = new Encryption();

		$this->container[ ProtocolManager::class ] = new ProtocolManager();
		$this->container[ FeedBuilder::class ]     = new FeedBuilder( $this->get( ProtocolManager::class ) );
		$this->container[ LlmsTxt::class ]         = new LlmsTxt();
		$this->container[ ProductSchema::class ]   = new ProductSchema();

		$this->container[ GatewayFlagDetector::class ] = new GatewayFlagDetector(
			$this->get( Logger::class )
		);
		$this->container[ ChannelDetector::class ]     = new ChannelDetector();

		$this->container[ HealthScorer::class ] = new HealthScorer( $this->get( Logger::class ) );

		$this->container[ RouteRegistrar::class ]      = new RouteRegistrar(
			$this->get( ProtocolManager::class ),
			$this->get( FeedBuilder::class ),
			$this->get( HealthScorer::class )
		);
		$this->container[ WellKnownController::class ] = new WellKnownController(
			$this->get( LlmsTxt::class )
		);

		// ChatGPT Business Hub product feed (OpenAI product feed file format).
		$this->container[ FeedGenerator::class ]       = new FeedGenerator(
			new FeedStorage(),
			new OpenAiProductFeedAdapter()
		);
		$this->container[ ProductFeedEndpoint::class ] = new ProductFeedEndpoint(
			$this->get( FeedGenerator::class )
		);
		$this->container[ ProductFeedPage::class ]     = new ProductFeedPage(
			$this->get( FeedGenerator::class ),
			$this->get( ProductFeedEndpoint::class )
		);
		$this->container[ ProductFeedFields::class ]   = new ProductFeedFields();

		$this->container[ HealthPage::class ] = new HealthPage(
			$this->get( HealthScorer::class )
		);

		$this->container[ Settings::class ] = new Settings();
		$this->container[ Assets::class ]   = new Assets();
		$this->container[ Menu::class ]     = new Menu(
			$this->get( ProductFeedPage::class ),
			$this->get( Settings::class )
		);
		$this->container[ ProUpsell::class ] = new ProUpsell();
	}

	private function init_modules(): void {
		$adapter = new AcpAdapter();
		$this->get( ProtocolManager::class )->register_adapter( $adapter );

		$this->get( RouteRegistrar::class )->register();
		$this->get( WellKnownController::class )->register();

		$this->get( GatewayFlagDetector::class )->register();
		$this->get( ChannelDetector::class )->register();

		$this->get( ProductSchema::class )->register();

		$this->get( FeedGenerator::class )->register();
		$this->get( ProductFeedEndpoint::class )->register();

		if ( is_admin() ) {
			$this->get( Assets::class )->register();
			$this->get( Menu::class )->register();
			$this->get( Settings::class )->register();
			$this->get( ProductFeedPage::class )->register();
			$this->get( ProductFeedFields::class )->register();
			$this->get( HealthPage::class )->register();
			$this->get( ProUpsell::class )->register();
		}

		$this->get( FeedBuilder::class )->register_cache_hooks();
	}

	/**
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function get( string $id ): object {
		if ( ! isset( $this->container[ $id ] ) ) {
			throw new \RuntimeException( esc_html( sprintf( 'Service "%s" not registered.', $id ) ) );
		}
		return $this->container[ $id ];
	}
}
