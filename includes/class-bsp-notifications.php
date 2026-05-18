<?php
/**
 * Dashboard notification center.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds dismissible dashboard notifications.
 */
class BSP_Notifications {

	/**
	 * Logger.
	 *
	 * @var BOS_Logger
	 */
	private $logger;

	/**
	 * Analytics.
	 *
	 * @var BSP_Analytics
	 */
	private $analytics;

	/**
	 * Constructor.
	 *
	 * @param BOS_Logger    $logger    Logger.
	 * @param BSP_Analytics $analytics Analytics.
	 */
	public function __construct( $logger, $analytics ) {
		$this->logger    = $logger;
		$this->analytics = $analytics;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'bsp_dashboard_notifications', array( $this, 'render' ) );
		add_action( 'admin_post_bsp_dismiss_notification', array( $this, 'dismiss' ) );
	}

	/**
	 * Renders notification cards.
	 *
	 * @return void
	 */
	public function render() {
		$notifications = $this->get_notifications();

		if ( empty( $notifications ) ) {
			return;
		}

		?>
		<section class="bos-notification-center">
			<?php foreach ( $notifications as $notification ) : ?>
				<div class="bos-notification bos-notification-<?php echo esc_attr( $notification['tone'] ); ?>">
					<span class="dashicons <?php echo esc_attr( $notification['icon'] ); ?>" aria-hidden="true"></span>
					<div class="bsp-notification-copy">
						<strong><?php echo esc_html( $notification['title'] ); ?></strong>
						<p><?php echo esc_html( $notification['message'] ); ?></p>
						<?php if ( ! empty( $notification['action_url'] ) && ! empty( $notification['action_label'] ) ) : ?>
							<a class="button button-small" href="<?php echo esc_url( $notification['action_url'] ); ?>"><?php echo esc_html( $notification['action_label'] ); ?></a>
						<?php endif; ?>
					</div>
					<a class="bsp-dismiss-notice" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bsp_dismiss_notification&id=' . rawurlencode( $notification['id'] ) ), 'bsp_dismiss_notification_' . $notification['id'] ) ); ?>" aria-label="<?php esc_attr_e( 'Dismiss notification', 'borbila-safeorder' ); ?>">
						<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
					</a>
				</div>
			<?php endforeach; ?>
		</section>
		<?php
	}

	/**
	 * Dismisses a notification.
	 *
	 * @return void
	 */
	public function dismiss() {
		$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		check_admin_referer( 'bsp_dismiss_notification_' . $id );

		if ( ! BOS_Admin::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to dismiss notifications.', 'borbila-safeorder' ) );
		}

		$dismissed   = (array) get_user_meta( get_current_user_id(), 'bsp_dismissed_notifications', true );
		$dismissed[] = $id;
		update_user_meta( get_current_user_id(), 'bsp_dismissed_notifications', array_values( array_unique( array_filter( $dismissed ) ) ) );

		wp_safe_redirect( admin_url( 'admin.php?page=bos-dashboard' ) );
		exit;
	}

	/**
	 * Gets active notifications.
	 *
	 * @return array
	 */
	private function get_notifications() {
		global $wpdb;

		$items = array();

		if ( ! class_exists( 'WooCommerce' ) ) {
			$items[] = $this->item( 'woocommerce_missing', __( 'WooCommerce not active', 'borbila-safeorder' ), __( 'WooCommerce is required for checkout, order, cart, and product controls.', 'borbila-safeorder' ), 'danger', 'dashicons-warning', __( 'System Health', 'borbila-safeorder' ), admin_url( 'admin.php?page=bos-system-health' ) );
		}

		if ( ! wp_next_scheduled( 'bsp_daily_cleanup' ) ) {
			$items[] = $this->item( 'cron_missing', __( 'Cron not running', 'borbila-safeorder' ), __( 'Daily cleanup is not scheduled. Repair tables or reactivate the plugin to reschedule cron.', 'borbila-safeorder' ), 'warning', 'dashicons-clock', __( 'Open Health Check', 'borbila-safeorder' ), admin_url( 'admin.php?page=bos-system-health' ) );
		}

		$today = current_time( 'Y-m-d' ) . ' 00:00:00';
		$fraud_attempts = $this->logger->count_by_types( array( 'blocked_checkout', 'order_limit_exceeded' ), $today );
		if ( $fraud_attempts >= 10 ) {
			$items[] = $this->item( 'high_fraud_attempt', __( 'High fraud attempt detected', 'borbila-safeorder' ), sprintf( __( '%d blocked attempts were logged today.', 'borbila-safeorder' ), $fraud_attempts ), 'danger', 'dashicons-shield-alt', __( 'Review Fraud Logs', 'borbila-safeorder' ), admin_url( 'admin.php?page=bos-fraud-control&tab=fraud-logs' ) );
		}

		if ( BOS_Settings::is_module_enabled( 'product_analytics' ) ) {
			$products = $this->analytics->get_product_analytics( array( 'per_page' => 100 ) );
			foreach ( $products['rows'] as $row ) {
				if ( 'high' === $row['risk_level'] && $row['returned'] > 0 ) {
					$items[] = $this->item( 'high_return_product', __( 'High return product found', 'borbila-safeorder' ), sprintf( __( '%s has a high return/risk signal.', 'borbila-safeorder' ), $row['product_name'] ), 'warning', 'dashicons-products', __( 'Open Product Analytics', 'borbila-safeorder' ), admin_url( 'admin.php?page=bos-analytics&tab=product-analytics' ) );
					break;
				}
			}
		}

		if ( BOS_Settings::is_module_enabled( 'profit_calculator' ) ) {
			$missing_profit_products = $wpdb->get_var(
				"SELECT COUNT(ID) FROM {$wpdb->posts} p WHERE p.post_type IN ('product','product_variation') AND p.post_status IN ('publish','private') AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key = '_borbila_product_cost')"
			);
			if ( $missing_profit_products >= 20 ) {
				$items[] = $this->item( 'profit_data_missing', __( 'Profit data missing', 'borbila-safeorder' ), sprintf( __( '%d products do not have product cost saved yet.', 'borbila-safeorder' ), absint( $missing_profit_products ) ), 'neutral', 'dashicons-money-alt', __( 'Add Product Cost Now', 'borbila-safeorder' ), admin_url( 'edit.php?post_type=product' ) );
			}
		}

		$disabled_tracking = array();
		foreach ( array( 'product_analytics', 'campaign_tracking', 'funnel_tracking' ) as $module ) {
			if ( ! BOS_Settings::is_module_enabled( $module ) ) {
				$disabled_tracking[] = ucwords( str_replace( '_', ' ', $module ) );
			}
		}

		if ( $disabled_tracking ) {
			$items[] = $this->item( 'tracking_disabled', __( 'Tracking module disabled', 'borbila-safeorder' ), implode( ', ', $disabled_tracking ), 'neutral', 'dashicons-visibility', __( 'Open Analytics', 'borbila-safeorder' ), admin_url( 'admin.php?page=bos-analytics' ) );
		}

		$dismissed = (array) get_user_meta( get_current_user_id(), 'bsp_dismissed_notifications', true );

		return array_values(
			array_filter(
				$items,
				function ( $item ) use ( $dismissed ) {
					return ! in_array( $item['id'], $dismissed, true );
				}
			)
		);
	}

	/**
	 * Builds notification item.
	 *
	 * @param string $id      ID.
	 * @param string $title   Title.
	 * @param string $message Message.
	 * @param string $tone    Tone.
	 * @return array
	 */
	private function item( $id, $title, $message, $tone, $icon = 'dashicons-info', $action_label = '', $action_url = '' ) {
		return array(
			'id'           => sanitize_key( $id ),
			'title'        => $title,
			'message'      => $message,
			'tone'         => sanitize_key( $tone ),
			'icon'         => sanitize_html_class( $icon ),
			'action_label' => $action_label,
			'action_url'   => esc_url_raw( $action_url ),
		);
	}
}
