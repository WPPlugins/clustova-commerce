<?php
/**
 * Generates the ChatGPT product feed in Action Scheduler batches.
 *
 * Lifecycle of a run:
 *   start_run()          new random run ID, CSV header written, first batch queued
 *   process_next_batch() next N published products (by ascending ID cursor) are
 *                        converted to rows and written as one part per format
 *   publish()            when the cursor passes the last product, the run becomes
 *                        the served feed and older run directories are removed
 *
 * Only one batch runs at a time (database lock), each batch stops early on a
 * slow host so it finishes well inside PHP's time limit, a run whose batch chain
 * was lost (fatal error, timeout) is resumed from its cursor, a run whose
 * heartbeat stops for long is treated as abandoned, and product changes queue a
 * debounced rebuild so price and stock stay current between scheduled refreshes.
 *
 * Developer hooks (apply_filters/do_action) are named "clustova/chatgpt/feed/…":
 * Plugin Check derives PHP prefixes by splitting hook names on "_", so names
 * sharing "clustova/chatgpt_feed_" produced an invalid "clustova/chatgpt_feed" prefix.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Discovery\ProductFeed;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\Adapters\FileFeedAdapterInterface;

final class FeedGenerator {

	public const GROUP          = 'clustova-commerce';
	public const HOOK_START     = 'clustova/chatgpt_feed_start';
	public const HOOK_BATCH     = 'clustova/chatgpt_feed_batch';
	public const HOOK_RECURRING = 'clustova/chatgpt_feed_refresh';

	public const OPTION_STATE     = 'clustova_chatgpt_feed_state';
	public const OPTION_PUBLISHED = 'clustova_chatgpt_feed_published';
	public const OPTION_TOKEN     = 'clustova_chatgpt_feed_token';
	public const OPTION_SCHEDULE  = 'clustova_chatgpt_feed_schedule';
	public const OPTION_VERSION   = 'clustova_chatgpt_feed_version';
	public const OPTION_LOCK      = 'clustova_chatgpt_feed_lock';

	private const SCHEMA_VERSION     = 1;
	private const CHANGE_DELAY       = 300;
	private const STALE_AFTER        = 900;
	private const LOCK_TTL           = 300;
	private const LOCKED_RETRY_DELAY = 60;
	private const DEFAULT_BATCH_SIZE = 50;

	/** Seconds one batch may spend converting products before it writes and yields. */
	private const BATCH_TIME_BUDGET = 20.0;

	/** Hooks fired by WooCommerce CRUD when product data that feeds rows changes. */
	private const PRODUCT_CHANGE_HOOKS = array(
		'woocommerce_new_product',
		'woocommerce_update_product',
		'woocommerce_new_product_variation',
		'woocommerce_update_product_variation',
		'woocommerce_delete_product',
		'woocommerce_delete_product_variation',
		'woocommerce_trash_product',
		'woocommerce_trash_product_variation',
		'woocommerce_product_set_stock',
		'woocommerce_variation_set_stock',
		'woocommerce_product_set_stock_status',
		'woocommerce_variation_set_stock_status',
	);

	/**
	 * Core post hooks for list-table trash/restore/delete, filtered to products.
	 * before_delete_post (not deleted_post) so the post type can still be read.
	 */
	private const POST_CHANGE_HOOKS = array( 'trashed_post', 'untrashed_post', 'before_delete_post' );

	private FeedStorage $storage;

	private FileFeedAdapterInterface $adapter;

	private bool $rebuild_queued = false;

	public function __construct( FeedStorage $storage, FileFeedAdapterInterface $adapter ) {
		$this->storage = $storage;
		$this->adapter = $adapter;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'on_init' ), 20 );

		add_action( self::HOOK_START, array( $this, 'handle_scheduled_start' ) );
		add_action( self::HOOK_RECURRING, array( $this, 'handle_scheduled_start' ) );
		add_action( self::HOOK_BATCH, array( $this, 'handle_batch' ), 10, 1 );

		foreach ( self::PRODUCT_CHANGE_HOOKS as $hook ) {
			add_action( $hook, array( $this, 'on_product_change' ), 10, 0 );
		}
		foreach ( self::POST_CHANGE_HOOKS as $hook ) {
			add_action( $hook, array( $this, 'on_post_change' ), 10, 1 );
		}

		add_action( 'add_option_' . FeedSettings::OPTION, array( $this, 'on_settings_saved' ), 10, 0 );
		add_action( 'update_option_' . FeedSettings::OPTION, array( $this, 'on_settings_saved' ), 10, 0 );
	}

	public function adapter(): FileFeedAdapterInterface {
		return $this->adapter;
	}

	public function storage(): FeedStorage {
		return $this->storage;
	}

	// ── Scheduling ──────────────────────────────────────────────────────

	public function on_init(): void {
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return; // Keep storefront requests free of scheduler queries.
		}
		$this->maybe_upgrade();
		$this->sync_schedule();
		$this->maybe_resume_run();
	}

	/**
	 * One-time migration from the retired ACP ingestion export, then queue the first feed.
	 */
	public function maybe_upgrade(): void {
		if ( (int) get_option( self::OPTION_VERSION, 0 ) >= self::SCHEMA_VERSION ) {
			return;
		}

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'clustova/acp_export' );
		}
		delete_option( 'clustova_acp_export_meta' );
		$this->storage->delete_legacy_export_files();

		update_option( self::OPTION_VERSION, self::SCHEMA_VERSION, false );

		$this->queue_rebuild( 30 );
	}

	/**
	 * Re-queue a run whose batch chain was lost, so it continues from its
	 * cursor instead of waiting for the next scheduled refresh.
	 *
	 * A healthy run always has its next batch pending in Action Scheduler; a
	 * PHP timeout or fatal error inside a batch (or a failed action) leaves
	 * none. Waiting LOCK_TTL first means a batch that died holding the lock
	 * can be taken over when the resumed batch runs.
	 */
	public function maybe_resume_run(): void {
		$state  = $this->get_state();
		$run_id = (string) $state['run_id'];
		if ( 'running' !== $state['status'] || '' === $run_id || ! FeedSettings::is_enabled() ) {
			return;
		}
		if ( (int) $state['heartbeat'] > time() - self::LOCK_TTL ) {
			return;
		}
		$this->enqueue_batch( $run_id );
	}

	/**
	 * Keep exactly one recurring refresh at the configured interval.
	 */
	public function sync_schedule(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		$next = as_next_scheduled_action( self::HOOK_RECURRING, array(), self::GROUP );

		if ( ! FeedSettings::is_enabled() ) {
			if ( false !== $next ) {
				as_unschedule_all_actions( self::HOOK_RECURRING, array(), self::GROUP );
			}
			delete_option( self::OPTION_SCHEDULE );
			return;
		}

		$interval = FeedSettings::interval_seconds();
		if ( false !== $next && (int) get_option( self::OPTION_SCHEDULE, 0 ) === $interval ) {
			return;
		}

		if ( false !== $next ) {
			as_unschedule_all_actions( self::HOOK_RECURRING, array(), self::GROUP );
		}
		as_schedule_recurring_action( time() + $interval, $interval, self::HOOK_RECURRING, array(), self::GROUP );
		update_option( self::OPTION_SCHEDULE, $interval, false );
	}

	public function on_settings_saved(): void {
		$this->sync_schedule();
		// Settings change values on every row (seller, markets, policies).
		$this->queue_rebuild( 15 );
	}

	public function on_product_change(): void {
		$this->queue_rebuild( self::CHANGE_DELAY );
	}

	/**
	 * @param mixed $post_id
	 */
	public function on_post_change( $post_id ): void {
		if ( in_array( get_post_type( (int) $post_id ), array( 'product', 'product_variation' ), true ) ) {
			$this->queue_rebuild( self::CHANGE_DELAY );
		}
	}

	/**
	 * Queue a single debounced rebuild; repeated calls while one is pending are no-ops.
	 */
	public function queue_rebuild( int $delay ): void {
		if ( $this->rebuild_queued || ! FeedSettings::is_enabled() || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$this->rebuild_queued = true;

		if ( $this->has_pending( self::HOOK_START, array() ) ) {
			return;
		}
		as_schedule_single_action( time() + max( 0, $delay ), self::HOOK_START, array(), self::GROUP );
	}

	public function handle_scheduled_start(): void {
		$this->start_run( false );
	}

	/**
	 * Action Scheduler callback for one batch.
	 *
	 * @param mixed $run_id
	 */
	public function handle_batch( $run_id ): void {
		$run_id = (string) $run_id;
		$result = $this->process_next_batch( $run_id );

		if ( 'continue' === $result ) {
			$this->enqueue_batch( $run_id );
		} elseif ( 'locked' === $result ) {
			// Another worker (often the admin "Generate now" request) holds the
			// lock. Retry later rather than dropping the chain.
			$this->enqueue_batch( $run_id, self::LOCKED_RETRY_DELAY );
		}
	}

	// ── Runs ────────────────────────────────────────────────────────────

	/**
	 * Start a new generation run.
	 *
	 * @param bool $force Start even when another run is in progress (it is abandoned).
	 * @return string The new run ID, or '' when no run was started.
	 */
	public function start_run( bool $force ): string {
		if ( ! FeedSettings::is_enabled() ) {
			return '';
		}

		$state = $this->get_state();
		if ( ! $force && 'running' === $state['status'] && ! $this->is_stale( $state ) ) {
			$state['pending_rerun'] = true;
			$this->save_state( $state );
			return '';
		}

		$published = $this->get_published();
		$this->storage->delete_runs_except( array_filter( array( (string) ( $published['run_id'] ?? '' ) ) ) );

		$run_id = wp_generate_password( 24, false );
		if ( ! $this->storage->start_run( $run_id, FeedSerializer::csv_header( $this->adapter->get_columns() ) ) ) {
			$this->save_state(
				array_merge(
					$state,
					array(
						'status' => 'failed',
						'error'  => 'storage_unwritable',
					)
				)
			);
			return '';
		}

		$this->save_state(
			array(
				'status'        => 'running',
				'run_id'        => $run_id,
				'cursor'        => 0,
				'part'          => 0,
				'started_at'    => time(),
				'heartbeat'     => time(),
				'finished_at'   => 0,
				'report'        => array(),
				'pending_rerun' => false,
				'error'         => '',
			)
		);

		$this->enqueue_batch( $run_id );

		return $run_id;
	}

	/**
	 * Process batches inline (admin "Generate now") until done or the time
	 * budget is spent; the remainder continues in Action Scheduler.
	 */
	public function run_synchronously( string $run_id, float $budget_seconds = 15.0 ): string {
		$deadline = microtime( true ) + $budget_seconds;
		do {
			$result = $this->process_next_batch( $run_id, max( 1.0, $deadline - microtime( true ) ) );
		} while ( 'continue' === $result && microtime( true ) < $deadline );

		if ( 'continue' === $result || 'locked' === $result ) {
			$this->enqueue_batch( $run_id );
		} elseif ( function_exists( 'as_unschedule_all_actions' ) ) {
			// start_run() queued a first batch; the run finished inline, so drop it.
			as_unschedule_all_actions( self::HOOK_BATCH, array( 'run_id' => $run_id ), self::GROUP );
		}
		return $result;
	}

	/**
	 * Convert and write the next batch of products for a run.
	 *
	 * The batch stops converting once $time_budget seconds have passed (after
	 * at least one product), writes what it has, and moves the cursor to the
	 * last product it handled; the rest of the batch follows in the next one.
	 *
	 * @param float|null $time_budget Seconds this batch may spend converting; null for the default.
	 * @return string continue | done | stale | locked | error
	 */
	public function process_next_batch( string $run_id, ?float $time_budget = null ): string {
		if ( ! $this->acquire_lock() ) {
			return 'locked';
		}
		$started     = microtime( true );
		$time_budget = null === $time_budget ? self::BATCH_TIME_BUDGET : max( 0.0, $time_budget );

		try {
			$state = $this->get_state();
			if ( '' === $run_id || $state['run_id'] !== $run_id || 'running' !== $state['status'] ) {
				return 'stale';
			}

			/**
			 * Filter how many parent products one feed batch converts.
			 *
			 * @param int $size Products per batch (variations of a product are always processed together).
			 */
			$batch_size = max( 1, min( 500, (int) apply_filters( 'clustova/chatgpt/feed/batch_size', self::DEFAULT_BATCH_SIZE ) ) );
			$ids        = $this->next_product_ids( (int) $state['cursor'], $batch_size );

			$report    = FeedReport::from_array( (array) $state['report'] );
			$factory   = new FeedItemFactory( FeedSettings::get() );
			$context   = FeedSettings::context();
			$columns   = $this->adapter->get_columns();
			$csv       = '';
			$jsonl     = '';
			$processed = 0;

			foreach ( $ids as $product_id ) {
				if ( $processed > 0 && microtime( true ) - $started >= $time_budget ) {
					break; // Slow host: write what this batch has and continue in the next one.
				}
				++$processed;

				$product = wc_get_product( $product_id );
				if ( ! $product instanceof \WC_Product ) {
					continue;
				}
				$report->add_product();

				try {
					$items = $factory->build( $product, $report );
				} catch ( \Throwable $e ) {
					$report->skip( 'read_error', $product_id );
					continue;
				}

				foreach ( $items as $item ) {
					$result = $this->adapter->convert_item( $item, $context );

					foreach ( $result['warnings'] as $warning ) {
						$report->warn( $warning, $product_id );
					}
					if ( null === $result['row'] ) {
						$report->skip( (string) $result['skip'], $product_id );
						continue;
					}

					/**
					 * Filter one ChatGPT product feed row before it is written.
					 *
					 * Return null or an empty array to leave the item out of the feed.
					 *
					 * @param array<string, mixed> $row  Row in OpenAI product feed field names.
					 * @param FeedItem             $item Normalised source item.
					 */
					$row = apply_filters( 'clustova/chatgpt/feed/row', $result['row'], $item );
					if ( ! is_array( $row ) || empty( $row ) ) {
						$report->exclude( 'filtered' );
						continue;
					}

					$csv   .= FeedSerializer::csv_line( $row, $columns );
					$jsonl .= FeedSerializer::jsonl_line( $row );
					$report->add_row();
				}
			}

			if ( $processed > 0 ) {
				$part = (int) $state['part'] + 1;
				$ok   = $this->storage->write_part(
					$run_id,
					$part,
					array(
						FeedSerializer::FORMAT_CSV   => $csv,
						FeedSerializer::FORMAT_JSONL => $jsonl,
					)
				);
				if ( ! $ok ) {
					$state['status'] = 'failed';
					$state['error']  = 'storage_write_failed';
					$this->save_state( $state );
					return 'error';
				}
				$state['part']   = $part;
				$state['cursor'] = (int) $ids[ $processed - 1 ];
			}

			$state['report']    = $report->to_array();
			$state['heartbeat'] = time();

			// Done only when the query ran out of products and every one was handled.
			if ( count( $ids ) < $batch_size && count( $ids ) === $processed ) {
				$this->publish( $state );
				return 'done';
			}

			$this->save_state( $state );
			return 'continue';
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Make a finished run the served feed and clean up older runs.
	 *
	 * @param array<string, mixed> $state
	 */
	private function publish( array $state ): void {
		$run_id = (string) $state['run_id'];
		$parts  = (int) $state['part'];
		$report = FeedReport::from_array( (array) $state['report'] );

		$previous_run_id = (string) ( $this->get_published()['run_id'] ?? '' );

		$published = array(
			'run_id'       => $run_id,
			'parts'        => $parts,
			'generated_at' => time(),
			'started_at'   => (int) $state['started_at'],
			'rows'         => $report->rows(),
			'report'       => $report->to_array(),
			'spec_version' => $this->adapter->get_spec_version(),
			'sizes'        => array(
				FeedSerializer::FORMAT_CSV   => $this->storage->size( $run_id, $parts, FeedSerializer::FORMAT_CSV ),
				FeedSerializer::FORMAT_JSONL => $this->storage->size( $run_id, $parts, FeedSerializer::FORMAT_JSONL ),
			),
		);
		update_option( self::OPTION_PUBLISHED, $published, false );

		$state['status']      = 'complete';
		$state['finished_at'] = time();
		$this->save_state( $state );

		// Keep the previous run one cycle longer so a download that started
		// before this publish can finish; it is removed at the next publish.
		$this->storage->delete_runs_except( array_values( array_filter( array( $run_id, $previous_run_id ) ) ) );

		if ( ! empty( $state['pending_rerun'] ) ) {
			$this->rebuild_queued = false;
			$this->queue_rebuild( 60 );
		}

		/**
		 * Fires after a ChatGPT product feed run is published.
		 *
		 * @param array<string, mixed> $published Run summary (run_id, rows, report, sizes …).
		 */
		do_action( 'clustova/chatgpt/feed/published', $published );
	}

	// ── State, token ────────────────────────────────────────────────────

	/**
	 * @return array<string, mixed>
	 */
	public function get_state(): array {
		$state = get_option( self::OPTION_STATE, array() );
		return array_merge(
			array(
				'status'        => 'idle',
				'run_id'        => '',
				'cursor'        => 0,
				'part'          => 0,
				'started_at'    => 0,
				'heartbeat'     => 0,
				'finished_at'   => 0,
				'report'        => array(),
				'pending_rerun' => false,
				'error'         => '',
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * @return array<string, mixed> Empty array until the first run is published.
	 */
	public function get_published(): array {
		$published = get_option( self::OPTION_PUBLISHED, array() );
		return is_array( $published ) ? $published : array();
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public function is_stale( array $state ): bool {
		return (int) $state['heartbeat'] < time() - self::STALE_AFTER;
	}

	/**
	 * Secret token embedded in the private feed URL (created on first use).
	 */
	public function token(): string {
		$token = (string) get_option( self::OPTION_TOKEN, '' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9]{32,64}$/', $token ) ) {
			$token = wp_generate_password( 40, false );
			update_option( self::OPTION_TOKEN, $token, false );
		}
		return $token;
	}

	/**
	 * Replace the feed URL token; the previous URL stops working immediately.
	 */
	public function rotate_token(): string {
		delete_option( self::OPTION_TOKEN );
		return $this->token();
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private function save_state( array $state ): void {
		update_option( self::OPTION_STATE, $state, false );
	}

	// ── Internals ───────────────────────────────────────────────────────

	/**
	 * Queue the next batch of a run unless one is already waiting to run.
	 *
	 * @param int $delay Seconds to wait; 0 runs as soon as Action Scheduler can.
	 */
	private function enqueue_batch( string $run_id, int $delay = 0 ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = array( 'run_id' => $run_id );
		if ( $this->has_pending( self::HOOK_BATCH, $args ) ) {
			return;
		}
		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::HOOK_BATCH, $args, self::GROUP );
		} else {
			as_enqueue_async_action( self::HOOK_BATCH, $args, self::GROUP );
		}
	}

	/**
	 * Whether an action is waiting to run. Deliberately ignores in-progress
	 * actions: a batch queues its successor while Action Scheduler still marks
	 * it in-progress, so as_has_scheduled_action() (which counts in-progress)
	 * would match the running batch itself and the chain would stop after one
	 * batch.
	 *
	 * @param array<string, mixed> $args
	 */
	private function has_pending( string $hook, array $args ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => 'pending', // ActionScheduler_Store::STATUS_PENDING.
				'per_page' => 1,
			),
			'ids'
		);
		return ! empty( $ids );
	}

	/**
	 * Next published product IDs after the cursor, ascending. Products live in
	 * the posts table regardless of HPOS (which covers orders only); an ID
	 * cursor keeps batches stable while products are added or deleted.
	 *
	 * @return int[]
	 */
	private function next_product_ids( int $cursor, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keyset pagination for a background export; results must not be cached between batches.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
				$cursor,
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Atomic lock row (INSERT IGNORE) so only one batch writes at a time,
	 * whether it runs in Action Scheduler or inline from the admin screen.
	 */
	private function acquire_lock(): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic insert is the lock; the options cache cannot provide mutual exclusion.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::OPTION_LOCK,
				(string) time()
			)
		);

		if ( ! $inserted ) {
			$since = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_LOCK )
			);
			if ( $since > time() - self::LOCK_TTL ) {
				return false;
			}
			// A crashed batch left the lock behind: take it over.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					(string) time(),
					self::OPTION_LOCK,
					(string) $since
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( self::OPTION_LOCK, 'options' );
		return (bool) $inserted;
	}

	private function release_lock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the lock row created above.
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::OPTION_LOCK ) );
		wp_cache_delete( self::OPTION_LOCK, 'options' );
	}
}
