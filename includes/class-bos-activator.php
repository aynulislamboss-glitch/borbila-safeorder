<?php
/**
 * Activation routines.
 *
 * @package Borbila_SafeOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates plugin tables and default settings.
 */
class BOS_Activator {

	/**
	 * Runs on plugin activation.
	 *
	 * @return void
	 */
	public static function activate() {
		self::create_tables();
		self::ensure_default_settings();
		self::schedule_events();
		update_option( 'bos_db_version', BOS_VERSION );
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'bos_process_abandoned_carts' );
		wp_clear_scheduled_hook( 'bos_cleanup_old_recovery_data' );
		wp_clear_scheduled_hook( 'bsp_daily_cleanup' );
	}

	/**
	 * Creates or upgrades tables when plugin version changes.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		$db_version = get_option( 'bos_db_version', '0' );

		if ( version_compare( $db_version, BOS_VERSION, '<' ) ) {
			self::activate();
		} else {
			self::maybe_create_missing_tables();
			self::schedule_events();
		}
	}

	/**
	 * Adds plugin cron intervals.
	 *
	 * @param array $schedules Cron schedules.
	 * @return array
	 */
	public static function add_cron_schedules( $schedules ) {
		$schedules['bos_every_fifteen_minutes'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes', 'borbila-safeorder' ),
		);

		return $schedules;
	}

	/**
	 * Creates plugin database tables.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		$charset_collate  = $wpdb->get_charset_collate();
		$blocked_table    = $wpdb->prefix . 'borbila_blocked_customers';
		$logs_table       = $wpdb->prefix . 'borbila_fraud_logs';
		$incomplete_table = $wpdb->prefix . 'borbila_incomplete_orders';
		$funnel_table     = $wpdb->prefix . 'borbila_funnel_events';

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql_blocked = "CREATE TABLE {$blocked_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(20) NOT NULL,
			value varchar(191) NOT NULL,
			reason text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY type_value (type, value),
			KEY type (type),
			KEY value (value)
		) {$charset_collate};";

		$sql_logs = "CREATE TABLE {$logs_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			type varchar(50) NOT NULL,
			phone varchar(32) NULL,
			email varchar(191) NULL,
			ip varchar(45) NULL,
			order_id bigint(20) unsigned NULL,
			message text NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY type (type),
			KEY phone (phone),
			KEY email (email),
			KEY ip (ip),
			KEY order_id (order_id)
		) {$charset_collate};";

		$sql_incomplete = "CREATE TABLE {$incomplete_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			phone varchar(32) NOT NULL,
			email varchar(191) NULL,
			customer_name varchar(191) NULL,
			address text NULL,
			session_key varchar(191) NULL,
			cart_data longtext NULL,
			total_amount decimal(18,6) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			PRIMARY KEY  (id),
			KEY phone (phone),
			KEY email (email),
			KEY session_key (session_key),
			KEY created_at (created_at),
			KEY status (status)
		) {$charset_collate};";

		$sql_funnel = "CREATE TABLE {$funnel_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_type varchar(50) NOT NULL,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			session_id varchar(191) NULL,
			phone varchar(32) NULL,
			email varchar(191) NULL,
			traffic_source varchar(50) NULL,
			utm_source varchar(191) NULL,
			utm_campaign varchar(191) NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_type (event_type),
			KEY product_id (product_id),
			KEY order_id (order_id),
			KEY session_id (session_id),
			KEY created_at (created_at),
			KEY traffic_source (traffic_source),
			KEY utm_campaign (utm_campaign)
		) {$charset_collate};";

		dbDelta( $sql_blocked );
		dbDelta( $sql_logs );
		dbDelta( $sql_incomplete );
		dbDelta( $sql_funnel );
		self::maybe_add_incomplete_order_columns();
	}

	/**
	 * Creates new tables added after the current installed DB version.
	 *
	 * @return void
	 */
	private static function maybe_create_missing_tables() {
		global $wpdb;

		$tables = array(
			$wpdb->prefix . 'borbila_blocked_customers',
			$wpdb->prefix . 'borbila_fraud_logs',
			$wpdb->prefix . 'borbila_incomplete_orders',
			$wpdb->prefix . 'borbila_funnel_events',
		);

		foreach ( $tables as $table ) {
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

			if ( $table !== $exists ) {
				self::create_tables();
				return;
			}
		}

		self::maybe_add_incomplete_order_columns();
	}

	/**
	 * Adds newer incomplete order columns to existing installations.
	 *
	 * @return void
	 */
	private static function maybe_add_incomplete_order_columns() {
		global $wpdb;

		$table = $wpdb->prefix . 'borbila_incomplete_orders';

		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return;
		}

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 );
		$columns = is_array( $columns ) ? $columns : array();

		if ( ! in_array( 'customer_name', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD customer_name varchar(191) NULL AFTER email" );
		}

		if ( ! in_array( 'address', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD address text NULL AFTER customer_name" );
		}

		if ( ! in_array( 'session_key', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD session_key varchar(191) NULL AFTER address" );
			$wpdb->query( "ALTER TABLE {$table} ADD INDEX session_key (session_key)" );
		}
	}

	/**
	 * Creates default plugin settings when absent.
	 *
	 * @return void
	 */
	private static function ensure_default_settings() {
		$settings = get_option( BOS_Settings::OPTION_NAME, false );

		if ( false === $settings ) {
			add_option( BOS_Settings::OPTION_NAME, BOS_Settings::defaults() );
			return;
		}

		if ( is_array( $settings ) ) {
			update_option( BOS_Settings::OPTION_NAME, wp_parse_args( $settings, BOS_Settings::defaults() ) );
		}
	}

	/**
	 * Schedules plugin cron jobs.
	 *
	 * @return void
	 */
	private static function schedule_events() {
		wp_clear_scheduled_hook( 'bos_process_abandoned_carts' );
		wp_clear_scheduled_hook( 'bos_cleanup_old_recovery_data' );

		if ( ! wp_next_scheduled( 'bsp_daily_cleanup' ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', 'bsp_daily_cleanup' );
		}
	}
}
