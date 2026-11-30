<?php
/**
 * Uninstall routine for VeloX - Subscriptions for WooCommerce.
 *
 * Only removes database tables and options when the store owner explicitly opts in
 * via Settings -> "Delete all data on uninstall".
 *
 * @package VeloX\Subscriptions
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$velox_sub_settings = get_option( 'velox_sub_settings', array() );
if ( ! is_array( $velox_sub_settings ) || empty( $velox_sub_settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$velox_sub_tables = array(
	$wpdb->prefix . 'velox_sub_events',
	$wpdb->prefix . 'velox_sub_items',
	$wpdb->prefix . 'velox_sub_subscriptions',
);

foreach ( $velox_sub_tables as $velox_sub_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clean uninstall schema removal.
	$wpdb->query( "DROP TABLE IF EXISTS `{$velox_sub_table}`" );
}

$velox_sub_options = array(
	'velox_sub_settings',
	'velox_sub_db_version',
	'velox_sub_flush_rewrite_rules',
	'velox_sub_health_last_report',
);

foreach ( $velox_sub_options as $velox_sub_option ) {
	delete_option( $velox_sub_option );
}
