=== VeloX - Subscriptions for WooCommerce ===
Contributors: vishwasr
Tags: subscriptions, recurring payments, woocommerce, variable subscriptions, stripe
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Clean, high-performance subscriptions and recurring payments for WooCommerce. Simple & variable subscriptions, trials, mixed carts, HPOS & Blocks.

== Description ==

**VeloX - Subscriptions for WooCommerce** is a fast, modern recurring billing engine built natively for WooCommerce.

Built from the ground up for **High-Performance Order Storage (HPOS)**, **Cart & Checkout Blocks**, and **Action Scheduler**, it stores subscription schedules in dedicated custom tables and supports end-to-end recurring billing workflows out of the box.

### Key Features

* **Unlimited Subscriptions & Products:** Create unlimited subscription products, product variations, and active customer subscriptions.
* **Simple & Variable Subscriptions:** Sell recurring simple, virtual, downloadable, and variable products with per-variation billing intervals.
* **Flexible Billing Schedules:** Configure daily, weekly, monthly, or yearly intervals, optional free trials, one-time sign-up fees, and finite billing cycles.
* **Mixed Carts & Grouped Recurring Carts:** Customers can buy regular one-time items alongside subscription products in a single checkout.
* **Customer Self-Service Portal:** Customers can view subscriptions, **pause and resume** (with configurable max pause counts and auto-resume), **skip next renewal**, **resubscribe** without repeat sign-up fees, update saved payment methods, edit shipping/billing addresses, and cancel with exit reason feedback.
* **Staging Double-Charge Guard & Action Scheduler Precision:** Automatically detects cloned staging URLs to pause live recurring charges, pairs per-subscription Action Scheduler jobs with atomic renewal locks, and includes a built-in Health Monitor & Dry-Run Simulator.
* **Core Payment Gateways, HPOS & Blocks Ready:** Automatic tokenized renewals via WooCommerce Stripe Gateway and WooCommerce PayPal Payments plus Manual Renewals for any gateway, with declared `custom_order_tables` (HPOS) and `cart_checkout_blocks` support.
* **Developer Platform Included:** Native REST API (`/wp-json/velox-sub/v1`), WooCommerce Webhook topics, dynamic Gutenberg Subscription Plans block (`[velox_sub_plans]`), N-cycle & sign-up fee coupons, one-time shipping, renewal stock control, and GDPR privacy tools.

== Installation ==

1. Upload the `velox-subscriptions-for-woocommerce` folder to `/wp-content/plugins/`, or install directly from the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** menu in WordPress (requires WooCommerce).
3. Go to **WooCommerce -> VeloX Subscriptions** to review billing, customer self-service, and email settings.
4. Edit or create a product and select **VeloX Simple Subscription** or **VeloX Variable Subscription** in the Product Data panel.

== Frequently Asked Questions ==

= What subscription features and customer actions are included? =
Simple subscriptions, variable subscriptions, mixed carts, free trials, sign-up fees, and customer self-service actions (pause, resume, skip next renewal, resubscribe, update payment methods, and cancel) are all built into the plugin.

= Does this work with High-Performance Order Storage (HPOS) and Checkout Blocks? =
Yes. Both `custom_order_tables` and `cart_checkout_blocks` compatibility are declared and supported natively.

= Which payment gateways support automatic renewals? =
Out of the box, VeloX supports WooCommerce Stripe Gateway (off-session tokenized cards), WooCommerce PayPal Payments (vaulting), and Manual Renewals (email/account payment links compatible with any WooCommerce gateway).

= Does this store data in wp_postmeta? =
No. Subscriptions, line items, and audit events live in dedicated indexed custom tables while parent and renewal orders use WooCommerce's standard `WC_Order` APIs.

== Screenshots ==

1. Subscriptions Overview — Fast indexed table of active, trial, paused, and on-hold subscriptions with MRR summary.
2. Subscription Detail & Event Timeline — Full schedule breakdown, line items, order history, and gateway event audit log.
3. Product Setup — Clean Simple and Variable subscription pricing, trial, sign-up fee, and billing cycle fields.
4. Customer My Account Portal — Pause, resume, cancel with feedback, and manage renewal payment methods.
5. Health Monitor — Real-time diagnostics for Action Scheduler, Cron status, and overdue renewal detection.

== Changelog ==

= 1.0.0 =
* Initial release.
* Normalized custom tables for subscriptions, multi-item lines, and immutable event logs.
* Simple and Variable subscription product types with flexible intervals, free trials, sign-up fees, and finite durations.
* Mixed-cart support and WooCommerce Store API / Cart & Checkout Blocks integration.
* Per-subscription Action Scheduler runner with atomic renewal locks and Health Monitor watchdog.
* Stripe, PayPal Payments, and Manual Renewal gateway drivers.
* Customer My Account dashboard with pause, resume, cancel reason survey, payment method switch, and early renewal.
* GDPR Personal Data Exporter and Eraser plus non-destructive migration importers for YITH and WP Swings subscription data.
