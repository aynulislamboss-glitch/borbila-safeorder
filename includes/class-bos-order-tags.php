<?php
/**
 * Automatic order tagging and notes.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds order tags and automated notes based on order history and fraud signals.
 */
class BOS_Order_Tags {

	const META_TAGS       = '_bos_order_tags';
	const META_TAGS_TEXT  = '_bos_order_tags_text';
	const META_NOTES_DONE = '_bos_automation_notes_added';

	/**
	 * Fraud service.
	 *
	 * @var BOS_Fraud
	 */
	private $fraud;

	/**
	 * Incomplete order service.
	 *
	 * @var BOS_Incomplete_Orders
	 */
	private $incomplete;

	/**
	 * Constructor.
	 *
	 * @param BOS_Fraud             $fraud      Fraud service.
	 * @param BOS_Incomplete_Orders $incomplete Incomplete order service.
	 */
	public function __construct( $fraud, $incomplete ) {
		$this->fraud      = $fraud;
		$this->incomplete = $incomplete;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'tag_order_before_save' ), 40, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'tag_store_api_order_before_save' ), 40, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'add_notes_by_order_id' ), 40 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'add_notes_for_order' ), 40 );
	}

	/**
	 * Tags classic checkout order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Data.
	 * @return void
	 */
	public function tag_order_before_save( $order, $data ) {
		$this->apply_tags( $order );
	}

	/**
	 * Tags Store API order.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WP_REST_Request $request Request.
	 * @return void
	 */
	public function tag_store_api_order_before_save( $order, $request ) {
		$this->apply_tags( $order );
	}

	/**
	 * Adds notes by order ID.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function add_notes_by_order_id( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );

		if ( $order ) {
			$this->add_notes_for_order( $order );
		}
	}

	/**
	 * Applies tags to an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function apply_tags( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return array();
		}

		$phone          = BOS_Fraud::normalize_phone( $order->get_billing_phone() );
		$email          = sanitize_email( $order->get_billing_email() );
		$ip             = sanitize_text_field( $order->get_customer_ip_address() );
		$previous_count = $this->count_previous_orders( $phone, $email, 0 );
		$tags           = array();

		$tags[] = $previous_count > 0 ? 'Returning Customer' : 'New Customer';

		if ( $this->is_high_risk( $phone, $email, $ip ) ) {
			$tags[] = 'High Risk';
		}

		if ( $this->is_limited_order( $phone, $ip ) ) {
			$tags[] = 'Limited Orders';
		}

		$tags = array_values( array_unique( $tags ) );

		$order->update_meta_data( self::META_TAGS, $tags );
		$order->update_meta_data( self::META_TAGS_TEXT, implode( ', ', $tags ) );

		return $tags;
	}

	/**
	 * Adds automation notes to an order.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function add_notes_for_order( $order ) {
		if ( ! $order instanceof WC_Order || 'yes' === $order->get_meta( self::META_NOTES_DONE, true ) ) {
			return;
		}

		$phone          = BOS_Fraud::normalize_phone( $order->get_billing_phone() );
		$email          = sanitize_email( $order->get_billing_email() );
		$ip             = sanitize_text_field( $order->get_customer_ip_address() );
		$previous_count = $this->count_previous_orders( $phone, $email, $order->get_id() );
		$same_ip_count  = $ip ? $this->count_previous_orders_by_ip( $ip, $order->get_id() ) : 0;
		$notes          = array();

		$notes[] = sprintf(
			/* translators: %d: order count */
			__( 'Customer has %d previous orders.', 'borbila-safeorder' ),
			$previous_count
		);

		if ( $same_ip_count > 0 ) {
			$notes[] = __( 'Same IP detected.', 'borbila-safeorder' );
		}

		if ( $phone && $this->incomplete->has_for_phone( $phone ) ) {
			$notes[] = __( 'Incomplete order previously found.', 'borbila-safeorder' );
		}

		foreach ( $notes as $note ) {
			$order->add_order_note( $note, false, true );
		}

		$order->update_meta_data( self::META_NOTES_DONE, 'yes' );
		$order->save();
	}

	/**
	 * Counts previous orders by phone/email.
	 *
	 * @param string $phone          Phone.
	 * @param string $email          Email.
	 * @param int    $exclude_order  Excluded order ID.
	 * @return int
	 */
	private function count_previous_orders( $phone, $email, $exclude_order = 0 ) {
		$args = array(
			'limit'  => 50,
			'return' => 'ids',
			'status' => array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', BOS_Partial_Payment::STATUS ),
		);

		if ( $phone ) {
			$args['billing_phone'] = $phone;
		} elseif ( $email ) {
			$args['billing_email'] = $email;
		} else {
			return 0;
		}

		$orders = wc_get_orders( $args );
		$count  = 0;

		foreach ( $orders as $order_id ) {
			if ( absint( $order_id ) !== absint( $exclude_order ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Counts previous orders by IP.
	 *
	 * @param string $ip            IP address.
	 * @param int    $exclude_order Excluded order ID.
	 * @return int
	 */
	private function count_previous_orders_by_ip( $ip, $exclude_order = 0 ) {
		$orders = wc_get_orders(
			array(
				'limit'               => 20,
				'return'              => 'ids',
				'customer_ip_address' => sanitize_text_field( $ip ),
				'status'              => array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', BOS_Partial_Payment::STATUS ),
			)
		);
		$count  = 0;

		foreach ( $orders as $order_id ) {
			if ( absint( $order_id ) !== absint( $exclude_order ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Determines high risk state from Phase 1 signals.
	 *
	 * @param string $phone Phone.
	 * @param string $email Email.
	 * @param string $ip    IP.
	 * @return bool
	 */
	private function is_high_risk( $phone, $email, $ip ) {
		if ( ( $phone && $this->fraud->is_blocked( 'phone', $phone ) ) || ( $email && $this->fraud->is_blocked( 'email', $email ) ) || ( $ip && $this->fraud->is_blocked( 'ip', $ip ) ) ) {
			return true;
		}

		if ( $phone ) {
			$orders = wc_get_orders(
				array(
					'limit'         => 10,
					'return'        => 'objects',
					'billing_phone' => $phone,
					'meta_query'    => array(
						array(
							'key'     => BOS_Fraud::META_SUSPICIOUS,
							'value'   => 'yes',
							'compare' => '=',
						),
					),
				)
			);

			if ( ! empty( $orders ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determines limited order state.
	 *
	 * @param string $phone Phone.
	 * @param string $ip    IP.
	 * @return bool
	 */
	private function is_limited_order( $phone, $ip ) {
		$settings = BOS_Settings::get_settings();

		if ( ! empty( $settings['same_phone_restriction_enabled'] ) && $phone ) {
			$count = $this->fraud->count_orders_by_field( 'billing_phone', $phone, $settings['same_restriction_window_hours'], $settings['same_restriction_max_orders'] );

			if ( $count >= max( 1, absint( $settings['same_restriction_max_orders'] ) - 1 ) ) {
				return true;
			}
		}

		if ( ! empty( $settings['same_ip_restriction_enabled'] ) && $ip ) {
			$count = $this->fraud->count_orders_by_field( 'customer_ip_address', $ip, $settings['same_restriction_window_hours'], $settings['same_restriction_max_orders'] );

			if ( $count >= max( 1, absint( $settings['same_restriction_max_orders'] ) - 1 ) ) {
				return true;
			}
		}

		return false;
	}
}
