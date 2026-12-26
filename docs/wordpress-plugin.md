# GembaPay for WooCommerce (WordPress plugin)

[Back to Documentation](README.md) | [Back to Main README](../README.md)

---

## Overview

**Plugin:** Ivanov Payment Gateway with GembaPay — slug `ivanov-payment-gateway-with-gembapay`
**Version:** 1.6.8 · WordPress 6.0+ (tested up to 7.2) · WooCommerce 7.0+ (tested up to 11.4) · PHP 8.0+
**Download:** [WordPress.org plugin directory](https://wordpress.org/plugins/ivanov-payment-gateway-with-gembapay/) or
[gembapay.com/ivanov-payment-gateway-with-gembapay-1.6.7.zip](https://gembapay.com/ivanov-payment-gateway-with-gembapay-1.6.7.zip)
(every release has its version in the file name; the old address without a version redirects to the newest one)

> **Version note.** This page describes version **1.6.7** — the ZIP above, the WordPress.org directory (1.6.7
> since 26.12.2026) and the source in [`packages/woocommerce/`](../packages/woocommerce/). Versions before 1.3.0 verify only the legacy signature and cannot
> refund from WooCommerce; versions before 1.4.0 have a single API key field (no test/live switch).

The plugin adds GembaPay as a WooCommerce payment method. The customer pays on the hosted GembaPay
checkout by card, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact, EPS, BLIK or PayPal; signed webhooks keep the WooCommerce order up
to date — paid, refunded, expired, disputed, refund failed.

---

## Table of Contents

1. [Features](#features)
2. [Installation](#installation)
3. [Configuration](#configuration)
4. [Webhooks](#webhooks)
5. [What happens to the order](#what-happens-to-the-order)
6. [Refunds](#refunds)
7. [Order data](#order-data)
8. [Troubleshooting](#troubleshooting)

---

## Features

- One checkout for cards (incl. Apple Pay, Google Pay, Link), Revolut Pay, Bancontact and EPS (EUR) and BLIK (PLN) via Stripe, and PayPal
- The checkout page speaks the customer's browser language (English, Bulgarian, Spanish) and follows their light/dark setting
- Funds settle directly into the merchant's own Stripe / PayPal account
- **Refunds from the WooCommerce order screen** — full and partial
- Refunds made in the GembaPay dashboard or directly in Stripe / PayPal are added to the order
- Expired payment requests cancel the unpaid order; declined attempts add a note
- Disputes put the order on hold and restore it when the dispute is won
- The order shows **how the customer paid** (Card, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact, EPS, BLIK, PayPal)
- Amount check: a payment that does not match the order total / currency puts the order on hold
- **Test mode** with separate test and live API keys; a test payment never completes a live order
- Webhooks verified with the timestamped **Signature-V2** (replay protection)
- Classic checkout and the WooCommerce Cart / Checkout **blocks**
- Unpaid orders are not auto-cancelled by WooCommerce while the GembaPay payment request (24 h, or the *Payment time limit* from the settings) can still be paid
- HPOS (custom order tables) compatible

---

## Installation

**WordPress admin:** Plugins → Add New → search "Ivanov Payment Gateway with GembaPay" → Install → Activate.

**ZIP:** Plugins → Add New → Upload Plugin → choose the ZIP → Install → Activate.

**WP-CLI:**

```bash
wp plugin install ivanov-payment-gateway-with-gembapay --activate
wp plugin list | grep ivanov-payment-gateway-with-gembapay   # … active … (version)
```

---

## Configuration

WooCommerce → Settings → Payments → **GembaPay**:

| Setting | What to enter |
|---------|---------------|
| Enable/Disable | On |
| Title / Description | Shown to customers at checkout |
| Test mode | On: new payments use the test key (Stripe test mode / PayPal sandbox). Off: the live key. |
| Test API key | `gembapay_test_…` from GembaPay dashboard → API Keys (works before KYC) |
| Live API key | `gembapay_live_…` (works after KYC approval — automatic, usually minutes; in Limited mode live payments are capped at €3,000 per calendar month and €100 per calendar day until a legal representative verifies their identity) |
| Webhook secret | `whsec_…` from GembaPay dashboard → Webhooks → Endpoint and secret (shown once when it is created or rotated) |
| Webhook URL | Shown on this page — copy it into the GembaPay dashboard |
| Debug Log | Logs to WooCommerce → Status → Logs (source `gembapay`) |

**Keys are never shown again (1.6.6).** The key and secret fields stay empty on the settings page (a saved value shows
only its last four characters as a hint). Leave a field empty to keep the saved value, type to replace it, or tick
*Remove the saved value*. Instead of the database, the keys can live in `wp-config.php`:
`define( 'GEMBAPAY_API_KEY', '…' );`, `GEMBAPAY_TEST_API_KEY`, `GEMBAPAY_WEBHOOK_SECRET` — a defined constant takes the
place of the setting. Deleting the plugin removes its settings (keys and secret) from the database; the GembaPay details
on orders stay.

A key with the wrong prefix for its field is refused on save. Refunds always use the key of the
mode of the payment attempt that was **paid** (a test payment with the test key, a live one with the live key — also
when a later attempt of the same order used the other mode, since 1.6.7). Stripe and/or
PayPal must be connected in the GembaPay dashboard — also for test mode.

In the **GembaPay dashboard**:

1. **Webhooks → Endpoint and secret:** paste the Webhook URL from the plugin page, press **Save address**, copy the
   secret (shown once) into the plugin. If a secret already exists and you no longer have it, press **Rotate secret**.
2. **Webhooks → Events:** switch on `payment.refunded`, `payment.refund_failed`, `payment.expired`, `dispute.created`,
   `dispute.closed` (`payment.completed` is always on; `payment.failed` is optional — it only adds a note).
3. **API Keys → Permissions:** give the keys **`refunds:write`** if you want to refund from WooCommerce.

---

## Webhooks

The Webhook URL is generated by WooCommerce for your permalink setting:

| Permalinks | Webhook URL |
|------------|-------------|
| Pretty (e.g. "Post name") | `https://your-store.com/wc-api/gembapay_webhook/` |
| Plain | `https://your-store.com/?wc-api=gembapay_webhook` |

Always copy the URL shown on the plugin settings page.

**Verification.** The plugin requires `X-GembaPay-Signature-V2` (HMAC-SHA256 over `"<t>.<raw body>"`,
timestamp within 5 minutes, two signatures accepted during a secret rotation). A request with only the
legacy `X-GembaPay-Signature` is refused, unless a site explicitly opts in with the
`gembapay_accept_legacy_signature` filter. Invalid, altered or replayed webhooks are answered **401**
and change nothing. Details: [webhooks.md](webhooks.md).

**Answers to GembaPay.** `200` once handled (also for duplicates, dashboard test events, subscription
events, orders that are not from this shop and, since 1.6.7, orders that were deleted — so GembaPay does not keep
retrying them); `404` only when a `WC-…` order exists but does not know that GembaPay order ID (GembaPay retries); `409` when another delivery for the same order is still being
processed after 10 seconds (GembaPay retries; overlapping deliveries are handled one after the other, so a refund is
never recorded twice); `401` for a bad signature or a missing webhook
secret; `400` for an empty or non-JSON body.

---

## What happens to the order

| Event | Order |
|-------|-------|
| `payment.completed` | Paid → **Processing** (or Completed for orders without shippable items). Transaction ID, reference, payment method and the **charge currency/amount** saved; note "GembaPay payment completed via Google Pay: 49.90 EUR …" (plus the charged EUR amount when PayPal charged another currency). If the amount or currency does not match the order (also the charged `amountPaid`, compared only in the order currency), the test/live mode of the paid attempt does not match (or the webhook does not say it) → **On hold** with a note instead. A payment that arrives after the order was **cancelled** → **On hold** with a note (check the stock) instead of reviving the order. A second payment for an order that was already paid — also one now on hold (dispute) or refunded — only adds a note (refund the duplicate in the GembaPay dashboard). |
| `payment.refunded` | A WooCommerce refund record is created (unless the refund was made from this shop), plus a note. A full refund → **Refunded**. A refund in another currency than the order (a RON order PayPal charged in EUR): the whole payment refunded → the rest of the order is recorded; a partial one → a note only (record it with *Refund manually*). |
| `payment.refund_failed` | Since 1.6.7: a note that the refund **failed** at Stripe/PayPal and the money did not reach the customer (with the reason code). The order status and the WooCommerce refund record are not changed — refund again or contact the customer. |
| `payment.failed` | Note only — the customer can still pay until the request expires. |
| `payment.expired` | Unpaid order → **Cancelled**. A paid order is never touched. |
| `dispute.created` | Processing / Completed order → **On hold** with a note; reply in your Stripe / PayPal account. |
| `dispute.closed` | Won → previous status restored. Lost → note (the money went back to the customer). |

Each event is processed once per order (by `eventId`). Refunds, failed refunds and disputes of a payment attempt that
is **not** the one that paid the order (e.g. a duplicate payment from a second browser tab that you refunded in the
GembaPay dashboard) only add a note — the order is not marked refunded or put on hold (since 1.6.7).

---

## Refunds

Use the standard **Refund** button on the order (full or partial amount). The plugin calls
`POST /api/v1/refunds` with the **currency the customer was charged in** and an `Idempotency-Key` (unique per shop;
reused only to retry a refund whose outcome is unknown), so a retried request cannot refund twice. The money
goes back to the customer's card / PayPal; the order gets a note with the GembaPay refund ID. A refund the provider has
not confirmed yet says *pending* in its note; if it fails later, `payment.refund_failed` adds a note.

**Orders charged in another currency (1.6.7).** PayPal does not accept every currency: an order in such a currency
(e.g. RON) is charged in EUR, and GembaPay refunds in EUR. Such an order can be refunded **in full** from WooCommerce
(GembaPay refunds everything left); a **partial** refund is refused with an explanation — make it in the GembaPay
dashboard in EUR and record it on the order with *Refund manually*. Up to 1.6.6 the plugin sent the RON amount, which
was refunded as EUR (about five times too much); GembaPay now refuses that request (`currency_required`).

If the API key lacks `refunds:write`, WooCommerce shows: *"Refund not allowed: give your GembaPay API
key the "refunds:write" permission …"* — add it in GembaPay dashboard → API Keys → Permissions.

Refunds made outside WooCommerce (GembaPay dashboard, Stripe Dashboard, PayPal) arrive as
`payment.refunded` and are recorded on the order automatically.

---

## Order data

| Meta key | Content |
|----------|---------|
| `_gembapay_order_id` | GembaPay order ID of the latest payment attempt (`WC-<order>-<time>-<random>` since 1.6.7, `WC-<order>-<time>` before) |
| `_gembapay_order_ids` | All GembaPay order IDs the order had |
| `_gembapay_paid_order_id` | The GembaPay order ID that was actually paid (used for refunds) |
| `_gembapay_paid` | `yes` once a payment completed the order (1.6.7) |
| `_gembapay_charge_currency` / `_gembapay_charge_amount` | What the customer was charged (refunds are made in this currency; 1.6.7) |
| `_gembapay_mode` / `_gembapay_order_modes` | `test` or `live` — of the last attempt / of every attempt |
| `_gembapay_expires_at` | When the GembaPay payment request expires (Unix time) |
| `_gembapay_reference` | Provider payment ID (Stripe `pi_…` / PayPal capture ID); also the WooCommerce transaction ID |
| `_gembapay_payment_method` | `card`, `apple_pay`, `google_pay`, `link`, `revolut_pay`, `bancontact`, `eps`, `blik` (empty for PayPal) |
| `_gembapay_provider` / `_gembapay_network` | `stripe` / `paypal` |
| `_gembapay_refund_ids` | GembaPay refund IDs already recorded |
| `_gembapay_failed_refund_ids` | GembaPay refund IDs whose failure was noted (1.6.7) |
| `_gembapay_dispute_id` | Last dispute ID |
| `_gembapay_event_ids` | Last processed webhook event IDs |

**Payment metadata (1.6.0).** Every payment request carries GembaPay [metadata](api-reference.md#metadata):
`source` = `woocommerce`, `wcOrderId` and `wcOrderNumber` — visible on the payment in GembaPay, Stripe and PayPal.
Add your own (e.g. an affiliate's code and commission for the [partner statements](partner-statements.md)) with the
`gembapay_payment_metadata` filter:

```php
add_filter( 'gembapay_payment_metadata', function ( $metadata, $order ) {
    $metadata['partnerRef']       = 'P-7K2M9Q';
    $metadata['partnerFeeAmount'] = '2.50';   // the partner's commission for this order
    return $metadata;
}, 10, 2 );
```

Up to 20 keys (A–Z a–z 0–9 _, 1–40 characters) with scalar values; anything the API would refuse is dropped, so a
filter can never stop a payment.

The order emails, and the WooCommerce order-received page when the customer opens it, show
"Paid with: Google Pay" and the reference.

**After paying, the customer is not sent back to the shop automatically.** At checkout the plugin
redirects the customer to the GembaPay checkout; after paying they see GembaPay's confirmation page.
The WooCommerce order is updated by the `payment.completed` webhook, independent of where the
customer goes next, and WooCommerce emails the customer the usual order confirmation. The payment
request stays payable for 24 hours, or for the **Payment time limit (minutes)** set in the plugin settings
(5 … 1440; empty = 24 hours); with `payment.expired` switched on, an order that was never paid
is cancelled when it expires.

---

## Troubleshooting

| Problem | Check |
|---------|-------|
| Order stays "Pending payment" after paying | Is the Webhook URL in the GembaPay dashboard exactly the one on the plugin page? GembaPay dashboard → Webhooks → Delivery log shows each attempt and your shop's answer. |
| Delivery log shows 401 | Webhook Secret in the plugin ≠ the one in GembaPay; or the server clock is more than 5 minutes off (use NTP). |
| Delivery log shows 404 | The URL points to another site, or the order does not know that payment (a deleted order is answered 200 since 1.6.7). |
| Refund refused: "This order is in RON, but the customer was charged … EUR" | PayPal charged another currency; refund in full here, or partially in the GembaPay dashboard (see [Refunds](#refunds)). |
| Refunds/disputes do not appear on orders | Switch those events on in GembaPay dashboard → Webhooks. |
| Refund button error about `refunds:write` | Add the permission to the API key. |

Enable **Debug Log** to see every webhook (event and ID) in WooCommerce → Status → Logs.

---

## Related Documentation

- [Webhooks](webhooks.md) — every event, payload and signature
- [API Reference](api-reference.md) — refunds and payment links API
- [Integration Guide](integration.md)
