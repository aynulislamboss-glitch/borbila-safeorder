<?php
/**
 * Browser and server-side tracking connectors.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends WooCommerce events to GTM, GA4, Meta Pixel/CAPI, and TikTok.
 */
class BSP_Server_Side_Tracking {

	const ORDER_EVENT_ID_META = '_bsp_tracking_purchase_event_id';
	const ORDER_SENT_META     = '_bsp_tracking_purchase_sent_at';
	const SESSION_COOKIE      = 'bsp_tracking_session_id';
	const LOGGER_SOURCE       = 'borbila-safeorder-tracking';

	/**
	 * Events prepared for the current page load.
	 *
	 * @var array
	 */
	private $page_events = array();

	/**
	 * Event IDs already sent in this request.
	 *
	 * @var array
	 */
	private $sent_event_ids = array();

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 45 );

		if ( ! self::is_enabled() ) {
			return;
		}

		add_action( 'template_redirect', array( $this, 'prepare_page_events' ), 5 );
		add_action( 'wp_head', array( $this, 'render_head_snippets' ), 1 );
		add_action( 'wp_body_open', array( $this, 'render_gtm_noscript' ), 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_script' ), 20 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'track_add_to_cart' ), 45, 6 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'track_order_created_by_id' ), 60 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'track_order_created' ), 60 );
	}

	/**
	 * Checks whether the module is enabled.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return BOS_Settings::is_module_enabled( 'server_side_tracking' );
	}

	/**
	 * Registers the dedicated tracking menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			'bos-dashboard',
			__( 'Server Tracking', 'borbila-safeorder' ),
			__( 'Server Tracking', 'borbila-safeorder' ),
			BOS_Admin::capability( 'manage' ),
			'bos-server-tracking',
			array( $this, 'render_page' ),
			4
		);
	}

	/**
	 * Renders the tracking settings page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! BOS_Admin::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage tracking settings.', 'borbila-safeorder' ) );
		}

		$settings = BOS_Settings::get_settings();
		$tabs     = array(
			'gtm'    => array(
				'label' => __( 'GTM Tag', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-server-tracking&tab=gtm' ),
			),
			'ga4'    => array(
				'label' => __( 'Google Analytics', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-server-tracking&tab=ga4' ),
			),
			'meta'   => array(
				'label' => __( 'Meta Pixel', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-server-tracking&tab=meta' ),
			),
			'tiktok' => array(
				'label' => __( 'TikTok Pixel', 'borbila-safeorder' ),
				'url'   => admin_url( 'admin.php?page=bos-server-tracking&tab=tiktok' ),
			),
		);
		$tab_keys = array(
			'gtm'    => array( 'tracking_gtm_enabled', 'tracking_gtm_data_layer_only', 'tracking_gtm_server_enabled', 'tracking_gtm_container_id', 'tracking_gtm_server_url', 'tracking_gtm_server_secret' ),
			'ga4'    => array( 'tracking_ga4_enabled', 'tracking_ga4_mp_enabled', 'tracking_ga4_measurement_id', 'tracking_ga4_api_secret' ),
			'meta'   => array( 'tracking_meta_pixel_enabled', 'tracking_meta_capi_enabled', 'tracking_meta_pixel_id', 'tracking_meta_access_token', 'tracking_meta_test_event_code', 'tracking_meta_api_version' ),
			'tiktok' => array( 'tracking_tiktok_pixel_enabled', 'tracking_tiktok_events_enabled', 'tracking_tiktok_pixel_id', 'tracking_tiktok_access_token' ),
		);
		$active   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : key( $tabs );
		$active   = 'gtm-ga4' === $active ? 'gtm' : $active;
		$active   = isset( $tabs[ $active ] ) ? $active : key( $tabs );
		?>
		<div class="wrap bos-wrap bsp-tracking-wrap">
			<?php
			BOS_Admin::render_header(
				__( 'Server Tracking', 'borbila-safeorder' ),
				__( 'Connect GTM, GA4, Meta Pixel/CAPI, and TikTok events for WooCommerce.', 'borbila-safeorder' )
			);
			?>

			<?php BOS_Admin::render_section_tabs( $tabs, $active ); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-settings-form bsp-tracking-form">
					<input type="hidden" name="action" value="bos_save_settings" />
					<input type="hidden" name="bos_settings_section" value="server_tracking" />
					<input type="hidden" name="bos_settings_tab" value="<?php echo esc_attr( $active ); ?>" />
					<?php wp_nonce_field( 'bos_save_settings' ); ?>
					<?php $this->render_preserved_tracking_fields( $settings, $tab_keys[ $active ] ); ?>

					<?php if ( 'gtm' === $active ) : ?>
						<section class="bos-card">
							<div class="bos-card-head">
								<h2><?php esc_html_e( 'Google Tag Manager', 'borbila-safeorder' ); ?></h2>
								<?php $this->render_status_badge( $this->gtm_browser_configured() || $this->gtm_server_configured() ); ?>
							</div>
							<div class="bos-card-body">
								<div class="bsp-provider-switches">
									<?php $this->render_switch_field( 'tracking_gtm_enabled', __( 'Enable GTM', 'borbila-safeorder' ), $settings['tracking_gtm_enabled'] ); ?>
									<?php $this->render_switch_field( 'tracking_gtm_data_layer_only', __( 'Send just the data layer', 'borbila-safeorder' ), $settings['tracking_gtm_data_layer_only'] ); ?>
									<?php $this->render_switch_field( 'tracking_gtm_server_enabled', __( 'Enable Server GTM', 'borbila-safeorder' ), $settings['tracking_gtm_server_enabled'] ); ?>
								</div>
								<?php $this->render_text_field( 'tracking_gtm_container_id', __( 'GTM Tag', 'borbila-safeorder' ), $settings['tracking_gtm_container_id'], 'GTM-XXXXXXX', __( 'Loads Google Tag Manager unless data-layer-only mode is enabled.', 'borbila-safeorder' ) ); ?>
								<p class="description bsp-tracking-note"><strong><?php esc_html_e( 'Important:', 'borbila-safeorder' ); ?></strong> <?php esc_html_e( 'Do not install the same Meta, GA4, or TikTok tag through both GTM and the native tabs.', 'borbila-safeorder' ); ?></p>
								<?php $this->render_text_field( 'tracking_gtm_server_url', __( 'Server GTM / Webhook URL', 'borbila-safeorder' ), $settings['tracking_gtm_server_url'], 'https://sgtm.example.com/bsp-events', __( 'Optional endpoint for a server-side GTM custom client or webhook receiver.', 'borbila-safeorder' ), 'url' ); ?>
								<?php $this->render_text_field( 'tracking_gtm_server_secret', __( 'Server GTM Secret', 'borbila-safeorder' ), $settings['tracking_gtm_server_secret'], '', __( 'Sent as X-Borbila-Tracking-Secret when the endpoint is configured.', 'borbila-safeorder' ), 'password' ); ?>
							</div>
						</section>
					<?php elseif ( 'ga4' === $active ) : ?>
						<section class="bos-card">
							<div class="bos-card-head">
								<h2><?php esc_html_e( 'Google Analytics 4', 'borbila-safeorder' ); ?></h2>
								<?php $this->render_status_badge( $this->ga4_browser_configured() || $this->ga4_server_configured() ); ?>
							</div>
							<div class="bos-card-body">
								<div class="bsp-provider-switches">
									<?php $this->render_switch_field( 'tracking_ga4_enabled', __( 'Enable GA4', 'borbila-safeorder' ), $settings['tracking_ga4_enabled'] ); ?>
									<?php $this->render_switch_field( 'tracking_ga4_mp_enabled', __( 'Enable Measurement Protocol', 'borbila-safeorder' ), $settings['tracking_ga4_mp_enabled'] ); ?>
								</div>
								<?php $this->render_text_field( 'tracking_ga4_measurement_id', __( 'GA4 Measurement ID', 'borbila-safeorder' ), $settings['tracking_ga4_measurement_id'], 'G-XXXXXXXXXX', __( 'Loads gtag browser events when GA4 is enabled.', 'borbila-safeorder' ) ); ?>
								<?php $this->render_text_field( 'tracking_ga4_api_secret', __( 'Measurement Protocol API Secret', 'borbila-safeorder' ), $settings['tracking_ga4_api_secret'], '', __( 'Required for GA4 server-side events.', 'borbila-safeorder' ), 'password' ); ?>
							</div>
						</section>
					<?php elseif ( 'meta' === $active ) : ?>
						<section class="bos-card">
							<div class="bos-card-head">
								<h2><?php esc_html_e( 'Meta Pixel & CAPI', 'borbila-safeorder' ); ?></h2>
								<?php $this->render_status_badge( $this->meta_browser_configured() || $this->meta_server_configured() ); ?>
							</div>
							<div class="bos-card-body">
								<div class="bsp-provider-switches">
									<?php $this->render_switch_field( 'tracking_meta_pixel_enabled', __( 'Enable Pixel', 'borbila-safeorder' ), $settings['tracking_meta_pixel_enabled'] ); ?>
									<?php $this->render_switch_field( 'tracking_meta_capi_enabled', __( 'Enable Conversions API', 'borbila-safeorder' ), $settings['tracking_meta_capi_enabled'] ); ?>
								</div>
								<?php $this->render_text_field( 'tracking_meta_pixel_id', __( 'Meta Pixel ID', 'borbila-safeorder' ), $settings['tracking_meta_pixel_id'], '1234567890', __( 'Used for both browser Pixel and Conversions API events.', 'borbila-safeorder' ), 'text', 'numeric' ); ?>
								<?php $this->render_text_field( 'tracking_meta_access_token', __( 'Conversions API Access Token', 'borbila-safeorder' ), $settings['tracking_meta_access_token'], '', __( 'Required for Meta server-side tracking.', 'borbila-safeorder' ), 'password' ); ?>
								<?php $this->render_text_field( 'tracking_meta_test_event_code', __( 'Test Event Code', 'borbila-safeorder' ), $settings['tracking_meta_test_event_code'], 'TEST12345', __( 'Optional. Use while testing in Meta Events Manager.', 'borbila-safeorder' ) ); ?>
								<?php $this->render_text_field( 'tracking_meta_api_version', __( 'Graph API Version', 'borbila-safeorder' ), $settings['tracking_meta_api_version'], 'v21.0', __( 'Keep this on an active Meta Graph API version.', 'borbila-safeorder' ) ); ?>
							</div>
						</section>
					<?php elseif ( 'tiktok' === $active ) : ?>
						<section class="bos-card">
							<div class="bos-card-head">
								<h2><?php esc_html_e( 'TikTok Pixel & Events API', 'borbila-safeorder' ); ?></h2>
								<?php $this->render_status_badge( $this->tiktok_browser_configured() || $this->tiktok_server_configured() ); ?>
							</div>
							<div class="bos-card-body">
								<div class="bsp-provider-switches">
									<?php $this->render_switch_field( 'tracking_tiktok_pixel_enabled', __( 'Enable Pixel', 'borbila-safeorder' ), $settings['tracking_tiktok_pixel_enabled'] ); ?>
									<?php $this->render_switch_field( 'tracking_tiktok_events_enabled', __( 'Enable Events API', 'borbila-safeorder' ), $settings['tracking_tiktok_events_enabled'] ); ?>
								</div>
								<?php $this->render_text_field( 'tracking_tiktok_pixel_id', __( 'TikTok Pixel ID', 'borbila-safeorder' ), $settings['tracking_tiktok_pixel_id'], 'CXXXXXXXXXXXX', __( 'Used for TikTok browser Pixel and Events API payloads.', 'borbila-safeorder' ) ); ?>
								<?php $this->render_text_field( 'tracking_tiktok_access_token', __( 'Events API Access Token', 'borbila-safeorder' ), $settings['tracking_tiktok_access_token'], '', __( 'Required for TikTok server-side events.', 'borbila-safeorder' ), 'password' ); ?>
							</div>
						</section>
					<?php endif; ?>

					<div class="bos-actions">
						<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Save Tracking Settings', 'borbila-safeorder' ); ?></button>
					</div>
				</form>
			<?php BOS_Admin::close_section_tabs(); ?>
		</div>
		<?php
	}

	/**
	 * Prepares page-view browser/server events.
	 *
	 * @return void
	 */
	public function prepare_page_events() {
		if ( ! $this->should_track_request() ) {
			return;
		}

		$this->page_events = array();
		$this->add_page_event( 'page_view', array( 'content_name' => wp_get_document_title() ), true );

		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );

			if ( $product ) {
				$this->add_page_event( 'view_content', $this->get_product_event_data( $product ), true );
			}
		}

		if ( function_exists( 'is_checkout' ) && is_checkout() && ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) ) {
			$this->add_page_event( 'initiate_checkout', $this->get_cart_event_data(), true );
		}

		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$order = $this->get_received_order();

			if ( $order ) {
				$event_id = $order->get_meta( self::ORDER_EVENT_ID_META, true );
				$this->add_page_event( 'purchase', $this->get_order_event_data( $order ), false, $event_id );
			}
		}
	}

	/**
	 * Enqueues the browser event dispatcher.
	 *
	 * @return void
	 */
	public function enqueue_frontend_script() {
		if ( ! $this->browser_events_enabled() || empty( $this->page_events ) || ! $this->has_browser_provider() ) {
			return;
		}

		$script_file    = BOS_PLUGIN_PATH . 'assets/js/server-tracking.js';
		$script_version = BOS_VERSION . ( file_exists( $script_file ) ? '-' . filemtime( $script_file ) : '' );

		wp_enqueue_script( 'bsp-server-tracking', BOS_PLUGIN_URL . 'assets/js/server-tracking.js', array(), $script_version, true );
		wp_localize_script(
			'bsp-server-tracking',
			'BorbilaServerTracking',
			array(
				'gtmEnabled'    => $this->gtm_browser_configured(),
				'ga4Enabled'    => $this->ga4_browser_configured(),
				'metaEnabled'   => $this->meta_browser_configured(),
				'tiktokEnabled' => $this->tiktok_browser_configured(),
				'events'        => $this->get_browser_event_payloads(),
			)
		);
	}

	/**
	 * Prints provider base snippets in the document head.
	 *
	 * @return void
	 */
	public function render_head_snippets() {
		if ( ! $this->browser_events_enabled() || ! $this->should_track_request() ) {
			return;
		}

		$settings = $this->settings();

		if ( $this->gtm_container_configured() ) {
			$gtm_id = $settings['tracking_gtm_container_id'];
			?>
			<script>
				window.dataLayer = window.dataLayer || [];
				window.dataLayer.push( { 'gtm.start': new Date().getTime(), event: 'gtm.js' } );
			</script>
			<script async src="<?php echo esc_url( 'https://www.googletagmanager.com/gtm.js?id=' . rawurlencode( $gtm_id ) ); ?>"></script>
			<?php
		}

		if ( $this->ga4_browser_configured() ) {
			$ga4_id = $settings['tracking_ga4_measurement_id'];
			?>
			<script async src="<?php echo esc_url( 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $ga4_id ) ); ?>"></script>
			<script>
				window.dataLayer = window.dataLayer || [];
				function gtag(){dataLayer.push(arguments);}
				gtag( 'js', new Date() );
				gtag( 'config', <?php echo wp_json_encode( $ga4_id ); ?>, { 'send_page_view': false } );
			</script>
			<?php
		}

		if ( $this->meta_browser_configured() ) {
			$pixel_id = $settings['tracking_meta_pixel_id'];
			?>
			<script>
				!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
				n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
				n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
				t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window, document,'script','https://connect.facebook.net/en_US/fbevents.js');
				fbq( 'init', <?php echo wp_json_encode( $pixel_id ); ?> );
			</script>
			<?php
		}

		if ( $this->tiktok_browser_configured() ) {
			$pixel_id = $settings['tracking_tiktok_pixel_id'];
			?>
			<script>
				!function (w, d, t) {
					w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=["page","track","identify","instances","debug","on","off","once","ready","alias","group","enableCookie","disableCookie"],ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e},ttq.load=function(e,n){var i="https://analytics.tiktok.com/i18n/pixel/events.js";ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=i,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};n=document.createElement("script");n.type="text/javascript",n.async=!0,n.src=i+"?sdkid="+e+"&lib="+t;e=document.getElementsByTagName("script")[0];e.parentNode.insertBefore(n,e)};
					ttq.load( <?php echo wp_json_encode( $pixel_id ); ?> );
				}(window, document, 'ttq');
			</script>
			<?php
		}
	}

	/**
	 * Prints the GTM noscript iframe.
	 *
	 * @return void
	 */
	public function render_gtm_noscript() {
		if ( ! $this->browser_events_enabled() || ! $this->should_track_request() || ! $this->gtm_container_configured() ) {
			return;
		}

		$settings = $this->settings();
		?>
		<noscript><iframe src="<?php echo esc_url( 'https://www.googletagmanager.com/ns.html?id=' . rawurlencode( $settings['tracking_gtm_container_id'] ) ); ?>" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
		<?php
	}

	/**
	 * Tracks WooCommerce add-to-cart server events.
	 *
	 * @param string $cart_item_key Cart item key.
	 * @param int    $product_id Product ID.
	 * @param int    $quantity Quantity.
	 * @param int    $variation_id Variation ID.
	 * @param array  $variation Variation data.
	 * @param array  $cart_item_data Cart item data.
	 * @return void
	 */
	public function track_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		if ( ! $this->should_track_customer_event() || ! $this->server_events_enabled() ) {
			return;
		}

		$product = wc_get_product( $variation_id ? absint( $variation_id ) : absint( $product_id ) );

		if ( ! $product ) {
			$product = wc_get_product( absint( $product_id ) );
		}

		if ( ! $product ) {
			return;
		}

		$data                 = $this->get_product_event_data( $product, absint( $quantity ) );
		$data['product_id']   = absint( $product_id );
		$data['variation_id'] = absint( $variation_id );
		$event                = $this->build_event( 'add_to_cart', $data );

		$this->send_server_event( $event );
	}

	/**
	 * Tracks order creation by ID.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function track_order_created_by_id( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );

		if ( $order ) {
			$this->track_order_created( $order );
		}
	}

	/**
	 * Tracks purchase server events and stores the browser dedupe ID.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function track_order_created( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$event_id = $order->get_meta( self::ORDER_EVENT_ID_META, true );

		if ( ! $event_id ) {
			$event_id = $this->generate_event_id( 'purchase', array( 'order_id' => $order->get_id() ) );
			$order->update_meta_data( self::ORDER_EVENT_ID_META, $event_id );
		}

		if ( ! $order->get_meta( self::ORDER_SENT_META, true ) && $this->server_events_enabled() ) {
			$event = $this->build_event( 'purchase', $this->get_order_event_data( $order ), $event_id );
			$this->send_server_event( $event );
			$order->update_meta_data( self::ORDER_SENT_META, current_time( 'mysql' ) );
		}

		$order->save();
	}

	/**
	 * Adds a page event and optionally sends the server copy.
	 *
	 * @param string $type Event type.
	 * @param array  $data Event data.
	 * @param bool   $send_server Whether to send server copy.
	 * @param string $event_id Existing event ID.
	 * @return void
	 */
	private function add_page_event( $type, $data = array(), $send_server = true, $event_id = '' ) {
		$event               = $this->build_event( $type, $data, $event_id );
		$this->page_events[] = $event;

		if ( $send_server ) {
			$this->send_server_event( $event );
		}
	}

	/**
	 * Builds a normalized event object.
	 *
	 * @param string $type Event type.
	 * @param array  $data Event data.
	 * @param string $event_id Event ID.
	 * @return array
	 */
	private function build_event( $type, $data = array(), $event_id = '' ) {
		$type     = sanitize_key( $type );
		$defaults = array(
			'type'          => $type,
			'event_id'      => $event_id ? sanitize_text_field( $event_id ) : $this->generate_event_id( $type, $data ),
			'time'          => time(),
			'source_url'    => $this->get_current_url(),
			'currency'      => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'value'         => 0,
			'content_name'  => '',
			'content_type'  => 'product',
			'content_ids'   => array(),
			'contents'      => array(),
			'items'         => array(),
			'num_items'     => 0,
			'order_id'      => 0,
			'product_id'    => 0,
			'variation_id'  => 0,
			'email'         => '',
			'phone'         => '',
			'traffic_touch' => class_exists( 'BSP_Campaign_Tracking' ) ? BSP_Campaign_Tracking::get_current_touch() : array(),
		);

		return wp_parse_args( $data, $defaults );
	}

	/**
	 * Sends one normalized event to configured server providers.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	private function send_server_event( $event ) {
		if ( ! $this->server_events_enabled() || empty( $event['event_id'] ) || isset( $this->sent_event_ids[ $event['event_id'] ] ) ) {
			return;
		}

		$this->sent_event_ids[ $event['event_id'] ] = true;

		if ( $this->meta_server_configured() ) {
			$this->send_meta_event( $event );
		}

		if ( $this->ga4_server_configured() ) {
			$this->send_ga4_event( $event );
		}

		if ( $this->tiktok_server_configured() ) {
			$this->send_tiktok_event( $event );
		}

		if ( $this->gtm_server_configured() ) {
			$this->send_gtm_server_event( $event );
		}

		do_action( 'borbila_safeorder_server_tracking_event', $event );
	}

	/**
	 * Sends a Meta Conversions API event.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	private function send_meta_event( $event ) {
		$settings = $this->settings();
		$url      = add_query_arg(
			'access_token',
			$settings['tracking_meta_access_token'],
			sprintf(
				'https://graph.facebook.com/%1$s/%2$s/events',
				rawurlencode( $settings['tracking_meta_api_version'] ),
				rawurlencode( $settings['tracking_meta_pixel_id'] )
			)
		);

		$payload = array(
			'data' => array(
				array(
					'event_name'       => $this->map_event_name( $event['type'], 'meta' ),
					'event_time'       => absint( $event['time'] ),
					'event_id'         => sanitize_text_field( $event['event_id'] ),
					'action_source'    => 'website',
					'event_source_url' => esc_url_raw( $event['source_url'] ),
					'user_data'        => $this->get_meta_user_data( $event ),
					'custom_data'      => $this->get_meta_custom_data( $event ),
				),
			),
		);

		if ( ! empty( $settings['tracking_meta_test_event_code'] ) ) {
			$payload['test_event_code'] = $settings['tracking_meta_test_event_code'];
		}

		$this->remote_post_json( 'meta', $url, $payload );
	}

	/**
	 * Sends a GA4 Measurement Protocol event.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	private function send_ga4_event( $event ) {
		$settings = $this->settings();
		$url      = add_query_arg(
			array(
				'measurement_id' => $settings['tracking_ga4_measurement_id'],
				'api_secret'     => $settings['tracking_ga4_api_secret'],
			),
			'https://www.google-analytics.com/mp/collect'
		);

		$payload = array(
			'client_id' => $this->get_ga_client_id(),
			'events'    => array(
				array(
					'name'   => $this->map_event_name( $event['type'], 'ga4' ),
					'params' => $this->get_ga4_params( $event ),
				),
			),
		);

		if ( is_user_logged_in() ) {
			$payload['user_id'] = (string) get_current_user_id();
		}

		$this->remote_post_json( 'ga4', $url, $payload );
	}

	/**
	 * Sends a TikTok Events API event.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	private function send_tiktok_event( $event ) {
		$settings = $this->settings();
		$user     = $this->get_tiktok_user_data( $event );
		$context  = array(
			'page' => array(
				'url' => esc_url_raw( $event['source_url'] ),
			),
			'user' => $user,
		);
		$ttclid   = $this->get_tiktok_click_id( $event );

		if ( $ttclid ) {
			$context['ad'] = array( 'callback' => $ttclid );
		}

		$payload = array(
			'pixel_code' => $settings['tracking_tiktok_pixel_id'],
			'event'      => $this->map_event_name( $event['type'], 'tiktok' ),
			'event_id'   => sanitize_text_field( $event['event_id'] ),
			'timestamp'  => gmdate( 'c', absint( $event['time'] ) ),
			'context'    => $this->filter_empty_recursive( $context ),
			'properties' => $this->filter_empty_recursive(
				array(
					'currency'     => $event['currency'],
					'value'        => (float) $event['value'],
					'contents'     => $this->get_tiktok_contents( $event ),
					'content_type' => $event['content_type'],
					'description'  => $event['content_name'],
					'order_id'     => ! empty( $event['order_id'] ) ? (string) $event['order_id'] : '',
				)
			),
		);

		$this->remote_post_json(
			'tiktok',
			'https://business-api.tiktok.com/open_api/v1.3/event/track/',
			$payload,
			array(
				'Access-Token' => $settings['tracking_tiktok_access_token'],
			)
		);
	}

	/**
	 * Sends a normalized event to a custom server GTM/webhook endpoint.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	private function send_gtm_server_event( $event ) {
		$settings = $this->settings();
		$headers  = array();

		if ( ! empty( $settings['tracking_gtm_server_secret'] ) ) {
			$headers['X-Borbila-Tracking-Secret'] = $settings['tracking_gtm_server_secret'];
		}

		$this->remote_post_json(
			'server_gtm',
			$settings['tracking_gtm_server_url'],
			array(
				'event'      => $event,
				'provider'   => 'borbila_safeorder',
				'event_name' => $this->map_event_name( $event['type'], 'ga4' ),
			),
			$headers
		);
	}

	/**
	 * Posts JSON to a remote endpoint.
	 *
	 * @param string $provider Provider key.
	 * @param string $url URL.
	 * @param array  $payload JSON payload.
	 * @param array  $headers Extra headers.
	 * @return void
	 */
	private function remote_post_json( $provider, $url, $payload, $headers = array() ) {
		$args = array(
			'timeout'     => 5,
			'redirection' => 2,
			'blocking'    => $this->debug_enabled(),
			'headers'     => array_merge(
				array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				$headers
			),
			'body'        => wp_json_encode( $payload ),
		);

		$response = wp_remote_post( esc_url_raw( $url ), $args );

		if ( ! $this->debug_enabled() ) {
			return;
		}

		if ( is_wp_error( $response ) ) {
			$this->debug_log( sprintf( '%1$s request failed: %2$s', $provider, $response->get_error_message() ) );
			return;
		}

		$this->debug_log(
			sprintf(
				'%1$s response: HTTP %2$d %3$s',
				$provider,
				absint( wp_remote_retrieve_response_code( $response ) ),
				wp_remote_retrieve_body( $response )
			)
		);
	}

	/**
	 * Builds product event data.
	 *
	 * @param WC_Product $product Product.
	 * @param int        $quantity Quantity.
	 * @return array
	 */
	private function get_product_event_data( $product, $quantity = 1 ) {
		$product_id = $product->get_id();
		$parent_id  = $product->is_type( 'variation' ) ? $product->get_parent_id() : 0;
		$item_id    = $parent_id ? $parent_id : $product_id;
		$price      = $this->normalize_money( wc_get_price_to_display( $product ) );
		$quantity   = max( 1, absint( $quantity ) );

		return array(
			'product_id'   => absint( $item_id ),
			'variation_id' => $parent_id ? absint( $product_id ) : 0,
			'value'        => $price * $quantity,
			'content_name' => $product->get_name(),
			'content_ids'  => array( (string) $item_id ),
			'contents'     => array(
				array(
					'id'         => (string) $item_id,
					'quantity'   => $quantity,
					'item_price' => $price,
				),
			),
			'items'        => array(
				array(
					'item_id'   => (string) $item_id,
					'item_name' => $product->get_name(),
					'price'     => $price,
					'quantity'  => $quantity,
				),
			),
			'num_items'    => $quantity,
		);
	}

	/**
	 * Builds cart event data.
	 *
	 * @return array
	 */
	private function get_cart_event_data() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array();
		}

		$content_ids = array();
		$contents    = array();
		$items       = array();
		$num_items   = 0;

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$product = isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product ? $cart_item['data'] : null;

			if ( ! $product ) {
				continue;
			}

			$product_id    = ! empty( $cart_item['product_id'] ) ? absint( $cart_item['product_id'] ) : $product->get_id();
			$variation_id  = ! empty( $cart_item['variation_id'] ) ? absint( $cart_item['variation_id'] ) : 0;
			$quantity      = ! empty( $cart_item['quantity'] ) ? absint( $cart_item['quantity'] ) : 1;
			$line_subtotal = isset( $cart_item['line_subtotal'] ) ? $this->normalize_money( $cart_item['line_subtotal'] ) : 0;
			$item_price    = $quantity > 0 ? $line_subtotal / $quantity : $this->normalize_money( $product->get_price() );
			$item_id       = $variation_id ? $variation_id : $product_id;

			$content_ids[] = (string) $item_id;
			$contents[]    = array(
				'id'         => (string) $item_id,
				'quantity'   => $quantity,
				'item_price' => $item_price,
			);
			$items[]       = array(
				'item_id'   => (string) $item_id,
				'item_name' => $product->get_name(),
				'price'     => $item_price,
				'quantity'  => $quantity,
			);
			$num_items    += $quantity;
		}

		$totals = WC()->cart->get_totals();
		$total  = isset( $totals['total'] ) ? $this->normalize_money( $totals['total'] ) : 0;

		return array(
			'value'        => $total,
			'content_name' => __( 'Checkout', 'borbila-safeorder' ),
			'content_ids'  => array_values( array_unique( $content_ids ) ),
			'contents'     => $contents,
			'items'        => $items,
			'num_items'    => $num_items,
		);
	}

	/**
	 * Builds order event data.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function get_order_event_data( $order ) {
		$content_ids = array();
		$contents    = array();
		$items       = array();
		$num_items   = 0;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product      = $item->get_product();
			$product_id   = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			$quantity     = absint( $item->get_quantity() );
			$line_total   = $this->normalize_money( $item->get_total() );
			$item_price   = $quantity > 0 ? $line_total / $quantity : 0;
			$product_name = $product ? $product->get_name() : $item->get_name();

			$content_ids[] = (string) $product_id;
			$contents[]    = array(
				'id'         => (string) $product_id,
				'quantity'   => $quantity,
				'item_price' => $item_price,
			);
			$items[]       = array(
				'item_id'   => (string) $product_id,
				'item_name' => $product_name,
				'price'     => $item_price,
				'quantity'  => $quantity,
			);
			$num_items    += $quantity;
		}

		return array(
			'source_url'   => $order->get_checkout_order_received_url(),
			'currency'     => $order->get_currency(),
			'value'        => $this->normalize_money( $order->get_total() ),
			'content_name' => sprintf(
				/* translators: %s: order number. */
				__( 'Order %s', 'borbila-safeorder' ),
				$order->get_order_number()
			),
			'content_ids'  => array_values( array_unique( $content_ids ) ),
			'contents'     => $contents,
			'items'        => $items,
			'num_items'    => $num_items,
			'order_id'     => $order->get_id(),
			'email'        => $order->get_billing_email(),
			'phone'        => $order->get_billing_phone(),
		);
	}

	/**
	 * Gets order from order-received page.
	 *
	 * @return WC_Order|false
	 */
	private function get_received_order() {
		$order_id = absint( get_query_var( 'order-received' ) );

		if ( ! $order_id ) {
			return false;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

		if ( $key && $order->get_order_key() !== $key ) {
			return false;
		}

		return $order;
	}

	/**
	 * Builds browser event payloads.
	 *
	 * @return array
	 */
	private function get_browser_event_payloads() {
		$payloads = array();

		foreach ( $this->page_events as $event ) {
			$payloads[] = array(
				'type'       => $event['type'],
				'eventId'    => $event['event_id'],
				'metaName'   => $this->map_event_name( $event['type'], 'meta' ),
				'tiktokName' => $this->map_event_name( $event['type'], 'tiktok' ),
				'ga4Name'    => $this->map_event_name( $event['type'], 'ga4' ),
				'params'     => $this->get_browser_common_params( $event ),
				'ga4Params'  => $this->get_ga4_params( $event ),
				'dataLayer'  => $this->get_data_layer_event( $event ),
			);
		}

		return $payloads;
	}

	/**
	 * Browser common pixel params.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function get_browser_common_params( $event ) {
		return $this->filter_empty_recursive(
			array(
				'event_id'     => $event['event_id'],
				'content_ids'  => $event['content_ids'],
				'content_name' => $event['content_name'],
				'content_type' => $event['content_type'],
				'contents'     => $event['contents'],
				'currency'     => $event['currency'],
				'value'        => (float) $event['value'],
				'num_items'    => absint( $event['num_items'] ),
				'order_id'     => ! empty( $event['order_id'] ) ? (string) $event['order_id'] : '',
			)
		);
	}

	/**
	 * Gets dataLayer ecommerce event.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function get_data_layer_event( $event ) {
		return $this->filter_empty_recursive(
			array(
				'event'          => 'bsp_' . $event['type'],
				'bsp_event_id'   => $event['event_id'],
				'bsp_event_type' => $event['type'],
				'ecommerce'      => array(
					'currency'       => $event['currency'],
					'value'          => (float) $event['value'],
					'transaction_id' => ! empty( $event['order_id'] ) ? (string) $event['order_id'] : '',
					'items'          => $event['items'],
				),
			)
		);
	}

	/**
	 * Gets Meta user data.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function get_meta_user_data( $event ) {
		$email = ! empty( $event['email'] ) ? $event['email'] : $this->get_current_user_email();
		$phone = ! empty( $event['phone'] ) ? $event['phone'] : '';
		$fbc   = $this->get_fbc( $event );

		return $this->filter_empty_recursive(
			array(
				'em'                => $email ? array( $this->hash_value( $email ) ) : array(),
				'ph'                => $phone ? array( $this->hash_value( preg_replace( '/[^0-9]/', '', $phone ) ) ) : array(),
				'external_id'       => array( $this->hash_value( $this->get_session_id() ) ),
				'client_ip_address' => $this->get_client_ip(),
				'client_user_agent' => $this->get_user_agent(),
				'fbp'               => isset( $_COOKIE['_fbp'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ) : '',
				'fbc'               => $fbc,
			)
		);
	}

	/**
	 * Gets Meta custom event data.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function get_meta_custom_data( $event ) {
		return $this->filter_empty_recursive(
			array(
				'currency'     => $event['currency'],
				'value'        => (float) $event['value'],
				'content_name' => $event['content_name'],
				'content_type' => $event['content_type'],
				'content_ids'  => $event['content_ids'],
				'contents'     => $event['contents'],
				'num_items'    => absint( $event['num_items'] ),
				'order_id'     => ! empty( $event['order_id'] ) ? (string) $event['order_id'] : '',
			)
		);
	}

	/**
	 * Gets GA4 params.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function get_ga4_params( $event ) {
		return $this->filter_empty_recursive(
			array(
				'event_id'             => $event['event_id'],
				'currency'             => $event['currency'],
				'value'                => (float) $event['value'],
				'items'                => $event['items'],
				'transaction_id'       => ! empty( $event['order_id'] ) ? (string) $event['order_id'] : '',
				'page_location'        => $event['source_url'],
				'page_title'           => $event['content_name'],
				'session_id'           => $this->get_ga_session_id(),
				'engagement_time_msec' => 1,
			)
		);
	}

	/**
	 * Gets TikTok user data.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function get_tiktok_user_data( $event ) {
		$email = ! empty( $event['email'] ) ? $event['email'] : $this->get_current_user_email();
		$phone = ! empty( $event['phone'] ) ? $event['phone'] : '';

		return $this->filter_empty_recursive(
			array(
				'email'        => $email ? $this->hash_value( $email ) : '',
				'phone_number' => $phone ? $this->hash_value( preg_replace( '/[^0-9]/', '', $phone ) ) : '',
				'external_id'  => $this->hash_value( $this->get_session_id() ),
				'ip'           => $this->get_client_ip(),
				'user_agent'   => $this->get_user_agent(),
				'ttp'          => isset( $_COOKIE['_ttp'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_ttp'] ) ) : '',
				'ttclid'       => $this->get_tiktok_click_id( $event ),
			)
		);
	}

	/**
	 * Gets TikTok contents list.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	private function get_tiktok_contents( $event ) {
		$contents = array();

		foreach ( $event['contents'] as $content ) {
			$contents[] = $this->filter_empty_recursive(
				array(
					'content_id'   => isset( $content['id'] ) ? (string) $content['id'] : '',
					'content_type' => $event['content_type'],
					'quantity'     => isset( $content['quantity'] ) ? absint( $content['quantity'] ) : 1,
					'price'        => isset( $content['item_price'] ) ? (float) $content['item_price'] : 0,
				)
			);
		}

		return $contents;
	}

	/**
	 * Maps normalized event names per provider.
	 *
	 * @param string $type Event type.
	 * @param string $provider Provider.
	 * @return string
	 */
	private function map_event_name( $type, $provider ) {
		$maps = array(
			'meta'   => array(
				'page_view'         => 'PageView',
				'view_content'      => 'ViewContent',
				'add_to_cart'       => 'AddToCart',
				'initiate_checkout' => 'InitiateCheckout',
				'purchase'          => 'Purchase',
			),
			'tiktok' => array(
				'page_view'         => 'PageView',
				'view_content'      => 'ViewContent',
				'add_to_cart'       => 'AddToCart',
				'initiate_checkout' => 'InitiateCheckout',
				'purchase'          => 'CompletePayment',
			),
			'ga4'    => array(
				'page_view'         => 'page_view',
				'view_content'      => 'view_item',
				'add_to_cart'       => 'add_to_cart',
				'initiate_checkout' => 'begin_checkout',
				'purchase'          => 'purchase',
			),
		);

		return isset( $maps[ $provider ][ $type ] ) ? $maps[ $provider ][ $type ] : sanitize_key( $type );
	}

	/**
	 * Generates a dedupe event ID.
	 *
	 * @param string $type Event type.
	 * @param array  $data Event data.
	 * @return string
	 */
	private function generate_event_id( $type, $data = array() ) {
		$anchor = '';

		if ( ! empty( $data['order_id'] ) ) {
			$anchor = 'order-' . absint( $data['order_id'] );
		} elseif ( ! empty( $data['product_id'] ) ) {
			$anchor = 'product-' . absint( $data['product_id'] );
		} else {
			$anchor = substr( $this->get_session_id(), 0, 12 );
		}

		return sanitize_key( 'bsp-' . $type . '-' . $anchor . '-' . wp_generate_password( 10, false, false ) );
	}

	/**
	 * Checks whether the current frontend request should be tracked.
	 *
	 * @return bool
	 */
	private function should_track_request() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_preview() ) {
			return false;
		}

		if ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Checks whether a WooCommerce customer event should be tracked.
	 *
	 * @return bool
	 */
	private function should_track_customer_event() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}

		if ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Gets settings.
	 *
	 * @return array
	 */
	private function settings() {
		return BOS_Settings::get_settings();
	}

	/**
	 * Checks whether browser events are enabled.
	 *
	 * @return bool
	 */
	private function browser_events_enabled() {
		$settings = $this->settings();

		return self::is_enabled() && ! empty( $settings['tracking_enable_browser_events'] );
	}

	/**
	 * Checks whether server events are enabled.
	 *
	 * @return bool
	 */
	private function server_events_enabled() {
		$settings = $this->settings();

		return self::is_enabled() && ! empty( $settings['tracking_enable_server_events'] ) && $this->has_server_provider();
	}

	/**
	 * Checks whether debug logging is enabled.
	 *
	 * @return bool
	 */
	private function debug_enabled() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_debug_mode'] );
	}

	/**
	 * Provider availability checks.
	 *
	 * @return bool
	 */
	private function has_browser_provider() {
		return $this->gtm_browser_configured() || $this->ga4_browser_configured() || $this->meta_browser_configured() || $this->tiktok_browser_configured();
	}

	/**
	 * Checks server provider availability.
	 *
	 * @return bool
	 */
	private function has_server_provider() {
		return $this->meta_server_configured() || $this->ga4_server_configured() || $this->tiktok_server_configured() || $this->gtm_server_configured();
	}

	/**
	 * Checks GTM browser config.
	 *
	 * @return bool
	 */
	private function gtm_browser_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_gtm_enabled'] ) && ( ! empty( $settings['tracking_gtm_container_id'] ) || ! empty( $settings['tracking_gtm_data_layer_only'] ) );
	}

	/**
	 * Checks whether SafeOrder should load the GTM container snippet.
	 *
	 * @return bool
	 */
	private function gtm_container_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_gtm_enabled'] ) && empty( $settings['tracking_gtm_data_layer_only'] ) && ! empty( $settings['tracking_gtm_container_id'] );
	}

	/**
	 * Checks GTM server config.
	 *
	 * @return bool
	 */
	private function gtm_server_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_gtm_server_enabled'] ) && ! empty( $settings['tracking_gtm_server_url'] );
	}

	/**
	 * Checks GA4 browser config.
	 *
	 * @return bool
	 */
	private function ga4_browser_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_ga4_enabled'] ) && ! empty( $settings['tracking_ga4_measurement_id'] );
	}

	/**
	 * Checks GA4 server config.
	 *
	 * @return bool
	 */
	private function ga4_server_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_ga4_mp_enabled'] ) && ! empty( $settings['tracking_ga4_measurement_id'] ) && ! empty( $settings['tracking_ga4_api_secret'] );
	}

	/**
	 * Checks Meta browser config.
	 *
	 * @return bool
	 */
	private function meta_browser_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_meta_pixel_enabled'] ) && ! empty( $settings['tracking_meta_pixel_id'] );
	}

	/**
	 * Checks Meta server config.
	 *
	 * @return bool
	 */
	private function meta_server_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_meta_capi_enabled'] ) && ! empty( $settings['tracking_meta_pixel_id'] ) && ! empty( $settings['tracking_meta_access_token'] );
	}

	/**
	 * Checks TikTok browser config.
	 *
	 * @return bool
	 */
	private function tiktok_browser_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_tiktok_pixel_enabled'] ) && ! empty( $settings['tracking_tiktok_pixel_id'] );
	}

	/**
	 * Checks TikTok server config.
	 *
	 * @return bool
	 */
	private function tiktok_server_configured() {
		$settings = $this->settings();

		return ! empty( $settings['tracking_tiktok_events_enabled'] ) && ! empty( $settings['tracking_tiktok_pixel_id'] ) && ! empty( $settings['tracking_tiktok_access_token'] );
	}

	/**
	 * Renders a compact provider connection badge.
	 *
	 * @param bool $active Active status.
	 * @return void
	 */
	private function render_status_badge( $active ) {
		?>
		<span class="bsp-tracking-status-badge <?php echo $active ? 'is-active' : 'is-inactive'; ?>">
			<?php echo esc_html( $active ? __( 'Active', 'borbila-safeorder' ) : __( 'Not connected', 'borbila-safeorder' ) ); ?>
		</span>
		<?php
	}

	/**
	 * Renders status cards.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_status_grid( $settings ) {
		$cards = array(
			array( 'label' => __( 'Module', 'borbila-safeorder' ), 'value' => self::is_enabled() ? __( 'Enabled', 'borbila-safeorder' ) : __( 'Disabled', 'borbila-safeorder' ), 'tone' => self::is_enabled() ? 'success' : 'warning' ),
			array( 'label' => __( 'Browser', 'borbila-safeorder' ), 'value' => ! empty( $settings['tracking_enable_browser_events'] ) ? __( 'On', 'borbila-safeorder' ) : __( 'Off', 'borbila-safeorder' ), 'tone' => ! empty( $settings['tracking_enable_browser_events'] ) ? 'success' : 'warning' ),
			array( 'label' => __( 'Server APIs', 'borbila-safeorder' ), 'value' => $this->has_server_provider() ? __( 'Connected', 'borbila-safeorder' ) : __( 'Not connected', 'borbila-safeorder' ), 'tone' => $this->has_server_provider() ? 'success' : 'neutral' ),
			array( 'label' => __( 'Debug', 'borbila-safeorder' ), 'value' => ! empty( $settings['tracking_debug_mode'] ) ? __( 'Logging', 'borbila-safeorder' ) : __( 'Quiet', 'borbila-safeorder' ), 'tone' => ! empty( $settings['tracking_debug_mode'] ) ? 'warning' : 'neutral' ),
		);
		?>
		<div class="bos-stats-grid bsp-tracking-status-grid">
			<?php foreach ( $cards as $card ) : ?>
				<div class="bos-stat bos-stat-<?php echo esc_attr( $card['tone'] ); ?>">
					<span><?php echo esc_html( $card['label'] ); ?></span>
					<strong><?php echo esc_html( $card['value'] ); ?></strong>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Renders event matrix.
	 *
	 * @return void
	 */
	private function render_event_matrix() {
		$events = array(
			'PageView'         => __( 'All frontend pages, with product/checkout context when available.', 'borbila-safeorder' ),
			'ViewContent'      => __( 'WooCommerce single product pages.', 'borbila-safeorder' ),
			'AddToCart'        => __( 'WooCommerce add-to-cart hook, including AJAX cart actions.', 'borbila-safeorder' ),
			'InitiateCheckout' => __( 'Checkout page visits before order received.', 'borbila-safeorder' ),
			'Purchase'         => __( 'Order creation with order total, currency, and items.', 'borbila-safeorder' ),
		);
		?>
		<table class="widefat fixed striped bos-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Event', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Trigger', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Browser', 'borbila-safeorder' ); ?></th>
					<th><?php esc_html_e( 'Server', 'borbila-safeorder' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $events as $event => $trigger ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $event ); ?></strong></td>
						<td><?php echo esc_html( $trigger ); ?></td>
						<td><?php echo 'AddToCart' === $event ? esc_html__( 'Server only', 'borbila-safeorder' ) : esc_html__( 'Yes', 'borbila-safeorder' ); ?></td>
						<td><?php esc_html_e( 'Yes', 'borbila-safeorder' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Preserves values from the tabs that are not visible during this save.
	 *
	 * @param array $settings Settings.
	 * @param array $visible_keys Visible setting keys.
	 * @return void
	 */
	private function render_preserved_tracking_fields( $settings, $visible_keys ) {
		$section = BOS_Settings::sections()['server_tracking'];
		$visible = array_fill_keys( $visible_keys, true );

		foreach ( $section['keys'] as $key ) {
			if ( isset( $visible[ $key ] ) ) {
				continue;
			}

			$value = isset( $settings[ $key ] ) ? $settings[ $key ] : '';
			printf(
				'<input type="hidden" name="%1$s" value="%2$s" />',
				esc_attr( $key ),
				esc_attr( is_scalar( $value ) ? (string) $value : '' )
			);
		}
	}

	/**
	 * Renders a switch field.
	 *
	 * @param string $name Name.
	 * @param string $label Label.
	 * @param mixed  $checked Checked value.
	 * @param string $description Description.
	 * @return void
	 */
	private function render_switch_field( $name, $label, $checked, $description = '' ) {
		?>
		<label class="bos-switch-row">
			<span><?php echo esc_html( $label ); ?></span>
			<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( 1, absint( $checked ) ); ?> />
			<i aria-hidden="true"></i>
		</label>
		<?php if ( $description ) : ?>
			<p class="description bsp-tracking-field-description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders a text/password/url field.
	 *
	 * @param string $name Name.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $placeholder Placeholder.
	 * @param string $description Description.
	 * @param string $type Input type.
	 * @param string $inputmode Input mode.
	 * @return void
	 */
	private function render_text_field( $name, $label, $value, $placeholder = '', $description = '', $type = 'text', $inputmode = '' ) {
		?>
		<label class="bos-field">
			<span><?php echo esc_html( $label ); ?></span>
			<input
				type="<?php echo esc_attr( $type ); ?>"
				name="<?php echo esc_attr( $name ); ?>"
				value="<?php echo esc_attr( $value ); ?>"
				placeholder="<?php echo esc_attr( $placeholder ); ?>"
				<?php echo $inputmode ? 'inputmode="' . esc_attr( $inputmode ) . '"' : ''; ?>
				autocomplete="off"
			/>
		</label>
		<?php if ( $description ) : ?>
			<p class="description bsp-tracking-field-description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Gets current URL.
	 *
	 * @return string
	 */
	private function get_current_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';

		return esc_url_raw( home_url( $uri ) );
	}

	/**
	 * Gets client IP.
	 *
	 * @return string
	 */
	private function get_client_ip() {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $key ) {
			if ( empty( $_SERVER[ $key ] ) ) {
				continue;
			}

			$value = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			$ip    = trim( explode( ',', $value )[0] );

			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}

		return '';
	}

	/**
	 * Gets user agent.
	 *
	 * @return string
	 */
	private function get_user_agent() {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	}

	/**
	 * Gets current user's email.
	 *
	 * @return string
	 */
	private function get_current_user_email() {
		$user = is_user_logged_in() ? wp_get_current_user() : null;

		return $user && ! empty( $user->user_email ) ? sanitize_email( $user->user_email ) : '';
	}

	/**
	 * Gets or creates a local session ID.
	 *
	 * @return string
	 */
	private function get_session_id() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			$customer_id = WC()->session->get_customer_id();

			if ( $customer_id ) {
				return sanitize_text_field( $customer_id );
			}
		}

		if ( empty( $_COOKIE[ self::SESSION_COOKIE ] ) && ! headers_sent() ) {
			$id = wp_generate_uuid4();
			wc_setcookie( self::SESSION_COOKIE, $id, time() + 30 * DAY_IN_SECONDS );
			$_COOKIE[ self::SESSION_COOKIE ] = $id;
		}

		return isset( $_COOKIE[ self::SESSION_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::SESSION_COOKIE ] ) ) : wp_generate_uuid4();
	}

	/**
	 * Gets GA client ID from cookie or session.
	 *
	 * @return string
	 */
	private function get_ga_client_id() {
		if ( ! empty( $_COOKIE['_ga'] ) ) {
			$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE['_ga'] ) ) );

			if ( count( $parts ) >= 4 ) {
				return $parts[ count( $parts ) - 2 ] . '.' . $parts[ count( $parts ) - 1 ];
			}
		}

		return $this->get_session_id();
	}

	/**
	 * Gets GA session ID.
	 *
	 * @return int
	 */
	private function get_ga_session_id() {
		return absint( crc32( $this->get_session_id() ) );
	}

	/**
	 * Gets Meta fbc value.
	 *
	 * @param array $event Event.
	 * @return string
	 */
	private function get_fbc( $event ) {
		if ( ! empty( $_COOKIE['_fbc'] ) ) {
			return sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) );
		}

		$touch = isset( $event['traffic_touch'] ) && is_array( $event['traffic_touch'] ) ? $event['traffic_touch'] : array();

		if ( empty( $touch['fbclid'] ) ) {
			return '';
		}

		return 'fb.1.' . absint( $event['time'] * 1000 ) . '.' . sanitize_text_field( $touch['fbclid'] );
	}

	/**
	 * Gets TikTok click ID.
	 *
	 * @param array $event Event.
	 * @return string
	 */
	private function get_tiktok_click_id( $event ) {
		if ( ! empty( $_COOKIE['ttclid'] ) ) {
			return sanitize_text_field( wp_unslash( $_COOKIE['ttclid'] ) );
		}

		$touch = isset( $event['traffic_touch'] ) && is_array( $event['traffic_touch'] ) ? $event['traffic_touch'] : array();

		return ! empty( $touch['ttclid'] ) ? sanitize_text_field( $touch['ttclid'] ) : '';
	}

	/**
	 * Hashes a match-key value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function hash_value( $value ) {
		$value = strtolower( trim( (string) $value ) );

		return $value ? hash( 'sha256', $value ) : '';
	}

	/**
	 * Normalizes money values.
	 *
	 * @param mixed $value Value.
	 * @return float
	 */
	private function normalize_money( $value ) {
		return (float) wc_format_decimal( $value );
	}

	/**
	 * Removes empty values recursively.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	private function filter_empty_recursive( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$filtered = array();

		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = $this->filter_empty_recursive( $value );
			}

			if ( '' === $value || null === $value || array() === $value ) {
				continue;
			}

			$filtered[ $key ] = $value;
		}

		return $filtered;
	}

	/**
	 * Writes debug logs through WooCommerce logger when available.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private function debug_log( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->debug( $message, array( 'source' => self::LOGGER_SOURCE ) );
		}
	}
}
