<?php
/**
 * Courier parcel integrations.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles courier settings, SteadFast order submission, and delivery status.
 */
class BSP_Courier_Manager {

	const OPTION_NAME           = 'bsp_courier_settings';
	const STEADFAST_BASE_URL    = 'https://portal.packzy.com/api/v1';
	const PATHAO_SANDBOX_URL    = 'https://courier-api-sandbox.pathao.com';
	const PATHAO_LIVE_URL       = 'https://api-hermes.pathao.com';
	const REDX_SANDBOX_URL      = 'https://sandbox.redx.com.bd/v1.0.0-beta';
	const REDX_LIVE_URL         = 'https://openapi.redx.com.bd/v1.0.0-beta';
	const META_PROVIDER         = '_bsp_courier_provider';
	const META_INVOICE          = '_bsp_steadfast_invoice';
	const META_CONSIGNMENT_ID   = '_bsp_steadfast_consignment_id';
	const META_TRACKING_CODE    = '_bsp_steadfast_tracking_code';
	const META_DELIVERY_STATUS  = '_bsp_steadfast_status';
	const META_SENT_AT          = '_bsp_steadfast_sent_at';
	const META_LAST_CHECKED_AT  = '_bsp_steadfast_last_checked_at';
	const META_PATHAO_ORDER_ID  = '_bsp_pathao_merchant_order_id';
	const META_PATHAO_CID       = '_bsp_pathao_consignment_id';
	const META_PATHAO_STATUS    = '_bsp_pathao_status';
	const META_PATHAO_FEE       = '_bsp_pathao_delivery_fee';
	const META_PATHAO_SENT_AT   = '_bsp_pathao_sent_at';
	const META_PATHAO_CHECKED_AT = '_bsp_pathao_last_checked_at';
	const META_REDX_INVOICE     = '_bsp_redx_merchant_invoice_id';
	const META_REDX_TRACKING_ID = '_bsp_redx_tracking_id';
	const META_REDX_STATUS      = '_bsp_redx_status';
	const META_REDX_CHARGE      = '_bsp_redx_charge';
	const META_REDX_SENT_AT     = '_bsp_redx_sent_at';
	const META_REDX_CHECKED_AT  = '_bsp_redx_last_checked_at';
	const META_REDX_AREA_ID     = '_bsp_redx_delivery_area_id';
	const META_REDX_AREA        = '_bsp_redx_delivery_area';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 42 );
		add_action( 'admin_enqueue_scripts', array( $this, 'localize_assets' ), 20 );
		add_action( 'admin_post_bsp_save_courier_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'wp_ajax_bsp_send_steadfast_order', array( $this, 'handle_send_steadfast_order' ) );
		add_action( 'wp_ajax_bsp_check_steadfast_status', array( $this, 'handle_check_steadfast_status' ) );
		add_action( 'wp_ajax_bsp_send_pathao_order', array( $this, 'handle_send_pathao_order' ) );
		add_action( 'wp_ajax_bsp_check_pathao_status', array( $this, 'handle_check_pathao_status' ) );
		add_action( 'wp_ajax_bsp_send_redx_order', array( $this, 'handle_send_redx_order' ) );
		add_action( 'wp_ajax_bsp_check_redx_status', array( $this, 'handle_check_redx_status' ) );

		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_legacy_order_column' ), 55 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_order_column' ), 55, 2 );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_hpos_order_column' ), 55 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_hpos_order_column' ), 55, 2 );
	}

	/**
	 * Registers 1 Click Courier submenu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			'bos-dashboard',
			__( '1 Click Courier', 'borbila-safeorder' ),
			__( '1 Click Courier', 'borbila-safeorder' ),
			BOS_Admin::capability(),
			'bos-courier-name',
			array( $this, 'render_page' ),
			3
		);
	}

	/**
	 * Localizes AJAX details for courier buttons.
	 *
	 * @return void
	 */
	public function localize_assets() {
		wp_localize_script(
			'bos-admin',
			'bspCourierParcel',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'bsp_courier_order_action' ),
				'strings' => array(
					'sending'  => __( 'Sending...', 'borbila-safeorder' ),
					'checking' => __( 'Checking...', 'borbila-safeorder' ),
					'failed'   => __( 'Courier request failed. Please try again.', 'borbila-safeorder' ),
				),
			)
		);
	}

	/**
	 * Default courier settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'steadfast_api_key'    => '',
			'steadfast_secret_key' => '',
			'pathao_environment'   => 'live',
			'pathao_client_id'     => '',
			'pathao_client_secret' => '',
			'pathao_username'      => '',
			'pathao_password'      => '',
			'pathao_store_id'      => '',
			'pathao_delivery_type' => 48,
			'pathao_item_type'     => 2,
			'pathao_item_weight'   => '0.5',
			'pathao_access_token'  => '',
			'pathao_refresh_token' => '',
			'pathao_token_expires' => 0,
			'redx_environment'     => 'live',
			'redx_access_token'    => '',
			'redx_area_mode'       => 'auto',
			'redx_delivery_area'   => '',
			'redx_delivery_area_id' => '',
			'redx_pickup_store_id' => '',
			'redx_parcel_weight'   => 500,
			'redx_item_category'   => 'WooCommerce',
			'redx_is_closed_box'   => 1,
		);
	}

	/**
	 * Gets courier settings.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$settings = get_option( self::OPTION_NAME, array() );

		return wp_parse_args( is_array( $settings ) ? $settings : array(), self::defaults() );
	}

	/**
	 * Renders 1 Click Courier page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! BOS_Admin::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}

		$tabs = array(
			'steadfast' => array(
				'label' => __( 'SteadFast', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-courier-name&tab=steadfast' ),
			),
			'pathao'    => array(
				'label' => __( 'Pathao', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-courier-name&tab=pathao' ),
			),
			'redx'      => array(
				'label' => __( 'RedX', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-courier-name&tab=redx' ),
			),
		);

		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'steadfast';
		$active = isset( $tabs[ $active ] ) ? $active : 'steadfast';

		?>
		<div class="wrap bos-wrap">
			<?php BOS_Admin::render_header( __( '1 Click Courier', 'borbila-safeorder' ), __( 'Connect courier accounts and send WooCommerce orders to courier platforms.', 'borbila-safeorder' ) ); ?>
			<?php $this->render_notice(); ?>
			<?php BOS_Admin::render_section_tabs( $tabs, $active ); ?>
				<?php
				$active_module = array(
					'steadfast' => 'steadfast_courier',
					'pathao'    => 'pathao_courier',
					'redx'      => 'redx_courier',
				);

				if ( isset( $active_module[ $active ] ) && ! BOS_Settings::is_module_enabled( $active_module[ $active ] ) ) {
					BOS_Admin::render_disabled_tab_card( $active_module[ $active ], $tabs[ $active ]['label'] );
				} elseif ( 'steadfast' === $active ) {
					$this->render_steadfast_tab();
				} elseif ( 'pathao' === $active ) {
					$this->render_pathao_tab();
				} else {
					$this->render_redx_tab();
				}
				?>
			<?php BOS_Admin::close_section_tabs(); ?>
		</div>
		<?php
	}

	/**
	 * Renders settings saved notice.
	 *
	 * @return void
	 */
	private function render_notice() {
		if ( empty( $_GET['bsp_courier_notice'] ) ) {
			return;
		}

		$notice = sanitize_key( wp_unslash( $_GET['bsp_courier_notice'] ) );

		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Courier settings saved.', 'borbila-safeorder' ) . '</p></div>';
		}
	}

	/**
	 * Renders SteadFast settings tab.
	 *
	 * @return void
	 */
	private function render_steadfast_tab() {
		$settings   = self::get_settings();
		$configured = self::has_steadfast_credentials();
		?>
		<section class="bos-card">
			<div class="bos-card-head">
				<h2><?php esc_html_e( 'SteadFast Courier', 'borbila-safeorder' ); ?></h2>
				<?php BOS_Admin::render_module_toggle( 'steadfast_courier' ); ?>
			</div>
			<div class="bos-card-body">
				<?php if ( BOS_Admin::can_manage() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-settings-form bsp-courier-settings-form">
						<input type="hidden" name="action" value="bsp_save_courier_settings" />
						<input type="hidden" name="provider" value="steadfast" />
						<?php wp_nonce_field( 'bsp_save_courier_settings' ); ?>

						<label class="bos-field">
							<span><?php esc_html_e( 'SteadFast API Key', 'borbila-safeorder' ); ?></span>
							<input type="password" name="steadfast_api_key" value="<?php echo esc_attr( $settings['steadfast_api_key'] ); ?>" autocomplete="off" />
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'SteadFast Secret Key', 'borbila-safeorder' ); ?></span>
							<input type="password" name="steadfast_secret_key" value="<?php echo esc_attr( $settings['steadfast_secret_key'] ); ?>" autocomplete="off" />
						</label>

						<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Save SteadFast Keys', 'borbila-safeorder' ); ?></button>
					</form>
				<?php endif; ?>

				<div class="bsp-courier-status-panel">
					<span class="bsp-risk-badge <?php echo esc_attr( $configured ? 'bsp-risk-low' : 'bsp-risk-medium' ); ?>">
						<?php echo esc_html( $configured ? __( 'Connected', 'borbila-safeorder' ) : __( 'API keys required', 'borbila-safeorder' ) ); ?>
					</span>
					<p><?php esc_html_e( 'After saving keys, WooCommerce Orders will show a Send SteadFast button. Successful submissions save consignment ID, tracking code, invoice, and delivery status.', 'borbila-safeorder' ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Renders Pathao settings tab.
	 *
	 * @return void
	 */
	private function render_pathao_tab() {
		$settings   = self::get_settings();
		$configured = self::has_pathao_credentials();
		?>
		<section class="bos-card">
			<div class="bos-card-head">
				<h2><?php esc_html_e( 'Pathao Courier', 'borbila-safeorder' ); ?></h2>
				<?php BOS_Admin::render_module_toggle( 'pathao_courier' ); ?>
			</div>
			<div class="bos-card-body">
				<?php if ( BOS_Admin::can_manage() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-settings-form bsp-courier-settings-form">
						<input type="hidden" name="action" value="bsp_save_courier_settings" />
						<input type="hidden" name="provider" value="pathao" />
						<?php wp_nonce_field( 'bsp_save_courier_settings' ); ?>

						<label class="bos-field">
							<span><?php esc_html_e( 'Environment', 'borbila-safeorder' ); ?></span>
							<select name="pathao_environment">
								<option value="live" <?php selected( $settings['pathao_environment'], 'live' ); ?>><?php esc_html_e( 'Live / Production', 'borbila-safeorder' ); ?></option>
								<option value="sandbox" <?php selected( $settings['pathao_environment'], 'sandbox' ); ?>><?php esc_html_e( 'Sandbox / Test', 'borbila-safeorder' ); ?></option>
							</select>
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'Pathao Client ID', 'borbila-safeorder' ); ?></span>
							<input type="text" name="pathao_client_id" value="<?php echo esc_attr( $settings['pathao_client_id'] ); ?>" autocomplete="off" />
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'Pathao Client Secret', 'borbila-safeorder' ); ?></span>
							<input type="password" name="pathao_client_secret" value="<?php echo esc_attr( $settings['pathao_client_secret'] ); ?>" autocomplete="off" />
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'Pathao Login Email', 'borbila-safeorder' ); ?></span>
							<input type="email" name="pathao_username" value="<?php echo esc_attr( $settings['pathao_username'] ); ?>" autocomplete="off" />
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'Pathao Login Password', 'borbila-safeorder' ); ?></span>
							<input type="password" name="pathao_password" value="<?php echo esc_attr( $settings['pathao_password'] ); ?>" autocomplete="off" />
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'Pathao Store ID', 'borbila-safeorder' ); ?></span>
							<input type="number" min="1" step="1" name="pathao_store_id" value="<?php echo esc_attr( $settings['pathao_store_id'] ); ?>" />
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'Delivery Type', 'borbila-safeorder' ); ?></span>
							<select name="pathao_delivery_type">
								<option value="48" <?php selected( (int) $settings['pathao_delivery_type'], 48 ); ?>><?php esc_html_e( 'Normal Delivery', 'borbila-safeorder' ); ?></option>
								<option value="12" <?php selected( (int) $settings['pathao_delivery_type'], 12 ); ?>><?php esc_html_e( 'On Demand Delivery', 'borbila-safeorder' ); ?></option>
							</select>
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'Item Type', 'borbila-safeorder' ); ?></span>
							<select name="pathao_item_type">
								<option value="2" <?php selected( (int) $settings['pathao_item_type'], 2 ); ?>><?php esc_html_e( 'Parcel', 'borbila-safeorder' ); ?></option>
								<option value="1" <?php selected( (int) $settings['pathao_item_type'], 1 ); ?>><?php esc_html_e( 'Document', 'borbila-safeorder' ); ?></option>
							</select>
						</label>

						<label class="bos-field">
							<span><?php esc_html_e( 'Default Item Weight (KG)', 'borbila-safeorder' ); ?></span>
							<input type="number" min="0.5" max="10" step="0.1" name="pathao_item_weight" value="<?php echo esc_attr( $settings['pathao_item_weight'] ); ?>" />
						</label>

						<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Save Pathao Settings', 'borbila-safeorder' ); ?></button>
					</form>
				<?php endif; ?>

				<div class="bsp-courier-status-panel">
					<span class="bsp-risk-badge <?php echo esc_attr( $configured ? 'bsp-risk-low' : 'bsp-risk-medium' ); ?>">
						<?php echo esc_html( $configured ? __( 'Connected', 'borbila-safeorder' ) : __( 'Credentials required', 'borbila-safeorder' ) ); ?>
					</span>
					<p><?php esc_html_e( 'After saving Pathao credentials, WooCommerce Orders will show a Send Pathao button. The plugin issues and refreshes OAuth tokens automatically.', 'borbila-safeorder' ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Renders RedX settings tab.
	 *
	 * @return void
	 */
	private function render_redx_tab() {
		$settings   = self::get_settings();
		$configured = self::has_redx_credentials();
		?>
		<section class="bos-card">
			<div class="bos-card-head">
				<h2><?php esc_html_e( 'RedX Courier', 'borbila-safeorder' ); ?></h2>
				<?php BOS_Admin::render_module_toggle( 'redx_courier' ); ?>
			</div>
			<div class="bos-card-body">
				<?php if ( BOS_Admin::can_manage() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-settings-form bsp-courier-settings-form">
						<input type="hidden" name="action" value="bsp_save_courier_settings" />
						<input type="hidden" name="provider" value="redx" />
						<input type="hidden" name="redx_environment" value="<?php echo esc_attr( $settings['redx_environment'] ); ?>" />
						<input type="hidden" name="redx_area_mode" value="auto" />
						<input type="hidden" name="redx_delivery_area_id" value="<?php echo esc_attr( $settings['redx_delivery_area_id'] ); ?>" />
						<input type="hidden" name="redx_delivery_area" value="<?php echo esc_attr( $settings['redx_delivery_area'] ); ?>" />
						<input type="hidden" name="redx_pickup_store_id" value="<?php echo esc_attr( $settings['redx_pickup_store_id'] ); ?>" />
						<input type="hidden" name="redx_parcel_weight" value="<?php echo esc_attr( absint( $settings['redx_parcel_weight'] ) ); ?>" />
						<input type="hidden" name="redx_item_category" value="<?php echo esc_attr( $settings['redx_item_category'] ); ?>" />
						<input type="hidden" name="redx_is_closed_box" value="1" />
						<?php wp_nonce_field( 'bsp_save_courier_settings' ); ?>

						<label class="bos-field">
							<span><?php esc_html_e( 'RedX API Access Token', 'borbila-safeorder' ); ?></span>
							<input type="password" name="redx_access_token" value="<?php echo esc_attr( $settings['redx_access_token'] ); ?>" placeholder="<?php esc_attr_e( 'Paste token only, without Bearer', 'borbila-safeorder' ); ?>" autocomplete="off" />
						</label>

						<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Save RedX Settings', 'borbila-safeorder' ); ?></button>
					</form>
				<?php endif; ?>

				<div class="bsp-courier-status-panel">
					<span class="bsp-risk-badge <?php echo esc_attr( $configured ? 'bsp-risk-low' : 'bsp-risk-medium' ); ?>">
						<?php echo esc_html( $configured ? __( 'Connected', 'borbila-safeorder' ) : __( 'Access token required', 'borbila-safeorder' ) ); ?>
					</span>
					<p><?php esc_html_e( 'After saving RedX token, WooCommerce Orders will show a Send RedX button. Auto mode looks up the delivery area from each order address, then uses fallback area if needed.', 'borbila-safeorder' ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Renders courier placeholder tab.
	 *
	 * @param string $name Courier name.
	 * @return void
	 */
	private function render_placeholder_tab( $name ) {
		?>
		<section class="bos-card">
			<div class="bos-card-head">
				<h2><?php echo esc_html( $name ); ?></h2>
				<?php BOS_Admin::render_module_toggle( 'redx_courier' ); ?>
			</div>
			<div class="bos-card-body">
				<p class="bos-empty"><?php esc_html_e( 'This courier tab is prepared for future integration.', 'borbila-safeorder' ); ?></p>
			</div>
		</section>
		<?php
	}

	/**
	 * Saves courier settings.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		check_admin_referer( 'bsp_save_courier_settings' );

		if ( ! BOS_Admin::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage courier settings.', 'borbila-safeorder' ) );
		}

		$settings = self::get_settings();
		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'steadfast';

		if ( 'steadfast' === $provider ) {
			$settings['steadfast_api_key']    = isset( $_POST['steadfast_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['steadfast_api_key'] ) ) : '';
			$settings['steadfast_secret_key'] = isset( $_POST['steadfast_secret_key'] ) ? sanitize_text_field( wp_unslash( $_POST['steadfast_secret_key'] ) ) : '';
		} elseif ( 'pathao' === $provider ) {
			$environment = isset( $_POST['pathao_environment'] ) ? sanitize_key( wp_unslash( $_POST['pathao_environment'] ) ) : 'live';
			$environment = in_array( $environment, array( 'live', 'sandbox' ), true ) ? $environment : 'live';
			$weight      = isset( $_POST['pathao_item_weight'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['pathao_item_weight'] ) ) : 0.5;

			$settings['pathao_environment']   = $environment;
			$settings['pathao_client_id']     = isset( $_POST['pathao_client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['pathao_client_id'] ) ) : '';
			$settings['pathao_client_secret'] = isset( $_POST['pathao_client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['pathao_client_secret'] ) ) : '';
			$settings['pathao_username']      = isset( $_POST['pathao_username'] ) ? sanitize_email( wp_unslash( $_POST['pathao_username'] ) ) : '';
			$settings['pathao_password']      = isset( $_POST['pathao_password'] ) ? sanitize_text_field( wp_unslash( $_POST['pathao_password'] ) ) : '';
			$settings['pathao_store_id']      = isset( $_POST['pathao_store_id'] ) ? absint( wp_unslash( $_POST['pathao_store_id'] ) ) : 0;
			$settings['pathao_delivery_type'] = isset( $_POST['pathao_delivery_type'] ) && 12 === absint( wp_unslash( $_POST['pathao_delivery_type'] ) ) ? 12 : 48;
			$settings['pathao_item_type']     = isset( $_POST['pathao_item_type'] ) && 1 === absint( wp_unslash( $_POST['pathao_item_type'] ) ) ? 1 : 2;
			$settings['pathao_item_weight']   = (string) min( 10, max( 0.5, $weight ) );
			$settings['pathao_access_token']  = '';
			$settings['pathao_refresh_token'] = '';
			$settings['pathao_token_expires'] = 0;
		} elseif ( 'redx' === $provider ) {
			$environment = isset( $_POST['redx_environment'] ) ? sanitize_key( wp_unslash( $_POST['redx_environment'] ) ) : 'live';
			$environment = in_array( $environment, array( 'live', 'sandbox' ), true ) ? $environment : 'live';
			$area_mode   = isset( $_POST['redx_area_mode'] ) ? sanitize_key( wp_unslash( $_POST['redx_area_mode'] ) ) : 'auto';
			$area_mode   = in_array( $area_mode, array( 'auto', 'default' ), true ) ? $area_mode : 'auto';
			$token       = isset( $_POST['redx_access_token'] ) ? sanitize_text_field( wp_unslash( $_POST['redx_access_token'] ) ) : '';
			$token       = preg_replace( '/^Bearer\\s+/i', '', $token );

			$settings['redx_environment']      = $environment;
			$settings['redx_access_token']     = sanitize_text_field( $token );
			$settings['redx_area_mode']        = $area_mode;
			$settings['redx_delivery_area_id'] = isset( $_POST['redx_delivery_area_id'] ) ? absint( wp_unslash( $_POST['redx_delivery_area_id'] ) ) : 0;
			$settings['redx_delivery_area']    = isset( $_POST['redx_delivery_area'] ) ? sanitize_text_field( wp_unslash( $_POST['redx_delivery_area'] ) ) : '';
			$settings['redx_pickup_store_id']  = isset( $_POST['redx_pickup_store_id'] ) ? absint( wp_unslash( $_POST['redx_pickup_store_id'] ) ) : 0;
			$settings['redx_parcel_weight']    = isset( $_POST['redx_parcel_weight'] ) ? max( 1, absint( wp_unslash( $_POST['redx_parcel_weight'] ) ) ) : 500;
			$settings['redx_item_category']    = isset( $_POST['redx_item_category'] ) ? sanitize_text_field( wp_unslash( $_POST['redx_item_category'] ) ) : 'WooCommerce';
			$settings['redx_is_closed_box']    = isset( $_POST['redx_is_closed_box'] ) ? 1 : 0;
		}

		update_option( self::OPTION_NAME, $settings, false );
		wp_safe_redirect( admin_url( 'admin.php?page=bos-courier-name&tab=' . $provider . '&bsp_courier_notice=saved' ) );
		exit;
	}

	/**
	 * Adds legacy order column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_legacy_order_column( $columns ) {
		return $this->insert_order_column( $columns );
	}

	/**
	 * Adds HPOS order column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_hpos_order_column( $columns ) {
		return $this->insert_order_column( $columns );
	}

	/**
	 * Inserts courier column after fraud check when possible.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	private function insert_order_column( $columns ) {
		$new_columns = array();

		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;

			if ( 'bos_fraud' === $key ) {
				$new_columns['bsp_courier_parcel'] = __( 'Courier', 'borbila-safeorder' );
			}
		}

		if ( ! isset( $new_columns['bsp_courier_parcel'] ) ) {
			$new_columns['bsp_courier_parcel'] = __( 'Courier', 'borbila-safeorder' );
		}

		return $new_columns;
	}

	/**
	 * Renders legacy order column.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_legacy_order_column( $column, $post_id ) {
		if ( 'bsp_courier_parcel' !== $column ) {
			return;
		}

		$this->render_order_column( wc_get_order( $post_id ) );
	}

	/**
	 * Renders HPOS order column.
	 *
	 * @param string   $column Column.
	 * @param WC_Order $order  Order.
	 * @return void
	 */
	public function render_hpos_order_column( $column, $order ) {
		if ( 'bsp_courier_parcel' !== $column ) {
			return;
		}

		$this->render_order_column( $order );
	}

	/**
	 * Renders courier controls in order list.
	 *
	 * @param WC_Order|false $order Order.
	 * @return void
	 */
	private function render_order_column( $order ) {
		if ( ! $order instanceof WC_Order ) {
			echo '<span class="bos-muted">&mdash;</span>';
			return;
		}

		echo '<div class="bsp-courier-order-wrap">';
		echo '<div class="bsp-courier-order-result" aria-live="polite">';
		$this->render_order_status_markup( $order );
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Renders current courier status/actions.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function render_order_status_markup( $order ) {
		$provider = sanitize_key( $order->get_meta( self::META_PROVIDER, true ) );

		if ( 'redx' === $provider || $order->get_meta( self::META_REDX_TRACKING_ID, true ) ) {
			$this->render_redx_order_status( $order );
			return;
		}

		if ( 'pathao' === $provider || $order->get_meta( self::META_PATHAO_CID, true ) ) {
			$this->render_pathao_order_status( $order );
			return;
		}

		if ( 'steadfast' === $provider || $order->get_meta( self::META_TRACKING_CODE, true ) || $order->get_meta( self::META_CONSIGNMENT_ID, true ) ) {
			$this->render_steadfast_order_status( $order );
			return;
		}

		$has_steadfast = BOS_Settings::is_module_enabled( 'steadfast_courier' ) && self::has_steadfast_credentials();
		$has_pathao    = BOS_Settings::is_module_enabled( 'pathao_courier' ) && self::has_pathao_credentials();
		$has_redx      = BOS_Settings::is_module_enabled( 'redx_courier' ) && self::has_redx_credentials();

		if ( ! $has_steadfast && ! $has_pathao && ! $has_redx ) {
			printf(
				'<a class="button button-small" href="%1$s">%2$s</a>',
				esc_url( admin_url( 'admin.php?page=bos-courier-name' ) ),
				esc_html__( 'Set API', 'borbila-safeorder' )
			);
			return;
		}

		echo '<div class="bsp-courier-provider-actions">';
		if ( $has_steadfast ) {
			$this->render_courier_button( $order, 'bsp_send_steadfast_order', __( 'Send SteadFast', 'borbila-safeorder' ) );
		}
		if ( $has_pathao ) {
			$this->render_courier_button( $order, 'bsp_send_pathao_order', __( 'Send Pathao', 'borbila-safeorder' ) );
		}
		if ( $has_redx ) {
			$this->render_courier_button( $order, 'bsp_send_redx_order', __( 'Send RedX', 'borbila-safeorder' ) );
		}
		echo '</div>';
	}

	/**
	 * Renders SteadFast order status.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function render_steadfast_order_status( $order ) {
		$tracking = $order->get_meta( self::META_TRACKING_CODE, true );
		$status   = $order->get_meta( self::META_DELIVERY_STATUS, true );
		$invoice  = $this->get_invoice( $order );

		if ( $tracking || $status ) {
			printf(
				'<div class="bsp-courier-progress"><strong>%1$s</strong><span>%2$s</span><small>%3$s</small></div>',
				esc_html( $this->format_delivery_status( $status ? $status : __( 'Submitted', 'borbila-safeorder' ) ) ),
				esc_html( $tracking ? $tracking : $invoice ),
				esc_html__( 'SteadFast', 'borbila-safeorder' )
			);
			if ( BOS_Settings::is_module_enabled( 'steadfast_courier' ) ) {
				$this->render_courier_button( $order, 'bsp_check_steadfast_status', __( 'Check Status', 'borbila-safeorder' ) );
			}
			return;
		}

		if ( BOS_Settings::is_module_enabled( 'steadfast_courier' ) ) {
			$this->render_courier_button( $order, 'bsp_send_steadfast_order', __( 'Send SteadFast', 'borbila-safeorder' ) );
		}
	}

	/**
	 * Renders Pathao order status.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function render_pathao_order_status( $order ) {
		$consignment_id = $order->get_meta( self::META_PATHAO_CID, true );
		$status         = $order->get_meta( self::META_PATHAO_STATUS, true );
		$order_id       = $this->get_pathao_merchant_order_id( $order );

		if ( $consignment_id || $status ) {
			printf(
				'<div class="bsp-courier-progress bsp-courier-progress-pathao"><strong>%1$s</strong><span>%2$s</span><small>%3$s</small></div>',
				esc_html( $this->format_delivery_status( $status ? $status : __( 'Submitted', 'borbila-safeorder' ) ) ),
				esc_html( $consignment_id ? $consignment_id : $order_id ),
				esc_html__( 'Pathao', 'borbila-safeorder' )
			);
			if ( BOS_Settings::is_module_enabled( 'pathao_courier' ) ) {
				$this->render_courier_button( $order, 'bsp_check_pathao_status', __( 'Check Status', 'borbila-safeorder' ) );
			}
			return;
		}

		if ( BOS_Settings::is_module_enabled( 'pathao_courier' ) ) {
			$this->render_courier_button( $order, 'bsp_send_pathao_order', __( 'Send Pathao', 'borbila-safeorder' ) );
		}
	}

	/**
	 * Renders RedX order status.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function render_redx_order_status( $order ) {
		$tracking_id = $order->get_meta( self::META_REDX_TRACKING_ID, true );
		$status      = $order->get_meta( self::META_REDX_STATUS, true );
		$invoice     = $this->get_redx_invoice_id( $order );

		if ( $tracking_id || $status ) {
			printf(
				'<div class="bsp-courier-progress bsp-courier-progress-redx"><strong>%1$s</strong><span>%2$s</span><small>%3$s</small></div>',
				esc_html( $this->format_delivery_status( $status ? $status : __( 'Submitted', 'borbila-safeorder' ) ) ),
				esc_html( $tracking_id ? $tracking_id : $invoice ),
				esc_html__( 'RedX', 'borbila-safeorder' )
			);
			if ( BOS_Settings::is_module_enabled( 'redx_courier' ) ) {
				$this->render_courier_button( $order, 'bsp_check_redx_status', __( 'Check Status', 'borbila-safeorder' ) );
			}
			return;
		}

		if ( BOS_Settings::is_module_enabled( 'redx_courier' ) ) {
			$this->render_courier_button( $order, 'bsp_send_redx_order', __( 'Send RedX', 'borbila-safeorder' ) );
		}
	}

	/**
	 * Renders courier AJAX button.
	 *
	 * @param WC_Order $order       Order.
	 * @param string   $ajax_action AJAX action.
	 * @param string   $label       Label.
	 * @return void
	 */
	private function render_courier_button( $order, $ajax_action, $label ) {
		?>
		<button
			type="button"
			class="button button-small bsp-courier-action-button"
			data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"
			data-ajax-action="<?php echo esc_attr( $ajax_action ); ?>"
		>
			<?php echo esc_html( $label ); ?>
		</button>
		<?php
	}

	/**
	 * Sends an order to SteadFast.
	 *
	 * @return void
	 */
	public function handle_send_steadfast_order() {
		$this->verify_ajax_request();

		$order = $this->get_ajax_order();
		$send  = $this->send_order_to_steadfast( $order );

		if ( is_wp_error( $send ) ) {
			wp_send_json_error( array( 'message' => $send->get_error_message() ), 400 );
		}

		ob_start();
		$this->render_order_status_markup( $order );
		wp_send_json_success(
			array(
				'html'    => ob_get_clean(),
				'message' => __( 'Order sent to SteadFast successfully.', 'borbila-safeorder' ),
			)
		);
	}

	/**
	 * Checks SteadFast delivery status.
	 *
	 * @return void
	 */
	public function handle_check_steadfast_status() {
		$this->verify_ajax_request();

		$order  = $this->get_ajax_order();
		$status = $this->check_steadfast_status( $order );

		if ( is_wp_error( $status ) ) {
			wp_send_json_error( array( 'message' => $status->get_error_message() ), 400 );
		}

		ob_start();
		$this->render_order_status_markup( $order );
		wp_send_json_success(
			array(
				'html'    => ob_get_clean(),
				'message' => __( 'SteadFast status updated.', 'borbila-safeorder' ),
			)
		);
	}

	/**
	 * Sends an order to Pathao.
	 *
	 * @return void
	 */
	public function handle_send_pathao_order() {
		$this->verify_ajax_request();

		$order = $this->get_ajax_order();
		$send  = $this->send_order_to_pathao( $order );

		if ( is_wp_error( $send ) ) {
			wp_send_json_error( array( 'message' => $send->get_error_message() ), 400 );
		}

		ob_start();
		$this->render_order_status_markup( $order );
		wp_send_json_success(
			array(
				'html'    => ob_get_clean(),
				'message' => __( 'Order sent to Pathao successfully.', 'borbila-safeorder' ),
			)
		);
	}

	/**
	 * Checks Pathao delivery status.
	 *
	 * @return void
	 */
	public function handle_check_pathao_status() {
		$this->verify_ajax_request();

		$order  = $this->get_ajax_order();
		$status = $this->check_pathao_status( $order );

		if ( is_wp_error( $status ) ) {
			wp_send_json_error( array( 'message' => $status->get_error_message() ), 400 );
		}

		ob_start();
		$this->render_order_status_markup( $order );
		wp_send_json_success(
			array(
				'html'    => ob_get_clean(),
				'message' => __( 'Pathao status updated.', 'borbila-safeorder' ),
			)
		);
	}

	/**
	 * Sends an order to RedX.
	 *
	 * @return void
	 */
	public function handle_send_redx_order() {
		$this->verify_ajax_request();

		$order = $this->get_ajax_order();
		$send  = $this->send_order_to_redx( $order );

		if ( is_wp_error( $send ) ) {
			wp_send_json_error( array( 'message' => $send->get_error_message() ), 400 );
		}

		ob_start();
		$this->render_order_status_markup( $order );
		wp_send_json_success(
			array(
				'html'    => ob_get_clean(),
				'message' => __( 'Order sent to RedX successfully.', 'borbila-safeorder' ),
			)
		);
	}

	/**
	 * Checks RedX delivery status.
	 *
	 * @return void
	 */
	public function handle_check_redx_status() {
		$this->verify_ajax_request();

		$order  = $this->get_ajax_order();
		$status = $this->check_redx_status( $order );

		if ( is_wp_error( $status ) ) {
			wp_send_json_error( array( 'message' => $status->get_error_message() ), 400 );
		}

		ob_start();
		$this->render_order_status_markup( $order );
		wp_send_json_success(
			array(
				'html'    => ob_get_clean(),
				'message' => __( 'RedX status updated.', 'borbila-safeorder' ),
			)
		);
	}

	/**
	 * Verifies AJAX nonce.
	 *
	 * @return void
	 */
	private function verify_ajax_request() {
		check_ajax_referer( 'bsp_courier_order_action', 'nonce' );
	}

	/**
	 * Gets AJAX order.
	 *
	 * @return WC_Order
	 */
	private function get_ajax_order() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		if ( ! current_user_can( 'edit_shop_order', $order_id ) && ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to manage this order courier.', 'borbila-safeorder' ) ), 403 );
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'borbila-safeorder' ) ), 404 );
		}

		return $order;
	}

	/**
	 * Sends order payload to SteadFast create_order endpoint.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function send_order_to_steadfast( $order ) {
		if ( ! BOS_Settings::is_module_enabled( 'steadfast_courier' ) ) {
			return new WP_Error( 'bsp_steadfast_disabled', __( 'SteadFast courier is disabled.', 'borbila-safeorder' ) );
		}

		if ( ! self::has_steadfast_credentials() ) {
			return new WP_Error( 'bsp_steadfast_missing_keys', __( 'Add SteadFast API Key and Secret Key from 1 Click Courier settings.', 'borbila-safeorder' ) );
		}

		if ( $order->get_meta( self::META_CONSIGNMENT_ID, true ) || $order->get_meta( self::META_TRACKING_CODE, true ) ) {
			return $this->check_steadfast_status( $order );
		}

		$payload = $this->build_steadfast_payload( $order );

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$response = wp_remote_post(
			self::STEADFAST_BASE_URL . '/create_order',
			array(
				'timeout'     => 30,
				'redirection' => 2,
				'headers'     => $this->get_steadfast_headers(),
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_steadfast_request_failed', $this->clean_transport_error( $response ) );
		}

		$data = $this->decode_response( $response );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$status_code = isset( $data['status'] ) ? absint( $data['status'] ) : absint( wp_remote_retrieve_response_code( $response ) );

		if ( 200 !== $status_code || empty( $data['consignment'] ) || ! is_array( $data['consignment'] ) ) {
			$message = ! empty( $data['message'] ) ? sanitize_text_field( $data['message'] ) : __( 'SteadFast did not accept this order.', 'borbila-safeorder' );

			return new WP_Error( 'bsp_steadfast_create_failed', $message );
		}

		$consignment = $data['consignment'];
		$order->update_meta_data( self::META_PROVIDER, 'steadfast' );
		$order->update_meta_data( self::META_INVOICE, $payload['invoice'] );
		$order->update_meta_data( self::META_CONSIGNMENT_ID, isset( $consignment['consignment_id'] ) ? sanitize_text_field( $consignment['consignment_id'] ) : '' );
		$order->update_meta_data( self::META_TRACKING_CODE, isset( $consignment['tracking_code'] ) ? sanitize_text_field( $consignment['tracking_code'] ) : '' );
		$order->update_meta_data( self::META_DELIVERY_STATUS, isset( $consignment['status'] ) ? sanitize_text_field( $consignment['status'] ) : 'submitted' );
		$order->update_meta_data( self::META_SENT_AT, current_time( 'mysql' ) );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: consignment ID, 2: tracking code. */
				__( 'Sent to SteadFast. Consignment ID: %1$s. Tracking Code: %2$s.', 'borbila-safeorder' ),
				isset( $consignment['consignment_id'] ) ? sanitize_text_field( $consignment['consignment_id'] ) : '',
				isset( $consignment['tracking_code'] ) ? sanitize_text_field( $consignment['tracking_code'] ) : ''
			)
		);

		return $data;
	}

	/**
	 * Checks SteadFast status by invoice.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function check_steadfast_status( $order ) {
		if ( ! BOS_Settings::is_module_enabled( 'steadfast_courier' ) ) {
			return new WP_Error( 'bsp_steadfast_disabled', __( 'SteadFast courier is disabled.', 'borbila-safeorder' ) );
		}

		if ( ! self::has_steadfast_credentials() ) {
			return new WP_Error( 'bsp_steadfast_missing_keys', __( 'Add SteadFast API Key and Secret Key from 1 Click Courier settings.', 'borbila-safeorder' ) );
		}

		$invoice = $this->get_invoice( $order );

		$response = wp_remote_get(
			self::STEADFAST_BASE_URL . '/status_by_invoice/' . rawurlencode( $invoice ),
			array(
				'timeout'     => 25,
				'redirection' => 2,
				'headers'     => $this->get_steadfast_headers(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_steadfast_status_failed', $this->clean_transport_error( $response ) );
		}

		$data = $this->decode_response( $response );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$status_code = isset( $data['status'] ) ? absint( $data['status'] ) : absint( wp_remote_retrieve_response_code( $response ) );

		if ( 200 !== $status_code || empty( $data['delivery_status'] ) ) {
			$message = ! empty( $data['message'] ) ? sanitize_text_field( $data['message'] ) : __( 'SteadFast status is not available yet.', 'borbila-safeorder' );

			return new WP_Error( 'bsp_steadfast_status_unavailable', $message );
		}

		$order->update_meta_data( self::META_PROVIDER, 'steadfast' );
		$order->update_meta_data( self::META_INVOICE, $invoice );
		$order->update_meta_data( self::META_DELIVERY_STATUS, sanitize_text_field( $data['delivery_status'] ) );
		$order->update_meta_data( self::META_LAST_CHECKED_AT, current_time( 'mysql' ) );
		$order->save();

		return $data;
	}

	/**
	 * Sends order payload to Pathao create order endpoint.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function send_order_to_pathao( $order ) {
		if ( ! BOS_Settings::is_module_enabled( 'pathao_courier' ) ) {
			return new WP_Error( 'bsp_pathao_disabled', __( 'Pathao courier is disabled.', 'borbila-safeorder' ) );
		}

		if ( ! self::has_pathao_credentials() ) {
			return new WP_Error( 'bsp_pathao_missing_keys', __( 'Add Pathao credentials and Store ID from 1 Click Courier settings.', 'borbila-safeorder' ) );
		}

		if ( $order->get_meta( self::META_PATHAO_CID, true ) ) {
			return $this->check_pathao_status( $order );
		}

		$payload = $this->build_pathao_payload( $order );

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$token = $this->get_pathao_access_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_post(
			$this->get_pathao_base_url() . '/aladdin/api/v1/orders',
			array(
				'timeout'     => 35,
				'redirection' => 2,
				'headers'     => $this->get_pathao_headers( $token ),
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_pathao_request_failed', $this->clean_transport_error( $response ) );
		}

		$data = $this->decode_response( $response );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$status_code   = isset( $data['code'] ) ? absint( $data['code'] ) : absint( wp_remote_retrieve_response_code( $response ) );
		$response_data = isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();

		if ( 200 !== $status_code || empty( $response_data['consignment_id'] ) ) {
			return new WP_Error( 'bsp_pathao_create_failed', $this->get_courier_api_message( $data, __( 'Pathao did not accept this order.', 'borbila-safeorder' ) ) );
		}

		$order->update_meta_data( self::META_PROVIDER, 'pathao' );
		$order->update_meta_data( self::META_PATHAO_ORDER_ID, $payload['merchant_order_id'] );
		$order->update_meta_data( self::META_PATHAO_CID, sanitize_text_field( $response_data['consignment_id'] ) );
		$order->update_meta_data( self::META_PATHAO_STATUS, isset( $response_data['order_status'] ) ? sanitize_text_field( $response_data['order_status'] ) : 'Pending' );
		$order->update_meta_data( self::META_PATHAO_FEE, isset( $response_data['delivery_fee'] ) ? wc_format_decimal( $response_data['delivery_fee'] ) : '' );
		$order->update_meta_data( self::META_PATHAO_SENT_AT, current_time( 'mysql' ) );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: consignment ID, 2: merchant order ID. */
				__( 'Sent to Pathao. Consignment ID: %1$s. Merchant Order ID: %2$s.', 'borbila-safeorder' ),
				sanitize_text_field( $response_data['consignment_id'] ),
				$payload['merchant_order_id']
			)
		);

		return $data;
	}

	/**
	 * Checks Pathao status by consignment ID.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function check_pathao_status( $order ) {
		if ( ! BOS_Settings::is_module_enabled( 'pathao_courier' ) ) {
			return new WP_Error( 'bsp_pathao_disabled', __( 'Pathao courier is disabled.', 'borbila-safeorder' ) );
		}

		if ( ! self::has_pathao_credentials() ) {
			return new WP_Error( 'bsp_pathao_missing_keys', __( 'Add Pathao credentials and Store ID from 1 Click Courier settings.', 'borbila-safeorder' ) );
		}

		$consignment_id = $order->get_meta( self::META_PATHAO_CID, true );

		if ( ! $consignment_id ) {
			return new WP_Error( 'bsp_pathao_missing_consignment', __( 'Pathao consignment ID is not available for this order.', 'borbila-safeorder' ) );
		}

		$token = $this->get_pathao_access_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			$this->get_pathao_base_url() . '/aladdin/api/v1/orders/' . rawurlencode( $consignment_id ) . '/info',
			array(
				'timeout'     => 25,
				'redirection' => 2,
				'headers'     => $this->get_pathao_headers( $token ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_pathao_status_failed', $this->clean_transport_error( $response ) );
		}

		$data = $this->decode_response( $response );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$status_code   = isset( $data['code'] ) ? absint( $data['code'] ) : absint( wp_remote_retrieve_response_code( $response ) );
		$response_data = isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
		$status        = '';

		if ( ! empty( $response_data['order_status_slug'] ) ) {
			$status = sanitize_text_field( $response_data['order_status_slug'] );
		} elseif ( ! empty( $response_data['order_status'] ) ) {
			$status = sanitize_text_field( $response_data['order_status'] );
		}

		if ( 200 !== $status_code || '' === $status ) {
			return new WP_Error( 'bsp_pathao_status_unavailable', $this->get_courier_api_message( $data, __( 'Pathao status is not available yet.', 'borbila-safeorder' ) ) );
		}

		$order->update_meta_data( self::META_PROVIDER, 'pathao' );
		$order->update_meta_data( self::META_PATHAO_STATUS, $status );
		$order->update_meta_data( self::META_PATHAO_CHECKED_AT, current_time( 'mysql' ) );
		$order->save();

		return $data;
	}

	/**
	 * Sends order payload to RedX create parcel endpoint.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function send_order_to_redx( $order ) {
		if ( ! BOS_Settings::is_module_enabled( 'redx_courier' ) ) {
			return new WP_Error( 'bsp_redx_disabled', __( 'RedX courier is disabled.', 'borbila-safeorder' ) );
		}

		if ( ! self::has_redx_credentials() ) {
			return new WP_Error( 'bsp_redx_missing_keys', __( 'Add RedX access token from 1 Click Courier settings.', 'borbila-safeorder' ) );
		}

		if ( $order->get_meta( self::META_REDX_TRACKING_ID, true ) ) {
			return $this->check_redx_status( $order );
		}

		$payload = $this->build_redx_payload( $order );

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$response = wp_remote_post(
			$this->get_redx_base_url() . '/parcel',
			array(
				'timeout'     => 35,
				'redirection' => 2,
				'headers'     => $this->get_redx_headers(),
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_redx_request_failed', $this->clean_transport_error( $response ) );
		}

		$data = $this->decode_response( $response );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$status_code = absint( wp_remote_retrieve_response_code( $response ) );
		$tracking_id = ! empty( $data['tracking_id'] ) ? sanitize_text_field( $data['tracking_id'] ) : '';

		if ( $status_code < 200 || $status_code >= 300 || '' === $tracking_id ) {
			return new WP_Error( 'bsp_redx_create_failed', $this->get_courier_api_message( $data, __( 'RedX did not accept this order.', 'borbila-safeorder' ) ) );
		}

		$order->update_meta_data( self::META_PROVIDER, 'redx' );
		$order->update_meta_data( self::META_REDX_INVOICE, $payload['merchant_invoice_id'] );
		$order->update_meta_data( self::META_REDX_TRACKING_ID, $tracking_id );
		$order->update_meta_data( self::META_REDX_STATUS, 'submitted' );
		$order->update_meta_data( self::META_REDX_AREA_ID, $payload['delivery_area_id'] );
		$order->update_meta_data( self::META_REDX_AREA, $payload['delivery_area'] );
		$order->update_meta_data( self::META_REDX_SENT_AT, current_time( 'mysql' ) );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: RedX tracking ID, 2: merchant invoice ID, 3: delivery area. */
				__( 'Sent to RedX. Tracking ID: %1$s. Merchant Invoice ID: %2$s. Delivery area: %3$s.', 'borbila-safeorder' ),
				$tracking_id,
				$payload['merchant_invoice_id'],
				$payload['delivery_area']
			)
		);

		return $data;
	}

	/**
	 * Checks RedX status by tracking ID.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function check_redx_status( $order ) {
		if ( ! BOS_Settings::is_module_enabled( 'redx_courier' ) ) {
			return new WP_Error( 'bsp_redx_disabled', __( 'RedX courier is disabled.', 'borbila-safeorder' ) );
		}

		if ( ! self::has_redx_credentials() ) {
			return new WP_Error( 'bsp_redx_missing_keys', __( 'Add RedX access token from 1 Click Courier settings.', 'borbila-safeorder' ) );
		}

		$tracking_id = $order->get_meta( self::META_REDX_TRACKING_ID, true );

		if ( ! $tracking_id ) {
			return new WP_Error( 'bsp_redx_missing_tracking', __( 'RedX tracking ID is not available for this order.', 'borbila-safeorder' ) );
		}

		$response = wp_remote_get(
			$this->get_redx_base_url() . '/parcel/info/' . rawurlencode( $tracking_id ),
			array(
				'timeout'     => 25,
				'redirection' => 2,
				'headers'     => $this->get_redx_headers(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_redx_status_failed', $this->clean_transport_error( $response ) );
		}

		$data = $this->decode_response( $response );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$status_code = absint( wp_remote_retrieve_response_code( $response ) );
		$parcel      = isset( $data['parcel'] ) && is_array( $data['parcel'] ) ? $data['parcel'] : array();
		$status      = ! empty( $parcel['status'] ) ? sanitize_text_field( $parcel['status'] ) : '';

		if ( $status_code < 200 || $status_code >= 300 || '' === $status ) {
			return new WP_Error( 'bsp_redx_status_unavailable', $this->get_courier_api_message( $data, __( 'RedX status is not available yet.', 'borbila-safeorder' ) ) );
		}

		$order->update_meta_data( self::META_PROVIDER, 'redx' );
		$order->update_meta_data( self::META_REDX_STATUS, $status );
		$order->update_meta_data( self::META_REDX_CHARGE, isset( $parcel['charge'] ) ? wc_format_decimal( $parcel['charge'] ) : '' );
		$order->update_meta_data( self::META_REDX_CHECKED_AT, current_time( 'mysql' ) );
		$order->save();

		return $data;
	}

	/**
	 * Builds SteadFast order payload.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function build_steadfast_payload( $order ) {
		$phone = BOS_Fraud::normalize_phone( $order->get_billing_phone() );

		if ( ! $phone ) {
			return new WP_Error( 'bsp_steadfast_invalid_phone', __( 'Order billing phone must be a valid 11 digit Bangladesh number.', 'borbila-safeorder' ) );
		}

		$name    = $this->get_recipient_name( $order );
		$address = $this->get_recipient_address( $order );

		if ( '' === $name || '' === $address ) {
			return new WP_Error( 'bsp_steadfast_missing_recipient', __( 'Order recipient name and address are required for SteadFast.', 'borbila-safeorder' ) );
		}

		return array(
			'invoice'           => $this->get_invoice( $order ),
			'recipient_name'    => $name,
			'recipient_phone'   => $phone,
			'recipient_email'   => sanitize_email( $order->get_billing_email() ),
			'recipient_address' => $address,
			'cod_amount'        => $this->get_cod_amount( $order ),
			'note'              => sprintf(
				/* translators: %s: order number. */
				__( 'WooCommerce order %s', 'borbila-safeorder' ),
				$order->get_order_number()
			),
			'item_description'  => $this->get_item_description( $order ),
			'total_lot'         => $this->get_total_lot( $order ),
			'delivery_type'     => 0,
		);
	}

	/**
	 * Builds Pathao order payload.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function build_pathao_payload( $order ) {
		$settings = self::get_settings();
		$phone    = BOS_Fraud::normalize_phone( $order->get_billing_phone() );

		if ( ! $phone ) {
			return new WP_Error( 'bsp_pathao_invalid_phone', __( 'Order billing phone must be a valid 11 digit Bangladesh number.', 'borbila-safeorder' ) );
		}

		$name    = $this->get_recipient_name( $order );
		$address = substr( $this->get_recipient_address( $order ), 0, 220 );

		if ( '' === $name || strlen( $address ) < 10 ) {
			return new WP_Error( 'bsp_pathao_missing_recipient', __( 'Order recipient name and address are required for Pathao.', 'borbila-safeorder' ) );
		}

		return array(
			'store_id'            => absint( $settings['pathao_store_id'] ),
			'merchant_order_id'   => $this->get_pathao_merchant_order_id( $order ),
			'recipient_name'      => $name,
			'recipient_phone'     => $phone,
			'recipient_address'   => $address,
			'delivery_type'       => 12 === absint( $settings['pathao_delivery_type'] ) ? 12 : 48,
			'item_type'           => 1 === absint( $settings['pathao_item_type'] ) ? 1 : 2,
			'special_instruction' => sprintf(
				/* translators: %s: order number. */
				__( 'WooCommerce order %s', 'borbila-safeorder' ),
				$order->get_order_number()
			),
			'item_quantity'       => $this->get_total_lot( $order ),
			'item_weight'         => (string) min( 10, max( 0.5, (float) $settings['pathao_item_weight'] ) ),
			'item_description'    => $this->get_item_description( $order ),
			'amount_to_collect'   => (int) round( $this->get_cod_amount( $order ) ),
		);
	}

	/**
	 * Builds RedX parcel payload.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function build_redx_payload( $order ) {
		$settings = self::get_settings();
		$phone    = BOS_Fraud::normalize_phone( $order->get_billing_phone() );

		if ( ! $phone ) {
			return new WP_Error( 'bsp_redx_invalid_phone', __( 'Order billing phone must be a valid 11 digit Bangladesh number.', 'borbila-safeorder' ) );
		}

		$name    = $this->get_recipient_name( $order );
		$address = substr( $this->get_recipient_address( $order ), 0, 250 );

		if ( '' === $name || '' === $address ) {
			return new WP_Error( 'bsp_redx_missing_recipient', __( 'Order recipient name and address are required for RedX.', 'borbila-safeorder' ) );
		}

		$area = $this->resolve_redx_area_for_order( $order );

		if ( is_wp_error( $area ) ) {
			return $area;
		}

		$cash_amount = (float) $this->get_cod_amount( $order );
		$order_total = (float) $order->get_total( 'edit' );
		$payload = array(
			'customer_name'           => $name,
			'customer_phone'          => $phone,
			'delivery_area'           => sanitize_text_field( $area['name'] ),
			'delivery_area_id'        => absint( $area['id'] ),
			'customer_address'        => $address,
			'merchant_invoice_id'     => $this->get_redx_invoice_id( $order ),
			'cash_collection_amount'  => (string) wc_format_decimal( $cash_amount, 0 ),
			'parcel_weight'           => max( 1, absint( $settings['redx_parcel_weight'] ) ),
			'instruction'             => sprintf(
				/* translators: %s: order number. */
				__( 'WooCommerce order %s', 'borbila-safeorder' ),
				$order->get_order_number()
			),
			'value'                   => (int) round( max( $cash_amount, $order_total ) ),
			'is_closed_box'           => ! empty( $settings['redx_is_closed_box'] ) ? 'yes' : 'no',
			'parcel_details_json'     => $this->get_redx_parcel_details( $order, $settings ),
		);

		if ( ! empty( $settings['redx_pickup_store_id'] ) ) {
			$payload['pickup_store_id'] = absint( $settings['redx_pickup_store_id'] );
		}

		return $payload;
	}

	/**
	 * Resolves RedX delivery area for an order.
	 *
	 * Auto mode searches RedX areas by order postcode first, then city/district text.
	 * Fallback area is used only when auto lookup fails or default mode is selected.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function resolve_redx_area_for_order( $order ) {
		$settings = self::get_settings();

		if ( 'default' !== $settings['redx_area_mode'] ) {
			$postcode = $this->get_order_postcode( $order );

			if ( '' !== $postcode ) {
				$area = $this->get_redx_area_by_postcode( $postcode, $this->get_recipient_address( $order ) );

				if ( ! is_wp_error( $area ) ) {
					return $area;
				}
			}

			$district = $this->get_order_district_text( $order );

			if ( '' !== $district ) {
				$area = $this->get_redx_area_by_district( $district, $this->get_recipient_address( $order ) );

				if ( ! is_wp_error( $area ) ) {
					return $area;
				}
			}
		}

		if ( ! empty( $settings['redx_delivery_area_id'] ) && ! empty( $settings['redx_delivery_area'] ) ) {
			return array(
				'id'   => absint( $settings['redx_delivery_area_id'] ),
				'name' => sanitize_text_field( $settings['redx_delivery_area'] ),
			);
		}

		return new WP_Error(
			'bsp_redx_missing_area',
			__( 'RedX delivery area could not be detected. Add customer postcode/city to the order or set a fallback area in RedX settings.', 'borbila-safeorder' )
		);
	}

	/**
	 * Finds RedX delivery area by postcode.
	 *
	 * @param string $postcode      Postcode.
	 * @param string $preferred_text Preferred matching text.
	 * @return array|WP_Error
	 */
	private function get_redx_area_by_postcode( $postcode, $preferred_text = '' ) {
		$postcode = preg_replace( '/[^0-9]/', '', sanitize_text_field( $postcode ) );

		if ( '' === $postcode ) {
			return new WP_Error( 'bsp_redx_empty_postcode', __( 'Order postcode is empty.', 'borbila-safeorder' ) );
		}

		$areas = $this->request_redx_areas(
			array(
				'post_code' => $postcode,
			)
		);

		if ( is_wp_error( $areas ) ) {
			return $areas;
		}

		return $this->choose_redx_area( $areas, $preferred_text );
	}

	/**
	 * Finds RedX delivery area by district/city name.
	 *
	 * @param string $district       District/city name.
	 * @param string $preferred_text Preferred matching text.
	 * @return array|WP_Error
	 */
	private function get_redx_area_by_district( $district, $preferred_text = '' ) {
		$district = trim( sanitize_text_field( $district ) );

		if ( '' === $district ) {
			return new WP_Error( 'bsp_redx_empty_district', __( 'Order district is empty.', 'borbila-safeorder' ) );
		}

		$areas = $this->request_redx_areas(
			array(
				'district_name' => $district,
			)
		);

		if ( is_wp_error( $areas ) ) {
			return $areas;
		}

		return $this->choose_redx_area( $areas, trim( $preferred_text . ' ' . $district ) );
	}

	/**
	 * Requests RedX area list.
	 *
	 * @param array $query_args Query args.
	 * @return array|WP_Error
	 */
	private function request_redx_areas( $query_args ) {
		$safe_query_args = array();

		foreach ( $query_args as $key => $value ) {
			$safe_query_args[ sanitize_key( $key ) ] = sanitize_text_field( $value );
		}

		$response = wp_remote_get(
			add_query_arg( $safe_query_args, $this->get_redx_base_url() . '/areas' ),
			array(
				'timeout'     => 25,
				'redirection' => 2,
				'headers'     => $this->get_redx_headers(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_redx_area_lookup_failed', $this->clean_transport_error( $response ) );
		}

		$data = $this->decode_response( $response );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$status_code = absint( wp_remote_retrieve_response_code( $response ) );

		if ( $status_code < 200 || $status_code >= 300 ) {
			return new WP_Error( 'bsp_redx_area_lookup_rejected', $this->get_courier_api_message( $data, __( 'RedX area lookup failed.', 'borbila-safeorder' ) ) );
		}

		$areas = $this->extract_redx_areas( $data );

		if ( empty( $areas ) ) {
			return new WP_Error( 'bsp_redx_area_not_found', __( 'No RedX delivery area matched this order address.', 'borbila-safeorder' ) );
		}

		return $areas;
	}

	/**
	 * Extracts RedX area records from possible response shapes.
	 *
	 * @param array $data Response data.
	 * @return array
	 */
	private function extract_redx_areas( $data ) {
		$candidates = array();

		if ( isset( $data['areas'] ) && is_array( $data['areas'] ) ) {
			$candidates = $data['areas'];
		} elseif ( isset( $data['data']['areas'] ) && is_array( $data['data']['areas'] ) ) {
			$candidates = $data['data']['areas'];
		} elseif ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			$candidates = $data['data'];
		} elseif ( isset( $data[0] ) && is_array( $data[0] ) ) {
			$candidates = $data;
		}

		$areas = array();

		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) ) {
				continue;
			}

			$id = 0;

			foreach ( array( 'id', 'area_id', 'delivery_area_id' ) as $id_key ) {
				if ( isset( $candidate[ $id_key ] ) ) {
					$id = absint( $candidate[ $id_key ] );
					break;
				}
			}

			$name = '';

			foreach ( array( 'name', 'area_name', 'delivery_area', 'delivery_area_name' ) as $name_key ) {
				if ( ! empty( $candidate[ $name_key ] ) && is_scalar( $candidate[ $name_key ] ) ) {
					$name = sanitize_text_field( $candidate[ $name_key ] );
					break;
				}
			}

			if ( $id > 0 && '' !== $name ) {
				$areas[] = array(
					'id'   => $id,
					'name' => $name,
					'raw'  => $candidate,
				);
			}
		}

		return $areas;
	}

	/**
	 * Chooses the best RedX area from a list.
	 *
	 * @param array  $areas          Areas.
	 * @param string $preferred_text Preferred matching text.
	 * @return array|WP_Error
	 */
	private function choose_redx_area( $areas, $preferred_text = '' ) {
		if ( empty( $areas ) ) {
			return new WP_Error( 'bsp_redx_area_not_found', __( 'No RedX delivery area matched this order address.', 'borbila-safeorder' ) );
		}

		$preferred_text = strtolower( sanitize_text_field( $preferred_text ) );

		if ( '' !== $preferred_text ) {
			foreach ( $areas as $area ) {
				if ( ! empty( $area['name'] ) && false !== strpos( $preferred_text, strtolower( $area['name'] ) ) ) {
					return array(
						'id'   => absint( $area['id'] ),
						'name' => sanitize_text_field( $area['name'] ),
					);
				}
			}
		}

		return array(
			'id'   => absint( $areas[0]['id'] ),
			'name' => sanitize_text_field( $areas[0]['name'] ),
		);
	}

	/**
	 * Gets SteadFast request headers.
	 *
	 * @return array
	 */
	private function get_steadfast_headers() {
		$settings = self::get_settings();

		return array(
			'Api-Key'      => sanitize_text_field( $settings['steadfast_api_key'] ),
			'Secret-Key'   => sanitize_text_field( $settings['steadfast_secret_key'] ),
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);
	}

	/**
	 * Checks whether SteadFast credentials exist.
	 *
	 * @return bool
	 */
	public static function has_steadfast_credentials() {
		$settings = self::get_settings();

		return ! empty( $settings['steadfast_api_key'] ) && ! empty( $settings['steadfast_secret_key'] );
	}

	/**
	 * Checks whether Pathao credentials exist.
	 *
	 * @return bool
	 */
	public static function has_pathao_credentials() {
		$settings = self::get_settings();

		return ! empty( $settings['pathao_client_id'] )
			&& ! empty( $settings['pathao_client_secret'] )
			&& ! empty( $settings['pathao_username'] )
			&& ! empty( $settings['pathao_password'] )
			&& ! empty( $settings['pathao_store_id'] );
	}

	/**
	 * Checks whether RedX credentials exist.
	 *
	 * @return bool
	 */
	public static function has_redx_credentials() {
		$settings = self::get_settings();

		if ( empty( $settings['redx_access_token'] ) ) {
			return false;
		}

		if ( 'default' !== $settings['redx_area_mode'] ) {
			return true;
		}

		return ! empty( $settings['redx_delivery_area_id'] ) && ! empty( $settings['redx_delivery_area'] );
	}

	/**
	 * Gets Pathao base URL by selected environment.
	 *
	 * @return string
	 */
	private function get_pathao_base_url() {
		$settings = self::get_settings();

		return 'sandbox' === $settings['pathao_environment'] ? self::PATHAO_SANDBOX_URL : self::PATHAO_LIVE_URL;
	}

	/**
	 * Gets RedX base URL by selected environment.
	 *
	 * @return string
	 */
	private function get_redx_base_url() {
		$settings = self::get_settings();

		return 'sandbox' === $settings['redx_environment'] ? self::REDX_SANDBOX_URL : self::REDX_LIVE_URL;
	}

	/**
	 * Gets Pathao request headers.
	 *
	 * @param string $token Access token.
	 * @return array
	 */
	private function get_pathao_headers( $token ) {
		return array(
			'Authorization' => 'Bearer ' . sanitize_text_field( $token ),
			'Content-Type'  => 'application/json; charset=UTF-8',
			'Accept'        => 'application/json',
		);
	}

	/**
	 * Gets RedX request headers.
	 *
	 * @return array
	 */
	private function get_redx_headers() {
		$settings = self::get_settings();
		$token    = preg_replace( '/^Bearer\\s+/i', '', sanitize_text_field( $settings['redx_access_token'] ) );

		return array(
			'API-ACCESS-TOKEN' => 'Bearer ' . $token,
			'Content-Type'     => 'application/json',
			'Accept'           => 'application/json',
		);
	}

	/**
	 * Gets a valid Pathao access token, refreshing when possible.
	 *
	 * @return string|WP_Error
	 */
	private function get_pathao_access_token() {
		$settings = self::get_settings();
		$expires  = absint( $settings['pathao_token_expires'] );

		if ( ! empty( $settings['pathao_access_token'] ) && $expires > ( time() + 300 ) ) {
			return sanitize_text_field( $settings['pathao_access_token'] );
		}

		if ( ! empty( $settings['pathao_refresh_token'] ) ) {
			$refreshed = $this->issue_pathao_token( 'refresh_token' );

			if ( ! is_wp_error( $refreshed ) ) {
				return $refreshed;
			}
		}

		return $this->issue_pathao_token( 'password' );
	}

	/**
	 * Issues or refreshes Pathao OAuth token.
	 *
	 * @param string $grant_type OAuth grant type.
	 * @return string|WP_Error
	 */
	private function issue_pathao_token( $grant_type ) {
		$settings = self::get_settings();
		$payload  = array(
			'client_id'     => sanitize_text_field( $settings['pathao_client_id'] ),
			'client_secret' => sanitize_text_field( $settings['pathao_client_secret'] ),
			'grant_type'    => $grant_type,
		);

		if ( 'refresh_token' === $grant_type ) {
			$payload['refresh_token'] = sanitize_text_field( $settings['pathao_refresh_token'] );
		} else {
			$payload['username'] = sanitize_email( $settings['pathao_username'] );
			$payload['password'] = sanitize_text_field( $settings['pathao_password'] );
		}

		$response = wp_remote_post(
			$this->get_pathao_base_url() . '/aladdin/api/v1/issue-token',
			array(
				'timeout'     => 30,
				'redirection' => 2,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bsp_pathao_token_failed', $this->clean_transport_error( $response ) );
		}

		$data = $this->decode_response( $response );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$status_code = absint( wp_remote_retrieve_response_code( $response ) );

		if ( 200 !== $status_code || empty( $data['access_token'] ) ) {
			return new WP_Error( 'bsp_pathao_token_rejected', $this->get_courier_api_message( $data, __( 'Pathao token request failed. Please check your credentials.', 'borbila-safeorder' ) ) );
		}

		$settings['pathao_access_token']  = sanitize_text_field( $data['access_token'] );
		$settings['pathao_refresh_token'] = ! empty( $data['refresh_token'] ) ? sanitize_text_field( $data['refresh_token'] ) : '';
		$settings['pathao_token_expires'] = time() + max( 300, absint( isset( $data['expires_in'] ) ? $data['expires_in'] : 432000 ) - 300 );

		update_option( self::OPTION_NAME, $settings, false );

		return $settings['pathao_access_token'];
	}

	/**
	 * Decodes JSON HTTP response.
	 *
	 * @param array $response HTTP response.
	 * @return array|WP_Error
	 */
	private function decode_response( $response ) {
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'bsp_courier_invalid_response', __( 'Courier returned an invalid response.', 'borbila-safeorder' ) );
		}

		return $data;
	}

	/**
	 * Converts transport errors to cleaner messages.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 */
	private function clean_transport_error( $error ) {
		$message = $error->get_error_message();

		if ( false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' ) || false !== stripos( $message, 'cURL error 28' ) ) {
			return __( 'Courier server response time too long. Please try again.', 'borbila-safeorder' );
		}

		return sprintf(
			/* translators: %s: transport error. */
			__( 'Courier connection failed: %s', 'borbila-safeorder' ),
			$message
		);
	}

	/**
	 * Gets a readable API message from courier response data.
	 *
	 * @param array  $data     Response data.
	 * @param string $fallback Fallback message.
	 * @return string
	 */
	private function get_courier_api_message( $data, $fallback ) {
		if ( ! empty( $data['message'] ) && is_scalar( $data['message'] ) ) {
			return sanitize_text_field( $data['message'] );
		}

		if ( ! empty( $data['errors'] ) && is_array( $data['errors'] ) ) {
			$messages = array();

			foreach ( $data['errors'] as $error ) {
				if ( is_array( $error ) ) {
					$messages[] = sanitize_text_field( implode( ' ', array_map( 'strval', $error ) ) );
				} elseif ( is_scalar( $error ) ) {
					$messages[] = sanitize_text_field( $error );
				}
			}

			if ( ! empty( $messages ) ) {
				return implode( ' ', array_slice( $messages, 0, 3 ) );
			}
		}

		return sanitize_text_field( $fallback );
	}

	/**
	 * Gets stable invoice for order.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_invoice( $order ) {
		$invoice = $order->get_meta( self::META_INVOICE, true );

		if ( $invoice ) {
			return sanitize_text_field( $invoice );
		}

		return 'wc-' . absint( $order->get_id() );
	}

	/**
	 * Gets stable Pathao merchant order ID.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_pathao_merchant_order_id( $order ) {
		$order_id = $order->get_meta( self::META_PATHAO_ORDER_ID, true );

		if ( $order_id ) {
			return sanitize_text_field( $order_id );
		}

		return 'wc-' . absint( $order->get_id() );
	}

	/**
	 * Gets stable RedX merchant invoice ID.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_redx_invoice_id( $order ) {
		$invoice = $order->get_meta( self::META_REDX_INVOICE, true );

		if ( $invoice ) {
			return sanitize_text_field( $invoice );
		}

		return 'wc-' . absint( $order->get_id() );
	}

	/**
	 * Gets recipient name.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_recipient_name( $order ) {
		$name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );

		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}

		if ( '' === $name ) {
			$name = $order->get_formatted_billing_full_name();
		}

		return substr( sanitize_text_field( $name ), 0, 100 );
	}

	/**
	 * Gets recipient address.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_recipient_address( $order ) {
		$parts = array_filter(
			array(
				$order->get_shipping_address_1(),
				$order->get_shipping_address_2(),
				$order->get_shipping_city(),
				$order->get_shipping_state(),
				$order->get_shipping_postcode(),
			)
		);

		if ( empty( $parts ) ) {
			$parts = array_filter(
				array(
					$order->get_billing_address_1(),
					$order->get_billing_address_2(),
					$order->get_billing_city(),
					$order->get_billing_state(),
					$order->get_billing_postcode(),
				)
			);
		}

		return substr( sanitize_text_field( implode( ', ', $parts ) ), 0, 250 );
	}

	/**
	 * Gets the best postcode from shipping or billing address.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_order_postcode( $order ) {
		$postcode = $order->get_shipping_postcode();

		if ( '' === trim( $postcode ) ) {
			$postcode = $order->get_billing_postcode();
		}

		return sanitize_text_field( $postcode );
	}

	/**
	 * Gets a district/city name suitable for RedX area lookup.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_order_district_text( $order ) {
		$city  = trim( $order->get_shipping_city() );
		$state = trim( $order->get_shipping_state() );

		if ( '' === $city ) {
			$city = trim( $order->get_billing_city() );
		}

		if ( '' === $state ) {
			$state = trim( $order->get_billing_state() );
		}

		if ( '' !== $city ) {
			return sanitize_text_field( $city );
		}

		if ( '' !== $state ) {
			$woocommerce = function_exists( 'WC' ) ? WC() : null;
			$states      = $woocommerce && $woocommerce->countries ? $woocommerce->countries->get_states( 'BD' ) : array();

			if ( is_array( $states ) && isset( $states[ $state ] ) ) {
				return sanitize_text_field( $states[ $state ] );
			}

			return sanitize_text_field( $state );
		}

		return '';
	}

	/**
	 * Gets COD amount for courier.
	 *
	 * @param WC_Order $order Order.
	 * @return float
	 */
	private function get_cod_amount( $order ) {
		$due = class_exists( 'BOS_Partial_Payment' ) ? (float) $order->get_meta( BOS_Partial_Payment::META_DUE, true ) : 0;

		if ( $due > 0 ) {
			return (float) wc_format_decimal( $due );
		}

		if ( 'cod' === $order->get_payment_method() || ! $order->is_paid() ) {
			return (float) wc_format_decimal( $order->get_total( 'edit' ) );
		}

		return 0;
	}

	/**
	 * Gets item description.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_item_description( $order ) {
		$items = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$items[] = $item->get_name() . ' x ' . absint( $item->get_quantity() );
		}

		return substr( sanitize_text_field( implode( ', ', $items ) ), 0, 250 );
	}

	/**
	 * Gets RedX parcel details object list.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $settings Courier settings.
	 * @return array
	 */
	private function get_redx_parcel_details( $order, $settings ) {
		$details  = array();
		$category = ! empty( $settings['redx_item_category'] ) ? sanitize_text_field( $settings['redx_item_category'] ) : 'WooCommerce';

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$line_total = (float) $item->get_total() + (float) $item->get_total_tax();
			$details[] = array(
				'name'     => substr( sanitize_text_field( $item->get_name() ), 0, 120 ),
				'category' => $category,
				'value'    => (int) round( max( 0, $line_total ) ),
			);
		}

		if ( empty( $details ) ) {
			$details[] = array(
				'name'     => __( 'WooCommerce Order', 'borbila-safeorder' ),
				'category' => $category,
				'value'    => (int) round( max( 0, (float) $order->get_total( 'edit' ) ) ),
			);
		}

		return $details;
	}

	/**
	 * Gets total lot.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private function get_total_lot( $order ) {
		$total = 0;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$total += absint( $item->get_quantity() );
		}

		return max( 1, $total );
	}

	/**
	 * Formats delivery status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private function format_delivery_status( $status ) {
		return ucwords( str_replace( '_', ' ', sanitize_text_field( (string) $status ) ) );
	}
}
