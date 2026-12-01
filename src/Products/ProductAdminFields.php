<?php
/**
 * Admin product edit metabox fields for Simple and Variable subscriptions.
 *
 * @package VeloX\Subscriptions\Products
 */

namespace VeloX\Subscriptions\Products;

use VeloX\Subscriptions\Domain\BillingSchedule;

defined( 'ABSPATH' ) || exit;

/**
 * ProductAdminFields class.
 */
class ProductAdminFields {

	/**
	 * Attach WooCommerce product edit hooks.
	 */
	public function init(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'render_simple_fields' ) );
		add_action( 'woocommerce_process_product_meta_' . ProductTypeRegistrar::TYPE_SIMPLE, array( $this, 'save_simple_fields' ) );

		add_action( 'woocommerce_variation_options_pricing', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_fields' ), 10, 2 );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_product_type_js' ), 20 );
	}

	/**
	 * Render Simple Subscription billing fields inside WooCommerce's General product tab.
	 */
	public function render_simple_fields(): void {
		global $post;
		if ( ! $post ) {
			return;
		}
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return;
		}

		$period       = (string) $product->get_meta( '_velox_sub_period', true ) ?: 'month';
		$interval     = max( 1, (int) $product->get_meta( '_velox_sub_interval', true ) );
		$length       = max( 0, (int) $product->get_meta( '_velox_sub_length', true ) );
		$trial_length = max( 0, (int) $product->get_meta( '_velox_sub_trial_length', true ) );
		$trial_period     = (string) $product->get_meta( '_velox_sub_trial_period', true ) ?: 'day';
		$signup_fee       = (string) $product->get_meta( '_velox_sub_signup_fee', true );
		$limit_one        = (string) $product->get_meta( '_velox_sub_limit_one', true );
		$one_time_ship    = (string) $product->get_meta( '_velox_sub_one_time_shipping', true );

		echo '<div class="options_group show_if_' . esc_attr( ProductTypeRegistrar::TYPE_SIMPLE ) . ' velox-sub-product-fields">';

		woocommerce_wp_text_input(
			array(
				'id'                => '_velox_sub_interval',
				'label'             => __( 'Billing interval', 'velox-subscriptions-for-woocommerce' ),
				'type'              => 'number',
				'value'             => (string) $interval,
				'custom_attributes' => array(
					'min'  => '1',
					'step' => '1',
				),
				'desc_tip'          => true,
				'description'       => __( 'Bill every N periods (e.g. 2 for every 2 months).', 'velox-subscriptions-for-woocommerce' ),
			)
		);

		woocommerce_wp_select(
			array(
				'id'      => '_velox_sub_period',
				'label'   => __( 'Billing period', 'velox-subscriptions-for-woocommerce' ),
				'value'   => $period,
				'options' => self::period_options(),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => '_velox_sub_length',
				'label'             => __( 'Expire after (cycles)', 'velox-subscriptions-for-woocommerce' ),
				'type'              => 'number',
				'value'             => (string) $length,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
				'desc_tip'          => true,
				'description'       => __( '0 = Never expire (renew until cancelled).', 'velox-subscriptions-for-woocommerce' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => '_velox_sub_signup_fee',
				'label'       => __( 'Sign-up fee', 'velox-subscriptions-for-woocommerce' ) . ' (' . get_woocommerce_currency_symbol() . ')',
				'data_type'   => 'price',
				'value'       => $signup_fee,
				'placeholder' => '0.00',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => '_velox_sub_trial_length',
				'label'             => __( 'Free trial length', 'velox-subscriptions-for-woocommerce' ),
				'type'              => 'number',
				'value'             => (string) $trial_length,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			)
		);

		woocommerce_wp_select(
			array(
				'id'      => '_velox_sub_trial_period',
				'label'   => __( 'Free trial unit', 'velox-subscriptions-for-woocommerce' ),
				'value'   => $trial_period,
				'options' => self::period_options(),
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => '_velox_sub_limit_one',
				'label'       => __( 'Limit 1 per customer', 'velox-subscriptions-for-woocommerce' ),
				'description' => __( 'Prevent a customer from holding multiple active subscriptions to this product.', 'velox-subscriptions-for-woocommerce' ),
				'value'       => $limit_one,
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => '_velox_sub_one_time_shipping',
				'label'       => __( 'One-time shipping only', 'velox-subscriptions-for-woocommerce' ),
				'description' => __( 'Charge shipping on the initial order only ($0 shipping on automated renewals).', 'velox-subscriptions-for-woocommerce' ),
				'value'       => $one_time_ship,
			)
		);

		do_action( 'velox_sub_simple_product_options_end', $product );

		echo '</div>';
	}

	/**
	 * Save Simple Subscription metadata.
	 *
	 * @param int $product_id Product ID.
	 */
	public function save_simple_fields( int $product_id ): void {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}

		// WooCommerce verifies the product meta nonce before firing woocommerce_process_product_meta_*.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$period        = isset( $_POST['_velox_sub_period'] ) ? sanitize_key( wp_unslash( $_POST['_velox_sub_period'] ) ) : 'month';
		$interval      = isset( $_POST['_velox_sub_interval'] ) ? max( 1, absint( wp_unslash( $_POST['_velox_sub_interval'] ) ) ) : 1;
		$length        = isset( $_POST['_velox_sub_length'] ) ? absint( wp_unslash( $_POST['_velox_sub_length'] ) ) : 0;
		$trial_length  = isset( $_POST['_velox_sub_trial_length'] ) ? absint( wp_unslash( $_POST['_velox_sub_trial_length'] ) ) : 0;
		$trial_period  = isset( $_POST['_velox_sub_trial_period'] ) ? sanitize_key( wp_unslash( $_POST['_velox_sub_trial_period'] ) ) : 'day';
		$signup_fee    = isset( $_POST['_velox_sub_signup_fee'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_velox_sub_signup_fee'] ) ) ) : '';
		$limit_one     = ! empty( $_POST['_velox_sub_limit_one'] ) ? 'yes' : 'no';
		$one_time_ship = ! empty( $_POST['_velox_sub_one_time_shipping'] ) ? 'yes' : 'no';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$product->update_meta_data( '_velox_sub_period', BillingSchedule::normalize_period( $period ) );
		$product->update_meta_data( '_velox_sub_interval', $interval );
		$product->update_meta_data( '_velox_sub_length', $length );
		$product->update_meta_data( '_velox_sub_trial_length', $trial_length );
		$product->update_meta_data( '_velox_sub_trial_period', BillingSchedule::normalize_period( $trial_period ) );
		$product->update_meta_data( '_velox_sub_signup_fee', $signup_fee );
		$product->update_meta_data( '_velox_sub_limit_one', $limit_one );
		$product->update_meta_data( '_velox_sub_one_time_shipping', $one_time_ship );

		do_action( 'velox_sub_save_simple_product_meta', $product );

		$product->save();
	}

	/**
	 * Render per-variation subscription pricing fields for Variable Subscriptions.
	 *
	 * @param int      $loop           Variation loop index.
	 * @param array    $variation_data Variation data.
	 * @param \WP_Post $variation      Variation post.
	 */
	public function render_variation_fields( int $loop, array $variation_data, \WP_Post $variation ): void {
		$variation_obj = wc_get_product( $variation->ID );
		if ( ! $variation_obj ) {
			return;
		}
		$parent = wc_get_product( $variation_obj->get_parent_id() );
		if ( ! $parent || ProductTypeRegistrar::TYPE_VARIABLE !== $parent->get_type() ) {
			return;
		}

		$period       = (string) $variation_obj->get_meta( '_velox_sub_period', true ) ?: 'month';
		$interval     = max( 1, (int) $variation_obj->get_meta( '_velox_sub_interval', true ) );
		$length       = max( 0, (int) $variation_obj->get_meta( '_velox_sub_length', true ) );
		$trial_length = max( 0, (int) $variation_obj->get_meta( '_velox_sub_trial_length', true ) );
		$trial_period = (string) $variation_obj->get_meta( '_velox_sub_trial_period', true ) ?: 'day';
		$signup_fee   = (string) $variation_obj->get_meta( '_velox_sub_signup_fee', true );

		echo '<div class="velox-sub-variation-fields">';
		woocommerce_wp_text_input(
			array(
				'id'                => "_velox_sub_var_interval_{$loop}",
				'name'              => "velox_sub_var_interval[{$loop}]",
				'label'             => __( 'Billing interval', 'velox-subscriptions-for-woocommerce' ),
				'type'              => 'number',
				'value'             => (string) $interval,
				'wrapper_class'     => 'form-row form-row-first',
				'custom_attributes' => array(
					'min'  => '1',
					'step' => '1',
				),
			)
		);
		woocommerce_wp_select(
			array(
				'id'            => "_velox_sub_var_period_{$loop}",
				'name'          => "velox_sub_var_period[{$loop}]",
				'label'         => __( 'Billing period', 'velox-subscriptions-for-woocommerce' ),
				'value'         => $period,
				'options'       => self::period_options(),
				'wrapper_class' => 'form-row form-row-last',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => "_velox_sub_var_signup_fee_{$loop}",
				'name'          => "velox_sub_var_signup_fee[{$loop}]",
				'label'         => __( 'Sign-up fee', 'velox-subscriptions-for-woocommerce' ),
				'data_type'     => 'price',
				'value'         => $signup_fee,
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => "_velox_sub_var_length_{$loop}",
				'name'              => "velox_sub_var_length[{$loop}]",
				'label'             => __( 'Expire after cycles (0 = never)', 'velox-subscriptions-for-woocommerce' ),
				'type'              => 'number',
				'value'             => (string) $length,
				'wrapper_class'     => 'form-row form-row-last',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => "_velox_sub_var_trial_length_{$loop}",
				'name'              => "velox_sub_var_trial_length[{$loop}]",
				'label'             => __( 'Free trial length', 'velox-subscriptions-for-woocommerce' ),
				'type'              => 'number',
				'value'             => (string) $trial_length,
				'wrapper_class'     => 'form-row form-row-first',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			)
		);
		woocommerce_wp_select(
			array(
				'id'            => "_velox_sub_var_trial_period_{$loop}",
				'name'          => "velox_sub_var_trial_period[{$loop}]",
				'label'         => __( 'Free trial unit', 'velox-subscriptions-for-woocommerce' ),
				'value'         => $trial_period,
				'options'       => self::period_options(),
				'wrapper_class' => 'form-row form-row-last',
			)
		);
		echo '</div>';
	}

	/**
	 * Save variation subscription metadata.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $loop         Variation loop index.
	 */
	public function save_variation_fields( int $variation_id, int $loop ): void {
		$variation = wc_get_product( $variation_id );
		if ( ! $variation ) {
			return;
		}

		// WooCommerce verifies variation AJAX/post nonces prior to this hook.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$period       = isset( $_POST['velox_sub_var_period'][ $loop ] ) ? sanitize_key( wp_unslash( $_POST['velox_sub_var_period'][ $loop ] ) ) : 'month';
		$interval     = isset( $_POST['velox_sub_var_interval'][ $loop ] ) ? max( 1, absint( wp_unslash( $_POST['velox_sub_var_interval'][ $loop ] ) ) ) : 1;
		$length       = isset( $_POST['velox_sub_var_length'][ $loop ] ) ? absint( wp_unslash( $_POST['velox_sub_var_length'][ $loop ] ) ) : 0;
		$trial_length = isset( $_POST['velox_sub_var_trial_length'][ $loop ] ) ? absint( wp_unslash( $_POST['velox_sub_var_trial_length'][ $loop ] ) ) : 0;
		$trial_period = isset( $_POST['velox_sub_var_trial_period'][ $loop ] ) ? sanitize_key( wp_unslash( $_POST['velox_sub_var_trial_period'][ $loop ] ) ) : 'day';
		$signup_fee   = isset( $_POST['velox_sub_var_signup_fee'][ $loop ] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['velox_sub_var_signup_fee'][ $loop ] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$variation->update_meta_data( '_velox_sub_period', BillingSchedule::normalize_period( $period ) );
		$variation->update_meta_data( '_velox_sub_interval', $interval );
		$variation->update_meta_data( '_velox_sub_length', $length );
		$variation->update_meta_data( '_velox_sub_trial_length', $trial_length );
		$variation->update_meta_data( '_velox_sub_trial_period', BillingSchedule::normalize_period( $trial_period ) );
		$variation->update_meta_data( '_velox_sub_signup_fee', $signup_fee );
		$variation->save();
	}

	/**
	 * Enqueue script to reveal WooCommerce's pricing tab and variation panels for VeloX product types.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 */
	public function enqueue_product_type_js( string $hook_suffix ): void {
		if ( 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}

		$js_path = VELOX_SUB_PLUGIN_DIR . 'assets/js/product-admin.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : VELOX_SUB_VERSION;
		$deps    = array( 'jquery' );
		if ( wp_script_is( 'wc-admin-product-meta-boxes', 'registered' ) ) {
			$deps[] = 'wc-admin-product-meta-boxes';
		}

		wp_enqueue_script(
			'velox-sub-product-admin',
			VELOX_SUB_PLUGIN_URL . 'assets/js/product-admin.js',
			$deps,
			$js_ver,
			true
		);

		$types = array(
			'simple'   => ProductTypeRegistrar::TYPE_SIMPLE,
			'variable' => ProductTypeRegistrar::TYPE_VARIABLE,
		);
		wp_add_inline_script(
			'velox-sub-product-admin',
			'window.veloxSubProductTypes = ' . wp_json_encode( $types ) . ';',
			'before'
		);
	}

	/**
	 * Localized period options map.
	 *
	 * @return array<string, string>
	 */
	public static function period_options(): array {
		return array(
			'day'   => __( 'Day', 'velox-subscriptions-for-woocommerce' ),
			'week'  => __( 'Week', 'velox-subscriptions-for-woocommerce' ),
			'month' => __( 'Month', 'velox-subscriptions-for-woocommerce' ),
			'year'  => __( 'Year', 'velox-subscriptions-for-woocommerce' ),
		);
	}
}
