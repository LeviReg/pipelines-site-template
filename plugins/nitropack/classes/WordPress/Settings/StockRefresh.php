<?php
namespace NitroPack\WordPress\Settings;

use NitroPack\WordPress\Nitropack;

class StockRefresh {
	private static $instance = null;
	public $option_name;
	/**
	 * Stock quantities before wc_update_product_stock() (orders) writes the new one, by product ID.
	 * @var array<int, int|float|null>
	 */
	private $stock_before = [];
	public function __construct() {
		add_action( 'wp_ajax_nitropack_set_stock_reduce_status', [ $this, 'nitropack_set_stock_reduce_status' ] );
		add_action( 'woocommerce_variation_before_set_stock', [ $this, 'remember_stock_before' ], 10, 1 );
		add_action( 'woocommerce_product_before_set_stock', [ $this, 'remember_stock_before' ], 10, 1 );
		add_action( 'woocommerce_variation_set_stock', [ $this, 'invalidate_pages_on_product_stock_change' ], 10, 1 );
		add_action( 'woocommerce_product_set_stock', [ $this, 'invalidate_pages_on_product_stock_change' ], 10, 1 );
		$this->option_name = 'nitropack-stockReduceStatus';
	}
	public static function getInstance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}
	/**
	 * AJAX - enable or disable the setting in Dashboard
	 * @return void
	 */
	public function nitropack_set_stock_reduce_status() {
		nitropack_verify_ajax_nonce( $_REQUEST );
		$option = (int) ! empty( $_POST["data"]["stockReduceStatus"] );
		$updated = update_option( $this->option_name, $option );
		if ( $updated ) {
			Nitropack::getInstance()->getLogger()->notice( 'Stock Reduce Status is ' . ( $option === 1 ? 'enabled' : 'disabled' ) );
			nitropack_json_and_exit( array( "type" => "success", "message" => nitropack_admin_toast_msgs( 'success' ), "stockReduceStatus" => $option ) );
		} else {
			Nitropack::getInstance()->getLogger()->error( 'Stock Reduce Status cannot be' . ( $option === 1 ? 'enabled' : 'disabled' ) );
			nitropack_json_and_exit( array(
				"type" => "error",
				"message" => nitropack_admin_toast_msgs( 'error' )
			) );
		}
	}
	/**
	 * Remembers the stored stock quantity before wc_update_product_stock() changes it. That function writes the new
	 * quantity into the product's data before woocommerce_product_set_stock fires, so get_data() can't tell the old one
	 * there. The data (not get_stock_quantity(), which includes unsaved changes) holds what is stored: a product save
	 * runs through here too, with the new quantity still pending.
	 * @param \WC_Product $product_with_stock
	 * @return void
	 */
	public function remember_stock_before( $product_with_stock ) {
		if ( $product_with_stock && $product_with_stock->managing_stock() ) {
			$product_data = $product_with_stock->get_data();
			$this->stock_before[ (int) $product_with_stock->get_id()] = isset( $product_data['stock_quantity'] ) ? $product_data['stock_quantity'] : null;
		}
	}
	/**
	 * The quantity the product had before this change, and forgets it. Remembered by remember_stock_before() when
	 * wc_update_product_stock() runs; otherwise the product's data still holds the stored (old) quantity.
	 * @param \WC_Product $product_with_stock
	 * @return int|float|string|null
	 */
	private function take_old_stock( $product_with_stock ) {
		$product_id = (int) $product_with_stock->get_id();
		if ( array_key_exists( $product_id, $this->stock_before ) ) {
			$old_stock = $this->stock_before[ $product_id ];
			unset( $this->stock_before[ $product_id ] );
			return $old_stock;
		}
		$product_data = $product_with_stock->get_data();
		return isset( $product_data['stock_quantity'] ) ? $product_data['stock_quantity'] : null;
	}
	/**
	 * Invalidates (never purges) the product page when its stock changes. When the product goes out of stock or comes
	 * back in stock (the quantity crosses zero) the related pages are invalidated too: shop and listings, its terms.
	 * A variation refreshes its parent product's page. Does nothing when the quantity did not change.
	 * @param \WC_Product $product_with_stock The WooCommerce product object.
	 * @return void
	 */
	public function invalidate_pages_on_product_stock_change( $product_with_stock ) {
		if ( (int) get_option( $this->option_name ) !== 1 || ! $product_with_stock->managing_stock() ) {
			return;
		}
		$product_id = (int) $product_with_stock->get_id();
		$old_stock = $this->take_old_stock( $product_with_stock );
		$new_stock = $product_with_stock->get_stock_quantity();
		// wc_update_product_stock() fires the stock hooks even when the quantity is unchanged (e.g. a sync sets it again).
		if ( (float) $old_stock === (float) $new_stock && is_numeric( $old_stock ) === is_numeric( $new_stock ) ) {
			return;
		}
		// An unknown quantity (null: stock was not managed before) counts as in stock, as unmanaged products are.
		$was_in_stock = ! is_numeric( $old_stock ) || (float) $old_stock > 0;
		$is_in_stock = ! is_numeric( $new_stock ) || (float) $new_stock > 0;

		$parent_id = (int) $product_with_stock->get_parent_id();
		// A variation going out of/back in stock only matters to the listings when the parent product as a whole does:
		// the parent stays available as long as any other variation is in stock.
		// Nothing to look up when both states are already "in stock": the lookup could only set them to that.
		if ( $parent_id && ! ( $was_in_stock && $is_in_stock ) && $this->has_other_variation_in_stock( $parent_id, $product_id ) ) {
			$was_in_stock = true;
			$is_in_stock = true;
		}

		$post = get_post( $parent_id ?: $product_id );
		if ( ! $post ) {
			return;
		}
		$service = \NitroPack\WordPress\Invalidations\InvalidationService::getInstance();
		if ( $was_in_stock !== $is_in_stock ) {
			$reason = $is_in_stock ? "back in stock" : "out of stock";
			$service->clean_post_cache( $post, [ 'added' => $service->get_taxonomies( $post ) ], true, sprintf( "Invalidate related pages due to %s change on product '%s'", $reason, $post->post_title ) );
		} else {
			// Still in (or still out of) stock: only the product page. [] rather than null, so no term pages are added.
			$service->clean_post_cache( $post, [], false, sprintf( "Invalidate stock change on product '%s'", $post->post_title ) );
		}
	}
	/**
	 * Whether any variation of the parent, other than the given one, is currently purchasable-in-stock.
	 * @param int $parent_id
	 * @param int $exclude_variation_id The variation that just changed.
	 * @return bool
	 */
	private function has_other_variation_in_stock( $parent_id, $exclude_variation_id ) {
		$parent = wc_get_product( $parent_id );
		if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
			return false;
		}
		// One query for the first published, in-stock sibling instead of loading every variation.
		return (bool) wc_get_products( [
			'parent' => $parent_id,
			'type' => 'variation',
			'status' => 'publish',
			'stock_status' => 'instock',
			'exclude' => [ (int) $exclude_variation_id ],
			'limit' => 1,
			'return' => 'ids',
		] );
	}
	/**
	 * Renders the setting in Dashboard
	 * @return void
	 */
	public function render() {
		$stockReduceStatus = get_option( $this->option_name );
		?>
		<div class="nitro-option" id="real-time-stock-refresh-widget">
			<div class="nitro-option-main">
				<div class="text-box">
					<h6><?php esc_html_e( 'Real-time Stock Refresh', 'nitropack' ); ?></h6>
					<p>
						<?php esc_html_e( 'Keeps product availability accurate by refreshing the cache whenever stock levels change. Best for stores that show stock quantities.', 'nitropack' ); ?>
					</p>

				</div>
				<?php $components = new Components();
				$components->render_toggle( 'woo-stock-reduce-status', $stockReduceStatus );
				?>
			</div>
		</div>
		<?php
	}
}
