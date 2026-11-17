<?php
/**
 * Per-product ChatGPT feed fields on the WooCommerce product editor:
 * a "ChatGPT Feed" product-data tab (exclude, brand, MPN, condition) and
 * exclude/MPN fields on each variation. Saved through WooCommerce CRUD.
 *
 * The GTIN uses WooCommerce's own "GTIN, UPC, EAN, or ISBN" Inventory field.
 *
 * @package ClustovaCommerce
 */

namespace Clustova\Commerce\Admin;

defined( 'ABSPATH' ) || exit; // Prevent direct file access.

use Clustova\Commerce\Discovery\ProductFeed\FeedItemFactory;

final class ProductFeedFields {

	private const PANEL_ID = 'clustova_chatgpt_feed_data';

	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );

		add_action( 'woocommerce_variation_options', array( $this, 'render_variation_exclude' ), 10, 3 );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation' ), 10, 2 );
	}

	/**
	 * @param array<string, array<string, mixed>> $tabs
	 * @return array<string, array<string, mixed>>
	 */
	public function add_tab( array $tabs ): array {
		$tabs['clustova_chatgpt_feed'] = array(
			'label'    => __( 'ChatGPT Feed', 'clustova-commerce' ),
			'target'   => self::PANEL_ID,
			'class'    => array( 'hide_if_grouped', 'hide_if_external' ),
			'priority' => 75,
		);
		return $tabs;
	}

	public function render_panel(): void {
		global $product_object;
		$product = $product_object instanceof \WC_Product ? $product_object : null;

		$value = static function ( string $key ) use ( $product ): string {
			return null === $product ? '' : (string) $product->get_meta( $key );
		};
		?>
		<div id="<?php echo esc_attr( self::PANEL_ID ); ?>" class="panel woocommerce_options_panel hidden">
			<div class="options_group">
				<?php
				woocommerce_wp_checkbox(
					array(
						'id'          => FeedItemFactory::META_EXCLUDE,
						'label'       => __( 'Exclude from feed', 'clustova-commerce' ),
						'description' => __( 'Leave this product (and all its variations) out of the ChatGPT product feed.', 'clustova-commerce' ),
						'value'       => 'yes' === $value( FeedItemFactory::META_EXCLUDE ) ? 'yes' : 'no',
					)
				);

				woocommerce_wp_text_input(
					array(
						'id'          => FeedItemFactory::META_BRAND,
						'label'       => __( 'Brand', 'clustova-commerce' ),
						'desc_tip'    => true,
						'description' => __( 'Overrides the brand from WooCommerce Brands or a Brand attribute. Leave empty to detect it automatically.', 'clustova-commerce' ),
						'value'       => $value( FeedItemFactory::META_BRAND ),
					)
				);

				woocommerce_wp_text_input(
					array(
						'id'          => FeedItemFactory::META_MPN,
						'label'       => __( 'MPN', 'clustova-commerce' ),
						'desc_tip'    => true,
						'description' => __( 'Manufacturer part number, exactly as the manufacturer writes it. Leave empty if there is none — do not invent one.', 'clustova-commerce' ),
						'value'       => $value( FeedItemFactory::META_MPN ),
					)
				);

				woocommerce_wp_select(
					array(
						'id'      => FeedItemFactory::META_CONDITION,
						'label'   => __( 'Condition', 'clustova-commerce' ),
						'options' => array(
							''            => __( 'Use feed default', 'clustova-commerce' ),
							'new'         => __( 'New', 'clustova-commerce' ),
							'refurbished' => __( 'Refurbished', 'clustova-commerce' ),
							'used'        => __( 'Used', 'clustova-commerce' ),
						),
						'value'   => $value( FeedItemFactory::META_CONDITION ),
					)
				);
				?>
				<p class="form-field">
					<span class="description">
						<?php esc_html_e( 'The GTIN comes from the “GTIN, UPC, EAN, or ISBN” field on the Inventory tab.', 'clustova-commerce' ); ?>
					</span>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * WooCommerce verifies the product meta-box nonce before firing this hook.
	 */
	public function save_product( \WC_Product $product ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by WC_Admin_Meta_Boxes::save_meta_boxes().
		$product->update_meta_data( FeedItemFactory::META_EXCLUDE, isset( $_POST[ FeedItemFactory::META_EXCLUDE ] ) ? 'yes' : 'no' );

		foreach ( array( FeedItemFactory::META_BRAND, FeedItemFactory::META_MPN ) as $key ) {
			$this->update_text( $product, $key, isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '' );
		}

		$condition = isset( $_POST[ FeedItemFactory::META_CONDITION ] ) ? sanitize_key( wp_unslash( $_POST[ FeedItemFactory::META_CONDITION ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->update_text( $product, FeedItemFactory::META_CONDITION, in_array( $condition, array( 'new', 'refurbished', 'used' ), true ) ? $condition : '' );
	}

	/**
	 * Checkbox in the variation's option row.
	 *
	 * @param int      $loop
	 * @param array    $variation_data
	 * @param \WP_Post $variation
	 */
	public function render_variation_exclude( $loop, $variation_data, $variation ): void {
		$product = wc_get_product( $variation->ID );
		$checked = $product instanceof \WC_Product && 'yes' === $product->get_meta( FeedItemFactory::META_EXCLUDE );
		?>
		<label class="tips" data-tip="<?php esc_attr_e( 'Leave this variation out of the ChatGPT product feed.', 'clustova-commerce' ); ?>">
			<?php esc_html_e( 'Exclude from ChatGPT feed', 'clustova-commerce' ); ?>
			<input type="checkbox" class="checkbox" name="clustova_chatgpt_exclude[<?php echo esc_attr( (string) (int) $loop ); ?>]" value="yes" <?php checked( $checked ); ?>>
		</label>
		<?php
	}

	/**
	 * @param int      $loop
	 * @param array    $variation_data
	 * @param \WP_Post $variation
	 */
	public function render_variation_fields( $loop, $variation_data, $variation ): void {
		$product = wc_get_product( $variation->ID );
		woocommerce_wp_text_input(
			array(
				'id'            => 'clustova_mpn_' . (int) $loop,
				'name'          => 'clustova_mpn[' . (int) $loop . ']',
				'label'         => __( 'MPN (ChatGPT feed)', 'clustova-commerce' ),
				'desc_tip'      => true,
				'description'   => __( 'Manufacturer part number for this variation. Leave empty if there is none.', 'clustova-commerce' ),
				'value'         => $product instanceof \WC_Product ? (string) $product->get_meta( FeedItemFactory::META_MPN ) : '',
				'wrapper_class' => 'form-row form-row-full',
			)
		);
	}

	/**
	 * WooCommerce verifies the "save-variations" nonce before firing this hook.
	 *
	 * @param \WC_Product_Variation $variation
	 * @param int                   $index
	 */
	public function save_variation( $variation, $index ): void {
		if ( ! $variation instanceof \WC_Product ) {
			return;
		}
		$index = (int) $index;

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by WC_AJAX::save_variations().
		$exclude = isset( $_POST['clustova_chatgpt_exclude'][ $index ] );
		$mpn     = isset( $_POST['clustova_mpn'][ $index ] ) ? sanitize_text_field( wp_unslash( $_POST['clustova_mpn'][ $index ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$variation->update_meta_data( FeedItemFactory::META_EXCLUDE, $exclude ? 'yes' : 'no' );
		$this->update_text( $variation, FeedItemFactory::META_MPN, $mpn );
	}

	private function update_text( \WC_Product $product, string $key, string $value ): void {
		$value = trim( $value );
		if ( '' === $value ) {
			$product->delete_meta_data( $key );
		} else {
			$product->update_meta_data( $key, $value );
		}
	}
}
