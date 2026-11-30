<?php
/**
 * Repository for Subscription, SubscriptionItem, and Event audit persistence.
 *
 * @package VeloX\Subscriptions\Data
 */

namespace VeloX\Subscriptions\Data;

use VeloX\Subscriptions\Domain\BillingSchedule;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionItem;
use VeloX\Subscriptions\Domain\SubscriptionStatus;

defined( 'ABSPATH' ) || exit;

/**
 * SubscriptionRepository class.
 */
class SubscriptionRepository {

	protected const CACHE_GROUP = 'velox_sub';

	/**
	 * Insert a new subscription and its line items.
	 *
	 * @param Subscription $subscription Domain object.
	 * @return int Inserted subscription ID (0 on failure).
	 */
	public function create( Subscription $subscription ): int {
		global $wpdb;

		$now_gmt = gmdate( 'Y-m-d H:i:s' );
		if ( '' === $subscription->subscription_key ) {
			$subscription->subscription_key = 'vxsub_' . wp_generate_password( 20, false, false );
		}
		if ( '' === $subscription->created_gmt ) {
			$subscription->created_gmt = $now_gmt;
		}
		$subscription->updated_gmt = $now_gmt;

		$table = Schema::table( Schema::TABLE_SUBSCRIPTIONS );
		$row   = $subscription->to_row();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Dedicated plugin table insert.
		$inserted = $wpdb->insert( $table, $row );
		if ( false === $inserted ) {
			return 0;
		}

		$subscription->id = (int) $wpdb->insert_id;

		foreach ( $subscription->items as $item ) {
			$item->subscription_id = $subscription->id;
			$this->insert_item( $item );
		}

		$this->flush_cache( $subscription->id, $subscription->customer_id );

		return $subscription->id;
	}

	/**
	 * Update an existing subscription row.
	 *
	 * @param Subscription $subscription Domain object.
	 * @return bool
	 */
	public function update( Subscription $subscription ): bool {
		global $wpdb;

		if ( $subscription->id <= 0 ) {
			return false;
		}

		$subscription->updated_gmt = gmdate( 'Y-m-d H:i:s' );
		$table                     = Schema::table( Schema::TABLE_SUBSCRIPTIONS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated plugin table update.
		$updated = $wpdb->update(
			$table,
			$subscription->to_row(),
			array( 'id' => $subscription->id ),
			null,
			array( '%d' )
		);

		$this->flush_cache( $subscription->id, $subscription->customer_id );

		return false !== $updated;
	}

	/**
	 * Insert a line item for a subscription.
	 *
	 * @param SubscriptionItem $item Line item entity.
	 * @return int Inserted item ID.
	 */
	public function insert_item( SubscriptionItem $item ): int {
		global $wpdb;

		$items_table = Schema::table( Schema::TABLE_ITEMS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Dedicated plugin table insert.
		$inserted = $wpdb->insert( $items_table, $item->to_row() );
		if ( false === $inserted ) {
			return 0;
		}

		$item->id = (int) $wpdb->insert_id;
		$this->flush_cache( $item->subscription_id );

		return $item->id;
	}

	/**
	 * Replace all line items on a subscription (used on plan switching).
	 *
	 * @param int                $subscription_id Subscription ID.
	 * @param SubscriptionItem[] $items           New items.
	 */
	public function replace_items( int $subscription_id, array $items ): void {
		global $wpdb;

		$items_table = Schema::table( Schema::TABLE_ITEMS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated plugin table delete before replace.
		$wpdb->delete( $items_table, array( 'subscription_id' => $subscription_id ), array( '%d' ) );

		foreach ( $items as $item ) {
			$item->subscription_id = $subscription_id;
			$this->insert_item( $item );
		}

		$this->flush_cache( $subscription_id );
	}

	/**
	 * Fetch a single subscription with items (cached).
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return Subscription|null
	 */
	public function find( int $subscription_id ): ?Subscription {
		global $wpdb;

		if ( $subscription_id <= 0 ) {
			return null;
		}

		$cache_key = 'sub_' . $subscription_id;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( $cached instanceof Subscription ) {
			return clone $cached;
		}

		$subs_table = Schema::table( Schema::TABLE_SUBSCRIPTIONS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Cached lookup on custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $subs_table, $subscription_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}

		$items = $this->get_items( $subscription_id );
		$sub   = Subscription::from_row( $row, $items );

		wp_cache_set( $cache_key, $sub, self::CACHE_GROUP, 300 );
		return clone $sub;
	}

	/**
	 * Find all subscriptions created from a specific parent order ID.
	 *
	 * @param int $parent_order_id WooCommerce Order ID.
	 * @return Subscription[]
	 */
	public function find_by_parent_order( int $parent_order_id ): array {
		global $wpdb;

		$subs_table = Schema::table( Schema::TABLE_SUBSCRIPTIONS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lookup by indexed parent_order_id.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE parent_order_id = %d ORDER BY id ASC', $subs_table, $parent_order_id ) );

		$results = array();
		foreach ( $ids as $id ) {
			$sub = $this->find( (int) $id );
			if ( null !== $sub ) {
				$results[] = $sub;
			}
		}
		return $results;
	}

	/**
	 * Fetch line items for a subscription.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return SubscriptionItem[]
	 */
	public function get_items( int $subscription_id ): array {
		global $wpdb;

		$items_table = Schema::table( Schema::TABLE_ITEMS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed lookup on dedicated items table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE subscription_id = %d ORDER BY id ASC', $items_table, $subscription_id ), ARRAY_A );

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$items[] = SubscriptionItem::from_row( $row );
			}
		}
		return $items;
	}

	/**
	 * Query subscriptions for a customer (My Account list).
	 *
	 * @param int $customer_id WP user ID.
	 * @param int $limit       Max rows.
	 * @param int $offset      Offset.
	 * @return Subscription[]
	 */
	public function find_by_customer( int $customer_id, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		if ( $customer_id <= 0 ) {
			return array();
		}

		$subs_table = Schema::table( Schema::TABLE_SUBSCRIPTIONS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated customer lookup.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE customer_id = %d ORDER BY id DESC LIMIT %d OFFSET %d',
				$subs_table,
				$customer_id,
				$limit,
				$offset
			)
		);

		$list = array();
		foreach ( $ids as $id ) {
			$sub = $this->find( (int) $id );
			if ( null !== $sub ) {
				$list[] = $sub;
			}
		}
		return $list;
	}

	/**
	 * Paginated admin query with optional status and search filters.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array{items: Subscription[], total: int}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
		$search = isset( $args['search'] ) ? sanitize_text_field( (string) $args['search'] ) : '';
		$limit  = max( 1, min( 200, (int) ( $args['limit'] ?? 20 ) ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$subs_table = Schema::table( Schema::TABLE_SUBSCRIPTIONS );
		$has_status = ( '' !== $status && SubscriptionStatus::is_valid( $status ) ) ? 1 : 0;
		$status_val = 1 === $has_status ? $status : '';
		$has_num    = ( '' !== $search && is_numeric( $search ) ) ? 1 : 0;
		$num_val    = 1 === $has_num ? absint( $search ) : 0;
		$has_text   = ( '' !== $search && ! is_numeric( $search ) ) ? 1 : 0;
		$like_val   = 1 === $has_text ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated filtered admin query.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE ( 0 = %d OR status = %s ) AND ( 0 = %d OR id = %d OR parent_order_id = %d OR customer_id = %d ) AND ( 0 = %d OR subscription_key LIKE %s OR payment_method LIKE %s )',
				$subs_table,
				$has_status,
				$status_val,
				$has_num,
				$num_val,
				$num_val,
				$num_val,
				$has_text,
				$like_val,
				$like_val
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated filtered admin query.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE ( 0 = %d OR status = %s ) AND ( 0 = %d OR id = %d OR parent_order_id = %d OR customer_id = %d ) AND ( 0 = %d OR subscription_key LIKE %s OR payment_method LIKE %s ) ORDER BY id DESC LIMIT %d OFFSET %d',
				$subs_table,
				$has_status,
				$status_val,
				$has_num,
				$num_val,
				$num_val,
				$num_val,
				$has_text,
				$like_val,
				$like_val,
				$limit,
				$offset
			)
		);

		$items = array();
		foreach ( $ids as $id ) {
			$sub = $this->find( (int) $id );
			if ( null !== $sub ) {
				$items[] = $sub;
			}
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Find overdue active/trial subscriptions whose scheduled action may have stalled.
	 *
	 * @param int $grace_seconds Minimum seconds past due before flagging.
	 * @param int $limit         Max results.
	 * @return Subscription[]
	 */
	public function find_overdue_renewals( int $grace_seconds = 900, int $limit = 50 ): array {
		global $wpdb;

		$cutoff     = gmdate( 'Y-m-d H:i:s', time() - $grace_seconds );
		$subs_table = Schema::table( Schema::TABLE_SUBSCRIPTIONS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Watchdog query for overdue renewals.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE status IN (%s, %s) AND next_payment_gmt IS NOT NULL AND next_payment_gmt < %s ORDER BY next_payment_gmt ASC LIMIT %d',
				$subs_table,
				SubscriptionStatus::ACTIVE,
				SubscriptionStatus::TRIAL,
				$cutoff,
				$limit
			)
		);

		$results = array();
		foreach ( $ids as $id ) {
			$sub = $this->find( (int) $id );
			if ( null !== $sub ) {
				$results[] = $sub;
			}
		}
		return $results;
	}

	/**
	 * Acquire an atomic renewal lock on a subscription row.
	 *
	 * Prevents duplicate renewal charges if multiple workers trigger concurrently.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @param int $ttl_seconds     Lock expiration TTL.
	 * @return string Lock token if acquired, empty string if already locked.
	 */
	public function acquire_lock( int $subscription_id, int $ttl_seconds = 300 ): string {
		global $wpdb;

		$token   = wp_generate_password( 24, false, false );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$expires = gmdate( 'Y-m-d H:i:s', time() + $ttl_seconds );
		$table   = Schema::table( Schema::TABLE_SUBSCRIPTIONS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic optimistic compare-and-swap lock.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				SET lock_token = %s, lock_expires_gmt = %s
				WHERE id = %d AND ( lock_token = '' OR lock_expires_gmt IS NULL OR lock_expires_gmt < %s )",
				$table,
				$token,
				$expires,
				$subscription_id,
				$now
			)
		);

		if ( 1 === (int) $affected ) {
			$this->flush_cache( $subscription_id );
			return $token;
		}

		return '';
	}

	/**
	 * Release a previously acquired renewal lock.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $token           Lock token returned by acquire_lock().
	 */
	public function release_lock( int $subscription_id, string $token ): void {
		global $wpdb;

		if ( '' === $token ) {
			return;
		}

		$table = Schema::table( Schema::TABLE_SUBSCRIPTIONS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock release matching token.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET lock_token = '', lock_expires_gmt = NULL WHERE id = %d AND lock_token = %s",
				$table,
				$subscription_id,
				$token
			)
		);

		$this->flush_cache( $subscription_id );
	}

	/**
	 * Append an audit timeline event to a subscription.
	 *
	 * @param int                  $subscription_id Subscription ID.
	 * @param string               $event_type      Event slug.
	 * @param string               $message         Human-readable message.
	 * @param string               $actor           Actor (system|customer|admin|gateway).
	 * @param int                  $order_id        Related WC_Order ID if applicable.
	 * @param array<string, mixed> $context         Optional JSON metadata.
	 */
	public function log_event(
		int $subscription_id,
		string $event_type,
		string $message,
		string $actor = 'system',
		int $order_id = 0,
		array $context = array()
	): void {
		global $wpdb;

		$events_table = Schema::table( Schema::TABLE_EVENTS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Immutable audit log append.
		$wpdb->insert(
			$events_table,
			array(
				'subscription_id' => $subscription_id,
				'order_id'        => $order_id,
				'event_type'      => sanitize_key( $event_type ),
				'actor'           => sanitize_key( $actor ),
				'message'         => $message,
				'context_json'    => ! empty( $context ) ? wp_json_encode( $context ) : null,
				'created_gmt'     => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Fetch event timeline for a subscription (newest first).
	 *
	 * @param int $subscription_id Subscription ID.
	 * @param int $limit           Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_events( int $subscription_id, int $limit = 100 ): array {
		global $wpdb;

		$events_table = Schema::table( Schema::TABLE_EVENTS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Timeline lookup.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE subscription_id = %d ORDER BY id DESC LIMIT %d',
				$events_table,
				$subscription_id,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Return status breakdown counts and estimated normalized MRR (in store currency minor units).
	 *
	 * @return array<string, mixed>
	 */
	public function get_summary_metrics(): array {
		global $wpdb;

		$cache_key = 'summary_metrics';
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$subs_table = Schema::table( Schema::TABLE_SUBSCRIPTIONS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Aggregate status count query.
		$counts_raw = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS cnt FROM %i GROUP BY status', $subs_table ), ARRAY_A );

		$counts = array();
		foreach ( SubscriptionStatus::ALL as $status ) {
			$counts[ $status ] = 0;
		}
		if ( is_array( $counts_raw ) ) {
			foreach ( $counts_raw as $row ) {
				$counts[ (string) $row['status'] ] = (int) $row['cnt'];
			}
		}

		// Compute normalized MRR from active subscriptions.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Aggregate MRR source query.
		$active_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT total_minor, billing_period, billing_interval FROM %i WHERE status = %s',
				$subs_table,
				SubscriptionStatus::ACTIVE
			),
			ARRAY_A
		);

		$mrr_minor = 0;
		if ( is_array( $active_rows ) ) {
			foreach ( $active_rows as $row ) {
				$schedule   = new BillingSchedule( (string) $row['billing_period'], (int) $row['billing_interval'] );
				$mrr_minor += $schedule->normalize_to_monthly_minor( (int) $row['total_minor'] );
			}
		}

		$summary = array(
			'counts'    => $counts,
			'mrr_minor' => $mrr_minor,
			'arr_minor' => $mrr_minor * 12,
		);

		wp_cache_set( $cache_key, $summary, self::CACHE_GROUP, 120 );
		return $summary;
	}

	/**
	 * Check whether a customer currently holds an active/trial/paused subscription for a given product.
	 *
	 * @param int $customer_id WP user ID.
	 * @param int $product_id  Product ID.
	 * @return bool
	 */
	public function customer_has_active_product_subscription( int $customer_id, int $product_id ): bool {
		global $wpdb;

		if ( $customer_id <= 0 || $product_id <= 0 ) {
			return false;
		}

		$subs_table  = Schema::table( Schema::TABLE_SUBSCRIPTIONS );
		$items_table = Schema::table( Schema::TABLE_ITEMS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed limit check across dedicated tables.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT s.id FROM %i AS s
				INNER JOIN %i AS i ON i.subscription_id = s.id
				WHERE s.customer_id = %d AND i.product_id = %d AND s.status IN (%s, %s, %s)
				LIMIT 1',
				$subs_table,
				$items_table,
				$customer_id,
				$product_id,
				SubscriptionStatus::ACTIVE,
				SubscriptionStatus::TRIAL,
				SubscriptionStatus::PAUSED
			)
		);

		return ! empty( $found );
	}

	/**
	 * Invalidate cached entries for a subscription and summary metrics.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @param int $customer_id     Optional user ID.
	 */
	public function flush_cache( int $subscription_id, int $customer_id = 0 ): void {
		wp_cache_delete( 'sub_' . $subscription_id, self::CACHE_GROUP );
		wp_cache_delete( 'summary_metrics', self::CACHE_GROUP );
		if ( $customer_id > 0 ) {
			wp_cache_delete( 'customer_subs_' . $customer_id, self::CACHE_GROUP );
		}
	}
}
