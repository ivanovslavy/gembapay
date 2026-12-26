=== Ivanov Payment Gateway with GembaPay ===
Contributors: gembapay
Tags: woocommerce, payment gateway, apple pay, google pay, revolut pay
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.6.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept cards, Apple Pay, Google Pay, Revolut Pay and PayPal in WooCommerce with one GembaPay checkout. Refunds and disputes update your orders.

== Description ==

Ivanov Payment Gateway with GembaPay lets your WooCommerce shop accept cards, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact, EPS, BLIK and PayPal through a single, hosted checkout.

= Features =

* **One checkout** - Cards (incl. Apple Pay, Google Pay and Link), Revolut Pay, Bancontact and EPS (EUR) and BLIK (PLN) via Stripe, and PayPal
* **70 currencies** - Set prices in your local currency
* **Test mode** - Separate test and live API keys; test payments use the Stripe and PayPal sandboxes
* **Block checkout** - Works with the WooCommerce Cart and Checkout blocks and the classic checkout
* **Direct settlement** - Funds settle straight into your own Stripe or PayPal account
* **Low fees** - 1% + €0.20 per one-off payment for cards and PayPal; subscriptions 1% per billing cycle, no fixed part
* **Refunds from WooCommerce** - Full and partial refunds with the standard Refund button
* **Automatic order updates** - Paid, refunded, expired and disputed payments (and failed refunds) update the order through signed webhooks
* **Payment method on the order** - The order note, thank-you page and emails show how the customer paid (card, Apple Pay, Google Pay, Revolut Pay, Bancontact, EPS, BLIK, PayPal)
* **Amount check** - A payment that does not match the order total or currency puts the order on hold instead of completing it

= How It Works =

1. The customer selects GembaPay at checkout
2. The customer is redirected to the secure GembaPay checkout page
3. The customer pays by card, Apple Pay, Google Pay, Revolut Pay, Bancontact, EPS, BLIK or PayPal
4. GembaPay shows its own payment confirmation page (GembaPay does not redirect the customer back to the shop)
5. The order is marked paid by a signed webhook and WooCommerce sends the customer the usual order email

The payment request stays payable for 24 hours, or for the payment time limit you set in the plugin settings (5 to 1440 minutes); the plugin keeps WooCommerce from cancelling the unpaid order before then. With the payment.expired webhook switched on, an order that was never paid is cancelled when the request expires.

= Requirements =

* WooCommerce 7.0 or higher
* PHP 8.0 or higher
* A GembaPay merchant account with Stripe and/or PayPal connected (also needed in test mode)
* Approved KYC for live payments (test keys work without it)
* SSL certificate (HTTPS)

== Installation ==

= Automatic Installation =

1. Log in to your WordPress dashboard
2. Go to Plugins > Add New
3. Search for "Ivanov Payment Gateway with GembaPay"
4. Click "Install Now" and then "Activate"

= Manual Installation =

1. Download the plugin zip file
2. Go to Plugins > Add New > Upload Plugin
3. Choose the zip file, click "Install Now" and activate the plugin

= Configuration =

1. Go to WooCommerce > Settings > Payments and open "GembaPay"
2. Enable the payment method and enter your GembaPay test API key (gembapay_test_...) and/or live API key (gembapay_live_...), and the webhook secret (whsec_...)
3. Tick "Test mode" to take sandbox payments with the test key; untick it to go live
4. Copy the Webhook URL shown on that page into your GembaPay dashboard: Webhooks > Endpoint and secret (one page for the address, the secret, the events, test sends and the delivery log). Press Save address and paste the secret shown once into the plugin settings
5. In the GembaPay dashboard under Webhooks, switch on payment.refunded, payment.refund_failed, payment.expired, dispute.created and dispute.closed (payment.completed is always on)
6. To refund from WooCommerce, give your API keys the "refunds:write" permission (GembaPay dashboard > API Keys > Permissions)

== Frequently Asked Questions ==

= Do I need a GembaPay account? =

Yes. Register at gembapay.com. Test API keys work right away; live keys need approved KYC verification.

= What currencies are supported? =

GembaPay supports 70 currencies for pricing. Cards are charged in the order currency. PayPal charges in the order currency when PayPal supports it, otherwise in EUR.

= Where does the money go? =

Payments settle directly into your own connected Stripe or PayPal account. GembaPay never holds your funds.

= What are the fees? =

* Cards, Apple Pay, Google Pay, Revolut Pay, Bancontact, EPS, BLIK: 1% + €0.20 + Stripe fees
* PayPal: 1% + €0.20 + PayPal fees
* Subscriptions (Stripe or PayPal, set up in the GembaPay dashboard — not handled by this plugin): 1% per billing cycle, no fixed part, + Stripe / PayPal fees

= How do refunds work? =

Use the Refund button on the WooCommerce order, for the full amount or part of it. The refund is made through GembaPay and the money goes back to the customer's card or PayPal account. Refunds made in the GembaPay dashboard or directly in your Stripe or PayPal account are also added to the order automatically, once the payment.refunded webhook is switched on.

PayPal does not accept every currency: an order in such a currency (e.g. RON) is charged in EUR, and GembaPay refunds in the currency the customer was charged in. Such an order can be refunded in full from WooCommerce; make a partial refund in the GembaPay dashboard (in EUR) and record it on the order with "Refund manually". If Stripe or PayPal later reports that a refund failed, the payment.refund_failed webhook adds a note to the order.

= What happens when a customer disputes a payment? =

With dispute webhooks switched on, a processing or completed order is put on hold with a note. Respond to the dispute in your Stripe or PayPal account. If you win, the order returns to its previous status; if you lose, a note says so.

= Is it secure? =

Yes. Card details never reach your shop: they are entered on the GembaPay / Stripe checkout page. Every webhook is signed with your webhook secret and a timestamp (X-GembaPay-Signature-V2), and the plugin rejects unsigned, altered or replayed (older than 5 minutes) webhooks.

= Does the customer come back to my shop after paying? =

No. GembaPay shows its own confirmation page and does not redirect back. The order is updated by the webhook within seconds, and WooCommerce emails the customer the order confirmation.

= Can I send affiliate / partner data with a payment? =

Yes. Every payment already carries `source`, `wcOrderId` and `wcOrderNumber` as GembaPay metadata (you see them on the payment in GembaPay, Stripe and PayPal). Add your own with the `gembapay_payment_metadata` filter, for example an affiliate's code and commission:

`add_filter( 'gembapay_payment_metadata', function ( $metadata, $order ) { $metadata['partnerRef'] = 'P-7K2M9Q'; $metadata['partnerFeeAmount'] = '2.50'; return $metadata; }, 10, 2 );`

`partnerRef` and `partnerFeeAmount` feed the monthly partner statements in the GembaPay dashboard. Up to 20 keys (letters, digits, underscore) with text or number values; anything else is dropped.

= Can I keep the keys out of the database? =

Yes. Define `GEMBAPAY_API_KEY`, `GEMBAPAY_TEST_API_KEY` and/or `GEMBAPAY_WEBHOOK_SECRET` in wp-config.php; they then take the place of the values on the settings page. The settings page never shows a saved key, only its last four characters.

= How do I rotate the webhook secret? =

Press "Rotate secret" on the Webhooks page of the GembaPay dashboard and paste the new secret into the plugin settings. For 24 hours GembaPay signs every webhook with both the new and the old secret, so nothing is lost while you switch.

== External services ==

This plugin connects to the GembaPay API (https://api.gembapay.com), operated by GEMBA LTD, to take payments and refunds. It is required for the plugin to work.

* **When a customer places an order with GembaPay**, the plugin sends the order ID, the order total, the currency, a short description ("Order #123") and metadata (the WooCommerce order ID and order number, plus anything a site adds with the `gembapay_payment_metadata` filter) to GembaPay, which returns the checkout page address. The customer is then redirected to the GembaPay checkout page (https://payment.gembapay.com), where they enter their payment details for Stripe or PayPal.
* **When you refund an order from WooCommerce**, the plugin sends the GembaPay order ID, the refund amount, the currency of the payment and the reason you entered.
* **GembaPay sends webhooks to your shop** (the Webhook URL shown on the plugin settings page) when a payment is completed, refunded, expired or disputed, or when a refund fails.

Your API key is sent with each request to identify your merchant account. No other customer data is sent by the plugin.

GembaPay terms of service: https://gembapay.com/terms
GembaPay privacy policy: https://gembapay.com/privacy

Card payments are processed by Stripe (https://stripe.com/legal, https://stripe.com/privacy) and PayPal payments by PayPal (https://www.paypal.com/legalhub, https://www.paypal.com/privacy), under their own terms.

== Screenshots ==

1. Payment method on checkout page
2. GembaPay unified checkout
3. Plugin settings page
4. Order details with transaction info

== Changelog ==

= 1.6.8 =
* The settings page points to the new place of the webhook secret in the GembaPay dashboard: Webhooks → Endpoint and secret (all webhook settings are now on one page).
* Readme: where to paste the webhook URL, the currency FAQ, failed refunds update the order.

= 1.6.7 =
* Fix (refunds in another currency): when PayPal took a payment in EUR because it does not accept the order currency (e.g. RON), a partial refund from WooCommerce refunded the RON amount as EUR — about five times too much — and a full refund failed. The plugin now remembers the currency the customer was charged in and sends it with every refund. Such an order is refunded in full from WooCommerce; a partial refund is refused with an explanation (make it in the GembaPay dashboard in the charged currency and record it with "Refund manually").
* Fix: a refund made in the GembaPay dashboard (or Stripe / PayPal) in another currency than the order is no longer recorded with the wrong amount: the whole payment refunded marks the rest of the order refunded; a partial one adds a note for you.
* New: payment.refund_failed — when Stripe or PayPal reports that a refund failed after all, a note on the order says the money did not reach the customer. The order status is not changed. Switch the event on in the GembaPay dashboard (Webhooks). A refund that the provider has not confirmed yet is marked "pending" in its note.
* Fix: a refund, failed refund or dispute of a duplicate payment (the customer paid twice, e.g. in two tabs, and you refunded the duplicate) no longer marks the real order refunded or puts it on hold — only a note is added.
* Fix: a second payment no longer completes an order that was already paid and is now on hold (dispute) or refunded; the attempt that paid the order is recorded only after the amount and mode checks.
* Fix: a refund from WooCommerce uses the test or live key of the payment that was actually paid, and its Idempotency-Key is unique per shop (two shops on one GembaPay account) and is reused only to retry a refund whose outcome is unknown.
* The charged amount (amountPaid / currencyPaid) is compared with the order total only in the same currency.
* A webhook for a deleted order is acknowledged instead of being retried for 72 hours; two payment attempts started in the same second no longer get the same GembaPay order ID.
* Tested with WordPress 7.2 and WooCommerce 11.4.

= 1.6.6 =
* Security: the API keys and the webhook secret are no longer printed into the settings page. The fields stay empty; leave one empty to keep the saved value, type to replace it, or tick "Remove the saved value". They can also be set in wp-config.php (GEMBAPAY_API_KEY, GEMBAPAY_TEST_API_KEY, GEMBAPAY_WEBHOOK_SECRET).
* Security: deleting the plugin now removes its settings (API keys, webhook secret) from the database.
* Test and live: the mode of every payment attempt is remembered, and a payment whose webhook does not say test or live puts the order on hold instead of completing it.
* Refunds: overlapping deliveries of the same webhook are processed one after the other, so a refund is never recorded twice.
* A payment that arrives after the order was cancelled puts the order on hold with a note (check the stock) instead of reviving it.
* The amount check allows half of the smallest price unit (also correct for currencies with 3 decimals) and also checks the charged amount when GembaPay sends it.

= 1.6.5 =
* Texts: the fees now also state the subscription fee — 1% per billing cycle, no fixed part (one-off payments stay 1% + €0.20). No code change.

= 1.6.4 =
* Texts: the plugin author and the operator of the GembaPay API are named GEMBA LTD — the company's name in Latin script as entered in the Bulgarian Trade Register (03.12.2026). Same company, no code change.

= 1.6.3 =
* New: an order paid with Bancontact, EPS or BLIK (offered by the GembaPay checkout since 22.12.2026 — Bancontact and EPS in EUR, BLIK in PLN) shows that method as the payment method.

= 1.6.2 =
* Texts: Revolut Pay in the default title/description and the settings; the webhook secret hint points to Payment Settings → Webhook Settings.
* Fix: when a customer retried the payment, the expiry of an earlier, unpaid attempt cancelled the order although the customer was still paying through the new attempt. Only the current attempt's expiry cancels the order now; an older one only adds a note.

= 1.6.1 =
* New: an order paid with Revolut Pay (offered by the GembaPay checkout since 15.12.2026) shows "Revolut Pay" as the payment method.

= 1.6.0 =
* New: every payment carries metadata — source "woocommerce", the WooCommerce order ID and order number — so a payment can be matched to its order in Stripe and PayPal as well. The GembaPay order ID is unchanged.
* New: filter `gembapay_payment_metadata` to add your own data, e.g. an affiliate's code and commission (`partnerRef`, `partnerFeeAmount`) for the GembaPay partner statements. Invalid entries are dropped, never sent.

= 1.5.0 =
* New: optional payment time limit (5 to 1440 minutes) in the settings. Empty keeps the 24 hours as before.

= 1.4.0 =
* New: Test mode with separate test and live API keys. Test orders are refunded with the test key, live orders with the live key; a key with the wrong prefix is refused on save. Settings from 1.3.x with a test key are moved to the test key field automatically.
* New: WooCommerce Cart and Checkout blocks support.
* New: unpaid GembaPay orders are not auto-cancelled by WooCommerce while the GembaPay payment request (24 hours) can still be paid.
* Security: webhooks must carry X-GembaPay-Signature-V2 (GembaPay sends it on every webhook); the legacy signature alone is refused. A test payment never completes a live order.
* Fix: a partial refund made from WooCommerce was recorded twice, because GembaPay sends the payment.refunded webhook before it answers the refund request.
* Fix: refunds use the payment that was actually completed when the customer started paying more than once; a second payment for an already paid order adds a note.
* Fix: the customer is no longer told they return to the shop; the readme describes the real flow (GembaPay confirmation page, order updated by webhook).
* Customers see a generic message when the payment cannot be started; the GembaPay error (e.g. NO_PAYMENT_METHOD) goes to the order note and the log.

= 1.3.0 =
* New: refunds from the WooCommerce order screen (full and partial) through the GembaPay API.
* New: refunds made in the GembaPay dashboard or directly in Stripe / PayPal are added to the order (payment.refunded webhook).
* New: expired payment requests cancel the unpaid order; declined attempts add an order note without failing the order.
* New: disputes put the order on hold with a note and restore it when the dispute is won.
* New: the order shows how the customer paid — card, Apple Pay, Google Pay, Link or PayPal.
* New: verifies the timestamped X-GembaPay-Signature-V2 header (replay protection); the old signature is only used when no V2 header is sent.
* New: a payment whose amount or currency does not match the order puts the order on hold instead of completing it.
* Fix: the provider transaction reference is now saved, so it shows on the order, the thank-you page and the emails.
* Fix: test webhooks, subscription events and orders that are not from this shop are acknowledged instead of being retried for 72 hours.
* Fix: no PHP 8.2 dynamic-property notices; log location text works with current WooCommerce.
* Tested with WordPress 7.1 and WooCommerce 11.2.

= 1.2.0 =
* Updated the plugin listing and gateway labels to the supported payment methods (Stripe cards and PayPal).
* Clarified that funds settle directly into the merchant's own connected account.

= 1.1.1 =
* Fixed webhook signature verification to match GembaPay's signing exactly: the signature is a bare HMAC-SHA256 hex string (no "sha256=" prefix) over the raw request body.

= 1.1.0 =
* Order detail / status lookups now use the authenticated merchant API endpoints.
* readme: aligned stated requirements to WooCommerce 7.0 / PHP 8.0.

= 1.0.0 =
* Initial release

== Upgrade Notice ==

= 1.6.8 =
Text only: the settings page shows the new place of the webhook secret in the GembaPay dashboard. No change to payments.

= 1.6.7 =
Fixes refunds of orders that PayPal charged in another currency (e.g. RON orders paid in EUR) and duplicate-payment refunds marking the real order refunded. Recommended for every shop. Switch on payment.refund_failed in the GembaPay dashboard.

= 1.6.6 =
Security and webhook hardening. Your saved keys stay; the settings page no longer shows them.

= 1.6.5 =
Fee texts only. No settings change.

= 1.6.4 =
Company name in the texts only. No settings change.

= 1.6.3 =
Orders paid with Bancontact, EPS or BLIK show that method. No settings change.

= 1.6.2 =
Fixes orders being cancelled by the expiry of an earlier payment attempt. Recommended.

= 1.6.1 =
Orders paid with Revolut Pay show "Revolut Pay" as the payment method. No settings change.

= 1.6.0 =
Payments carry the WooCommerce order ID and number as GembaPay metadata; new filter gembapay_payment_metadata for affiliate data. No settings change.

= 1.5.0 =
Optional payment time limit; no change unless you set it.

= 1.4.0 =
Test mode with separate keys, block checkout support, stricter webhook signatures and a fix for partial refunds being recorded twice. Recommended update.

= 1.3.0 =
Refunds from WooCommerce, automatic refund/expiry/dispute updates, payment method on the order and replay-protected webhooks. Recommended update.

= 1.1.0 =
Uses the authenticated GembaPay merchant endpoints for order lookups. Recommended update.
