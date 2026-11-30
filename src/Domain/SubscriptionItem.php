<?php
/**
 * Subscription line-item domain object.
 *
 * @package VeloX\Subscriptions\Domain
 */

namespace VeloX\Subscriptions\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * SubscriptionItem class.
 */
class SubscriptionItem {

	public int $id = 0;
	public int $subscription_id = 0;
	public int $product_id = 0;
	public int $variation_id = 0;
	public string $product_name = '';
	public int $quantity = 1;
	public int $unit_price_minor = 0;
	public int $subtotal_minor = 0;
	public int $total_minor = 0;
	public int $tax_minor = 0;

	/**
	 * Arbitrary item metadata (box selections, plan overrides, attributes).
	 *
	 * @var array<string, mixed>
	 */
	public array $meta = array();

	/**
	 * Hydrate from DB row array.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$item                   = new self();
		$item->id               = (int) ( $row['id'] ?? 0 );
		$item->subscription_id  = (int) ( $row['subscription_id'] ?? 0 );
		$item->product_id       = (int) ( $row['product_id'] ?? 0 );
		$item->variation_id     = (int) ( $row['variation_id'] ?? 0 );
		$item->product_name     = (string) ( $row['product_name'] ?? '' );
		$item->quantity         = max( 1, (int) ( $row['quantity'] ?? 1 ) );
		$item->unit_price_minor = (int) ( $row['unit_price_minor'] ?? 0 );
		$item->subtotal_minor   = (int) ( $row['subtotal_minor'] ?? 0 );
		$item->total_minor      = (int) ( $row['total_minor'] ?? 0 );
		$item->tax_minor        = (int) ( $row['tax_minor'] ?? 0 );

		$raw_meta = $row['meta_json'] ?? '';
		if ( is_string( $raw_meta ) && '' !== $raw_meta ) {
			$decoded    = json_decode( $raw_meta, true );
			$item->meta = is_array( $decoded ) ? $decoded : array();
		} elseif ( is_array( $row['meta'] ?? null ) ) {
			$item->meta = $row['meta'];
		}

		return $item;
	}

	/**
	 * Serialize to DB column array.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'subscription_id'  => $this->subscription_id,
			'product_id'       => $this->product_id,
			'variation_id'     => $this->variation_id,
			'product_name'     => $this->product_name,
			'quantity'         => $this->quantity,
			'unit_price_minor' => $this->unit_price_minor,
			'subtotal_minor'   => $this->subtotal_minor,
			'total_minor'      => $this->total_minor,
			'tax_minor'        => $this->tax_minor,
			'meta_json'        => ! empty( $this->meta ) ? wp_json_encode( $this->meta ) : null,
		);
	}
}
