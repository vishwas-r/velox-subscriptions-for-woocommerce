<?php
/**
 * WordPress GDPR Personal Data Exporter and Eraser for VeloX Subscriptions.
 *
 * @package VeloX\Subscriptions\Customer
 */

namespace VeloX\Subscriptions\Customer;

use VeloX\Subscriptions\Data\SubscriptionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * PrivacyHandler class.
 */
class PrivacyHandler {

	protected SubscriptionRepository $repository;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRepository $repository Repository.
	 */
	public function __construct( SubscriptionRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Register exporter and eraser hooks.
	 */
	public function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Register VeloX Subscriptions data exporter.
	 *
	 * @param array<string, mixed> $exporters Existing exporters.
	 * @return array<string, mixed>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['velox-subscriptions'] = array(
			'exporter_friendly_name' => __( 'VeloX Subscriptions', 'velox-subscriptions-for-woocommerce' ),
			'callback'               => array( $this, 'export_user_data' ),
		);
		return $exporters;
	}

	/**
	 * Register VeloX Subscriptions data eraser.
	 *
	 * @param array<string, mixed> $erasers Existing erasers.
	 * @return array<string, mixed>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['velox-subscriptions'] = array(
			'eraser_friendly_name' => __( 'VeloX Subscriptions', 'velox-subscriptions-for-woocommerce' ),
			'callback'             => array( $this, 'erase_user_data' ),
		);
		return $erasers;
	}

	/**
	 * Export subscription records for a given email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Pagination page.
	 * @return array<string, mixed>
	 */
	public function export_user_data( string $email, int $page = 1 ): array {
		unset( $page );
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$subs         = $this->repository->find_by_customer( $user->ID, 200 );
		$export_items = array();

		foreach ( $subs as $sub ) {
			$export_items[] = array(
				'group_id'    => 'velox_subscriptions',
				'group_label' => __( 'Subscriptions', 'velox-subscriptions-for-woocommerce' ),
				'item_id'     => 'velox-sub-' . $sub->id,
				'data'        => array(
					array(
						'name'  => __( 'Subscription ID', 'velox-subscriptions-for-woocommerce' ),
						'value' => (string) $sub->id,
					),
					array(
						'name'  => __( 'Status', 'velox-subscriptions-for-woocommerce' ),
						'value' => $sub->status,
					),
					array(
						'name'  => __( 'Recurring Total', 'velox-subscriptions-for-woocommerce' ),
						'value' => $sub->get_total_money()->to_major_string() . ' ' . $sub->currency,
					),
					array(
						'name'  => __( 'Created (UTC)', 'velox-subscriptions-for-woocommerce' ),
						'value' => $sub->created_gmt,
					),
				),
			);
		}

		return array(
			'data' => $export_items,
			'done' => true,
		);
	}

	/**
	 * Anonymize customer identifiers on subscriptions when GDPR erasure runs.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array<string, mixed>
	 */
	public function erase_user_data( string $email, int $page = 1 ): array {
		unset( $page );
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$subs    = $this->repository->find_by_customer( $user->ID, 200 );
		$removed = false;

		foreach ( $subs as $sub ) {
			$sub->customer_id      = 0;
			$sub->payment_token_id = 0;
			$sub->cancel_feedback  = '';
			$this->repository->update( $sub );
			$removed = true;
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
