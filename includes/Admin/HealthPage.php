<?php
/**
 * GEO Health admin page — read-only dashboard of product health scores.
 *
 * Renders a paginated table of published products with scores, grades,
 * and top issues plus a summary strip (average score, counts per grade).
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Admin;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Geo\HealthScorer;

final class HealthPage {

	private HealthScorer $health_scorer;

	private const PER_PAGE = 20;

	public function __construct( HealthScorer $health_scorer ) {
		$this->health_scorer = $health_scorer;
	}

	/**
	 * Register the submenu page under the Clustova menu.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_submenu' ) );
		add_action( 'wp_ajax_clustova_health_filter', array( $this, 'ajax_filter' ) );
	}

	public function add_submenu(): void {
		add_submenu_page(
			'clustova-commerce',
			__( 'GEO Health', 'clustova-commerce' ),
			__( 'GEO Health', 'clustova-commerce' ),
			'manage_woocommerce',
			'clustova-health',
			array( $this, 'render_page' )
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'clustova-commerce' ) );
		}

		// Read-only admin list filters (search / grade / category / price /
		// pagination), like a WP_List_Table. The filter form is GET (no state
		// change) for a no-JS fallback; the AJAX path verifies a nonce. All
		// values are sanitized in parse_filters().
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$filters = $this->parse_filters( wp_unslash( $_GET ) );
		$paged   = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$has_filters = $this->has_active_filters( $filters );

		$summary = $this->build_summary();

		?>
		<div class="wrap clustova-commerce cc-page">
			<div class="cc-page-header">
				<h1 class="cc-page-title">
					<span class="dashicons dashicons-chart-area"></span>
					<?php echo esc_html__( 'GEO Health', 'clustova-commerce' ); ?>
				</h1>
				<p class="cc-page-subtitle">
					<?php echo esc_html__( 'Monitor product listing quality for AI search agents. Higher scores mean better discoverability.', 'clustova-commerce' ); ?>
				</p>
			</div>

			<?php $this->render_summary_strip( $summary ); ?>

			<?php $this->render_filter_bar( $filters, $has_filters ); ?>

			<div id="cc-health-results" class="cc-health-results" aria-live="polite">
				<?php $this->render_results_block( $filters, $paged ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX handler: return the rendered results block (table + pagination) for
	 * the current filter set, so the GEO Health list updates without a reload.
	 */
	public function ajax_filter(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'clustova-commerce' ) ), 403 );
		}

		check_ajax_referer( 'clustova_health_filter', 'nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing — verified by check_ajax_referer() above.
		$source  = wp_unslash( $_POST );
		$filters = $this->parse_filters( $source );
		$paged   = max( 1, absint( $source['paged'] ?? 1 ) );

		ob_start();
		$this->render_results_block( $filters, $paged );
		$html = (string) ob_get_clean();

		wp_send_json_success(
			array(
				'html'    => $html,
				'filters' => $filters,
			)
		);
	}

	/**
	 * Sanitize raw request data into a normalized filter set.
	 *
	 * @param array<string, mixed> $src Unslashed request data ($_GET or $_POST).
	 * @return array{search:string, grade:string, category:string, price_min:?float, price_max:?float}
	 */
	private function parse_filters( array $src ): array {
		$grade = isset( $src['grade'] ) ? sanitize_text_field( (string) $src['grade'] ) : '';
		if ( ! in_array( $grade, array( 'A', 'B', 'C', 'D', 'F' ), true ) ) {
			$grade = '';
		}

		return array(
			'search'    => isset( $src['s'] ) ? sanitize_text_field( (string) $src['s'] ) : '',
			'grade'     => $grade,
			'category'  => isset( $src['product_cat'] ) ? sanitize_title( (string) $src['product_cat'] ) : '',
			'price_min' => isset( $src['price_min'] ) && '' !== $src['price_min'] ? (float) $src['price_min'] : null,
			'price_max' => isset( $src['price_max'] ) && '' !== $src['price_max'] ? (float) $src['price_max'] : null,
		);
	}

	/**
	 * @param array<string, mixed> $filters
	 */
	private function has_active_filters( array $filters ): bool {
		return ( '' !== ( $filters['search'] ?? '' ) )
			|| ( '' !== ( $filters['grade'] ?? '' ) )
			|| ( '' !== ( $filters['category'] ?? '' ) )
			|| ( null !== ( $filters['price_min'] ?? null ) )
			|| ( null !== ( $filters['price_max'] ?? null ) );
	}

	/**
	 * Render the paginated results block (count header, pagination, table) for a
	 * filter set. Shared by the initial page render and the AJAX handler.
	 *
	 * @param array<string, mixed> $filters
	 * @param int                  $paged
	 */
	private function render_results_block( array $filters, int $paged ): void {
		$per_page = self::PER_PAGE;

		// Build the full filtered, scored result set once, then page in PHP. The
		// summary already scores every product, so a second full scan here is
		// consistent with the page's existing cost profile.
		$all_rows    = $this->get_filtered_rows( $filters );
		$total_count = count( $all_rows );
		$total_pages = (int) ceil( $total_count / $per_page );
		$paged       = max( 1, min( $paged, max( 1, $total_pages ) ) );
		$products    = array_slice( $all_rows, ( $paged - 1 ) * $per_page, $per_page );

		if ( empty( $products ) ) {
			?>
			<div class="cc-card">
				<div class="cc-empty-state">
					<span class="dashicons dashicons-products"></span>
					<p>
						<?php
						if ( $this->has_active_filters( $filters ) ) {
							echo esc_html__( 'No products match your filters.', 'clustova-commerce' );
						} else {
							echo esc_html__( 'No published products found.', 'clustova-commerce' );
						}
						?>
					</p>
				</div>
			</div>
			<?php
		} else {
			?>
			<div class="cc-card">
				<div class="cc-card-header">
					<h2 class="cc-card-title">
						<span class="dashicons dashicons-list-view"></span>
						<?php echo esc_html__( 'Product Scores', 'clustova-commerce' ); ?>
					</h2>
					<p class="cc-card-desc">
						<?php
						printf(
							/* translators: %d: total count */
							esc_html( _n( '%d product', '%d products', absint( $total_count ), 'clustova-commerce' ) ),
							absint( $total_count )
						);
						?>
					</p>
				</div>
				<?php $this->render_pagination( $paged, $total_pages, $total_count, $per_page, 'top', $filters ); ?>
				<?php $this->render_table( $products ); ?>
				<?php $this->render_pagination( $paged, $total_pages, $total_count, $per_page, 'bottom', $filters ); ?>
			</div>
			<?php
		}
	}

	/**
	 * @param array<string, mixed> $summary
	 */
	private function render_summary_strip( array $summary ): void {
		$average  = (float) ( $summary['average'] ?? 0 );
		$grades   = $summary['grades'] ?? array();
		$total    = $summary['total'] ?? 0;

		$grade_order = array( 'A', 'B', 'C', 'D', 'F' );

		?>
		<div class="cc-stat-strip">
			<div class="cc-stat-chip">
				<span class="dashicons dashicons-chart-bar"></span>
				<div class="cc-stat-content">
					<p class="cc-stat-label"><?php echo esc_html__( 'Average Score', 'clustova-commerce' ); ?></p>
					<p class="cc-stat-value"><?php echo esc_html( (string) round( $average, 1 ) ); ?>%</p>
				</div>
			</div>

			<div class="cc-stat-chip">
				<span class="dashicons dashicons-tag"></span>
				<div class="cc-stat-content">
					<p class="cc-stat-label"><?php echo esc_html__( 'Products Scored', 'clustova-commerce' ); ?></p>
					<p class="cc-stat-value"><?php echo absint( $total ); ?></p>
				</div>
			</div>

			<?php foreach ( $grade_order as $grade ) : ?>
				<?php $grade_count = absint( $grades[ $grade ] ?? 0 ); ?>
				<div class="cc-stat-chip">
					<div class="cc-stat-content">
						<p class="cc-stat-label">
							<?php
							/* translators: %s: product health grade letter (A–F). */
							echo esc_html( sprintf( __( 'Grade %s', 'clustova-commerce' ), $grade ) );
							?>
						</p>
						<p class="cc-stat-value">
							<span class="cc-badge cc-badge-<?php echo esc_attr( strtolower( $grade ) ); ?>">
								<?php echo absint( $grade_count ); ?>
							</span>
						</p>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 */
	private function render_table( array $rows ): void {
		?>
		<table class="widefat">
			<thead>
				<tr>
					<th><?php echo esc_html__( 'Product', 'clustova-commerce' ); ?></th>
					<th style="width:80px;"><?php echo esc_html__( 'Score', 'clustova-commerce' ); ?></th>
					<th style="width:80px;"><?php echo esc_html__( 'Grade', 'clustova-commerce' ); ?></th>
					<th><?php echo esc_html__( 'Top Issues', 'clustova-commerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td>
							<?php
							$product_id   = absint( $row['product_id'] ?? 0 );
							$product_name = $row['name'] ?? '';
							if ( $product_id > 0 ) {
								printf(
									'<a href="%s" style="font-weight:500;">%s</a>',
									esc_url( get_edit_post_link( $product_id ) ),
									esc_html( $product_name )
								);
							} else {
								echo '<strong>' . esc_html( $product_name ) . '</strong>';
							}

							if ( $product_id > 0 ) {
								$this->render_product_actions( $product_id, $row );
							}
							?>
						</td>
						<td><strong><?php echo esc_html( (string) ( $row['percentage'] ?? 0 ) ); ?>%</strong></td>
						<td>
							<?php
							$grade = $row['grade'] ?? 'F';
							printf(
								'<span class="cc-badge cc-badge-%s">%s</span>',
								esc_attr( strtolower( $grade ) ),
								esc_html( $grade )
							);
							?>
						</td>
						<td>
							<?php
							$issues = $row['issues'] ?? array();
							if ( ! empty( $issues ) ) {
								$top = array_slice( $issues, 0, 2 );
								$list = array_map(
									function ( $issue ) {
										return '<span class="cc-issue-chip">' . esc_html( $issue ) . '</span>';
									},
									$top
								);
								echo wp_kses_post( implode( ' ', $list ) );
							} else {
								echo '<span class="cc-text-muted"><em>' . esc_html__( 'No issues', 'clustova-commerce' ) . '</em></span>';
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render integrations supplied by active add-ons for a scored product.
	 *
	 * Actions use a small structured contract so this page remains responsible
	 * for escaping every label, URL, class name, and data attribute it outputs.
	 *
	 * @param int                  $product_id WooCommerce product ID.
	 * @param array<string, mixed> $row        Scored product row.
	 */
	private function render_product_actions( int $product_id, array $row ): void {
		/**
		 * Filter the actions displayed below a product on the GEO Health page.
		 *
		 * @param array<string, array<string, mixed>> $actions    Action definitions.
		 * @param int                                 $product_id WooCommerce product ID.
		 * @param array<string, mixed>                $row        Scored product row.
		 */
		$actions = apply_filters( 'clustova/geo_health/product_actions', array(), $product_id, $row );
		if ( ! is_array( $actions ) || empty( $actions ) ) {
			return;
		}

		echo '<div class="cc-product-actions">';
		foreach ( $actions as $action ) {
			if ( ! is_array( $action ) || empty( $action['label'] ) || empty( $action['url'] ) ) {
				continue;
			}

			$classes = array_filter(
				array_map(
					'sanitize_html_class',
					preg_split( '/\s+/', (string) ( $action['class'] ?? 'button button-small' ) ) ?: array()
				)
			);
			$data    = is_array( $action['data'] ?? null ) ? $action['data'] : array();

			printf(
				'<a href="%s" class="%s"',
				esc_url( (string) $action['url'] ),
				esc_attr( implode( ' ', $classes ) )
			);

			foreach ( $data as $name => $value ) {
				$name = sanitize_key( (string) $name );
				if ( 0 !== strpos( $name, 'data-' ) ) {
					continue;
				}
				printf( ' %s="%s"', esc_attr( $name ), esc_attr( (string) $value ) );
			}

			printf( '>%s</a>', esc_html( (string) $action['label'] ) );
		}
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $filters     Active filter values.
	 * @param bool                 $has_filters Whether any filter is active.
	 */
	private function render_filter_bar( array $filters, bool $has_filters ): void {
		$search       = (string) ( $filters['search'] ?? '' );
		$grade_filter = (string) ( $filters['grade'] ?? '' );
		$category     = (string) ( $filters['category'] ?? '' );
		$price_min    = $filters['price_min'] ?? null;
		$price_max    = $filters['price_max'] ?? null;

		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $categories ) ) {
			$categories = array();
		}
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="cc-filter-bar">
			<input type="hidden" name="page" value="clustova-health">
			<div class="cc-filter-bar-item cc-filter-bar-grow">
				<label for="cc-health-search"><?php echo esc_html__( 'Search', 'clustova-commerce' ); ?></label>
				<input type="search" id="cc-health-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php echo esc_attr__( 'Product name or SKU…', 'clustova-commerce' ); ?>">
			</div>
			<div class="cc-filter-bar-item">
				<label for="cc-health-category"><?php echo esc_html__( 'Category', 'clustova-commerce' ); ?></label>
				<select id="cc-health-category" name="product_cat">
					<option value=""><?php echo esc_html__( 'All Categories', 'clustova-commerce' ); ?></option>
					<?php foreach ( $categories as $term ) : ?>
						<option value="<?php echo esc_attr( $term->slug ); ?>" <?php selected( $category, $term->slug ); ?>>
							<?php echo esc_html( $term->name ); ?> (<?php echo absint( $term->count ); ?>)
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="cc-filter-bar-item">
				<label for="cc-health-grade"><?php echo esc_html__( 'Grade', 'clustova-commerce' ); ?></label>
				<select id="cc-health-grade" name="grade">
					<option value=""><?php echo esc_html__( 'All Grades', 'clustova-commerce' ); ?></option>
					<?php foreach ( array( 'A', 'B', 'C', 'D', 'F' ) as $g ) : ?>
						<option value="<?php echo esc_attr( $g ); ?>" <?php selected( $grade_filter, $g ); ?>><?php echo esc_html( $g ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="cc-filter-bar-item">
				<label for="cc-health-price-min"><?php echo esc_html__( 'Price range', 'clustova-commerce' ); ?></label>
				<div class="cc-price-range">
					<input type="number" id="cc-health-price-min" name="price_min" min="0" step="0.01" inputmode="decimal" value="<?php echo null === $price_min ? '' : esc_attr( (string) $price_min ); ?>" placeholder="<?php echo esc_attr__( 'Min', 'clustova-commerce' ); ?>">
					<span class="cc-price-range-sep">&ndash;</span>
					<input type="number" id="cc-health-price-max" name="price_max" min="0" step="0.01" inputmode="decimal" value="<?php echo null === $price_max ? '' : esc_attr( (string) $price_max ); ?>" placeholder="<?php echo esc_attr__( 'Max', 'clustova-commerce' ); ?>">
				</div>
			</div>
			<div class="cc-filter-bar-item cc-filter-bar-actions">
				<button type="submit" class="button button-primary"><?php echo esc_html__( 'Apply filters', 'clustova-commerce' ); ?></button>
				<?php if ( $has_filters ) : ?>
					<a class="button button-link cc-filter-reset" href="<?php echo esc_url( menu_page_url( 'clustova-health', false ) ); ?>"><?php echo esc_html__( 'Reset', 'clustova-commerce' ); ?></a>
				<?php endif; ?>
			</div>
		</form>
		<?php
	}

	/**
	 * Render a pagination bar with a result-count label and page links.
	 *
	 * @param int    $current     Current page (1-based).
	 * @param int    $total       Total number of pages.
	 * @param int    $total_count Total matching products.
	 * @param int    $per_page    Rows per page.
	 * @param string               $position    'top' or 'bottom' (controls styling/border).
	 * @param array<string, mixed> $filters     Active filters, preserved in links.
	 */
	private function render_pagination( int $current, int $total, int $total_count, int $per_page, string $position, array $filters ): void {
		if ( $total_count < 1 ) {
			return;
		}

		$first = ( ( $current - 1 ) * $per_page ) + 1;
		$last  = min( $current * $per_page, $total_count );

		// Preserve active filters in pagination links (no state change). These
		// double as the no-JS fallback; the AJAX handler reads the same keys.
		$base_args = array( 'paged' => '%#%' );
		if ( '' !== ( $filters['search'] ?? '' ) ) {
			$base_args['s'] = (string) $filters['search'];
		}
		if ( '' !== ( $filters['grade'] ?? '' ) ) {
			$base_args['grade'] = (string) $filters['grade'];
		}
		if ( '' !== ( $filters['category'] ?? '' ) ) {
			$base_args['product_cat'] = (string) $filters['category'];
		}
		if ( null !== ( $filters['price_min'] ?? null ) ) {
			$base_args['price_min'] = (string) $filters['price_min'];
		}
		if ( null !== ( $filters['price_max'] ?? null ) ) {
			$base_args['price_max'] = (string) $filters['price_max'];
		}

		$base = add_query_arg( $base_args, menu_page_url( 'clustova-health', false ) );

		$links = $total > 1 ? paginate_links(
			array(
				'base'      => $base,
				'format'    => '',
				'current'   => $current,
				'total'     => $total,
				'prev_text' => __( '&laquo;', 'clustova-commerce' ),
				'next_text' => __( '&raquo;', 'clustova-commerce' ),
			)
		) : '';

		$position_class = 'bottom' === $position ? 'cc-pagination-bottom' : 'cc-pagination-top';

		echo '<div class="cc-pagination ' . esc_attr( $position_class ) . '">';

		printf(
			'<span class="cc-pagination-count">%s</span>',
			sprintf(
				/* translators: 1: first row number, 2: last row number, 3: total count. */
				esc_html__( 'Showing %1$s&ndash;%2$s of %3$s', 'clustova-commerce' ),
				esc_html( number_format_i18n( $first ) ),
				esc_html( number_format_i18n( $last ) ),
				esc_html( number_format_i18n( $total_count ) )
			)
		);

		if ( $links ) {
			echo '<div class="cc-pagination-links tablenav-pages">' . wp_kses_post( $links ) . '</div>';
		}

		echo '</div>';
	}

	/**
	 * @return array<string, mixed>
	 */
	private function build_summary(): array {
		$all = $this->health_scorer->score_all_products( -1 );

		$sum       = 0.0;
		$count     = 0;
		$grades    = array( 'A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'F' => 0 );

		foreach ( $all as $result ) {
			$percentage = (float) ( $result['percentage'] ?? 0 );
			$grade      = $result['grade'] ?? 'F';

			$sum += $percentage;
			++$count;

			if ( isset( $grades[ $grade ] ) ) {
				++$grades[ $grade ];
			}
		}

		return array(
			'average' => $count > 0 ? round( $sum / $count, 1 ) : 0,
			'total'   => $count,
			'grades'  => $grades,
		);
	}

	/**
	 * Build the full, filtered, scored row set (unpaged). Search and category are
	 * applied at the query level; grade and price are applied in PHP because they
	 * depend on the computed health score / resolved product price.
	 *
	 * @param array<string, mixed> $filters
	 * @return array<int, array<string, mixed>>
	 */
	private function get_filtered_rows( array $filters ): array {
		$search       = (string) ( $filters['search'] ?? '' );
		$grade_filter = (string) ( $filters['grade'] ?? '' );
		$category     = (string) ( $filters['category'] ?? '' );
		$price_min    = $filters['price_min'] ?? null;
		$price_max    = $filters['price_max'] ?? null;

		$query_args = array(
			'status'  => 'publish',
			'orderby' => 'date',
			'order'   => 'DESC',
			'limit'   => -1,
		);

		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		if ( '' !== $category ) {
			$query_args['category'] = array( $category );
		}

		$query = new \WC_Product_Query( $query_args );

		$rows = array();

		foreach ( $query->get_products() as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$price = $product->get_price();
			$price = '' === $price ? null : (float) $price;

			if ( null !== $price_min && ( null === $price || $price < $price_min ) ) {
				continue;
			}
			if ( null !== $price_max && ( null === $price || $price > $price_max ) ) {
				continue;
			}

			$product_id = $product->get_id();
			$score      = $this->health_scorer->score_product( $product_id );
			$grade      = $score['grade'] ?? 'F';

			if ( '' !== $grade_filter && $grade !== $grade_filter ) {
				continue;
			}

			$rows[] = array(
				'product_id' => $product_id,
				'name'       => $product->get_name(),
				'percentage' => $score['percentage'] ?? 0,
				'grade'      => $grade,
				'issues'     => $score['issues'] ?? array(),
			);
		}

		return $rows;
	}
}
