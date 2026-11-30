# VeloX - Subscriptions for WooCommerce — Clean-Room Architecture & Product Plan

> **Brand Umbrella:** VeloxSoft (`veloxsoft.net`)
> **Free Plugin (`velox-subscriptions-for-woocommerce`):** WordPress.org Plugin Directory
> **Pro Add-on (`velox-pro-subscriptions-for-woocommerce`):** Commercial Extension (`$99/yr` regular, `$49/yr` introductory launch price via Gumroad / `veloxsoft.net`)

---

## 1. Strategic Positioning

VeloX Subscriptions is engineered from scratch as a clean-room, performance-first recurring billing engine for modern WooCommerce (HPOS + Cart/Checkout Blocks + Action Scheduler).

### Why It Exists
- **Official WooCommerce Subscriptions ($239–$279/yr):** Heavy legacy footprint (`WC_Order` inheritance, backwards-compatibility layers) and expensive annual licensing for indie stores.
- **YITH WooCommerce Subscription Free:** Restricts mixed carts, relies on hourly WP-Cron batch `wp_postmeta` SQL joins, and locks variable subscriptions and pause/resume behind Pro.
- **WP Swings Subscriptions:** Paywalls variable subscriptions, pause/resume, switching, manual creation, and MRR analytics behind $129/yr Pro.
- **StoreApps Smart Subscriptions:** Lightweight and clean, but paid-only and lacks variable subscriptions, switching/proration, and multi-gateway flexibility.

### VeloX Solution
1. **Generous Free Core:** Unlimited subscribers, Simple & Variable subscriptions, trials, sign-up fees, mixed carts, customer Pause/Resume/Cancel, Action Scheduler engine, HPOS + Blocks support, and Stripe + PayPal Payments + Manual gateways.
2. **High-ROI Pro Add-on ($99/yr, Launch $49/yr):** Multi-step Failed-Payment Dunning, Exit-Survey Retention Save Offers, Upgrade/Downgrade Plan Switching with deterministic minor-unit proration, Subscribe & Save plans, Billing Date Sync, Subscription Boxes, Gift Subscriptions, MRR/ARR/Churn Analytics, WCS Migration, and VeloX Multi-Currency / Omnichannel bridges.

---

## 2. Clean-Room & WordPress.org / PCP Compliance Rules

1. **Zero Copied Code:** 100% original implementation under `VeloX\Subscriptions\` and `VeloX\SubscriptionsPro\`.
2. **Trademark Safe:** Title `VeloX - Subscriptions for WooCommerce`, slug & text domain `velox-subscriptions-for-woocommerce` (never starts with `WooCommerce` or `Woo`).
3. **No Trialware (Guideline #5):** Zero dormant Pro code, zero license gates, and zero subscriber caps inside the Free plugin. Pro is a separate add-on plugin extending Free via clean actions and filters.
4. **Prefix Discipline (`PrefixAllGlobals`):**
   - Free globals/hooks/options: `velox_sub_` / `VELOX_SUB_`
   - Pro globals/hooks/options: `velox_sub_pro_` / `VELOX_SUB_PRO_`
5. **UTC-Only Internal Time:** All stored schedules (`*_gmt`) and calculations use `DateTimeImmutable('now', new DateTimeZone('UTC'))` and `gmdate()`. User-facing dates always format via `wp_date()`.
6. **Zero-Drift Minor-Unit Money Math:** All prices, proration deltas, and recurring totals operate in ISO-4217 minor-unit integers (`Money` value object) with a strict anti-zero guard.

---

## 3. Relational Database Schema (Free Core)

Instead of overloading `wp_posts`/`wp_postmeta` or bloating `wp_wc_orders`, VeloX Subscriptions uses three dedicated, indexed relational tables while creating standard WooCommerce `WC_Order` records via CRUD for initial and renewal payments:

1. `{$wpdb->prefix}velox_sub_subscriptions` — Subscription header, billing cadence, status, payment token reference, UTC schedule timestamps, atomic `lock_token` / `lock_expires_gmt`, and extensible `meta_json`.
2. `{$wpdb->prefix}velox_sub_items` — Line items supporting multi-item subscriptions, variation IDs, quantities, and minor-unit amounts.
3. `{$wpdb->prefix}velox_sub_events` — Immutable audit timeline of lifecycle, payment, retry, lock, and customer-action events.

---

## 4. Subscription State Machine

```text
pending ──(payment_complete, no trial)──▶ active
pending ──(payment_complete, has trial)─▶ trial ──(trial_end)──▶ active
active  ──(customer/admin pause)────────▶ paused ──(resume)────▶ active
active  ──(renewal payment failed)──────▶ on-hold ──(retry ok)─▶ active
on-hold ──(retries exhausted)───────────▶ cancelled (or expired)
active/trial/paused/on-hold ──(cancel)──▶ pending-cancel / cancelled
active/trial ──(max length reached)─────▶ expired
```

---

## 5. Extension Points for Pro Add-on

Free exposes clean, documented hooks so `velox-pro-subscriptions-for-woocommerce` attaches seamlessly without modifying Free source:
- `velox_sub_is_pro_active` (bool filter)
- `velox_sub_register_gateway_drivers` (register Razorpay, WooPayments, etc.)
- `velox_sub_payment_failed` (attach Smart Retry Dunning engine)
- `velox_sub_before_customer_cancel` (intercept with retention save offers)
- `velox_sub_calculate_first_payment_date` & `velox_sub_first_payment_amount_minor` (billing sync & proration)
- `velox_sub_product_plan_options` (Subscribe & Save / Boxes)
- `velox_sub_admin_tabs` & `velox_sub_admin_render_tab_{slug}` (Analytics, Manual Builder, WCS Migrator, Pro Settings)
- `velox_sub_my_account_actions` (Switch Plan, Gift Claim)
