<?php
/**
 * Non-destructive Migration Importer for YITH WooCommerce Subscription
 * and WP Swings Subscriptions for WooCommerce.
 *
 * Reads legacy postmeta / WC order metadata safely without modifying source data.
 *
 * @package VeloX\Subscriptions\Admin
 */

namespace VeloX\Subscriptions\Admin;

use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Domain\BillingSchedule;
use VeloX\Subscriptions\Domain\Money;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionItem;
use VeloX\Subscriptions\Domain\SubscriptionStatus;
use VeloX\Subscriptions\Products\ProductTypeRegistrar;
use VeloX\Subscriptions\Scheduler\ActionSchedulerRunner;

defined( 'ABSPATH' ) || exit;

/**
 * MigrationImporter class.
 */
class MigrationImporter {

	protected SubscriptionRepository $repository;
	protected ActionSchedulerRunner $scheduler;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRepository $repository Repository.
	 * @param ActionSchedulerRunner  $scheduler  Scheduler.
	 */
	public function __construct( SubscriptionRepository $repository, ActionSchedulerRunner $scheduler ) {
		$this->repository = $repository;
		$this->scheduler  = $scheduler;
	}

	/**
	 * Import YITH Free CPT subscriptions ('ywsbs_subscription') into VeloX tables.
	 *
	 * @param int $limit Max records per batch.
	 * @return array{imported: int, skipped: int}
	 */
	public function import_from_yith( int $limit = 100 ): array {
		$posts = get_posts(
			array(
				'post_type'      => 'ywsbs_subscription',
				'post_status'    => 'any',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
			)
		);

		$imported = 0;
		$skipped  = 0;

		foreach ( $posts as $post_id ) {
			$already = get_post_meta( $post_id, '_velox_sub_migrated_id', true );
			if ( ! empty( $already ) ) {
				++$skipped;
				continue;
			}

			$currency    = (string) get_post_meta( $post_id, 'order_currency', true ) ?: get_woocommerce_currency();
			$status_raw  = sanitize_key( (string) get_post_meta( $post_id, 'status', true ) );
			$status      = SubscriptionStatus::is_valid( $status_raw ) ? $status_raw : SubscriptionStatus::PENDING;
			$period      = BillingSchedule::normalize_period( (string) get_post_meta( $post_id, 'price_time_option', true ) );
			$interval    = max( 1, (int) get_post_meta( $post_id, 'price_is_per', true ) );
			$max_length  = max( 0, (int) get_post_meta( $post_id, 'max_length', true ) );
			$due_ts      = (int) get_post_meta( $post_id, 'payment_due_date', true );
			$start_ts    = (int) get_post_meta( $post_id, 'start_date', true );
			$total_minor = Money::from_major( get_post_meta( $post_id, 'order_total', true ), $currency )->get_minor();

			$sub                       = new Subscription();
			$sub->parent_order_id      = absint( get_post_meta( $post_id, 'order_id', true ) );
			$sub->customer_id          = absint( get_post_meta( $post_id, 'user_id', true ) );
			$sub->status               = $status;
			$sub->currency             = $currency;
			$sub->billing_period       = $period;
			$sub->billing_interval     = $interval;
			$sub->billing_length       = $max_length;
			$sub->total_minor          = $total_minor;
			$sub->subtotal_minor       = $total_minor;
			$sub->payment_method       = (string) get_post_meta( $post_id, 'payment_method', true );
			$sub->payment_method_title = (string) get_post_meta( $post_id, 'payment_method_title', true );
			$sub->start_gmt            = $start_ts > 0 ? gmdate( 'Y-m-d H:i:s', $start_ts ) : gmdate( 'Y-m-d H:i:s' );
			$sub->next_payment_gmt     = $due_ts > 0 ? gmdate( 'Y-m-d H:i:s', $due_ts ) : null;
			$sub->meta                 = array( 'migrated_from' => 'yith', 'legacy_id' => $post_id );

			$item                   = new SubscriptionItem();
			$item->product_id       = absint( get_post_meta( $post_id, 'product_id', true ) );
			$item->variation_id     = absint( get_post_meta( $post_id, 'variation_id', true ) );
			$item->product_name     = (string) get_post_meta( $post_id, 'product_name', true ) ?: __( 'Imported Subscription', 'velox-subscriptions-for-woocommerce' );
			$item->quantity         = max( 1, absint( get_post_meta( $post_id, 'quantity', true ) ) );
			$item->subtotal_minor   = $total_minor;
			$item->total_minor      = $total_minor;
			$item->unit_price_minor = (int) round( $total_minor / $item->quantity );
			$sub->items             = array( $item );

			$new_id = $this->repository->create( $sub );
			if ( $new_id > 0 ) {
				update_post_meta( $post_id, '_velox_sub_migrated_id', $new_id );
				$this->repository->log_event(
					$new_id,
					'imported',
					sprintf(
						/* translators: %d: legacy post ID */
						__( 'Imported from YITH subscription #%d.', 'velox-subscriptions-for-woocommerce' ),
						$post_id
					),
					'admin'
				);
				if ( in_array( $sub->status, SubscriptionStatus::billable_statuses(), true ) ) {
					$this->scheduler->schedule_subscription_events( $sub );
				}
				++$imported;
			}
		}

		return array(
			'imported' => $imported,
			'skipped'  => $skipped,
		);
	}

	/**
	 * Convert simple subscription product metadata from YITH or WP Swings onto VeloX fields.
	 *
	 * @param int $limit Max products to scan.
	 * @return int Count of converted products.
	 */
	public function convert_legacy_subscription_products( int $limit = 100 ): int {
		$products = wc_get_products(
			array(
				'limit'      => $limit,
				'status'     => 'any',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Explicit admin-only bounded migration lookup across legacy meta keys.
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'   => '_ywsbs_subscription',
						'value' => 'yes',
					),
					array(
						'key'   => '_wps_sfw_product',
						'value' => 'yes',
					),
				),
			)
		);

		$converted = 0;
		foreach ( $products as $product ) {
			if ( ! $product instanceof \WC_Product || ProductTypeRegistrar::is_subscription_product( $product ) ) {
				continue;
			}

			$is_yith  = 'yes' === $product->get_meta( '_ywsbs_subscription', true );
			$period   = $is_yith ? (string) $product->get_meta( '_ywsbs_price_time_option', true ) : (string) $product->get_meta( 'wps_sfw_subscription_interval', true );
			$interval = $is_yith ? (int) $product->get_meta( '_ywsbs_price_is_per', true ) : (int) $product->get_meta( 'wps_sfw_subscription_number', true );
			$fee      = $is_yith ? (string) $product->get_meta( '_ywsbs_fee', true ) : (string) $product->get_meta( 'wps_sfw_subscription_initial_signup_price', true );

			$product->update_meta_data( '_velox_sub_period', BillingSchedule::normalize_period( $period ?: 'month' ) );
			$product->update_meta_data( '_velox_sub_interval', max( 1, $interval ) );
			$product->update_meta_data( '_velox_sub_signup_fee', wc_format_decimal( $fee ) );
			$product->save();

			wp_set_object_terms( $product->get_id(), ProductTypeRegistrar::TYPE_SIMPLE, 'product_type' );
			++$converted;
		}

		return $converted;
	}
}
