<?php
/**
 * Campaign and UTM tracking.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores first-touch and last-touch campaign data locally.
 */
class BSP_Campaign_Tracking {

	const FIRST_COOKIE = 'bsp_first_touch';
	const LAST_COOKIE  = 'bsp_last_touch';

	/**
	 * Tracking keys.
	 *
	 * @var array
	 */
	private static $keys = array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbclid', 'ttclid', 'gclid' );

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'init', array( $this, 'capture_campaign_from_request' ), 1 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_campaign_to_order' ), 35, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'save_campaign_to_order_store_api' ), 35, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_legacy_columns' ), 40 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_columns' ), 40, 2 );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_hpos_columns' ), 40 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_hpos_columns' ), 40, 2 );
		add_filter( 'manage_edit-shop_order_sortable_columns', array( $this, 'sortable_columns' ) );
		add_filter( 'woocommerce_shop_order_list_table_sortable_columns', array( $this, 'sortable_columns' ) );
		add_filter( 'request', array( $this, 'sort_legacy_request' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( $this, 'sort_hpos_request' ) );
	}

	/**
	 * Captures UTM/click IDs from URL and stores cookies.
	 *
	 * @return void
	 */
	public function capture_campaign_from_request() {
		if ( is_admin() || current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) || headers_sent() ) {
			return;
		}

		$data = array();

		foreach ( self::$keys as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$data[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}

		$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

		if ( $referrer ) {
			$data['referrer'] = $referrer;
		}

		if ( empty( $data ) ) {
			return;
		}

		$data['traffic_source'] = self::detect_traffic_source( $data );
		$data['captured_at']    = current_time( 'mysql' );
		$encoded                = rawurlencode( wp_json_encode( $data ) );
		$expires                = time() + 30 * DAY_IN_SECONDS;

		if ( empty( $_COOKIE[ self::FIRST_COOKIE ] ) ) {
			wc_setcookie( self::FIRST_COOKIE, $encoded, $expires );
			$_COOKIE[ self::FIRST_COOKIE ] = $encoded;
		}

		wc_setcookie( self::LAST_COOKIE, $encoded, $expires );
		$_COOKIE[ self::LAST_COOKIE ] = $encoded;
	}

	/**
	 * Saves campaign data to classic checkout order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Data.
	 * @return void
	 */
	public function save_campaign_to_order( $order, $data ) {
		$this->save_campaign_meta( $order );
	}

	/**
	 * Saves campaign data to Store API order.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WP_REST_Request $request Request.
	 * @return void
	 */
	public function save_campaign_to_order_store_api( $order, $request ) {
		$this->save_campaign_meta( $order );
	}

	/**
	 * Saves campaign meta.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function save_campaign_meta( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$touch = self::get_current_touch();

		foreach ( self::$keys as $key ) {
			$order->update_meta_data( '_borbila_' . $key, isset( $touch[ $key ] ) ? sanitize_text_field( $touch[ $key ] ) : '' );
		}

		$order->update_meta_data( '_borbila_traffic_source', self::detect_traffic_source( $touch ) );
		do_action( 'borbila_safeorder_after_campaign_saved', $order, $touch );
	}

	/**
	 * Gets current last-touch tracking data.
	 *
	 * @return array
	 */
	public static function get_current_touch() {
		$data = self::decode_cookie( self::LAST_COOKIE );

		if ( empty( $data ) ) {
			$data = self::decode_cookie( self::FIRST_COOKIE );
		}

		if ( empty( $data ) ) {
			$data = array(
				'traffic_source' => self::detect_traffic_source( array() ),
			);
		}

		$data['traffic_source'] = self::detect_traffic_source( $data );

		return $data;
	}

	/**
	 * Detects traffic source.
	 *
	 * @param array $data Tracking data.
	 * @return string
	 */
	public static function detect_traffic_source( $data ) {
		$utm_source = isset( $data['utm_source'] ) ? strtolower( (string) $data['utm_source'] ) : '';

		if ( false !== strpos( $utm_source, 'facebook' ) || false !== strpos( $utm_source, 'fb' ) || ! empty( $data['fbclid'] ) ) {
			return 'Facebook';
		}

		if ( false !== strpos( $utm_source, 'tiktok' ) || ! empty( $data['ttclid'] ) ) {
			return 'TikTok';
		}

		if ( false !== strpos( $utm_source, 'google' ) || ! empty( $data['gclid'] ) ) {
			return 'Google';
		}

		if ( ! empty( $utm_source ) ) {
			return ucwords( sanitize_text_field( $utm_source ) );
		}

		if ( ! empty( $data['referrer'] ) ) {
			return 'Referral';
		}

		return 'Organic/Direct';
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
	 * Adds sortable column declarations.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function sortable_columns( $columns ) {
		$columns['bsp_traffic_source'] = 'bsp_traffic_source';
		$columns['bsp_campaign']       = 'bsp_campaign';

		return $columns;
	}

	/**
	 * Maps legacy order list sorting to campaign order meta.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function sort_legacy_request( $vars ) {
		if ( ! is_admin() || empty( $vars['post_type'] ) || 'shop_order' !== $vars['post_type'] || empty( $vars['orderby'] ) ) {
			return $vars;
		}

		$meta_key = $this->get_sort_meta_key( $vars['orderby'] );

		if ( ! $meta_key ) {
			return $vars;
		}

		$vars['meta_key'] = $meta_key;
		$vars['orderby']  = 'meta_value';

		return $vars;
	}

	/**
	 * Maps HPOS order list sorting to campaign order meta.
	 *
	 * @param array $query_args Query args.
	 * @return array
	 */
	public function sort_hpos_request( $query_args ) {
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		$meta_key = $this->get_sort_meta_key( $orderby );

		if ( ! $meta_key ) {
			return $query_args;
		}

		$query_args['meta_key'] = $meta_key;
		$query_args['orderby']  = 'meta_value';

		return $query_args;
	}

	/**
	 * Inserts columns.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	private function insert_columns( $columns ) {
		$columns['bsp_traffic_source'] = __( 'Traffic Source', 'borbila-safeorder' );
		$columns['bsp_campaign']       = __( 'Campaign', 'borbila-safeorder' );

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

		if ( 'bsp_traffic_source' === $column ) {
			$source = $order->get_meta( '_borbila_traffic_source', true );
			echo '<span class="bos-pill">' . esc_html( $source ? $source : 'Organic/Direct' ) . '</span>';
		}

		if ( 'bsp_campaign' === $column ) {
			echo esc_html( $order->get_meta( '_borbila_utm_campaign', true ) );
		}
	}

	/**
	 * Gets order meta key for sortable campaign columns.
	 *
	 * @param string $orderby Requested orderby value.
	 * @return string
	 */
	private function get_sort_meta_key( $orderby ) {
		$orderby = sanitize_key( $orderby );

		if ( 'bsp_traffic_source' === $orderby ) {
			return '_borbila_traffic_source';
		}

		if ( 'bsp_campaign' === $orderby ) {
			return '_borbila_utm_campaign';
		}

		return '';
	}

	/**
	 * Decodes a tracking cookie.
	 *
	 * @param string $name Cookie name.
	 * @return array
	 */
	private static function decode_cookie( $name ) {
		if ( empty( $_COOKIE[ $name ] ) ) {
			return array();
		}

		$decoded = json_decode( rawurldecode( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) ), true );

		return is_array( $decoded ) ? array_map( 'sanitize_text_field', $decoded ) : array();
	}
}
