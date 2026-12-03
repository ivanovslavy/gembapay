# Changelog — `gembapay` (npm)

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
