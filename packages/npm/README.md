# GembaPay

**Unified payment gateway for cards and PayPal.**

Accept credit cards (via Stripe) and PayPal through a single API. Funds settle directly into the merchant's own connected account — GembaPay never holds your money.

[![npm](https://img.shields.io/npm/v/gembapay)](https://www.npmjs.com/package/gembapay)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](https://opensource.org/licenses/MIT)

---

## Features

- **One API, two providers** — Stripe (cards, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact and EPS in EUR, BLIK in PLN) and PayPal
- **Direct settlement** — Payments route straight into your own Stripe or PayPal account
- **70 currencies** — Price in any supported currency
- **Test mode built-in** — Stripe and PayPal sandbox environments for development
- **Metadata & partner statements** — attach your own data (e.g. a partner code and commission) to a payment and
  pull a monthly partner statement (JSON, CSV, PDF)
- **TypeScript support** — Full type definitions included
- **Zero dependencies** — Uses only Node.js built-in modules

## Install

```bash
npm install gembapay
```

Node.js 18 or newer.

## Quick Start

```javascript
const GembaPay = require('gembapay');

const gembapay = new GembaPay({
  apiKey: 'gembapay_test_your_key',  // test key for development
  webhookSecret: 'your_webhook_secret'
});

// Create a payment
const payment = await gembapay.createPayment({
  orderId: 'ORDER-123',
  amount: 100.00,
  currency: 'EUR'
});

console.log(payment.paymentUrl);
// → https://payment.gembapay.com/checkout/3f9c1e7a-2b4d-4c8e-9f10-a2b3c4d5e6f7

console.log(payment.allowedMethods);
// → ['stripe', 'paypal']   (the methods connected and enabled in your dashboard)
```

Before the first call: connect Stripe and/or PayPal in the
[merchant dashboard](https://merchant-dashboard.gembapay.com) — also for test mode, otherwise the API
answers `400` with `code: 'NO_PAYMENT_METHOD'`. Test keys work before KYC; live keys need approved KYC
(`403 KYC verification required`, `code: 'kyc_required'`). In **Limited** mode (no legal representative has
verified their identity yet) live payments are capped at €3,000 per calendar month and €100 per calendar day: a
payment that would exceed a limit answers `403` with `code: 'monthly_limit_reached'` or `'daily_limit_reached'`
(`err.body.limits` holds the limits and what is used). Use the key on your server only.

## Usage

### Create Payment

```javascript
const payment = await gembapay.createPayment({
  orderId: 'ORDER-456',
  amount: 49.99,
  currency: 'USD',
  description: 'Premium Plan'
});

// payment → { success, orderId, shortRef: 'GP-7K2M9QXA', paymentUrl, amountUsd: '49.99', amountOriginal: 49.99,
//             currencyOriginal: 'USD', exchangeRate: 1, allowedMethods, expiresAt }
// shortRef = the short payment reference the customer sees on the receipt (API since 2026-12-27); orderId stays the id.
// exchangeRate = units of currencyOriginal per 1 USD (EUR ≈ 0.91); the request expires at expiresAt (24 h by default).

// Send the customer to payment.paymentUrl as-is (unguessable token, not your orderId) —
// a redirect or a new tab; the checkout cannot be shown in an iframe.
// The checkout follows the customer's browser language (en/bg/es) and device theme;
// to fix them: payment.paymentUrl + '?lang=bg&theme=light'
res.redirect(payment.paymentUrl);
```

Without `currency` the payment is in **EUR** (since 1.7.2 and on the API since 2026-12-07; before that USD).
If your integration relied on the USD default, pass `currency: 'USD'` explicitly.

An amount may have at most the decimals of its currency — 2 for most, none for whole-unit currencies (JPY, KRW …) and
none for HUF/TWD when PayPal may charge it. More is refused with `400` and `code: 'too_many_decimals'` (API since
2026-12-26); round on your side.

`shortRef` (e.g. `GP-7K2M9QXA`) is a short reference for people: the customer sees it on the hosted checkout receipt and
can quote it to you; it is in your dashboard transactions (searchable), in `getPayment()` (`order.shortRef`) and in the
payment webhooks (`event.payment.shortRef`, `null` when the payment has no payment request). Keep `orderId` as your key.

#### Payment with a shorter expiry

By default a payment request can be paid for 24 hours. `expiresInMinutes` (whole number, 5 … 1440) makes it
shorter — for tickets, seats or stock that you hold for the customer:

```javascript
const payment = await gembapay.createPayment({
  orderId: 'TICKET-1001',
  amount: 25.00,
  currency: 'EUR',
  description: '2 tickets',
  expiresInMinutes: 30
});

console.log(payment.expiresAt); // 30 minutes from now — after that it cannot be paid
```

#### Payment with metadata (e.g. a partner / affiliate)

`metadata` (optional, since 1.8.0) attaches your own data to the order: up to 20 keys (`A–Z a–z 0–9 _`, 1–40
characters), each value a string (≤ 500 characters), a number or a boolean — stored as strings. It is sent to
Stripe (PaymentIntent metadata) and PayPal (`custom_id`), returned by `getPayment()` and in every payment webhook as
`payment.metadata`, and never shown to the customer. An invalid object is rejected before any request
(`GembaPayError` with code `invalid_metadata`).

```javascript
const payment = await gembapay.createPayment({
  orderId: 'TICKET-1002',
  amount: 50.00,
  currency: 'EUR',
  description: '2 tickets',
  metadata: { partnerRef: 'P-7K2M9Q', partnerFeePercent: '5.00', partnerFeeAmount: '2.50', ticketCount: 2 }
});
console.log(payment.metadata.ticketCount); // "2"
```

`partnerRef` and `partnerFeeAmount` (the partner's commission for this order) feed the partner statements below.

After paying, the customer stays on GembaPay's confirmation page — there is no return URL. Mark the
order paid from the `payment.completed` webhook (below) or by polling `getPaymentStatus()`.

### Check Status

```javascript
const status = await gembapay.getPaymentStatus('ORDER-456');
console.log(status.status);      // 'pending' | 'completed' | 'expired' | 'refunded'

const order = await gembapay.getPayment('ORDER-456');
console.log(order.payment && order.payment.txHash);        // Stripe 'pi_…' or PayPal capture id
console.log(order.payment && order.payment.paymentMethod); // 'card' | 'apple_pay' | 'google_pay' | 'link' | 'revolut_pay' | 'bancontact' | 'eps' | 'blik' | null (PayPal)
console.log(order.payment && order.payment.provider);      // 'stripe' | 'paypal' — card vs. PayPal from here, not from order.network
```

Both read only orders of the key's own mode: a test key never sees a live order (`404`), and the other way round.
`status.network` / `order.network` are legacy fields; for card and PayPal orders they hold a fixed placeholder
and do not name the provider. The provider is `order.payment.provider` (and `paymentProvider` in the webhook).

### Webhook Verification

GembaPay signs every webhook. `parseWebhook` and `webhookHandler` verify the timestamped
**`X-GembaPay-Signature-V2`** header (`t=<unix>,v1=<hex>`, HMAC-SHA256 over `"<t>.<raw body>"`) and
reject requests older than 5 minutes — a copied webhook cannot be replayed. Since 1.7.0 a request with
only the legacy `X-GembaPay-Signature` (bare hex over the raw body, no timestamp) is refused by default —
GembaPay sends Signature-V2 on every webhook. Pass `{ requireV2: false }` only if you must accept the
legacy header. `verifyWebhookV2(rawBody, header)` and
`verifyWebhook(rawBody, signature)` are available for manual checks. Mount the webhook route
with `express.raw({ type: 'application/json' })` so the SDK sees the exact bytes that were signed
(a parsed `express.json()` body is re-serialized as a fallback, which is less reliable).
Subscription cycles arrive as `subscription.payment` (flat payload, no `orderId`), not
`payment.completed`. Its `reason` is `cycle` (a renewal — extend access by one period) or `plan_change`
(the prorated difference of an upgrade — money, not a period); it is absent only on older deliveries
(Stripe before 2026-10-29, PayPal before 2026-12-06), treat those as `cycle`. Each `payment.completed` also carries `payment.paymentMethod`
(`card`, `apple_pay`, `google_pay`, `link`, `revolut_pay`, `bancontact`, `eps`, `blik`, `card_present` for Tap to Pay, or
`null` for PayPal).

```javascript
const express = require('express');
const app = express();

app.post('/webhooks/gembapay', express.raw({ type: 'application/json' }),
  gembapay.webhookHandler(async (event) => {
    if (event.event === 'payment.completed') {
      console.log(`✓ Order ${event.payment.orderId} paid`);
      console.log(`  ${event.payment.amountOriginal} ${event.payment.currencyOriginal} via ${event.payment.paymentProvider}`);
      // ship only what was paid: compare with YOUR stored order first — amount, currency and mode
      // (event.testMode true = a test payment, never for a live order)
      const order = await getOrder(event.payment.orderId);
      if (!order || event.testMode !== order.isTest
          || Number(event.payment.amountOriginal) !== Number(order.amount)
          || event.payment.currencyOriginal !== order.currency) return;
      await fulfillOrder(event.payment.orderId);
    }
  })
);
```

Or verify manually:

```javascript
app.post('/webhooks/gembapay', express.raw({ type: 'application/json' }), (req, res) => {
  const header = req.headers['x-gembapay-signature-v2'];

  // req.body is the raw Buffer here - verify first, parse after
  if (!gembapay.verifyWebhookV2(req.body, header)) {
    return res.status(401).send('Invalid signature');
  }

  const { event, payment } = JSON.parse(req.body.toString('utf8'));
  // Process event...
  
  res.json({ received: true });
});
```

The endpoint, the secret, the events, test sends and the delivery log are all on the dashboard page **Webhooks**.
Which events you receive is set there — 14 events: `payment.completed` (always),
`payment.refunded`, `payment.refund_failed`, `payment.failed`, `payment.expired`, `dispute.created`, `dispute.closed`
and seven `subscription.*` events (incl. `subscription.cancel_scheduled`). Every event has an `eventId` — process each
one once. Payloads and handling advice for each event:
[docs/webhooks.md](https://github.com/ivanovslavy/gembapay/blob/main/docs/webhooks.md).

Since 1.9.8 `webhookHandler` takes an optional `seen(eventId, event)` callback: return `true` for an event you have
already processed and the handler is skipped (GembaPay still gets `200`). Make the check **atomic** — a plain "does it
exist?" lets two deliveries that arrive at the same moment both through. Claim the `eventId` with one insert, and give
it back if your handler fails, so GembaPay's retry is processed:

```javascript
// CREATE TABLE gembapay_events (event_id text PRIMARY KEY, received_at timestamptz DEFAULT now());
const seen = async (eventId) => {
  const r = await db.query('INSERT INTO gembapay_events (event_id) VALUES ($1) ON CONFLICT DO NOTHING', [eventId]);
  return r.rowCount === 0;                       // 0 rows inserted = another delivery already has it
};
const handle = async (event) => {
  try { await handleEvent(event); }
  catch (err) { await db.query('DELETE FROM gembapay_events WHERE event_id = $1', [event.eventId]); throw err; }
};
app.post('/webhooks/gembapay', express.raw({ type: 'application/json' }), gembapay.webhookHandler(handle, { seen }));
```

```javascript
app.post('/webhooks/gembapay', express.raw({ type: 'application/json' }),
  gembapay.webhookHandler(async (event) => {
    if (event.test) return;                       // dashboard "Send test" (a sample of a real event)
    switch (event.event) {
      case 'payment.completed': return markPaidIfMatches(event);   // check amount, currency and testMode as above
      case 'subscription.payment':
        return event.reason === 'plan_change' ? recordUpgradeCharge(event) : extendSubscription(event.subscriptionId);
      case 'payment.refunded':  return recordRefund(event.refund, event.payment.fullyRefunded);
      case 'payment.refund_failed': return reopenRefund(event.refund);  // the money did NOT reach the customer
      case 'payment.expired':   return cancelIfUnpaid(event.payment.orderId);
      case 'dispute.created':   return holdOrder(event.dispute.orderId);
    }
  })
);
```

### Refunds

Full or partial refunds of card (incl. Apple Pay, Google Pay, Link, Revolut Pay, Bancontact, EPS, BLIK, Tap to Pay) and PayPal payments. The API key needs
the **`refunds:write`** permission (Dashboard → API Keys → Permissions).

The amount is in the currency the customer was **charged** in, which can differ from your order currency: PayPal
charges a currency it does not take (e.g. RON) in EUR. Pass that `currency` (since 1.9.9) and the API refuses a refund
in any other currency (`400 currency_mismatch`, `err.body.chargeCurrency`) instead of reading your number in the wrong
currency. The charge currency is `payment.completed` → `payment.currency` (and `currencyPaid` when it equals the order
currency); every refund object carries its `currency`.

```javascript
// partial refund — pass your own idempotency key and reuse it if you retry after a timeout
const refund = await gembapay.createRefund(
  { orderId: 'ORDER-123', amount: '5.00', currency: 'EUR', reason: 'One item returned' },
  { idempotencyKey: `refund-ORDER-123-item-7` }
);
console.log(refund.id, refund.status, refund.currency);  // 'succeeded' | 'pending' (failed → an error)
// pending = sent, the provider has not confirmed yet. If it fails later, payment.refund_failed arrives.

await gembapay.createRefund({ orderId: 'ORDER-123' });   // everything still refundable
const refunds = await gembapay.listRefunds({ orderId: 'ORDER-123' });
```

### Payment Links

Create hosted payment links from your own system. The API key needs **`payment_links:write`**; test
keys create test links, live keys live links.

```javascript
const link = await gembapay.createPaymentLink({
  amount: 49.9, currency: 'EUR', description: 'Workshop ticket', multiUse: true, maxUses: 100,
});
console.log(`https://payment.gembapay.com/link/${link.token}`);

await gembapay.setPaymentLinkStatus(link.id, 'disabled');
await gembapay.deletePaymentLink(link.id);
```

### Subscriptions

With an API key the key decides the mode (a test key only sees test plans). Archiving a plan, the
subscriber list and the metrics are in the dashboard.

With an API key, creating plans, `subscribe`, `repricePlan` and `cancelSubscription` need the **`subscriptions:write`**
permission (Dashboard → API Keys → Permissions); changing a subscriber's plan needs `subscriptions:change_plan`.

```javascript
const plan = await gembapay.createPlan({
  name: 'Pro', amount: 19.99, currency: 'EUR', interval: 'month',
  allowedMethods: ['stripe', 'paypal'], trialDays: 14, externalRef: 'pro-monthly',
});
console.log(plan.subscribeUrl);        // https://payment.gembapay.com/sub/<token> — share or embed

// or start a subscription from your server and redirect the customer:
const { url } = await gembapay.subscribe(plan.token, { email: 'jane@example.com', method: 'stripe' });

await gembapay.repricePlan(plan.token, 24.99);   // new subscribers at once; existing ones: lower → next renewal,
                                                 // higher → only after each customer accepts it by e-mail
await gembapay.changeSubscriptionPlan(subscriptionId, otherPlan.token);   // needs subscriptions:change_plan
await gembapay.cancelSubscription(subscriptionId);             // at the end of the paid period
```

A price is never raised without the customer's consent: a re-price upwards or a move to a dearer plan e-mails the
customer a consent link and changes nothing until they accept (the answer says so — `priceIncrease` /
`consentRequested` for a re-price, `consentRequired: true` for a plan change); a cheaper plan applies at the next
renewal. See [Price increases need the customer's consent](https://github.com/ivanovslavy/gembapay/blob/main/docs/api-reference.md#price-increases-need-the-customers-consent).

`subscriptionId` comes from the `subscription.*` webhooks. With a repeated `externalRef` the existing
plan is returned without `subscribeUrl` — build it from `plan.token`.

### Stats

```javascript
const { stats } = await gembapay.getStats();
// { totalRevenue (USD, 30 days), totalTransactions, successRate (%), recentTransactions }
```

### Partner statements

Your payments of one calendar month (UTC) grouped by `metadata.partnerRef`, with the commission
(`metadata.partnerFeeAmount` of card and PayPal payments; refunds reverse it — full or in proportion).
The key decides the mode: a test key sees test payments only.

```javascript
const st = await gembapay.getPartnerStatement({ month: '2026-12', partnerRef: 'P-7K2M9Q' });
for (const p of st.partners) console.log(p.partnerRef, p.totals); // [{ currency, sales, gross, netCommission, … }]

const pdf = await gembapay.downloadPartnerStatement({ month: '2026-12', format: 'pdf', lang: 'en' }); // Buffer
require('fs').writeFileSync('partners-2026-12.pdf', pdf);
```

Rules: [docs/partner-statements.md](https://github.com/ivanovslavy/gembapay/blob/main/docs/partner-statements.md).

`listTransactions()` is deprecated: the transaction list is a dashboard-only endpoint, so the method
rejects with code `not_available_with_api_key`.

### Errors

Every failed call rejects with a `GembaPayError`: `statusCode`, `code` (e.g. `NO_PAYMENT_METHOD`,
`missing_scope`, `rate_limited`, `idempotency_key_reused`), `message` (the API's `error` text) and
`body` (the full error body).

A payment provider's own status and text never reach you: a provider problem is `502 provider_auth_error`,
`provider_not_configured`, `provider_unavailable` or `provider_error`, or `400 provider_declined` (with
`err.body.providerCode` when Stripe/PayPal gave a plain reason code, e.g. `charge_already_refunded`). Refund currency:
`400 currency_mismatch`, `currency_required`, `invalid_currency`. The timeout (default 30 s) covers the whole request.

Common cases: `401` invalid, disabled or expired key · `403 kyc_required` (live key before KYC is approved) ·
`403 monthly_limit_reached` / `403 daily_limit_reached` (Limited mode; `err.body.limits` holds the limits and
what is used) · `403 merchant_suspended` (the account is suspended — every key, test and live, is refused) ·
`400 NO_PAYMENT_METHOD` · `400 AMOUNT_TOO_LARGE` (more than 1,000,000 EUR or its equivalent) ·
`400 too_many_decimals` (more decimals than the currency allows) · `400 currency_retired` (a currency the euro has replaced) · `409 Order ID already exists` ·
`403 missing_scope` (v1 write without the permission) · `503 read_only_failover` (GembaPay is briefly on its standby
server — retry after `Retry-After` seconds).
Full list: [API reference → Errors](https://github.com/ivanovslavy/gembapay/blob/main/docs/api-reference.md#errors).

```javascript
try {
  await gembapay.createPayment({ orderId: 'ORDER-1', amount: 10, currency: 'EUR' });
} catch (err) {
  if (err.statusCode === 409) { /* this orderId exists already — use a new one */ }
  else if (err.code === 'NO_PAYMENT_METHOD') { /* connect Stripe/PayPal in the dashboard */ }
  else throw err;
}
```

## Test Mode

Use test API keys (`gembapay_test_...`) for development. Test mode automatically uses:

| Method | Test Environment |
|--------|-----------------|
| Stripe | Test cards (`4242 4242 4242 4242`) |
| PayPal | Sandbox accounts |

```javascript
// SDK detects test mode from your API key
const gembapay = new GembaPay({
  apiKey: 'gembapay_test_your_key'
});

console.log(gembapay.isTestMode); // true
```


## Express.js Example

```javascript
const express = require('express');
const GembaPay = require('gembapay');
const app = express();

const gembapay = new GembaPay({
  apiKey: process.env.GEMBAPAY_API_KEY,
  webhookSecret: process.env.GEMBAPAY_WEBHOOK_SECRET
});

// Create payment endpoint — the price comes from YOUR server, never from the browser:
// the client sends only what it wants to buy; amount and currency are looked up here.
app.post('/api/checkout', express.json(), async (req, res) => {
  const product = await getProduct(req.body.productId);          // your catalogue / database
  if (!product) return res.status(404).json({ error: 'Unknown product' });

  try {
    const order = await createOrder({ productId: product.id, amount: product.price, currency: product.currency, isTest: gembapay.isTestMode });
    const payment = await gembapay.createPayment({ orderId: order.id, amount: order.amount, currency: order.currency });
    res.json({ paymentUrl: payment.paymentUrl });
  } catch (err) {
    res.status(err.statusCode || 500).json({ error: err.message });
  }
});

// Webhook endpoint - raw body, so the signature is checked on the exact bytes GembaPay signed
app.post('/webhooks/gembapay', express.raw({ type: 'application/json' }),
  gembapay.webhookHandler(async (event) => {
    if (event.event === 'payment.completed') {
      const order = await getOrder(event.payment.orderId);           // your stored order
      if (order && event.testMode === order.isTest                   // a test payment never pays a live order
          && Number(event.payment.amountOriginal) === Number(order.amount)
          && event.payment.currencyOriginal === order.currency) {
        await fulfillOrder(event.payment.orderId);                   // only what was paid
      }
    }
  })
);

app.listen(3000);
```

## API Reference

### `new GembaPay(options)`

| Option | Type | Required | Description |
|--------|------|----------|-------------|
| `apiKey` | `string` | ✓ | API key from [Merchant Dashboard](https://merchant-dashboard.gembapay.com) |
| `webhookSecret` | `string` | | Webhook signing secret |
| `baseUrl` | `string` | | Custom API URL (default: `https://api.gembapay.com`) |
| `timeout` | `number` | | Request timeout in ms (default: `30000`) |

### Methods

| Method | Description |
|--------|-------------|
| `createPayment(params)` | Create payment request → returns `paymentUrl` |
| `getPayment(orderId)` | Get payment details |
| `getPaymentStatus(orderId)` | Check payment status |
| `getStats()` | Merchant statistics (last 30 days) |
| `getPartnerStatement({ month, partnerRef? })` | Partner statement of a month (JSON) |
| `downloadPartnerStatement({ month, partnerRef?, format?, lang? })` | The statement as a CSV / PDF `Buffer` |
| `createPlan(params)` / `listPlans()` | Subscription plans (`createPlan`, `subscribe`, `repricePlan`, `cancelSubscription` need `subscriptions:write`) |
| `subscribe(planToken, { email, method?, firstChargeDiscount? })` | Start a subscription → `url` |
| `repricePlan(planToken, amount)` | New price of a plan (an increase needs each existing customer's consent) |
| `cancelSubscription(id)` | Cancel at period end |
| `changeSubscriptionPlan(id, planToken, { idempotencyKey }?)` / `cancelScheduledPlanChange(id)` | Up/downgrade (`subscriptions:change_plan`) |
| `listTransactions()` | Deprecated — dashboard-only, always rejects |
| `createRefund(params, { idempotencyKey }?)` | Full / partial refund (`refunds:write`) |
| `listRefunds({ orderId?, limit? })` | List refunds |
| `getRefund(id)` | Get a refund |
| `createPaymentLink(params, { idempotencyKey }?)` | Create a payment link (`payment_links:write`) |
| `listPaymentLinks()` / `getPaymentLink(id)` | Read payment links |
| `setPaymentLinkStatus(id, status)` / `deletePaymentLink(id)` | Disable / enable / delete a link |
| `verifyWebhookV2(rawBody, header, { toleranceSec }?)` | Verify `X-GembaPay-Signature-V2` |
| `verifyWebhook(rawBody, signature)` | Verify the legacy signature |
| `parseWebhook(req, { requireV2 }?)` | Parse & verify an Express request (Signature-V2 required by default) |
| `webhookHandler(fn, { requireV2, seen }?)` | Express webhook middleware (`seen(eventId)` skips events already processed) |

## Fee Structure

| Method | Fee |
|--------|-----|
| Stripe (Cards, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact, EPS, BLIK) | 1% + €0.20 + Stripe fees |
| PayPal (Balance, Bank, Pay Later) | 1% + €0.20 + PayPal fees |
| Subscriptions (Stripe or PayPal) | 1% per billing cycle, no fixed part + Stripe / PayPal fees |

One-off payments: 1% + €0.20. Subscriptions: 1% of each billing cycle, with no fixed part.

## Links

- [Developer page](https://gembapay.com/developers)
- [API reference](https://github.com/ivanovslavy/gembapay/blob/main/docs/api-reference.md) · [Webhooks](https://github.com/ivanovslavy/gembapay/blob/main/docs/webhooks.md) · [Integration guide](https://github.com/ivanovslavy/gembapay/blob/main/docs/integration.md)
- [Documentation](https://gembapay.com/docs)
- [Merchant Dashboard](https://merchant-dashboard.gembapay.com)
- [Integration Guide](https://gembapay.com/integration)
- [GitHub](https://github.com/ivanovslavy/gembapay) · [Changelog](https://github.com/ivanovslavy/gembapay/blob/main/packages/npm/CHANGELOG.md)

## Support

- Email: contacts@gembapay.com
- GitHub Issues: [github.com/ivanovslavy/gembapay/issues](https://github.com/ivanovslavy/gembapay/issues)

## License

[MIT](LICENSE) © GEMBA LTD
