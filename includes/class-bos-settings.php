<?php
/**
 * Settings and block-list form handlers.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Saves plugin settings and blocked customer records.
 */
class BOS_Settings {

	const OPTION_NAME = 'bos_settings';

	/**
	 * Fraud service.
	 *
	 * @var BOS_Fraud
	 */
	private $fraud;

	/**
	 * Logger.
	 *
	 * @var BOS_Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param BOS_Fraud  $fraud  Fraud service.
	 * @param BOS_Logger $logger Logger.
	 */
	public function __construct( $fraud, $logger ) {
		$this->fraud  = $fraud;
		$this->logger = $logger;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'allow_shop_manager_access'       => 0,
			'delete_data_on_uninstall'        => 0,
			'module_fraud_protection'         => 1,
			'module_phone_validation'         => 1,
			'module_block_list'               => 1,
			'module_order_limit'              => 1,
			'module_courier_ratio_check'      => 1,
			'module_incomplete_orders'        => 1,
			'module_partial_payment'          => 1,
			'module_product_analytics'        => 1,
			'module_profit_calculator'        => 1,
			'module_campaign_tracking'        => 1,
			'module_funnel_tracking'          => 1,
			'module_server_side_tracking'     => 1,
			'module_order_risk_tagging'       => 1,
			'module_steadfast_courier'        => 1,
			'module_pathao_courier'           => 1,
			'module_redx_courier'             => 1,
			'same_phone_restriction_enabled' => 0,
			'same_ip_restriction_enabled'    => 0,
			'same_restriction_window_hours'  => 24,
			'same_restriction_max_orders'    => 2,
			'global_limit_enabled'           => 0,
			'global_phone_max_orders'        => 2,
			'global_ip_max_orders'           => 2,
			'global_limit_window_hours'      => 24,
			'courier_api_base_url'           => 'https://api.bdcourier.com',
			'courier_api_endpoint'           => '/courier-check',
			'courier_api_key'                => '',
			'cleanup_days'                   => 90,
			'partial_payment_enabled'        => 0,
			'partial_payment_mode'           => 'fixed',
			'partial_fixed_amount'           => 100,
			'partial_percentage'             => 20,
			'partial_rule_scope'             => 'global',
			'partial_product_ids'            => '',
			'partial_category_ids'           => '',
			'auto_cleanup_enabled'           => 1,
			'cleanup_logs_days'              => 180,
			'cleanup_incomplete_days'        => 90,
			'cleanup_funnel_days'            => 180,
			'tracking_enable_browser_events' => 1,
			'tracking_enable_server_events'  => 1,
			'tracking_debug_mode'            => 0,
			'tracking_gtm_enabled'           => 0,
			'tracking_gtm_data_layer_only'   => 0,
			'tracking_gtm_server_enabled'    => 0,
			'tracking_gtm_container_id'      => '',
			'tracking_gtm_server_url'        => '',
			'tracking_gtm_server_secret'     => '',
			'tracking_ga4_enabled'           => 0,
			'tracking_ga4_mp_enabled'        => 0,
			'tracking_ga4_measurement_id'    => '',
			'tracking_ga4_api_secret'        => '',
			'tracking_meta_pixel_enabled'    => 0,
			'tracking_meta_capi_enabled'     => 0,
			'tracking_meta_pixel_id'         => '',
			'tracking_meta_access_token'     => '',
			'tracking_meta_test_event_code'  => '',
			'tracking_meta_api_version'      => 'v21.0',
			'tracking_tiktok_pixel_enabled'  => 0,
			'tracking_tiktok_events_enabled' => 0,
			'tracking_tiktok_pixel_id'       => '',
			'tracking_tiktok_access_token'   => '',
		);
	}

	/**
	 * Gets module setting keys and labels.
	 *
	 * @return array
	 */
	public static function modules() {
		return array(
			'fraud_protection'    => __( 'Fraud Protection', 'borbila-safeorder' ),
			'phone_validation'    => __( 'Phone Validation', 'borbila-safeorder' ),
			'block_list'          => __( 'Block List', 'borbila-safeorder' ),
			'order_limit'         => __( 'Order Limit', 'borbila-safeorder' ),
			'courier_ratio_check' => __( 'Courier Ratio Check', 'borbila-safeorder' ),
			'incomplete_orders'   => __( 'Incomplete Order Tracking', 'borbila-safeorder' ),
			'partial_payment'     => __( 'Partial Payment', 'borbila-safeorder' ),
			'product_analytics'   => __( 'Product Analytics', 'borbila-safeorder' ),
			'profit_calculator'   => __( 'Profit Calculator', 'borbila-safeorder' ),
			'campaign_tracking'   => __( 'Campaign Tracking', 'borbila-safeorder' ),
			'funnel_tracking'     => __( 'Funnel Tracking', 'borbila-safeorder' ),
			'server_side_tracking' => __( 'Server-side Tracking', 'borbila-safeorder' ),
			'order_risk_tagging'  => __( 'Order Risk Tagging', 'borbila-safeorder' ),
			'steadfast_courier'   => __( 'SteadFast Courier', 'borbila-safeorder' ),
			'pathao_courier'      => __( 'Pathao Courier', 'borbila-safeorder' ),
			'redx_courier'        => __( 'RedX Courier', 'borbila-safeorder' ),
		);
	}

	/**
	 * Gets global settings sections.
	 *
	 * @return array
	 */
	public static function sections() {
		return array(
			'general' => array(
				'label' => __( 'General', 'borbila-safeorder' ),
				'keys'  => array( 'allow_shop_manager_access', 'delete_data_on_uninstall' ),
			),
			'fraud_control' => array(
				'label' => __( 'Fraud Control', 'borbila-safeorder' ),
				'keys'  => array(
					'same_phone_restriction_enabled',
					'same_ip_restriction_enabled',
					'same_restriction_window_hours',
					'same_restriction_max_orders',
					'global_limit_enabled',
					'global_phone_max_orders',
					'global_ip_max_orders',
					'global_limit_window_hours',
					'courier_api_key',
				),
			),
			'payment' => array(
				'label' => __( 'Payment', 'borbila-safeorder' ),
				'keys'  => array(
					'partial_payment_enabled',
					'partial_payment_mode',
					'partial_fixed_amount',
					'partial_percentage',
					'partial_rule_scope',
					'partial_product_ids',
					'partial_category_ids',
				),
			),
			'server_tracking' => array(
				'label' => __( 'Server Tracking', 'borbila-safeorder' ),
				'keys'  => array(
					'tracking_enable_browser_events',
					'tracking_enable_server_events',
					'tracking_debug_mode',
					'tracking_gtm_enabled',
					'tracking_gtm_data_layer_only',
					'tracking_gtm_server_enabled',
					'tracking_gtm_container_id',
					'tracking_gtm_server_url',
					'tracking_gtm_server_secret',
					'tracking_ga4_enabled',
					'tracking_ga4_mp_enabled',
					'tracking_ga4_measurement_id',
					'tracking_ga4_api_secret',
					'tracking_meta_pixel_enabled',
					'tracking_meta_capi_enabled',
					'tracking_meta_pixel_id',
					'tracking_meta_access_token',
					'tracking_meta_test_event_code',
					'tracking_meta_api_version',
					'tracking_tiktok_pixel_enabled',
					'tracking_tiktok_events_enabled',
					'tracking_tiktok_pixel_id',
					'tracking_tiktok_access_token',
				),
			),
		);
	}

	/**
	 * Gets merged settings.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$settings = get_option( self::OPTION_NAME, array() );

		return wp_parse_args( is_array( $settings ) ? $settings : array(), self::defaults() );
	}

	/**
	 * Checks whether a module is enabled.
	 *
	 * @param string $module Module slug without module_ prefix.
	 * @return bool
	 */
	public static function is_module_enabled( $module ) {
		$settings = self::get_settings();
		$key      = 'module_' . sanitize_key( $module );

		return ! empty( $settings[ $key ] );
	}

	/**
	 * Checks whether current user can view plugin pages.
	 *
	 * @return bool
	 */
	public static function current_user_can_view() {
		$settings = self::get_settings();

		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return ! empty( $settings['allow_shop_manager_access'] ) && current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Registers admin-post handlers.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_post_bos_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_bos_toggle_module', array( $this, 'handle_toggle_module' ) );
		add_action( 'admin_post_bos_reset_settings_section', array( $this, 'handle_reset_settings_section' ) );
		add_action( 'admin_post_bos_add_blocked_customer', array( $this, 'handle_add_blocked_customer' ) );
		add_action( 'admin_post_bos_delete_blocked_customer', array( $this, 'handle_delete_blocked_customer' ) );
	}

	/**
	 * Checks whether current user can manage this plugin.
	 *
	 * @return bool
	 */
	public static function current_user_can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Saves settings.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		check_admin_referer( 'bos_save_settings' );

		if ( ! self::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'borbila-safeorder' ) );
		}

		$section  = isset( $_POST['bos_settings_section'] ) ? sanitize_key( wp_unslash( $_POST['bos_settings_section'] ) ) : 'order_limits';
		$settings = self::get_settings();
		$keys     = $this->get_keys_for_save( $section );

		foreach ( $keys as $key ) {
			$settings[ $key ] = $this->sanitize_setting_value( $key, isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : null );
		}

		update_option( self::OPTION_NAME, $settings );
		$this->redirect_with_notice( 'settings-saved', 'success', 'global' === $section ? 'global' : $section );
	}

	/**
	 * Toggles a module from an inline tab switch.
	 *
	 * @return void
	 */
	public function handle_toggle_module() {
		check_admin_referer( 'bos_toggle_module' );

		if ( ! self::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage module settings.', 'borbila-safeorder' ) );
		}

		$module  = isset( $_REQUEST['module'] ) ? sanitize_key( wp_unslash( $_REQUEST['module'] ) ) : '';
		$modules = self::modules();

		if ( ! isset( $modules[ $module ] ) ) {
			wp_die( esc_html__( 'Invalid module.', 'borbila-safeorder' ) );
		}

		$settings = self::get_settings();
		$settings[ 'module_' . $module ] = ! empty( $_REQUEST['enabled'] ) ? 1 : 0;

		update_option( self::OPTION_NAME, $settings );

		$return_url = isset( $_REQUEST['redirect'] ) ? esc_url_raw( rawurldecode( wp_unslash( $_REQUEST['redirect'] ) ) ) : wp_get_referer();
		$return_url = wp_validate_redirect( $return_url, admin_url( 'admin.php?page=bos-dashboard' ) );

		wp_safe_redirect( $return_url );
		exit;
	}

	/**
	 * Resets a settings section to defaults.
	 *
	 * @return void
	 */
	public function handle_reset_settings_section() {
		check_admin_referer( 'bos_reset_settings_section' );

		if ( ! self::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'borbila-safeorder' ) );
		}

		$section  = isset( $_POST['bos_settings_section'] ) ? sanitize_key( wp_unslash( $_POST['bos_settings_section'] ) ) : '';
		$settings = self::get_settings();
		$defaults = self::defaults();

		foreach ( $this->get_keys_for_save( $section ) as $key ) {
			if ( array_key_exists( $key, $defaults ) ) {
				$settings[ $key ] = $defaults[ $key ];
			}
		}

		update_option( self::OPTION_NAME, $settings );
		$this->redirect_with_notice( 'settings-reset', 'success', $section ? $section : 'global' );
	}

	/**
	 * Adds a blocked customer identifier.
	 *
	 * @return void
	 */
	public function handle_add_blocked_customer() {
		check_admin_referer( 'bos_add_blocked_customer' );

		if ( ! self::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage blocked customers.', 'borbila-safeorder' ) );
		}

		$type   = isset( $_POST['bos_type'] ) ? sanitize_key( wp_unslash( $_POST['bos_type'] ) ) : '';
		$value  = isset( $_POST['bos_value'] ) ? sanitize_text_field( wp_unslash( $_POST['bos_value'] ) ) : '';
		$reason = isset( $_POST['bos_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bos_reason'] ) ) : '';
		$result = $this->fraud->add_blocked_customer( $type, $value, $reason );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( rawurlencode( $result->get_error_message() ), 'error', 'blocks' );
		}

		$normalized = BOS_Fraud::normalize_block_value( $type, $value );
		$log_data   = array(
			'message' => sprintf(
				/* translators: %s: block type */
				__( 'Blocked %s from settings page.', 'borbila-safeorder' ),
				$type
			),
		);

		if ( ! is_wp_error( $normalized ) ) {
			$log_data[ $type ] = $normalized;
		}

		$this->logger->log( 'blocked_' . $type, $log_data );
		$this->redirect_with_notice( 'block-added', 'success', 'blocks' );
	}

	/**
	 * Deletes a blocked customer identifier.
	 *
	 * @return void
	 */
	public function handle_delete_blocked_customer() {
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;

		check_admin_referer( 'bos_delete_blocked_customer_' . $id );

		if ( ! self::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage blocked customers.', 'borbila-safeorder' ) );
		}

		$deleted = $this->fraud->delete_blocked_customer( $id );
		$this->redirect_with_notice( $deleted ? 'block-deleted' : 'block-delete-failed', $deleted ? 'success' : 'error', 'blocks' );
	}

	/**
	 * Sanitizes an integer with min/max bounds.
	 *
	 * @param mixed $value Value.
	 * @param int   $min   Minimum.
	 * @param int   $max   Maximum.
	 * @return int
	 */
	private function sanitize_positive_int( $value, $min, $max ) {
		$value = absint( $value );
		$value = max( absint( $min ), $value );

		return min( absint( $max ), $value );
	}

	/**
	 * Sanitizes a decimal setting.
	 *
	 * @param mixed $value Value.
	 * @param float $min   Minimum.
	 * @param float $max   Maximum.
	 * @return float
	 */
	private function sanitize_decimal( $value, $min, $max ) {
		$value = wc_format_decimal( $value );
		$value = (float) $value;
		$value = max( (float) $min, $value );

		return min( (float) $max, $value );
	}

	/**
	 * Sanitizes a setting from a fixed choice list.
	 *
	 * @param mixed  $value   Value.
	 * @param array  $allowed Allowed values.
	 * @param string $default Default value.
	 * @return string
	 */
	private function sanitize_choice( $value, $allowed, $default ) {
		$value = sanitize_key( $value );

		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	/**
	 * Sanitizes a comma-separated ID list.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function sanitize_id_list( $value ) {
		$ids = array_filter( array_map( 'absint', explode( ',', (string) $value ) ) );

		return implode( ',', array_unique( $ids ) );
	}

	/**
	 * Gets setting keys for a section save/reset.
	 *
	 * @param string $section Section key.
	 * @return array
	 */
	private function get_keys_for_save( $section ) {
		$sections = self::sections();

		if ( isset( $sections[ $section ] ) ) {
			return $sections[ $section ]['keys'];
		}

		if ( 'global' === $section ) {
			$keys = array();

			foreach ( $sections as $data ) {
				$keys = array_merge( $keys, $data['keys'] );
			}

			return array_values( array_unique( $keys ) );
		}

		if ( 'courier_ratio' === $section ) {
			return array( 'courier_api_key' );
		}

		return array( 'same_phone_restriction_enabled', 'same_ip_restriction_enabled', 'same_restriction_window_hours', 'same_restriction_max_orders', 'global_limit_enabled', 'global_phone_max_orders', 'global_ip_max_orders', 'global_limit_window_hours' );
	}

	/**
	 * Sanitizes a setting by key.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	public function sanitize_setting_value( $key, $value ) {
		$key = sanitize_key( $key );

		if ( 0 === strpos( $key, 'module_' ) || in_array( $key, array( 'allow_shop_manager_access', 'delete_data_on_uninstall', 'same_phone_restriction_enabled', 'same_ip_restriction_enabled', 'global_limit_enabled', 'partial_payment_enabled', 'auto_cleanup_enabled', 'tracking_enable_browser_events', 'tracking_enable_server_events', 'tracking_debug_mode', 'tracking_gtm_enabled', 'tracking_gtm_data_layer_only', 'tracking_gtm_server_enabled', 'tracking_ga4_enabled', 'tracking_ga4_mp_enabled', 'tracking_meta_pixel_enabled', 'tracking_meta_capi_enabled', 'tracking_tiktok_pixel_enabled', 'tracking_tiktok_events_enabled' ), true ) ) {
			return ! empty( $value ) ? 1 : 0;
		}

		if ( in_array( $key, array( 'same_restriction_window_hours', 'global_limit_window_hours' ), true ) ) {
			return $this->sanitize_positive_int( $value, 1, 720 );
		}

		if ( in_array( $key, array( 'same_restriction_max_orders', 'global_phone_max_orders', 'global_ip_max_orders' ), true ) ) {
			return $this->sanitize_positive_int( $value, 1, 999 );
		}

		if ( 'courier_api_base_url' === $key ) {
			$url = untrailingslashit( esc_url_raw( (string) $value ) );

			return $url ? $url : self::defaults()['courier_api_base_url'];
		}

		if ( 'courier_api_endpoint' === $key ) {
			$endpoint = sanitize_text_field( (string) $value );
			$endpoint = '/' . ltrim( $endpoint, '/' );

			return '/' === $endpoint ? self::defaults()['courier_api_endpoint'] : $endpoint;
		}

		if ( 'courier_api_key' === $key ) {
			return sanitize_text_field( (string) $value );
		}

		if ( in_array( $key, array( 'cleanup_days', 'cleanup_logs_days', 'cleanup_incomplete_days', 'cleanup_funnel_days' ), true ) ) {
			return $this->sanitize_positive_int( $value, 1, 1825 );
		}

		if ( 'partial_payment_mode' === $key ) {
			return $this->sanitize_choice( $value, array( 'fixed', 'percentage' ), 'fixed' );
		}

		if ( 'partial_rule_scope' === $key ) {
			return $this->sanitize_choice( $value, array( 'global', 'products', 'categories' ), 'global' );
		}

		if ( 'partial_fixed_amount' === $key ) {
			return $this->sanitize_decimal( $value, 0, 999999 );
		}

		if ( 'partial_percentage' === $key ) {
			return $this->sanitize_decimal( $value, 1, 100 );
		}

		if ( in_array( $key, array( 'partial_product_ids', 'partial_category_ids' ), true ) ) {
			return $this->sanitize_id_list( $value );
		}

		if ( 'tracking_gtm_container_id' === $key ) {
			$value = strtoupper( sanitize_text_field( (string) $value ) );

			return preg_match( '/^GTM-[A-Z0-9]+$/', $value ) ? $value : '';
		}

		if ( 'tracking_gtm_server_url' === $key ) {
			return esc_url_raw( (string) $value );
		}

		if ( 'tracking_ga4_measurement_id' === $key ) {
			$value = strtoupper( sanitize_text_field( (string) $value ) );

			return preg_match( '/^G-[A-Z0-9]+$/', $value ) ? $value : '';
		}

		if ( 'tracking_meta_pixel_id' === $key ) {
			return preg_replace( '/[^0-9]/', '', (string) $value );
		}

		if ( 'tracking_meta_api_version' === $key ) {
			$value = strtolower( sanitize_text_field( (string) $value ) );

			return preg_match( '/^v[0-9]+\.[0-9]+$/', $value ) ? $value : self::defaults()['tracking_meta_api_version'];
		}

		if ( in_array( $key, array( 'tracking_gtm_server_secret', 'tracking_ga4_api_secret', 'tracking_meta_access_token', 'tracking_meta_test_event_code', 'tracking_tiktok_pixel_id', 'tracking_tiktok_access_token' ), true ) ) {
			return sanitize_text_field( (string) $value );
		}

		$defaults = self::defaults();

		return isset( $defaults[ $key ] ) ? $defaults[ $key ] : sanitize_text_field( (string) $value );
	}

	/**
	 * Redirects back to settings with a notice marker.
	 *
	 * @param string $message Notice code or encoded text.
	 * @param string $type    success/error.
	 * @param string $tab     settings section/page key.
	 * @return void
	 */
	private function redirect_with_notice( $message, $type = 'success', $tab = 'settings' ) {
		$page = 'bos-dashboard';
		$args = array();

		if ( in_array( $tab, array( 'order_limits', 'order-limits' ), true ) ) {
			$page        = 'bos-fraud-control';
			$args['tab'] = 'order-limits';
		} elseif ( in_array( $tab, array( 'blocks', 'blocked_customers', 'blocked-customers' ), true ) ) {
			$page        = 'bos-fraud-control';
			$args['tab'] = 'blocked-customers';
		} elseif ( 'courier_ratio' === $tab ) {
			$page        = 'bos-fraud-control';
			$args['tab'] = 'courier-ratio-check';
		} elseif ( 'recovery' === $tab ) {
			$page        = 'bos-recovery';
		} elseif ( 'payment' === $tab ) {
			$page        = 'bos-payment';
			$args['tab'] = 'partial-payment-settings';
		} elseif ( 'tools' === $tab ) {
			$page = 'bos-dashboard';
		} elseif ( 'server_tracking' === $tab ) {
			$page = 'bos-server-tracking';
			if ( isset( $_POST['bos_settings_tab'] ) ) {
				$tracking_tab = sanitize_key( wp_unslash( $_POST['bos_settings_tab'] ) );
				$tracking_tab = 'gtm-ga4' === $tracking_tab ? 'gtm' : $tracking_tab;
				if ( in_array( $tracking_tab, array( 'gtm', 'ga4', 'meta', 'tiktok' ), true ) ) {
					$args['tab'] = $tracking_tab;
				}
			}
		} else {
			$settings_tabs = array_keys( self::sections() );

			if ( 'global' === $tab || 'settings' === $tab ) {
				$page = 'bos-dashboard';
			} elseif ( 'license' === $tab ) {
				$page = 'bos-dashboard';
			} elseif ( in_array( $tab, $settings_tabs, true ) ) {
				$page = 'bos-dashboard';
			} else {
				$page = 'bos-dashboard';
			}
		}

		$url = add_query_arg(
			array_merge(
				array(
					'page'            => $page,
					'bos_notice'      => sanitize_text_field( $message ),
					'bos_notice_type' => 'error' === $type ? 'error' : 'success',
				),
				$args
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $url );
		exit;
	}
}
