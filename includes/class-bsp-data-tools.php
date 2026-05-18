<?php
/**
 * Settings import and export tools.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides administrator-only settings import/export.
 */
class BSP_Data_Tools {

	/**
	 * Analytics service retained for constructor compatibility.
	 *
	 * @var BSP_Analytics|null
	 */
	private $analytics;

	/**
	 * Constructor.
	 *
	 * @param BSP_Analytics|null $analytics Analytics service.
	 */
	public function __construct( $analytics = null ) {
		$this->analytics = $analytics;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 35 );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_post_bsp_export_settings', array( $this, 'handle_export_settings' ) );
		add_action( 'admin_post_bsp_import_settings', array( $this, 'handle_import_settings' ) );
		add_action( 'bsp_daily_cleanup', array( __CLASS__, 'run_cleanup' ) );
	}

	/**
	 * Registers the import/export page.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			'bos-dashboard',
			__( 'Import / Export', 'borbila-safeorder' ),
			__( 'Import / Export', 'borbila-safeorder' ),
			BOS_Admin::capability( 'manage' ),
			'bos-import-export',
			array( $this, 'render_page' ),
			60
		);
	}

	/**
	 * Renders admin notices.
	 *
	 * @return void
	 */
	public function render_notice() {
		if ( empty( $_GET['bsp_data_notice'] ) ) {
			return;
		}

		$type    = isset( $_GET['bsp_notice_type'] ) && 'error' === sanitize_key( wp_unslash( $_GET['bsp_notice_type'] ) ) ? 'error' : 'success';
		$message = sanitize_text_field( rawurldecode( wp_unslash( $_GET['bsp_data_notice'] ) ) );

		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * Renders the import/export page.
	 *
	 * @return void
	 */
	public function render_page() {
		$this->guard();
		?>
		<div class="wrap bos-wrap">
			<?php BOS_Admin::render_header( __( 'Import / Export', 'borbila-safeorder' ), __( 'Export and import SafeOrder settings.', 'borbila-safeorder' ) ); ?>

			<section class="bos-card" id="bsp-export-import">
				<div class="bos-card-head"><h2><?php esc_html_e( 'Settings Import / Export', 'borbila-safeorder' ); ?></h2></div>
				<div class="bos-card-body bos-tool-stack">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="bsp_export_settings" />
						<?php wp_nonce_field( 'bsp_export_settings' ); ?>
						<button type="submit" class="button button-primary bos-primary"><?php esc_html_e( 'Export Settings', 'borbila-safeorder' ); ?></button>
					</form>

					<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="bsp_import_settings" />
						<?php wp_nonce_field( 'bsp_import_settings' ); ?>
						<label class="bos-field">
							<span><?php esc_html_e( 'Import settings JSON', 'borbila-safeorder' ); ?></span>
							<input type="file" name="bsp_settings_file" accept="application/json,.json" required />
						</label>
						<button type="submit" class="button"><?php esc_html_e( 'Import Settings', 'borbila-safeorder' ); ?></button>
					</form>
				</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Exports settings JSON.
	 *
	 * @return void
	 */
	public function handle_export_settings() {
		$this->guard_action( 'bsp_export_settings' );
		$this->send_json_download( 'borbila-settings-' . current_time( 'Ymd-His' ) . '.json', array( 'settings' => BOS_Settings::get_settings(), 'version' => BOS_VERSION ) );
	}

	/**
	 * Imports settings JSON.
	 *
	 * @return void
	 */
	public function handle_import_settings() {
		$this->guard_action( 'bsp_import_settings' );
		$data = $this->read_uploaded_json( 'bsp_settings_file' );

		if ( is_wp_error( $data ) ) {
			$this->redirect_notice( $data->get_error_message(), 'error' );
		}

		$settings = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : $data;
		update_option( BOS_Settings::OPTION_NAME, $this->sanitize_settings( $settings ) );
		$this->redirect_notice( __( 'Settings imported.', 'borbila-safeorder' ), 'success' );
	}

	/**
	 * Runs daily cleanup in the background.
	 *
	 * @param bool $manual Manual run.
	 * @return void
	 */
	public static function run_cleanup( $manual = false ) {
		global $wpdb;

		$settings = BOS_Settings::get_settings();

		if ( ! $manual && empty( $settings['auto_cleanup_enabled'] ) ) {
			return;
		}

		$now     = current_time( 'timestamp' );
		$queries = array(
			array( BOS_Logger::table_name(), 'created_at', max( 1, absint( $settings['cleanup_logs_days'] ) ), '' ),
			array( BOS_Incomplete_Orders::table_name(), 'created_at', max( 1, absint( $settings['cleanup_incomplete_days'] ) ), " AND status IN ('recovered', 'expired')" ),
			array( BSP_Analytics::funnel_table_name(), 'created_at', max( 1, absint( $settings['cleanup_funnel_days'] ) ), '' ),
		);

		foreach ( $queries as $query ) {
			list( $table, $column, $days, $extra ) = $query;
			$cutoff = date( 'Y-m-d H:i:s', $now - ( $days * DAY_IN_SECONDS ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$column} < %s{$extra}", $cutoff ) );
		}
	}

	/**
	 * Reads uploaded JSON safely.
	 *
	 * @param string $field Field name.
	 * @return array|WP_Error
	 */
	private function read_uploaded_json( $field ) {
		if ( empty( $_FILES[ $field ] ) || empty( $_FILES[ $field ]['tmp_name'] ) || ! is_uploaded_file( $_FILES[ $field ]['tmp_name'] ) ) {
			return new WP_Error( 'bsp_missing_file', __( 'JSON file is required.', 'borbila-safeorder' ) );
		}

		$file = $_FILES[ $field ];
		$name = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( 'json' !== $ext || ! empty( $file['error'] ) || ( isset( $file['size'] ) && $file['size'] > 10 * MB_IN_BYTES ) ) {
			return new WP_Error( 'bsp_invalid_file', __( 'Upload a valid JSON file under 10 MB.', 'borbila-safeorder' ) );
		}

		$content = file_get_contents( $file['tmp_name'] );
		$data    = json_decode( $content, true );

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'bsp_invalid_json', __( 'Invalid JSON file.', 'borbila-safeorder' ) );
		}

		return $data;
	}

	/**
	 * Sanitizes settings array.
	 *
	 * @param array $settings Raw settings.
	 * @return array
	 */
	private function sanitize_settings( $settings ) {
		$handler  = new BOS_Settings( null, null );
		$defaults = BOS_Settings::defaults();
		$clean    = array();

		foreach ( $defaults as $key => $default ) {
			$clean[ $key ] = array_key_exists( $key, $settings ) ? $handler->sanitize_setting_value( $key, $settings[ $key ] ) : $default;
		}

		return $clean;
	}

	/**
	 * Sends a JSON download.
	 *
	 * @param string $filename Filename.
	 * @param array  $data     Data.
	 * @return void
	 */
	private function send_json_download( $filename, $data ) {
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . sanitize_file_name( $filename ) );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT );
		exit;
	}

	/**
	 * Guards action requests.
	 *
	 * @param string $nonce_action Nonce action.
	 * @return void
	 */
	private function guard_action( $nonce_action ) {
		if ( ! BOS_Admin::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage import/export.', 'borbila-safeorder' ) );
		}

		check_admin_referer( $nonce_action );
	}

	/**
	 * Guards page access.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! BOS_Admin::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'borbila-safeorder' ) );
		}
	}

	/**
	 * Redirects with notice.
	 *
	 * @param string $message Message.
	 * @param string $type    Type.
	 * @return void
	 */
	private function redirect_notice( $message, $type ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'            => 'bos-import-export',
					'bsp_data_notice' => rawurlencode( $message ),
					'bsp_notice_type' => 'error' === $type ? 'error' : 'success',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
