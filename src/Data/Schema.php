<?php
/**
 * Database schema installer and upgrader for VeloX Subscriptions.
 *
 * Uses normalized relational tables so subscription queries and MRR reports
 * never rely on slow multi-join postmeta queries.
 *
 * @package VeloX\Subscriptions\Data
 */

namespace VeloX\Subscriptions\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Schema class.
 */
class Schema {

	/**
	 * Table suffix constants.
	 */
	public const TABLE_SUBSCRIPTIONS = 'velox_sub_subscriptions';
	public const TABLE_ITEMS         = 'velox_sub_items';
	public const TABLE_EVENTS        = 'velox_sub_events';

	/**
	 * Get full prefixed table name.
	 *
	 * @param string $suffix Table suffix constant.
	 * @return string
	 */
	public static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . $suffix;
	}

	/**
	 * Install or update tables via dbDelta.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$subs_table      = self::table( self::TABLE_SUBSCRIPTIONS );
		$items_table     = self::table( self::TABLE_ITEMS );
		$events_table    = self::table( self::TABLE_EVENTS );

		$sql_subs = "CREATE TABLE {$subs_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			subscription_key varchar(64) NOT NULL,
			parent_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(32) NOT NULL DEFAULT 'pending',
			currency char(3) NOT NULL DEFAULT 'USD',
			billing_period varchar(16) NOT NULL DEFAULT 'month',
			billing_interval smallint(5) unsigned NOT NULL DEFAULT 1,
			billing_length smallint(5) unsigned NOT NULL DEFAULT 0,
			trial_period varchar(16) NOT NULL DEFAULT '',
			trial_length smallint(5) unsigned NOT NULL DEFAULT 0,
			signup_fee_minor bigint(20) NOT NULL DEFAULT 0,
			subtotal_minor bigint(20) NOT NULL DEFAULT 0,
			discount_minor bigint(20) NOT NULL DEFAULT 0,
			shipping_minor bigint(20) NOT NULL DEFAULT 0,
			tax_minor bigint(20) NOT NULL DEFAULT 0,
			total_minor bigint(20) NOT NULL DEFAULT 0,
			payment_method varchar(64) NOT NULL DEFAULT '',
			payment_method_title varchar(191) NOT NULL DEFAULT '',
			payment_token_id bigint(20) unsigned NOT NULL DEFAULT 0,
			is_manual tinyint(1) NOT NULL DEFAULT 0,
			cycles_completed int(10) unsigned NOT NULL DEFAULT 0,
			retry_count smallint(5) unsigned NOT NULL DEFAULT 0,
			start_gmt datetime NULL DEFAULT NULL,
			trial_end_gmt datetime NULL DEFAULT NULL,
			next_payment_gmt datetime NULL DEFAULT NULL,
			last_payment_gmt datetime NULL DEFAULT NULL,
			end_gmt datetime NULL DEFAULT NULL,
			paused_gmt datetime NULL DEFAULT NULL,
			cancelled_gmt datetime NULL DEFAULT NULL,
			cancel_reason varchar(191) NOT NULL DEFAULT '',
			cancel_feedback text NULL,
			lock_token varchar(64) NOT NULL DEFAULT '',
			lock_expires_gmt datetime NULL DEFAULT NULL,
			meta_json longtext NULL,
			created_gmt datetime NOT NULL,
			updated_gmt datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_sub_key (subscription_key),
			KEY idx_customer_status (customer_id, status),
			KEY idx_status_next_payment (status, next_payment_gmt),
			KEY idx_parent_order (parent_order_id)
		) {$charset_collate};";

		$sql_items = "CREATE TABLE {$items_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			subscription_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			product_name varchar(255) NOT NULL,
			quantity int(10) unsigned NOT NULL DEFAULT 1,
			unit_price_minor bigint(20) NOT NULL DEFAULT 0,
			subtotal_minor bigint(20) NOT NULL DEFAULT 0,
			total_minor bigint(20) NOT NULL DEFAULT 0,
			tax_minor bigint(20) NOT NULL DEFAULT 0,
			meta_json longtext NULL,
			PRIMARY KEY  (id),
			KEY idx_subscription_id (subscription_id),
			KEY idx_product_id (product_id)
		) {$charset_collate};";

		$sql_events = "CREATE TABLE {$events_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			subscription_id bigint(20) unsigned NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event_type varchar(64) NOT NULL,
			actor varchar(64) NOT NULL DEFAULT 'system',
			message text NOT NULL,
			context_json longtext NULL,
			created_gmt datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_subscription_created (subscription_id, created_gmt),
			KEY idx_event_type (event_type)
		) {$charset_collate};";

		dbDelta( $sql_subs );
		dbDelta( $sql_items );
		dbDelta( $sql_events );

		update_option( 'velox_sub_db_version', VELOX_SUB_DB_VERSION, false );
	}

	/**
	 * Upgrade schema when DB version constant changes.
	 */
	public static function maybe_upgrade(): void {
		$installed = get_option( 'velox_sub_db_version', '' );
		if ( VELOX_SUB_DB_VERSION !== $installed ) {
			self::install();
		}
	}
}
