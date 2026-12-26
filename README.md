# GembaPay — Payment Infrastructure for Merchants

**Version:** 3.0  
**License:** MIT  
**Status:** Production

---

## Overview

GembaPay is software-as-a-service payment infrastructure that lets merchants accept card and
PayPal payments through a single unified API. Payments are executed by Stripe and PayPal, which
are licensed payment institutions, and settle **directly into the merchant's own connected
account**. GEMBA LTD never holds, controls, or has access to merchant or customer funds.

**Website:** https://gembapay.com  
**Merchant Dashboard:** https://merchant-dashboard.gembapay.com  
**Developers:** https://gembapay.com/developers  
**API Documentation:** [`docs/api-reference.md`](docs/api-reference.md) · https://gembapay.com/docs

---

## Table of Contents

1. [Features](#features)
2. [Architecture](#architecture)
3. [Supported Currencies](#supported-currencies)
4. [Processing Fees](#processing-fees)
5. [Payment Links](#payment-links)
6. [Subscriptions](#subscriptions)
7. [Merchant Verification](#merchant-verification)
8. [Integration Packages](#integration-packages)
9. [Documentation](#documentation)
10. [Security](#security)
11. [Regulatory Position](#regulatory-position)
12. [License](#license)

---

## Features

**Direct Settlement**

- Funds settle straight into the merchant's own Stripe or PayPal account
- No intermediate custody, no escrow, no holding period imposed by GembaPay
- The platform fee (one-off payments 1% + €0.20; subscriptions 1% per billing cycle, no fixed part) is collected automatically at the time of the transaction
- One order, one payment: the checkout keeps at most one open card session and one PayPal order per order and never
  takes PayPal after the card has paid (or the other way round); a second payment that still gets through is refunded
  to the customer in full automatically (GembaPay's fee is not returned)

**Payment Methods**

- Stripe — credit and debit cards, Apple Pay, Google Pay, Link, Revolut Pay; Bancontact (Belgium) and EPS (Austria) in EUR, BLIK (Poland) in PLN
- **Tap to Pay on Android** — accept contactless cards, Google Pay and Apple Pay in person on the merchant's own
  Android phone (Android 13+, NFC): no card terminal to buy or rent, no monthly fee, the same GembaPay fee as an online
  card payment (1% + €0.20; Stripe's card fee is separate); a fiscal receipt is still required ([guide](docs/tap-to-pay.md))
- PayPal — PayPal balance, linked bank, Pay Later
- Recurring subscriptions — cards billed by Stripe Billing, PayPal billed by GembaPay from the customer's saved PayPal; the platform fee (1% per billing cycle, no fixed part) is taken at source on every cycle

**Merchant Tools**

- Dashboard with transaction analytics and CSV export (amount in EUR, charged amount and currency, status in the dashboard language, payment reference)
- API key management
- Webhooks on one dashboard page — endpoint, signing secret, events, test sends and the delivery log; signed events
- Short payment reference for every payment request (`GP-7K2M9QXA`) — on the customer's receipt, searchable in the
  dashboard, in the API and in webhooks (`shortRef`); your `orderId` stays the id
- Multi-currency pricing (70 currencies)
- Real-time payment notifications
- Two-factor authentication for dashboard login (authenticator app or email code)
- Payment Links and QR codes — shareable, no-code payment pages (single-use or multi-use/donations)
- Subscriptions — recurring billing plans with hosted subscribe links and embeddable buttons
- Payment metadata — your own key/value data on every payment request (e.g. a partner code and its
  commission), passed to Stripe and PayPal and returned in the API and in webhooks
- Partner statements — payments grouped by partner per month, with the partner commission (card and
  PayPal), downloadable as CSV and PDF from the dashboard or the API

**Security**

- TLS everywhere, HSTS (one year, all subdomains), strict security headers; a per-response nonce Content Security Policy on gembapay.com
- Origin servers accept traffic only from Cloudflare, authenticated with GembaPay's own client certificate (Authenticated Origin Pulls)
- Dashboard sign-in: optional 2FA; a password found in known data breaches (Cloudflare leaked-credentials check) requires an e-mailed one-time code
- Re-authentication (current password + 2FA code) for connecting Stripe/PayPal, webhook, API-key and payment-method changes, a new website address, KYC submission, subscription plan changes from the dashboard, 2FA changes and pairing a Tap to Pay phone; each change is confirmed by an e-mail that names the change and how it was confirmed (also for 2FA on/off and signing out on all devices)
- Passwords of at least 10 characters, checked against common passwords and known breaches (Have I Been Pwned, k-anonymity — the password never leaves our servers)
- Signed webhooks (HMAC-SHA256)
- Scoped API keys, separate test and live credentials
- Rate limiting and abuse protection
- Automatic failover to a standby server in a second EU data centre, with split-brain protection (a primary that loses both the witness and the standby turns read-only) and PostgreSQL streaming replication over TLS 1.3 with verified certificates
- SPF `-all`, DKIM and DMARC `reject` for gembapay.com mail
- Encrypted off-site backups, including a continuous backup of every database change with point-in-time recovery (tested)
- Least-privilege database logins, hard deadlines on every outgoing call, Node.js 22 LTS on every service

---

## Architecture

```
                              GembaPay Architecture

┌─────────────────────────────────────────────────────────────────────────────┐
│                             Merchant Integration                             │
│                                                                              │
│   ┌────────────────┐         ┌──────────────────┐                            │
│   │  Merchant      │────────►│  GembaPay API    │                            │
│   │  Website/App   │  REST   │  (Node.js)       │                            │
│   └────────────────┘  API    └────────┬─────────┘                            │
│                                       │                                      │
└───────────────────────────────────────│──────────────────────────────────────┘
                                        │
                ┌───────────────────────┼───────────────────────┐
                │                       │                       │
                ▼                       ▼                       ▼
      ┌─────────────────┐     ┌─────────────────┐     ┌─────────────────┐
      │  Database       │     │  Payment Page   │     │  Payment        │
      │  (PostgreSQL)   │     │  (React)        │     │  Providers      │
      └─────────────────┘     └────────┬────────┘     │  Stripe/PayPal  │
                                       │              └────────┬────────┘
                                       │                       │
                                       └───────────┬───────────┘
                                                   │
                                                   ▼
                                        ┌─────────────────────┐
                                        │  Merchant's own     │
                                        │  Stripe / PayPal    │
                                        │  account (payout)   │
                                        └─────────────────────┘
```

GembaPay sits between the merchant's system and the payment providers. It creates the payment,
hosts the unified checkout page (English, Bulgarian, Spanish — error messages and money format included; light and
dark theme; built to WCAG 2.1 AA), records the
order, and notifies the merchant. It is never in the path of the money itself.

---

## Supported Currencies

Merchants set prices in their own currency. GembaPay accepts **70 currencies** for pricing
(`GET /api/customer/currencies`). Card payments are charged in the order currency (not available in KWD, BHD, OMR, JOD, GHS
and VES). PayPal charges in the order currency when PayPal supports it (AUD, BRL, CAD, CHF, CZK,
DKK, EUR, GBP, HKD, HUF, ILS, JPY, MXN, MYR, NOK, NZD, PHP, PLN, SEK, SGD, THB, TWD, USD), otherwise
in EUR at the current rate. Amounts are also converted to USD for
reporting at the rate of the moment the payment request is created.

---

## Processing Fees

| Method            | GembaPay fee | Provider fee                     |
| ----------------- | ------------ | -------------------------------- |
| Cards via Stripe  | 1% + €0.20   | charged separately by Stripe     |
| Tap to Pay (in person, Android) | 1% + €0.20 | charged separately by Stripe |
| PayPal            | 1% + €0.20   | charged separately by PayPal     |
| Subscriptions (Stripe or PayPal) | 1% per billing cycle, no fixed part | charged separately by Stripe / PayPal |

The fixed part of the one-off fee is set in EUR; for a payment in another currency it is converted to that currency at the
current exchange rate. No setup fees. No monthly fees. No withdrawal fees. Customers never pay a
GembaPay fee.

---

## Payment Links

Create a shareable payment link with a QR code from the dashboard — no website required.

- **Single-use** links — one customer, one payment
- **Multi-use** links — many payers on the same link, ideal for donations
- **Open amount** — let the payer choose how much to pay
- Optional expiry, customer confirmation email, and full status tracking in the dashboard
- Up to 1,000,000 EUR (or its equivalent) per payment; a limit is never exceeded — on a limited multi-use link every open
  checkout holds its share until it is paid or ends, and a payment the link still cannot take (e.g. a second payment on a
  single-use link) is refunded to the payer in full automatically when made by card or PayPal (GembaPay's fee is not returned)

---

## Subscriptions

Merchants create subscription plans in the dashboard or with their API key. Each plan gets a hosted
subscribe link and an embeddable button.

Card subscriptions are billed by **Stripe Billing**. PayPal subscriptions are billed by **GembaPay's own
engine**, which charges the customer's PayPal saved with the merchant at sign-up — retries after 1, 3
and 5 days, cancellation at the end of the paid period, never two charges for one cycle. GembaPay charges
1% per billing cycle, with no fixed part, taken at source by Stripe or PayPal. Customers can cancel at any time from the merchant's self-service Manage page using
a 6-digit email code (sent only to addresses with a live subscription with that merchant); cancellation is cancel-at-period-end. A price increase — a move to a dearer plan or a
plan re-priced upwards — is never charged without the customer's consent: they get an e-mail with a consent
link and keep their current price until they accept. Price decreases apply from the next renewal.

---

## Merchant Verification

Sign-up is only with an e-mail address and a 6-digit code sent to it. Verification is automatic, through
**Gemba Verify** (GEMBA IT's verification service): the company in the official business register
(Bulgaria, France, Norway, Czechia, Poland, Slovakia, Latvia, Estonia, Cyprus, United Kingdom, Denmark,
Greece), the VAT
number in VIES, and sanctions screening of the company and its representative. One legal representative
then verifies their identity with an ID document and a live selfie at Stripe (Stripe Identity) — directly,
or through a one-time personal link if someone else registered the account. Companies from countries whose
register cannot be read automatically upload a register extract to Gemba Verify. Merchants upload no
documents to GembaPay. An application with no decision yet is also approved (Full) when the merchant's
connected **live Stripe account is fully verified by Stripe** (charges and payouts enabled, nothing
outstanding) and Stripe's verified company is the company of the application — not for high-risk merchants
or applications under manual review; a later sanctions match
found by Gemba Verify still flags the account. Decisions are e-mailed to the merchant.

| Mode    | Live payments |
| ------- | ------------- |
| Test    | none — test keys only, no checks |
| Limited | up to €3,000 per calendar month and €100 per calendar day |
| Full    | no limit |

Details: [integration guide](docs/integration.md).

---

## Integration Packages

| Package                                      | Location                    |
| -------------------------------------------- | --------------------------- |
| Node.js SDK — npm package [`gembapay`](https://www.npmjs.com/package/gembapay) 1.9.11 | [`packages/npm/`](packages/npm/) |
| PHP SDK — Composer package [`gembapay/gembapay-php`](https://packagist.org/packages/gembapay/gembapay-php) 1.4.7 | [`ivanovslavy/gembapay-php`](https://github.com/ivanovslavy/gembapay-php) |
| WooCommerce plugin 1.6.7 — [WordPress.org](https://wordpress.org/plugins/ivanov-payment-gateway-with-gembapay/) | [`packages/woocommerce/`](packages/woocommerce/) |
| GembaPay Tap 0.3.7 — Android app for Tap to Pay | [Releases](https://github.com/ivanovslavy/gembapay/releases) (tag `tap-android-v…`) · [guide](docs/tap-to-pay.md) |

---

## Documentation

| Document                                    | Description                              |
| ------------------------------------------- | ---------------------------------------- |
| [`docs/README.md`](docs/README.md)          | Documentation index                      |
| [`docs/api-reference.md`](docs/api-reference.md) | REST API reference                  |
| [`docs/integration.md`](docs/integration.md) | Integration guide                       |
| [`docs/webhooks.md`](docs/webhooks.md)      | Webhook events and signature verification |
| [`docs/partner-statements.md`](docs/partner-statements.md) | Partner statements (metadata.partnerRef, commission, CSV/PDF) |
| [`docs/wordpress-plugin.md`](docs/wordpress-plugin.md) | WooCommerce plugin guide      |
| [`docs/tap-to-pay.md`](docs/tap-to-pay.md) | Tap to Pay — in-person card payments on an Android phone |

Developer resources (SDKs, plugin): https://gembapay.com/developers. The API
documentation is also published at https://gembapay.com/docs.

### Quick start

```bash
curl -X POST https://api.gembapay.com/api/merchant/payment-request \
  -H "Authorization: Bearer $GEMBAPAY_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"orderId":"ORDER-1001","amount":12.50,"currency":"EUR","description":"Order #1001"}'
# → 201 { "orderId": "ORDER-1001", "shortRef": "GP-7K2M9QXA", "paymentUrl": "https://payment.gembapay.com/checkout/<token>", ... }
```

When `currency` is omitted it defaults to `EUR`. The request can be paid for 24 hours. To reserve something for a shorter time add `expiresInMinutes`
(5 … 1440), e.g. `"expiresInMinutes":30`. To attach your own data (a partner code, its commission…) add a
`metadata` object of up to 20 string/number/boolean values — see [Metadata](docs/api-reference.md#metadata). An amount
may have at most the decimals of its currency (2, or none for JPY & co.) — more is refused with `400 too_many_decimals`.

Send the customer to `paymentUrl` (redirect or new tab — the checkout cannot be framed), then mark the
order paid when the signed `payment.completed` webhook arrives. Test keys (`gembapay_test_…`) work
before KYC; Stripe or PayPal must be connected in the dashboard first. Details:
[integration guide](docs/integration.md).

---

## Security

Security issues can be reported privately — see [`SECURITY.md`](SECURITY.md).

---

## Regulatory Position

GembaPay is operated by **GEMBA LTD**, a company registered in Bulgaria, European Union
(EIK: 208656371).

GEMBA LTD is **not** a payment institution, electronic money institution, or credit institution,
and does not itself execute, acquire, or settle payment transactions. All regulated payment
activity is carried out by Stripe and PayPal as licensed payment institutions, under the
merchant's own agreement with those providers. GembaPay is a software layer only.

The following merchant categories are **not supported** on GembaPay: forex/CFD trading, binary
options, cryptocurrency exchanges and crypto-to-fiat conversion services, custodial wallet
services, and token issuance platforms. See the
[Terms of Service](https://gembapay.com/terms) for the full list.

---

## License

MIT — see [`LICENSE`](LICENSE).
