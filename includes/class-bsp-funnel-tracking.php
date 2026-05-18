<?php
/**
 * Conversion funnel tracking.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records funnel events offline.
 */
class BSP_Funnel_Tracking {

	/**
	 * Campaign service.
	 *
	 * @var BSP_Campaign_Tracking
	 */
	private $campaign;

	/**
	 * Constructor.
	 *
	 * @param BSP_Campaign_Tracking $campaign Campaign service.
	 */
	public function __construct( $campaign ) {
		$this->campaign = $campaign;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'template_redirect', array( $this, 'track_frontend_page' ), 20 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'track_add_to_cart' ), 20, 6 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'track_order_created_by_id' ), 35 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'track_order_created' ), 35 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'track_order_status_change' ), 35, 4 );
	}

	/**
	 * Tracks product view and checkout visit.
	 *
	 * @return void
	 */
	public function track_frontend_page() {
		if ( is_admin() || current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( function_exists( 'is_product' ) && is_product() ) {
			$product_id = get_queried_object_id();

			if ( $product_id && ! $this->is_deduped( 'product_view', $product_id ) ) {
				$this->record_event( 'product_view', array( 'product_id' => $product_id ) );
				$this->mark_deduped( 'product_view', $product_id );
			}
		}

		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() && ! $this->is_deduped( 'checkout_visit', 0 ) ) {
			$this->record_event( 'checkout_visit' );
			$this->mark_deduped( 'checkout_visit', 0 );
		}
	}

	/**
	 * Tracks add-to-cart.
	 *
	 * @param string $cart_item_key Cart item key.
	 * @param int    $product_id    Product ID.
	 * @param int    $quantity      Quantity.
	 * @param int    $variation_id  Variation ID.
	 * @param array  $variation     Variation data.
	 * @param array  $cart_item_data Cart item data.
	 * @return void
	 */
	public function track_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		$this->record_event(
			'add_to_cart',
			array(
				'product_id'   => absint( $product_id ),
				'variation_id' => absint( $variation_id ),
			)
		);
	}

	/**
	 * Tracks created order by ID.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function track_order_created_by_id( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );

		if ( $order ) {
			$this->track_order_created( $order );
		}
	}

	/**
	 * Tracks created order.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function track_order_created( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->record_order_event( 'order_created', $order );
	}

	/**
	 * Tracks completed, cancelled, and returned events.
	 *
	 * @param int      $order_id   Order ID.
	 * @param string   $old_status Old status.
	 * @param string   $new_status New status.
	 * @param WC_Order $order      Order.
	 * @return void
	 */
	public function track_order_status_change( $order_id, $old_status, $new_status, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$event = '';

		if ( 'completed' === $new_status ) {
			$event = 'order_completed';
		} elseif ( 'cancelled' === $new_status ) {
			$event = 'order_cancelled';
		} elseif ( in_array( $new_status, array( 'refunded', 'returned' ), true ) || false !== strpos( $new_status, 'return' ) ) {
			$event = 'order_returned';
		}

		if ( $event ) {
			$this->record_order_event( $event, $order );
		}
	}

	/**
	 * Records an order event for each product in the order.
	 *
	 * @param string   $event_type Event type.
	 * @param WC_Order $order      Order.
	 * @return void
	 */
	private function record_order_event( $event_type, $order ) {
		$recorded = false;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product_id = absint( $item->get_product_id() );

			if ( ! $product_id ) {
				continue;
			}

			$this->record_event(
				$event_type,
				array(
					'product_id'   => $product_id,
					'variation_id' => absint( $item->get_variation_id() ),
					'order_id'     => $order->get_id(),
					'phone'        => $order->get_billing_phone(),
					'email'        => $order->get_billing_email(),
				)
			);

			$recorded = true;
		}

		if ( ! $recorded ) {
			$this->record_event(
				$event_type,
				array(
					'order_id' => $order->get_id(),
					'phone'    => $order->get_billing_phone(),
					'email'    => $order->get_billing_email(),
				)
			);
		}
	}

	/**
	 * Records a funnel event.
	 *
	 * @param string $event_type Event type.
	 * @param array  $data       Data.
	 * @return int|false
	 */
	public function record_event( $event_type, $data = array() ) {
		global $wpdb;

		$touch = BSP_Campaign_Tracking::get_current_touch();

		$inserted = $wpdb->insert(
			BSP_Analytics::funnel_table_name(),
			array(
				'event_type'     => sanitize_key( $event_type ),
				'product_id'     => isset( $data['product_id'] ) ? absint( $data['product_id'] ) : 0,
				'variation_id'   => isset( $data['variation_id'] ) ? absint( $data['variation_id'] ) : 0,
				'order_id'       => isset( $data['order_id'] ) ? absint( $data['order_id'] ) : 0,
				'session_id'     => self::get_session_id(),
				'phone'          => isset( $data['phone'] ) ? BOS_Fraud::normalize_phone( $data['phone'] ) : '',
				'email'          => isset( $data['email'] ) ? sanitize_email( $data['email'] ) : '',
				'traffic_source' => isset( $touch['traffic_source'] ) ? sanitize_text_field( $touch['traffic_source'] ) : 'Organic/Direct',
				'utm_source'     => isset( $touch['utm_source'] ) ? sanitize_text_field( $touch['utm_source'] ) : '',
				'utm_campaign'   => isset( $touch['utm_campaign'] ) ? sanitize_text_field( $touch['utm_campaign'] ) : '',
				'created_at'     => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return $inserted ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Gets local session ID.
	 *
	 * @return string
	 */
	public static function get_session_id() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			$customer_id = WC()->session->get_customer_id();

			if ( $customer_id ) {
				return sanitize_text_field( $customer_id );
			}
		}

		if ( empty( $_COOKIE['bsp_session_id'] ) && ! headers_sent() ) {
			$id = wp_generate_uuid4();
			wc_setcookie( 'bsp_session_id', $id, time() + DAY_IN_SECONDS );
			$_COOKIE['bsp_session_id'] = $id;
		}

		return isset( $_COOKIE['bsp_session_id'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['bsp_session_id'] ) ) : '';
	}

	/**
	 * Checks dedupe marker.
	 *
	 * @param string $event_type Event type.
	 * @param int    $product_id Product ID.
	 * @return bool
	 */
	private function is_deduped( $event_type, $product_id ) {
		$key  = 'bsp_seen_' . sanitize_key( $event_type ) . '_' . absint( $product_id ) . '_' . current_time( 'Ymd' );
		$seen = function_exists( 'WC' ) && WC()->session ? (array) WC()->session->get( 'bsp_seen_events', array() ) : array();

		return in_array( $key, $seen, true );
	}

	/**
	 * Sets dedupe marker.
	 *
	 * @param string $event_type Event type.
	 * @param int    $product_id Product ID.
	 * @return void
	 */
	private function mark_deduped( $event_type, $product_id ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$key    = 'bsp_seen_' . sanitize_key( $event_type ) . '_' . absint( $product_id ) . '_' . current_time( 'Ymd' );
		$seen   = (array) WC()->session->get( 'bsp_seen_events', array() );
		$seen[] = $key;

		WC()->session->set( 'bsp_seen_events', array_values( array_unique( $seen ) ) );
	}
}
