<?php
/**
 * Plugin Name: Borbila SafeOrder
 * Plugin URI: https://borbila.com/
 * Description: Offline WooCommerce fraud protection, order recovery, partial payment, product analytics, profit reports, campaign tracking, funnel analytics, and server-side tracking.
 * Version: 4.0.0
 * Author: Borbila
 * Author URI: https://borbila.com/
 * Text Domain: borbila-safeorder
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 10.0
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

define( 'BOS_VERSION', '4.0.0' );
define( 'BOS_PLUGIN_FILE', __FILE__ );
define( 'BOS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'BOS_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'BOS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BOS_WP_TESTED_UP_TO', '6.8' );
define( 'BOS_GITHUB_OWNER', 'aynulislamboss-glitch' );
define( 'BOS_GITHUB_REPO', 'borbila-safeorder' );
define( 'BOS_GITHUB_ASSET', 'borbila-safeorder.zip' );

require_once BOS_PLUGIN_PATH . 'includes/class-bos-activator.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-logger.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-fraud.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-settings.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-github-updater.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-cart-snapshot.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-incomplete-orders.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-partial-payment.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-order-tags.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-analytics.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-product-cost.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-profit-calculator.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-campaign-tracking.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-funnel-tracking.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-server-side-tracking.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-reports.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-data-tools.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-notifications.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-health.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-license.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-courier-ratio.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bsp-courier-manager.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-admin.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-recovery-admin.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-checkout.php';
require_once BOS_PLUGIN_PATH . 'includes/class-bos-order-metabox.php';

/**
 * Developer hooks.
 *
 * Actions:
 * - borbila_safeorder_after_fraud_check
 * - borbila_safeorder_after_order_blocked
 * - borbila_safeorder_after_profit_calculated
 * - borbila_safeorder_after_campaign_saved
 * - borbila_safeorder_server_tracking_event
 *
 * Filters:
 * - borbila_safeorder_phone_validation
 * - borbila_safeorder_risk_score
 * - borbila_safeorder_profit_formula
 */

register_activation_hook( __FILE__, array( 'BOS_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BOS_Activator', 'deactivate' ) );
add_filter( 'cron_schedules', array( 'BOS_Activator', 'add_cron_schedules' ) );

/**
 * Registers the GitHub updater independently of WooCommerce availability.
 *
 * @return void
 */
function bos_register_github_updater() {
	static $updater = null;

	if ( null === $updater ) {
		$updater = new BSP_GitHub_Updater();
		$updater->init();
	}
}
add_action( 'plugins_loaded', 'bos_register_github_updater', 5 );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Shows a safe notice when WooCommerce is unavailable.
 *
 * @return void
 */
function bos_woocommerce_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Borbila SafeOrder requires WooCommerce. Plugin features are disabled until WooCommerce is active.', 'borbila-safeorder' );
	echo '</p></div>';
}

/**
 * Adds a Settings shortcut on the plugins screen.
 *
 * @param array $links Plugin action links.
 * @return array
 */
function bos_plugin_action_links( $links ) {
	$settings_link = sprintf(
		'<a href="%1$s">%2$s</a>',
		esc_url( admin_url( 'admin.php?page=bos-dashboard' ) ),
		esc_html__( 'Settings', 'borbila-safeorder' )
	);

	array_unshift( $links, $settings_link );

	return $links;
}
add_filter( 'plugin_action_links_' . BOS_PLUGIN_BASENAME, 'bos_plugin_action_links' );

/**
 * Keeps old Settings URLs from showing a WordPress permission error.
 *
 * @return void
 */
function bos_redirect_removed_settings_page() {
	if ( ! is_admin() || wp_doing_ajax() ) {
		return;
	}

	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

	if ( 'bos-settings' === $page ) {
		wp_safe_redirect( admin_url( 'admin.php?page=bos-dashboard' ) );
		exit;
	}
}
add_action( 'admin_init', 'bos_redirect_removed_settings_page', 1 );

/**
 * Boots plugin services after WooCommerce is loaded.
 *
 * @return void
 */
function bos_bootstrap() {
	load_plugin_textdomain( 'borbila-safeorder', false, dirname( BOS_PLUGIN_BASENAME ) . '/languages' );

	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'bos_woocommerce_missing_notice' );
		return;
	}

	BOS_Activator::maybe_upgrade();

	$logger     = new BOS_Logger();
	$fraud      = new BOS_Fraud( $logger );
	$incomplete = new BOS_Incomplete_Orders();
	$partial    = new BOS_Partial_Payment();
	$tags       = new BOS_Order_Tags( $fraud, $incomplete );
	$analytics  = new BSP_Analytics( $fraud );
	$campaign   = new BSP_Campaign_Tracking();
	$funnel     = new BSP_Funnel_Tracking( $campaign );
	$tracking   = new BSP_Server_Side_Tracking();
	$product    = new BSP_Product_Cost();
	$profit     = new BSP_Profit_Calculator();
	$setting    = new BOS_Settings( $fraud, $logger );
	$admin      = new BOS_Admin( $fraud, $logger, $setting, $analytics );
	$recovery   = new BOS_Recovery_Admin( $incomplete );
	$reports    = new BSP_Reports( $analytics );
	$tools      = new BSP_Data_Tools( $analytics );
	$notices    = new BSP_Notifications( $logger, $analytics );
	$health     = new BSP_Health();
	$license    = new BSP_License();
	$courier    = new BSP_Courier_Manager();
	$guard      = new BOS_Checkout( $fraud, $logger );
	$orders     = new BOS_Order_Metabox( $fraud, $logger );

	if ( BOS_Settings::is_module_enabled( 'campaign_tracking' ) ) {
		$campaign->init();
	}
	if ( BOS_Settings::is_module_enabled( 'funnel_tracking' ) ) {
		$funnel->init();
	}
	$tracking->init();
	if ( BOS_Settings::is_module_enabled( 'profit_calculator' ) || BOS_Settings::is_module_enabled( 'product_analytics' ) ) {
		$product->init();
	}
	if ( BOS_Settings::is_module_enabled( 'profit_calculator' ) ) {
		$profit->init();
	}
	$reports->init();
	$tools->init();
	$notices->init();
	$health->init();
	$license->init();
	$setting->init();
	$admin->init();
	$courier->init();
	$recovery->init();
	if ( BOS_Settings::is_module_enabled( 'incomplete_orders' ) ) {
		$incomplete->init();
	}
	if ( BOS_Settings::is_module_enabled( 'partial_payment' ) ) {
		$partial->init();
	}
	if ( BOS_Settings::is_module_enabled( 'order_risk_tagging' ) ) {
		$tags->init();
	}
	if ( BOS_Settings::is_module_enabled( 'phone_validation' ) || BOS_Settings::is_module_enabled( 'fraud_protection' ) || BOS_Settings::is_module_enabled( 'block_list' ) || BOS_Settings::is_module_enabled( 'order_limit' ) ) {
		$guard->init();
	}
	$orders->init();
}
add_action( 'plugins_loaded', 'bos_bootstrap', 20 );
