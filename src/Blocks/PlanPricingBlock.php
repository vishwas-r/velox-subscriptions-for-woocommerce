<?php
/**
 * Dynamic Gutenberg Pricing Block & Shortcode ([velox_sub_plans]) for displaying
 * subscription plans in modern comparison columns.
 *
 * @package VeloX\Subscriptions\Blocks
 */

namespace VeloX\Subscriptions\Blocks;

use VeloX\Subscriptions\Products\ProductTypeRegistrar;

defined( 'ABSPATH' ) || exit;

/**
 * PlanPricingBlock class.
 */
class PlanPricingBlock {

	/**
	 * Register Gutenberg block type and shortcode.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_block_and_shortcode' ) );
	}

	/**
	 * Register dynamic Gutenberg block and [velox_sub_plans] shortcode.
	 */
	public function register_block_and_shortcode(): void {
		add_shortcode( 'velox_sub_plans', array( $this, 'render_shortcode' ) );

		if ( function_exists( 'register_block_type' ) ) {
			register_block_type(
				'velox-sub/subscription-plans',
				array(
					'api_version'     => 2,
					'title'           => __( 'VeloX Subscription Plans', 'velox-subscriptions-for-woocommerce' ),
					'category'        => 'woocommerce',
					'attributes'      => array(
						'productIds' => array(
							'type'    => 'string',
							'default' => '',
						),
						'accentColor' => array(
							'type'    => 'string',
							'default' => '#2563eb',
						),
					),
					'render_callback' => array( $this, 'render_block' ),
				)
			);
		}
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ): string {
		$parsed = shortcode_atts(
			array(
				'ids'          => '',
				'accent_color' => '#2563eb',
			),
			is_array( $atts ) ? $atts : array(),
			'velox_sub_plans'
		);

		return $this->render_cards_html( (string) $parsed['ids'], (string) $parsed['accent_color'] );
	}

	/**
	 * Dynamic block render callback.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_block( array $attributes ): string {
		$ids   = (string) ( $attributes['productIds'] ?? '' );
		$color = (string) ( $attributes['accentColor'] ?? '#2563eb' );
		return $this->render_cards_html( $ids, $color );
	}

	/**
	 * Render responsive plan pricing cards grid.
	 *
	 * @param string $ids_csv      Comma-separated product IDs (blank = auto-fetch up to 4).
	 * @param string $accent_color Hex accent color.
	 * @return string
	 */
	protected function render_cards_html( string $ids_csv, string $accent_color ): string {
		$safe_color = sanitize_hex_color( $accent_color ) ?: '#2563eb';
		$ids        = array_values( array_filter( array_map( 'absint', explode( ',', $ids_csv ) ) ) );

		$query_args = array(
			'limit'  => 4,
			'status' => 'publish',
			'type'   => array( ProductTypeRegistrar::TYPE_SIMPLE, ProductTypeRegistrar::TYPE_VARIABLE ),
		);
		if ( ! empty( $ids ) ) {
			$query_args['include'] = $ids;
			$query_args['limit']   = count( $ids );
		}

		$products = wc_get_products( $query_args );
		if ( empty( $products ) ) {
			return '';
		}

		ob_start();
		?>
		<div class="velox-sub-plans-grid" style="--velox-sub-accent: <?php echo esc_attr( $safe_color ); ?>;">
			<?php foreach ( $products as $product ) : ?>
				<?php
				if ( ! $product instanceof \WC_Product ) {
					continue;
				}
				$terms    = ProductTypeRegistrar::get_product_billing_terms( $product );
				$schedule = $terms['schedule'];
				$cta_url  = $product->is_type( ProductTypeRegistrar::TYPE_SIMPLE )
					? add_query_arg( 'add-to-cart', $product->get_id(), wc_get_checkout_url() )
					: $product->get_permalink();
				?>
				<div class="velox-sub-plan-card">
					<h3 class="velox-sub-plan-title"><?php echo esc_html( $product->get_name() ); ?></h3>
					<div class="velox-sub-plan-price">
						<?php echo wp_kses_post( $product->get_price_html() ); ?>
					</div>
					<?php if ( $schedule->has_trial() ) : ?>
						<p class="velox-sub-plan-trial">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: trial length, 2: trial unit */
									__( 'Includes %1$d-%2$s free trial', 'velox-subscriptions-for-woocommerce' ),
									$schedule->get_trial_length(),
									$schedule->get_trial_period()
								)
							);
							?>
						</p>
					<?php endif; ?>
					<div class="velox-sub-plan-desc">
						<?php echo wp_kses_post( wpautop( $product->get_short_description() ) ); ?>
					</div>
					<a class="velox-sub-plan-cta button" href="<?php echo esc_url( $cta_url ); ?>">
						<?php echo esc_html( $product->single_add_to_cart_text() ); ?>
					</a>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
