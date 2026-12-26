# GembaPay API Reference

[Back to Documentation](README.md) | [Back to Main README](../README.md) | [Developer page](https://gembapay.com/developers)

---

## Overview

The GembaPay API lets a merchant create payment requests, send the customer to a hosted checkout
(card via Stripe — incl. Apple Pay, Google Pay, Link — Revolut Pay, Bancontact, EPS and BLIK via Stripe, or PayPal), learn the result by webhook or by
asking the API, refund, create payment links and run subscriptions.

**Base URL:** `https://api.gembapay.com`
**Checkout host:** `https://payment.gembapay.com`
**Merchant dashboard:** `https://merchant-dashboard.gembapay.com`

`GET https://api.gembapay.com/` and `GET /api/info` describe the service (name and payment methods);
since 26.12.2026 they no longer return an application `version` — do not rely on one.

All bodies are JSON (`Content-Type: application/json`). Amounts in responses that come straight
from the database (`amountUsd`, `amountOriginal` in order records) are **decimal strings**
(`"13.68"`); parse them as decimals, not floats.

---

## Table of Contents

1. [Authentication and modes](#authentication-and-modes)
2. [Payment requests](#payment-requests)
3. [Checkout, redirect and what happens after payment](#checkout-redirect-and-what-happens-after-payment)
4. [Order status](#order-status)
5. [Refunds (API v1)](#refunds-api-v1)
6. [Payment links](#payment-links)
7. [Subscriptions](#subscriptions)
8. [Partner statements](#partner-statements)
9. [Statistics](#statistics)
10. [Currencies and conversion](#currencies-and-conversion)
11. [Dashboard-only endpoints](#dashboard-only-endpoints)
12. [Webhooks](#webhooks)
13. [Errors](#errors)
14. [Rate limits](#rate-limits)

---

## Authentication and modes

There are three kinds of endpoint:

| Kind | Auth | Used for |
|------|------|----------|
| Merchant API | `Authorization: Bearer <API key>` | Everything an integration does from **its server**. |
| Dashboard | `Authorization: Bearer <JWT>` from the dashboard login | Settings that are made in the merchant dashboard (webhook URL and events, API keys, Stripe/PayPal connection, transaction list, some subscription views). An API key on these answers `401 Invalid or expired token`. |
| Public | none | Used by the hosted checkout / subscribe / manage pages; identified by an unguessable token. |

### API keys

Create keys in the dashboard (**API Keys**). The full key is shown once.

```
Test: gembapay_test_<48 hex characters>
Live: gembapay_live_<48 hex characters>
```

- **The key decides the mode.** A `gembapay_test_` key creates test payments (Stripe test mode,
  PayPal sandbox); a `gembapay_live_` key real ones. There is no `testMode` flag in the request.
- **Test keys work without KYC.** A **live** key answers
  `403 { "error": "KYC verification required", "code": "kyc_required", "message": "…", "kycStatus": "pending", "kycUrl": "…" }`
  until the merchant's KYC is approved.
- **Limited mode: two limits.** A merchant approved in **Limited** mode (company checked, but no legal
  representative has verified their identity yet, or a country without an online business register) can
  take live payments up to **€3,000 per calendar month** and **€100 per calendar day** (UTC; confirmed
  live payments, converted to euro). Both are enforced:
  - a request that **creates** a live payment (`POST /api/merchant/payment-request`, `POST /api/v1/payment-links` with a
    fixed amount, subscribing to a live plan, a Tap to Pay sale) is refused when the
    month's or the day's volume **plus this amount** would exceed a limit (reaching it exactly is allowed);
  - once a limit is reached, every **live**-key request is refused;
  - since 26.12.2026 an **open live checkout holds its amount**: while a card session, a PayPal order, a Tap
    to Pay sale or a subscription checkout of a Limited merchant is open, its amount counts as used on every
    path (new requests, links, renewals, Tap). The hold ends when the payment is recorded, the request is no
    longer pending, or the checkout closes; a Limited merchant's card session stays open for about **60
    minutes** (not the usual 23.5 hours), so an abandoned checkout does not hold the limit for a day. PayPal
    captures are checked again just before the money is taken;
  - the volume is **gross**: refunded payments still count toward the limits;
  - a live payment that the provider completes on its own and that still lands over a limit (or after the
    account was stopped) is **recorded as usual and reviewed by GembaPay** — it is never dropped.

  The answer is
  `403 { "error": "Daily limit reached", "code": "daily_limit_reached", "message": "…", "kycTier": "limited", "limits": { "monthlyCapEur": 3000, "dailyCapEur": 100, "monthUsedEur": 40, "dayUsedEur": 60 }, "kycUrl": "https://merchant-dashboard.gembapay.com/dashboard/kyc" }`
  — or the same with `"error": "Monthly limit reached", "code": "monthly_limit_reached"` (reported first
  when both would be exceeded). If a non-euro amount cannot be converted (no rate), the payment is refused
  rather than allowed. The limits are lifted as soon as a legal representative verifies their identity
  (Dashboard → KYC); the daily one starts again at 00:00 UTC, the monthly one on the 1st. Test keys are
  not affected.
- **Stripe or PayPal must be connected — also in test mode.** Without a connected and enabled
  method, creating a payment answers `400 NO_PAYMENT_METHOD` (see [Errors](#errors)).
- **Server-side only.** Never put an API key in a browser or mobile app. Browser calls are refused
  by CORS anyway (only GembaPay's own sites are allowed origins).
- **Domain binding (browser requests).** When the merchant has a website URL set **and** KYC is
  approved, a request that carries an `Origin` or `Referer` header whose host is not exactly that
  website's host (`www.shop.com` ≠ `shop.com`; `localhost` and `127.0.0.1` are allowed) answers
  `403 Domain not allowed`. Server-to-server calls send no `Origin`/`Referer` and are not affected.
  A changed website address applies at once (the new website is then reviewed by GembaPay; KYC is not
  repeated).
- A revoked, disabled or expired key answers `401` (`Invalid or expired token`,
  `API key is disabled`, `API key has expired`); an account that is not active `401 Merchant account is not active`.
- A **suspended** merchant account answers every key (test and live) with
  `403 { "error": "Account suspended", "code": "merchant_suspended", "message": "…" }` — see
  [Suspended account](integration.md) for what happens to checkouts, links and subscriptions.

**Permissions (scopes).** Reading never needs one. These writes need a permission on the key
(Dashboard → API Keys → Permissions); without it the answer is `403 { "code": "missing_scope" }`:

| Permission | Allows |
|------------|--------|
| `refunds:write` | `POST /api/v1/refunds` |
| `payment_links:write` | `POST`, `PATCH`, `DELETE /api/v1/payment-links…` |
| `subscriptions:write` | `POST /api/subscriptions` (create a plan), `POST /api/subscriptions/plan/:token/subscribe`, `POST /api/subscriptions/plan/:token/reprice`, `POST /api/subscriptions/subscribers/:id/cancel` (since 2026-12-15) |
| `subscriptions:change_plan` | `POST /api/subscriptions/subscribers/:id/change-plan` and `…/change-plan/cancel` |

Creating a payment request, reading orders and listing plans need no permission. The dashboard login
needs none of these permissions.

### Dashboard JWT

Issued by the dashboard login, valid for **7 days** (since 2026-12-15; before 30 days). Signing out revokes it at once;
a password reset, a password change and **Sign out everywhere** end every earlier session. Integrations should not need it; it is listed here
only so you can tell which endpoints are dashboard-only.

**Accounts and sign-in (dashboard; since 7 Dec 2026).**

| Step | Endpoint | Notes |
|------|----------|-------|
| Sign-up, step 1 | `POST /api/auth/register/send-code` `{ email, password, companyName, turnstileToken }` | E-mails a 6-digit code (valid 5 minutes). The answer is the same whether or not the address already has an account; an existing account gets a "you already have an account" e-mail instead of a code. |
| Sign-up, step 2 | `POST /api/auth/register/verify-code` `{ email, code }` | Creates the account with the e-mail **confirmed**. 3 wrong codes → 30 min block, 6 → 24 h. |
| Old sign-up without a code | `POST /api/auth/register` | `410 {"code":"signup_requires_code"}` |
| Confirm the e-mail (older accounts) | `POST /api/auth/email/confirm/send`, `POST /api/auth/email/confirm/verify` `{ code }` | JWT. Code valid 10 minutes, a new one at most once a minute; 5 wrong entries void the code, 10 lock the step for 24 h. `GET /api/auth/me` returns `emailConfirmed` and `emailConfirmedAt`. |
| Sign-in | `POST /api/auth/login` | With two-factor on: a challenge, then `POST /api/auth/login/2fa` (at most 5 wrong codes per challenge). A correct code e-mailed to the account's current address also confirms that address. |
| Forgot password, step 1 | `POST /api/auth/password/forgot` `{ email, turnstileToken }` | Always the same answer, whether or not the address has an account; only an existing account gets the 6-digit code (valid 10 minutes, a new one at most once a minute). |
| Forgot password, step 2 | `POST /api/auth/password/reset` `{ email, code, newPassword, twoFactorCode? }` | New password: at least 10 characters, not a common password, not the e-mail address and not found in known data breaches (`400 weak_password` / `password_pwned`, with `minLength`). A wrong, expired or unknown code answers the same `400 {"code":"invalid_code"}`; 5 wrong entries void the code, 10 lock the reset for 24 h. With an **authenticator app** as two-factor, a correct e-mail code first answers `409 {"code":"second_factor_required"}` — send it again with `twoFactorCode` (app or backup code). On success every existing dashboard session is signed out, the account e-mail counts as **confirmed**, and a "your password was changed" e-mail is sent. Sign in again afterwards. |

---

## Payment requests

### Create a payment request

`POST /api/merchant/payment-request` — API key.

```bash
curl -X POST https://api.gembapay.com/api/merchant/payment-request \
  -H "Authorization: Bearer $GEMBAPAY_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"orderId":"ORDER-12345","amount":12.50,"currency":"EUR","description":"Order #12345"}'
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `orderId` | string | yes | Your order id. Unique within **your** account across test **and** live — reusing one answers `409 Order ID already exists`. Use a fresh id per payment attempt (e.g. `WC-1234-1732950000`). |
| `amount` | number or numeric string | yes | Greater than 0, in `currency`; at most **1,000,000 EUR or its equivalent** in `currency` (converted at GembaPay's current rate). Above it → `400` with `"code": "AMOUNT_TOO_LARGE"`. |
| `currency` | string | no | ISO 4217 code, default **`EUR`** (since 2026-12-07; before that `USD` — an integration that relied on the old default must now send `"currency": "USD"`). 70 currencies; list: [`GET /api/customer/currencies`](#currencies-and-conversion). |
| `description` | string | no | Shown on the checkout. Default `Payment for <orderId>`. |
| `expiresInMinutes` | integer | no | How long the request can be paid, **5 … 1440** minutes. Default `1440` (24 hours). |
| `metadata` | object | no | Your own key/value data (e.g. a partner/affiliate reference) — stored with the order, sent to Stripe and PayPal, returned by the API and in webhooks, never shown to the customer. See [Metadata](#metadata). |

No other fields are read: there is **no** `customerEmail` or `returnUrl`/`successUrl`/`cancelUrl` parameter.
By default a payment request **expires 24 hours** after creation — see [Expiry](#expiry).

**Whole-unit currencies.** JPY, KRW, VND, CLP, PYG, ISK and UGX take whole amounts only (`1000`,
not `1000.50`), otherwise `400`. **Cards are not available** in KWD, BHD, OMR, JOD, GHS and VES —
the checkout then hides the card option. Cards are charged in the order currency; PayPal charges in
the order currency when PayPal supports it (AUD, BRL, CAD, CHF, CZK, DKK, EUR, GBP, HKD, HUF, ILS,
JPY, MXN, MYR, NOK, NZD, PHP, PLN, SEK, SGD, THB, TWD, USD), otherwise in EUR.

**Response `201`:**

```json
{
  "success": true,
  "orderId": "ORDER-12345",
  "shortRef": "GP-7K2M9QXA",
  "paymentUrl": "https://payment.gembapay.com/checkout/832d8d6b-1f0e-4c39-9d43-5b0f1a7e2c11",
  "amountUsd": "13.68",
  "amountOriginal": 12.5,
  "currencyOriginal": "EUR",
  "exchangeRate": 0.914,
  "allowedMethods": ["stripe", "paypal"],
  "expiresAt": "2026-12-01T06:58:53.500Z",
  "metadata": null
}
```

| Field | Description |
|-------|-------------|
| `metadata` | The metadata as stored (every value a string), or `null` when none was sent. |
| `shortRef` | Since 27.12.2026: the short payment reference for people — `GP-` + 8 characters from `23456789ABCDEFGHJKMNPQRSTUVWXYZ` (no 0/O, 1/I/L), unique. The customer sees it on the hosted checkout receipt and in the payment-link e-mails ("Payment reference"); it is in your dashboard transactions (searchable, last CSV column), in `GET /api/merchant/payment/:orderId` and in the payment webhooks (`payment.shortRef`). Additive: **`orderId` stays the id** of the order; it is not a secret and not an access token. |
| `paymentUrl` | Send the customer here **as-is**. The last path segment is an unguessable access token (not your orderId). |
| `amountUsd` | The amount in USD, decimal string. For reporting; the customer pays `amountOriginal` in `currencyOriginal`. |
| `exchangeRate` | **Units of `currencyOriginal` per 1 USD** — `amountUsd = amountOriginal / exchangeRate` (EUR ≈ 0.91, JPY ≈ 150). `1` for USD. |
| `allowedMethods` | Methods the checkout offers: `stripe` (card, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact/EPS in EUR, BLIK in PLN) and/or `paypal` — those connected **and** enabled in Payment Settings. Treat any other value as informational. |
| `expiresAt` | When the request stops being payable: creation + `expiresInMinutes` (default 24 h). |

**Errors:** `400` `orderId and amount are required` · `Invalid amount - must be a positive number` ·
`AMOUNT_TOO_LARGE` — `amount exceeds the maximum allowed (1,000,000 EUR)`, or for another currency
`amount exceeds the maximum allowed (1,000,000 EUR or its equivalent in <currency>)`, e.g. `… in USD)` (since 26.12.2026 the ceiling is
an EUR equivalent; before it was 1,000,000 units of any currency) · `too_many_decimals` — more decimals than the currency allows, e.g. `EUR allows at most 2 decimal places`, `JPY has no decimal places — use a whole amount`, `HUF has no decimal places with PayPal — use a whole amount` (see [Amount decimals](#amount-decimals); since 26.12.2026 — before, only whole-unit currencies were checked and 10.999 EUR was charged as 11.00) · `currency_conversion_failed`
(no exchange rate for the currency right now, or a code that is not one of the 70 — a fixed text, no internal details; since 26.12.2026) · `currency_retired` (`BGN`, `HRK` — the euro replaced them: "BGN is no longer a currency: Bulgaria uses the euro since 1 January 2026. Use EUR.") · `NO_PAYMENT_METHOD` · `INVALID_EXPIRY` · `INVALID_METADATA`; `409 Order ID already exists`;
`401`/`403` see [Authentication](#authentication-and-modes); `500 { "error": "Failed to create payment request", "code": "internal_error" }`
(no details — see [Errors](#errors)).

### Expiry

Without `expiresInMinutes` a payment request can be paid for **24 hours**. Set a shorter time when you
hold something for the customer (tickets, seats, stock):

```bash
# Reserve for 30 minutes
curl -X POST https://api.gembapay.com/api/merchant/payment-request \
  -H "Authorization: Bearer $GEMBAPAY_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"orderId":"TICKET-1001","amount":25.00,"currency":"EUR","description":"2 tickets","expiresInMinutes":30}'
# → 201 { ..., "expiresAt": "<30 minutes from now>" }
```

- The checkout shows the remaining time in the last hour and a clear message once it is over.
- After `expiresAt` the request cannot be paid: the card and PayPal steps answer `410` with
  `"code": "PAYMENT_EXPIRED"`, a PayPal approval that comes too late is not captured (no money is taken),
  and a card page that is still open at Stripe is closed within about 30 seconds.
- A customer who presses *Pay* in the very last moment can still complete the payment. Treat a
  `payment.completed` that arrives after `expiresAt` as paid: deliver, or refund it.
- `expiresInMinutes` outside 5 … 1440, or not a whole number, answers `400` with `"code": "INVALID_EXPIRY"`.
- `payment.expired` is sent about 35–40 minutes after `expiresAt`; to release stock exactly on time use
  `expiresAt` from the response.

### Metadata

An optional `metadata` object on `POST /api/merchant/payment-request` attaches your own data to the order
— typically **who brought the sale** (a partner / affiliate code and its commission). Integrations that do
not send it work exactly as before.

```bash
curl -X POST https://api.gembapay.com/api/merchant/payment-request \
  -H "Authorization: Bearer $GEMBAPAY_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"orderId":"TICKET-1002","amount":50.00,"currency":"EUR","description":"2 tickets",
       "metadata":{"source":"gembaticket","partnerRef":"P-7K2M9Q","partnerFeePercent":"5.00",
                   "partnerFeeAmount":"2.50","eventId":"evt-123","ticketCount":2}}'
```

**Rules** (anything else → `400` with `code: "INVALID_METADATA"` and a message naming the problem; nothing is created):

- a JSON **object**, at most **20 keys**; keys `A–Z a–z 0–9 _`, 1–40 characters;
- values: string (≤ 500 characters, no control characters / line breaks), finite number or boolean — all
  **stored as strings** (`2` → `"2"`, `true` → `"true"`); no nested objects, arrays or `null`;
- the whole object ≤ **4 KB** (UTF-8 JSON);
- reserved (GembaPay's own Stripe keys): `orderId`, `merchantId`, `merchantEmail`, `feeRate`, `fixedFeeEur`,
  `feeInEur`, `feeInPaymentCurrency`, `paymentCurrency`, `paymentAmount`, `gembapayRefundId`;
- `{}` or `null` = no metadata.

**Where it goes**

| Place | What you see |
|-------|--------------|
| GembaPay | Stored with the payment request. Returned by [`GET /api/merchant/payment/:orderId`](#order-detail) and on every payment and dispute **webhook** as `payment.metadata` ([webhooks.md](webhooks.md#payment-metadata)). Shown in the dashboard on the transaction and as a column of the transactions CSV. **Never** returned by the public checkout endpoints. |
| Stripe (card, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact, EPS, BLIK) | In the **metadata** of the Checkout Session and the PaymentIntent in your Stripe account. GembaPay's own keys (`orderId`, …) are kept next to yours. |
| PayPal | In the order's **`custom_id`** (max. 127 characters): `<orderId>\|partnerRef=<value>` when you send `partnerRef`, otherwise `<orderId>\|key=value;key=value` with as many whole pairs as fit. Only values made of `A–Z a–z 0–9 . _ : -` are carried; when nothing fits, `custom_id` is just the `orderId` (as before). |

**Partner commission.** Two keys have a meaning in GembaPay's [partner statements](partner-statements.md):
`partnerRef` (the partner's code) and `partnerFeeAmount` (the partner's commission for this order, a decimal
string in the order currency, e.g. `"2.50"`). `partnerFeePercent`, `eventId`, `ticketCount` and `source` are
shown on the statement lines. Everything else is free for your own use.

GembaTicket, for example, sends `source=gembaticket`, `partnerRef`, `partnerFeePercent`, `partnerFeeAmount`
(the commission of the whole order), `eventId` and `ticketCount`.

---

## Checkout, redirect and what happens after payment

1. Your server creates the payment request and gets `paymentUrl`.
2. Send the customer to `paymentUrl` — a full-page redirect (`302` from your server, or
   `window.location.href = paymentUrl`) or a new tab (`window.open(paymentUrl, '_blank')`).
3. The customer picks card or PayPal and pays on Stripe Checkout / PayPal.
4. The customer lands on GembaPay's own result page
   (`https://payment.gembapay.com/success/<token>`), which shows them the result (it is not proof of payment —
   step 5 is) and tells them they can
   close the window.
5. Your server learns the result from the [`payment.completed` webhook](webhooks.md#paymentcompleted)
   and/or by asking [`GET /api/merchant/payment-status/:orderId`](#order-status).

**There is no automatic return to your site.** The API has no return/success/cancel URL, so the
customer is not redirected back to your shop after paying. Plan the flow accordingly — for example
open the checkout in a new tab and keep your own order page open, polling your backend (which polls
`payment-status` or waits for the webhook) until the order is paid. Cancelling on Stripe returns the
customer to the GembaPay checkout, not to you.

**No iframe.** `payment.gembapay.com` is served with `X-Frame-Options: SAMEORIGIN`, so browsers refuse
to show the checkout inside an iframe on your site (Stripe Checkout and PayPal would not run there
either). Use a redirect or a new tab.

**An order is paid only once.** Since 26.12.2026 the checkout keeps at most one open card (Stripe) session and one
PayPal order per order; before a PayPal payment is taken, the order's card page is closed — and when the card page has
already been paid, PayPal is not charged at all (the approval simply expires). No card page opens while a PayPal payment
of the order is being completed or after the order is paid. Answers the hosted checkout handles itself (you never
need to call these endpoints):

| Answer | Meaning |
|--------|---------|
| `400 already_paid` (with `alreadyPaid: true`) | The order is paid — the page shows it as paid. |
| `409 paypal_in_progress` | Card refused for a moment: a PayPal payment of the order is being completed. |
| `409 card_in_progress` | PayPal not captured yet: the order's card page is still open and could not be closed — the approval is kept and can be completed a moment later. |
| `503 stripe_unavailable`, `503 checkout_busy` | Another step of the same order is still running, or Stripe did not answer — try again in a moment. |
| `400 order_mismatch` | The PayPal order is not the open PayPal order of this payment request. |

`409` and `503` answers carry `retryable: true`.

**A second payment that still gets through** (a provider-side edge case) is refunded to the customer in full
automatically, by card or PayPal. Since 26.12.2026 **GembaPay's platform fee is not returned** on such an automatic
refund (Terms 6.5 — the same as for any refund); it was returned before. It is not recorded as a payment of the order;
the order keeps its first payment. A card or PayPal payment whose amount or currency does not match the order is refunded
the same way.

**Language and theme.** The checkout follows the customer's browser language (English, Bulgarian,
Spanish) and light/dark setting. To fix them, add `lang=en|bg|es` and/or `theme=light|dark` to the
query string of `paymentUrl`.

---

## Order status

### Order detail

`GET /api/merchant/payment/:orderId` — API key; only your own orders (`404 Order not found` otherwise).

```json
{
  "success": true,
  "order": {
    "orderId": "ORDER-12345",
    "shortRef": "GP-7K2M9QXA",
    "status": "completed",
    "amountUsd": "13.68",
    "amountOriginal": "12.5",
    "currency": "USD",
    "currencyOriginal": "EUR",
    "description": "Order #12345",
    "customerEmail": null,
    "metadata": null,
    "paymentMode": "quote",
    "merchantAddress": null,
    "isTestMode": false,
    "createdAt": "2026-11-30T06:58:53.500Z",
    "completedAt": "2026-11-30T07:03:10.000Z",
    "expiresAt": "2026-12-01T06:58:53.500Z",
    "payment": {
      "txHash": "pi_3USuCoDUd5fD8ypl3EG1nRti",
      "blockNumber": "0",
      "status": "completed",
      "paymentMethod": "google_pay",
      "network": "stripe",
      "provider": "stripe",
      "confirmedAt": "2026-11-30T07:03:10.000Z"
    }
  }
}
```

- `currency` is always `USD` (the accounting currency); what you asked for is `amountOriginal` +
  `currencyOriginal`.
- `shortRef` (since 27.12.2026): the short payment reference the customer sees, e.g. `GP-7K2M9QXA` — see
  [Create a payment request](#create-a-payment-request). `orderId` stays the id.
- `payment` is `null` until the order is paid. `payment.txHash` is the provider's payment id
  (Stripe PaymentIntent `pi_…`, or the PayPal capture id); `blockNumber` is a legacy field and always reads `"0"`.
- `payment.paymentMethod`: `card`, `apple_pay`, `google_pay`, `link`, `revolut_pay`, `bancontact`, `eps`, `blik`, `card_present` (Tap to Pay with a
  contactless card), or `null` (PayPal, or a payment recorded before 2026-10-21).
- `payment.provider` — how the payment itself was made: `stripe` (card, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact, EPS, BLIK, Tap to Pay)
  or `paypal`. `payment.network` — `stripe` or `paypal`. Both since 2026-12-17; `null` for older payments that did not
  record them. Decide card vs. PayPal from `payment.provider`, never from the order-level `network`.
- `metadata`: the [metadata](#metadata) you sent with the request (string values). For a payment-link
  checkout (no metadata of yours) it holds the link's checkout data (`customerName`, `phone`, `note`).
- `customerEmail` is filled only for payment-link checkouts (the API does not take it).
- `network`, `paymentMode` and `merchantAddress` are legacy fields. For card and PayPal orders they hold
  fixed placeholder values and do **not** name the provider — use `payment.provider` / the webhook's
  `paymentProvider` instead. Ignore them.

### Status only

`GET /api/merchant/payment-status/:orderId` — API key, same scoping.

```json
{ "success": true, "orderId": "ORDER-12345", "status": "completed", "amountUsd": "13.68",
  "completedAt": "2026-11-30T07:03:10.000Z", "isTestMode": false }
```

**Status values** of a payment request: `pending` (not paid yet), `completed` (paid), `expired`
(not paid before `expiresAt`), `refunded` (fully refunded; a partial refund keeps `completed`). Treat any
other value as "not paid".

Both endpoints read only orders of the **key's own mode** (since 2026-12-15): a test key reads test orders, a live
key live orders; an order of the other mode answers `404 Order not found`. (An `orderId` is still unique across
both modes, so a test order and a live order can never share one.)

### Public status by access token

`GET /api/customer/payment/:token/status` — no auth; `:token` is the last path segment of
`paymentUrl` (an `orderId` answers `404`). Meant for a browser page that waits for the result without
exposing your API key.

```json
{
  "status": "completed",
  "payment": {
    "orderId": "ORDER-12345", "status": "completed", "paymentMode": "quote",
    "amountUsd": "13.68", "isTestMode": false, "completedAt": "2026-11-30T07:03:10.000Z",
    "expiresAt": "2026-12-01T06:58:53.500Z", "selectedMethod": "stripe"
  }
}
```

`selectedMethod` is `stripe` or `paypal` once the customer has paid (`null` before). Both status
endpoints may also return the legacy `network` field and other legacy fields — ignore them. The checkout page
itself reads `GET /api/customer/payment/:token` (public, non-sensitive fields only — no customer email);
integrations do not need it.

---

## Refunds (API v1)

Base path `https://api.gembapay.com/api/v1`, API key. Rules for every `/api/v1` call:

- **Mode comes from the key.** A test key sees and changes only test objects, a live key only live
  ones; an object of the other mode answers `404`.
- **`Idempotency-Key` header is required on every `POST`** (8–255 characters: letters, digits,
  `_ - : .`; a new UUID per operation). A repeat with the same key and body returns the **first
  response** with header `Idempotent-Replayed: true`; the same key with another body answers
  `422 idempotency_key_reused`; while the first request is still running, `409 idempotency_in_progress`.
  A `5xx` is not stored, so it can be retried with the same key. Keys are kept 24 h.
- **60 requests per minute per API key** (`429 { "code": "rate_limited" }`), on top of the general per-key limit (see [Rate limits](#rate-limits)).
- **Errors** are `{ "error": "<message>", "code": "<machine code>" }`.

### Create a refund

`POST /api/v1/refunds` — permission `refunds:write`, header `Idempotency-Key`.

```bash
curl -X POST https://api.gembapay.com/api/v1/refunds \
  -H "Authorization: Bearer $GEMBAPAY_API_KEY" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" \
  -d '{"orderId":"ORDER-12345","amount":"5.00","currency":"EUR","reason":"One item returned"}'
```

| Field | Required | Meaning |
|-------|----------|---------|
| `orderId` | yes | Your order id of a **completed** card (Stripe) or PayPal payment. |
| `amount` | no | In the currency the customer was **charged** in (the payment currency), string or number, with at most the currency's decimals — 2, none for whole-unit currencies, none for a PayPal payment in HUF/TWD ([Amount decimals](#amount-decimals)); more → `400 too_many_decimals`. **Omit to refund everything still refundable.** |
| `currency` | no | Since 26.12.2026: the ISO 4217 code `amount` is in. It must be the payment's charge currency, otherwise `400 currency_mismatch` (the answer carries `chargeCurrency`) and nothing is refunded. Omitted = the charge currency, as before. Recommended whenever you send `amount`. |
| `reason` | no | String, up to 500 characters. |

**Charge currency vs. order currency.** The charge currency is `payment.currency` in `payment.completed` (and every
refund carries its `currency`). It equals your order currency (`currencyOriginal`), except for a PayPal payment in a
currency PayPal does not take (RON, TRY, …), which is charged — and therefore refunded — in **EUR**. Refunding "50" of
a 500 RON order paid as 100.50 EUR would return 50 **EUR**; send `currency` and such a mistake is refused instead.
A partial `amount` **without** `currency` for a payment made by the GembaPay WooCommerce plugin (metadata
`source: "woocommerce"` or an order id `WC-<n>-<time>…`) whose charge currency differs from the order currency is
refused with `400 currency_required` — plugin versions up to 1.6.6 sent the order-currency amount there. Refunding
everything (no `amount`) always works.

Partial refunds are allowed until the payment is fully refunded; the remainder is computed under a
row lock, so parallel requests cannot refund more than was paid.

**Response `201`:**

```json
{
  "success": true,
  "refund": {
    "id": "8b4313fb-32d2-4e06-b957-f5007c91f709",
    "orderId": "ORDER-12345",
    "amount": 5,
    "currency": "EUR",
    "status": "succeeded",
    "reason": "One item returned",
    "source": "api",
    "provider": "stripe",
    "providerRefundId": "re_3UStkODUd5fD8ypl1zZx4kEM",
    "failureCode": null,
    "failureReason": null,
    "providerFailureCode": null,
    "testMode": false,
    "createdAt": "2026-10-21T07:15:52.104Z"
  }
}
```

`status` is `succeeded`, or `pending` when the provider has not confirmed it yet (no answer in time, or a method that
settles later — `failureReason` then says what it waits for, `failureCode` is `null`). A refund that fails at once is an
**error** (below), not a `201`. A `payment.refunded` webhook follows when the refund has succeeded; a `pending` refund
that later fails sends `payment.refund_failed` (switch those events on).

**Refund object fields:** `id`, `orderId`, `amount`, `currency` (the charge currency), `status`
(`succeeded` | `pending` | `failed`), `reason`, `source` (`api` | `dashboard` | `provider` | `system` — refunded automatically by GembaPay, see [Limits and extra payments](#limits-and-extra-payments)), `provider`,
`providerRefundId`, `failureCode` (why it is not done: `provider_auth_error`, `provider_not_configured`,
`provider_unavailable`, `provider_declined`, `provider_reported_failure`, `not_confirmed_in_time`,
`refund_unavailable`, `provider_error`; `null` while succeeded or pending), `failureReason` (a fixed English text —
never the provider's raw message), `providerFailureCode` (the provider's own reason code when it is a plain
identifier, e.g. Stripe `expired_or_canceled_card`, PayPal `REFUND_AMOUNT_EXCEEDED`), `testMode`, `createdAt`.

| Status / `code` | When |
|-----------------|------|
| `400 order_id_required`, `invalid_amount`, `invalid_reason`, `invalid_currency` | Bad input. |
| `400 too_many_decimals` | `amount` has more decimals than the currency allows (since 26.12.2026; before, `invalid_amount`). |
| `400 currency_mismatch` | `currency` is not the payment's charge currency; `chargeCurrency` says which it is. Nothing was refunded. |
| `400 currency_required` | A partial `amount` without `currency` for a WooCommerce-plugin payment charged in another currency than the order (see above). Update the plugin to 1.6.7+, send `currency`, or refund everything. |
| `400 amount_too_large` | More than the refundable remainder (the message says how much is left). |
| `400 unsupported_provider` | Not a card or PayPal payment. |
| `400 idempotency_key_required` | Missing or malformed `Idempotency-Key`. |
| `403 missing_scope` | The key lacks `refunds:write`. |
| `404 payment_not_found` | No paid order with this id **in this key's mode** (also before the order is paid). |
| `409 already_refunded`, `not_refundable` | Fully refunded already, or the payment is not completed. |
| `422 idempotency_key_reused` | The `Idempotency-Key` was used with a different body. |
| `400 provider_declined` | Stripe / PayPal refused the refund; `providerCode` carries their reason code when it is a plain identifier (e.g. `charge_already_refunded`, `REFUND_AMOUNT_EXCEEDED`). Nothing was refunded. |
| `400 refund_unavailable` | A subscription charge that can only be refunded in your Stripe dashboard. |
| `502 provider_auth_error`, `provider_not_configured`, `provider_unavailable`, `provider_error` | The provider did not accept the platform credentials, is not available in this mode, could not be reached, or failed. Nothing was refunded; retry later (a `5xx` is not stored, so the same `Idempotency-Key` may be reused). The provider's own HTTP status and text are never passed on. |

### List and get refunds

- `GET /api/v1/refunds?orderId=ORDER-12345&limit=50` → `{ "success": true, "refunds": [ … ] }` —
  newest first, `limit` 1–100 (default 50), this key's mode only, `orderId` optional.
- `GET /api/v1/refunds/:id` → `{ "success": true, "refund": { … } }`, or `404 refund_not_found`.

---

## Payment links

A payment link is a hosted page with a fixed or payer-chosen amount, single-use or multi-use, paid at
`https://payment.gembapay.com/link/<token>`. Create them in the dashboard (Payment Links) or with an
API key through `/api/v1/payment-links` (same rules as [Refunds](#refunds-api-v1): mode from the key,
`Idempotency-Key` on `POST`, 60/min per key).

### Create a link

`POST /api/v1/payment-links` — permission `payment_links:write`, header `Idempotency-Key`.

```json
{
  "amount": 49.90,
  "currency": "EUR",
  "description": "Workshop ticket",
  "methods": ["stripe", "paypal"],
  "multiUse": true,
  "maxUses": 100,
  "expiresAt": "2026-12-31T23:59:59Z",
  "customerFields": {
    "name":  { "enabled": true,  "required": true },
    "email": { "enabled": true,  "required": true },
    "phone": { "enabled": false, "required": false },
    "note":  { "enabled": true,  "required": false }
  },
  "merchantNotify": true
}
```

| Field | Meaning |
|-------|---------|
| `amount` | Fixed amount; omit / `null` / `""` to let the payer choose ("pay what you want"). At most 1,000,000 EUR or its equivalent in `currency` — above it the link is refused with `400` (`amount exceeds the maximum allowed (…)`). At most the currency's decimals ([Amount decimals](#amount-decimals); HUF/TWD whole when `paypal` is among the link's methods) — more → `400 too_many_decimals`. An open amount typed by the payer follows the same rule at checkout (since 26.12.2026; before, it was rounded: 10.999 → 11.00). |
| `currency` | ISO code, one of the 70 ([list](#currencies-and-conversion)); default your account's default currency, else EUR. `BGN`/`HRK` → `400 currency_retired`; another code → `400 Unsupported currency: HRK` (since 26.12.2026; before, the link was created and refused at payment). |
| `methods` | Subset of the methods enabled on your account (`stripe`, `paypal`); default all enabled. None left → `400`. |
| `multiUse`, `maxUses`, `maxTotalAmount` | Single-use (default) or reusable; the limits apply to multi-use links only. `maxTotalAmount` counts the **new** payment too: a link with a limit of 100 that has collected 90 takes at most 10 more (see [Limits and extra payments](#limits-and-extra-payments)). |
| `expiresAt` | Optional ISO date in the future. |
| `customerFields` | What the hosted page asks for — each of `name`, `email`, `phone`, `note` as `{ enabled, required }`. Omitted: name + email required, note optional, phone off. |
| `merchantNotify` | Email you on every payment. |

The mode is the key's (a `mode`/`isTestMode` in the body is ignored). A live key needs approved KYC
(`403` otherwise). In Limited mode a live link with a fixed amount that would exceed the monthly
(€3,000) or daily (€100) limit, or any live link once a limit is reached, is refused with `403` and
`"code": "monthly_limit_reached"` / `"daily_limit_reached"`; an open-amount link is checked again when the
payer pays — the hosted page then shows the link as unavailable (`403 link_unavailable:limit`). Test links
are not affected.

**Response `201`:**

```json
{
  "success": true,
  "paymentLink": {
    "id": "5f0c…", "token": "9d1e4f…(40 hex)", "amount": 49.9, "openAmount": false, "currency": "EUR",
    "description": "Workshop ticket", "methods": ["stripe", "paypal"], "customerFields": { "…": "…" },
    "multiUse": true, "maxUses": 100, "maxTotalAmount": null, "expiresAt": "2026-12-31T23:59:59.000Z",
    "merchantNotify": true, "isTestMode": false, "mode": "live", "status": "active", "rawStatus": "active",
    "usedCount": 0, "totalCollected": 0, "createdAt": "2026-11-30T08:00:00.000Z"
  }
}
```

The link URL is `https://payment.gembapay.com/link/<token>` (it is not returned as a field).
`status` is `active`, `exhausted` (used, expired, limit reached) or `disabled`; `rawStatus` is what
you set (`active` / `disabled`).

### List, get, enable/disable, delete

| Call | Permission | Result |
|------|------------|--------|
| `GET /api/v1/payment-links` | — | `{ "success": true, "paymentLinks": [ … ] }` (this key's mode) |
| `GET /api/v1/payment-links/:id` | — | `{ "success": true, "paymentLink": { …, "uses": [ … ] } }` — `uses` are the completed payments (`orderId`, `amount`, `currency`, `customerName`, `customerEmail`, `phone`, `note`, `paidAt`, `overpayment`) |
| `PATCH /api/v1/payment-links/:id` `{ "status": "active" \| "disabled" }` | `payment_links:write` | The updated link (as in GET). |
| `DELETE /api/v1/payment-links/:id` | `payment_links:write` | `{ "success": true, "ok": true }` — payment history is kept. |

A link checkout creates an ordinary payment request with an `orderId` `LNK-<24 hex>`; its
`payment.completed` webhook and status endpoints work as for any other order. For a **single-use** link that
request can be paid for about **35 minutes** — as long as the link is reserved for this payer (longer only
while a card session the payer opened is still open). The same holds for a multi-use link **with a limit**
(`maxUses` / `maxTotalAmount`, since 26.12.2026: the open request is that payer's reservation of the limit); a
multi-use link without a limit gives 24 hours. None outlives the link's own `expiresAt`.

### Limits and extra payments

Since 26.12.2026:

- **Open amount.** The amount the payer enters must be at most 1,000,000 EUR or its equivalent (else `400`
  with the ceiling text) and must fit in what a multi-use link can still take: limit 100 with 90 collected →
  at most 10, else `400 link_amount_over_limit` (the hosted page says so in the payer's language).
- **Fixed amount.** A multi-use link whose **next** payment would take the total past `maxTotalAmount` is
  shown as unavailable with `unavailableReason: "max_total"` — before the payer starts, not after.
- **Open checkouts hold their share.** On a multi-use link with a limit, every checkout that is still open counts
  next to the payments already made, until it is paid or ends (about 35 minutes, longer while its card session is
  open). Two payers can no longer both start within what the link can still take and go past it together: the one who
  does not fit gets `409 link_unavailable:locked` and the page shows `unavailableReason: "locked"` with `lockedUntil`
  (when the first open checkout ends).
- **Extra payments are refunded automatically.** A payment the link cannot absorb — a second payment on a
  single-use link that was already paid, or a payment past a multi-use link's limit — is not counted as a
  sale and, when it was made by **card or PayPal**, is refunded to the payer in full at once (the order
  becomes `refunded`; GembaPay's fee is not returned, as with any refund). You receive the usual [`payment.refunded`](webhooks.md#paymentrefunded) webhook when
  the refund has succeeded (with `refund.source: "system"`) and an e-mail saying the payment was refunded
  automatically. If the provider refuses the refund, the payment stays in `uses` with `overpayment: true`
  and the e-mail asks you to refund it from the dashboard (Refunds).

### Public endpoints (used by the hosted page)

You normally do not call these; they are listed for completeness.

- `GET /api/payment-links/public/:token` → `{ token, merchantName, amount, openAmount, currency,
  description, methods, customerFields, expiresAt, isTestMode, mode, available, unavailableReason,
  lockedUntil }`. `unavailableReason`: `disabled`, `expired`, `used`, `max_uses`, `max_total` (the total
  is reached, or a fixed-amount link's next payment would go past it), `locked` (a single-use link reserved
  for about 35 minutes by a payer who is checking out, or — since 26.12.2026 — a multi-use link whose limit is
  held by open checkouts; `lockedUntil` says until when), `no_methods`.
- `POST /api/payment-links/public/:token/checkout` with the enabled customer fields (and `amount` for
  an open-amount link) → `201 { "orderId": "LNK-…", "checkoutPath": "/checkout/<access token>",
  "allowedMethods": [ … ] }`; the page then opens `https://payment.gembapay.com{checkoutPath}`.
  `409 link_unavailable:<reason>` when the link cannot be paid; `400 link_amount_over_limit` or the ceiling
  text for an open amount that does not fit (see [Limits and extra payments](#limits-and-extra-payments)).

---

## Subscriptions

Plans with a price and a billing interval; customers subscribe on a hosted page
(`https://payment.gembapay.com/sub/<plan token>`). Cards are billed by Stripe Billing; PayPal is
billed by GembaPay's own engine on the customer's saved PayPal. Each cycle sends
`subscription.*` webhooks (flat payload, no `orderId` — see [Webhooks](webhooks.md#subscription-events)).

### What works with an API key

| Endpoint | API key | Dashboard JWT |
|----------|:-------:|:-------------:|
| `POST /api/subscriptions` — create a plan | ✓ with `subscriptions:write` | ✓ |
| `GET /api/subscriptions` — list plans | ✓ (own mode) | ✓ |
| `POST /api/subscriptions/plan/:token/subscribe` — start a subscription | ✓ with `subscriptions:write` | ✓ |
| `POST /api/subscriptions/plan/:token/reprice` — change a plan's price | ✓ with `subscriptions:write` | ✓ |
| `POST /api/subscriptions/subscribers/:id/cancel` — cancel at period end | ✓ with `subscriptions:write` | ✓ |
| `POST /api/subscriptions/subscribers/:id/change-plan` (+ `/cancel`) | ✓ with `subscriptions:change_plan` | ✓ |
| `GET /api/subscriptions/:id` — one plan | ✗ (401) | ✓ |
| `PATCH /api/subscriptions/:id` — archive / re-activate a plan | ✗ (401) | ✓ |
| `GET /api/subscriptions/subscribers` — list subscribers | ✗ (401) | ✓ |
| `GET /api/subscriptions/metrics` — MRR, churn | ✗ (401) | ✓ |

With an API key the **key decides the mode**: a test key creates, lists, subscribes, re-prices and
cancels only test plans/subscriptions; one of the other mode answers `404`. The subscription
endpoints have no `Idempotency-Key` requirement except `change-plan`. A key without the required
permission answers `403 { "code": "missing_scope" }` (API Keys → Permissions in the dashboard).

**Dashboard session only:** since 26.12.2026 creating a plan, `PATCH /api/subscriptions/:id`, re-pricing
and `change-plan` from a dashboard login need a fresh "Confirm it's you" grant (otherwise
`403 { "code": "reauth_required" }`; the dashboard asks for it). Calls with an API key are not affected.

### Create a plan

`POST /api/subscriptions` — API key with `subscriptions:write` (or the dashboard).

```json
{
  "name": "Pro",
  "amount": 19.99,
  "currency": "EUR",
  "interval": "month",
  "intervalCount": 1,
  "description": "Pro plan — monthly",
  "allowedMethods": ["stripe", "paypal"],
  "trialDays": 14,
  "externalRef": "pro-monthly"
}
```

| Field | Required | Description |
|-------|----------|-------------|
| `name` | yes | Shown to customers. |
| `amount` | yes | Price per cycle, > 0, with at most the currency's decimals ([Amount decimals](#amount-decimals); HUF/TWD whole when `paypal` is in `allowedMethods`) — more → `400 too_many_decimals`. There is a ceiling per billing cycle (platform default 25,000 EUR or its equivalent): above it → `400 plan_amount_too_large`. |
| `currency` | no | One of the 70 ([list](#currencies-and-conversion)); default your account's default currency, else EUR. `BGN`/`HRK` → `400 currency_retired`; another code → `400 Unsupported currency: HRK` (since 26.12.2026). |
| `interval` | no | `day`, `week`, `month` (default) or `year`. |
| `intervalCount` | no | Intervals per cycle, default 1. |
| `description` | no | Shown on the subscribe page. |
| `allowedMethods` | no | Any of `stripe`, `paypal`; default `["stripe"]`. PayPal is offered only when your PayPal connection allows saving payment methods. |
| `trialDays` | no | Free trial in days, granted once per email per plan: an email that already subscribed to this plan (card or PayPal) gets no second trial — its first period is charged at once. |
| `externalRef` | no | Your own plan id. Creating again with the same `externalRef` returns the existing plan (idempotent sync); used by a plan of the other mode → `409`. |
| `isTestMode` | no | Dashboard only; with an API key the key decides. |

**Response `201`** — the plan object itself (no `success` wrapper):

```json
{
  "id": "0b6c2f1e-…",
  "token": "a7f3…(40 hex)",
  "name": "Pro",
  "amount": "19.99",
  "currency": "EUR",
  "interval": "month",
  "intervalCount": 1,
  "description": "Pro plan — monthly",
  "allowedMethods": ["stripe", "paypal"],
  "trialDays": 14,
  "status": "active",
  "isTestMode": false,
  "createdAt": "2026-11-30T08:00:00.000Z",
  "stripeReady": false,
  "subscribeUrl": "https://payment.gembapay.com/sub/a7f3…",
  "embedSnippet": "<a href=\"https://payment.gembapay.com/sub/a7f3…\" …>Subscribe · Pro</a>"
}
```

When `externalRef` matches an existing plan, the answer is `201` with the **stored plan record**
(database field names, without `subscribeUrl` / `embedSnippet`); build the URL from its `token`.

### List plans

`GET /api/subscriptions` → a **JSON array** of plan objects (as above, plus `subscriberCount`),
newest first.

### Start a subscription from your server

`POST /api/subscriptions/plan/:token/subscribe` — API key with `subscriptions:write` (or the dashboard); for your own plans only (`404` otherwise).

```json
{ "email": "jane@example.com", "method": "stripe", "firstChargeDiscount": { "percent": 20 } }
```

| Field | Required | Description |
|-------|----------|-------------|
| `email` | recommended | Customer email (billing, trial check, cancellation flow). |
| `method` | no | `stripe` (default) or `paypal`. |
| `firstChargeDiscount` | no | `{ "percent": n }` off the **first** charge — Stripe only; with `paypal` → `400`. |

**Response `201`:** `{ "url": "https://checkout.stripe.com/c/pay/cs_…", "sessionId": "cs_…", "provider": "stripe" }`
(PayPal: `{ "url": "<PayPal approval URL>", "subscriptionId": "…", "provider": "paypal" }`). Send the
customer to `url`; the subscription becomes active after they authorise it
(`subscription.activated` webhook).

### Re-price a plan

`POST /api/subscriptions/plan/:token/reprice` `{ "amount": 34.99 }` — API key with `subscriptions:write` (or the dashboard) → creates a new Stripe price (the amount follows [Amount decimals](#amount-decimals), else `400 too_many_decimals`);
every **new** subscriber pays the new price. Existing subscribers (Stripe, and PayPal billed by GembaPay):

- **Lower than what they pay → applied** from their next renewal, **without proration** (`migrated`).
- **Higher than what they pay → never charged without the customer's consent** (since 26.12.2026). Each
  of them keeps paying their current price and is e-mailed an offer with a consent link (the hosted page
  `https://payment.gembapay.com/sub-offer/<token>`, valid 30 days by default — see
  [Price increases need the customer's consent](#price-increases-need-the-customers-consent)). Accepted →
  the new price applies from their next renewal, without proration. Ignored or declined → nothing changes.
  A subscriber whose subscription already ends at the period end keeps their price and is not asked.

```json
{ "token": "a7f3…", "amount": 34.99, "stripePriceId": "price_…", "migrated": 0, "failed": 0, "total": 12,
  "priceIncrease": true, "consentRequested": 11, "consentUnreachable": 1, "unchanged": 0 }
```

| Field | Meaning |
|-------|---------|
| `migrated` | Subscribers moved to the lower price. |
| `priceIncrease` | `true` when the new price is higher than the plan's old one. |
| `consentRequested` | Subscribers e-mailed a consent link. |
| `consentUnreachable` | Subscribers who could not be asked (no known e-mail, or the e-mail could not be sent) — they keep their price. |
| `unchanged` | Subscribers whose price stays (already at that price, or ending at the period end). |
| `failed` | Subscribers that could not be updated. |

A plan that has no Stripe price yet (nobody subscribed by card) answers `400`; above the per-cycle ceiling
→ `400 plan_amount_too_large`.

### Cancel a subscriber

`POST /api/subscriptions/subscribers/:id/cancel` — API key with `subscriptions:write` (or the dashboard) → `{ "id": "<subscription id>", "cancelAtPeriodEnd": true }`.
The subscription stays active until the end of the paid period, then `subscription.canceled` is sent.
No refund is made for the current period. Subscription ids come from the `subscription.*` webhooks
(`subscriptionId`).

### Change a subscriber's plan (up/downgrade)

`POST /api/subscriptions/subscribers/:id/change-plan` — API key with `subscriptions:change_plan` (or the
dashboard). **`Idempotency-Key` required** (header, or `idempotencyKey` in the body).

```bash
curl -X POST https://api.gembapay.com/api/subscriptions/subscribers/$SUB_ID/change-plan \
  -H "Authorization: Bearer $GEMBAPAY_API_KEY" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" \
  -d '{"planToken":"'$PLAN_TOKEN'"}'
```

The new plan must be yours, active, in the same mode, currency and interval, and at a different price.

- **Dearer plan → only with the customer's consent** (since 26.12.2026). Nothing changes and nothing is
  charged now: the customer is e-mailed a consent link (`https://payment.gembapay.com/sub-offer/<token>`,
  valid 30 days by default) and the subscription keeps its plan and price. When they accept, the plan
  moves at once and only if the prorated difference for the rest of the period is paid (Stripe: a
  prorated invoice; PayPal: one charge on the saved PayPal) — then `subscription.plan_changed` is sent.
  Ignored or declined → the subscription continues unchanged. A new offer replaces an open one.
- **Cheaper plan → at the next renewal**, as a scheduled change that can be called off (an open price
  offer for the subscription becomes void).
- During a trial nothing is charged.

**Response (applied now):**

```json
{
  "id": "sub-uuid", "applied": true, "scheduled": false, "effectiveAt": "2026-10-29T18:48:29.890Z",
  "plan": { "…": "the plan they are on now" }, "pendingPlan": null,
  "prorated": 15, "proratedRef": "in_1UV…",
  "fromPlanToken": "9c81…", "toPlanToken": "a7f3…", "fromAmount": 10, "toAmount": 25,
  "currency": "EUR", "interval": "month", "intervalCount": 1
}
```

**Response (scheduled):** the same fields with `"applied": false, "scheduled": true`, `effectiveAt` =
the renewal date, `plan` = the current plan, `pendingPlan` = the new one, `prorated: null`.

**Response (dearer plan — waiting for the customer):**

```json
{
  "id": "sub-uuid", "applied": false, "scheduled": false, "consentRequired": true,
  "offerExpiresAt": "2027-01-25T10:00:00.000Z", "effectiveAt": null,
  "plan": { "…": "the plan they are on now" }, "pendingPlan": { "…": "the offered plan" }, "prorated": null,
  "fromPlanToken": "9c81…", "toPlanToken": "a7f3…", "fromAmount": 10, "toAmount": 25,
  "currency": "EUR", "interval": "month", "intervalCount": 1
}
```

The response with `"applied": true` above is what the customer's acceptance produces; your system learns
about it from the `subscription.plan_changed` webhook.

| Status | When |
|--------|------|
| `400` | Other currency or interval, archived plan, the same plan, the same price, missing `Idempotency-Key`. |
| `403 missing_scope` | The key lacks `subscriptions:change_plan`. |
| `403 reauth_required` | Dashboard session without a fresh "Confirm it's you" grant (API keys are not affected). |
| `404` | Unknown subscription, or a plan not yours / of the other mode. |
| `409` | Past due, ending at period end, not active, or an older PayPal subscription billed by PayPal itself. |
| `409 customer_unreachable` | A dearer plan, but the customer's e-mail address is not known, so they cannot be asked — nothing changed (the customer can subscribe to the new plan themselves). |
| `409 merchant_unavailable` | A dearer plan for a live subscription while the account cannot take live payments. |
| `422` | Same `Idempotency-Key` with a different body. |
| `502 consent_email_failed` | The consent e-mail could not be sent — nothing changed; try again later. |

`POST /api/subscriptions/subscribers/:id/change-plan/cancel` calls off a scheduled change
(same auth, permission and `Idempotency-Key`) → `{ "id", "scheduled": false, "plan", "pendingPlan": null }`;
`404` when nothing is scheduled.

### Dashboard-only subscription endpoints

These need the dashboard login; an API key answers `401`.

- `GET /api/subscriptions/:id` → one plan object.
- `PATCH /api/subscriptions/:id` `{ "status": "active" | "archived" }` → `{ "id", "status" }`. Other
  values (e.g. `paused`) answer `400 status must be active|archived`.
- `GET /api/subscriptions/subscribers?planId=…` → array of `{ id, planId, planName, planToken, amount,
  currency, interval, intervalCount, customerEmail, provider, status, currentPeriodEnd,
  cancelAtPeriodEnd, createdAt, canceledAt, isTestMode, billingMode, pendingPlanId, pendingPlanName,
  pendingPlanAmount, pendingPlanToken, pendingPlanAt, planChangedAt, pausedByLimit, pausedByLimitUntil, priceOffer }`.
  `amount` is what this subscriber pays (it can differ from the plan's price while a price increase waits
  for their consent). `priceOffer` is the open offer (`{ kind, fromAmount, toAmount, currency, toPlanName,
  createdAt, expiresAt }`) or `null`. `pausedByLimit` is `true` while renewals are stopped — by the Limited
  mode's monthly/daily limit (`pausedByLimitUntil` = the reset at which GembaPay resumes them) or because the
  account may not take live payments (`pausedByLimitUntil: null`; they resume on approval).
- `GET /api/subscriptions/metrics` → `{ activeCount, totalCount, canceledCount, mrr, mrrByCurrency,
  churnRate, test: { activeCount, totalCount } }` — live subscriptions only; `churnRate` is a
  percentage (`3.1` = 3.1 %).

### Public endpoints (used by the hosted pages)

- `GET /api/subscriptions/public/plan/:token` → `{ token, name, amount, currency, interval,
  intervalCount, description, trialDays, merchantName, methods, isTestMode }` (`404` for an archived plan).
- `POST /api/subscriptions/public/plan/:token/subscribe` `{ email, method? }` → `201 { url, sessionId, provider }`
  (PayPal: `{ url, subscriptionId, provider }`).
- `GET /api/subscriptions/public/plan/:token/checkout-status?session_id=…` (Stripe Checkout session),
  `?ref=…` (PayPal billed by GembaPay) or `?subscription_id=…` (PayPal subscription id) →
  `{ "status": "complete" | "pending" | "not_completed" | "unknown", "provider": "stripe" | "paypal" }` —
  what the hosted success page asks before it says the subscription has started (since 26.12.2026).
  `unknown` (without `provider`) when the reference is missing, malformed, belongs to another plan or the
  provider cannot be reached — never treat it as complete. Nothing else about the subscription is disclosed;
  `404` for an unknown plan. Your server learns about new subscribers from the
  [subscription webhooks](webhooks.md), not from this endpoint.
- Customer self-service cancellation, page `https://payment.gembapay.com/manage/<merchant token>`:
  `POST /api/subscriptions/public/manage/:merchantToken/code` `{ email }` → `{ "sent": true }`
  (one code per minute, valid 15 min). Since 26.12.2026 a code is e-mailed only to an address with a **live**
  subscription with this merchant that really started (active, trialing, past due or canceled); for test
  subscriptions only to your own account or company e-mail (to try the page). The answer is the same either
  way, so it does not reveal who subscribes · `…/verify` `{ email, code }` → `{ merchantName,
  subscriptions: [{ id, planName, amount, currency, interval, status, currentPeriodEnd,
  cancelAtPeriodEnd, provider }] }` · `…/cancel` `{ email, code, subscriptionId }` →
  `{ id, cancelAtPeriodEnd: true }`.
- Price increase offers (the page `https://payment.gembapay.com/sub-offer/<token>` from the customer's
  e-mail) — see below.

### Price increases need the customer's consent

Since 26.12.2026 a subscription's price is never raised without the customer's consent — neither by
[`change-plan`](#change-a-subscribers-plan-updowngrade) to a dearer plan nor by a
[re-price](#re-price-a-plan) upwards. GembaPay e-mails the customer (in your dashboard's language) a link to
the hosted page `https://payment.gembapay.com/sub-offer/<token>`; the offer is valid 30 days by default.
Until they accept, the subscription keeps its plan and price and nothing is charged. Price decreases need no
consent.

Public endpoints used by that page (no authentication — the unguessable token in the link identifies the
offer; at most 30 requests per 15 minutes, then `429 rate_limited`):

- `GET /api/subscriptions/public/price-offer/:token` → `{ status, kind, merchantName, planName,
  newPlanName, fromAmount, toAmount, currency, interval, intervalCount, currentPeriodEnd, proratedEstimate,
  expiresAt, isTestMode, manageUrl }`. `kind` is `reprice` (the plan's new price, from the next renewal) or
  `plan_change` (a dearer plan now; `proratedEstimate` = the estimated difference for the rest of the
  period). `status`: `pending`, `accepted`, `declined`, `expired`, `superseded`, … A `GET` never changes
  anything (mail scanners open links). Unknown token → `404`.
- `POST /api/subscriptions/public/price-offer/:token/accept` → the same view with `status: "accepted"`,
  `applied: true` and `effective: "next_renewal"` (re-price) or `effective: "now"` (plan change, with
  `prorated`). Accepting twice returns the accepted offer again.
- `POST /api/subscriptions/public/price-offer/:token/decline` → the view with `status: "declined"`; the
  subscription continues unchanged.

| Status | When |
|--------|------|
| `402` | Plan change: the prorated difference was not paid — nothing changed; the offer stays open and can be accepted again. |
| `403 payment_unavailable` | Plan change: the charge would exceed the account's Limited-mode limit — nothing charged. |
| `409 merchant_unavailable` | Plan change: the account cannot take live payments at the moment — nothing charged. |
| `409 offer_declined` / `offer_superseded` / `offer_failed` | The offer was already declined, replaced by a newer offer or change, or failed. |
| `409 offer_void` | The subscription or the offered plan changed since the offer was made, or the subscription is no longer active / is ending. |
| `409 offer_busy` | The offer is being processed (a parallel accept). |
| `410 offer_expired` | The offer has expired. |

---

## Partner statements

`GET /api/merchant/partner-statements?month=YYYY-MM[&partnerRef=P-7K2M9Q][&format=json|csv|pdf][&lang=en|bg|es]`
— API key. Your payments of one calendar month (UTC) grouped by `metadata.partnerRef`, with the partner
commission. The **key decides the mode**: a test key sees test payments only, a live key live payments only.
`format=json` (default) answers `{ success, statement }`; `csv` and `pdf` answer the file. The same statement
is in the merchant dashboard (**Partner statements**). Rules and the JSON shape: [partner-statements.md](partner-statements.md).

---

## Statistics

`GET /api/merchant/stats` — API key. No parameters; the last 30 days, all modes, USD.

```json
{
  "success": true,
  "stats": {
    "totalRevenue": 1540.5,
    "totalTransactions": 342,
    "successRate": 97.4,
    "recentTransactions": 58
  }
}
```

| Field | Meaning |
|-------|---------|
| `totalRevenue` | USD sum of completed payments in the last 30 days. |
| `totalTransactions` | All payments ever recorded (not limited to 30 days). |
| `successRate` | Completed / all payments in the last 30 days, in percent. |
| `recentTransactions` | Completed payments in the last 30 days. |

The transaction list (`GET /api/merchant/transactions`) is a dashboard endpoint — an API key answers `401`.

---

## Currencies and conversion

Public helper endpoints (no auth) used by the checkout.

- `GET /api/customer/currencies` → `{ "count": 70, "sources": { … }, "currencies": … }` — `count` is the number of
  `currencies` listed (since 26.12.2026; it said 71 before, counting the retired BGN). The Croatian kuna (`HRK`) is not
  offered: Croatia uses the euro since 1.1.2023, and Stripe and PayPal no longer charge in it.
- `GET /api/customer/rates` → `{ "base": "USD", "timestamp": 1764489600000, "rates": { … } }`.
- `GET /api/customer/convert?amount=100&currency=EUR` — always **to USD**:

```json
{
  "original": { "amount": 100, "currency": "EUR" },
  "converted": { "amount": 109.41, "currency": "USD" },
  "rate": 0.914,
  "source": "Exchange Rate API"
}
```

`rate` has the same direction as `exchangeRate`: units of the currency per 1 USD. Missing
`amount`/`currency` → `400 amount and currency required`; unknown currency → `400 Unsupported currency: …`.

### Amount decimals

Since 26.12.2026 every amount you (or a payer) send — payment requests, payment links (a fixed amount when the link is
created, an open amount when the payer pays), subscription plans (creation and re-price) and refunds — may have **at most
the decimals of its currency**. More is refused with `400` and `"code": "too_many_decimals"`, nothing is created:

```json
{ "error": "EUR allows at most 2 decimal places", "code": "too_many_decimals" }
```

| Currency | Decimals |
|----------|----------|
| Whole-unit currencies: `JPY`, `KRW`, `VND`, `CLP`, `PYG`, `ISK`, `UGX` (of the 70) | 0 — `JPY has no decimal places — use a whole amount` |
| `HUF`, `TWD` when PayPal is among the methods that may charge the amount (the payment request's `allowedMethods`, the link's `methods`, the plan's `allowedMethods`, a PayPal payment for a refund) | 0 — PayPal takes them only in whole units: `HUF has no decimal places with PayPal — use a whole amount` |
| `KWD`, `BHD`, `OMR`, `JOD` | 2 (ISO 4217 has 3, but GembaPay stores amounts with 2 decimals) |
| Every other currency (incl. `HUF`/`TWD` without PayPal) | 2 |

Trailing zeros do not count (`"10.50"`, `"500.00"` JPY are fine), nor does floating-point noise of the caller's own
arithmetic (`19.99 * 3` = `59.97000000000001` counts as 2 decimals). Before 26.12.2026 only whole-unit currencies were
checked: `10.999` EUR was accepted and charged as 11.00, `1500.5` HUF went to PayPal, which rounded it.

### Removed: the V1 crypto API

The old V1 crypto endpoints — `POST /api/quotes` (server-side quote lock), `GET /api/quotes/:quoteId` and
`/api/payments/*` (`eth`, `token`, `direct`, `status/:txHash`, `verify`, `order/:orderId`) — were **removed on
26.12.2026**: `/api/payments/*` answers `404`; `/api/quotes/…` answers `410 Gone`, like every cryptocurrency endpoint
while cryptocurrency payments are not offered (`404` once they are). They were not part of the documented merchant API;
use [payment requests](#payment-requests) and [order status](#order-status). Only the read-only price preview
`POST /api/quotes/preview` remains, behind the same cryptocurrency switch (`410` while cryptocurrency payments are not offered).

---

## Dashboard-only endpoints

Set up in the merchant dashboard; they take the dashboard login, not an API key:

| Area | Endpoints |
|------|-----------|
| Webhook URL, secret, events, test send | `PUT /api/merchant/webhook`, `GET /api/merchant/webhook/settings`, `PUT /api/merchant/webhook/events`, `POST /api/merchant/webhook/rotate-secret`, `POST /api/merchant/webhook/test` — see [webhooks.md](webhooks.md#setup) |
| Webhook delivery log | `GET /api/merchant/webhooks`, `GET /api/merchant/webhooks/:id` |
| API keys | `POST /api/merchant/apikeys` (`{ name, environment: "test" \| "live", permissions: [] }`), `GET /api/merchant/apikeys`, `PATCH /api/merchant/apikeys/:keyId/permissions`, `DELETE /api/merchant/apikeys/:keyId` |
| Transactions, invoices | `GET /api/merchant/transactions` (each row carries `amount` and `currency` — the charged amount in the charge currency — next to `amountEur`, and since 27.12.2026 `shortRef`, the short payment reference or `null` for a subscription renewal; `search` also finds a row by its reference in any spelling, e.g. `gp 7k2m-9qxa`), `GET /api/merchant/invoices` |
| Partner statements | `GET /api/merchant/dashboard/partner-statements?month=YYYY-MM&mode=live\|test`, `GET /api/merchant/dashboard/partner-statements/export?…&format=csv\|pdf&lang=en\|bg\|es` — see [partner-statements.md](partner-statements.md) |
| Payment methods | `PUT /api/merchant/payment-methods` |
| Stripe Connect / PayPal onboarding | `/api/stripe/connect/*`, `/api/stripe/disconnect`, `/api/paypal/onboard`, `/api/paypal/disconnect`, `/api/paypal/merchant-status` |
| Payment links (dashboard) | `/api/payment-links` (the API-key version is [`/api/v1/payment-links`](#payment-links)) |

**"Confirm it's you".** Sensitive dashboard changes answer `403 { "code": "reauth_required" }` without a
fresh confirmation (password, plus the two-factor code when 2FA is on; valid 10 minutes): Stripe and PayPal
connect/disconnect, webhook URL/secret/events, creating and deleting API keys and changing their permissions,
payment methods, a new website address in the profile, submitting KYC, and — from a dashboard session — plans
and plan changes (see [Subscriptions](#subscriptions)). Each change is confirmed by e-mail.

**Disconnecting Stripe with live subscriptions.** `POST /api/stripe/disconnect` answers
`409 { "code": "stripe_subscriptions_active", "activeSubscriptions": <n> }` while live card subscriptions
still bill your customers (active or trialing and not ending at the period end, or past due). Cancel them in
Subscriptions (they end at the end of the paid period) or wait until they have ended, then disconnect.
Refunds of earlier Stripe payments keep working after a disconnect.

`/api/stripe/create-session`, `/api/paypal/create-order` and `/api/paypal/capture/:id` are internal
to the hosted checkout (they take the access token) and are not for integrations. `GET /api/paypal/order/:id`
was removed on 26.12.2026 (answers `404`); use [order status](#order-status) instead.

---

## Webhooks

GembaPay sends signed `POST` requests for payment, refund, dispute and subscription events; the endpoint,
secret, events, test sends and delivery log are all on the dashboard page **Webhooks**. Payment and dispute events
carry `payment.shortRef` (the short payment reference, or `null`; since 27.12.2026). **Full guide:** [webhooks.md](webhooks.md).

```
X-GembaPay-Event: payment.completed
X-GembaPay-Event-Id: evt_585aff3b-…
X-GembaPay-Merchant-Id: <your merchant id>
X-GembaPay-Signature-V2: t=<unix seconds>,v1=<hex>[,v1=<hex>]
X-GembaPay-Signature: <hex>          (legacy)
X-GembaPay-Timestamp: 2026-10-21T07:45:06.000Z
User-Agent: GembaPay-Webhook/2.0
```

`v1 = hex(HMAC-SHA256(webhook secret, "<t>.<raw body>"))`. Reject `t` more than 300 s from your
clock, compare in constant time, accept any `v1` (two for 24 h after a secret rotation).

| Event | Default |
|-------|---------|
| `payment.completed` | always on |
| `payment.refunded`, `payment.refund_failed`, `payment.failed`, `payment.expired` | off |
| `dispute.created`, `dispute.closed` | off |
| `subscription.activated`, `subscription.payment`, `subscription.payment_failed`, `subscription.canceled` | on |
| `subscription.plan_changed`, `subscription.plan_change_scheduled`, `subscription.cancel_scheduled` | off |

---

## Errors

Errors are JSON with an `error` message (English, unchanged across versions); many also have a machine `code`, some a
`message` and extra fields (e.g. `minLength`, `retryAfterSeconds`). No error carries internal details:

```json
{ "error": "No payment method is enabled for this merchant. Connect Stripe or PayPal in the merchant dashboard first.", "code": "NO_PAYMENT_METHOD" }
```

There is no `success: false` field. Branch on the HTTP status and `code`, not on the text. GembaPay's own dashboards and
the hosted checkout translate refusals by `code` (English, Bulgarian, Spanish); since 26.12.2026 the dashboard sign-in,
sign-up, two-factor and KYC-lookup refusals carry codes too (`turnstile_failed`, `challenge_expired`, `invalid_code`,
`too_many_codes`, `missing_fields`, `setup_not_started`, `email_invalid`, `signup_not_pending`, `code_expired`, `locked`,
`email_unusable`, `rate_limited`, `register_unavailable`, `lookup_refused`).

| Status | Typical cause |
|--------|---------------|
| `200` / `201` | OK / created (payment requests, refunds, links, plans, subscribe). |
| `400` | Invalid input; `already_paid` (hosted checkout: the order is paid); `NO_PAYMENT_METHOD` (no connected + enabled Stripe/PayPal); `INVALID_EXPIRY`; `INVALID_METADATA`; `AMOUNT_TOO_LARGE` (a payment request above 1,000,000 EUR or its equivalent); `too_many_decimals` (more decimals than the currency allows — [Amount decimals](#amount-decimals)); `currency_retired` (`BGN`, `HRK`); `idempotency_key_required`; `plan_amount_too_large` (a subscription plan above the per-cycle ceiling); `link_amount_over_limit` (a payment-link amount that does not fit in the link's remaining total). |
| `401` | `No API key provided`, `Invalid API key format`, `Invalid or expired token` (unknown/revoked key, or an API key on a dashboard endpoint), `API key is disabled`, `API key has expired`, `Merchant account is not active`. |
| `402` | A subscription upgrade whose difference was not paid (after the customer accepted it). |
| `403` | `kyc_required` — `KYC verification required` (live key before KYC approval); `monthly_limit_reached` — `Monthly limit reached` / `daily_limit_reached` — `Daily limit reached` (Limited mode: a live payment would exceed €3,000 in the calendar month or €100 in the calendar day, or a limit is already reached); `link_unavailable:limit` (public checkout of a Limited merchant's live link); `merchant_suspended` — `Account suspended` (every key of a suspended account); `merchant_unavailable` / `payment_unavailable` (the hosted checkout of a live payment when the account is suspended, not active or no longer KYC-approved, or the payment would exceed a Limited-mode limit — re-checked when the customer starts paying; live payment links and plans answer `409 link_unavailable:merchant_unavailable` / `merchant_unavailable`); `Domain not allowed` (domain binding); `missing_scope`; `reauth_required` (a sensitive dashboard change without a fresh "Confirm it's you" confirmation). |
| `404` | `Order not found` and other unknown or other-mode objects; the removed V1 crypto endpoints `/api/payments/*` (since 26.12.2026). |
| `409` | `Order ID already exists`; `already_refunded`, `not_refundable`; `idempotency_in_progress`; `link_unavailable:<reason>` (incl. `link_unavailable:locked` — a limited link held by open checkouts); `paypal_in_progress`, `card_in_progress` (hosted checkout: another payment of the same order is being completed — retry); `customer_unreachable` (a subscription price increase whose customer cannot be asked); `stripe_subscriptions_active` (Stripe disconnect while live card subscriptions bill); `offer_*` (price offers). |
| `410` | `PAYMENT_EXPIRED` — the payment request is past `expiresAt` (checkout endpoints). |
| `422` | `idempotency_key_reused`. |
| `429` | Rate limit. The per-IP limiter answers with **plain text** (`Too many requests from this IP, please try again later.`); the per-API-key and per-dashboard-session limiters — and, since 26.12.2026, the dashboard sign-in, sign-up, code and KYC-lookup limiters — answer JSON with `code: "rate_limited"`. |
| `500` | Server error. The answer is a fixed English text and never contains internal error details (no `details`, `message` or stack); since 26.12.2026 server errors of the payment-request, Stripe/PayPal connection and service-info endpoints also carry `"code": "internal_error"` — e.g. `{ "error": "Failed to create payment request", "code": "internal_error" }`. Branch on the status, not on the presence of the code. Safe to retry a payment request with the same `orderId` only after checking it does not exist (`payment-status` → `404`). |
| `502` | `provider_auth_error`, `provider_not_configured`, `provider_unavailable`, `provider_error` — a payment provider problem (the provider's own status and text are never passed on; a provider refusal of the request itself is `400 provider_declined`, with `providerCode` when available); `consent_email_failed` — the e-mail asking the customer to accept a subscription price increase could not be sent (nothing changed). |
| `503` | `stripe_unavailable`, `checkout_busy` (hosted checkout: retry in a moment); `auth_unavailable` — a dashboard sign-in could not be checked right now (retry); `read_only_failover` — GembaPay is running on its standby server and changes (POST/PUT/PATCH/DELETE) are paused for a moment; retry after `Retry-After` seconds (reads keep working; `code: "read_only_failover"` since 26.12.2026). |

Refund currency codes: `400 currency_mismatch` / `currency_required` (with `chargeCurrency`), `400 invalid_currency`.
Dashboard sessions (JWT, not API keys) answer `401` with a `session_*` code (`session_missing`, `session_invalid`,
`session_2fa_pending`, `session_account_inactive`, `session_ended`); no other `401` carries one.

---

## Rate limits

| Scope | Limit |
|-------|-------|
| `/api/*` request with a **valid API key** (`Authorization: Bearer gembapay_…`) | 3000 per minute **per API key** — not per IP, so a platform that calls from one server for many merchants is not throttled by its address |
| A signed-in **dashboard session** on the dashboard's own routes | 600 per minute **per account** (since 26.12.2026) |
| Every other `/api/*` request (no key, an invalid key, sign-in / sign-up / password / checkout routes) | 100 per minute **per client IP** |
| `/api/v1/*` (refunds, payment links) | additionally 60 per minute **per API key** |

The bucket only decides how a request is counted; the key is still fully checked by the endpoint
(revoked, disabled or expired keys are refused). An invalid key is counted per IP.

Responses carry the standard headers (IETF draft). Example for a request without an API key:

```
RateLimit-Policy: 100;w=60
RateLimit-Limit: 100
RateLimit-Remaining: 95
RateLimit-Reset: 42
```

`RateLimit-Reset` is the number of seconds until the window resets. There are no `X-RateLimit-*` headers.

---

## Related Documentation

- [Integration Guide](integration.md)
- [Webhooks](webhooks.md)
- [Partner statements](partner-statements.md)
- [npm SDK](../packages/npm/README.md)
- [WordPress / WooCommerce plugin](wordpress-plugin.md)
- [gembapay.com/developers](https://gembapay.com/developers)
