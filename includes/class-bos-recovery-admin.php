<?php
/**
 * Recovery admin pages.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders Phase 2 recovery and partial payment admin pages.
 */
class BOS_Recovery_Admin {

	/**
	 * Incomplete order service.
	 *
	 * @var BOS_Incomplete_Orders
	 */
	private $incomplete;

	/**
	 * Constructor.
	 *
	 * @param BOS_Incomplete_Orders $incomplete Incomplete service.
	 */
	public function __construct( $incomplete ) {
		$this->incomplete  = $incomplete;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_post_bos_incomplete_action', array( $this, 'handle_incomplete_action' ) );
		add_action( 'admin_post_bos_export_incomplete_orders', array( $this, 'handle_export_incomplete_orders' ) );
		add_action( 'admin_post_bos_save_partial_settings', array( $this, 'handle_save_partial_settings' ) );
	}

	/**
	 * Registers Phase 2 submenu pages.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			'bos-dashboard',
			__( 'Incomplete Orders', 'borbila-safeorder' ),
			__( 'Incomplete Orders', 'borbila-safeorder' ),
			BOS_Admin::capability(),
			'bos-recovery',
			array( $this, 'render_recovery_page' ),
			20
		);

		add_submenu_page(
			'bos-dashboard',
			__( 'Payment', 'borbila-safeorder' ),
			__( 'Payment', 'borbila-safeorder' ),
			BOS_Admin::capability(),
			'bos-payment',
			array( $this, 'render_payment_page' ),
			30
		);
	}

	/**
	 * Renders redirected notices.
	 *
	 * @return void
	 */
	public function render_notice() {
		if ( empty( $_GET['bos_recovery_notice'] ) ) {
			return;
		}

		$type    = isset( $_GET['bos_notice_type'] ) && 'error' === sanitize_key( wp_unslash( $_GET['bos_notice_type'] ) ) ? 'error' : 'success';
		$message = sanitize_text_field( rawurldecode( wp_unslash( $_GET['bos_recovery_notice'] ) ) );

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}

	/**
	 * Renders incomplete orders page.
	 *
	 * @return void
	 */
	public function render_recovery_page() {
		$this->render_incomplete_page();
	}

	/**
	 * Renders Payment section with internal tabs.
	 *
	 * @return void
	 */
	public function render_payment_page() {
		$this->guard_page();

		$tabs = array(
			'partial-payment-settings' => array(
				'label' => __( 'Partial Payment Settings', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-payment&tab=partial-payment-settings' ),
			),
		);
		?>
		<div class="wrap bos-wrap">
			<?php BOS_Admin::render_header( __( 'Payment', 'borbila-safeorder' ), __( 'Configure partial payment settings for WooCommerce checkout.', 'borbila-safeorder' ) ); ?>
			<?php BOS_Admin::render_section_tabs( $tabs, 'partial-payment-settings' ); ?>
				<?php if ( ! BOS_Settings::is_module_enabled( 'partial_payment' ) ) : ?>
					<?php BOS_Admin::render_disabled_tab_card( 'partial_payment', __( 'Partial Payment Settings', 'borbila-safeorder' ) ); ?>
				<?php else : ?>
					<?php $this->render_partial_payment_page( true ); ?>
				<?php endif; ?>
			<?php BOS_Admin::close_section_tabs(); ?>
		</div>
		<?php
	}

	/**
	 * Renders incomplete orders page.
	 *
	 * @param bool $embedded Whether content is rendered inside a section tab.
	 * @return void
	 */
	public function render_incomplete_page( $embedded = false ) {
		$this->guard_page();

		$args    = $this->get_table_args();
		$records = $this->incomplete->get_records( $args );
		$total   = $this->incomplete->count_records( $args );
		$pending = $this->count_incomplete_statuses( array( 'pending', 'contacted' ) );
		$done    = $this->count_incomplete_statuses( array( 'recovered' ) );
		$export  = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'bos_export_incomplete_orders',
				),
				admin_url( 'admin-post.php' )
			),
			'bos_export_incomplete_orders'
		);
		$settings_url = add_query_arg(
			array(
				'page'     => 'bos-recovery',
				'settings' => 1,
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="wrap bos-wrap bos-incomplete-page">
			<section class="bos-incomplete-hero">
				<div class="bos-incomplete-title">
					<div class="bos-incomplete-title-row">
						<h1><?php esc_html_e( 'Incomplete Orders', 'borbila-safeorder' ); ?></h1>
						<span class="bos-version-pill">v<?php echo esc_html( BOS_VERSION ); ?></span>
					</div>
				</div>

				<div class="bos-incomplete-toolbar">
					<div class="bos-incomplete-stat"><strong><?php echo esc_html( number_format_i18n( $pending ) ); ?></strong><span><?php esc_html_e( 'Incomplete', 'borbila-safeorder' ); ?></span></div>
					<div class="bos-incomplete-stat"><strong><?php echo esc_html( number_format_i18n( $done ) ); ?></strong><span><?php esc_html_e( 'Completed', 'borbila-safeorder' ); ?></span></div>
					<a class="bos-incomplete-button bos-incomplete-export" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Export CSV', 'borbila-safeorder' ); ?></a>
					<a class="bos-incomplete-button" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Settings', 'borbila-safeorder' ); ?></a>
				</div>
			</section>

			<?php if ( ! empty( $_GET['settings'] ) ) : ?>
				<?php $this->render_incomplete_settings_card(); ?>
			<?php endif; ?>

			<section class="bos-incomplete-panel">
				<table class="bos-incomplete-table">
					<thead>
						<tr>
							<th><?php esc_html_e( '#', 'borbila-safeorder' ); ?></th>
							<th><?php esc_html_e( 'Customer', 'borbila-safeorder' ); ?></th>
							<th><?php esc_html_e( 'Contact', 'borbila-safeorder' ); ?></th>
							<th><?php esc_html_e( 'Address', 'borbila-safeorder' ); ?></th>
							<th><?php esc_html_e( 'Product', 'borbila-safeorder' ); ?></th>
							<th><?php esc_html_e( 'Status', 'borbila-safeorder' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'borbila-safeorder' ); ?></th>
							<th><?php esc_html_e( 'Time', 'borbila-safeorder' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $records ) ) : ?>
							<tr>
								<td colspan="8">
									<div class="bos-incomplete-empty">
										<strong><?php esc_html_e( 'No incomplete orders yet', 'borbila-safeorder' ); ?></strong>
										<span><?php esc_html_e( 'Checkout visitors who enter a valid phone number will appear here.', 'borbila-safeorder' ); ?></span>
									</div>
								</td>
							</tr>
						<?php else : ?>
							<?php foreach ( $records as $index => $row ) : ?>
								<tr>
									<td><?php echo esc_html( ( ( absint( $args['paged'] ) - 1 ) * absint( $args['per_page'] ) ) + $index + 1 ); ?></td>
									<td><?php $this->render_customer_cell( $row ); ?></td>
									<td><a class="bos-incomplete-phone" href="tel:<?php echo esc_attr( $row->phone ); ?>"><?php echo esc_html( $row->phone ); ?></a></td>
									<td><?php echo esc_html( $this->get_row_address( $row ) ); ?></td>
									<td><?php $this->render_product_button( $row ); ?></td>
									<td><?php $this->render_incomplete_status_badge( $row->status ); ?></td>
									<td><?php $this->render_incomplete_actions( $row ); ?></td>
									<td><?php echo esc_html( $this->format_time_ago( $row->created_at ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
				<?php $this->render_pagination( 'bos-recovery', $total, $args ); ?>
				<footer class="bos-incomplete-footer">
					<span><?php esc_html_e( 'Developed by', 'borbila-safeorder' ); ?> <strong>Borbila</strong></span>
				</footer>
			</section>
		</div>
		<?php
	}

	/**
	 * Renders partial payment settings page.
	 *
	 * @return void
	 */
	public function render_partial_payment_page( $embedded = false ) {
		$this->guard_page();

		$settings = BOS_Settings::get_settings();

		if ( ! $embedded ) {
			$this->render_page_header( __( 'Partial Payment Settings', 'borbila-safeorder' ), __( 'Configure COD advance, recovery timing, and cleanup limits.', 'borbila-safeorder' ) );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-settings-form">
			<input type="hidden" name="action" value="bos_save_partial_settings" />
			<?php wp_nonce_field( 'bos_save_partial_settings' ); ?>
			<div class="bos-grid-two">
					<section class="bos-card">
						<div class="bos-card-head">
							<h2><?php esc_html_e( 'Partial Payment', 'borbila-safeorder' ); ?></h2>
							<?php BOS_Admin::render_module_toggle( 'partial_payment' ); ?>
						</div>
					<div class="bos-card-body">
						<?php $this->render_switch_field( 'partial_payment_enabled', __( 'Enable partial payment', 'borbila-safeorder' ), $settings['partial_payment_enabled'] ); ?>
						<label class="bos-field">
							<span><?php esc_html_e( 'Advance amount type', 'borbila-safeorder' ); ?></span>
							<select name="partial_payment_mode">
								<option value="fixed" <?php selected( 'fixed', $settings['partial_payment_mode'] ); ?>><?php esc_html_e( 'Fixed amount', 'borbila-safeorder' ); ?></option>
								<option value="percentage" <?php selected( 'percentage', $settings['partial_payment_mode'] ); ?>><?php esc_html_e( 'Percentage', 'borbila-safeorder' ); ?></option>
							</select>
						</label>
						<?php $this->render_decimal_field( 'partial_fixed_amount', __( 'Fixed advance amount', 'borbila-safeorder' ), $settings['partial_fixed_amount'] ); ?>
						<?php $this->render_decimal_field( 'partial_percentage', __( 'Advance percentage', 'borbila-safeorder' ), $settings['partial_percentage'] ); ?>
						<label class="bos-field">
							<span><?php esc_html_e( 'Apply rule', 'borbila-safeorder' ); ?></span>
							<select name="partial_rule_scope">
								<option value="global" <?php selected( 'global', $settings['partial_rule_scope'] ); ?>><?php esc_html_e( 'Global', 'borbila-safeorder' ); ?></option>
								<option value="products" <?php selected( 'products', $settings['partial_rule_scope'] ); ?>><?php esc_html_e( 'Per product', 'borbila-safeorder' ); ?></option>
								<option value="categories" <?php selected( 'categories', $settings['partial_rule_scope'] ); ?>><?php esc_html_e( 'Per category', 'borbila-safeorder' ); ?></option>
							</select>
						</label>
						<label class="bos-field">
							<span><?php esc_html_e( 'Product IDs', 'borbila-safeorder' ); ?></span>
							<input type="text" name="partial_product_ids" value="<?php echo esc_attr( $settings['partial_product_ids'] ); ?>" placeholder="12,45,90" />
						</label>
						<label class="bos-field">
							<span><?php esc_html_e( 'Category IDs', 'borbila-safeorder' ); ?></span>
							<input type="text" name="partial_category_ids" value="<?php echo esc_attr( $settings['partial_category_ids'] ); ?>" placeholder="7,14,22" />
						</label>
					</div>
				</section>
			</div>
			<div class="bos-actions">
				<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Save Settings', 'borbila-safeorder' ); ?></button>
			</div>
		</form>
		<?php if ( ! $embedded ) : ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Handles incomplete row actions.
	 *
	 * @return void
	 */
	public function handle_incomplete_action() {
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;

		check_admin_referer( 'bos_incomplete_action_' . $id );
		$this->guard_action();

		$do      = isset( $_GET['bos_do'] ) ? sanitize_key( wp_unslash( $_GET['bos_do'] ) ) : '';
		$success = false;

		if ( 'contacted' === $do ) {
			$success = $this->incomplete->update_status( $id, 'contacted' );
		} elseif ( 'recovered' === $do ) {
			$success = $this->incomplete->update_status( $id, 'recovered' );
		} elseif ( 'delete' === $do ) {
			$success = $this->incomplete->delete( $id );
		}

		$this->redirect_with_notice( 'incomplete-orders', $success ? __( 'Incomplete order updated.', 'borbila-safeorder' ) : __( 'Could not update incomplete order.', 'borbila-safeorder' ), $success ? 'success' : 'error' );
	}

	/**
	 * Exports incomplete orders as CSV.
	 *
	 * @return void
	 */
	public function handle_export_incomplete_orders() {
		global $wpdb;

		check_admin_referer( 'bos_export_incomplete_orders' );
		$this->guard_action();

		$rows = $wpdb->get_results( 'SELECT * FROM ' . BOS_Incomplete_Orders::table_name() . ' ORDER BY created_at DESC, id DESC' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=borbila-incomplete-orders-' . current_time( 'Ymd-His' ) . '.csv' );

		$output = fopen( 'php://output', 'w' );
		fputcsv( $output, array( 'ID', 'Customer', 'Email', 'Phone', 'Address', 'Total', 'Items', 'Status', 'Created' ) );

		foreach ( $rows as $row ) {
			fputcsv(
				$output,
				array(
					absint( $row->id ),
					$this->get_row_customer_name( $row ),
					$row->email,
					$row->phone,
					$this->get_row_address( $row ),
					(float) $row->total_amount,
					BOS_Cart_Snapshot::format_items( $row->cart_data ),
					$row->status,
					$row->created_at,
				)
			);
		}

		fclose( $output );
		exit;
	}

	/**
	 * Handles partial payment settings.
	 *
	 * @return void
	 */
	public function handle_save_partial_settings() {
		check_admin_referer( 'bos_save_partial_settings' );
		$this->guard_action();

		$settings = BOS_Settings::get_settings();
		$updates  = array(
			'partial_payment_enabled' => isset( $_POST['partial_payment_enabled'] ) ? 1 : 0,
			'partial_payment_mode'    => $this->sanitize_choice( isset( $_POST['partial_payment_mode'] ) ? wp_unslash( $_POST['partial_payment_mode'] ) : 'fixed', array( 'fixed', 'percentage' ), 'fixed' ),
			'partial_fixed_amount'    => $this->sanitize_decimal( isset( $_POST['partial_fixed_amount'] ) ? wp_unslash( $_POST['partial_fixed_amount'] ) : 100, 0, 999999 ),
			'partial_percentage'      => $this->sanitize_decimal( isset( $_POST['partial_percentage'] ) ? wp_unslash( $_POST['partial_percentage'] ) : 20, 1, 100 ),
			'partial_rule_scope'      => $this->sanitize_choice( isset( $_POST['partial_rule_scope'] ) ? wp_unslash( $_POST['partial_rule_scope'] ) : 'global', array( 'global', 'products', 'categories' ), 'global' ),
			'partial_product_ids'     => $this->sanitize_id_list( isset( $_POST['partial_product_ids'] ) ? wp_unslash( $_POST['partial_product_ids'] ) : '' ),
			'partial_category_ids'    => $this->sanitize_id_list( isset( $_POST['partial_category_ids'] ) ? wp_unslash( $_POST['partial_category_ids'] ) : '' ),
		);

		update_option( BOS_Settings::OPTION_NAME, array_merge( $settings, $updates ) );
		$this->redirect_with_notice( 'partial-payment-settings', __( 'Settings saved.', 'borbila-safeorder' ), 'success' );
	}

	/**
	 * Renders page header.
	 *
	 * @param string $title    Title.
	 * @param string $subtitle Subtitle.
	 * @return void
	 */
	private function render_page_header( $title, $subtitle ) {
		?>
		<div class="wrap bos-wrap">
			<?php BOS_Admin::render_header( $title, $subtitle ); ?>
		<?php
	}

	/**
	 * Renders filters.
	 *
	 * @param string $page_slug Page slug.
	 * @param array  $statuses  Statuses.
	 * @param array  $types     Optional types.
	 * @return void
	 */
	private function render_filters( $page_slug, $statuses, $types = array(), $tab = '' ) {
		$current_status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$current_type   = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$date           = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '';
		$search         = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		?>
		<form method="get" class="bos-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>" />
			<?php if ( $tab ) : ?>
				<input type="hidden" name="tab" value="<?php echo esc_attr( sanitize_key( $tab ) ); ?>" />
			<?php endif; ?>
			<select name="status">
				<option value=""><?php esc_html_e( 'All statuses', 'borbila-safeorder' ); ?></option>
				<?php foreach ( $statuses as $status ) : ?>
					<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $status, $current_status ); ?>><?php echo esc_html( ucwords( str_replace( '_', ' ', $status ) ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php if ( $types ) : ?>
				<select name="type">
					<option value=""><?php esc_html_e( 'All types', 'borbila-safeorder' ); ?></option>
					<?php foreach ( $types as $type ) : ?>
						<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $type, $current_type ); ?>><?php echo esc_html( ucfirst( $type ) ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php endif; ?>
			<input type="date" name="date" value="<?php echo esc_attr( $date ); ?>" />
			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search', 'borbila-safeorder' ); ?>" />
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'borbila-safeorder' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Renders compact settings for the incomplete order page.
	 *
	 * @return void
	 */
	private function render_incomplete_settings_card() {
		?>
		<section class="bos-card bos-incomplete-settings">
			<div class="bos-card-head">
				<h2><?php esc_html_e( 'Incomplete Order Settings', 'borbila-safeorder' ); ?></h2>
				<?php BOS_Admin::render_module_toggle( 'incomplete_orders' ); ?>
			</div>
			<div class="bos-card-body">
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-recovery' ) ); ?>"><?php esc_html_e( 'Close Settings', 'borbila-safeorder' ); ?></a>
			</div>
		</section>
		<?php
	}

	/**
	 * Renders pagination.
	 *
	 * @param string $page_slug Page slug.
	 * @param int    $total     Total rows.
	 * @param array  $args      Query args.
	 * @return void
	 */
	private function render_pagination( $page_slug, $total, $args, $tab = '' ) {
		$total_pages = max( 1, (int) ceil( $total / $args['per_page'] ) );

		if ( $total_pages < 2 ) {
			return;
		}

		$query_args = array(
			'page'   => $page_slug,
			'tab'    => $tab ? sanitize_key( $tab ) : '',
			'status' => isset( $args['status'] ) ? $args['status'] : '',
			'type'   => isset( $args['type'] ) ? $args['type'] : '',
			'source' => isset( $args['source'] ) ? $args['source'] : '',
			'date'   => isset( $args['date'] ) ? $args['date'] : '',
			's'      => isset( $args['search'] ) ? $args['search'] : '',
		);

		echo '<div class="bos-pagination">';

		for ( $i = 1; $i <= $total_pages; $i++ ) {
			$url = add_query_arg( array_merge( $query_args, array( 'paged' => $i ) ), admin_url( 'admin.php' ) );
			printf(
				'<a class="%1$s" href="%2$s">%3$d</a>',
				esc_attr( $i === absint( $args['paged'] ) ? 'active' : '' ),
				esc_url( $url ),
				absint( $i )
			);
		}

		echo '</div>';
	}

	/**
	 * Renders incomplete row actions.
	 *
	 * @param object $row Row.
	 * @return void
	 */
	private function render_incomplete_actions( $row ) {
		$whatsapp = $this->get_whatsapp_url( $row->phone );
		$email    = sanitize_email( $row->email );
		$address  = isset( $row->address ) ? sanitize_textarea_field( $row->address ) : '';
		$map_url  = $address ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $address ) : 'https://www.google.com/maps';

		echo '<div class="bos-incomplete-actions">';
		if ( $whatsapp ) {
			printf( '<a class="bos-action-icon bos-action-whatsapp" href="%1$s" target="_blank" rel="noopener noreferrer" title="%2$s" aria-label="%2$s">%3$s</a>', esc_url( $whatsapp ), esc_attr__( 'WhatsApp', 'borbila-safeorder' ), $this->get_action_icon( 'whatsapp' ) );
		}
		printf( '<a class="bos-action-icon bos-action-location" href="%1$s" target="_blank" rel="noopener noreferrer" title="%2$s" aria-label="%2$s">%3$s</a>', esc_url( $map_url ), esc_attr__( 'Open map', 'borbila-safeorder' ), $this->get_action_icon( 'map' ) );
		if ( $email ) {
			printf( '<a class="bos-action-icon bos-action-email" href="mailto:%1$s" title="%2$s" aria-label="%2$s">%3$s</a>', esc_attr( $email ), esc_attr__( 'Email', 'borbila-safeorder' ), $this->get_action_icon( 'email' ) );
		}
		$this->render_icon_action_link( $row->id, 'recovered', __( 'Mark as completed', 'borbila-safeorder' ), 'dashicons-yes', 'bos-action-complete' );
		$this->render_icon_action_link( $row->id, 'delete', __( 'Delete', 'borbila-safeorder' ), 'dashicons-trash', 'bos-action-delete' );
		echo '</div>';
	}

	/**
	 * Gets static SVG markup for action icons.
	 *
	 * @param string $icon Icon key.
	 * @return string
	 */
	private function get_action_icon( $icon ) {
		if ( 'whatsapp' === $icon ) {
			return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20.52 3.48A11.88 11.88 0 0 0 12.06 0C5.45 0 .07 5.37.07 11.98c0 2.11.55 4.17 1.6 5.99L0 24l6.18-1.62a11.96 11.96 0 0 0 5.88 1.5h.01c6.6 0 11.98-5.37 11.98-11.98 0-3.2-1.25-6.21-3.53-8.42ZM12.07 21.85h-.01a9.94 9.94 0 0 1-5.07-1.39l-.36-.21-3.67.96.98-3.58-.23-.37a9.92 9.92 0 1 1 8.36 4.59Zm5.44-7.43c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.16-.17.2-.35.22-.65.08-.3-.15-1.25-.46-2.39-1.47-.88-.79-1.48-1.76-1.65-2.06-.17-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.67-1.62-.92-2.22-.24-.58-.49-.5-.67-.51h-.57c-.2 0-.52.07-.79.37-.27.3-1.04 1.01-1.04 2.47s1.06 2.87 1.21 3.07c.15.2 2.09 3.19 5.06 4.47.71.31 1.26.49 1.69.63.71.23 1.36.2 1.87.12.57-.08 1.76-.72 2.01-1.42.25-.7.25-1.3.17-1.42-.07-.12-.27-.2-.57-.35Z"/></svg>';
		}

		if ( 'email' === $icon ) {
			return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 5h18a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Zm9 8.2L3.8 7H3v.4l9 6.8 9-6.8V7h-.8L12 13.2Z"/></svg>';
		}

		return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 2a7 7 0 0 0-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 0 0-7-7Zm0 9.5A2.5 2.5 0 1 1 12 6a2.5 2.5 0 0 1 0 5.5Z"/></svg>';
	}

	/**
	 * Renders an icon row action link.
	 *
	 * @param int    $id    Row ID.
	 * @param string $do    Row action.
	 * @param string $label Accessible label.
	 * @param string $icon  Dashicon class.
	 * @param string $class Extra class.
	 * @return void
	 */
	private function render_icon_action_link( $id, $do, $label, $icon, $class ) {
		$url = add_query_arg(
			array(
				'action' => 'bos_incomplete_action',
				'id'     => absint( $id ),
				'bos_do' => sanitize_key( $do ),
			),
			admin_url( 'admin-post.php' )
		);

		printf(
			'<a class="bos-action-icon %1$s" href="%2$s" title="%3$s"><span class="dashicons %4$s"></span></a>',
			esc_attr( $class ),
			esc_url( wp_nonce_url( $url, 'bos_incomplete_action_' . absint( $id ) ) ),
			esc_attr( $label ),
			esc_attr( $icon )
		);
	}

	/**
	 * Renders customer name and email.
	 *
	 * @param object $row Row.
	 * @return void
	 */
	private function render_customer_cell( $row ) {
		printf(
			'<strong>%1$s</strong>%2$s',
			esc_html( $this->get_row_customer_name( $row ) ),
			$row->email ? '<span>' . esc_html( $row->email ) . '</span>' : ''
		);
	}

	/**
	 * Gets the best customer name for a row.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	private function get_row_customer_name( $row ) {
		$name = isset( $row->customer_name ) ? sanitize_text_field( $row->customer_name ) : '';

		return $name ? $name : __( 'Guest Customer', 'borbila-safeorder' );
	}

	/**
	 * Gets the best address for a row.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	private function get_row_address( $row ) {
		$address = isset( $row->address ) ? sanitize_textarea_field( $row->address ) : '';

		return $address ? $address : __( 'Not provided', 'borbila-safeorder' );
	}

	/**
	 * Renders product details control.
	 *
	 * @param object $row Row.
	 * @return void
	 */
	private function render_product_button( $row ) {
		$items = BOS_Cart_Snapshot::format_items( $row->cart_data );
		$url   = $this->get_first_product_url( $row->cart_data );

		if ( ! $items ) {
			echo '<span class="bos-product-empty">' . esc_html__( 'No items', 'borbila-safeorder' ) . '</span>';
			return;
		}

		if ( ! $url ) {
			printf(
				'<span class="bos-product-view" title="%1$s">%2$s</span>',
				esc_attr( $items ),
				esc_html__( 'View Product', 'borbila-safeorder' )
			);
			return;
		}

		printf(
			'<a class="bos-product-view" href="%1$s" target="_blank" rel="noopener noreferrer" title="%2$s">%3$s</a>',
			esc_url( $url ),
			esc_attr( $items ),
			esc_html__( 'View Product', 'borbila-safeorder' )
		);
	}

	/**
	 * Gets the first product URL from stored cart data.
	 *
	 * @param string $json Stored cart JSON.
	 * @return string
	 */
	private function get_first_product_url( $json ) {
		$data  = BOS_Cart_Snapshot::decode( $json );
		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();

		foreach ( $items as $item ) {
			$product_id   = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
			$variation_id = isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0;
			$url          = $variation_id ? get_permalink( $variation_id ) : '';

			if ( ! $url && $product_id ) {
				$url = get_permalink( $product_id );
			}

			if ( $url ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * Renders status badge with customer-facing labels.
	 *
	 * @param string $status Status.
	 * @return void
	 */
	private function render_incomplete_status_badge( $status ) {
		$label = 'recovered' === $status ? __( 'Completed', 'borbila-safeorder' ) : __( 'Incomplete', 'borbila-safeorder' );

		if ( 'contacted' === $status ) {
			$label = __( 'Contacted', 'borbila-safeorder' );
		} elseif ( 'expired' === $status ) {
			$label = __( 'Expired', 'borbila-safeorder' );
		}

		printf(
			'<span class="bos-incomplete-status bos-incomplete-status-%1$s">%2$s</span>',
			esc_attr( sanitize_html_class( $status ) ),
			esc_html( $label )
		);
	}

	/**
	 * Counts incomplete rows by status.
	 *
	 * @param array $statuses Statuses.
	 * @return int
	 */
	private function count_incomplete_statuses( $statuses ) {
		global $wpdb;

		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );

		if ( empty( $statuses ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . BOS_Incomplete_Orders::table_name() . " WHERE status IN ({$placeholders})", $statuses ) );
	}

	/**
	 * Formats a date as relative time.
	 *
	 * @param string $mysql_date MySQL datetime.
	 * @return string
	 */
	private function format_time_ago( $mysql_date ) {
		$time = strtotime( $mysql_date );

		if ( ! $time ) {
			return '';
		}

		return sprintf(
			/* translators: %s: human-readable time difference. */
			__( '%s ago', 'borbila-safeorder' ),
			human_time_diff( $time, current_time( 'timestamp' ) )
		);
	}

	/**
	 * Gets WhatsApp URL for a phone number.
	 *
	 * @param string $phone Phone.
	 * @return string
	 */
	private function get_whatsapp_url( $phone ) {
		$phone = BOS_Fraud::normalize_phone( $phone );

		if ( ! $phone ) {
			return '';
		}

		return 'https://wa.me/88' . rawurlencode( $phone );
	}

	/**
	 * Renders a row action link.
	 *
	 * @param string $action Admin-post action.
	 * @param int    $id     Row ID.
	 * @param string $do     Row action.
	 * @param string $label  Label.
	 * @param string $nonce  Nonce action.
	 * @param string $class  Extra class.
	 * @return void
	 */
	private function render_action_link( $action, $id, $do, $label, $nonce, $class = '' ) {
		$url = add_query_arg(
			array(
				'action' => sanitize_key( $action ),
				'id'     => absint( $id ),
				'bos_do' => sanitize_key( $do ),
			),
			admin_url( 'admin-post.php' )
		);

		printf(
			'<a class="button %1$s" href="%2$s">%3$s</a>',
			esc_attr( $class ),
			esc_url( wp_nonce_url( $url, $nonce ) ),
			esc_html( $label )
		);
	}

	/**
	 * Renders status badge.
	 *
	 * @param string $status Status.
	 * @return void
	 */
	private function render_status_badge( $status ) {
		printf(
			'<span class="bos-status bos-status-%1$s">%2$s</span>',
			esc_attr( sanitize_html_class( $status ) ),
			esc_html( ucwords( str_replace( '_', ' ', $status ) ) )
		);
	}

	/**
	 * Renders switch field.
	 *
	 * @param string $name    Name.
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
	 * Renders number field.
	 *
	 * @param string $name  Name.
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
	 * Renders decimal field.
	 *
	 * @param string $name  Name.
	 * @param string $label Label.
	 * @param mixed  $value Value.
	 * @return void
	 */
	private function render_decimal_field( $name, $label, $value ) {
		?>
		<label class="bos-field bos-field-inline">
			<span><?php echo esc_html( $label ); ?></span>
			<input type="number" name="<?php echo esc_attr( $name ); ?>" min="0" step="0.01" value="<?php echo esc_attr( wc_format_decimal( $value ) ); ?>" />
		</label>
		<?php
	}

	/**
	 * Gets table query args from request.
	 *
	 * @return array
	 */
	private function get_table_args() {
		return array(
			'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'date'     => isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '',
			'paged'    => isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1,
			'per_page' => 20,
		);
	}

	/**
	 * Verifies page access.
	 *
	 * @return void
	 */
	private function guard_page() {
		if ( ! BOS_Admin::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}
	}

	/**
	 * Verifies action access.
	 *
	 * @return void
	 */
	private function guard_action() {
		if ( ! BOS_Settings::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage this data.', 'borbila-safeorder' ) );
		}
	}

	/**
	 * Redirects back to a Phase 2 page.
	 *
	 * @param string $page    Page slug.
	 * @param string $message Message.
	 * @param string $type    Type.
	 * @return void
	 */
	private function redirect_with_notice( $page, $message, $type = 'success' ) {
		$target_page = 'incomplete-orders' === $page ? 'bos-recovery' : 'bos-payment';

		$url = add_query_arg(
			array(
				'page'                => $target_page,
				'bos_recovery_notice' => rawurlencode( $message ),
				'bos_notice_type'     => 'error' === $type ? 'error' : 'success',
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Sanitizes integer setting.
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
	 * Sanitizes decimal setting.
	 *
	 * @param mixed $value Value.
	 * @param float $min   Minimum.
	 * @param float $max   Maximum.
	 * @return float
	 */
	private function sanitize_decimal( $value, $min, $max ) {
		$value = (float) wc_format_decimal( $value );
		$value = max( (float) $min, $value );

		return min( (float) $max, $value );
	}

	/**
	 * Sanitizes choice setting.
	 *
	 * @param mixed  $value   Value.
	 * @param array  $allowed Allowed values.
	 * @param string $default Default.
	 * @return string
	 */
	private function sanitize_choice( $value, $allowed, $default ) {
		$value = sanitize_key( $value );

		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	/**
	 * Sanitizes comma-separated IDs.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function sanitize_id_list( $value ) {
		$ids = array_filter( array_map( 'absint', explode( ',', (string) $value ) ) );

		return implode( ',', array_unique( $ids ) );
	}
}
