<?php
/**
 * WooCommerce order page fraud controls.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds order edit controls and suspicious order badges.
 */
class BOS_Order_Metabox {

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
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 20, 2 );
		add_action( 'admin_post_bos_order_fraud_action', array( $this, 'handle_order_action' ) );
		add_action( 'wp_ajax_bsp_order_courier_check', array( $this, 'handle_courier_ratio_ajax' ) );
		add_action( 'admin_notices', array( $this, 'render_order_notice' ) );

		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_legacy_order_column' ), 30 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_order_column' ), 30, 2 );

		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_hpos_order_column' ), 30 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_hpos_order_column' ), 30, 2 );
	}

	/**
	 * Adds fraud control meta box.
	 *
	 * @param string          $screen Screen ID.
	 * @param WP_Post|object $object Current object.
	 * @return void
	 */
	public function add_meta_box( $screen, $object ) {
		$order_screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop_order' ) : 'woocommerce_page_wc-orders';

		if ( ! in_array( $screen, array( 'shop_order', $order_screen ), true ) ) {
			return;
		}

		add_meta_box(
			'bos_fraud_control',
			__( 'Borbila SafeOrder Summary', 'borbila-safeorder' ),
			array( $this, 'render_meta_box' ),
			$screen,
			'side',
			'high'
		);

		add_meta_box(
			'bsp_courier_fraud_check',
			__( 'Courier Fraud Check', 'borbila-safeorder' ),
			array( $this, 'render_courier_ratio_meta_box' ),
			$screen,
			'normal',
			'high'
		);
	}

	/**
	 * Renders fraud control meta box.
	 *
	 * @param WP_Post|WC_Order $object Current order object.
	 * @return void
	 */
	public function render_meta_box( $object ) {
		$order = $object instanceof WC_Order ? $object : wc_get_order( $object->ID );

		if ( ! $order ) {
			return;
		}

		if ( ! $this->current_user_can_edit_order( $order->get_id() ) ) {
			echo '<p>' . esc_html__( 'You do not have permission to manage fraud controls for this order.', 'borbila-safeorder' ) . '</p>';
			return;
		}

		$phone      = $order->get_billing_phone();
		$email      = $order->get_billing_email();
		$ip         = $order->get_customer_ip_address();
		$suspicious = $this->fraud->is_order_suspicious( $order );
		$reason     = $this->fraud->get_suspicious_reason( $order );
		$tags       = (array) $order->get_meta( BOS_Order_Tags::META_TAGS, true );
		$profit     = (float) $order->get_meta( '_borbila_net_profit', true );
		$traffic    = $order->get_meta( '_borbila_traffic_source', true );
		$campaign   = $order->get_meta( '_borbila_utm_campaign', true );
		$advance    = (float) $order->get_meta( BOS_Partial_Payment::META_ADVANCE, true );
		$due        = (float) $order->get_meta( BOS_Partial_Payment::META_DUE, true );

		?>
		<div class="bos-metabox">
			<div class="bos-customer-facts">
				<p><span><?php esc_html_e( 'Phone', 'borbila-safeorder' ); ?></span><strong><?php echo esc_html( $phone ? $phone : __( 'Not available', 'borbila-safeorder' ) ); ?></strong></p>
				<p><span><?php esc_html_e( 'Email', 'borbila-safeorder' ); ?></span><strong><?php echo esc_html( $email ? $email : __( 'Not available', 'borbila-safeorder' ) ); ?></strong></p>
				<p><span><?php esc_html_e( 'IP', 'borbila-safeorder' ); ?></span><strong><?php echo esc_html( $ip ? $ip : __( 'Not available', 'borbila-safeorder' ) ); ?></strong></p>
				<?php $this->render_summary_line( __( 'Fraud status', 'borbila-safeorder' ), $suspicious ? __( 'Suspicious', 'borbila-safeorder' ) : __( 'Clear', 'borbila-safeorder' ) ); ?>
				<?php $this->render_summary_line( __( 'Risk tag', 'borbila-safeorder' ), $tags ? implode( ', ', $tags ) : __( 'Not tagged', 'borbila-safeorder' ) ); ?>
				<?php $this->render_summary_line( __( 'Phone status', 'borbila-safeorder' ), $phone && $this->fraud->is_blocked( 'phone', $phone ) ? __( 'Blocked', 'borbila-safeorder' ) : __( 'Allowed', 'borbila-safeorder' ) ); ?>
				<?php $this->render_summary_line( __( 'Email status', 'borbila-safeorder' ), $email && $this->fraud->is_blocked( 'email', $email ) ? __( 'Blocked', 'borbila-safeorder' ) : __( 'Allowed', 'borbila-safeorder' ) ); ?>
				<?php $this->render_summary_line( __( 'IP status', 'borbila-safeorder' ), $ip && $this->fraud->is_blocked( 'ip', $ip ) ? __( 'Blocked', 'borbila-safeorder' ) : __( 'Allowed', 'borbila-safeorder' ) ); ?>
				<?php $this->render_summary_line( __( 'Traffic source', 'borbila-safeorder' ), $traffic ? $traffic : __( 'Organic/Direct', 'borbila-safeorder' ) ); ?>
				<?php $this->render_summary_line( __( 'Campaign', 'borbila-safeorder' ), $campaign ? $campaign : __( 'Not available', 'borbila-safeorder' ) ); ?>
				<?php $this->render_summary_line( __( 'Net profit', 'borbila-safeorder' ), wp_strip_all_tags( wc_price( $profit ) ) ); ?>
				<?php $this->render_summary_line( __( 'Partial payment', 'borbila-safeorder' ), $due > 0 ? sprintf( __( 'Advance %1$s, Due %2$s', 'borbila-safeorder' ), wp_strip_all_tags( wc_price( $advance ) ), wp_strip_all_tags( wc_price( $due ) ) ) : __( 'Not active', 'borbila-safeorder' ) ); ?>
				<?php $this->render_summary_line( __( 'Previous orders', 'borbila-safeorder' ), (string) $this->count_previous_orders( $order ) ); ?>
				<?php $this->render_summary_line( __( 'Recovery history', 'borbila-safeorder' ), $this->get_recovery_history_label( $phone ) ); ?>
			</div>

			<?php if ( $suspicious ) : ?>
				<div class="bos-order-warning"><?php esc_html_e( 'Marked as suspicious', 'borbila-safeorder' ); ?></div>
				<?php if ( $reason ) : ?>
					<p class="bos-note"><?php echo esc_html( $reason ); ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<div class="bos-order-actions">
				<?php
				$this->render_action_button( $order, 'block_phone', __( 'Block Phone', 'borbila-safeorder' ), ! empty( $phone ) );
				$this->render_action_button( $order, 'block_email', __( 'Block Email', 'borbila-safeorder' ), ! empty( $email ) );
				$this->render_action_button( $order, 'block_ip', __( 'Block IP', 'borbila-safeorder' ), ! empty( $ip ) );
				$this->render_action_button( $order, 'recalculate_profit', __( 'Recalculate Profit', 'borbila-safeorder' ), class_exists( 'BSP_Profit_Calculator' ) && BOS_Settings::is_module_enabled( 'profit_calculator' ) );
				?>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-suspicious-form">
				<input type="hidden" name="action" value="bos_order_fraud_action" />
				<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>" />
				<input type="hidden" name="bos_fraud_action" value="mark_suspicious" />
				<?php wp_nonce_field( 'bos_order_fraud_' . $order->get_id() ); ?>
				<label for="bos_suspicious_reason"><?php esc_html_e( 'Suspicious note', 'borbila-safeorder' ); ?></label>
				<textarea id="bos_suspicious_reason" name="bos_suspicious_reason" rows="3"><?php echo esc_textarea( $reason ); ?></textarea>
				<button type="submit" class="button bos-full-button"><?php esc_html_e( 'Mark as Suspicious', 'borbila-safeorder' ); ?></button>
			</form>

			<?php if ( $suspicious ) : ?>
				<?php $this->render_action_button( $order, 'clear_suspicious', __( 'Clear Suspicious Mark', 'borbila-safeorder' ), true, 'bos-clear-button' ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders full courier fraud check dashboard inside the order edit screen.
	 *
	 * @param WP_Post|WC_Order $object Current order object.
	 * @return void
	 */
	public function render_courier_ratio_meta_box( $object ) {
		$order = $object instanceof WC_Order ? $object : wc_get_order( $object->ID );

		if ( ! $order ) {
			return;
		}

		if ( ! $this->current_user_can_edit_order( $order->get_id() ) ) {
			echo '<p>' . esc_html__( 'You do not have permission to view courier fraud data for this order.', 'borbila-safeorder' ) . '</p>';
			return;
		}

		$phone = $order->get_billing_phone();

		if ( ! $phone ) {
			echo '<div class="bsp-order-courier-metabox">';
			echo '<p class="bos-empty">' . esc_html__( 'No billing phone number is available for courier ratio check.', 'borbila-safeorder' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<div class="bsp-order-courier-metabox">';
		echo '<p class="bsp-order-courier-phone">' . esc_html__( 'Checked phone:', 'borbila-safeorder' ) . ' <strong>' . esc_html( BOS_Fraud::normalize_phone( $phone ) ) . '</strong></p>';
		$this->render_courier_check_button( $order, 'full', __( 'Run Fraud Check', 'borbila-safeorder' ) );
		echo '<div class="bsp-order-fraud-result bsp-order-fraud-result-full" aria-live="polite">';
		echo '<p class="bos-empty">' . esc_html__( 'Click Run Fraud Check to fetch courier delivery ratio for this order phone.', 'borbila-safeorder' ) . '</p>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Handles AJAX courier fraud check from order list/order edit pages.
	 *
	 * @return void
	 */
	public function handle_courier_ratio_ajax() {
		check_ajax_referer( 'bsp_order_courier_check', 'nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$view     = isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : 'compact';

		if ( ! $this->current_user_can_edit_order( $order_id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'You do not have permission to run this fraud check.', 'borbila-safeorder' ),
				),
				403
			);
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_send_json_error(
				array(
					'message' => __( 'Order not found.', 'borbila-safeorder' ),
				),
				404
			);
		}

		$phone = $order->get_billing_phone();

		if ( ! $phone ) {
			wp_send_json_error(
				array(
					'message' => __( 'No billing phone number is available for this order.', 'borbila-safeorder' ),
				),
				400
			);
		}

		$result = BSP_Courier_Ratio::get_result(
			$phone,
			array(
				'timeout' => 'full' === $view ? 45 : 20,
				'retry'   => 'full' === $view,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
				),
				502
			);
		}

		ob_start();

		if ( 'full' === $view ) {
			$this->render_courier_ratio_dashboard( $result );
		} else {
			$this->render_compact_courier_ratio( $result, $this->fraud->is_order_suspicious( $order ) );
		}

		wp_send_json_success(
			array(
				'html' => ob_get_clean(),
			)
		);
	}

	/**
	 * Handles order fraud actions.
	 *
	 * @return void
	 */
	public function handle_order_action() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		check_admin_referer( 'bos_order_fraud_' . $order_id );

		if ( ! $this->current_user_can_edit_order( $order_id ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this order.', 'borbila-safeorder' ) );
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'borbila-safeorder' ) );
		}

		$action = isset( $_POST['bos_fraud_action'] ) ? sanitize_key( wp_unslash( $_POST['bos_fraud_action'] ) ) : '';
		$result = true;
		$type   = '';
		$value  = '';

		switch ( $action ) {
			case 'block_phone':
				$type  = 'phone';
				$value = $order->get_billing_phone();
				break;

			case 'block_email':
				$type  = 'email';
				$value = $order->get_billing_email();
				break;

			case 'block_ip':
				$type  = 'ip';
				$value = $order->get_customer_ip_address();
				break;

			case 'mark_suspicious':
				$reason = isset( $_POST['bos_suspicious_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bos_suspicious_reason'] ) ) : '';
				$reason = $reason ? $reason : __( 'Marked from order page.', 'borbila-safeorder' );
				$result = $this->fraud->mark_order_suspicious( $order, $reason );

				if ( ! is_wp_error( $result ) ) {
					$this->logger->log(
						'suspicious_order_mark',
						array(
							'phone'    => $order->get_billing_phone(),
							'email'    => $order->get_billing_email(),
							'ip'       => $order->get_customer_ip_address(),
							'order_id' => $order_id,
							'message'  => $reason,
						)
					);
				}
				break;

			case 'clear_suspicious':
				$result = $this->fraud->clear_order_suspicious( $order );

				if ( ! is_wp_error( $result ) ) {
					$this->logger->log(
						'suspicious_order_clear',
						array(
							'phone'    => $order->get_billing_phone(),
							'email'    => $order->get_billing_email(),
							'ip'       => $order->get_customer_ip_address(),
							'order_id' => $order_id,
							'message'  => 'Suspicious order mark cleared.',
						)
					);
				}
				break;

			case 'recalculate_profit':
				if ( class_exists( 'BSP_Profit_Calculator' ) && BOS_Settings::is_module_enabled( 'profit_calculator' ) ) {
					BSP_Profit_Calculator::calculate_order_profit( $order );
					$order->save();
					$this->logger->log(
						'profit_recalculated',
						array(
							'phone'    => $order->get_billing_phone(),
							'email'    => $order->get_billing_email(),
							'ip'       => $order->get_customer_ip_address(),
							'order_id' => $order_id,
							'message'  => 'Profit recalculated from SafeOrder summary.',
						)
					);
				}
				break;

			default:
				$result = new WP_Error( 'bos_invalid_action', __( 'Invalid fraud action.', 'borbila-safeorder' ) );
				break;
		}

		if ( $type && ! $value ) {
			$result = new WP_Error( 'bos_empty_value', __( 'No customer value was available to block.', 'borbila-safeorder' ) );
		} elseif ( $type ) {
			$result = $this->fraud->add_blocked_customer(
				$type,
				$value,
				sprintf(
					/* translators: %d: order ID */
					__( 'Blocked from order #%d.', 'borbila-safeorder' ),
					$order_id
				)
			);

			if ( ! is_wp_error( $result ) ) {
				$this->logger->log(
					'blocked_' . $type,
					array(
						'phone'    => $order->get_billing_phone(),
						'email'    => $order->get_billing_email(),
						'ip'       => $order->get_customer_ip_address(),
						'order_id' => $order_id,
						'message'  => sprintf(
							/* translators: 1: type, 2: order ID */
							__( 'Blocked %1$s from order #%2$d.', 'borbila-safeorder' ),
							$type,
							$order_id
						),
					)
				);
			}
		}

		$notice = is_wp_error( $result ) ? $result->get_error_message() : __( 'Borbila fraud control updated.', 'borbila-safeorder' );
		$this->redirect_to_order( $order, $notice, is_wp_error( $result ) ? 'error' : 'success' );
	}

	/**
	 * Renders order action notices.
	 *
	 * @return void
	 */
	public function render_order_notice() {
		if ( empty( $_GET['bos_order_notice'] ) ) {
			return;
		}

		$type    = isset( $_GET['bos_order_notice_type'] ) && 'error' === sanitize_key( wp_unslash( $_GET['bos_order_notice_type'] ) ) ? 'error' : 'success';
		$message = sanitize_text_field( rawurldecode( wp_unslash( $_GET['bos_order_notice'] ) ) );

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}

	/**
	 * Adds legacy CPT order column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_legacy_order_column( $columns ) {
		return $this->insert_fraud_column( $columns );
	}

	/**
	 * Adds HPOS order list column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_hpos_order_column( $columns ) {
		return $this->insert_fraud_column( $columns );
	}

	/**
	 * Renders legacy order column.
	 *
	 * @param string $column  Column ID.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_legacy_order_column( $column, $post_id ) {
		if ( 'bos_fraud' !== $column ) {
			return;
		}

		$this->render_order_badge( wc_get_order( $post_id ) );
	}

	/**
	 * Renders HPOS order column.
	 *
	 * @param string   $column Column ID.
	 * @param WC_Order $order  Order.
	 * @return void
	 */
	public function render_hpos_order_column( $column, $order ) {
		if ( 'bos_fraud' !== $column ) {
			return;
		}

		$this->render_order_badge( $order );
	}

	/**
	 * Inserts the fraud column after status.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	private function insert_fraud_column( $columns ) {
		$new_columns = array();

		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;

			if ( 'order_status' === $key ) {
				$new_columns['bos_fraud'] = __( 'Fraud Check', 'borbila-safeorder' );
			}
		}

		if ( ! isset( $new_columns['bos_fraud'] ) ) {
			$new_columns['bos_fraud'] = __( 'Fraud Check', 'borbila-safeorder' );
		}

		return $new_columns;
	}

	/**
	 * Renders compact courier ratio badge.
	 *
	 * @param WC_Order|false $order Order.
	 * @return void
	 */
	private function render_order_badge( $order ) {
		if ( ! $order instanceof WC_Order ) {
			echo '<span class="bos-muted">&mdash;</span>';
			return;
		}

		$phone      = $order->get_billing_phone();
		$suspicious = $this->fraud->is_order_suspicious( $order );

		if ( ! $phone ) {
			if ( $suspicious ) {
				echo '<span class="bos-warning-badge">' . esc_html__( 'Suspicious', 'borbila-safeorder' ) . '</span>';
				return;
			}

			echo '<span class="bos-muted">&mdash;</span>';
			return;
		}

		echo '<div class="bsp-order-fraud-check-wrap">';
		$this->render_courier_check_button( $order, 'compact', __( 'Fraud Check', 'borbila-safeorder' ) );
		echo '<div class="bsp-order-fraud-result" aria-live="polite"></div>';

		if ( $suspicious ) {
			echo '<span class="bos-warning-badge bsp-order-fraud-suspicious">' . esc_html__( 'Suspicious', 'borbila-safeorder' ) . '</span>';
		}

		echo '</div>';
	}

	/**
	 * Renders AJAX courier check button.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $view  compact|full.
	 * @param string   $label Button label.
	 * @return void
	 */
	private function render_courier_check_button( $order, $view, $label ) {
		?>
		<button
			type="button"
			class="button bsp-order-fraud-check-button"
			data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"
			data-view="<?php echo esc_attr( $view ); ?>"
		>
			<?php echo esc_html( $label ); ?>
		</button>
		<?php
	}

	/**
	 * Renders compact courier ratio result.
	 *
	 * @param array $result     Courier result.
	 * @param bool  $suspicious Suspicious order.
	 * @return void
	 */
	private function render_compact_courier_ratio( $result, $suspicious = false ) {
		$stats = BSP_Courier_Ratio::compact_stats( $result );
		$level = 'bad';

		if ( (float) $stats['rate'] >= 80 ) {
			$level = 'good';
		} elseif ( (float) $stats['rate'] >= 50 ) {
			$level = 'warn';
		}

		printf(
			'<div class="bsp-order-fraud-ratio bsp-order-fraud-%1$s" title="%2$s"><div class="bsp-order-fraud-metric bsp-order-fraud-rate"><span>%3$s</span><strong>%4$s%%</strong></div><div class="bsp-order-fraud-metric"><span>%5$s</span><strong>%6$s</strong></div><div class="bsp-order-fraud-metric bsp-order-fraud-success"><span>%7$s</span><strong>%8$s</strong></div><div class="bsp-order-fraud-metric bsp-order-fraud-cancel"><span>%9$s</span><strong>%10$s</strong></div></div>',
			esc_attr( $level ),
			esc_attr(
				sprintf(
					/* translators: 1: success rate, 2: total orders. */
					__( 'Success rate %1$s%% from %2$s courier orders.', 'borbila-safeorder' ),
					number_format_i18n( $stats['rate'], 1 ),
					number_format_i18n( $stats['total'] )
				)
			),
			esc_html__( 'Rate', 'borbila-safeorder' ),
			esc_html( number_format_i18n( $stats['rate'], 1 ) ),
			esc_html__( 'Total', 'borbila-safeorder' ),
			esc_html( number_format_i18n( $stats['total'] ) ),
			esc_html__( 'Delivered', 'borbila-safeorder' ),
			esc_html( number_format_i18n( $stats['success'] ) ),
			esc_html__( 'Cancelled', 'borbila-safeorder' ),
			esc_html( number_format_i18n( $stats['cancel'] ) )
		);

		if ( $suspicious ) {
			echo '<span class="bos-warning-badge bsp-order-fraud-suspicious">' . esc_html__( 'Suspicious', 'borbila-safeorder' ) . '</span>';
		}
	}

	/**
	 * Renders courier ratio dashboard markup.
	 *
	 * @param array $result Courier result.
	 * @return void
	 */
	private function render_courier_ratio_dashboard( $result ) {
		$stats    = BSP_Courier_Ratio::compact_stats( $result );
		$total    = (float) $stats['total'];
		$success  = (float) $stats['success'];
		$cancel   = (float) $stats['cancel'];
		$rate     = (float) $stats['rate'];
		$couriers = isset( $result['couriers'] ) && is_array( $result['couriers'] ) ? $result['couriers'] : array();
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
				<?php if ( empty( $couriers ) ) : ?>
					<p class="bos-empty"><?php esc_html_e( 'No courier rows returned for this phone number.', 'borbila-safeorder' ); ?></p>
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
							<?php foreach ( $couriers as $courier ) : ?>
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
	 * Renders a summary line.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @return void
	 */
	private function render_summary_line( $label, $value ) {
		?>
		<p><span><?php echo esc_html( $label ); ?></span><strong><?php echo esc_html( $value ); ?></strong></p>
		<?php
	}

	/**
	 * Counts previous orders for the same phone/email.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private function count_previous_orders( $order ) {
		$phone = BOS_Fraud::normalize_phone( $order->get_billing_phone() );
		$email = sanitize_email( $order->get_billing_email() );
		$args  = array(
			'limit'  => 50,
			'return' => 'ids',
			'status' => array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', BOS_Partial_Payment::STATUS ),
		);

		if ( $phone ) {
			$args['billing_phone'] = $phone;
		} elseif ( $email ) {
			$args['billing_email'] = $email;
		} else {
			return 0;
		}

		$count = 0;

		foreach ( wc_get_orders( $args ) as $order_id ) {
			if ( absint( $order_id ) !== $order->get_id() ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Gets incomplete order history label.
	 *
	 * @param string $phone Phone.
	 * @return string
	 */
	private function get_recovery_history_label( $phone ) {
		global $wpdb;

		$phone = BOS_Fraud::normalize_phone( $phone );

		if ( ! $phone ) {
			return __( 'Not available', 'borbila-safeorder' );
		}

		$incomplete = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . BOS_Incomplete_Orders::table_name() . ' WHERE phone = %s', $phone ) );

		return sprintf(
			/* translators: %d: incomplete count */
			_n( '%d incomplete order', '%d incomplete orders', $incomplete, 'borbila-safeorder' ),
			$incomplete
		);
	}

	/**
	 * Renders a POST action button.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $action  Fraud action.
	 * @param string   $label   Button label.
	 * @param bool     $enabled Enabled.
	 * @param string   $class   Extra class.
	 * @return void
	 */
	private function render_action_button( $order, $action, $label, $enabled = true, $class = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-inline-form">
			<input type="hidden" name="action" value="bos_order_fraud_action" />
			<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>" />
			<input type="hidden" name="bos_fraud_action" value="<?php echo esc_attr( $action ); ?>" />
			<?php wp_nonce_field( 'bos_order_fraud_' . $order->get_id() ); ?>
			<button type="submit" class="button bos-full-button <?php echo esc_attr( $class ); ?>" <?php disabled( ! $enabled ); ?>><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Checks order edit permissions.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private function current_user_can_edit_order( $order_id ) {
		return current_user_can( 'edit_shop_order', absint( $order_id ) ) || current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Redirects back to order screen.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $notice  Notice.
	 * @param string   $type    Notice type.
	 * @return void
	 */
	private function redirect_to_order( $order, $notice, $type ) {
		$url = method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : admin_url( 'post.php?post=' . absint( $order->get_id() ) . '&action=edit' );
		$url = add_query_arg(
			array(
				'bos_order_notice'      => rawurlencode( $notice ),
				'bos_order_notice_type' => 'error' === $type ? 'error' : 'success',
			),
			$url
		);

		wp_safe_redirect( $url );
		exit;
	}
}
