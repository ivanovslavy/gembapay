# Changelog — `gembapay` (npm)

## 1.9.12 — 2026-12-26

**Types and docs** (no code change)
- `GembaPayErrorCode`: `too_many_decimals` — since 26.12.2026 an amount with more decimals than its currency allows is
  refused with `400` (payment requests, payment links incl. an open amount at checkout, subscription plans and re-price,
  refunds): 2 for most currencies, 0 for whole-unit currencies (JPY, KRW, …) and for HUF/TWD when PayPal may charge the
  amount. Before, 10.999 EUR was accepted and charged as 11.00. A refund amount with too many decimals was
  `invalid_amount` before and is `too_many_decimals` now.
- `GembaPayErrorCode`: `currency_retired` — `BGN`/`HRK` (replaced by the euro) are refused for new payment requests,
  links and plans.
- The old V1 crypto API (`/api/quotes`, `/api/payments/*`) was removed from the API on 26.12.2026; the SDK never called it.
- `shortRef` — the short payment reference the customer sees, `GP-` + 8 characters from `23456789ABCDEFGHJKMNPQRSTUVWXYZ`
  (e.g. `GP-7K2M9QXA`; API since 27.12.2026), additive: `orderId` stays the id and `payment.reference` stays the provider
  id. Typed on the `createPayment()` answer (`shortRef`), `getPayment()` (`order.shortRef`) and the `payment` object of
  `payment.completed`, `payment.refunded`, `payment.refund_failed`, `payment.failed`, `payment.expired` and `dispute.*`
  (`string | null` — `null` when the payment has no payment request, e.g. a subscription renewal).
- README: all webhook settings are on one dashboard page, **Webhooks** (since 27.12.2026).

## 1.9.11 — 2026-12-26

**Types and docs** (no code change)
- `repricePlan()` answer: `priceIncrease`, `consentRequested`, `consentUnreachable`, `unchanged` — a higher price is offered to
  each subscriber and applies only after they accept; `changeSubscriptionPlan()` answer: `consentRequired`, `offerExpiresAt`.
- `GembaPayErrorCode`: `AMOUNT_TOO_LARGE`, `currency_conversion_failed`, `read_only_failover`, `customer_unreachable`,
  `consent_email_failed`.
- `payment.refund_failed` now carries `payment.metadata` like every payment event (API change of 26.12.2026).
- README brought in line with the API (reads limited to the key's mode, the €1,000,000 ceiling, plan repricing with consent).

## 1.9.10 — 2026-12-26

**Types**
- `Refund.source` can be `'system'`: GembaPay refunded an extra card/PayPal payment that a payment link could not
  take (a second payment on a one-off link, or one over `maxTotalAmount`), followed by `payment.refunded`. No code change.

## 1.9.9 — 2026-12-26

**Added** (from the 26.12.2026 audit)
- `createRefund({ …, currency })`: the currency the amount is in. Refunds are made in the currency the customer was
  **charged** in (PayPal charges a currency it does not take, e.g. RON, in EUR); the API refuses another currency with
  `400 currency_mismatch` (`err.body.chargeCurrency`). Without `currency` the behaviour is unchanged (the charge
  currency). A malformed code is refused before any request (`invalid_param`).
- Types: the 14 webhook events — `subscription.cancel_scheduled` (`cancelAtPeriodEnd`, `effectiveAt`, `canceledBy`) and
  the new `payment.refund_failed` (`PaymentRefundFailedEvent`: `previousStatus`, `refund`, `payment`) were missing;
  `Refund.failureCode` / `providerFailureCode`; `payment.completed` → `amountPaid` / `currencyPaid`; `GembaPayErrorCode`
  with the provider (`provider_*`), refund-currency and sign-in (`auth_unavailable`, `session_*`) codes.

**Fixed**
- `baseUrl: 'http://localhost:…'` was accepted but every request still went out over https; it now uses http.
- `timeout` was a socket inactivity timeout, so a slowly dripping answer could take much longer; it now limits the
  whole request.

**Changed**
- `engines.node` is `>=18` (the client uses `crypto.randomUUID`, Node 14.17+, and Node 14 and 16 are end-of-life). npm
  only warns on older versions unless `engine-strict` is set.
- README: the `seen` example is atomic (`INSERT … ON CONFLICT DO NOTHING`), so two deliveries at the same moment are not
  both processed.

## 1.9.8 — 2026-12-25

**Security** (from the 25.12.2026 audit; the public API is unchanged)
- `apiKey` and `webhookSecret` are no longer enumerable: `console.log(gembapay)`, `util.inspect` and `JSON.stringify`
  of the client do not print them (the inspect output shows only the key prefix). `gembapay.apiKey` can still be read
  and set.
- `baseUrl` must be `https://` (`http://` only for `localhost` / `127.0.0.1` / `::1`); anything else throws
  `GembaPayError` with code `invalid_base_url`, because the API key is sent as a Bearer token.
- `webhookHandler(fn, { seen })`: an optional `seen(eventId, event)` callback. Return `true` for an event that was
  already processed: the handler is skipped and GembaPay gets `200` — a webhook replayed within the 5-minute signature
  window, or delivered twice, is handled once.

## 1.9.7 — 2026-12-23

**Changed** (metadata and type comments; no code change)
- npm keywords: `fiat-payments` removed (the package already lists `card-payments` and `paypal`).
- Types: the payout-address and split types and methods carry `@deprecated — not offered to merchants`. Signatures and
  behaviour are unchanged.

## 1.9.6 — 2026-12-23

**Changed** (docs only; no code change)
- Fees: one-off payments 1% + €0.20; **subscriptions (Stripe or PayPal) 1% per billing cycle, no fixed part**.
- Documentation for features that are not offered to merchants has been removed from the README, this changelog and
  the type comments. The client's functions and behaviour are unchanged.

## 1.9.5 — 2026-12-22

**Changed** (metadata; no change in the client code)
- Author / copyright: **GEMBA LTD** — the company's name in Latin script as entered in the Bulgarian Trade Register
  (03.12.2026). Same company, same EIK 208656371.

## 1.9.4 — 2026-12-22

**Changed** (types and docs; no change in the client code)
- `PaymentMethod` includes `'bancontact'`, `'eps'` and `'blik'` — offered on the Stripe checkout for one-off payments since
  22.12.2026 (Bancontact and EPS in EUR, BLIK in PLN) and reported as `paymentMethod`.

## 1.9.3 — 2026-12-21

**Changed** (types and docs; no change in the client code)
- `Order.payment.provider` (`'stripe' | 'paypal'`) and `Order.payment.network` (`'stripe'` or `'paypal'`) — returned by
  `getPayment()` since 2026-12-17; they describe the payment itself. The order-level `network` is a legacy field: decide
  card vs. PayPal from `payment.provider`. New type `PaymentProvider`.
- **Fix:** `SubscriptionEvent.testMode` was declared twice (TS2300 with `tsc --strict`); now once.

## 1.9.2 — 2026-12-15

**Changed** (types and docs; no change in the client code)
- **Fix:** `src/index.d.ts` was malformed since 1.9.0 (a field had been pasted into the `metadata` comment of
  `CreatePaymentParams`), so TypeScript projects could not load the types. Now valid (`tsc --strict` clean).
- `PaymentMethod` includes `'card_present'` — an in-person Tap to Pay sale (GembaPay Tap app).
- `SubscriptionEvent.eventId` is unique per event (GembaPay used to reuse the subscription id for lifecycle events — a
  receiver de-duplicating by `eventId` dropped e.g. the cancellation); `SubscriptionEvent.testMode` added (same as `isTestMode`).
- With an API key, `createPlan`, `subscribe`, `repricePlan` and `cancelSubscription` need the new `subscriptions:write`
  permission (keys of merchants that already had subscription plans received it automatically).

## 1.9.1 — 2026-12-15

**Changed**
- Types: `PaymentMethod` includes `'revolut_pay'` — Revolut Pay is offered on the Stripe checkout for one-off payments
  since 15.12.2026 and reported as `paymentMethod: 'revolut_pay'`. No code change in the client.

## 1.9.0 — 2026-12-15

**Added**
- Client methods for a feature that is not offered to merchants (its documentation was removed in 1.9.6).

## 1.8.1 — 2026-12-08

**Changed**
- Types: `PaymentCompletedEvent.payment.id` — GembaPay's id of the payment. The `payment.completed` webhook now carries
  it for card and PayPal payments too. No code change in the client; deduplicate by `eventId` as before.

## 1.8.0 — 2026-12-07

**Added**
- `createPayment({ …, metadata })`: your own key/value data on the payment request (≤ 20 keys, string / number /
  boolean values, stored as strings) — sent to Stripe and PayPal, returned by `getPayment()` and in webhooks as
  `payment.metadata`. Checked before the request: an invalid object rejects with code `invalid_metadata`.
  Without `metadata` the request body is exactly as before.
- `getPartnerStatement({ month, partnerRef? })` and `downloadPartnerStatement({ month, partnerRef?, format, lang })`
  — the monthly partner statement (`GET /api/merchant/partner-statements`) as JSON or as a CSV / PDF `Buffer`.
- Types: `CreatePaymentParams.metadata`, `Metadata`, `PaymentResponse.metadata`, `Order.metadata`,
  `payment.metadata` on the payment webhooks, `PartnerStatement`.

**Fixed**
- Responses are collected as bytes and decoded once (a multi-byte character split between two chunks could be
  garbled); the `User-Agent` reports the real package version (it said 1.6.0).

## 1.7.2 — 2026-12-07

**Changed**
- `createPayment`: the default currency is now **EUR** when omitted (was USD) — the same default as the API since
  2026-12-07. Pass `currency: 'USD'` explicitly to keep USD.

## 1.7.1 — 2026-12-07

README and a type comment only — no runtime change.

**Changed**
- README: the Express example looks the price up on the server by `productId` — amount and currency are never taken
  from the request body.
- README: the webhook examples also check `testMode` (a test payment never pays a live order) next to the amount and
  currency before fulfilling.
- README / `GembaPayError.code`: `403 merchant_suspended` (a suspended account — every key is refused) and the
  common error codes listed in the Errors section.

## 1.7.0 — 2026-12-07

**Changed (security)**
- `parseWebhook` / `webhookHandler`: `requireV2` now defaults to `true`. A webhook that carries only the legacy
  `X-GembaPay-Signature` (no timestamp, so a copied request could be replayed) is refused with `401`. GembaPay sends
  the timestamped `X-GembaPay-Signature-V2` on every webhook, so integrations that receive GembaPay's own webhooks need
  no change. `{ requireV2: false }` restores the legacy fallback.
- README: the webhook examples compare `amountOriginal` / `currencyOriginal` with the stored order before fulfilling.

## 1.6.2 — 2026-12-06

README and types only — no runtime change (errors already carried the API's `code` and body).

**Changed**
- README: Limited mode (no legal representative verified yet) caps live payments at €3,000 per calendar month and
  €100 per calendar day; a payment that would exceed a limit answers `403` with `code` `monthly_limit_reached` or
  `daily_limit_reached` and `body.limits`. `GembaPayError.code` lists `kyc_required`, `monthly_limit_reached`,
  `daily_limit_reached`. Test for the daily-limit 403.

## 1.6.1 — 2026-12-06

Types and README only — no runtime change.

**Changed**
- `SubscriptionEvent`: `interval` and `intervalCount` (sent on every `subscription.plan_changed` /
  `subscription.plan_change_scheduled` variant), `testMode` (dashboard "Send test" samples carry it next to
  `test: true`), documented `proratedRef` (null when nothing was charged).
- `reason` on `subscription.payment` (`cycle` | `plan_change`) is sent on Stripe and PayPal; it is absent only on
  older deliveries (Stripe before 2026-10-29, PayPal before 2026-12-06). README shows how to branch on it.
- There is no `webhook.test` event: "Send test" sends a sample of a real event marked `"test": true`
  (the SDK never listed `webhook.test`; nothing to change in code).

## 1.6.0 — 2026-12-04

**Added**
- `createPayment({ expiresInMinutes })` — how long the payment request can be paid (whole minutes, 5 … 1440;
  default 24 hours, as before).

## 1.5.0 — 2026-11-30

Aligned with the GembaPay API as it runs today.

**Added**
- Subscriptions with an API key: `createPlan()`, `listPlans()`, `subscribe(planToken, …)`,
  `repricePlan()`, `cancelSubscription()`, `changeSubscriptionPlan()` (needs
  `subscriptions:change_plan`, sends an `Idempotency-Key`) and `cancelScheduledPlanChange()`.
- `GembaPayError.body` — the API's error body (or raw text), e.g. `kycStatus` on a KYC `403`.
- Types: `Order` (for `getPayment()`), the real `PaymentStatus` and `StatsResponse` shapes,
  `exchangeRate` on `PaymentResponse`, plan / subscribe / plan-change types, and the
  `subscription.plan_changed` / `subscription.plan_change_scheduled` webhook events with their fields.

**Changed**
- `listTransactions()` is deprecated and now rejects at once with code `not_available_with_api_key`:
  the endpoint is dashboard-only and always answered `401` to an API key.
- Error message: the API's `error` field is used first (then `message`), so messages match the API
  reference (`KYC verification required`, `Domain not allowed`, …).
- A non-JSON error answer (the per-IP rate limiter sends plain text) becomes a `GembaPayError` with
  the HTTP status and code `rate_limited` (429) or `http_error`, instead of `parse_error`.
- The "missing API key" error points to merchant-dashboard.gembapay.com.
- README: real response fields, `exchangeRate` direction, no iframe / no automatic return after
  payment, legacy vs V2 webhook verification, absolute links.

## 1.4.0

- `verifyWebhookV2()`; `parseWebhook()` / `webhookHandler()` verify Signature-V2 when present
  (`{ requireV2: true }` refuses legacy-only requests).
- Refunds (`createRefund`, `listRefunds`, `getRefund`) and payment links
  (`createPaymentLink`, `listPaymentLinks`, `getPaymentLink`, `setPaymentLinkStatus`,
  `deletePaymentLink`) on `/api/v1`.
