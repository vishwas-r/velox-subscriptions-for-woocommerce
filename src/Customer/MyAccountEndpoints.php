<?php
/**
 * Customer My Account Subscriptions portal: list, view, pause, resume,
 * cancel with exit survey, early renewal, and payment method updates.
 *
 * @package VeloX\Subscriptions\Customer
 */

namespace VeloX\Subscriptions\Customer;

use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Domain\Money;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionLifecycle;
use VeloX\Subscriptions\Domain\SubscriptionStatus;
use VeloX\Subscriptions\Products\ProductTypeRegistrar;
use VeloX\Subscriptions\Scheduler\ActionSchedulerRunner;
use VeloX\Subscriptions\Scheduler\RenewalProcessor;

defined( 'ABSPATH' ) || exit;

/**
 * MyAccountEndpoints class.
 */
class MyAccountEndpoints {

	public const ENDPOINT_LIST = 'velox-subscriptions';
	public const ENDPOINT_VIEW = 'velox-view-subscription';

	protected SubscriptionRepository $repository;
	protected ActionSchedulerRunner $scheduler;
	protected RenewalProcessor $processor;
	protected SubscriptionLifecycle $lifecycle;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRepository     $repository Repository.
	 * @param ActionSchedulerRunner      $scheduler  Scheduler.
	 * @param RenewalProcessor           $processor  Renewal processor.
	 * @param SubscriptionLifecycle|null $lifecycle  Optional transition engine.
	 */
	public function __construct(
		SubscriptionRepository $repository,
		ActionSchedulerRunner $scheduler,
		RenewalProcessor $processor,
		?SubscriptionLifecycle $lifecycle = null
	) {
		$this->repository = $repository;
		$this->scheduler  = $scheduler;
		$this->processor  = $processor;
		$this->lifecycle  = $lifecycle ?? new SubscriptionLifecycle( $repository, $scheduler );
	}

	/**
	 * Register WooCommerce My Account endpoints and action handlers.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_endpoints' ) );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT_LIST . '_endpoint', array( $this, 'render_list_endpoint' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT_VIEW . '_endpoint', array( $this, 'render_view_endpoint' ) );
		add_action( 'template_redirect', array( $this, 'handle_customer_actions' ) );
	}

	/**
	 * Register rewrite endpoints and flush rules once on activation.
	 */
	public function register_endpoints(): void {
		add_rewrite_endpoint( self::ENDPOINT_LIST, EP_ROOT | EP_PAGES );
		add_rewrite_endpoint( self::ENDPOINT_VIEW, EP_ROOT | EP_PAGES );

		if ( '1' === get_option( 'velox_sub_flush_rewrite_rules', '' ) ) {
			flush_rewrite_rules( false );
			delete_option( 'velox_sub_flush_rewrite_rules' );
		}
	}

	/**
	 * Register query vars with WooCommerce.
	 *
	 * @param array<string, string> $vars Existing query vars.
	 * @return array<string, string>
	 */
	public function add_query_vars( array $vars ): array {
		$vars[ self::ENDPOINT_LIST ] = self::ENDPOINT_LIST;
		$vars[ self::ENDPOINT_VIEW ] = self::ENDPOINT_VIEW;
		return $vars;
	}

	/**
	 * Insert "Subscriptions" item in WooCommerce My Account sidebar menu.
	 *
	 * @param array<string, string> $items Menu items.
	 * @return array<string, string>
	 */
	public function add_menu_item( array $items ): array {
		$new = array();
		foreach ( $items as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'orders' === $key ) {
				$new[ self::ENDPOINT_LIST ] = __( 'Subscriptions', 'velox-subscriptions-for-woocommerce' );
			}
		}
		if ( ! isset( $new[ self::ENDPOINT_LIST ] ) ) {
			$new[ self::ENDPOINT_LIST ] = __( 'Subscriptions', 'velox-subscriptions-for-woocommerce' );
		}
		return $new;
	}

	/**
	 * Render customer's subscription list table.
	 */
	public function render_list_endpoint(): void {
		$customer_id = get_current_user_id();
		if ( $customer_id <= 0 ) {
			return;
		}

		$subs = $this->repository->find_by_customer( $customer_id, 100 );
		if ( empty( $subs ) ) {
			echo '<p>' . esc_html__( 'You have no subscriptions yet.', 'velox-subscriptions-for-woocommerce' ) . '</p>';
			return;
		}
		?>
		<table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders velox-sub-account-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Subscription', 'velox-subscriptions-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Status', 'velox-subscriptions-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Next Billing', 'velox-subscriptions-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Total', 'velox-subscriptions-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'velox-subscriptions-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $subs as $sub ) : ?>
					<?php
					$view_url = wc_get_endpoint_url( self::ENDPOINT_VIEW, (string) $sub->id, wc_get_page_permalink( 'myaccount' ) );
					$next_str = '-';
					if ( ! empty( $sub->next_payment_gmt ) ) {
						$ts       = strtotime( $sub->next_payment_gmt . ' UTC' );
						$next_str = false !== $ts ? wp_date( wc_date_format(), $ts ) : '-';
					}
					?>
					<tr>
						<td data-title="<?php esc_attr_e( 'Subscription', 'velox-subscriptions-for-woocommerce' ); ?>">
							<a href="<?php echo esc_url( $view_url ); ?>">
								#<?php echo absint( $sub->id ); ?> — <?php echo esc_html( $sub->get_items_summary() ); ?>
							</a>
						</td>
						<td data-title="<?php esc_attr_e( 'Status', 'velox-subscriptions-for-woocommerce' ); ?>">
							<span class="velox-sub-badge velox-sub-status-<?php echo esc_attr( $sub->status ); ?>">
								<?php echo esc_html( SubscriptionStatus::label( $sub->status ) ); ?>
							</span>
						</td>
						<td data-title="<?php esc_attr_e( 'Next Billing', 'velox-subscriptions-for-woocommerce' ); ?>">
							<?php echo esc_html( $next_str ); ?>
						</td>
						<td data-title="<?php esc_attr_e( 'Total', 'velox-subscriptions-for-woocommerce' ); ?>">
							<?php echo wp_kses_post( $sub->get_total_money()->format() ); ?>
							/ <?php echo esc_html( ProductTypeRegistrar::human_cycle_text( $sub->get_schedule() ) ); ?>
						</td>
						<td data-title="<?php esc_attr_e( 'Actions', 'velox-subscriptions-for-woocommerce' ); ?>">
							<a class="woocommerce-button button view" href="<?php echo esc_url( $view_url ); ?>">
								<?php esc_html_e( 'Manage', 'velox-subscriptions-for-woocommerce' ); ?>
							</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render individual subscription details, self-service buttons, and exit reason survey.
	 *
	 * @param string $value Endpoint value (subscription ID).
	 */
	public function render_view_endpoint( string $value ): void {
		$sub_id      = absint( $value );
		$customer_id = get_current_user_id();
		$sub         = $this->repository->find( $sub_id );

		if ( null === $sub || (int) $sub->customer_id !== $customer_id ) {
			echo '<div class="woocommerce-error">' . esc_html__( 'Subscription not found.', 'velox-subscriptions-for-woocommerce' ) . '</div>';
			return;
		}

		$view_url     = wc_get_endpoint_url( self::ENDPOINT_VIEW, (string) $sub->id, wc_get_page_permalink( 'myaccount' ) );
		$settings     = SubscriptionLifecycle::get_settings();
		$allow_pause  = SubscriptionLifecycle::is_customer_pause_enabled( $settings );
		$allow_cancel = SubscriptionLifecycle::is_customer_cancel_enabled( $settings );
		?>
		<div class="velox-sub-detail-card">
			<h3>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: subscription ID, 2: status label */
						__( 'Subscription #%1$d (%2$s)', 'velox-subscriptions-for-woocommerce' ),
						$sub->id,
						SubscriptionStatus::label( $sub->status )
					)
				);
				?>
			</h3>

			<table class="shop_table order_details">
				<tbody>
					<tr>
						<th><?php esc_html_e( 'Recurring amount', 'velox-subscriptions-for-woocommerce' ); ?></th>
						<td>
							<?php echo wp_kses_post( $sub->get_total_money()->format() ); ?>
							/ <?php echo esc_html( ProductTypeRegistrar::human_cycle_text( $sub->get_schedule() ) ); ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Payment method', 'velox-subscriptions-for-woocommerce' ); ?></th>
						<td><?php echo esc_html( $sub->payment_method_title ?: $sub->payment_method ); ?></td>
					</tr>
					<?php if ( ! empty( $sub->next_payment_gmt ) ) : ?>
						<?php $next_ts = strtotime( $sub->next_payment_gmt . ' UTC' ); ?>
						<tr>
							<th><?php esc_html_e( 'Next billing date', 'velox-subscriptions-for-woocommerce' ); ?></th>
							<td><?php echo esc_html( false !== $next_ts ? wp_date( wc_date_format(), $next_ts ) : '-' ); ?></td>
						</tr>
					<?php endif; ?>
				</tbody>
			</table>

			<h4><?php esc_html_e( 'Subscription items', 'velox-subscriptions-for-woocommerce' ); ?></h4>
			<table class="shop_table order_details">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Product', 'velox-subscriptions-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Quantity', 'velox-subscriptions-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Recurring total', 'velox-subscriptions-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $sub->items as $item ) : ?>
						<tr>
							<td><?php echo esc_html( $item->product_name ); ?></td>
							<td><?php echo absint( $item->quantity ); ?></td>
							<td><?php echo wp_kses_post( Money::from_minor( $item->total_minor, $sub->currency )->format() ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<div class="velox-sub-actions-bar">
				<?php if ( $allow_pause && SubscriptionStatus::can_pause( $sub->status ) ) : ?>
					<form method="post" action="<?php echo esc_url( $view_url ); ?>" style="display:inline-block;">
						<?php wp_nonce_field( 'velox_sub_customer_action_' . $sub->id, '_velox_sub_nonce' ); ?>
						<input type="hidden" name="velox_sub_id" value="<?php echo absint( $sub->id ); ?>" />
						<input type="hidden" name="velox_sub_action" value="pause" />
						<button type="submit" class="button"><?php esc_html_e( 'Pause subscription', 'velox-subscriptions-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>

				<?php if ( $allow_pause && SubscriptionStatus::can_resume( $sub->status ) ) : ?>
					<form method="post" action="<?php echo esc_url( $view_url ); ?>" style="display:inline-block;">
						<?php wp_nonce_field( 'velox_sub_customer_action_' . $sub->id, '_velox_sub_nonce' ); ?>
						<input type="hidden" name="velox_sub_id" value="<?php echo absint( $sub->id ); ?>" />
						<input type="hidden" name="velox_sub_action" value="resume" />
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Resume subscription', 'velox-subscriptions-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>

				<?php if ( in_array( $sub->status, array( SubscriptionStatus::ACTIVE, SubscriptionStatus::ON_HOLD ), true ) ) : ?>
					<form method="post" action="<?php echo esc_url( $view_url ); ?>" style="display:inline-block;">
						<?php wp_nonce_field( 'velox_sub_customer_action_' . $sub->id, '_velox_sub_nonce' ); ?>
						<input type="hidden" name="velox_sub_id" value="<?php echo absint( $sub->id ); ?>" />
						<input type="hidden" name="velox_sub_action" value="early_renew" />
						<button type="submit" class="button"><?php esc_html_e( 'Renew now', 'velox-subscriptions-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>

				<?php if ( SubscriptionStatus::ACTIVE === $sub->status && ! empty( $sub->next_payment_gmt ) ) : ?>
					<form method="post" action="<?php echo esc_url( $view_url ); ?>" style="display:inline-block;">
						<?php wp_nonce_field( 'velox_sub_customer_action_' . $sub->id, '_velox_sub_nonce' ); ?>
						<input type="hidden" name="velox_sub_id" value="<?php echo absint( $sub->id ); ?>" />
						<input type="hidden" name="velox_sub_action" value="skip_next" />
						<button type="submit" class="button"><?php esc_html_e( 'Skip next renewal', 'velox-subscriptions-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>

				<?php if ( in_array( $sub->status, SubscriptionStatus::ended_statuses(), true ) ) : ?>
					<form method="post" action="<?php echo esc_url( $view_url ); ?>" style="display:inline-block;">
						<?php wp_nonce_field( 'velox_sub_customer_action_' . $sub->id, '_velox_sub_nonce' ); ?>
						<input type="hidden" name="velox_sub_id" value="<?php echo absint( $sub->id ); ?>" />
						<input type="hidden" name="velox_sub_action" value="resubscribe" />
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Resubscribe (no sign-up fee)', 'velox-subscriptions-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>

				<?php do_action( 'velox_sub_my_account_actions', $sub, $view_url ); ?>
			</div>

			<?php
			$saved_tokens = class_exists( 'WC_Payment_Tokens' ) && $customer_id > 0
				? \WC_Payment_Tokens::get_customer_tokens( $customer_id )
				: array();
			if ( ! empty( $saved_tokens ) && ! in_array( $sub->status, SubscriptionStatus::ended_statuses(), true ) ) :
				?>
				<form method="post" action="<?php echo esc_url( $view_url ); ?>" class="velox-sub-cancel-box">
					<?php wp_nonce_field( 'velox_sub_customer_action_' . $sub->id, '_velox_sub_nonce' ); ?>
					<input type="hidden" name="velox_sub_id" value="<?php echo absint( $sub->id ); ?>" />
					<input type="hidden" name="velox_sub_action" value="update_payment_method" />
					<h4><?php esc_html_e( 'Update payment method', 'velox-subscriptions-for-woocommerce' ); ?></h4>
					<select name="velox_sub_token_id">
						<?php foreach ( $saved_tokens as $tok ) : ?>
							<option value="<?php echo absint( $tok->get_id() ); ?>" <?php selected( $sub->payment_token_id, $tok->get_id() ); ?>>
								<?php echo esc_html( $tok->get_display_name() . ' (' . $tok->get_gateway_id() . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button"><?php esc_html_e( 'Save payment method', 'velox-subscriptions-for-woocommerce' ); ?></button>
				</form>
			<?php endif; ?>

			<?php
			$parent_order = $sub->parent_order_id > 0 ? wc_get_order( $sub->parent_order_id ) : null;
			if ( $parent_order instanceof \WC_Order && ! in_array( $sub->status, SubscriptionStatus::ended_statuses(), true ) ) :
				?>
				<form method="post" action="<?php echo esc_url( $view_url ); ?>" class="velox-sub-cancel-box">
					<?php wp_nonce_field( 'velox_sub_customer_action_' . $sub->id, '_velox_sub_nonce' ); ?>
					<input type="hidden" name="velox_sub_id" value="<?php echo absint( $sub->id ); ?>" />
					<input type="hidden" name="velox_sub_action" value="update_address" />
					<h4><?php esc_html_e( 'Update shipping & billing address', 'velox-subscriptions-for-woocommerce' ); ?></h4>
					<p>
						<input type="text" name="shipping_address_1" value="<?php echo esc_attr( $parent_order->get_shipping_address_1() ?: $parent_order->get_billing_address_1() ); ?>" placeholder="<?php esc_attr_e( 'Street address', 'velox-subscriptions-for-woocommerce' ); ?>" required />
						<input type="text" name="shipping_city" value="<?php echo esc_attr( $parent_order->get_shipping_city() ?: $parent_order->get_billing_city() ); ?>" placeholder="<?php esc_attr_e( 'City', 'velox-subscriptions-for-woocommerce' ); ?>" required />
						<input type="text" name="shipping_postcode" value="<?php echo esc_attr( $parent_order->get_shipping_postcode() ?: $parent_order->get_billing_postcode() ); ?>" placeholder="<?php esc_attr_e( 'Postal code', 'velox-subscriptions-for-woocommerce' ); ?>" required />
					</p>
					<p>
						<label>
							<input type="checkbox" name="apply_all_subscriptions" value="1" />
							<?php esc_html_e( 'Apply address update to all my active subscriptions', 'velox-subscriptions-for-woocommerce' ); ?>
						</label>
					</p>
					<button type="submit" class="button"><?php esc_html_e( 'Update address', 'velox-subscriptions-for-woocommerce' ); ?></button>
				</form>
			<?php endif; ?>

			<?php if ( $allow_cancel && SubscriptionStatus::can_cancel( $sub->status ) ) : ?>
				<form method="post" action="<?php echo esc_url( $view_url ); ?>" class="velox-sub-cancel-box">
					<?php wp_nonce_field( 'velox_sub_customer_action_' . $sub->id, '_velox_sub_nonce' ); ?>
					<input type="hidden" name="velox_sub_id" value="<?php echo absint( $sub->id ); ?>" />
					<input type="hidden" name="velox_sub_action" value="cancel" />
					<h4><?php esc_html_e( 'Cancel subscription', 'velox-subscriptions-for-woocommerce' ); ?></h4>
					<p>
						<label for="velox_sub_cancel_reason"><?php esc_html_e( 'Help us improve — why are you cancelling?', 'velox-subscriptions-for-woocommerce' ); ?></label><br>
						<select id="velox_sub_cancel_reason" name="velox_sub_cancel_reason">
							<option value="too_expensive"><?php esc_html_e( 'Too expensive', 'velox-subscriptions-for-woocommerce' ); ?></option>
							<option value="no_longer_needed"><?php esc_html_e( 'No longer needed', 'velox-subscriptions-for-woocommerce' ); ?></option>
							<option value="switching_alternative"><?php esc_html_e( 'Switching to another product', 'velox-subscriptions-for-woocommerce' ); ?></option>
							<option value="temporary_break"><?php esc_html_e( 'Only need a temporary break', 'velox-subscriptions-for-woocommerce' ); ?></option>
							<option value="other"><?php esc_html_e( 'Other', 'velox-subscriptions-for-woocommerce' ); ?></option>
						</select>
					</p>
					<p>
						<textarea name="velox_sub_cancel_feedback" rows="2" placeholder="<?php esc_attr_e( 'Optional feedback...', 'velox-subscriptions-for-woocommerce' ); ?>"></textarea>
					</p>
					<?php do_action( 'velox_sub_cancel_form_before_submit', $sub ); ?>
					<button type="submit" class="button velox-sub-danger-btn"><?php esc_html_e( 'Confirm cancellation', 'velox-subscriptions-for-woocommerce' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Process authenticated customer self-service POST actions with strict nonce & ownership verification.
	 */
	public function handle_customer_actions(): void {
		if ( ! isset( $_POST['velox_sub_action'], $_POST['velox_sub_id'], $_POST['_velox_sub_nonce'] ) ) {
			return;
		}

		$sub_id = absint( wp_unslash( $_POST['velox_sub_id'] ) );
		$nonce  = sanitize_text_field( wp_unslash( $_POST['_velox_sub_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'velox_sub_customer_action_' . $sub_id ) ) {
			wc_add_notice( __( 'Security check failed. Please try again.', 'velox-subscriptions-for-woocommerce' ), 'error' );
			return;
		}

		$customer_id = get_current_user_id();
		$sub         = $this->repository->find( $sub_id );
		if ( null === $sub || $customer_id <= 0 || (int) $sub->customer_id !== $customer_id ) {
			wc_add_notice( __( 'You do not have permission to manage this subscription.', 'velox-subscriptions-for-woocommerce' ), 'error' );
			return;
		}

		$action   = sanitize_key( wp_unslash( $_POST['velox_sub_action'] ) );
		$view_url = wc_get_endpoint_url( self::ENDPOINT_VIEW, (string) $sub->id, wc_get_page_permalink( 'myaccount' ) );

		if ( in_array( $action, array( 'pause', 'resume', 'cancel', 'skip_next' ), true ) ) {
			$context = array( 'source' => 'customer' );
			if ( 'cancel' === $action ) {
				$context['reason']   = isset( $_POST['velox_sub_cancel_reason'] ) ? sanitize_key( wp_unslash( $_POST['velox_sub_cancel_reason'] ) ) : '';
				$context['feedback'] = isset( $_POST['velox_sub_cancel_feedback'] ) ? sanitize_textarea_field( wp_unslash( $_POST['velox_sub_cancel_feedback'] ) ) : '';
			}

			$result = $this->lifecycle->transition( $sub, $action, 'customer', $context );
			if ( is_wp_error( $result ) ) {
				if ( 'velox_sub_cancel_intercepted' !== $result->get_error_code() ) {
					wc_add_notice( $result->get_error_message(), 'error' );
				}
			} else {
				$notices = array(
					'pause'     => array( __( 'Your subscription has been paused.', 'velox-subscriptions-for-woocommerce' ), 'success' ),
					'skip_next' => array( __( 'Your next renewal date has been skipped forward by one cycle.', 'velox-subscriptions-for-woocommerce' ), 'success' ),
					'resume'    => array( __( 'Your subscription is active again.', 'velox-subscriptions-for-woocommerce' ), 'success' ),
					'cancel'    => array( __( 'Your subscription has been cancelled.', 'velox-subscriptions-for-woocommerce' ), 'notice' ),
				);
				if ( isset( $notices[ $action ] ) ) {
					wc_add_notice( $notices[ $action ][0], $notices[ $action ][1] );
				}
			}
		} elseif ( 'resubscribe' === $action && in_array( $sub->status, SubscriptionStatus::ended_statuses(), true ) && function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
			foreach ( $sub->items as $item ) {
				WC()->cart->add_to_cart(
					$item->product_id,
					$item->quantity,
					$item->variation_id,
					array(),
					array( 'velox_sub_resubscribe' => $sub->id )
				);
			}
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		} elseif ( 'update_payment_method' === $action && isset( $_POST['velox_sub_token_id'] ) && class_exists( 'WC_Payment_Tokens' ) ) {
			$token_id = absint( wp_unslash( $_POST['velox_sub_token_id'] ) );
			$token    = \WC_Payment_Tokens::get( $token_id );
			if ( $token instanceof \WC_Payment_Token && (int) $token->get_user_id() === $customer_id ) {
				$sub->payment_token_id = $token->get_id();
				$sub->payment_method   = $token->get_gateway_id();
				$sub->is_manual        = false;
				$this->repository->update( $sub );
				$this->repository->log_event( $sub->id, 'payment_updated', __( 'Customer updated saved payment token.', 'velox-subscriptions-for-woocommerce' ), 'customer' );
				wc_add_notice( __( 'Payment method updated.', 'velox-subscriptions-for-woocommerce' ), 'success' );
			}
		} elseif ( 'update_address' === $action ) {
			$addr1     = isset( $_POST['shipping_address_1'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_address_1'] ) ) : '';
			$city      = isset( $_POST['shipping_city'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_city'] ) ) : '';
			$postcode  = isset( $_POST['shipping_postcode'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_postcode'] ) ) : '';
			$apply_all = ! empty( $_POST['apply_all_subscriptions'] );

			$targets = $apply_all ? $this->repository->find_by_customer( $customer_id, 100 ) : array( $sub );
			foreach ( $targets as $target ) {
				if ( $target->parent_order_id > 0 ) {
					$ord = wc_get_order( $target->parent_order_id );
					if ( $ord instanceof \WC_Order ) {
						$ord->set_shipping_address_1( $addr1 );
						$ord->set_shipping_city( $city );
						$ord->set_shipping_postcode( $postcode );
						$ord->save();
					}
				}
			}
			$this->repository->log_event( $sub->id, 'address_updated', __( 'Customer updated shipping address.', 'velox-subscriptions-for-woocommerce' ), 'customer' );
			wc_add_notice( __( 'Address updated successfully.', 'velox-subscriptions-for-woocommerce' ), 'success' );
		} elseif ( 'early_renew' === $action ) {
			$renewal_order = $this->processor->create_renewal_order( $sub );
			if ( $renewal_order instanceof \WC_Order ) {
				wp_safe_redirect( $renewal_order->get_checkout_payment_url() );
				exit;
			}
		}

		wp_safe_redirect( $view_url );
		exit;
	}
}
