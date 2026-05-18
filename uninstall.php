<?php
/**
 * Uninstall safety for Borbila SafeOrder.
 *
 * @package Borbila_SafeOrder
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$settings = get_option( 'bos_settings', array() );

wp_clear_scheduled_hook( 'bos_process_abandoned_carts' );
wp_clear_scheduled_hook( 'bos_cleanup_old_recovery_data' );
wp_clear_scheduled_hook( 'bsp_daily_cleanup' );

if ( empty( $settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$tables = array(
	$wpdb->prefix . 'borbila_blocked_customers',
	$wpdb->prefix . 'borbila_fraud_logs',
	$wpdb->prefix . 'borbila_incomplete_orders',
	$wpdb->prefix . 'borbila_abandoned_carts',
	$wpdb->prefix . 'borbila_reminders',
	$wpdb->prefix . 'borbila_funnel_events',
);

foreach ( $tables as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}

delete_option( 'bos_settings' );
delete_option( 'bos_db_version' );
delete_option( 'bsp_courier_builtin_usage_count' );
delete_option( 'bsp_courier_settings' );

$meta_keys = array(
	'_bos_suspicious',
	'_bos_suspicious_reason',
	'_bos_suspicious_marked_at',
	'_bos_suspicious_marked_by',
	'_bos_order_tags',
	'_bos_order_tags_text',
	'_bos_automation_notes_added',
	'_bos_partial_payment_enabled',
	'_bos_original_total',
	'_bos_advance_paid',
	'_bos_due_amount',
	'_bos_partial_payment_mode',
	'advance_paid',
	'due_amount',
	'_borbila_product_cost',
	'_borbila_packaging_cost',
	'_borbila_courier_charge',
	'_borbila_return_loss',
	'_borbila_revenue',
	'_borbila_product_cost_total',
	'_borbila_packaging_cost_total',
	'_borbila_courier_charge_total',
	'_borbila_transaction_cost',
	'_borbila_net_profit',
	'_borbila_utm_source',
	'_borbila_utm_medium',
	'_borbila_utm_campaign',
	'_borbila_utm_content',
	'_borbila_utm_term',
	'_borbila_fbclid',
	'_borbila_ttclid',
	'_borbila_gclid',
	'_borbila_traffic_source',
	'_bsp_courier_provider',
	'_bsp_steadfast_invoice',
	'_bsp_steadfast_consignment_id',
	'_bsp_steadfast_tracking_code',
	'_bsp_steadfast_status',
	'_bsp_steadfast_sent_at',
	'_bsp_steadfast_last_checked_at',
	'_bsp_pathao_merchant_order_id',
	'_bsp_pathao_consignment_id',
	'_bsp_pathao_status',
	'_bsp_pathao_delivery_fee',
	'_bsp_pathao_sent_at',
	'_bsp_pathao_last_checked_at',
	'_bsp_tracking_purchase_event_id',
	'_bsp_tracking_purchase_sent_at',
);

$placeholders = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ({$placeholders})", $meta_keys ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s", 'bsp_dismissed_notifications' ) );
