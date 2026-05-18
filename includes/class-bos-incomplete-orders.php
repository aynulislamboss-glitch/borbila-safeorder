<?php
/**
 * Incomplete checkout tracking.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Captures checkout contact data before order completion.
 */
class BOS_Incomplete_Orders {

	/**
	 * Constructor.
	 */
	public function __construct() {
	}

	/**
	 * Returns table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;

		return $wpdb->prefix . 'borbila_incomplete_orders';
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_script' ) );
		add_action( 'wp_ajax_bos_track_incomplete_order', array( $this, 'handle_ajax_capture' ) );
		add_action( 'wp_ajax_nopriv_bos_track_incomplete_order', array( $this, 'handle_ajax_capture' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_from_order_review' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'remove_by_order_id' ), 30 );
		add_action( 'woocommerce_thankyou', array( $this, 'remove_by_order_id' ), 5 );
		add_action( 'woocommerce_payment_complete', array( $this, 'remove_by_order_id' ), 5 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'remove_by_order_id' ), 5 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'remove_by_order_id' ), 5 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'remove_by_order' ), 30 );
	}

	/**
	 * Enqueues checkout capture script.
	 *
	 * @return void
	 */
	public function enqueue_checkout_script() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}

		wp_enqueue_script( 'bos-checkout', BOS_PLUGIN_URL . 'assets/js/checkout.js', array( 'jquery' ), BOS_VERSION, true );
		wp_localize_script(
			'bos-checkout',
			'BorbilaSafeOrderCheckout',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'bos_track_incomplete_order' ),
				'action'  => 'bos_track_incomplete_order',
			)
		);
	}

	/**
	 * Handles AJAX capture.
	 *
	 * @return void
	 */
	public function handle_ajax_capture() {
		check_ajax_referer( 'bos_track_incomplete_order', 'nonce' );

		$phone   = isset( $_POST['phone'] ) ? $this->clean_contact_value( wp_unslash( $_POST['phone'] ) ) : '';
		$email   = isset( $_POST['email'] ) ? $this->clean_contact_value( wp_unslash( $_POST['email'] ) ) : '';
		$name    = isset( $_POST['name'] ) ? $this->clean_contact_value( wp_unslash( $_POST['name'] ) ) : '';
		$address = isset( $_POST['address'] ) ? $this->clean_contact_value( wp_unslash( $_POST['address'] ) ) : '';
		$result  = $this->capture_checkout_contact( $phone, $email, $name, $address );

		if ( is_wp_error( $result ) ) {
			$status = $result->get_error_data( 'status' );

			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
				),
				$status ? absint( $status ) : 400
			);
		}

		wp_send_json_success(
			array(
				'id'    => absint( $result['id'] ),
				'phone' => $result['phone'],
			)
		);
	}

	/**
	 * Captures posted checkout contact data during WooCommerce order review refresh.
	 *
	 * @param string $post_data Serialized checkout data.
	 * @return void
	 */
	public function capture_from_order_review( $post_data = '' ) {
		$data  = $this->parse_checkout_post_data( $post_data );
		$phone = $this->get_contact_value(
			$data,
			array(
				'billing_phone',
				'phone',
				'customer_phone',
				'contact_phone',
				'mobile',
				'mobile_number',
			),
			'phone'
		);
		$email = $this->get_contact_value(
			$data,
			array(
				'billing_email',
				'email',
				'customer_email',
				'contact_email',
			),
			'email'
		);
		$name    = $this->get_checkout_name( $data );
		$address = $this->get_checkout_address( $data );

		if ( ! $phone && function_exists( 'WC' ) && WC()->customer ) {
			$phone = WC()->customer->get_billing_phone();
		}

		if ( ! $email && function_exists( 'WC' ) && WC()->customer ) {
			$email = WC()->customer->get_billing_email();
		}

		if ( ! $name && function_exists( 'WC' ) && WC()->customer ) {
			$name = trim( WC()->customer->get_billing_first_name() . ' ' . WC()->customer->get_billing_last_name() );
		}

		if ( ! $address && function_exists( 'WC' ) && WC()->customer ) {
			$address = WC()->customer->get_billing_address_1();
		}

		if ( ! $phone ) {
			return;
		}

		$this->capture_checkout_contact( $phone, $email, $name, $address );
	}

	/**
	 * Captures an incomplete checkout row from contact values and current cart.
	 *
	 * @param string $raw_phone Raw phone value.
	 * @param string $raw_email   Raw email value.
	 * @param string $raw_name    Raw customer name.
	 * @param string $raw_address Raw address.
	 * @return array|WP_Error
	 */
	private function capture_checkout_contact( $raw_phone, $raw_email = '', $raw_name = '', $raw_address = '' ) {
		if ( function_exists( 'wc_load_cart' ) && ( ! function_exists( 'WC' ) || ! WC()->cart ) ) {
			wc_load_cart();
		}

		$phone   = BOS_Fraud::normalize_phone( $this->clean_contact_value( $raw_phone ) );
		$email   = sanitize_email( $this->clean_contact_value( $raw_email ) );
		$name    = sanitize_text_field( $this->clean_contact_value( $raw_name ) );
		$address = sanitize_textarea_field( $this->clean_contact_value( $raw_address ) );

		if ( ! $phone ) {
			return new WP_Error(
				'bos_incomplete_invalid_phone',
				BOS_Fraud::PHONE_ERROR_MESSAGE,
				array( 'status' => 400 )
			);
		}

		$snapshot = BOS_Cart_Snapshot::get_current();

		if ( empty( $snapshot['items'] ) ) {
			return new WP_Error(
				'bos_incomplete_empty_cart',
				__( 'Cart is empty.', 'borbila-safeorder' ),
				array( 'status' => 400 )
			);
		}

		$result = $this->upsert(
			$phone,
			$email,
			BOS_Cart_Snapshot::encode( $snapshot ),
			(float) $snapshot['total'],
			$name,
			$address,
			$this->get_tracking_key( $snapshot )
		);

		if ( empty( $result['id'] ) ) {
			return new WP_Error(
				'bos_incomplete_capture_failed',
				__( 'Incomplete order could not be saved.', 'borbila-safeorder' ),
				array( 'status' => 500 )
			);
		}

		do_action( 'bos_incomplete_order_captured', $phone, $email, $result['id'] );

		return array(
			'id'      => absint( $result['id'] ),
			'phone'   => $phone,
			'email'   => $email,
			'name'    => $name,
			'address' => $address,
		);
	}

	/**
	 * Parses checkout post data from WooCommerce order review requests.
	 *
	 * @param string $post_data Serialized checkout data.
	 * @return array
	 */
	private function parse_checkout_post_data( $post_data ) {
		$data = array();

		if ( is_string( $post_data ) && '' !== $post_data ) {
			parse_str( $post_data, $data );
		}

		if ( empty( $data ) && isset( $_POST['post_data'] ) ) {
			parse_str( wp_unslash( $_POST['post_data'] ), $data );
		}

		if ( empty( $data ) && ! empty( $_POST ) ) {
			$data = wp_unslash( $_POST );
		}

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Gets the first matching contact value from checkout data.
	 *
	 * @param array  $data           Checkout data.
	 * @param array  $preferred_keys Preferred field keys.
	 * @param string $fallback_part  Fallback key fragment.
	 * @return string
	 */
	private function get_contact_value( $data, $preferred_keys, $fallback_part ) {
		foreach ( $preferred_keys as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$value = $this->clean_contact_value( $data[ $key ] );

				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		foreach ( $data as $key => $value ) {
			if ( false === stripos( (string) $key, $fallback_part ) ) {
				continue;
			}

			$value = $this->clean_contact_value( $value );

			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Gets a customer name from checkout data.
	 *
	 * @param array $data Checkout data.
	 * @return string
	 */
	private function get_checkout_name( $data ) {
		$first = $this->get_contact_value( $data, array( 'billing_first_name', 'first_name', 'customer_name', 'name' ), 'name' );
		$last  = $this->get_contact_value( $data, array( 'billing_last_name', 'last_name' ), 'last_name' );

		return trim( $first . ' ' . $last );
	}

	/**
	 * Gets an address from checkout data.
	 *
	 * @param array $data Checkout data.
	 * @return string
	 */
	private function get_checkout_address( $data ) {
		$parts = array();

		foreach ( array( 'billing_address_1', 'address', 'address_1', 'billing_city', 'city' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$value = $this->clean_contact_value( $data[ $key ] );

				if ( '' !== $value ) {
					$parts[] = $value;
				}
			}
		}

		if ( empty( $parts ) ) {
			$parts[] = $this->get_contact_value( $data, array( 'billing_address', 'customer_address' ), 'address' );
		}

		return trim( implode( ', ', array_unique( array_filter( $parts ) ) ) );
	}

	/**
	 * Cleans a scalar checkout contact value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function clean_contact_value( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return '';
		}

		return wc_clean( wp_unslash( (string) $value ) );
	}

	/**
	 * Inserts or updates an incomplete order row.
	 *
	 * @param string $phone      Phone.
	 * @param string $email      Email.
	 * @param string $cart_data     Cart JSON.
	 * @param float  $total         Total.
	 * @param string $customer_name Customer name.
	 * @param string $address       Customer address.
	 * @param string $session_key   Checkout session/cart key.
	 * @return array
	 */
	public function upsert( $phone, $email, $cart_data, $total, $customer_name = '', $address = '', $session_key = '' ) {
		global $wpdb;

		$phone         = BOS_Fraud::normalize_phone( $phone );
		$email         = sanitize_email( $email );
		$customer_name = sanitize_text_field( $customer_name );
		$address       = sanitize_textarea_field( $address );
		$session_key   = sanitize_text_field( $session_key );

		if ( ! $phone ) {
			return array(
				'id'      => 0,
				'created' => false,
			);
		}

		if ( $session_key ) {
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM " . self::table_name() . " WHERE session_key = %s AND status IN ('pending', 'contacted') ORDER BY id DESC LIMIT 1",
					$session_key
				)
			);
		} else {
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM " . self::table_name() . " WHERE phone = %s AND status IN ('pending', 'contacted') ORDER BY id DESC LIMIT 1",
					$phone
				)
			);
		}

		if ( $existing ) {
			$wpdb->update(
				self::table_name(),
				array(
					'phone'         => $phone,
					'email'         => $email ? $email : $existing->email,
					'customer_name' => $customer_name ? $customer_name : $existing->customer_name,
					'address'       => $address ? $address : $existing->address,
					'session_key'   => $session_key ? $session_key : $existing->session_key,
					'cart_data'     => wp_kses_post( $cart_data ),
					'total_amount'  => (float) $total,
					'updated_at'    => current_time( 'mysql' ),
				),
				array( 'id' => absint( $existing->id ) ),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%s' ),
				array( '%d' )
			);

			return array(
				'id'      => absint( $existing->id ),
				'created' => false,
			);
		}

		$wpdb->insert(
			self::table_name(),
			array(
				'phone'         => $phone,
				'email'         => $email,
				'customer_name' => $customer_name,
				'address'       => $address,
				'session_key'   => $session_key,
				'cart_data'     => wp_kses_post( $cart_data ),
				'total_amount'  => (float) $total,
				'created_at'    => current_time( 'mysql' ),
				'updated_at'    => current_time( 'mysql' ),
				'status'        => 'pending',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%s', '%s' )
		);

		return array(
			'id'      => (int) $wpdb->insert_id,
			'created' => true,
		);
	}

	/**
	 * Marks incomplete records recovered by order ID.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function mark_recovered_by_order_id( $order_id ) {
		$this->remove_by_order_id( $order_id );
	}

	/**
	 * Removes incomplete records after successful order creation.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function remove_by_order_id( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );

		if ( $order ) {
			$this->remove_by_order( $order );
		}
	}

	/**
	 * Marks incomplete records recovered by order.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function mark_recovered_by_order( $order ) {
		$this->remove_by_order( $order );
	}

	/**
	 * Removes incomplete records after successful order creation.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function remove_by_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$phone = BOS_Fraud::normalize_phone( $order->get_billing_phone() );
		$email = sanitize_email( $order->get_billing_email() );

		$this->delete_by_contact( $phone, $email, $this->get_tracking_key() );
	}

	/**
	 * Deletes active incomplete rows by checkout identity.
	 *
	 * @param string $phone       Phone.
	 * @param string $email       Email.
	 * @param string $session_key Session key.
	 * @return bool
	 */
	public function delete_by_contact( $phone = '', $email = '', $session_key = '' ) {
		global $wpdb;

		$phone       = BOS_Fraud::normalize_phone( $phone );
		$email       = sanitize_email( $email );
		$session_key = sanitize_text_field( $session_key );
		$where       = array();
		$params      = array();

		if ( $session_key ) {
			$where[]  = 'session_key = %s';
			$params[] = $session_key;
		}

		if ( $phone ) {
			$where[]  = 'phone = %s';
			$params[] = $phone;
		}

		if ( $email ) {
			$where[]  = 'email = %s';
			$params[] = $email;
		}

		if ( empty( $where ) ) {
			return false;
		}

		$params[] = 'pending';
		$params[] = 'contacted';

		return (bool) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . self::table_name() . ' WHERE (' . implode( ' OR ', $where ) . ') AND status IN (%s, %s)',
				$params
			)
		);
	}

	/**
	 * Marks records recovered by phone.
	 *
	 * @param string $phone Phone.
	 * @return bool
	 */
	public function mark_recovered_by_phone( $phone ) {
		global $wpdb;

		$phone = BOS_Fraud::normalize_phone( $phone );

		if ( ! $phone ) {
			return false;
		}

		return (bool) $wpdb->query(
			$wpdb->prepare(
				"UPDATE " . self::table_name() . " SET status = 'recovered', updated_at = %s WHERE phone = %s AND status IN ('pending', 'contacted')",
				current_time( 'mysql' ),
				$phone
			)
		);
	}

	/**
	 * Checks whether an incomplete order exists for a phone.
	 *
	 * @param string $phone Phone.
	 * @return bool
	 */
	public function has_for_phone( $phone ) {
		global $wpdb;

		$phone = BOS_Fraud::normalize_phone( $phone );

		if ( ! $phone ) {
			return false;
		}

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . self::table_name() . ' WHERE phone = %s AND status IN (%s, %s)',
				$phone,
				'pending',
				'contacted'
			)
		);
	}

	/**
	 * Gets incomplete order rows.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	public function get_records( $args = array() ) {
		global $wpdb;

		$args      = $this->normalize_query_args( $args );
		$where     = $this->build_where_clause( $args );
		$limit_sql = $wpdb->prepare( 'LIMIT %d OFFSET %d', $args['per_page'], ( $args['paged'] - 1 ) * $args['per_page'] );
		$query     = 'SELECT * FROM ' . self::table_name() . " WHERE {$where['sql']} ORDER BY created_at DESC, id DESC {$limit_sql}";

		if ( ! empty( $where['params'] ) ) {
			$query = $wpdb->prepare( $query, $where['params'] );
		}

		return $wpdb->get_results( $query );
	}

	/**
	 * Counts incomplete order rows.
	 *
	 * @param array $args Args.
	 * @return int
	 */
	public function count_records( $args = array() ) {
		global $wpdb;

		$args  = $this->normalize_query_args( $args );
		$where = $this->build_where_clause( $args );
		$query = 'SELECT COUNT(*) FROM ' . self::table_name() . " WHERE {$where['sql']}";

		if ( ! empty( $where['params'] ) ) {
			$query = $wpdb->prepare( $query, $where['params'] );
		}

		return (int) $wpdb->get_var( $query );
	}

	/**
	 * Updates row status.
	 *
	 * @param int    $id     Row ID.
	 * @param string $status Status.
	 * @return bool
	 */
	public function update_status( $id, $status ) {
		global $wpdb;

		$status = sanitize_key( $status );

		if ( ! in_array( $status, array( 'pending', 'contacted', 'recovered', 'expired' ), true ) ) {
			return false;
		}

		return (bool) $wpdb->update(
			self::table_name(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Deletes a row.
	 *
	 * @param int $id Row ID.
	 * @return bool
	 */
	public function delete( $id ) {
		global $wpdb;

		return (bool) $wpdb->delete( self::table_name(), array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	/**
	 * Normalizes query args.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private function normalize_query_args( $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'status'   => '',
				'search'   => '',
				'date'     => '',
				'paged'    => 1,
				'per_page' => 20,
			)
		);

		$args['paged']    = max( 1, absint( $args['paged'] ) );
		$args['per_page'] = max( 1, min( 100, absint( $args['per_page'] ) ) );
		$args['status']   = sanitize_key( $args['status'] );
		$args['search']   = sanitize_text_field( $args['search'] );
		$args['date']     = sanitize_text_field( $args['date'] );

		return $args;
	}

	/**
	 * Builds prepared WHERE SQL.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private function build_where_clause( $args ) {
		global $wpdb;

		$sql    = array( '1=1' );
		$params = array();

		if ( in_array( $args['status'], array( 'pending', 'contacted', 'recovered', 'expired' ), true ) ) {
			$sql[]    = 'status = %s';
			$params[] = $args['status'];
		} else {
			$sql[]    = 'status IN (%s, %s)';
			$params[] = 'pending';
			$params[] = 'contacted';
		}

		if ( $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$sql[]    = '(phone LIKE %s OR email LIKE %s OR customer_name LIKE %s OR address LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		if ( $args['date'] ) {
			$sql[]    = 'DATE(created_at) = %s';
			$params[] = $args['date'];
		}

		return array(
			'sql'    => implode( ' AND ', $sql ),
			'params' => $params,
		);
	}

	/**
	 * Gets a stable key for the current WooCommerce session and cart contents.
	 *
	 * @param array|null $snapshot Current cart snapshot.
	 * @return string
	 */
	private function get_tracking_key( $snapshot = null ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}

		$session_id = (string) WC()->session->get_customer_id();
		$items      = is_array( $snapshot ) && isset( $snapshot['items'] ) && is_array( $snapshot['items'] ) ? $snapshot['items'] : array();
		$parts      = array();

		if ( empty( $items ) && WC()->cart ) {
			$current = BOS_Cart_Snapshot::get_current();
			$items   = isset( $current['items'] ) && is_array( $current['items'] ) ? $current['items'] : array();
		}

		foreach ( $items as $item ) {
			$parts[] = implode(
				':',
				array(
					isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0,
					isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0,
					isset( $item['quantity'] ) ? absint( $item['quantity'] ) : 0,
				)
			);
		}

		sort( $parts );

		if ( ! $session_id && empty( $parts ) ) {
			return '';
		}

		return hash( 'sha256', $session_id . '|' . implode( '|', $parts ) );
	}
}
