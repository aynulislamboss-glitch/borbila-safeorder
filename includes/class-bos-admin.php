<?php
/**
 * Admin pages.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders Borbila SafeOrder dashboard and settings pages.
 */
class BOS_Admin {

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
	 * Settings handler.
	 *
	 * @var BOS_Settings
	 */
	private $settings_handler;

	/**
	 * Analytics service.
	 *
	 * @var BSP_Analytics|null
	 */
	private $analytics;

	/**
	 * Constructor.
	 *
	 * @param BOS_Fraud    $fraud    Fraud service.
	 * @param BOS_Logger   $logger   Logger.
	 * @param BOS_Settings       $settings  Settings handler.
	 * @param BSP_Analytics|null $analytics Analytics service.
	 */
	public function __construct( $fraud, $logger, $settings, $analytics = null ) {
		$this->fraud            = $fraud;
		$this->logger           = $logger;
		$this->settings_handler = $settings;
		$this->analytics        = $analytics;
	}

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
		add_action( 'admin_post_bsp_recalculate_recent_profit', array( $this, 'handle_recalculate_recent_profit' ) );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'clear_dashboard_cache' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'clear_dashboard_cache' ) );
		add_action( 'updated_option', array( __CLASS__, 'clear_dashboard_cache_on_option_update' ), 10, 3 );
	}

	/**
	 * Admin capability used for menu pages.
	 *
	 * @param string $context Capability context: view/manage.
	 * @return string
	 */
	public static function capability( $context = 'view' ) {
		if ( 'manage' === $context ) {
			return 'manage_options';
		}

		$settings = BOS_Settings::get_settings();

		return ! empty( $settings['allow_shop_manager_access'] ) ? 'manage_woocommerce' : 'manage_options';
	}

	/**
	 * Checks whether current user can view plugin admin screens.
	 *
	 * @return bool
	 */
	public static function can_view() {
		return BOS_Settings::current_user_can_view();
	}

	/**
	 * Checks whether current user can manage protected plugin settings/tools.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Registers menu pages.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			__( 'SafeOrder', 'borbila-safeorder' ),
			__( 'SafeOrder', 'borbila-safeorder' ),
			self::capability(),
			'bos-dashboard',
			array( $this, 'render_dashboard_page' ),
			'dashicons-shield-alt',
			56
		);

		add_submenu_page(
			'bos-dashboard',
			__( 'Dashboard', 'borbila-safeorder' ),
			__( 'Dashboard', 'borbila-safeorder' ),
			self::capability(),
			'bos-dashboard',
			array( $this, 'render_dashboard_page' ),
			1
		);

		add_submenu_page(
			'bos-dashboard',
			__( 'Fraud Control', 'borbila-safeorder' ),
			__( 'Fraud Control', 'borbila-safeorder' ),
			self::capability(),
			'bos-fraud-control',
			array( $this, 'render_fraud_control_page' ),
			10
		);
	}

	/**
	 * Registers settings after analytics so sidebar order stays clean.
	 *
	 * @return void
	 */
	public function register_settings_menu() {
		return;
	}

	/**
	 * Enqueues scoped admin assets.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id = $screen ? $screen->id : '';
		$should    = false;
		$page      = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( false !== strpos( $hook, 'bos-' ) || false !== strpos( $screen_id, 'bos-' ) ) {
			$should = true;
		}

		if ( false !== strpos( $hook, 'bsp-' ) || false !== strpos( $screen_id, 'bsp-' ) || 0 === strpos( $page, 'bsp-' ) ) {
			$should = true;
		}

		if ( in_array( $screen_id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) || false !== strpos( $screen_id, 'wc-orders' ) ) {
			$should = true;
		}

		if ( ! $should ) {
			return;
		}

		$admin_css_file    = BOS_PLUGIN_PATH . 'assets/css/admin.css';
		$admin_css_version = BOS_VERSION . ( file_exists( $admin_css_file ) ? '-' . filemtime( $admin_css_file ) : '' );
		$admin_js_file     = BOS_PLUGIN_PATH . 'assets/js/admin.js';
		$admin_js_version  = BOS_VERSION . ( file_exists( $admin_js_file ) ? '-' . filemtime( $admin_js_file ) : '' );

		wp_enqueue_style( 'bos-admin', BOS_PLUGIN_URL . 'assets/css/admin.css', array(), $admin_css_version );
		wp_enqueue_script( 'bos-admin', BOS_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), $admin_js_version, true );
		wp_localize_script(
			'bos-admin',
			'bspOrderFraudCheck',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'bsp_order_courier_check' ),
				'strings' => array(
					'loading' => __( 'Checking...', 'borbila-safeorder' ),
					'failed'  => __( 'Courier check failed. Please try again.', 'borbila-safeorder' ),
				),
			)
		);

		if ( 'bos-dashboard' === $page || 'toplevel_page_bos-dashboard' === $screen_id ) {
			wp_enqueue_script( 'bsp-chartjs', BOS_PLUGIN_URL . 'assets/js/chart.min.js', array(), BOS_VERSION, true );
			wp_enqueue_script( 'bsp-admin-charts', BOS_PLUGIN_URL . 'assets/js/admin-charts.js', array( 'bsp-chartjs' ), BOS_VERSION, true );
		}
	}

	/**
	 * Renders redirected admin notices.
	 *
	 * @return void
	 */
	public function render_admin_notice() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( ! in_array( $page, array( 'bos-dashboard', 'bos-fraud-control', 'bos-recovery', 'bos-payment', 'bos-analytics', 'bos-server-tracking', 'bos-import-export', 'bos-system-health', 'bos-courier-name' ), true ) ) {
			return;
		}

		if ( empty( $_GET['bos_notice'] ) ) {
			return;
		}

		$notice = sanitize_text_field( wp_unslash( $_GET['bos_notice'] ) );
		$type   = isset( $_GET['bos_notice_type'] ) && 'error' === sanitize_key( wp_unslash( $_GET['bos_notice_type'] ) ) ? 'error' : 'success';

		$messages = array(
			'settings-saved'      => __( 'Settings saved.', 'borbila-safeorder' ),
			'settings-reset'      => __( 'Settings section reset.', 'borbila-safeorder' ),
			'block-added'         => __( 'Blocked customer saved.', 'borbila-safeorder' ),
			'block-deleted'       => __( 'Blocked customer removed.', 'borbila-safeorder' ),
			'block-delete-failed' => __( 'Could not remove blocked customer.', 'borbila-safeorder' ),
			'profit-recalculated' => __( 'Recent order profits recalculated successfully.', 'borbila-safeorder' ),
		);

		$message = isset( $messages[ $notice ] ) ? $messages[ $notice ] : rawurldecode( $notice );

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}

	/**
	 * Renders dashboard page.
	 *
	 * @return void
	 */
	public function render_dashboard_page() {
		if ( ! self::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}

		$data = $this->get_dashboard_data();
		$this->register_dashboard_charts( $data );

		?>
		<div class="wrap bos-wrap bsp-dashboard">
			<?php
			self::render_header(
				__( 'SafeOrder', 'borbila-safeorder' ),
				__( 'Offline fraud protection, recovery, profit, and analytics for WooCommerce orders.', 'borbila-safeorder' ),
				array(
					array(
						'label'   => __( 'Fraud Control', 'borbila-safeorder' ),
						'url'     => admin_url( 'admin.php?page=bos-fraud-control' ),
						'primary' => true,
					),
					array(
						'label' => __( 'View Reports', 'borbila-safeorder' ),
						'url'   => $this->get_first_report_url(),
					),
					array(
						'label' => __( 'System Health', 'borbila-safeorder' ),
						'url'   => admin_url( 'admin.php?page=bos-system-health' ),
					),
				)
			);
			?>

			<?php do_action( 'bsp_dashboard_notifications' ); ?>

			<section class="bsp-dashboard-section">
				<div class="bsp-section-title">
					<h2><?php esc_html_e( 'Business Overview', 'borbila-safeorder' ); ?></h2>
				</div>
				<?php $this->render_metric_grid( $data['primary_cards'], 'bsp-kpi-grid-primary' ); ?>
			</section>

			<section class="bsp-dashboard-section">
				<div class="bsp-section-title">
					<h2><?php esc_html_e( 'Operations', 'borbila-safeorder' ); ?></h2>
				</div>
				<?php $this->render_metric_grid( $data['secondary_cards'], 'bsp-kpi-grid-secondary' ); ?>
			</section>

			<?php $this->render_today_summary( $data['today'] ); ?>

			<div class="bsp-chart-grid">
				<?php $this->render_dashboard_chart_card( 'bspRevenueProfitChart', __( 'Revenue vs Net Profit', 'borbila-safeorder' ), $data['charts']['revenue_profit']['has_data'] ); ?>
				<?php $this->render_dashboard_chart_card( 'bspDeliveredReturnedChart', __( 'Delivered vs Returned', 'borbila-safeorder' ), $data['charts']['delivered_returned']['has_data'] ); ?>
				<?php $this->render_dashboard_chart_card( 'bspFunnelChart', __( 'Conversion Funnel', 'borbila-safeorder' ), $data['charts']['funnel']['has_data'] ); ?>
			</div>

			<div class="bos-grid-two bsp-dashboard-tables">
				<section class="bos-card">
					<div class="bos-card-head">
						<h2><?php esc_html_e( 'Top Products', 'borbila-safeorder' ); ?></h2>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-analytics&tab=product-analytics' ) ); ?>"><?php esc_html_e( 'Open Analytics', 'borbila-safeorder' ); ?></a>
					</div>
					<?php $this->render_top_products_table( $data['top_products'] ); ?>
				</section>

				<section class="bos-card">
					<div class="bos-card-head">
						<h2><?php esc_html_e( 'Risk Products', 'borbila-safeorder' ); ?></h2>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-analytics&tab=product-analytics' ) ); ?>"><?php esc_html_e( 'Review All', 'borbila-safeorder' ); ?></a>
					</div>
					<?php $this->render_risk_products_table( $data['risk_products'] ); ?>
				</section>
			</div>

			<div class="bos-grid-two bsp-dashboard-tables">
				<section class="bos-card">
					<div class="bos-card-head">
						<h2><?php esc_html_e( 'Recent suspicious orders', 'borbila-safeorder' ); ?></h2>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-fraud-control&tab=suspicious-orders' ) ); ?>"><?php esc_html_e( 'View All', 'borbila-safeorder' ); ?></a>
					</div>
					<?php $this->render_suspicious_orders_table( $data['suspicious_orders'] ); ?>
				</section>

				<section class="bos-card">
					<div class="bos-card-head">
						<h2><?php esc_html_e( 'Fraud activity log', 'borbila-safeorder' ); ?></h2>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-fraud-control&tab=fraud-logs' ) ); ?>"><?php esc_html_e( 'View Logs', 'borbila-safeorder' ); ?></a>
					</div>
					<?php $this->render_logs_table( $data['logs'] ); ?>
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders a reusable plugin page header.
	 *
	 * @param string $title    Title.
	 * @param string $subtitle Subtitle.
	 * @param array  $actions  Action buttons.
	 * @return void
	 */
	public static function render_header( $title, $subtitle, $actions = array() ) {
		?>
		<div class="bos-page-header bsp-page-header">
			<div class="bsp-page-header-copy">
				<span class="bsp-brand-mark" aria-hidden="true">
					<svg viewBox="0 0 24 24" focusable="false" role="img">
						<path d="M12 2.75 5 5.55v5.7c0 4.45 2.98 8.6 7 9.98 4.02-1.38 7-5.53 7-9.98v-5.7l-7-2.8Z" />
						<path d="m9.45 12.15 1.65 1.65 3.7-4" />
					</svg>
				</span>
				<div>
					<h1><?php echo esc_html( $title ); ?></h1>
					<p><?php echo esc_html( $subtitle ); ?></p>
				</div>
			</div>
			<div class="bsp-page-header-actions">
				<span class="bos-version-badge"><?php echo esc_html( 'v' . BOS_VERSION ); ?></span>
				<?php foreach ( $actions as $action ) : ?>
					<a class="button <?php echo ! empty( $action['primary'] ) ? 'button-primary bos-primary' : ''; ?>" href="<?php echo esc_url( $action['url'] ); ?>">
						<?php echo esc_html( $action['label'] ); ?>
					</a>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders a reusable section page with internal vertical tabs.
	 *
	 * @param array  $tabs   Tab map.
	 * @param string $active Active tab key.
	 * @return void
	 */
	public static function render_section_tabs( $tabs, $active ) {
		?>
		<div class="bsp-section-layout">
			<nav class="bsp-section-tabs" aria-label="<?php esc_attr_e( 'Section tabs', 'borbila-safeorder' ); ?>">
				<?php foreach ( $tabs as $key => $tab ) : ?>
					<a class="bsp-section-tab <?php echo esc_attr( $active === $key ? 'active' : '' ); ?>" href="<?php echo esc_url( $tab['url'] ); ?>">
						<?php echo esc_html( $tab['label'] ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<div class="bsp-section-content">
		<?php
	}

	/**
	 * Closes reusable section tabs markup.
	 *
	 * @return void
	 */
	public static function close_section_tabs() {
		?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders a compact module toggle with no visible text.
	 *
	 * @param string $module Module slug.
	 * @return void
	 */
	public static function render_module_toggle( $module ) {
		if ( ! self::can_manage() ) {
			return;
		}

		$module = sanitize_key( $module );

		if ( ! isset( BOS_Settings::modules()[ $module ] ) ) {
			return;
		}

		$current_args = array_map( 'sanitize_text_field', wp_unslash( $_GET ) );
		$current_url  = add_query_arg( $current_args, admin_url( 'admin.php' ) );
		$enabled     = BOS_Settings::is_module_enabled( $module );
		$toggle_url  = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'bos_toggle_module',
					'module'   => $module,
					'enabled'  => $enabled ? 0 : 1,
					'redirect' => rawurlencode( $current_url ),
				),
				admin_url( 'admin-post.php' )
			),
			'bos_toggle_module'
		);

		?>
		<label class="bos-switch-row bsp-module-toggle-only">
			<input type="checkbox" <?php checked( $enabled ); ?> aria-label="<?php echo esc_attr( BOS_Settings::modules()[ $module ] ); ?>" data-toggle-url="<?php echo esc_url( $toggle_url ); ?>" />
			<i aria-hidden="true"></i>
		</label>
		<?php
	}

	/**
	 * Renders a common empty state for sections with every module disabled.
	 *
	 * @param string $title Title.
	 * @param string $text  Description.
	 * @return void
	 */
	public static function render_disabled_modules_state( $title, $text ) {
		?>
		<section class="bos-card">
			<div class="bsp-empty-state">
				<span class="dashicons dashicons-hidden" aria-hidden="true"></span>
				<strong><?php echo esc_html( $title ); ?></strong>
				<p><?php echo esc_html( $text ); ?></p>
			</div>
		</section>
		<?php
	}

	/**
	 * Renders a disabled tab shell with only the module toggle.
	 *
	 * @param string $module Module slug.
	 * @param string $title  Card title.
	 * @return void
	 */
	public static function render_disabled_tab_card( $module, $title ) {
		?>
		<section class="bos-card">
			<div class="bos-card-head">
				<h2><?php echo esc_html( $title ); ?></h2>
				<?php self::render_module_toggle( $module ); ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Gets cached dashboard data.
	 *
	 * @return array
	 */
	private function get_dashboard_data() {
		$cached = get_transient( 'bsp_dashboard_data_v2' );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$data = $this->build_dashboard_data();
		set_transient( 'bsp_dashboard_data_v2', $data, 5 * MINUTE_IN_SECONDS );

		return $data;
	}

	/**
	 * Builds dashboard data.
	 *
	 * @return array
	 */
	private function build_dashboard_data() {
		$blocked_order_types = array( 'blocked_checkout', 'order_limit_exceeded' );
		$today_date          = current_time( 'Y-m-d' );
		$today_start         = $today_date . ' 00:00:00';
		$profit              = $this->analytics instanceof BSP_Analytics ? $this->analytics->get_profit_summary() : $this->empty_profit_summary();
		$today_profit        = $this->analytics instanceof BSP_Analytics ? $this->analytics->get_profit_summary( array( 'date_from' => $today_date, 'date_to' => $today_date ) ) : $this->empty_profit_summary();
		$events              = $this->analytics instanceof BSP_Analytics ? $this->analytics->get_event_counts() : $this->empty_event_counts();
		$today_events        = $this->analytics instanceof BSP_Analytics ? $this->analytics->get_event_counts( array( 'date_from' => $today_date, 'date_to' => $today_date ) ) : $this->empty_event_counts();
		$orders              = max( absint( $profit['orders'] ), absint( $events['order_created'] ) );
		$today_orders        = max( absint( $today_profit['orders'] ), absint( $today_events['order_created'] ) );
		$views               = absint( $events['product_view'] );
		$returned            = absint( $events['order_returned'] );
		$conversion          = $views > 0 ? round( $orders / $views * 100, 2 ) : 0;
		$return_rate         = $orders > 0 ? round( $returned / $orders * 100, 2 ) : 0;
		$blocked_orders      = $this->logger->count_by_types( $blocked_order_types );
		$blocked_today       = $this->logger->count_by_types( $blocked_order_types, $today_start );
		$product_rows        = $this->analytics instanceof BSP_Analytics ? $this->analytics->get_product_analytics( array( 'per_page' => 200 ) ) : array( 'rows' => array() );
		$top_products        = $this->get_top_product_rows( $product_rows['rows'] );
		$risk_products       = $this->get_risk_product_rows( $product_rows['rows'] );

		return array(
			'primary_cards'     => array(
				array( 'label' => __( 'Total Revenue', 'borbila-safeorder' ), 'value' => $this->format_money( $profit['revenue'] ), 'tone' => 'success', 'icon' => 'dashicons-money-alt', 'hint' => __( 'WooCommerce revenue', 'borbila-safeorder' ) ),
				array( 'label' => __( 'Net Profit', 'borbila-safeorder' ), 'value' => $this->format_money( $profit['net_profit'] ), 'tone' => (float) $profit['net_profit'] < 0 ? 'danger' : 'success', 'icon' => 'dashicons-chart-line', 'hint' => __( 'After saved costs', 'borbila-safeorder' ) ),
				array( 'label' => __( 'Orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $orders ), 'tone' => 'neutral', 'icon' => 'dashicons-cart', 'hint' => __( 'Tracked order count', 'borbila-safeorder' ) ),
				array( 'label' => __( 'Overall Conversion Rate', 'borbila-safeorder' ), 'value' => $conversion . '%', 'tone' => 'neutral', 'icon' => 'dashicons-performance', 'hint' => __( 'Orders from views', 'borbila-safeorder' ) ),
			),
			'secondary_cards'   => array(
				array( 'label' => __( 'Blocked Orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $blocked_orders ), 'tone' => 'danger', 'icon' => 'dashicons-shield-alt' ),
				array( 'label' => __( 'Suspicious Orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $this->fraud->count_suspicious_orders() ), 'tone' => 'warning', 'icon' => 'dashicons-flag' ),
				array( 'label' => __( 'Orders Blocked Today', 'borbila-safeorder' ), 'value' => number_format_i18n( $blocked_today ), 'tone' => 'danger', 'icon' => 'dashicons-lock' ),
				array( 'label' => __( 'Product Views', 'borbila-safeorder' ), 'value' => number_format_i18n( $views ), 'tone' => 'neutral', 'icon' => 'dashicons-visibility' ),
				array( 'label' => __( 'Add to Cart', 'borbila-safeorder' ), 'value' => number_format_i18n( $events['add_to_cart'] ), 'tone' => 'neutral', 'icon' => 'dashicons-cart' ),
				array( 'label' => __( 'Checkout Visits', 'borbila-safeorder' ), 'value' => number_format_i18n( $events['checkout_visit'] ), 'tone' => 'neutral', 'icon' => 'dashicons-clipboard' ),
				array( 'label' => __( 'Delivered Orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $events['order_completed'] ), 'tone' => 'success', 'icon' => 'dashicons-yes-alt' ),
				array( 'label' => __( 'Returned Orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $returned ), 'tone' => 'danger', 'icon' => 'dashicons-undo' ),
			),
			'today'            => array(
				array( 'label' => __( 'Today Orders', 'borbila-safeorder' ), 'value' => number_format_i18n( $today_orders ), 'tone' => 'neutral', 'icon' => 'dashicons-cart' ),
				array( 'label' => __( 'Today Revenue', 'borbila-safeorder' ), 'value' => $this->format_money( $today_profit['revenue'] ), 'tone' => 'success', 'icon' => 'dashicons-money-alt' ),
				array( 'label' => __( 'Today Net Profit', 'borbila-safeorder' ), 'value' => $this->format_money( $today_profit['net_profit'] ), 'tone' => (float) $today_profit['net_profit'] < 0 ? 'danger' : 'success', 'icon' => 'dashicons-chart-line' ),
				array( 'label' => __( 'Today Fraud Attempts', 'borbila-safeorder' ), 'value' => number_format_i18n( $blocked_today ), 'tone' => 'danger', 'icon' => 'dashicons-shield-alt' ),
			),
			'top_products'     => $top_products,
			'risk_products'    => $risk_products,
			'suspicious_orders'=> $this->fraud->get_recent_suspicious_orders( 5 ),
			'logs'             => $this->logger->get_recent( 5 ),
			'charts'           => $this->build_dashboard_charts(),
			'return_rate'      => $return_rate,
		);
	}

	/**
	 * Registers dashboard chart data for the local Chart.js renderer.
	 *
	 * @param array $data Dashboard data.
	 * @return void
	 */
	private function register_dashboard_charts( $data ) {
		if ( ! wp_script_is( 'bsp-admin-charts', 'enqueued' ) ) {
			return;
		}

		$charts = array(
			'bspRevenueProfitChart'     => $data['charts']['revenue_profit'],
			'bspDeliveredReturnedChart' => $data['charts']['delivered_returned'],
			'bspFunnelChart'            => $data['charts']['funnel'],
		);

		wp_add_inline_script( 'bsp-admin-charts', 'window.BSPCharts = window.BSPCharts || {}; Object.assign(window.BSPCharts, ' . wp_json_encode( $charts ) . ');', 'before' );
	}

	/**
	 * Renders today summary cards.
	 *
	 * @param array $cards Cards.
	 * @return void
	 */
	private function render_today_summary( $cards ) {
		?>
		<section class="bsp-today-summary">
			<div class="bsp-section-title">
				<h2><?php esc_html_e( 'Today Summary', 'borbila-safeorder' ); ?></h2>
				<p><?php esc_html_e( 'A focused look at today’s order, profit, recovery, and fraud movement.', 'borbila-safeorder' ); ?></p>
			</div>
			<?php $this->render_metric_grid( $cards, 'bsp-kpi-grid-today' ); ?>
		</section>
		<?php
	}

	/**
	 * Renders a metric grid.
	 *
	 * @param array  $cards Cards.
	 * @param string $class Extra class.
	 * @return void
	 */
	private function render_metric_grid( $cards, $class = '' ) {
		?>
		<div class="bsp-kpi-grid <?php echo esc_attr( $class ); ?>">
			<?php foreach ( $cards as $card ) : ?>
				<?php $this->render_metric_card( $card ); ?>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Renders one metric card.
	 *
	 * @param array $card Card data.
	 * @return void
	 */
	private function render_metric_card( $card ) {
		$icon = ! empty( $card['icon'] ) ? sanitize_key( str_replace( 'dashicons-', '', $card['icon'] ) ) : 'chart-bar';
		?>
		<div class="bos-stat bsp-kpi-card bos-stat-<?php echo esc_attr( $card['tone'] ); ?>">
			<div class="bsp-kpi-card-head">
				<span class="bsp-kpi-label"><?php echo esc_html( $card['label'] ); ?></span>
				<span class="bsp-kpi-icon" aria-hidden="true"><?php $this->render_metric_icon_svg( $icon ); ?></span>
			</div>
			<strong title="<?php echo esc_attr( wp_strip_all_tags( $card['value'] ) ); ?>"><?php echo esc_html( wp_strip_all_tags( $card['value'] ) ); ?></strong>
			<?php if ( ! empty( $card['hint'] ) ) : ?>
				<small><?php echo esc_html( $card['hint'] ); ?></small>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders a crisp inline SVG for dashboard KPI cards.
	 *
	 * @param string $icon Icon key.
	 * @return void
	 */
	private function render_metric_icon_svg( $icon ) {
		$icons = array(
			'money-alt'   => '<circle cx="12" cy="12" r="8"></circle><path d="M12 7v10M9.5 9.5c.6-.7 1.5-1 2.5-1 1.4 0 2.4.7 2.4 1.8 0 2.5-4.8 1.1-4.8 3.6 0 1.1 1 1.8 2.5 1.8 1.1 0 2-.3 2.7-1"></path>',
			'chart-line'  => '<path d="M4 18h16"></path><path d="M6 15l4-4 3 3 5-7"></path><path d="M16 7h2v2"></path>',
			'cart'        => '<path d="M5 6h2l1.4 7.3a2 2 0 0 0 2 1.7h5.8a2 2 0 0 0 1.9-1.4L20 8H8"></path><circle cx="10" cy="19" r="1.4"></circle><circle cx="17" cy="19" r="1.4"></circle>',
			'performance' => '<path d="M5 15a7 7 0 1 1 14 0"></path><path d="M12 15l4-5"></path><path d="M8 19h8"></path>',
			'shield-alt'  => '<path d="M12 3l7 3v5.5c0 4.2-2.8 8-7 9.5-4.2-1.5-7-5.3-7-9.5V6l7-3z"></path><path d="M9 12l2 2 4-4"></path>',
			'flag'        => '<path d="M6 20V5"></path><path d="M6 5h9l-1.5 3L15 11H6"></path>',
			'lock'        => '<rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path><path d="M12 14v2"></path>',
			'visibility'  => '<path d="M3 12s3.5-6 9-6 9 6 9 6-3.5 6-9 6-9-6-9-6z"></path><circle cx="12" cy="12" r="2.5"></circle>',
			'clipboard'   => '<rect x="6" y="5" width="12" height="16" rx="2"></rect><path d="M9 5.5A2 2 0 0 1 11 4h2a2 2 0 0 1 2 1.5"></path><path d="M9 11h6M9 15h4"></path>',
			'yes-alt'     => '<circle cx="12" cy="12" r="8"></circle><path d="M8.5 12.2l2.2 2.2 4.8-5"></path>',
			'undo'        => '<path d="M9 7H5v4"></path><path d="M5 11a7 7 0 1 0 2-4.9L5 8"></path>',
			'chart-bar'   => '<path d="M5 19V9"></path><path d="M12 19V5"></path><path d="M19 19v-7"></path>',
		);

		$paths = isset( $icons[ $icon ] ) ? $icons[ $icon ] : $icons['chart-bar'];

		echo '<svg viewBox="0 0 24 24" focusable="false" role="img">' . $paths . '</svg>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Renders a chart card.
	 *
	 * @param string $id       Canvas ID.
	 * @param string $title    Title.
	 * @param bool   $has_data Has data.
	 * @return void
	 */
	private function render_dashboard_chart_card( $id, $title, $has_data ) {
		?>
		<section class="bos-card bsp-chart-card">
			<div class="bos-card-head">
				<h2><?php echo esc_html( $title ); ?></h2>
			</div>
			<div class="bsp-chart-wrap">
				<canvas id="<?php echo esc_attr( $id ); ?>" height="160"></canvas>
				<?php if ( ! $has_data ) : ?>
					<?php $this->render_empty_state( __( 'No chart data yet', 'borbila-safeorder' ), __( 'Start receiving WooCommerce orders and tracking events to see this chart.', 'borbila-safeorder' ), '', '' ); ?>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Builds chart payloads for dashboard charts.
	 *
	 * @return array
	 */
	private function build_dashboard_charts() {
		$funnel = $this->analytics instanceof BSP_Analytics ? $this->analytics->get_funnel_summary() : array( 'rows' => array() );
		$funnel_rows = isset( $funnel['rows'] ) ? $funnel['rows'] : array();
		$revenue_profit = $this->get_revenue_profit_chart_data();
		$delivery_counts = $this->analytics instanceof BSP_Analytics ? $this->analytics->get_event_counts() : $this->empty_event_counts();

		return array(
			'revenue_profit'     => $revenue_profit,
			'delivered_returned' => array(
				'type'     => 'delivery_return',
				'labels'   => array( __( 'Delivered', 'borbila-safeorder' ), __( 'Returned', 'borbila-safeorder' ) ),
				'values'   => array( absint( $delivery_counts['order_completed'] ), absint( $delivery_counts['order_returned'] ) ),
				'has_data' => ( absint( $delivery_counts['order_completed'] ) + absint( $delivery_counts['order_returned'] ) ) > 0,
			),
			'funnel'             => array(
				'type'     => 'dashboard_funnel',
				'data'     => $funnel_rows,
				'has_data' => array_sum( wp_list_pluck( $funnel_rows, 'count' ) ) > 0,
			),
		);
	}

	/**
	 * Builds revenue/profit daily chart data.
	 *
	 * @return array
	 */
	private function get_revenue_profit_chart_data() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array(
				'type'     => 'revenue_profit',
				'labels'   => array(),
				'revenue'  => array(),
				'profit'   => array(),
				'has_data' => false,
			);
		}

		$days       = 14;
		$labels     = array();
		$keys       = array();
		$revenue    = array();
		$profit     = array();
		$start_time = current_time( 'timestamp' ) - ( $days - 1 ) * DAY_IN_SECONDS;

		for ( $i = 0; $i < $days; $i++ ) {
			$time      = $start_time + ( $i * DAY_IN_SECONDS );
			$key       = date_i18n( 'Y-m-d', $time );
			$labels[]  = date_i18n( 'M j', $time );
			$keys[]    = $key;
			$revenue[ $key ] = 0;
			$profit[ $key ]  = 0;
		}

		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => 1000,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'return'       => 'objects',
				'status'       => array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-returned', 'wc-partially-paid' ),
				'date_created' => strtotime( reset( $keys ) . ' 00:00:00' ) . '...' . strtotime( end( $keys ) . ' 23:59:59' ),
			)
		);

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || ! $order->get_date_created() ) {
				continue;
			}

			$key = $order->get_date_created()->date_i18n( 'Y-m-d' );

			if ( ! isset( $revenue[ $key ] ) ) {
				continue;
			}

			$revenue[ $key ] += (float) $order->get_meta( '_borbila_revenue', true );
			$profit[ $key ]  += (float) $order->get_meta( '_borbila_net_profit', true );
		}

		$revenue_values = array_values( $revenue );
		$profit_values  = array_values( $profit );

		return array(
			'type'     => 'revenue_profit',
			'labels'   => $labels,
			'revenue'  => $revenue_values,
			'profit'   => $profit_values,
			'has_data' => ( array_sum( $revenue_values ) + array_sum( array_map( 'abs', $profit_values ) ) ) > 0,
		);
	}

	/**
	 * Gets top product rows.
	 *
	 * @param array $rows Product rows.
	 * @return array
	 */
	private function get_top_product_rows( $rows ) {
		usort(
			$rows,
			function ( $a, $b ) {
				if ( $a['orders'] === $b['orders'] ) {
					return $b['revenue'] <=> $a['revenue'];
				}

				return $b['orders'] <=> $a['orders'];
			}
		);

		return array_slice( $rows, 0, 5 );
	}

	/**
	 * Gets product risk rows.
	 *
	 * @param array $rows Product rows.
	 * @return array
	 */
	private function get_risk_product_rows( $rows ) {
		usort(
			$rows,
			function ( $a, $b ) {
				$rank = array( 'high' => 3, 'medium' => 2, 'low' => 1 );
				$a_score = isset( $rank[ $a['risk_level'] ] ) ? $rank[ $a['risk_level'] ] : 0;
				$b_score = isset( $rank[ $b['risk_level'] ] ) ? $rank[ $b['risk_level'] ] : 0;

				if ( $a_score === $b_score ) {
					return $b['return_rate'] <=> $a['return_rate'];
				}

				return $b_score <=> $a_score;
			}
		);

		return array_slice( $rows, 0, 5 );
	}

	/**
	 * Renders top product table.
	 *
	 * @param array $rows Product rows.
	 * @return void
	 */
	private function render_top_products_table( $rows ) {
		if ( empty( $rows ) ) {
			$this->render_empty_state( __( 'No order data yet', 'borbila-safeorder' ), __( 'Start receiving WooCommerce orders to see top product analytics.', 'borbila-safeorder' ), __( 'Open Product Analytics', 'borbila-safeorder' ), admin_url( 'admin.php?page=bos-analytics&tab=product-analytics' ) );
			return;
		}

		?>
		<table class="widefat fixed striped bos-table bsp-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Orders', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Revenue', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Net Profit', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Return Rate', 'borbila-safeorder' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php $this->render_product_name( $row ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?></td>
						<td><?php echo esc_html( $this->format_money( $row['revenue'] ) ); ?></td>
						<td><?php echo esc_html( $this->format_money( $row['net_profit'] ) ); ?></td>
						<td><?php echo esc_html( $row['return_rate'] ); ?>%</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders risk product table.
	 *
	 * @param array $rows Product rows.
	 * @return void
	 */
	private function render_risk_products_table( $rows ) {
		if ( empty( $rows ) ) {
			$this->render_empty_state( __( 'No product risk data yet', 'borbila-safeorder' ), __( 'Return, cancellation, and fraud signals will appear after orders are tracked.', 'borbila-safeorder' ), '', '' );
			return;
		}

		?>
		<table class="widefat fixed striped bos-table bsp-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Return Rate', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Cancel Rate', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Risk Level', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Action', 'borbila-safeorder' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php $cancel_rate = $row['orders'] > 0 ? round( $row['cancelled'] / $row['orders'] * 100, 2 ) : 0; ?>
					<tr>
						<td><?php $this->render_product_name( $row ); ?></td>
						<td><?php echo esc_html( $row['return_rate'] ); ?>%</td>
						<td><?php echo esc_html( $cancel_rate ); ?>%</td>
						<td><?php $this->render_product_risk_badge( $row['risk_label'], $row['risk_level'] ); ?></td>
						<td>
							<a class="button" href="<?php echo esc_url( get_edit_post_link( absint( $row['product_id'] ), '' ) ); ?>"><?php esc_html_e( 'View Product', 'borbila-safeorder' ); ?></a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders product name with clamp.
	 *
	 * @param array $row Product row.
	 * @return void
	 */
	private function render_product_name( $row ) {
		$name = isset( $row['product_name'] ) ? (string) $row['product_name'] : '';
		printf( '<span class="bsp-line-clamp-2" title="%1$s">%2$s</span>', esc_attr( $name ), esc_html( $name ) );
	}

	/**
	 * Renders product risk badge.
	 *
	 * @param string $label Label.
	 * @param string $level Level.
	 * @return void
	 */
	private function render_product_risk_badge( $label, $level ) {
		printf( '<span class="bsp-risk-badge bsp-risk-%1$s">%2$s</span>', esc_attr( sanitize_html_class( $level ) ), esc_html( $label ) );
	}

	/**
	 * Renders a polished empty state.
	 *
	 * @param string $title Title.
	 * @param string $text  Text.
	 * @param string $label Optional button label.
	 * @param string $url   Optional button URL.
	 * @return void
	 */
	private function render_empty_state( $title, $text, $label = '', $url = '' ) {
		?>
		<div class="bsp-empty-state">
			<span class="dashicons dashicons-chart-area" aria-hidden="true"></span>
			<strong><?php echo esc_html( $title ); ?></strong>
			<p><?php echo esc_html( $text ); ?></p>
			<?php if ( $label && $url ) : ?>
				<a class="button button-primary bos-primary" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Formats money for compact dashboard display.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private function format_money( $amount ) {
		return wp_strip_all_tags( wc_price( (float) $amount ) );
	}

	/**
	 * Gets empty profit summary.
	 *
	 * @return array
	 */
	private function empty_profit_summary() {
		return array(
			'revenue'          => 0,
			'product_cost'     => 0,
			'packaging_cost'   => 0,
			'courier_charge'   => 0,
			'return_loss'      => 0,
			'transaction_cost' => 0,
			'net_profit'       => 0,
			'orders'           => 0,
		);
	}

	/**
	 * Gets empty event counts.
	 *
	 * @return array
	 */
	private function empty_event_counts() {
		return array(
			'product_view'    => 0,
			'add_to_cart'     => 0,
			'checkout_visit'  => 0,
			'order_created'   => 0,
			'order_completed' => 0,
			'order_cancelled' => 0,
			'order_returned'  => 0,
		);
	}

	/**
	 * Gets first available report URL.
	 *
	 * @return string
	 */
	private function get_first_report_url() {
		if ( BOS_Settings::is_module_enabled( 'product_analytics' ) ) {
			return admin_url( 'admin.php?page=bos-analytics&tab=product-analytics' );
		}

		if ( BOS_Settings::is_module_enabled( 'profit_calculator' ) ) {
			return admin_url( 'admin.php?page=bos-analytics&tab=profit-reports' );
		}

		if ( BOS_Settings::is_module_enabled( 'campaign_tracking' ) ) {
			return admin_url( 'admin.php?page=bos-analytics&tab=campaign-tracking' );
		}

		if ( BOS_Settings::is_module_enabled( 'funnel_tracking' ) ) {
			return admin_url( 'admin.php?page=bos-analytics&tab=funnel-analytics' );
		}

		return admin_url( 'admin.php?page=bos-analytics' );
	}

	/**
	 * Clears cached dashboard metrics.
	 *
	 * @return void
	 */
	public static function clear_dashboard_cache() {
		delete_transient( 'bsp_dashboard_data_v2' );
	}

	/**
	 * Clears dashboard cache after plugin settings change.
	 *
	 * @param string $option    Option name.
	 * @param mixed  $old_value Old value.
	 * @param mixed  $value     New value.
	 * @return void
	 */
	public static function clear_dashboard_cache_on_option_update( $option, $old_value, $value ) {
		if ( BOS_Settings::OPTION_NAME === $option ) {
			self::clear_dashboard_cache();
		}
	}

	/**
	 * Recalculates recent order profit totals.
	 *
	 * @return void
	 */
	public function handle_recalculate_recent_profit() {
		check_admin_referer( 'bsp_recalculate_recent_profit' );

		if ( ! self::can_manage() || ! class_exists( 'BSP_Profit_Calculator' ) || ! function_exists( 'wc_get_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to recalculate profit.', 'borbila-safeorder' ) );
		}

		$orders = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'limit'   => 100,
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'objects',
				'status'  => array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-returned', 'wc-partially-paid' ),
			)
		);

		foreach ( $orders as $order ) {
			if ( $order instanceof WC_Order ) {
				BSP_Profit_Calculator::calculate_order_profit( $order );
				$order->save();
			}
		}

		self::clear_dashboard_cache();

		wp_safe_redirect( admin_url( 'admin.php?page=bos-dashboard&bos_notice=profit-recalculated' ) );
		exit;
	}

	/**
	 * Renders Fraud Control section with internal tabs.
	 *
	 * @return void
	 */
	public function render_fraud_control_page() {
		if ( ! self::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}

		$tabs = array();

		if ( self::can_manage() ) {
			$tabs['blocked-customers'] = array(
				'label' => __( 'Blocked Customers', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-fraud-control&tab=blocked-customers' ),
			);

			$tabs['phone-validation'] = array(
				'label' => __( 'Phone Validation', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-fraud-control&tab=phone-validation' ),
			);

			$tabs['order-limits'] = array(
				'label' => __( 'Order Limits', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-fraud-control&tab=order-limits' ),
			);
		}

		$tabs['courier-ratio-check'] = array(
			'label' => __( 'Courier Ratio Check', 'borbila-safeorder' ),
			'url'   => admin_url( 'admin.php?page=bos-fraud-control&tab=courier-ratio-check' ),
		);

		if ( self::can_manage() ) {
			$tabs['fraud-logs'] = array(
				'label' => __( 'Fraud Logs', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-fraud-control&tab=fraud-logs' ),
			);
		}

		$tabs['suspicious-orders'] = array(
			'label' => __( 'Suspicious Orders', 'borbila-safeorder' ),
			'url'   => admin_url( 'admin.php?page=bos-fraud-control&tab=suspicious-orders' ),
		);

		$settings = BOS_Settings::get_settings();

		?>
		<div class="wrap bos-wrap">
			<?php self::render_header( __( 'Fraud Control', 'borbila-safeorder' ), __( 'Manage block lists, order limits, courier ratio, fraud logs, and suspicious order review.', 'borbila-safeorder' ) ); ?>
			<?php if ( empty( $tabs ) ) : ?>
				<?php self::render_disabled_modules_state( __( 'Fraud modules are disabled', 'borbila-safeorder' ), __( 'Enable a fraud module from its tab header toggle to show controls here.', 'borbila-safeorder' ) ); ?>
			<?php else : ?>
				<?php
				$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : key( $tabs );
				$active = isset( $tabs[ $active ] ) ? $active : key( $tabs );
				self::render_section_tabs( $tabs, $active );
				$active_module = array(
					'blocked-customers'  => 'block_list',
					'phone-validation'   => 'phone_validation',
					'order-limits'       => 'order_limit',
					'courier-ratio-check' => 'courier_ratio_check',
					'fraud-logs'         => 'fraud_protection',
					'suspicious-orders'  => 'order_risk_tagging',
				);

				if ( isset( $active_module[ $active ] ) && ! BOS_Settings::is_module_enabled( $active_module[ $active ] ) ) {
					self::render_disabled_tab_card( $active_module[ $active ], $tabs[ $active ]['label'] );
				} elseif ( 'phone-validation' === $active ) {
					$this->render_phone_validation_tab();
				} elseif ( 'order-limits' === $active ) {
					$this->render_limits_tab( $settings );
				} elseif ( 'courier-ratio-check' === $active ) {
					$this->render_courier_ratio_tab();
				} elseif ( 'fraud-logs' === $active ) {
					$this->render_fraud_logs_tab();
				} elseif ( 'suspicious-orders' === $active ) {
					$this->render_suspicious_orders_tab();
				} else {
					$this->render_blocks_tab();
				}
				self::close_section_tabs();
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders settings page.
	 *
	 * @return void
	 */
	public function render_settings_page() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}

		$sections = BOS_Settings::sections();
		$tabs     = array();

		foreach ( $sections as $section_key => $section ) {
			$tabs[ $section_key ] = array(
				'label' => $section['label'],
				'url'   => admin_url( 'admin.php?page=bos-settings&tab=' . sanitize_key( $section_key ) ),
			);
		}

		$tabs['license'] = array(
			'label' => __( 'License & Updates', 'borbila-safeorder' ),
			'url'   => admin_url( 'admin.php?page=bos-settings&tab=license' ),
		);

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		$tab = 'global' === $tab ? 'general' : $tab;
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'general';
		$settings = BOS_Settings::get_settings();

		?>
		<div class="wrap bos-wrap">
			<?php self::render_header( __( 'Borbila SafeOrder Settings', 'borbila-safeorder' ), __( 'Configure offline modules, order controls, cleanup, and data safety.', 'borbila-safeorder' ) ); ?>

			<?php self::render_section_tabs( $tabs, $tab ); ?>
				<?php
				if ( 'license' === $tab ) {
					$this->render_license_tab();
				} else {
					$this->render_settings_section_card( $tab, $sections[ $tab ], $settings );
				}
				?>
			<?php self::close_section_tabs(); ?>
		</div>
		<?php
	}

	/**
	 * Renders dedicated order limits submenu page.
	 *
	 * @return void
	 */
	public function render_order_limits_page() {
		wp_safe_redirect( admin_url( 'admin.php?page=bos-fraud-control&tab=order-limits' ) );
		exit;
	}

	/**
	 * Renders dedicated blocked customers submenu page.
	 *
	 * @return void
	 */
	public function render_blocked_customers_page() {
		wp_safe_redirect( admin_url( 'admin.php?page=bos-fraud-control&tab=blocked-customers' ) );
		exit;
	}

	/**
	 * Renders full fraud logs page.
	 *
	 * @return void
	 */
	public function render_fraud_logs_page() {
		wp_safe_redirect( admin_url( 'admin.php?page=bos-fraud-control&tab=fraud-logs' ) );
		exit;
	}

	/**
	 * Renders full suspicious orders page.
	 *
	 * @return void
	 */
	public function render_suspicious_orders_page() {
		wp_safe_redirect( admin_url( 'admin.php?page=bos-fraud-control&tab=suspicious-orders' ) );
		exit;
	}

	/**
	 * Renders courier ratio checker tab content.
	 *
	 * @return void
	 */
	private function render_courier_ratio_tab() {
		if ( ! self::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}

		$phone       = isset( $_GET['courier_phone'] ) ? sanitize_text_field( wp_unslash( $_GET['courier_phone'] ) ) : '';
		$has_lookup  = '' !== trim( $phone );
		$result      = null;
		$error       = '';
		$nonce_value = isset( $_GET['bsp_courier_ratio_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['bsp_courier_ratio_nonce'] ) ) : '';
		$settings    = BOS_Settings::get_settings();
		$api_key     = isset( $settings['courier_api_key'] ) ? $settings['courier_api_key'] : '';

		if ( $has_lookup ) {
			if ( ! wp_verify_nonce( $nonce_value, 'bsp_courier_ratio_check' ) ) {
				$error = __( 'Security check failed. Please try again.', 'borbila-safeorder' );
			} else {
				$result = $this->get_courier_ratio_result( $phone );

				if ( is_wp_error( $result ) ) {
					$error  = $result->get_error_message();
					$result = null;
				}
			}
		}
		?>
			<section class="bos-card bsp-courier-ratio-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Courier Ratio Check', 'borbila-safeorder' ); ?></h2>
					<?php self::render_module_toggle( 'courier_ratio_check' ); ?>
				</div>
			<div class="bos-card-body">
				<form class="bsp-courier-ratio-form" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="bos-fraud-control" />
					<input type="hidden" name="tab" value="courier-ratio-check" />
					<?php wp_nonce_field( 'bsp_courier_ratio_check', 'bsp_courier_ratio_nonce' ); ?>

					<label class="bos-field">
						<span><?php esc_html_e( 'Phone number', 'borbila-safeorder' ); ?></span>
						<input type="text" name="courier_phone" value="<?php echo esc_attr( $phone ); ?>" placeholder="<?php esc_attr_e( '01XXXXXXXXX', 'borbila-safeorder' ); ?>" inputmode="numeric" />
					</label>

					<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Check Ratio', 'borbila-safeorder' ); ?></button>
				</form>

				<p class="description bsp-courier-note">
					<?php esc_html_e( 'This tab calls your configured courier API and shows courier-wise delivery data for the phone number.', 'borbila-safeorder' ); ?>
				</p>

				<?php if ( $error ) : ?>
					<div class="notice notice-error inline">
						<p><?php echo esc_html( $error ); ?></p>
					</div>
				<?php endif; ?>
			</div>
		</section>

		<?php if ( is_array( $result ) ) : ?>
			<?php $this->render_courier_ratio_result( $result ); ?>
		<?php elseif ( ! $has_lookup || $error ) : ?>
			<section class="bos-card">
				<?php $this->render_empty_state( __( 'Check courier ratio', 'borbila-safeorder' ), __( 'Enter a phone number to fetch courier-wise delivery, cancellation, and success ratio from your courier API.', 'borbila-safeorder' ) ); ?>
			</section>
		<?php endif; ?>

		<?php if ( self::can_manage() ) : ?>
			<section class="bos-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Courier Ratio API', 'borbila-safeorder' ); ?></h2>
				</div>
				<div class="bos-card-body">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-settings-form">
						<input type="hidden" name="action" value="bos_save_settings" />
						<input type="hidden" name="bos_settings_section" value="courier_ratio" />
						<?php wp_nonce_field( 'bos_save_settings' ); ?>
						<label class="bos-field">
							<span><?php esc_html_e( 'Courier API Key', 'borbila-safeorder' ); ?></span>
							<input type="password" name="courier_api_key" value="<?php echo esc_attr( $api_key ); ?>" placeholder="<?php esc_attr_e( 'Enter your Courier API key', 'borbila-safeorder' ); ?>" autocomplete="off" />
						</label>
						<p class="description bsp-courier-usage-note">
							<?php if ( $api_key ) : ?>
								<?php esc_html_e( 'Courier API key active.', 'borbila-safeorder' ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Add your Courier API key to enable courier ratio checks.', 'borbila-safeorder' ); ?>
							<?php endif; ?>
						</p>
						<div class="bos-actions">
							<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Save API Key', 'borbila-safeorder' ); ?></button>
						</div>
					</form>
				</div>
			</section>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders phone validation toggle tab.
	 *
	 * @return void
	 */
	private function render_phone_validation_tab() {
		?>
		<section class="bos-card">
			<div class="bos-card-head">
				<h2><?php esc_html_e( 'Phone Validation', 'borbila-safeorder' ); ?></h2>
				<?php self::render_module_toggle( 'phone_validation' ); ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Fetches courier ratio results from configured courier API.
	 *
	 * @param string $raw_phone Raw phone.
	 * @return array|WP_Error
	 */
	private function get_courier_ratio_result( $raw_phone ) {
		return BSP_Courier_Ratio::get_result( $raw_phone );
	}

	/**
	 * Performs one courier API request.
	 *
	 * @param string $base_url API base URL.
	 * @param string $endpoint API endpoint.
	 * @param string $api_key  API key.
	 * @param string $phone    Phone.
	 * @return array|WP_Error
	 */
	private function request_courier_api( $base_url, $endpoint, $api_key, $phone ) {
		return wp_remote_post(
			esc_url_raw( $base_url . $endpoint ),
			array(
				'timeout'     => 45,
				'redirection' => 2,
				'headers'     => array(
					'Accept'       => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type' => 'application/json',
				),
				'body'        => wp_json_encode(
					array(
						'phone' => $phone,
					)
				),
			)
		);
	}

	/**
	 * Converts transport errors to clean admin messages.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 */
	private function get_courier_api_error_message( $error ) {
		$message = $error->get_error_message();

		if ( false !== stripos( $message, 'cURL error 28' ) || false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' ) ) {
			return __( 'Courier server response time too long. Please try again after a moment.', 'borbila-safeorder' );
		}

		if ( false !== stripos( $message, 'SSL' ) ) {
			return __( 'Courier server SSL connection failed temporarily. Please try again.', 'borbila-safeorder' );
		}

		return sprintf(
			/* translators: %s: transport error message. */
			__( 'Courier API connection failed: %s', 'borbila-safeorder' ),
			$message
		);
	}

	/**
	 * Gets courier API config.
	 *
	 * @return array
	 */
	private function get_courier_api_config() {
		$config = array(
			'base_url' => 'https://api.bdcourier.com',
			'endpoint' => '/courier-check',
			'api_key'  => '',
		);

		/**
		 * Filters courier API config.
		 *
		 * Return keys: base_url, endpoint, api_key.
		 */
		$config = (array) apply_filters( 'borbila_safeorder_courier_api_config', $config );

		return array(
			'base_url' => ! empty( $config['base_url'] ) ? untrailingslashit( esc_url_raw( $config['base_url'] ) ) : '',
			'endpoint' => ! empty( $config['endpoint'] ) ? '/' . ltrim( sanitize_text_field( $config['endpoint'] ), '/' ) : '/courier-check',
			'api_key'  => ! empty( $config['api_key'] ) ? sanitize_text_field( $config['api_key'] ) : '',
		);
	}

	/**
	 * Normalizes courier API response so UI can show all courier data safely.
	 *
	 * @param string $phone   Phone.
	 * @param array  $payload API payload.
	 * @return array
	 */
	private function normalize_courier_api_payload( $phone, $payload ) {
		$container = $payload;

		foreach ( array( 'couriers', 'data', 'result', 'results' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				$container = $payload[ $key ];
				break;
			}
		}

		foreach ( array( 'couriers', 'courier_data', 'courierData' ) as $key ) {
			if ( ! empty( $container[ $key ] ) && is_array( $container[ $key ] ) ) {
				$container = $container[ $key ];
				break;
			}
		}

		$couriers = array();
		$skip     = array( 'summary', 'report', 'reports', 'phone', 'status', 'message' );

		foreach ( $container as $key => $row ) {
			if ( in_array( sanitize_key( $key ), $skip, true ) || ! is_array( $row ) ) {
				continue;
			}

			$couriers[] = $this->normalize_courier_api_courier_row( $key, $row );
		}

		$summary = $this->normalize_courier_api_summary( $payload, $container, $couriers );
		$risk    = $this->normalize_courier_api_risk( $payload, $summary );

		return array(
			'value'    => $phone,
			'summary'  => $summary,
			'risk'     => $risk,
			'couriers' => $couriers,
			'payload'  => $payload,
		);
	}

	/**
	 * Normalizes a courier row.
	 *
	 * @param string $key Courier key.
	 * @param array  $row API row.
	 * @return array
	 */
	private function normalize_courier_api_courier_row( $key, $row ) {
		$name = ! empty( $row['name'] ) ? sanitize_text_field( $row['name'] ) : ucwords( str_replace( array( '_', '-' ), ' ', sanitize_key( $key ) ) );
		$logo = ! empty( $row['logo'] ) ? esc_url_raw( $row['logo'] ) : '';
		$total = $this->first_numeric_value( $row, $this->courier_metric_keys( 'total' ) );
		$delivered = $this->first_numeric_value( $row, $this->courier_metric_keys( 'delivered' ) );
		$cancelled = $this->first_numeric_value( $row, $this->courier_metric_keys( 'cancelled' ) );
		$success_ratio = $this->first_numeric_value( $row, $this->courier_metric_keys( 'success_ratio' ) );
		$cancel_ratio = $this->first_numeric_value( $row, $this->courier_metric_keys( 'cancel_ratio' ) );

		if ( $total > 0 && 0 === (float) $delivered && $success_ratio > 0 ) {
			$delivered = round( $total * $success_ratio / 100 );
		}

		if ( $total > 0 && 0 === (float) $cancelled && $cancel_ratio > 0 ) {
			$cancelled = round( $total * $cancel_ratio / 100 );
		}

		if ( $total > 0 && 0 === (float) $success_ratio && $delivered > 0 ) {
			$success_ratio = round( $delivered / $total * 100, 2 );
		}

		if ( $total > 0 && 0 === (float) $cancel_ratio && $cancelled > 0 ) {
			$cancel_ratio = round( $cancelled / $total * 100, 2 );
		}

		return array(
			'key'           => sanitize_key( $key ),
			'name'          => $name,
			'logo'          => $logo,
			'total'         => $total,
			'delivered'     => $delivered,
			'cancelled'     => $cancelled,
			'success_ratio' => $success_ratio,
			'cancel_ratio'  => $cancel_ratio,
			'raw'           => $row,
		);
	}

	/**
	 * Normalizes response summary.
	 *
	 * @param array $payload   Full payload.
	 * @param array $container Courier container.
	 * @param array $couriers  Normalized couriers.
	 * @return array
	 */
	private function normalize_courier_api_summary( $payload, $container, $couriers ) {
		$summary_source = array();

		foreach ( array( 'summary', 'report', 'reports' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				$summary_source = $payload[ $key ];
				break;
			}
			if ( ! empty( $container[ $key ] ) && is_array( $container[ $key ] ) ) {
				$summary_source = $container[ $key ];
				break;
			}
		}

		$total     = $this->first_numeric_value( $summary_source, $this->courier_metric_keys( 'total' ) );
		$delivered = $this->first_numeric_value( $summary_source, $this->courier_metric_keys( 'delivered' ) );
		$cancelled = $this->first_numeric_value( $summary_source, $this->courier_metric_keys( 'cancelled' ) );

		if ( 0 === $total && ! empty( $couriers ) ) {
			foreach ( $couriers as $courier ) {
				$total     += (float) $courier['total'];
				$delivered += (float) $courier['delivered'];
				$cancelled += (float) $courier['cancelled'];
			}
		}

		$success_ratio = $this->first_numeric_value( $summary_source, $this->courier_metric_keys( 'success_ratio' ) );
		$cancel_ratio  = $this->first_numeric_value( $summary_source, $this->courier_metric_keys( 'cancel_ratio' ) );

		if ( $total > 0 ) {
			$success_ratio = $success_ratio > 0 ? $success_ratio : round( $delivered / $total * 100, 2 );
			$cancel_ratio  = $cancel_ratio > 0 ? $cancel_ratio : round( $cancelled / $total * 100, 2 );
		}

		return array(
			'total'         => $total,
			'delivered'     => $delivered,
			'cancelled'     => $cancelled,
			'success_ratio' => $success_ratio,
			'cancel_ratio'  => $cancel_ratio,
		);
	}

	/**
	 * Normalizes risk/report data.
	 *
	 * @param array $payload API payload.
	 * @param array $summary Summary.
	 * @return array
	 */
	private function normalize_courier_api_risk( $payload, $summary ) {
		$report = array();

		foreach ( array( 'report', 'reports' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				$report = $payload[ $key ];
				break;
			}
		}

		$risk_text = '';
		foreach ( array( 'risk', 'risk_level', 'level', 'overall_type' ) as $key ) {
			if ( ! empty( $report[ $key ] ) && ! is_array( $report[ $key ] ) ) {
				$risk_text = sanitize_text_field( $report[ $key ] );
				break;
			}
		}

		$level = 'neutral';
		$label = $risk_text ? ucwords( str_replace( array( '_', '-' ), ' ', $risk_text ) ) : __( 'No Data', 'borbila-safeorder' );

		if ( false !== stripos( $risk_text, 'high' ) || (float) $summary['cancel_ratio'] >= 50 ) {
			$level = 'high';
			$label = __( 'High Risk', 'borbila-safeorder' );
		} elseif ( false !== stripos( $risk_text, 'medium' ) || (float) $summary['cancel_ratio'] >= 25 ) {
			$level = 'medium';
			$label = __( 'Medium Risk', 'borbila-safeorder' );
		} elseif ( false !== stripos( $risk_text, 'low' ) || (float) $summary['total'] > 0 ) {
			$level = 'low';
			$label = __( 'Low Risk', 'borbila-safeorder' );
		}

		return array(
			'label'  => $label,
			'level'  => $level,
			'report' => $report,
		);
	}

	/**
	 * Gets known API key aliases for courier metrics.
	 *
	 * @param string $metric Metric name.
	 * @return array
	 */
	private function courier_metric_keys( $metric ) {
		$keys = array(
			'total'         => array(
				'total_parcel',
				'total_parcels',
				'totalParcel',
				'totalParcels',
				'total_order',
				'total_orders',
				'totalOrder',
				'totalOrders',
				'total_count',
				'totalCount',
				'parcel_count',
				'parcelCount',
				'orders',
				'parcels',
				'total',
			),
			'delivered'     => array(
				'success_parcel',
				'success_parcels',
				'successParcel',
				'successParcels',
				'successful_parcel',
				'successful_parcels',
				'successfulParcel',
				'successfulParcels',
				'total_success_parcel',
				'total_success_parcels',
				'totalSuccessParcel',
				'totalSuccessParcels',
				'total_successful_parcel',
				'total_successful_parcels',
				'totalSuccessfulParcel',
				'totalSuccessfulParcels',
				'total_delivered',
				'total_delivery',
				'totalDelivered',
				'totalDelivery',
				'delivered_parcel',
				'delivered_parcels',
				'deliveredParcel',
				'deliveredParcels',
				'delivered_count',
				'deliveredCount',
				'success_count',
				'successCount',
				'successful_count',
				'successfulCount',
				'successful',
				'delivered',
				'delivery',
				'success',
				'total_success',
				'totalSuccess',
			),
			'cancelled'     => array(
				'cancel_parcel',
				'cancel_parcels',
				'cancelParcel',
				'cancelParcels',
				'cancelled_parcel',
				'cancelled_parcels',
				'cancelledParcel',
				'cancelledParcels',
				'canceled_parcel',
				'canceled_parcels',
				'canceledParcel',
				'canceledParcels',
				'total_cancelled_parcel',
				'total_cancelled_parcels',
				'totalCancelledParcel',
				'totalCancelledParcels',
				'total_cancel_parcel',
				'total_cancel_parcels',
				'totalCancelParcel',
				'totalCancelParcels',
				'total_cancelled',
				'total_cancel',
				'totalCancelled',
				'totalCancel',
				'cancelled_count',
				'cancelledCount',
				'cancel_count',
				'cancelCount',
				'failed_parcel',
				'failed_parcels',
				'failedParcel',
				'failedParcels',
				'failed_count',
				'failedCount',
				'cancelled',
				'cancel',
				'canceled',
				'failed',
			),
			'success_ratio' => array(
				'success_ratio',
				'success_rate',
				'successRatio',
				'successRate',
				'delivery_ratio',
				'deliveryRatio',
				'delivery_rate',
				'deliveryRate',
				'delivered_ratio',
				'deliveredRatio',
				'delivered_rate',
				'deliveredRate',
			),
			'cancel_ratio'  => array(
				'cancel_ratio',
				'cancel_rate',
				'cancelRatio',
				'cancelRate',
				'cancelled_ratio',
				'cancelledRatio',
				'cancelled_rate',
				'cancelledRate',
				'failed_ratio',
				'failedRatio',
				'failed_rate',
				'failedRate',
			),
		);

		return isset( $keys[ $metric ] ) ? $keys[ $metric ] : array();
	}

	/**
	 * Gets first numeric field from an array.
	 *
	 * @param array $data Data.
	 * @param array $keys Possible keys.
	 * @return float
	 */
	private function first_numeric_value( $data, $keys ) {
		if ( ! is_array( $data ) ) {
			return 0;
		}

		$normalized_keys = array();

		foreach ( $keys as $key ) {
			$normalized_keys[ $this->normalize_courier_metric_key( $key ) ] = true;
		}

		return $this->find_numeric_metric_value( $data, $normalized_keys );
	}

	/**
	 * Finds a numeric metric value in nested API data.
	 *
	 * @param array $data            API data.
	 * @param array $normalized_keys Allowed normalized keys.
	 * @return float
	 */
	private function find_numeric_metric_value( $data, $normalized_keys ) {
		foreach ( $data as $key => $value ) {
			$normalized_key = $this->normalize_courier_metric_key( $key );

			if ( isset( $normalized_keys[ $normalized_key ] ) ) {
				if ( is_numeric( $value ) ) {
					return (float) $value;
				}

				if ( is_array( $value ) ) {
					$nested_value = $this->first_numeric_in_array( $value );

					if ( null !== $nested_value ) {
						return (float) $nested_value;
					}
				}
			}

			if ( is_array( $value ) ) {
				$nested = $this->find_numeric_metric_value( $value, $normalized_keys );

				if ( 0 !== (float) $nested ) {
					return (float) $nested;
				}
			}
		}

		return 0;
	}

	/**
	 * Gets first numeric value from any nested array.
	 *
	 * @param array $data API data.
	 * @return float|null
	 */
	private function first_numeric_in_array( $data ) {
		foreach ( $data as $value ) {
			if ( is_numeric( $value ) ) {
				return (float) $value;
			}

			if ( is_array( $value ) ) {
				$nested = $this->first_numeric_in_array( $value );

				if ( null !== $nested ) {
					return (float) $nested;
				}
			}
		}

		return null;
	}

	/**
	 * Normalizes courier API response keys for matching.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function normalize_courier_metric_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9]+/', '', (string) $key ) );
	}

	/**
	 * Renders courier API result cards and courier data.
	 *
	 * @param array $result API result.
	 * @return void
	 */
	private function render_courier_ratio_result( $result ) {
		$summary = $result['summary'];
		$total   = (float) $summary['total'];
		$success = (float) $summary['delivered'];
		$cancel  = (float) $summary['cancelled'];
		$rate    = $total > 0 ? round( $success / $total * 100, 1 ) : (float) $summary['success_ratio'];
		$rate    = max( 0, min( 100, $rate ) );
		?>
		<section class="bos-card bsp-courier-overview">
			<div class="bsp-courier-overview-grid">
				<div class="bsp-courier-score-card bsp-score-total">
					<span><?php esc_html_e( 'Total Orders', 'borbila-safeorder' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong>
					<small><?php esc_html_e( 'All time', 'borbila-safeorder' ); ?></small>
				</div>
				<div class="bsp-courier-score-card bsp-score-success">
					<span><?php esc_html_e( 'Successful', 'borbila-safeorder' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $success ) ); ?></strong>
					<small><?php esc_html_e( 'Delivered', 'borbila-safeorder' ); ?></small>
				</div>
				<div class="bsp-courier-score-card bsp-score-cancel">
					<span><?php esc_html_e( 'Cancelled', 'borbila-safeorder' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $cancel ) ); ?></strong>
					<small><?php esc_html_e( 'Failed', 'borbila-safeorder' ); ?></small>
				</div>
				<div class="bsp-courier-score-card bsp-score-rate">
					<span><?php esc_html_e( 'Success Rate', 'borbila-safeorder' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $rate, 1 ) ); ?>%</strong>
					<div class="bsp-rate-bar" aria-hidden="true">
						<i style="<?php echo esc_attr( 'width:' . $rate . '%;' ); ?>"></i>
					</div>
				</div>
			</div>
		</section>

		<div class="bsp-courier-result-grid">
			<section class="bos-card bsp-courier-table-card">
				<?php if ( empty( $result['couriers'] ) ) : ?>
					<?php $this->render_empty_state( __( 'No courier data found', 'borbila-safeorder' ), __( 'The courier API did not return any courier rows for this phone number.', 'borbila-safeorder' ) ); ?>
				<?php else : ?>
					<table class="widefat bos-table bsp-courier-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Courier', 'borbila-safeorder' ); ?></th>
								<th><?php esc_html_e( 'Total', 'borbila-safeorder' ); ?></th>
								<th><?php esc_html_e( 'Success', 'borbila-safeorder' ); ?></th>
								<th><?php esc_html_e( 'Cancel', 'borbila-safeorder' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $result['couriers'] as $courier ) : ?>
								<tr>
									<td>
										<div class="bsp-courier-name">
											<?php if ( ! empty( $courier['logo'] ) ) : ?>
												<img src="<?php echo esc_url( $courier['logo'] ); ?>" alt="<?php echo esc_attr( $courier['name'] ); ?>" loading="lazy" />
											<?php else : ?>
												<span class="bsp-courier-logo-fallback"><?php echo esc_html( strtoupper( substr( $courier['name'], 0, 1 ) ) ); ?></span>
											<?php endif; ?>
										</div>
									</td>
									<td><?php echo esc_html( number_format_i18n( $courier['total'] ) ); ?></td>
									<td class="bsp-success-text"><?php echo esc_html( number_format_i18n( $courier['delivered'] ) ); ?></td>
									<td class="bsp-cancel-text"><?php echo esc_html( number_format_i18n( $courier['cancelled'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
						<tfoot>
							<tr>
								<th><?php esc_html_e( 'Total', 'borbila-safeorder' ); ?></th>
								<th><?php echo esc_html( number_format_i18n( $total ) ); ?></th>
								<th class="bsp-success-text"><?php echo esc_html( number_format_i18n( $success ) ); ?></th>
								<th class="bsp-cancel-text"><?php echo esc_html( number_format_i18n( $cancel ) ); ?></th>
							</tr>
						</tfoot>
					</table>
				<?php endif; ?>
			</section>

			<section class="bos-card bsp-delivery-status-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Delivery Status', 'borbila-safeorder' ); ?></h2>
				</div>
				<div class="bsp-delivery-chart-wrap">
					<div class="bsp-delivery-donut-stage">
						<span class="bsp-donut-value bsp-donut-success"><?php echo esc_html( number_format_i18n( $success ) ); ?></span>
						<span class="bsp-donut-value bsp-donut-cancel"><?php echo esc_html( number_format_i18n( $cancel ) ); ?></span>
						<div class="bsp-delivery-donut" style="<?php echo esc_attr( '--bsp-success:' . $rate . '%;' ); ?>"></div>
					</div>
					<div class="bsp-delivery-legend">
						<span><i class="bsp-legend-success"></i><?php esc_html_e( 'Successful', 'borbila-safeorder' ); ?></span>
						<span><i class="bsp-legend-cancel"></i><?php esc_html_e( 'Cancelled', 'borbila-safeorder' ); ?></span>
					</div>
				</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Renders API key/value details.
	 *
	 * @param array $data API data.
	 * @return void
	 */
	private function render_courier_api_details( $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
			echo '&mdash;';
			return;
		}
		?>
		<div class="bsp-courier-detail-list">
			<?php foreach ( $data as $key => $value ) : ?>
				<?php if ( is_array( $value ) ) : ?>
					<div><span><?php echo esc_html( ucwords( str_replace( array( '_', '-' ), ' ', (string) $key ) ) ); ?></span><code><?php echo esc_html( wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); ?></code></div>
				<?php else : ?>
					<div><span><?php echo esc_html( ucwords( str_replace( array( '_', '-' ), ' ', (string) $key ) ) ); ?></span><code><?php echo esc_html( (string) $value ); ?></code></div>
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Renders fraud logs tab content.
	 *
	 * @return void
	 */
	private function render_fraud_logs_tab() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}

		$args = $this->get_fraud_log_args();
		$logs = $this->get_fraud_logs( $args );
		$total = $this->count_fraud_logs( $args );
		?>
		<?php $this->render_fraud_log_filters( $args ); ?>
			<section class="bos-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Fraud activity logs', 'borbila-safeorder' ); ?></h2>
					<?php self::render_module_toggle( 'fraud_protection' ); ?>
				</div>
			<?php $this->render_logs_table( $logs ); ?>
			<?php $this->render_simple_pagination( 'bos-fraud-control', $total, array_merge( $args, array( 'tab' => 'fraud-logs' ) ) ); ?>
		</section>
		<?php
	}

	/**
	 * Renders suspicious orders tab content.
	 *
	 * @return void
	 */
	private function render_suspicious_orders_tab() {
		if ( ! self::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}

		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$result = wc_get_orders(
			array(
				'limit'      => 20,
				'paged'      => $paged,
				'paginate'   => true,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'return'     => 'objects',
				'meta_query' => array(
					array(
						'key'     => BOS_Fraud::META_SUSPICIOUS,
						'value'   => 'yes',
						'compare' => '=',
					),
				),
			)
		);
		$orders = is_object( $result ) && isset( $result->orders ) ? $result->orders : array();
		$total  = is_object( $result ) && isset( $result->total ) ? absint( $result->total ) : count( $orders );
		?>
			<section class="bos-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Suspicious order list', 'borbila-safeorder' ); ?></h2>
					<?php self::render_module_toggle( 'order_risk_tagging' ); ?>
				</div>
			<?php $this->render_suspicious_orders_table( $orders ); ?>
			<?php $this->render_simple_pagination( 'bos-fraud-control', $total, array( 'tab' => 'suspicious-orders', 'paged' => $paged, 'per_page' => 20 ) ); ?>
		</section>
		<?php
	}

	/**
	 * Gets fraud log table request args.
	 *
	 * @return array
	 */
	private function get_fraud_log_args() {
		return array(
			'type'     => isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '',
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'date'     => isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '',
			'paged'    => isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1,
			'per_page' => 20,
		);
	}

	/**
	 * Gets fraud logs.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private function get_fraud_logs( $args ) {
		global $wpdb;

		$where = $this->build_fraud_log_where( $args );
		$limit = $wpdb->prepare( 'LIMIT %d OFFSET %d', absint( $args['per_page'] ), ( absint( $args['paged'] ) - 1 ) * absint( $args['per_page'] ) );
		$query = 'SELECT * FROM ' . BOS_Logger::table_name() . " WHERE {$where['sql']} ORDER BY created_at DESC, id DESC {$limit}";

		if ( ! empty( $where['params'] ) ) {
			$query = $wpdb->prepare( $query, $where['params'] );
		}

		return $wpdb->get_results( $query );
	}

	/**
	 * Counts fraud logs.
	 *
	 * @param array $args Args.
	 * @return int
	 */
	private function count_fraud_logs( $args ) {
		global $wpdb;

		$where = $this->build_fraud_log_where( $args );
		$query = 'SELECT COUNT(*) FROM ' . BOS_Logger::table_name() . " WHERE {$where['sql']}";

		if ( ! empty( $where['params'] ) ) {
			$query = $wpdb->prepare( $query, $where['params'] );
		}

		return (int) $wpdb->get_var( $query );
	}

	/**
	 * Builds fraud log WHERE clause.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private function build_fraud_log_where( $args ) {
		global $wpdb;

		$sql    = array( '1=1' );
		$params = array();

		if ( ! empty( $args['type'] ) ) {
			$sql[]    = 'type = %s';
			$params[] = sanitize_key( $args['type'] );
		}

		if ( ! empty( $args['date'] ) ) {
			$sql[]    = 'created_at >= %s';
			$params[] = sanitize_text_field( $args['date'] ) . ' 00:00:00';
			$sql[]    = 'created_at <= %s';
			$params[] = sanitize_text_field( $args['date'] ) . ' 23:59:59';
		}

		if ( ! empty( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$sql[] = '(phone LIKE %s OR email LIKE %s OR ip LIKE %s OR message LIKE %s OR CAST(order_id AS CHAR) LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		return array(
			'sql'    => implode( ' AND ', $sql ),
			'params' => $params,
		);
	}

	/**
	 * Renders fraud log filters.
	 *
	 * @param array $args Args.
	 * @return void
	 */
	private function render_fraud_log_filters( $args ) {
		$types = array( 'blocked_checkout', 'blocked_phone', 'blocked_email', 'blocked_ip', 'suspicious_order_mark', 'suspicious_order_clear', 'order_limit_exceeded', 'profit_recalculated' );
		?>
		<form method="get" class="bos-filters bsp-filters">
			<input type="hidden" name="page" value="bos-fraud-control" />
			<input type="hidden" name="tab" value="fraud-logs" />
			<select name="type">
				<option value=""><?php esc_html_e( 'All log types', 'borbila-safeorder' ); ?></option>
				<?php foreach ( $types as $type ) : ?>
					<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $type, $args['type'] ); ?>><?php echo esc_html( ucwords( str_replace( '_', ' ', $type ) ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<input type="date" name="date" value="<?php echo esc_attr( $args['date'] ); ?>" />
			<input type="search" name="s" value="<?php echo esc_attr( $args['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search phone, email, IP, order, message', 'borbila-safeorder' ); ?>" />
			<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Filter', 'borbila-safeorder' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Renders simple pagination.
	 *
	 * @param string $page  Page slug.
	 * @param int    $total Total rows.
	 * @param array  $args  Args.
	 * @return void
	 */
	private function render_simple_pagination( $page, $total, $args ) {
		$per_page    = isset( $args['per_page'] ) ? max( 1, absint( $args['per_page'] ) ) : 20;
		$current     = isset( $args['paged'] ) ? max( 1, absint( $args['paged'] ) ) : 1;
		$total_pages = max( 1, (int) ceil( absint( $total ) / $per_page ) );

		if ( $total_pages < 2 ) {
			return;
		}

		echo '<div class="bos-pagination">';
		for ( $i = 1; $i <= $total_pages; $i++ ) {
			$url = add_query_arg(
				array(
					'page'  => sanitize_key( $page ),
					'tab'   => isset( $args['tab'] ) ? sanitize_key( $args['tab'] ) : '',
					'paged' => $i,
					'type'  => isset( $args['type'] ) ? $args['type'] : '',
					'date'  => isset( $args['date'] ) ? $args['date'] : '',
					's'     => isset( $args['search'] ) ? $args['search'] : '',
				),
				admin_url( 'admin.php' )
			);
			printf( '<a class="%1$s" href="%2$s">%3$d</a>', esc_attr( $i === $current ? 'active' : '' ), esc_url( $url ), absint( $i ) );
		}
		echo '</div>';
	}

	/**
	 * Renders a stat card.
	 *
	 * @param string $label Label.
	 * @param int    $value Value.
	 * @param string $tone  Tone class.
	 * @return void
	 */
	private function render_stat_card( $label, $value, $tone ) {
		?>
		<div class="bos-stat bos-stat-<?php echo esc_attr( $tone ); ?>">
			<span><?php echo esc_html( $label ); ?></span>
			<strong><?php echo esc_html( number_format_i18n( absint( $value ) ) ); ?></strong>
		</div>
		<?php
	}

	/**
	 * Renders suspicious orders dashboard table.
	 *
	 * @param array $orders Orders.
	 * @return void
	 */
	private function render_suspicious_orders_table( $orders ) {
		if ( empty( $orders ) ) {
			$this->render_empty_state( __( 'No suspicious orders yet', 'borbila-safeorder' ), __( 'Orders marked as suspicious will appear here for fast review.', 'borbila-safeorder' ), '', '' );
			return;
		}

		?>
		<table class="widefat fixed striped bos-table bsp-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Order', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Customer', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Phone', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Risk Reason', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Date', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Action', 'borbila-safeorder' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $orders as $order ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( $this->get_order_edit_url( $order ) ); ?>">#<?php echo esc_html( $order->get_id() ); ?></a></td>
						<td><span class="bsp-line-clamp-2" title="<?php echo esc_attr( trim( $order->get_formatted_billing_full_name() ) ?: $order->get_billing_email() ); ?>"><?php echo esc_html( trim( $order->get_formatted_billing_full_name() ) ?: $order->get_billing_email() ); ?></span></td>
						<td><?php echo esc_html( $order->get_billing_phone() ); ?></td>
						<td><span class="bsp-line-clamp-2" title="<?php echo esc_attr( $this->fraud->get_suspicious_reason( $order ) ); ?>"><?php echo esc_html( wp_trim_words( $this->fraud->get_suspicious_reason( $order ), 16 ) ); ?></span></td>
						<td><?php echo esc_html( $order->get_date_created() ? $order->get_date_created()->date_i18n( 'M j, Y H:i' ) : '' ); ?></td>
						<td><a class="button" href="<?php echo esc_url( $this->get_order_edit_url( $order ) ); ?>"><?php esc_html_e( 'Review', 'borbila-safeorder' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders activity logs table.
	 *
	 * @param array $logs Logs.
	 * @return void
	 */
	private function render_logs_table( $logs ) {
		if ( empty( $logs ) ) {
			$this->render_empty_state( __( 'No fraud activity logged yet', 'borbila-safeorder' ), __( 'Blocked checkout attempts, suspicious marks, and order limit events will appear here.', 'borbila-safeorder' ), '', '' );
			return;
		}

		?>
		<table class="widefat fixed striped bos-table bsp-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Type', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Contact', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Message', 'borbila-safeorder' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $logs as $log ) : ?>
					<tr>
						<td><?php echo esc_html( mysql2date( 'M j, Y H:i', $log->created_at ) ); ?></td>
						<td><span class="bos-log-type bos-log-type-<?php echo esc_attr( sanitize_html_class( $log->type ) ); ?>"><?php echo esc_html( ucwords( str_replace( '_', ' ', $log->type ) ) ); ?></span></td>
						<td>
							<div class="bsp-contact-stack">
								<?php if ( ! empty( $log->phone ) ) : ?><code><?php echo esc_html( $log->phone ); ?></code><?php endif; ?>
								<?php if ( ! empty( $log->email ) ) : ?><code><?php echo esc_html( $log->email ); ?></code><?php endif; ?>
								<?php if ( ! empty( $log->ip ) ) : ?><code><?php echo esc_html( $log->ip ); ?></code><?php endif; ?>
							</div>
						</td>
						<td class="bsp-log-message"><?php echo esc_html( $log->message ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders the Phase 4 global settings panel.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_global_settings_tab( $settings ) {
		$sections = BOS_Settings::sections();
		$columns  = array( array(), array() );
		$layout   = array(
			array( 'general', 'recovery', 'analytics' ),
			array( 'fraud_control', 'payment' ),
		);

		foreach ( $layout as $column_index => $section_keys ) {
			foreach ( $section_keys as $section_key ) {
				if ( isset( $sections[ $section_key ] ) ) {
					$columns[ $column_index ][ $section_key ] = $sections[ $section_key ];
				}
			}
		}

		?>
		<div class="bos-settings-sections">
			<?php foreach ( $columns as $column ) : ?>
				<div class="bos-settings-column">
					<?php foreach ( $column as $section_key => $section ) : ?>
						<?php $this->render_settings_section_card( $section_key, $section, $settings ); ?>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Renders a global settings card.
	 *
	 * @param string $section_key Section key.
	 * @param array  $section     Section config.
	 * @param array  $settings    Settings.
	 * @return void
	 */
	private function render_settings_section_card( $section_key, $section, $settings ) {
		?>
		<section class="bos-card bos-section-card">
			<div class="bos-card-head">
				<h2><?php echo esc_html( $section['label'] ); ?></h2>
				<?php if ( ! empty( $section['keys'] ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-inline-form">
						<input type="hidden" name="action" value="bos_reset_settings_section" />
						<input type="hidden" name="bos_settings_section" value="<?php echo esc_attr( $section_key ); ?>" />
						<?php wp_nonce_field( 'bos_reset_settings_section' ); ?>
						<button type="submit" class="button button-small"><?php esc_html_e( 'Reset Section', 'borbila-safeorder' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<div class="bos-card-body">
				<?php if ( empty( $section['keys'] ) ) : ?>
					<div class="bos-tool-buttons">
						<a class="button button-primary bos-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-import-export' ) ); ?>"><?php esc_html_e( 'Open Import / Export', 'borbila-safeorder' ); ?></a>
					</div>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-settings-form">
						<input type="hidden" name="action" value="bos_save_settings" />
						<input type="hidden" name="bos_settings_section" value="<?php echo esc_attr( $section_key ); ?>" />
						<?php wp_nonce_field( 'bos_save_settings' ); ?>

						<?php foreach ( $section['keys'] as $key ) : ?>
							<?php $this->render_setting_field( $key, $settings ); ?>
						<?php endforeach; ?>

						<?php if ( ! empty( $section['link']['url'] ) && ! empty( $section['link']['label'] ) ) : ?>
							<div class="bos-tool-buttons bsp-settings-card-actions">
								<a class="button" href="<?php echo esc_url( $section['link']['url'] ); ?>"><?php echo esc_html( $section['link']['label'] ); ?></a>
							</div>
						<?php endif; ?>

						<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Save Settings', 'borbila-safeorder' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Renders license placeholder tab.
	 *
	 * @return void
	 */
	private function render_license_tab() {
		?>
		<section class="bos-card">
			<div class="bos-card-head">
				<h2><?php esc_html_e( 'License & Updates', 'borbila-safeorder' ); ?></h2>
			</div>
			<div class="bos-card-body">
				<p class="bos-empty"><?php esc_html_e( 'License system is not active in this version.', 'borbila-safeorder' ); ?></p>
			</div>
		</section>
		<?php
	}

	/**
	 * Renders order limit settings.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_limits_tab( $settings ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-settings-form">
			<input type="hidden" name="action" value="bos_save_settings" />
			<input type="hidden" name="bos_settings_section" value="order_limits" />
			<?php wp_nonce_field( 'bos_save_settings' ); ?>

			<div class="bos-grid-two">
					<section class="bos-card">
						<div class="bos-card-head">
							<h2><?php esc_html_e( 'Same Phone/IP Restriction', 'borbila-safeorder' ); ?></h2>
							<?php self::render_module_toggle( 'order_limit' ); ?>
						</div>

					<?php $this->render_switch_field( 'same_phone_restriction_enabled', __( 'Same phone order restriction', 'borbila-safeorder' ), $settings['same_phone_restriction_enabled'] ); ?>
					<?php $this->render_switch_field( 'same_ip_restriction_enabled', __( 'Same IP order restriction', 'borbila-safeorder' ), $settings['same_ip_restriction_enabled'] ); ?>
					<?php $this->render_number_field( 'same_restriction_window_hours', __( 'Time window in hours', 'borbila-safeorder' ), $settings['same_restriction_window_hours'] ); ?>
					<?php $this->render_number_field( 'same_restriction_max_orders', __( 'Max allowed orders', 'borbila-safeorder' ), $settings['same_restriction_max_orders'] ); ?>
				</section>

					<section class="bos-card">
						<div class="bos-card-head">
							<h2><?php esc_html_e( 'Global Time-Based Order Limit', 'borbila-safeorder' ); ?></h2>
						</div>

					<?php $this->render_switch_field( 'global_limit_enabled', __( 'Enable global order limit', 'borbila-safeorder' ), $settings['global_limit_enabled'] ); ?>
					<?php $this->render_number_field( 'global_phone_max_orders', __( 'Max orders per customer phone', 'borbila-safeorder' ), $settings['global_phone_max_orders'] ); ?>
					<?php $this->render_number_field( 'global_ip_max_orders', __( 'Max orders per IP', 'borbila-safeorder' ), $settings['global_ip_max_orders'] ); ?>
					<?php $this->render_number_field( 'global_limit_window_hours', __( 'Time window in hours', 'borbila-safeorder' ), $settings['global_limit_window_hours'] ); ?>
				</section>
			</div>

			<div class="bos-actions">
				<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Save Settings', 'borbila-safeorder' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Renders blocked customers tab.
	 *
	 * @return void
	 */
	private function render_blocks_tab() {
		$blocked = $this->fraud->get_blocked_customers( 200 );
		?>
		<div class="bos-grid-two bos-grid-blocks">
				<section class="bos-card">
					<div class="bos-card-head">
						<h2><?php esc_html_e( 'Add blocked customer', 'borbila-safeorder' ); ?></h2>
						<?php self::render_module_toggle( 'block_list' ); ?>
					</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-block-form">
					<input type="hidden" name="action" value="bos_add_blocked_customer" />
					<?php wp_nonce_field( 'bos_add_blocked_customer' ); ?>

					<label class="bos-field">
						<span><?php esc_html_e( 'Type', 'borbila-safeorder' ); ?></span>
						<select name="bos_type" required>
							<option value="phone"><?php esc_html_e( 'Phone number', 'borbila-safeorder' ); ?></option>
							<option value="email"><?php esc_html_e( 'Email address', 'borbila-safeorder' ); ?></option>
							<option value="ip"><?php esc_html_e( 'IP address', 'borbila-safeorder' ); ?></option>
						</select>
					</label>

					<label class="bos-field">
						<span><?php esc_html_e( 'Value', 'borbila-safeorder' ); ?></span>
						<input type="text" name="bos_value" required />
					</label>

					<label class="bos-field">
						<span><?php esc_html_e( 'Reason', 'borbila-safeorder' ); ?></span>
						<textarea name="bos_reason" rows="4"></textarea>
					</label>

					<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Add to Block List', 'borbila-safeorder' ); ?></button>
				</form>
			</section>

			<section class="bos-card bos-card-wide">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Blocked customers', 'borbila-safeorder' ); ?></h2>
				</div>
				<?php $this->render_blocked_table( $blocked ); ?>
			</section>
		</div>
		<?php
	}

	/**
	 * Renders blocked customers table.
	 *
	 * @param array $blocked Rows.
	 * @return void
	 */
	private function render_blocked_table( $blocked ) {
		if ( empty( $blocked ) ) {
			echo '<p class="bos-empty">' . esc_html__( 'No blocked customers yet.', 'borbila-safeorder' ) . '</p>';
			return;
		}

		?>
		<table class="widefat fixed striped bos-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Type', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Value', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Reason', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Created', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Action', 'borbila-safeorder' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $blocked as $row ) : ?>
					<tr>
						<td><span class="bos-pill"><?php echo esc_html( ucfirst( $row->type ) ); ?></span></td>
						<td><code><?php echo esc_html( $row->value ); ?></code></td>
						<td><?php echo esc_html( wp_trim_words( $row->reason, 12 ) ); ?></td>
						<td><?php echo esc_html( mysql2date( 'M j, Y H:i', $row->created_at ) ); ?></td>
						<td>
							<a class="button button-link-delete bos-delete-link" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bos_delete_blocked_customer&id=' . absint( $row->id ) ), 'bos_delete_blocked_customer_' . absint( $row->id ) ) ); ?>">
								<?php esc_html_e( 'Remove', 'borbila-safeorder' ); ?>
							</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders a toggle switch field.
	 *
	 * @param string $name    Field name.
	 * @param string $label   Label.
	 * @param int    $checked Checked.
	 * @return void
	 */
	private function render_switch_field( $name, $label, $checked ) {
		?>
		<label class="bos-switch-row">
			<span><?php echo esc_html( $label ); ?></span>
			<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( 1, absint( $checked ) ); ?> />
			<i aria-hidden="true"></i>
		</label>
		<?php
	}

	/**
	 * Renders a number field.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param int    $value Value.
	 * @return void
	 */
	private function render_number_field( $name, $label, $value ) {
		?>
		<label class="bos-field bos-field-inline">
			<span><?php echo esc_html( $label ); ?></span>
			<input type="number" name="<?php echo esc_attr( $name ); ?>" min="1" step="1" value="<?php echo esc_attr( absint( $value ) ); ?>" />
		</label>
		<?php
	}

	/**
	 * Renders a global settings field.
	 *
	 * @param string $key      Setting key.
	 * @param array  $settings Settings.
	 * @return void
	 */
	private function render_setting_field( $key, $settings ) {
		$value = isset( $settings[ $key ] ) ? $settings[ $key ] : '';
		$label = $this->get_setting_label( $key );

		if ( 0 === strpos( $key, 'module_' ) || in_array( $key, array( 'allow_shop_manager_access', 'delete_data_on_uninstall', 'same_phone_restriction_enabled', 'same_ip_restriction_enabled', 'global_limit_enabled', 'partial_payment_enabled', 'auto_cleanup_enabled' ), true ) ) {
			$this->render_switch_field( $key, $label, $value );
			return;
		}

		if ( 'partial_payment_mode' === $key ) {
			$this->render_select_field( $key, $label, $value, array( 'fixed' => __( 'Fixed amount', 'borbila-safeorder' ), 'percentage' => __( 'Percentage', 'borbila-safeorder' ) ) );
			return;
		}

		if ( 'partial_rule_scope' === $key ) {
			$this->render_select_field( $key, $label, $value, array( 'global' => __( 'Global', 'borbila-safeorder' ), 'products' => __( 'Per product', 'borbila-safeorder' ), 'categories' => __( 'Per category', 'borbila-safeorder' ) ) );
			return;
		}

		if ( in_array( $key, array( 'partial_product_ids', 'partial_category_ids' ), true ) ) {
			?>
			<label class="bos-field">
				<span><?php echo esc_html( $label ); ?></span>
				<input type="text" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php esc_attr_e( 'Comma separated IDs', 'borbila-safeorder' ); ?>" />
			</label>
			<?php
			return;
		}

		if ( 'courier_api_key' === $key ) {
			$placeholder = __( 'Enter your Courier API key', 'borbila-safeorder' );
			?>
			<label class="bos-field">
				<span><?php echo esc_html( $label ); ?></span>
				<input type="password" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" autocomplete="off" />
			</label>
			<?php
			?>
			<p class="description bsp-courier-usage-note">
				<?php if ( $value ) : ?>
					<?php esc_html_e( 'Courier API key active. Base URL and endpoint are configured automatically.', 'borbila-safeorder' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'Add your Courier API key before using courier ratio checks.', 'borbila-safeorder' ); ?>
				<?php endif; ?>
			</p>
			<?php
			return;
		}

		$step = in_array( $key, array( 'partial_fixed_amount', 'partial_percentage' ), true ) ? '0.01' : '1';
		$min  = in_array( $key, array( 'partial_fixed_amount' ), true ) ? '0' : '1';
		?>
		<label class="bos-field bos-field-inline">
			<span><?php echo esc_html( $label ); ?></span>
			<input type="number" name="<?php echo esc_attr( $key ); ?>" min="<?php echo esc_attr( $min ); ?>" step="<?php echo esc_attr( $step ); ?>" value="<?php echo esc_attr( $value ); ?>" />
		</label>
		<?php
	}

	/**
	 * Renders a select field.
	 *
	 * @param string $name    Name.
	 * @param string $label   Label.
	 * @param string $value   Value.
	 * @param array  $options Options.
	 * @return void
	 */
	private function render_select_field( $name, $label, $value, $options ) {
		?>
		<label class="bos-field bos-field-inline">
			<span><?php echo esc_html( $label ); ?></span>
			<select name="<?php echo esc_attr( $name ); ?>">
				<?php foreach ( $options as $option_value => $option_label ) : ?>
					<option value="<?php echo esc_attr( $option_value ); ?>" <?php selected( $option_value, $value ); ?>><?php echo esc_html( $option_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * Gets human label for settings.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private function get_setting_label( $key ) {
		$module = 0 === strpos( $key, 'module_' ) ? substr( $key, 7 ) : '';
		$modules = BOS_Settings::modules();

		if ( $module && isset( $modules[ $module ] ) ) {
			return sprintf(
				/* translators: %s: module label */
				__( 'Enable %s', 'borbila-safeorder' ),
				$modules[ $module ]
			);
		}

		$labels = array(
			'allow_shop_manager_access'       => __( 'Allow Shop Manager access to dashboard and reports', 'borbila-safeorder' ),
			'delete_data_on_uninstall'        => __( 'Delete plugin data on uninstall', 'borbila-safeorder' ),
			'same_phone_restriction_enabled' => __( 'Same phone order restriction', 'borbila-safeorder' ),
			'same_ip_restriction_enabled'    => __( 'Same IP order restriction', 'borbila-safeorder' ),
			'same_restriction_window_hours'  => __( 'Same restriction window in hours', 'borbila-safeorder' ),
			'same_restriction_max_orders'    => __( 'Same restriction max orders', 'borbila-safeorder' ),
			'global_limit_enabled'           => __( 'Enable global order limit', 'borbila-safeorder' ),
			'global_phone_max_orders'        => __( 'Max orders per customer phone', 'borbila-safeorder' ),
			'global_ip_max_orders'           => __( 'Max orders per IP', 'borbila-safeorder' ),
			'global_limit_window_hours'      => __( 'Global limit window in hours', 'borbila-safeorder' ),
			'courier_api_base_url'           => __( 'Courier API Base URL', 'borbila-safeorder' ),
			'courier_api_endpoint'           => __( 'Courier API Endpoint', 'borbila-safeorder' ),
			'courier_api_key'                => __( 'Courier API Key', 'borbila-safeorder' ),
			'cleanup_days'                   => __( 'Legacy cleanup after days', 'borbila-safeorder' ),
			'partial_payment_enabled'        => __( 'Enable checkout partial payment', 'borbila-safeorder' ),
			'partial_payment_mode'           => __( 'Advance type', 'borbila-safeorder' ),
			'partial_fixed_amount'           => __( 'Fixed advance amount', 'borbila-safeorder' ),
			'partial_percentage'             => __( 'Advance percentage', 'borbila-safeorder' ),
			'partial_rule_scope'             => __( 'Partial payment rule scope', 'borbila-safeorder' ),
			'partial_product_ids'            => __( 'Product IDs', 'borbila-safeorder' ),
			'partial_category_ids'           => __( 'Category IDs', 'borbila-safeorder' ),
			'auto_cleanup_enabled'           => __( 'Enable daily auto cleanup', 'borbila-safeorder' ),
			'cleanup_logs_days'              => __( 'Cleanup fraud logs after days', 'borbila-safeorder' ),
			'cleanup_incomplete_days'        => __( 'Cleanup incomplete orders after days', 'borbila-safeorder' ),
			'cleanup_funnel_days'            => __( 'Cleanup funnel events after days', 'borbila-safeorder' ),
		);

		return isset( $labels[ $key ] ) ? $labels[ $key ] : ucwords( str_replace( '_', ' ', $key ) );
	}

	/**
	 * Gets edit URL for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_order_edit_url( $order ) {
		if ( method_exists( $order, 'get_edit_order_url' ) ) {
			return $order->get_edit_order_url();
		}

		return admin_url( 'post.php?post=' . absint( $order->get_id() ) . '&action=edit' );
	}
}
