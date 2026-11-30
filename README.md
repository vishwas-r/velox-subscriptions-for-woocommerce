# VeloX - Subscriptions for WooCommerce

Modern, lightweight, HPOS- and Checkout-Blocks-native recurring payments and subscriptions engine for WooCommerce.

## Features (Free Core)
- Unlimited subscribers, simple & variable subscription products
- Flexible billing cycles (days, weeks, months, years), free trials, sign-up fees, and finite billing lengths
- Mixed carts (purchase one-time & subscription items together) and grouped recurring carts
- WooCommerce Cart & Checkout Blocks + Classic Checkout + HPOS compatibility
- Per-event Action Scheduler billing engine with atomic renewal locks & Health Monitor
- Customer My Account portal: Pause, Resume, Cancel (with exit reason capture), Update Payment Method, Early Renew
- Core payment gateway drivers: Stripe (off-session tokens), PayPal Payments (vaulting), and Manual Renewals (BACS/COD/Invoice pay links)
- 100% WordPress Plugin Check (PCP) aligned

## Development
```bash
composer install
composer run phpcs
composer test
```
