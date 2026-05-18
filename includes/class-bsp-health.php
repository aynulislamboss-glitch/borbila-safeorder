<?php
/**
 * System health checks.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders health page and table repair action.
 */
class BSP_Health {

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 40 );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_post_bsp_repair_tables', array( $this, 'handle_repair_tables' ) );
	}

	/**
	 * Renders health notices.
	 *
	 * @return void
	 */
	public function render_notice() {
		if ( empty( $_GET['bsp_health_notice'] ) || 'repaired' !== sanitize_key( wp_unslash( $_GET['bsp_health_notice'] ) ) ) {
			return;
		}

		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Database tables checked and repaired.', 'borbila-safeorder' ) . '</p></div>';
	}

	/**
	 * Registers health submenu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			'bos-dashboard',
			__( 'System Health', 'borbila-safeorder' ),
			__( 'System Health', 'borbila-safeorder' ),
			BOS_Admin::capability(),
			'bos-system-health',
			array( $this, 'render_page' ),
			100
		);
	}

	/**
	 * Renders page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! BOS_Admin::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}

		$tables = $this->get_table_status();
		?>
		<div class="wrap bos-wrap">
			<?php BOS_Admin::render_header( __( 'Borbila SafeOrder System Health', 'borbila-safeorder' ), __( 'Check environment, tables, cron, and WooCommerce hook availability.', 'borbila-safeorder' ) ); ?>

			<div class="bos-grid-two">
				<section class="bos-card">
					<div class="bos-card-head"><h2><?php esc_html_e( 'Environment', 'borbila-safeorder' ); ?></h2></div>
					<div class="bos-card-body">
						<?php $this->render_fact( __( 'WordPress version', 'borbila-safeorder' ), get_bloginfo( 'version' ) ); ?>
						<?php $this->render_fact( __( 'WooCommerce version', 'borbila-safeorder' ), defined( 'WC_VERSION' ) ? WC_VERSION : __( 'Not active', 'borbila-safeorder' ) ); ?>
						<?php $this->render_fact( __( 'PHP version', 'borbila-safeorder' ), PHP_VERSION ); ?>
						<?php $this->render_fact( __( 'Plugin version', 'borbila-safeorder' ), BOS_VERSION ); ?>
					</div>
				</section>

				<section class="bos-card">
					<div class="bos-card-head"><h2><?php esc_html_e( 'Cron & Hooks', 'borbila-safeorder' ); ?></h2></div>
					<div class="bos-card-body">
						<?php $this->render_fact( __( 'Daily cleanup cron', 'borbila-safeorder' ), wp_next_scheduled( 'bsp_daily_cleanup' ) ? __( 'Scheduled', 'borbila-safeorder' ) : __( 'Missing', 'borbila-safeorder' ) ); ?>
						<?php $this->render_fact( __( 'Checkout validation hook', 'borbila-safeorder' ), has_action( 'woocommerce_after_checkout_validation' ) ? __( 'Registered', 'borbila-safeorder' ) : __( 'Not registered', 'borbila-safeorder' ) ); ?>
						<?php $this->render_fact( __( 'Order status hook', 'borbila-safeorder' ), has_action( 'woocommerce_order_status_changed' ) ? __( 'Registered', 'borbila-safeorder' ) : __( 'Not registered', 'borbila-safeorder' ) ); ?>
					</div>
				</section>
			</div>

			<section class="bos-card">
				<div class="bos-card-head">
					<h2><?php esc_html_e( 'Database Tables', 'borbila-safeorder' ); ?></h2>
					<?php if ( BOS_Admin::can_manage() ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-inline-form">
							<input type="hidden" name="action" value="bsp_repair_tables" />
							<?php wp_nonce_field( 'bsp_repair_tables' ); ?>
							<button type="submit" class="button"><?php esc_html_e( 'Repair Tables', 'borbila-safeorder' ); ?></button>
						</form>
					<?php endif; ?>
				</div>
				<table class="widefat fixed striped bos-table">
					<thead><tr><th><?php esc_html_e( 'Table', 'borbila-safeorder' ); ?></th><th><?php esc_html_e( 'Status', 'borbila-safeorder' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $tables as $table => $exists ) : ?>
							<tr>
								<td><code><?php echo esc_html( $table ); ?></code></td>
								<td><?php echo $exists ? '<span class="bsp-risk-badge bsp-risk-low">' . esc_html__( 'OK', 'borbila-safeorder' ) . '</span>' : '<span class="bsp-risk-badge bsp-risk-high">' . esc_html__( 'Missing', 'borbila-safeorder' ) . '</span>'; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</section>
		</div>
		<?php
	}

	/**
	 * Repairs plugin tables.
	 *
	 * @return void
	 */
	public function handle_repair_tables() {
		check_admin_referer( 'bsp_repair_tables' );

		if ( ! BOS_Admin::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to repair tables.', 'borbila-safeorder' ) );
		}

		BOS_Activator::create_tables();
		wp_safe_redirect( admin_url( 'admin.php?page=bos-system-health&bsp_health_notice=repaired' ) );
		exit;
	}

	/**
	 * Gets required table statuses.
	 *
	 * @return array
	 */
	private function get_table_status() {
		global $wpdb;

		$tables = array(
			BOS_Fraud::blocked_table_name(),
			BOS_Logger::table_name(),
			BOS_Incomplete_Orders::table_name(),
			BSP_Analytics::funnel_table_name(),
		);
		$status = array();

		foreach ( $tables as $table ) {
			$status[ $table ] = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		}

		return $status;
	}

	/**
	 * Renders a fact row.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @return void
	 */
	private function render_fact( $label, $value ) {
		printf( '<p class="bsp-health-row"><span>%1$s</span><strong>%2$s</strong></p>', esc_html( $label ), esc_html( $value ) );
	}
}
