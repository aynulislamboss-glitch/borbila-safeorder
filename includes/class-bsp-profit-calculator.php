<?php
/**
 * Profit calculation.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calculates and stores order-level profit.
 */
class BSP_Profit_Calculator {

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'calculate_checkout_order' ), 60, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'calculate_store_api_order' ), 60, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'recalculate_on_status_change' ), 20, 4 );
		add_action( 'add_meta_boxes', array( $this, 'add_profit_metabox' ), 25, 2 );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_profit_metabox' ), 30 );
		add_action( 'save_post_shop_order', array( $this, 'save_profit_metabox' ), 30 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_legacy_columns' ), 45 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_columns' ), 45, 2 );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_hpos_columns' ), 45 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_hpos_columns' ), 45, 2 );
		add_filter( 'manage_edit-shop_order_sortable_columns', array( $this, 'sortable_columns' ) );
		add_filter( 'woocommerce_shop_order_list_table_sortable_columns', array( $this, 'sortable_columns' ) );
		add_filter( 'request', array( $this, 'sort_legacy_request' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( $this, 'sort_hpos_request' ) );
	}

	/**
	 * Calculates checkout order profit.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Data.
	 * @return void
	 */
	public function calculate_checkout_order( $order, $data ) {
		self::calculate_order_profit( $order );
	}

	/**
	 * Calculates Store API order profit.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WP_REST_Request $request Request.
	 * @return void
	 */
	public function calculate_store_api_order( $order, $request ) {
		self::calculate_order_profit( $order );
	}

	/**
	 * Recalculates when order status changes.
	 *
	 * @param int      $order_id   Order ID.
	 * @param string   $old_status Old status.
	 * @param string   $new_status New status.
	 * @param WC_Order $order      Order.
	 * @return void
	 */
	public function recalculate_on_status_change( $order_id, $old_status, $new_status, $order ) {
		self::calculate_order_profit( $order );
		$order->save();
	}

	/**
	 * Calculates and stores order profit.
	 *
	 * @param WC_Order|int $order Order.
	 * @return array
	 */
	public static function calculate_order_profit( $order ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( absint( $order ) );

		if ( ! $order ) {
			return array();
		}

		$revenue         = (float) $order->get_total( 'edit' );
		$product_cost    = 0;
		$packaging_cost  = 0;
		$courier_default = 0;
		$return_default  = 0;
		$is_returned     = in_array( $order->get_status(), array( 'refunded', 'returned' ), true ) || false !== strpos( $order->get_status(), 'return' );

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			$quantity   = max( 1, absint( $item->get_quantity() ) );
			$costs      = BSP_Product_Cost::get_costs_for_product( $product_id );

			$product_cost    += (float) $costs['product_cost'] * $quantity;
			$packaging_cost  += (float) $costs['packaging_cost'] * $quantity;
			$courier_default += (float) $costs['courier_charge'] * $quantity;
			$return_default  += $is_returned ? (float) $costs['return_loss'] * $quantity : 0;
		}

		$courier_meta     = $order->get_meta( '_borbila_courier_charge_total', true );
		$return_meta      = $order->get_meta( '_borbila_return_loss', true );
		$transaction_meta = $order->get_meta( '_borbila_transaction_cost', true );
		$courier_charge   = '' === $courier_meta ? $courier_default : (float) wc_format_decimal( $courier_meta );
		$return_loss      = '' === $return_meta ? $return_default : (float) wc_format_decimal( $return_meta );
		$transaction_cost = '' === $transaction_meta ? 0 : (float) wc_format_decimal( $transaction_meta );

		if ( $is_returned && $return_default > 0 && $return_loss <= 0 ) {
			$return_loss = $return_default;
		}

		$net_profit       = $revenue - $product_cost - $packaging_cost - $courier_charge - $return_loss - $transaction_cost;

		$values = array(
			'_borbila_revenue'              => $revenue,
			'_borbila_product_cost_total'   => $product_cost,
			'_borbila_packaging_cost_total' => $packaging_cost,
			'_borbila_courier_charge_total' => $courier_charge,
			'_borbila_return_loss'          => $return_loss,
			'_borbila_transaction_cost'     => $transaction_cost,
			'_borbila_net_profit'           => $net_profit,
		);

		/**
		 * Filters the calculated profit values before they are saved.
		 *
		 * Expected keys match the _borbila_* order meta keys in $values.
		 */
		$values = apply_filters( 'borbila_safeorder_profit_formula', $values, $order );

		foreach ( $values as $key => $value ) {
			$order->update_meta_data( $key, wc_format_decimal( $value ) );
		}

		do_action( 'borbila_safeorder_after_profit_calculated', $order, $values );

		return $values;
	}

	/**
	 * Adds profit metabox.
	 *
	 * @param string          $screen Screen.
	 * @param WP_Post|object $object Object.
	 * @return void
	 */
	public function add_profit_metabox( $screen, $object ) {
		$order_screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop_order' ) : 'woocommerce_page_wc-orders';

		if ( ! in_array( $screen, array( 'shop_order', $order_screen ), true ) ) {
			return;
		}

		add_meta_box(
			'bsp_profit_summary',
			__( 'Borbila Profit Summary', 'borbila-safeorder' ),
			array( $this, 'render_profit_metabox' ),
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * Renders profit metabox.
	 *
	 * @param WP_Post|WC_Order $object Object.
	 * @return void
	 */
	public function render_profit_metabox( $object ) {
		$order = $object instanceof WC_Order ? $object : wc_get_order( $object->ID );

		if ( ! $order ) {
			return;
		}

		$values = self::calculate_order_profit( $order );
		wp_nonce_field( 'bsp_save_profit_' . $order->get_id(), 'bsp_profit_nonce' );
		?>
		<div class="bsp-profit-summary">
			<?php $this->render_profit_row( __( 'Revenue', 'borbila-safeorder' ), $values['_borbila_revenue'] ); ?>
			<?php $this->render_profit_row( __( 'Product cost', 'borbila-safeorder' ), $values['_borbila_product_cost_total'] ); ?>
			<?php $this->render_profit_row( __( 'Packaging cost', 'borbila-safeorder' ), $values['_borbila_packaging_cost_total'] ); ?>
			<label class="bos-field">
				<span><?php esc_html_e( 'Courier charge', 'borbila-safeorder' ); ?></span>
				<input type="number" step="0.01" min="0" name="bsp_courier_charge" value="<?php echo esc_attr( wc_format_decimal( $values['_borbila_courier_charge_total'] ) ); ?>" />
			</label>
			<label class="bos-field">
				<span><?php esc_html_e( 'Return loss', 'borbila-safeorder' ); ?></span>
				<input type="number" step="0.01" min="0" name="bsp_return_loss" value="<?php echo esc_attr( wc_format_decimal( $values['_borbila_return_loss'] ) ); ?>" />
			</label>
			<label class="bos-field">
				<span><?php esc_html_e( 'Transaction cost', 'borbila-safeorder' ); ?></span>
				<input type="number" step="0.01" min="0" name="bsp_transaction_cost" value="<?php echo esc_attr( wc_format_decimal( $values['_borbila_transaction_cost'] ) ); ?>" />
			</label>
			<?php $this->render_profit_row( __( 'Net profit', 'borbila-safeorder' ), $values['_borbila_net_profit'], true ); ?>
		</div>
		<?php
	}

	/**
	 * Saves manual profit inputs.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function save_profit_metabox( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! $order_id || empty( $_POST['bsp_profit_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsp_profit_nonce'] ) ), 'bsp_save_profit_' . $order_id ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_shop_order', $order_id ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$order->update_meta_data( '_borbila_courier_charge_total', isset( $_POST['bsp_courier_charge'] ) ? wc_format_decimal( wp_unslash( $_POST['bsp_courier_charge'] ) ) : 0 );
		$order->update_meta_data( '_borbila_return_loss', isset( $_POST['bsp_return_loss'] ) ? wc_format_decimal( wp_unslash( $_POST['bsp_return_loss'] ) ) : 0 );
		$order->update_meta_data( '_borbila_transaction_cost', isset( $_POST['bsp_transaction_cost'] ) ? wc_format_decimal( wp_unslash( $_POST['bsp_transaction_cost'] ) ) : 0 );
		self::calculate_order_profit( $order );
		$order->save();
	}

	/**
	 * Adds legacy order columns.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_legacy_columns( $columns ) {
		return $this->insert_columns( $columns );
	}

	/**
	 * Adds HPOS order columns.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_hpos_columns( $columns ) {
		return $this->insert_columns( $columns );
	}

	/**
	 * Renders legacy columns.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_legacy_columns( $column, $post_id ) {
		$this->render_columns( $column, wc_get_order( $post_id ) );
	}

	/**
	 * Renders HPOS columns.
	 *
	 * @param string   $column Column.
	 * @param WC_Order $order  Order.
	 * @return void
	 */
	public function render_hpos_columns( $column, $order ) {
		$this->render_columns( $column, $order );
	}

	/**
	 * Adds sortable columns.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function sortable_columns( $columns ) {
		$columns['bsp_net_profit'] = 'bsp_net_profit';

		return $columns;
	}

	/**
	 * Maps legacy order list sorting to order meta.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function sort_legacy_request( $vars ) {
		if ( ! is_admin() || empty( $vars['post_type'] ) || 'shop_order' !== $vars['post_type'] || empty( $vars['orderby'] ) || 'bsp_net_profit' !== $vars['orderby'] ) {
			return $vars;
		}

		$vars['meta_key'] = '_borbila_net_profit';
		$vars['orderby']  = 'meta_value_num';

		return $vars;
	}

	/**
	 * Maps HPOS order list sorting to order meta.
	 *
	 * @param array $query_args Query args.
	 * @return array
	 */
	public function sort_hpos_request( $query_args ) {
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';

		if ( 'bsp_net_profit' !== $orderby ) {
			return $query_args;
		}

		$query_args['meta_key'] = '_borbila_net_profit';
		$query_args['orderby']  = 'meta_value_num';

		return $query_args;
	}

	/**
	 * Inserts columns.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	private function insert_columns( $columns ) {
		$columns['bsp_net_profit'] = __( 'Net Profit', 'borbila-safeorder' );
		unset( $columns['bsp_risk_tag'] );

		return $columns;
	}

	/**
	 * Renders order list columns.
	 *
	 * @param string        $column Column.
	 * @param WC_Order|bool $order  Order.
	 * @return void
	 */
	private function render_columns( $column, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( 'bsp_net_profit' === $column ) {
			$profit = $order->get_meta( '_borbila_net_profit', true );
			echo esc_html( wp_strip_all_tags( wc_price( (float) $profit ) ) );
		}

		if ( 'bsp_risk_tag' === $column ) {
			$tags = (array) $order->get_meta( BOS_Order_Tags::META_TAGS, true );
			$risk = in_array( 'High Risk', $tags, true ) ? 'high' : 'low';
			$label = 'high' === $risk ? __( 'High Risk', 'borbila-safeorder' ) : __( 'Low Risk', 'borbila-safeorder' );
			printf( '<span class="bsp-risk-badge bsp-risk-%1$s">%2$s</span>', esc_attr( $risk ), esc_html( $label ) );
		}
	}

	/**
	 * Renders static profit row.
	 *
	 * @param string $label  Label.
	 * @param float  $amount Amount.
	 * @param bool   $strong Strong.
	 * @return void
	 */
	private function render_profit_row( $label, $amount, $strong = false ) {
		printf(
			'<p class="bsp-profit-row %1$s"><span>%2$s</span><strong>%3$s</strong></p>',
			$strong ? 'bsp-profit-net' : '',
			esc_html( $label ),
			esc_html( wp_strip_all_tags( wc_price( (float) $amount ) ) )
		);
	}
}
