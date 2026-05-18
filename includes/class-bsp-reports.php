<?php
/**
 * Phase 3 admin reports.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders analytics report pages and CSV exports.
 */
class BSP_Reports {

	/**
	 * Analytics service.
	 *
	 * @var BSP_Analytics
	 */
	private $analytics;

	/**
	 * Constructor.
	 *
	 * @param BSP_Analytics $analytics Analytics service.
	 */
	public function __construct( $analytics ) {
		$this->analytics = $analytics;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_bsp_export_report', array( $this, 'handle_export' ) );
	}

	/**
	 * Registers report submenu pages.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			'bos-dashboard',
			__( 'Analytics', 'borbila-safeorder' ),
			__( 'Analytics', 'borbila-safeorder' ),
			BOS_Admin::capability(),
			'bos-analytics',
			array( $this, 'render_analytics_page' ),
			40
		);
	}

	/**
	 * Enqueues charts on report pages.
	 *
	 * @param string $hook Hook.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? $screen->id : '';

		if ( false === strpos( $id, 'bsp-' ) && false === strpos( $id, 'bos-analytics' ) ) {
			return;
		}

		$admin_css_file    = BOS_PLUGIN_PATH . 'assets/css/admin.css';
		$admin_css_version = BOS_VERSION . ( file_exists( $admin_css_file ) ? '-' . filemtime( $admin_css_file ) : '' );

		wp_enqueue_style( 'bos-admin', BOS_PLUGIN_URL . 'assets/css/admin.css', array(), $admin_css_version );
		wp_enqueue_script( 'bsp-chartjs', BOS_PLUGIN_URL . 'assets/js/chart.min.js', array(), BOS_VERSION, true );
		wp_enqueue_script( 'bsp-admin-charts', BOS_PLUGIN_URL . 'assets/js/admin-charts.js', array( 'bsp-chartjs' ), BOS_VERSION, true );
	}

	/**
	 * Renders product analytics.
	 *
	 * @return void
	 */
	public function render_analytics_page() {
		$this->guard();

		$tabs = array(
			'product-analytics' => array(
				'label' => __( 'Product Analytics', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-analytics&tab=product-analytics' ),
			),
			'profit-reports'    => array(
				'label' => __( 'Profit Reports', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-analytics&tab=profit-reports' ),
			),
			'campaign-tracking' => array(
				'label' => __( 'Campaign Tracking', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-analytics&tab=campaign-tracking' ),
			),
			'funnel-analytics'  => array(
				'label' => __( 'Funnel Analytics', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-analytics&tab=funnel-analytics' ),
			),
		);
		?>
		<div class="wrap bos-wrap">
			<?php BOS_Admin::render_header( __( 'Analytics', 'borbila-safeorder' ), __( 'Product, profit, campaign, and funnel reports for WooCommerce performance.', 'borbila-safeorder' ) ); ?>
			<?php
			$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : key( $tabs );
			$active = isset( $tabs[ $active ] ) ? $active : key( $tabs );
			BOS_Admin::render_section_tabs( $tabs, $active );
			$active_module = array(
				'product-analytics' => 'product_analytics',
				'profit-reports'    => 'profit_calculator',
				'campaign-tracking' => 'campaign_tracking',
				'funnel-analytics'  => 'funnel_tracking',
			);

			if ( isset( $active_module[ $active ] ) && ! BOS_Settings::is_module_enabled( $active_module[ $active ] ) ) {
				BOS_Admin::render_disabled_tab_card( $active_module[ $active ], $tabs[ $active ]['label'] );
			} else {
				if ( 'profit-reports' === $active ) {
					$this->render_profit_reports( true );
				} elseif ( 'campaign-tracking' === $active ) {
					$this->render_campaign_tracking( true );
				} elseif ( 'funnel-analytics' === $active ) {
					$this->render_funnel_analytics( true );
				} else {
					$this->render_product_analytics( true );
				}
			}
			BOS_Admin::close_section_tabs();
			?>
		</div>
		<?php
	}

	/**
	 * Renders product analytics.
	 *
	 * @param bool $embedded Whether content is rendered inside a section tab.
	 * @return void
	 */
	public function render_product_analytics( $embedded = false ) {
		$this->guard();
		$args = $this->get_args();
		$data = $this->analytics->get_product_analytics( $args );

		if ( ! $embedded ) {
			$this->render_header( __( 'Product Analytics', 'borbila-safeorder' ), __( 'Views, carts, orders, revenue, profit, return rate, conversion rate, and risk by product.', 'borbila-safeorder' ) );
		}
		$this->render_filters( $embedded ? 'bos-analytics' : 'bsp-product-analytics', $args, true, false, true, false, $embedded ? 'product-analytics' : '' );
		$this->render_chart( 'productAnalyticsChart', array_slice( $data['rows'], 0, 10 ), 'product' );
		?>
			<section class="bos-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Product analytics', 'borbila-safeorder' ); ?></h2>
					<?php BOS_Admin::render_module_toggle( 'product_analytics' ); ?>
					<?php $this->render_export_link( 'product', $args ); ?>
				</div>
			<table class="widefat fixed striped bos-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Product', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Views', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Add to cart', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Orders', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Delivered', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Cancelled', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Returned', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Return %', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Conversion %', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Revenue', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Net Profit', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Risk', 'borbila-safeorder' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $data['rows'] ) ) : ?>
						<tr><td colspan="12"><div class="bsp-empty-state"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><strong><?php esc_html_e( 'No product analytics found', 'borbila-safeorder' ); ?></strong><p><?php esc_html_e( 'Product views, carts, orders, and return data will appear after shoppers interact with products.', 'borbila-safeorder' ); ?></p></div></td></tr>
					<?php else : ?>
						<?php foreach ( $data['rows'] as $row ) : ?>
							<tr>
								<td><span class="bsp-line-clamp-2" title="<?php echo esc_attr( $row['product_name'] ); ?>"><?php echo esc_html( $row['product_name'] ); ?></span></td>
								<td><?php echo esc_html( number_format_i18n( $row['views'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $row['add_to_cart'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $row['delivered'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $row['cancelled'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $row['returned'] ) ); ?></td>
								<td><?php echo esc_html( $row['return_rate'] ); ?>%</td>
								<td><?php echo esc_html( $row['conversion'] ); ?>%</td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['revenue'] ) ) ); ?></td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['net_profit'] ) ) ); ?></td>
								<td><?php $this->render_risk_badge( $row['risk_label'], $row['risk_level'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			<?php $this->render_pagination( $embedded ? 'bos-analytics' : 'bsp-product-analytics', $data['total'], $args, $embedded ? 'product-analytics' : '' ); ?>
		</section>
		<?php if ( ! $embedded ) : ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders profit reports.
	 *
	 * @return void
	 */
	public function render_profit_reports( $embedded = false ) {
		$this->guard();
		$args    = $this->get_args();
		$summary = $this->analytics->get_profit_summary( $args );
		$data    = $this->analytics->get_profit_orders( $args );

		if ( ! $embedded ) {
			$this->render_header( __( 'Profit Reports', 'borbila-safeorder' ), __( 'Order-level revenue, costs, and net profit.', 'borbila-safeorder' ) );
		}
		$this->render_filters( $embedded ? 'bos-analytics' : 'bsp-profit-reports', $args, false, false, false, false, $embedded ? 'profit-reports' : '' );
		?>
		<div class="bos-stats-grid">
			<?php $this->render_stat( __( 'Revenue', 'borbila-safeorder' ), wc_price( $summary['revenue'] ), 'success' ); ?>
			<?php $this->render_stat( __( 'Product Cost', 'borbila-safeorder' ), wc_price( $summary['product_cost'] ), 'neutral' ); ?>
			<?php $this->render_stat( __( 'Courier Charge', 'borbila-safeorder' ), wc_price( $summary['courier_charge'] ), 'warning' ); ?>
			<?php $this->render_stat( __( 'Net Profit', 'borbila-safeorder' ), wc_price( $summary['net_profit'] ), 'success' ); ?>
		</div>
			<section class="bos-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Order profit rows', 'borbila-safeorder' ); ?></h2>
					<?php BOS_Admin::render_module_toggle( 'profit_calculator' ); ?>
					<?php $this->render_export_link( 'profit', $args ); ?>
				</div>
			<table class="widefat fixed striped bos-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Order', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Date', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Revenue', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Product Cost', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Packaging', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Courier', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Return Loss', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Transaction', 'borbila-safeorder' ); ?></th>
						<th><?php esc_html_e( 'Net Profit', 'borbila-safeorder' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $data['rows'] ) ) : ?>
						<tr><td colspan="9"><div class="bsp-empty-state"><span class="dashicons dashicons-money-alt" aria-hidden="true"></span><strong><?php esc_html_e( 'No profit data yet', 'borbila-safeorder' ); ?></strong><p><?php esc_html_e( 'Order profit rows will appear after WooCommerce orders are created or recalculated.', 'borbila-safeorder' ); ?></p></div></td></tr>
					<?php else : ?>
						<?php foreach ( $data['rows'] as $row ) : ?>
							<tr>
								<td>#<?php echo esc_html( $row['order_id'] ); ?></td>
								<td><?php echo esc_html( $row['date'] ); ?></td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['revenue'] ) ) ); ?></td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['product_cost'] ) ) ); ?></td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['packaging_cost'] ) ) ); ?></td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['courier_charge'] ) ) ); ?></td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['return_loss'] ) ) ); ?></td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['transaction_cost'] ) ) ); ?></td>
								<td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['net_profit'] ) ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			<?php $this->render_pagination( $embedded ? 'bos-analytics' : 'bsp-profit-reports', $data['total'], $args, $embedded ? 'profit-reports' : '' ); ?>
		</section>
		<?php if ( ! $embedded ) : ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders campaign tracking page.
	 *
	 * @return void
	 */
	public function render_campaign_tracking( $embedded = false ) {
		$this->guard();
		$args = $this->get_args();
		$data = $this->analytics->get_campaign_tracking( $args );

		if ( ! $embedded ) {
			$this->render_header( __( 'Campaign Tracking', 'borbila-safeorder' ), __( 'Offline source, campaign, revenue, conversion, and profit reporting.', 'borbila-safeorder' ) );
		}
		$this->render_filters( $embedded ? 'bos-analytics' : 'bsp-campaign-tracking', $args, false, true, false, false, $embedded ? 'campaign-tracking' : '' );
		$this->render_chart( 'campaignChart', $data['sources'], 'campaign' );
		?>
			<section class="bos-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Orders by source', 'borbila-safeorder' ); ?></h2>
					<?php BOS_Admin::render_module_toggle( 'campaign_tracking' ); ?>
					<?php $this->render_export_link( 'campaign', $args ); ?>
				</div>
			<table class="widefat fixed striped bos-table">
				<thead><tr><th><?php esc_html_e( 'Source', 'borbila-safeorder' ); ?></th><th><?php esc_html_e( 'Orders', 'borbila-safeorder' ); ?></th><th><?php esc_html_e( 'Revenue', 'borbila-safeorder' ); ?></th><th><?php esc_html_e( 'Net Profit', 'borbila-safeorder' ); ?></th><th><?php esc_html_e( 'Conversion', 'borbila-safeorder' ); ?></th></tr></thead>
				<tbody>
					<?php if ( empty( $data['sources'] ) ) : ?>
						<tr><td colspan="5"><div class="bsp-empty-state"><span class="dashicons dashicons-megaphone" aria-hidden="true"></span><strong><?php esc_html_e( 'No campaign data yet', 'borbila-safeorder' ); ?></strong><p><?php esc_html_e( 'Add UTM links to your ads and campaign orders will appear here.', 'borbila-safeorder' ); ?></p></div></td></tr>
					<?php else : ?>
						<?php foreach ( $data['sources'] as $row ) : ?>
							<tr><td><?php echo esc_html( $row['source'] ); ?></td><td><?php echo esc_html( $row['orders'] ); ?></td><td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['revenue'] ) ) ); ?></td><td><?php echo esc_html( wp_strip_all_tags( wc_price( $row['net_profit'] ) ) ); ?></td><td><?php echo esc_html( $row['conversion'] ); ?>%</td></tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</section>
		<div class="bos-grid-two">
			<section class="bos-card"><div class="bos-card-head"><h2><?php esc_html_e( 'Top campaigns', 'borbila-safeorder' ); ?></h2></div><?php $this->render_campaign_table( $data['campaigns'] ); ?></section>
			<section class="bos-card"><div class="bos-card-head"><h2><?php esc_html_e( 'Recent campaign orders', 'borbila-safeorder' ); ?></h2></div><?php $this->render_recent_campaign_orders( $data['recent'] ); ?></section>
		</div>
		<?php if ( ! $embedded ) : ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders funnel analytics page.
	 *
	 * @return void
	 */
	public function render_funnel_analytics( $embedded = false ) {
		$this->guard();
		$args = $this->get_args();
		$data = $this->analytics->get_funnel_summary( $args );

		if ( ! $embedded ) {
			$this->render_header( __( 'Funnel Analytics', 'borbila-safeorder' ), __( 'View to delivery conversion and drop-off analytics.', 'borbila-safeorder' ) );
		}
		$this->render_filters( $embedded ? 'bos-analytics' : 'bsp-funnel-analytics', $args, false, true, false, true, $embedded ? 'funnel-analytics' : '' );
		$this->render_chart( 'funnelChart', $data['rows'], 'funnel' );
		?>
			<section class="bos-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Conversion funnel', 'borbila-safeorder' ); ?></h2>
					<?php BOS_Admin::render_module_toggle( 'funnel_tracking' ); ?>
					<?php $this->render_export_link( 'funnel', $args ); ?>
				</div>
			<table class="widefat fixed striped bos-table">
				<thead><tr><th><?php esc_html_e( 'Step', 'borbila-safeorder' ); ?></th><th><?php esc_html_e( 'Count', 'borbila-safeorder' ); ?></th><th><?php esc_html_e( 'Drop-off %', 'borbila-safeorder' ); ?></th><th><?php esc_html_e( 'Conversion %', 'borbila-safeorder' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $data['rows'] as $row ) : ?>
						<tr><td><?php echo esc_html( $row['label'] ); ?></td><td><?php echo esc_html( number_format_i18n( $row['count'] ) ); ?></td><td><?php echo esc_html( $row['dropoff'] ); ?>%</td><td><?php echo esc_html( $row['conversion'] ); ?>%</td></tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</section>
		<?php if ( ! $embedded ) : ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Handles CSV exports.
	 *
	 * @return void
	 */
	public function handle_export() {
		if ( ! BOS_Admin::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to export reports.', 'borbila-safeorder' ) );
		}

		check_admin_referer( 'bsp_export_report' );

		$type = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : '';
		$args = $this->get_args();
		$filename = 'borbila-' . $type . '-' . current_time( 'Ymd-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		$out = fopen( 'php://output', 'w' );

		if ( 'product' === $type ) {
			fputcsv( $out, array( 'Product', 'Views', 'Add to Cart', 'Orders', 'Delivered', 'Cancelled', 'Returned', 'Return Rate', 'Conversion Rate', 'Revenue', 'Net Profit', 'Risk' ) );
			foreach ( $this->analytics->get_product_analytics( array_merge( $args, array( 'per_page' => 200 ) ) )['rows'] as $row ) {
				fputcsv( $out, array( $row['product_name'], $row['views'], $row['add_to_cart'], $row['orders'], $row['delivered'], $row['cancelled'], $row['returned'], $row['return_rate'], $row['conversion'], $row['revenue'], $row['net_profit'], $row['risk_label'] ) );
			}
		} elseif ( 'campaign' === $type ) {
			fputcsv( $out, array( 'Source', 'Orders', 'Revenue', 'Net Profit', 'Conversion' ) );
			foreach ( $this->analytics->get_campaign_tracking( $args )['sources'] as $row ) {
				fputcsv( $out, array( $row['source'], $row['orders'], $row['revenue'], $row['net_profit'], $row['conversion'] ) );
			}
		} elseif ( 'profit' === $type ) {
			fputcsv( $out, array( 'Order', 'Date', 'Revenue', 'Product Cost', 'Packaging', 'Courier', 'Return Loss', 'Transaction', 'Net Profit' ) );
			foreach ( $this->analytics->get_profit_orders( array_merge( $args, array( 'per_page' => 200 ) ) )['rows'] as $row ) {
				fputcsv( $out, array( $row['order_id'], $row['date'], $row['revenue'], $row['product_cost'], $row['packaging_cost'], $row['courier_charge'], $row['return_loss'], $row['transaction_cost'], $row['net_profit'] ) );
			}
		} elseif ( 'funnel' === $type ) {
			fputcsv( $out, array( 'Step', 'Count', 'Drop-off', 'Conversion' ) );
			foreach ( $this->analytics->get_funnel_summary( $args )['rows'] as $row ) {
				fputcsv( $out, array( $row['label'], $row['count'], $row['dropoff'], $row['conversion'] ) );
			}
		}

		fclose( $out );
		exit;
	}

	/**
	 * Renders report header.
	 *
	 * @param string $title Title.
	 * @param string $text  Text.
	 * @return void
	 */
	private function render_header( $title, $text ) {
		?>
		<div class="wrap bos-wrap">
			<?php BOS_Admin::render_header( $title, $text ); ?>
		<?php
	}

	/**
	 * Renders filters.
	 *
	 * @param string $page       Page slug.
	 * @param array  $args       Args.
	 * @param bool   $search     Search enabled.
	 * @param bool   $source     Source/campaign enabled.
	 * @param bool   $product    Product search enabled.
	 * @param bool   $product_id Product ID enabled.
	 * @return void
	 */
	private function render_filters( $page, $args, $search = false, $source = false, $product = false, $product_id = false, $tab = '' ) {
		?>
		<form method="get" class="bos-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( $page ); ?>" />
			<?php if ( $tab ) : ?>
				<input type="hidden" name="tab" value="<?php echo esc_attr( sanitize_key( $tab ) ); ?>" />
			<?php endif; ?>
			<input type="date" name="date_from" value="<?php echo esc_attr( $args['date_from'] ); ?>" />
			<input type="date" name="date_to" value="<?php echo esc_attr( $args['date_to'] ); ?>" />
			<?php if ( $search || $product ) : ?>
				<input type="search" name="s" value="<?php echo esc_attr( $args['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search product', 'borbila-safeorder' ); ?>" />
			<?php endif; ?>
			<?php if ( $source ) : ?>
				<input type="text" name="source" value="<?php echo esc_attr( $args['source'] ); ?>" placeholder="<?php esc_attr_e( 'Source', 'borbila-safeorder' ); ?>" />
				<input type="text" name="campaign" value="<?php echo esc_attr( $args['campaign'] ); ?>" placeholder="<?php esc_attr_e( 'Campaign', 'borbila-safeorder' ); ?>" />
			<?php endif; ?>
			<?php if ( $product_id ) : ?>
				<input type="number" min="1" name="product_id" value="<?php echo esc_attr( $args['product_id'] ); ?>" placeholder="<?php esc_attr_e( 'Product ID', 'borbila-safeorder' ); ?>" />
			<?php endif; ?>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'borbila-safeorder' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Renders a canvas chart.
	 *
	 * @param string $id   Canvas ID.
	 * @param array  $data Data.
	 * @param string $type Type.
	 * @return void
	 */
	private function render_chart( $id, $data, $type ) {
		wp_add_inline_script( 'bsp-admin-charts', 'window.BSPCharts = window.BSPCharts || {}; window.BSPCharts["' . esc_js( $id ) . '"] = ' . wp_json_encode( array( 'type' => $type, 'data' => $data ) ) . ';', 'before' );
		echo '<section class="bos-card bsp-chart-card"><canvas id="' . esc_attr( $id ) . '" height="110"></canvas></section>';
	}

	/**
	 * Renders stat card.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $tone  Tone.
	 * @return void
	 */
	private function render_stat( $label, $value, $tone ) {
		echo '<div class="bos-stat bos-stat-' . esc_attr( $tone ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( wp_strip_all_tags( $value ) ) . '</strong></div>';
	}

	/**
	 * Renders risk badge.
	 *
	 * @param string $label Label.
	 * @param string $level Level.
	 * @return void
	 */
	private function render_risk_badge( $label, $level ) {
		printf( '<span class="bsp-risk-badge bsp-risk-%1$s">%2$s</span>', esc_attr( $level ), esc_html( $label ) );
	}

	/**
	 * Renders export link.
	 *
	 * @param string $report Report.
	 * @param array  $args   Args.
	 * @return void
	 */
	private function render_export_link( $report, $args ) {
		$url = add_query_arg(
			array(
				'action'     => 'bsp_export_report',
				'report'     => sanitize_key( $report ),
				'date_from'  => $args['date_from'],
				'date_to'    => $args['date_to'],
				's'          => $args['search'],
				'source'     => $args['source'],
				'campaign'   => $args['campaign'],
				'product_id' => $args['product_id'],
			),
			admin_url( 'admin-post.php' )
		);

		echo '<a class="button" href="' . esc_url( wp_nonce_url( $url, 'bsp_export_report' ) ) . '">' . esc_html__( 'Export CSV', 'borbila-safeorder' ) . '</a>';
	}

	/**
	 * Renders campaign table.
	 *
	 * @param array $rows Rows.
	 * @return void
	 */
	private function render_campaign_table( $rows ) {
		echo '<table class="widefat fixed striped bos-table"><thead><tr><th>' . esc_html__( 'Campaign', 'borbila-safeorder' ) . '</th><th>' . esc_html__( 'Orders', 'borbila-safeorder' ) . '</th><th>' . esc_html__( 'Revenue', 'borbila-safeorder' ) . '</th><th>' . esc_html__( 'Profit', 'borbila-safeorder' ) . '</th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="4"><div class="bsp-empty-state"><span class="dashicons dashicons-megaphone" aria-hidden="true"></span><strong>' . esc_html__( 'No campaigns yet', 'borbila-safeorder' ) . '</strong><p>' . esc_html__( 'Campaign names from UTM links will appear here.', 'borbila-safeorder' ) . '</p></div></td></tr>';
		} else {
			foreach ( $rows as $row ) {
				echo '<tr><td><span class="bsp-line-clamp-2" title="' . esc_attr( $row['campaign'] ) . '">' . esc_html( $row['campaign'] ) . '</span></td><td>' . esc_html( $row['orders'] ) . '</td><td>' . esc_html( wp_strip_all_tags( wc_price( $row['revenue'] ) ) ) . '</td><td>' . esc_html( wp_strip_all_tags( wc_price( $row['net_profit'] ) ) ) . '</td></tr>';
			}
		}
		echo '</tbody></table>';
	}

	/**
	 * Renders recent campaign order table.
	 *
	 * @param array $rows Rows.
	 * @return void
	 */
	private function render_recent_campaign_orders( $rows ) {
		echo '<table class="widefat fixed striped bos-table"><thead><tr><th>' . esc_html__( 'Order', 'borbila-safeorder' ) . '</th><th>' . esc_html__( 'Source', 'borbila-safeorder' ) . '</th><th>' . esc_html__( 'Campaign', 'borbila-safeorder' ) . '</th><th>' . esc_html__( 'Profit', 'borbila-safeorder' ) . '</th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="4"><div class="bsp-empty-state"><span class="dashicons dashicons-list-view" aria-hidden="true"></span><strong>' . esc_html__( 'No campaign orders yet', 'borbila-safeorder' ) . '</strong><p>' . esc_html__( 'Recent orders with saved campaign sources will appear here.', 'borbila-safeorder' ) . '</p></div></td></tr>';
		} else {
			foreach ( $rows as $row ) {
				echo '<tr><td>#' . esc_html( $row['order_id'] ) . '</td><td>' . esc_html( $row['source'] ) . '</td><td><span class="bsp-line-clamp-2" title="' . esc_attr( $row['campaign'] ) . '">' . esc_html( $row['campaign'] ) . '</span></td><td>' . esc_html( wp_strip_all_tags( wc_price( $row['net_profit'] ) ) ) . '</td></tr>';
			}
		}
		echo '</tbody></table>';
	}

	/**
	 * Renders pagination.
	 *
	 * @param string $page  Page.
	 * @param int    $total Total.
	 * @param array  $args  Args.
	 * @return void
	 */
	private function render_pagination( $page, $total, $args, $tab = '' ) {
		$total_pages = max( 1, (int) ceil( $total / $args['per_page'] ) );

		if ( $total_pages < 2 ) {
			return;
		}

		echo '<div class="bos-pagination">';
		for ( $i = 1; $i <= $total_pages; $i++ ) {
			$query_args = array_merge( $args, array( 'page' => $page, 'paged' => $i, 's' => $args['search'] ) );
			if ( $tab ) {
				$query_args['tab'] = sanitize_key( $tab );
			}
			$url = add_query_arg( $query_args, admin_url( 'admin.php' ) );
			echo '<a class="' . esc_attr( $i === absint( $args['paged'] ) ? 'active' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $i ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Gets request args.
	 *
	 * @return array
	 */
	private function get_args() {
		return $this->analytics->normalize_args(
			array(
				'date_from'  => isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '',
				'date_to'    => isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : '',
				'search'     => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
				'source'     => isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : '',
				'campaign'   => isset( $_GET['campaign'] ) ? sanitize_text_field( wp_unslash( $_GET['campaign'] ) ) : '',
				'product_id' => isset( $_GET['product_id'] ) ? absint( wp_unslash( $_GET['product_id'] ) ) : 0,
				'paged'      => isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1,
				'per_page'   => 20,
			)
		);
	}

	/**
	 * Guards report access.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! BOS_Admin::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}
	}
}
