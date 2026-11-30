<?php
/**
 * Transactional lifecycle email dispatcher styled with WooCommerce's native mailer.
 *
 * @package VeloX\Subscriptions\Emails
 */

namespace VeloX\Subscriptions\Emails;

use VeloX\Subscriptions\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * EmailDispatcher class.
 */
class EmailDispatcher {

	/**
	 * Attach lifecycle hooks for transactional customer and admin notifications.
	 */
	public function init(): void {
		add_action( 'velox_sub_subscription_activated', array( $this, 'send_welcome_email' ), 10, 2 );
		add_action( 'velox_sub_renewal_payment_succeeded', array( $this, 'send_renewal_receipt' ), 10, 2 );
		add_action( 'velox_sub_payment_failed', array( $this, 'send_payment_failed_notice' ), 10, 3 );
		add_action( 'velox_sub_subscription_cancelled', array( $this, 'send_cancelled_notice' ), 10, 1 );
	}

	/**
	 * Send subscription activation confirmation email.
	 *
	 * @param Subscription $sub   Subscription entity.
	 * @param \WC_Order    $order Initial order.
	 */
	public function send_welcome_email( Subscription $sub, \WC_Order $order ): void {
		$to = $order->get_billing_email();
		if ( ! is_email( $to ) ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: subscription ID */
			__( '[%1$s] Your subscription #%2$d is active', 'velox-subscriptions-for-woocommerce' ),
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
			$sub->id
		);

		$body = '<p>' . esc_html(
			sprintf(
				/* translators: %d: subscription ID */
				__( 'Thank you! Your subscription #%d is now active.', 'velox-subscriptions-for-woocommerce' ),
				$sub->id
			)
		) . '</p>';

		$this->send_wc_wrapped_mail( $to, $subject, __( 'Subscription Activated', 'velox-subscriptions-for-woocommerce' ), $body );
	}

	/**
	 * Send renewal receipt notification.
	 *
	 * @param Subscription $sub           Subscription entity.
	 * @param \WC_Order    $renewal_order Renewal order.
	 */
	public function send_renewal_receipt( Subscription $sub, \WC_Order $renewal_order ): void {
		$to = $renewal_order->get_billing_email();
		if ( ! is_email( $to ) ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: order number */
			__( '[%1$s] Renewal payment received — Order #%2$s', 'velox-subscriptions-for-woocommerce' ),
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
			$renewal_order->get_order_number()
		);

		$body = '<p>' . esc_html(
			sprintf(
				/* translators: 1: subscription ID, 2: formatted total */
				__( 'Your renewal payment of %2$s for subscription #%1$d has been processed.', 'velox-subscriptions-for-woocommerce' ),
				$sub->id,
				wp_strip_all_tags( $sub->get_total_money()->format() )
			)
		) . '</p>';

		$this->send_wc_wrapped_mail( $to, $subject, __( 'Renewal Payment Received', 'velox-subscriptions-for-woocommerce' ), $body );
	}

	/**
	 * Send payment failed / manual payment link notice.
	 *
	 * @param Subscription         $sub           Subscription entity.
	 * @param \WC_Order            $renewal_order Renewal order.
	 * @param array<string, mixed> $result        Failure info.
	 */
	public function send_payment_failed_notice( Subscription $sub, \WC_Order $renewal_order, array $result ): void {
		unset( $result );
		$to = $renewal_order->get_billing_email();
		if ( ! is_email( $to ) ) {
			return;
		}

		$pay_url = $renewal_order->get_checkout_payment_url();
		$subject = sprintf(
			/* translators: 1: site name, 2: subscription ID */
			__( '[%1$s] Action required: payment needed for subscription #%2$d', 'velox-subscriptions-for-woocommerce' ),
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
			$sub->id
		);

		$body  = '<p>' . esc_html(
			sprintf(
				/* translators: %d: subscription ID */
				__( 'We could not complete your renewal payment for subscription #%d.', 'velox-subscriptions-for-woocommerce' ),
				$sub->id
			)
		) . '</p>';
		$body .= '<p><a href="' . esc_url( $pay_url ) . '">' . esc_html__( 'Complete payment now', 'velox-subscriptions-for-woocommerce' ) . '</a></p>';

		$this->send_wc_wrapped_mail( $to, $subject, __( 'Payment Action Required', 'velox-subscriptions-for-woocommerce' ), $body );
	}

	/**
	 * Send cancellation confirmation.
	 *
	 * @param Subscription $sub Cancelled subscription.
	 */
	public function send_cancelled_notice( Subscription $sub ): void {
		$user = $sub->customer_id > 0 ? get_userdata( $sub->customer_id ) : false;
		$to   = $user ? $user->user_email : '';
		if ( ! is_email( $to ) ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: subscription ID */
			__( '[%1$s] Subscription #%2$d cancelled', 'velox-subscriptions-for-woocommerce' ),
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
			$sub->id
		);

		$body = '<p>' . esc_html(
			sprintf(
				/* translators: %d: subscription ID */
				__( 'Your subscription #%d has been cancelled and no further automatic renewals will be billed.', 'velox-subscriptions-for-woocommerce' ),
				$sub->id
			)
		) . '</p>';

		$this->send_wc_wrapped_mail( $to, $subject, __( 'Subscription Cancelled', 'velox-subscriptions-for-woocommerce' ), $body );
	}

	/**
	 * Wrap HTML message in WooCommerce email template and dispatch via WC()->mailer().
	 *
	 * @param string $to      Recipient email.
	 * @param string $subject Email subject.
	 * @param string $heading Email heading.
	 * @param string $body    Safe HTML body.
	 */
	protected function send_wc_wrapped_mail( string $to, string $subject, string $heading, string $body ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return;
		}
		$mailer  = WC()->mailer();
		$wrapped = $mailer->wrap_message( $heading, $body );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$mailer->send( $to, $subject, $wrapped, $headers );
	}
}
