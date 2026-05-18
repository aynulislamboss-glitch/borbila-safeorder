<?php
/**
 * Partial payment support.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds COD advance / partial payment metadata and status.
 */
class BOS_Partial_Payment {

	const STATUS          = 'wc-partially-paid';
	const STATUS_SLUG     = 'partially-paid';
	const META_ENABLED    = '_bos_partial_payment_enabled';
	const META_ORIGINAL   = '_bos_original_total';
	const META_ADVANCE    = '_bos_advance_paid';
	const META_DUE        = '_bos_due_amount';
	const META_MODE       = '_bos_partial_payment_mode';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'init', array( $this, 'register_order_status' ) );
		add_filter( 'wc_order_statuses', array( $this, 'add_order_status_label' ) );
		add_filter( 'bos_countable_order_statuses', array( $this, 'add_partial_status_to_countable_statuses' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_styles' ) );
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'render_checkout_breakdown' ), 20 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_classic_order_meta' ), 30, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'save_store_api_order_meta' ), 30, 2 );
		add_filter( 'woocommerce_cod_process_payment_order_status', array( $this, 'maybe_use_partial_status_for_cod' ), 20, 2 );
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'maybe_use_partial_status_after_payment' ), 20, 3 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_legacy_payment_column' ), 35 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_payment_column' ), 35, 2 );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_hpos_payment_column' ), 35 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_hpos_payment_column' ), 35, 2 );
	}

	/**
	 * Registers custom order status.
	 *
	 * @return void
	 */
	public function register_order_status() {
		register_post_status(
			self::STATUS,
			array(
				'label'                     => _x( 'Partially Paid', 'Order status', 'borbila-safeorder' ),
				'public'                    => true,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: order count */
				'label_count'               => _n_noop( 'Partially Paid <span class="count">(%s)</span>', 'Partially Paid <span class="count">(%s)</span>', 'borbila-safeorder' ),
			)
		);
	}

	/**
	 * Adds status to WooCommerce status list.
	 *
	 * @param array $statuses Statuses.
	 * @return array
	 */
	public function add_order_status_label( $statuses ) {
		$new_statuses = array();

		foreach ( $statuses as $key => $label ) {
			$new_statuses[ $key ] = $label;

			if ( 'wc-processing' === $key ) {
				$new_statuses[ self::STATUS ] = __( 'Partially Paid', 'borbila-safeorder' );
			}
		}

		if ( ! isset( $new_statuses[ self::STATUS ] ) ) {
			$new_statuses[ self::STATUS ] = __( 'Partially Paid', 'borbila-safeorder' );
		}

		return $new_statuses;
	}

	/**
	 * Includes partially paid orders in Phase 1 order limit counts.
	 *
	 * @param array $statuses Statuses.
	 * @return array
	 */
	public function add_partial_status_to_countable_statuses( $statuses ) {
		$statuses[] = self::STATUS;

		return array_values( array_unique( $statuses ) );
	}

	/**
	 * Enqueues checkout styling for partial payment.
	 *
	 * @return void
	 */
	public function enqueue_checkout_styles() {
		if ( self::is_enabled() && function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() ) {
			wp_enqueue_style( 'bos-checkout', BOS_PLUGIN_URL . 'assets/css/checkout.css', array(), BOS_VERSION );
		}
	}

	/**
	 * Renders checkout payment breakdown.
	 *
	 * @return void
	 */
	public function render_checkout_breakdown() {
		$breakdown = self::calculate_for_cart();

		if ( empty( $breakdown['enabled'] ) || $breakdown['due'] <= 0 ) {
			return;
		}

		?>
		<div class="bos-partial-checkout">
			<strong><?php esc_html_e( 'Advance Payment Required', 'borbila-safeorder' ); ?></strong>
			<table>
				<tbody>
					<tr>
						<th><?php esc_html_e( 'Total', 'borbila-safeorder' ); ?></th>
						<td><?php echo wp_kses_post( wc_price( $breakdown['total'] ) ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Advance', 'borbila-safeorder' ); ?></th>
						<td><?php echo wp_kses_post( wc_price( $breakdown['advance'] ) ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Due amount', 'borbila-safeorder' ); ?></th>
						<td><?php echo wp_kses_post( wc_price( $breakdown['due'] ) ); ?></td>
					</tr>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Saves partial payment meta for classic checkout.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Checkout data.
	 * @return void
	 */
	public function save_classic_order_meta( $order, $data ) {
		$this->save_order_meta( $order );
	}

	/**
	 * Saves partial payment meta for Store API checkout.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WP_REST_Request $request Request.
	 * @return void
	 */
	public function save_store_api_order_meta( $order, $request ) {
		$this->save_order_meta( $order );
	}

	/**
	 * Saves partial payment metadata.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function save_order_meta( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$breakdown = self::calculate_for_order( $order );

		$order->update_meta_data( self::META_ENABLED, ! empty( $breakdown['enabled'] ) ? 'yes' : 'no' );
		$order->update_meta_data( self::META_ORIGINAL, wc_format_decimal( $breakdown['total'] ) );
		$order->update_meta_data( self::META_ADVANCE, wc_format_decimal( $breakdown['advance'] ) );
		$order->update_meta_data( self::META_DUE, wc_format_decimal( $breakdown['due'] ) );
		$order->update_meta_data( self::META_MODE, sanitize_key( $breakdown['mode'] ) );
		$order->update_meta_data( 'advance_paid', wc_format_decimal( $breakdown['advance'] ) );
		$order->update_meta_data( 'due_amount', wc_format_decimal( $breakdown['due'] ) );
	}

	/**
	 * Uses partial status for COD orders with due amount.
	 *
	 * @param string   $status Status.
	 * @param WC_Order $order  Order.
	 * @return string
	 */
	public function maybe_use_partial_status_for_cod( $status, $order ) {
		return self::order_has_due( $order ) ? self::STATUS_SLUG : $status;
	}

	/**
	 * Uses partial status after payment if due amount remains.
	 *
	 * @param string        $status   Status.
	 * @param int           $order_id Order ID.
	 * @param WC_Order|bool $order    Order.
	 * @return string
	 */
	public function maybe_use_partial_status_after_payment( $status, $order_id, $order = false ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( absint( $order_id ) );

		return self::order_has_due( $order ) ? self::STATUS_SLUG : $status;
	}

	/**
	 * Calculates partial payment for current cart.
	 *
	 * @return array
	 */
	public static function calculate_for_cart() {
		$total = BOS_Cart_Snapshot::get_current_total();

		if ( ! self::is_enabled() || ! self::cart_matches_rules() || $total <= 0 ) {
			return self::empty_breakdown( $total );
		}

		return self::calculate_amounts( $total );
	}

	/**
	 * Calculates partial payment for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function calculate_for_order( $order ) {
		$total = $order instanceof WC_Order ? (float) $order->get_total( 'edit' ) : 0;

		if ( ! self::is_enabled() || ! self::order_matches_rules( $order ) || $total <= 0 ) {
			return self::empty_breakdown( $total );
		}

		return self::calculate_amounts( $total );
	}

	/**
	 * Checks if partial payment is enabled.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$settings = BOS_Settings::get_settings();

		return ! empty( $settings['partial_payment_enabled'] );
	}

	/**
	 * Checks if an order has partial due amount.
	 *
	 * @param WC_Order|false $order Order.
	 * @return bool
	 */
	public static function order_has_due( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		$due = (float) $order->get_meta( self::META_DUE, true );

		if ( $due <= 0 ) {
			$due = (float) $order->get_meta( 'due_amount', true );
		}

		return $due > 0;
	}

	/**
	 * Adds payment column for legacy orders.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_legacy_payment_column( $columns ) {
		return $this->insert_payment_column( $columns );
	}

	/**
	 * Adds payment column for HPOS.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_hpos_payment_column( $columns ) {
		return $this->insert_payment_column( $columns );
	}

	/**
	 * Renders legacy payment column.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_legacy_payment_column( $column, $post_id ) {
		if ( 'bos_payment' === $column ) {
			$this->render_payment_badge( wc_get_order( $post_id ) );
		}
	}

	/**
	 * Renders HPOS payment column.
	 *
	 * @param string   $column Column.
	 * @param WC_Order $order  Order.
	 * @return void
	 */
	public function render_hpos_payment_column( $column, $order ) {
		if ( 'bos_payment' === $column ) {
			$this->render_payment_badge( $order );
		}
	}

	/**
	 * Inserts payment column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	private function insert_payment_column( $columns ) {
		$new_columns = array();

		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;

			if ( 'order_status' === $key ) {
				$new_columns['bos_payment'] = __( 'Payment', 'borbila-safeorder' );
			}
		}

		if ( ! isset( $new_columns['bos_payment'] ) ) {
			$new_columns['bos_payment'] = __( 'Payment', 'borbila-safeorder' );
		}

		return $new_columns;
	}

	/**
	 * Renders payment badge.
	 *
	 * @param WC_Order|false $order Order.
	 * @return void
	 */
	private function render_payment_badge( $order ) {
		if ( ! $order instanceof WC_Order || ! self::order_has_due( $order ) ) {
			echo '<span class="bos-muted">&mdash;</span>';
			return;
		}

		$due = (float) $order->get_meta( self::META_DUE, true );
		$due = $due > 0 ? $due : (float) $order->get_meta( 'due_amount', true );

		printf(
			'<span class="bos-payment-badge">%1$s</span><small class="bos-due-small">%2$s</small>',
			esc_html__( 'Partially Paid', 'borbila-safeorder' ),
			esc_html( sprintf( __( 'Due: %s', 'borbila-safeorder' ), wp_strip_all_tags( wc_price( $due ) ) ) )
		);
	}

	/**
	 * Calculates amounts from a total.
	 *
	 * @param float $total Total.
	 * @return array
	 */
	private static function calculate_amounts( $total ) {
		$settings = BOS_Settings::get_settings();
		$mode     = in_array( $settings['partial_payment_mode'], array( 'fixed', 'percentage' ), true ) ? $settings['partial_payment_mode'] : 'fixed';

		if ( 'percentage' === $mode ) {
			$advance = $total * min( 100, max( 1, (float) $settings['partial_percentage'] ) ) / 100;
		} else {
			$advance = (float) $settings['partial_fixed_amount'];
		}

		$advance = min( $total, max( 0, $advance ) );
		$advance = round( $advance, wc_get_price_decimals() );
		$due     = max( 0, round( $total - $advance, wc_get_price_decimals() ) );

		return array(
			'enabled' => $advance > 0 && $due > 0,
			'total'   => $total,
			'advance' => $advance,
			'due'     => $due,
			'mode'    => $mode,
		);
	}

	/**
	 * Returns an empty breakdown.
	 *
	 * @param float $total Total.
	 * @return array
	 */
	private static function empty_breakdown( $total = 0 ) {
		$settings = BOS_Settings::get_settings();

		return array(
			'enabled' => false,
			'total'   => (float) $total,
			'advance' => 0,
			'due'     => 0,
			'mode'    => sanitize_key( $settings['partial_payment_mode'] ),
		);
	}

	/**
	 * Checks if current cart matches rule scope.
	 *
	 * @return bool
	 */
	private static function cart_matches_rules() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}

		$settings = BOS_Settings::get_settings();
		$scope    = sanitize_key( $settings['partial_rule_scope'] );

		if ( 'global' === $scope ) {
			return true;
		}

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$product_id = isset( $cart_item['product_id'] ) ? absint( $cart_item['product_id'] ) : 0;

			if ( self::product_matches_scope( $product_id, $scope, $settings ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks if order items match rule scope.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function order_matches_rules( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		$settings = BOS_Settings::get_settings();
		$scope    = sanitize_key( $settings['partial_rule_scope'] );

		if ( 'global' === $scope ) {
			return true;
		}

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product_id = $item instanceof WC_Order_Item_Product ? absint( $item->get_product_id() ) : 0;

			if ( self::product_matches_scope( $product_id, $scope, $settings ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks a product against configured scope.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $scope      Scope.
	 * @param array  $settings   Settings.
	 * @return bool
	 */
	private static function product_matches_scope( $product_id, $scope, $settings ) {
		if ( ! $product_id ) {
			return false;
		}

		if ( 'products' === $scope ) {
			return in_array( $product_id, self::parse_id_list( $settings['partial_product_ids'] ), true );
		}

		if ( 'categories' === $scope ) {
			$category_ids = self::parse_id_list( $settings['partial_category_ids'] );

			return ! empty( $category_ids ) && has_term( $category_ids, 'product_cat', $product_id );
		}

		return false;
	}

	/**
	 * Parses comma-separated IDs.
	 *
	 * @param string $ids IDs.
	 * @return array
	 */
	private static function parse_id_list( $ids ) {
		return array_values( array_unique( array_filter( array_map( 'absint', explode( ',', (string) $ids ) ) ) ) );
	}
}
