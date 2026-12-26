# GembaPay Integration Guide

[Back to Documentation](README.md) | [Back to Main README](../README.md) | [Developer page](https://gembapay.com/developers)

---

## Overview

This guide walks you through integrating GembaPay into your website or application. Accept Stripe card payments and PayPal through a unified checkout.

---

## Table of Contents

1. [Getting Started](#getting-started)
2. [Integration Methods](#integration-methods)
3. [Payment Links (No-Code)](#payment-links-no-code)
4. [Subscriptions (Recurring Billing)](#subscriptions-recurring-billing)
5. [API Integration](#api-integration)
6. [WordPress Integration](#wordpress-integration)
7. [Testing](#testing)
8. [Going Live](#going-live)

---

## Getting Started

### Step 1: Register as a Merchant

1. Visit https://merchant-dashboard.gembapay.com
2. Create an account with your e-mail address: enter the 6-digit code we e-mail you — the account is
   created with the e-mail **confirmed**. This is the only way to open an account (no sign-up by API call). Accounts opened before 7 Dec 2026 see a **"Confirm your e-mail"** banner
   in the dashboard until they confirm their address with a code.
3. Signing in: e-mail + password (plus your two-factor code if you turned it on).
4. **Forgot password?** on the sign-in page e-mails a 6-digit code (valid 10 minutes) to the account's address;
   enter it with your new password. With an authenticator app as two-factor, its code is needed too. All devices
   are signed out, and you get a "your password was changed" e-mail. Entering the code also confirms the e-mail.
5. **Leaked password.** If Cloudflare finds the password you sign in with in known data breaches, the sign-in
   also asks for a one-time code e-mailed to you (even without two-factor), the dashboard shows a notice until
   you change the password, and you get a warning e-mail.
6. **Sensitive changes** — connecting or disconnecting Stripe or PayPal, the webhook URL, secret or events, creating
   or deleting API keys and changing their permissions, payment methods, a new website address, submitting KYC,
   creating or changing subscription plans and moving a subscriber to another plan (from the dashboard; API keys
   are not affected), two-factor on/off, pairing a Tap to Pay phone — ask "Confirm it's you": your current
   password again (and your two-factor code when it is on). The confirmation lasts 10 minutes and every change
   is confirmed by e-mail.
7. **Passwords.** A new password (sign-up, reset, or **Profile → change password** in the dashboard) needs at
   least 10 characters, must not be a common password or your e-mail address, and must not appear in a known
   data breach — checked with the Have I Been Pwned range API using k-anonymity: only the first 5 characters of
   the password's hash leave our servers, never the password. Changing the password signs out every other
   session and paired phone, and you get a "your password was changed" e-mail.
8. **Sign-in limits.** Only **failed** sign-ins count toward the limit (5 per e-mail address and network
   address, 20 per network address, in 15 minutes) — signing in successfully never locks you out.

You can build and test right away with a **test** API key. **Live** keys only work once your KYC
is approved — until then a live key answers `403` with `"code": "kyc_required"`.

**Verification is automatic.** Enter the company registration number in **Dashboard → KYC** — the
company name, address and legal representatives come from the official register (nothing to upload).
GembaPay checks the company with Gemba Verify (GEMBA IT's verification service): the company in the
official business register (Bulgaria, France, Norway, Czechia, Poland, Slovakia, Latvia, Estonia, Cyprus, United Kingdom, Denmark, Greece — Latvia and Estonia from the registers'
daily open-data files, Cyprus monthly; the answer states the date of the data) and the VAT number in VIES, and
sanctions screening of the company and its representative. Then **one legal representative** verifies
their identity — an ID document plus a live selfie at Stripe (Stripe Identity, about 2 minutes on a phone):

- if the representative registered the account: **Dashboard → KYC → "I am … — verify now"**;
- otherwise: **Dashboard → KYC → "Send the link to …"** — the representative gets a one-time link by
  e-mail (valid 7 days, up to 3 attempts; a new link replaces the old one) and the KYC page shows where it
  was sent, until when it is valid, whether it was opened and the attempts.

**Companies from other countries (register extract).** Where Gemba Verify cannot read the country's
register (every country not listed above, e.g. Germany, Spain, the Netherlands, Austria, Italy),
the KYC page shows a **"Company documents"** card after you submit: tap **"Upload the extract"** and
upload a current official extract from the business register — not older than 3 months, showing the
company's number, name, status and legal representatives (e.g. Germany: "Aktueller Ausdruck (AD)" from
handelsregister.de, free; Spain: nota simple; Netherlands: uittreksel KvK). The upload page belongs to
Gemba Verify and works on a phone (PDF, or a photo with the camera); the link is single-use and a new one
replaces the old one. The files go only to Gemba Verify (stored encrypted, not in GembaPay) and are
checked automatically once a day, including by an AI provider (Anthropic, PBC) — see the
[Privacy Policy](https://gembapay.com/privacy). The card shows the status: under review (a decision usually
within 24 hours; the review starts once the representative has verified their identity), approved, or
rejected with the reasons — then upload a new extract. The representative still verifies their identity
as above and must be named in the extract. An approved extract counts for 1 year; after that the card asks
for a new one. Until it is approved the account stays **Limited**.

**The register decides, not the job title.** Only a person registered as a legal representative
(e.g. Bulgaria: Управител / Представляващ, an AD's executive director; France: Président / Directeur
général / Gérant; Norway: Daglig leder / Styrets leder / Innehaver; Czechia: jednatel / člen
představenstva; Poland: Prezes / członek zarządu; Slovakia: konateľ / člen predstavenstva; Latvia: valdes
priekšsēdētājs / valdes loceklis; Estonia: juhatuse liige; Cyprus: director; United Kingdom: director — not the company secretary; Denmark: a member of the Direktion, the chair or vice-chair of the Bestyrelse, or the owner / a partner of an ENK or I/S — not an ordinary board member; Greece (GEMI number, 12 digits): an AE board member whom GEMI lists as representing the company alone, or the administrator (Διαχειριστής) of an IKE / EPE / OE / EE — not a member who represents only jointly, not an ordinary or limited partner) can confirm the company — someone titled CEO who is not
registered as a representative cannot. **One representative is enough**, even where the articles require
joint representation. A decision usually takes minutes:

- the company and one legal representative's identity are verified → **approved, Full** (no limit);
- the company is active in the register and not sanctioned, but no representative has verified yet (or a
  country without an online register and no approved register extract yet) → **approved, Limited** (see below);
- sanctions match, or a deleted or insolvent company → **rejected**;
- missing or failed data → no decision yet: the dashboard shows the reasons, fix them and resubmit.
- **Stripe already verified you:** an application with no decision yet is also **approved, Full** when the
  Stripe account you connected is a **live** account fully verified by Stripe (charges and payouts enabled,
  details submitted, nothing currently or past due) **and Stripe's verified company is the company of your
  application** (since 26.12.2026: the same legal name, country and — when Stripe has it — registration
  number; a mismatch is not approved and goes to GembaPay for review). This does not apply to high-risk accounts or to an
  application under review by a person, and it never overwrites a decision; a later sanctions match or a
  deleted company found by Gemba Verify still flags the account, and if Stripe later restricts the account,
  live payments are paused.

**The register or VIES cannot be reached.** If the official business register or the EU VAT service (VIES)
is down when you submit, the KYC page says so and offers **"Try again"** or **"Enter the details by hand"**
(the API answers with an error `register_unavailable` / `vies_unavailable` carrying `manualEntryAllowed: true`;
the same submission with `manualEntry: true` is accepted). This works only while the source is really
unreachable. Details typed by hand are **reviewed by a person** — such an application is never approved
automatically, neither by Gemba Verify nor through Stripe.

The decision is e-mailed to you (in the dashboard's language: English, Bulgarian or Spanish). A rejected
application can be corrected and submitted again **up to three times**; after the third rejection a person
reviews it and may return it to you for correction. High-risk accounts are always reviewed by a person, and
GembaPay can review or change any decision manually.

**Modes:**

| Mode | When | Live payments |
| --- | --- | --- |
| Test | always (test keys) | none — test payments only, no checks |
| Limited | company active in the register and not sanctioned; no legal representative has verified their identity yet (or no online register for the country and no approved register extract) | up to **€3,000 per calendar month** and **€100 per calendar day** |
| Full | one legal representative from the register (or from an approved register extract) has verified their identity | no limit |

In **Limited** mode both limits are enforced for every live payment: a payment that would take the
month's or the day's confirmed live volume **over** a limit is refused — `403` with
`"code": "monthly_limit_reached"` or `"code": "daily_limit_reached"` (see the
[API reference](api-reference.md#authentication-and-modes)). Reaching a limit exactly is allowed. The day
starts at 00:00 UTC, the month on the 1st (UTC). Amounts in other currencies are converted to euro; if the
rate is not available the payment is refused rather than allowed. Test payments never count. Both limits
are lifted as soon as a legal representative is verified.

Since 26.12.2026:

- **Open checkouts count.** While a live checkout is open (a card session, a PayPal order, a Tap to Pay sale
  or a subscription checkout), its amount is **held** and counts toward the limits on every path, so several
  open checkouts cannot together go over a limit. The hold ends when the payment is recorded, the payment
  request is no longer pending, or the checkout closes. In Limited mode a card checkout session stays open for
  about **60 minutes**. PayPal payments are checked again just before the money is captured.
- **Gross volume.** Refunded payments still count toward the limits.
- **Recorded, then reviewed.** A live payment completed by the provider that still lands over a limit is recorded
  like any other payment and is reviewed by GembaPay — it is never dropped.

**Subscriptions in Limited mode.** Every paid cycle (card or PayPal) counts toward the same limits, and
renewals are checked too (since 2026-12-07; GembaPay looks every 5 minutes and after every paid cycle):

- when the month's or the day's limit has been **reached**, or a renewal due within the next 3 hours
  **would exceed** one, the renewals stop: card subscriptions are paused at Stripe (the renewal invoice
  is voided — nothing is charged), PayPal subscriptions billed by GembaPay have the cycle moved to the
  reset, and older PayPal-billed subscriptions are suspended at PayPal;
- they resume automatically when the limit period resets (00:00 UTC for the day, the 1st of the month
  for the month) and the account is under the limits again — or at once when a legal representative is
  verified (Full mode);
- a renewal that was not charged sends **no** `subscription.payment` webhook, so your system does not
  extend the subscriber's access for it. No other event is sent either: there is no "paused" event, and
  `subscription.payment_failed` is **not** sent for it (that event means "failed, will be retried").
  The subscription keeps its status (`active`); in the dashboard's subscriber list it is marked
  `pausedByLimit: true` with `pausedByLimitUntil`.

**Account not allowed to take live payments.** Since 26.12.2026 live subscription renewals are paused not
only on suspension but whenever the account may not take live payments (not active, or KYC not or no longer
approved — e.g. after a sanctions match): renewals are not charged, open live checkouts are closed, and the
renewals resume when the account is approved again — the same rules as below (no events, status stays
`active`, `pausedByLimit: true` with `pausedByLimitUntil: null`).

**Suspended account.** When GembaPay suspends a merchant account, **all** payments stop — subscriptions
included (since 2026-12-07, in every mode). Every API key of the account (test and live) answers
`403 { "error": "Account suspended", "code": "merchant_suspended" }`; the hosted checkout of an open live
payment answers `403 merchant_unavailable` / `payment_unavailable`, and live payment links and plans
`409 link_unavailable:merchant_unavailable` / `merchant_unavailable`. The live subscriptions are paused exactly as at a reached limit
(card: paused at Stripe, the renewal invoice is voided; PayPal billed by GembaPay: the cycle is not charged;
older PayPal-billed subscriptions: suspended at PayPal), with no end date (`pausedByLimitUntil: null`), and
the same rules apply: no `subscription.payment`, no other event, the status stays `active`. When the
suspension is lifted they resume automatically (a Limited account's subscriptions are checked against the
limits again). Test-mode subscriptions are not affected.

**Changing your website after approval.** If you change the website address of an approved account, the
**new website** is reviewed by GembaPay (its content — e.g. no prohibited goods) — your company
verification is not repeated and the account keeps working. The API's domain binding follows the new
address at once.

**Ongoing checks.** Gemba Verify re-checks the official business register every month, and the
sanctions lists. If the person who confirmed the company is no longer registered as its legal
representative, or the company is no longer active, the confirmation is withdrawn in every GEMBA product
that relies on it and the account returns to **Limited** until a current legal representative confirms it
again. A confirmation is valid for 3 years from the identity check; the same person's confirmation can be
reused in other GEMBA products only for the same confirmed e-mail address. GembaPay takes it over when the
account's e-mail is **confirmed** (a 6-digit code was entered for it — at sign-up, as an e-mail login code,
or in the "Confirm your e-mail" banner): when you submit the KYC form (or confirm the e-mail later), GembaPay
asks Gemba Verify whether that address already has a valid identity check. If it has, the KYC page shows
**"Your identity is already verified with Gemba Verify (valid until …)"** — no new selfie. Otherwise the
normal identity check above runs, and its result is kept for the confirmed address. One e-mail address =
one account; an unconfirmed address is never used for this. If the account's e-mail changes, it is
unconfirmed until a new code is entered.

### Step 2: Connect Payment Methods

In your merchant dashboard:

1. **Stripe:** complete Stripe Connect onboarding (**Payment Settings → Stripe Payments → Connect Stripe**)
2. **PayPal:** complete PayPal onboarding (**Payment Settings → PayPal Payments → Connect PayPal**)
3. Enable the methods you want to offer.

If you disconnect GembaPay from inside your Stripe Dashboard, GembaPay is notified, marks Stripe as **not
connected** and stops offering it at checkout until you connect again.

Disconnecting Stripe in the GembaPay dashboard is refused while **live card subscriptions** still bill your
customers (`409 stripe_subscriptions_active`): cancel them in Subscriptions (they end at the end of the paid
period) or wait until they have ended. Refunds of earlier Stripe payments keep working after a disconnect.

At least one connected **and** enabled method is required — **also in test mode**. Without one,
`POST /api/merchant/payment-request` answers `400` with `"code": "NO_PAYMENT_METHOD"`.

**Apple Pay, Google Pay and Link** come with Stripe — there is nothing to set up. The Stripe
checkout page shows the **Apple Pay** button in Safari (iPhone, iPad, Mac) and the **Google Pay**
button in Chrome and on Android, but only to customers who have a card saved in that wallet;
everyone else sees the card form. If Stripe recognises the customer as a **Link** user, it opens
Link first — the customer taps **Pay without Link** to use Apple Pay or Google Pay instead.
Your dashboard shows which one was used, e.g. `stripe · Google Pay`.

**Revolut Pay** (since 2026-12-15) is offered on the Stripe checkout next to the card for one-off payments —
also nothing to set up: GembaPay switches it on for your Stripe account. The customer picks *Revolut Pay*,
confirms in the Revolut app and the money settles to you like a card payment (same fee). It appears only for
currencies Revolut Pay supports (EUR among them); otherwise the checkout shows the card alone. Subscriptions stay
card-only. The method is reported as `revolut_pay`.

**Bancontact, EPS and BLIK** (since 2026-12-22) — the local bank payments of Belgium, Austria and Poland — are offered the
same way, with nothing to set up: Bancontact and EPS for payments in **EUR**, BLIK for payments in **PLN** (the only currency
each of them takes). The customer picks the method, approves in their bank (BLIK: a 6-digit code from the bank app) and
returns to GembaPay's result page; the money settles to you like a card payment. Stripe shows each one to the customers it fits
(e.g. BLIK when the checkout is in PLN — a customer in Poland sees PLN). One-off payments only. Reported as `bancontact`,
`eps` and `blik`; refunds work as for a card.

### Step 3: Generate API Keys

1. Go to **API Keys** and create a key — **Test** (`gembapay_test_…`) or **Live** (`gembapay_live_…`).
2. Copy and store it securely (it is shown only once). Keep it on your server — never in a browser
   or mobile app.
3. If you will refund, create payment links or manage subscriptions from code, give the key the
   matching permission (API Keys → Permissions): `refunds:write`, `payment_links:write`,
   `subscriptions:write` (create a plan, start a subscription, re-price a plan, cancel a subscriber) or
   `subscriptions:change_plan` (change a subscriber's plan).

### Step 4: Set Up Webhooks

Dashboard → **Webhooks** (one page for everything, since 27.12.2026): enter your public `https://` endpoint, press
**Save address** and copy the secret GembaPay shows once; then switch on the events you handle and press **Save events**.
See [webhooks.md](webhooks.md#setup).

---

## Integration Methods

| Method | Best For | Complexity |
|--------|----------|------------|
| Payment Links | Sellers with no website or store | None (no-code) |
| Subscriptions | Recurring / membership billing | None (no-code) |
| REST API + redirect to the hosted checkout | Custom applications | Low–Medium |
| npm SDK (`gembapay`) | Node.js backends | Low |
| PHP SDK (`gembapay/gembapay-php`) | PHP / Laravel backends | Low |
| WordPress Plugin | WooCommerce stores | Low |
| Tap to Pay (GembaPay Tap app) | In-person card payments on an Android phone — see [Tap to Pay](tap-to-pay.md) | None (no-code) |

The checkout is always the hosted page at `payment.gembapay.com`, opened by redirect or in a new tab —
it cannot be embedded in an iframe (see [Checkout and redirect](#checkout-and-redirect)).

---

## Payment Links (No-Code)

If you do not have a website or online store, you can accept payments without writing any code. Create a Payment Link in the Merchant Dashboard and share it — no API key or integration required.

### Create and Share

1. Go to **Dashboard → Payment Links → New**
2. Set the currency and description, and either set a fixed amount or **leave the amount empty so the payer chooses how much to pay** ("pay what you want", ideal for donations)
3. Choose which payment methods to offer (from the ones you have enabled)
4. Choose **single-use** (one-off) or **multi-use** (reusable, e.g. for donations)
5. *(Optional)* Set an expiry, a maximum number of uses, or a total-amount limit
6. Choose which customer details to collect — Name, Email, Phone, Note — each **Off / Optional / Required**, or none at all (e.g. for donations)
7. Pick **Test** or **Live** mode (Live requires approved KYC; in Limited mode no new live links once the monthly or daily limit is reached)
8. Save — you get a shareable URL and a QR code

The link is hosted at `https://payment.gembapay.com/link/<token>`. Share the URL or print the QR code; the customer opens it, fills in any required details, and pays with any enabled method. Funds settle directly to you, and you can track status and usage in the dashboard.

### Single-Use vs Multi-Use

| Type | Behavior | Typical use |
|------|----------|-------------|
| Single-use | Closes automatically after one successful payment | One-off invoice for a product or service |
| Multi-use | Stays open; many people can pay; optional max-uses and max-total limits | Donations, recurring collection, tip jar |

**Amounts and limits** (since 26.12.2026). A single payment can be at most **1,000,000 EUR or its equivalent** —
for a fixed amount this is checked when you create the link, for an open amount when the payer pays. A
total-amount limit counts the payment being made: with a limit of 100 and 90 collected, a payer can pay at most 10
(the page tells them), and a fixed-amount link closes as soon as its next payment would go past the limit.
A single-use link is reserved for the payer who started paying for about 35 minutes; others see it as busy until
then.

**Extra payments are refunded automatically.** If a payment arrives that the link cannot take — a second payment on
a single-use link that was already paid, or a payment past a multi-use link's limit — it is not counted as a sale.
When it was paid by card or PayPal, GembaPay refunds it to the payer in full at once and e-mails you that it was
refunded automatically (your server gets a `payment.refunded` webhook). Only if the refund cannot be made are you
asked to refund it from the dashboard.

Developers can create and manage links from their own systems with an API key — see [Payment links](api-reference.md#payment-links).

---

## Subscriptions (Recurring Billing)

Charge your customers automatically on a recurring schedule — for memberships, SaaS plans, or any service billed per period. You create plans in the dashboard or **with your API key**, then share a hosted subscribe link or paste an embeddable button on your own website.

Each cycle is charged automatically, without the customer approving each charge:

- **Card (Stripe)** — Stripe's own subscription engine (**Stripe Billing**) stores the mandate, charges each cycle and retries failed payments.
- **PayPal** — **GembaPay's billing engine** charges the customer's PayPal, which the customer saved **with you (on your PayPal account)** when subscribing. A trial saves the PayPal without charging; the first charge is at the end of the trial. As on card, the free trial is granted **once per e-mail address per plan** (since 2026-12-07 for PayPal too): an e-mail that has already subscribed to the plan, with either method, pays the first cycle at once. A failed cycle is retried after **1, 3 and 5 days**; after that the subscription is canceled and the saved PayPal removed. Every cycle is locked before it is charged, so it is never charged twice.

The platform fee for subscriptions (Stripe or PayPal) is **1% per billing cycle, with no fixed part**, taken at source on every cycle — Stripe's application fee, PayPal's platform fee. (One-off payments: 1% + €0.20.) PayPal is offered on a plan only once you have connected PayPal with the permission to save payment methods (the dashboard asks you to reconnect otherwise).

### Create a Plan

Plans are created on the **Subscriptions** page of the merchant dashboard or **programmatically via the API** — `POST /api/subscriptions` with your merchant API key (the key needs the `subscriptions:write` permission). Provide the plan **name** (e.g. Basic, Pro, Ultimate), **price** and **currency**, **billing interval** (every N days, weeks, months or years), the methods to accept (**Stripe**, **PayPal**, or both), and optional free **trial days**. The response includes the plan’s hosted **subscribe link** and an **embeddable button**. See [Create a Plan](api-reference.md#create-a-plan) for the full request and response.

Pass an `externalRef` to make creation **idempotent** — re-running your provisioning code returns the existing plan instead of creating a duplicate. With an API key you can create and list plans, start subscriptions, re-price plans, cancel and move subscribers (writing needs `subscriptions:write`, moving a subscriber `subscriptions:change_plan`); archiving a plan and the subscriber list / metrics are in the dashboard (see the [table](api-reference.md#what-works-with-an-api-key)).

### Share or Embed

- **Subscribe link** — share the plan's `subscribeUrl` (`https://payment.gembapay.com/sub/<token>`) directly (email, chat, social).
- **Embeddable button** — use the button snippet returned by the API and paste it onto your own website. Clicking it opens the GembaPay-hosted subscribe page.

On the subscribe page the customer enters their email, chooses a method, and pays the first cycle. The auto-recurring subscription then begins immediately.

> **First-charge discounts are Stripe-only.** If you start a subscription with a first-charge discount, the customer must pay via **Stripe**; a PayPal subscribe carrying a discount is rejected rather than silently charged full price.

### Subscription Lifecycle

```
Customer clicks subscribe link / button
        │
        ▼
Enters email, pays first cycle (Stripe or PayPal)
        │
        ▼
Subscription ACTIVE — charged each cycle (Stripe Billing / GembaPay for PayPal)
        │
        ├──► each paid cycle  → recorded in Transactions + subscription.payment webhook
        ├──► failed cycle     → subscription.payment_failed, retried (PayPal: after 1, 3, 5 days)
        ├──► Limited mode, limit reached → renewals paused, no webhook, resume on the reset / on Full
        │
        ▼
Customer cancels via Manage page (cancel-at-period-end)
        │   → subscription.cancel_scheduled (opt-in webhook)
        ▼
Active until end of paid period, then STOPS
```

### Changing Plans

You can move one subscriber to another plan of the same currency and interval — from the dashboard
or with an API key that has `subscriptions:change_plan`. A cheaper plan applies at the next renewal. A
dearer plan is **never charged without the customer's consent** (since 26.12.2026): the customer gets an
e-mail with a consent link, the subscription keeps its price until they accept, and on acceptance the plan
moves at once after the prorated difference is paid. See
[Change a subscriber's plan](api-reference.md#change-a-subscribers-plan-updowngrade). The customer
cannot switch plans themselves; they cancel and subscribe again. To change the price of a plan, use
[Re-price a plan](api-reference.md#re-price-a-plan): new subscribers pay the new price; for existing ones a
lower price applies from their next renewal, a higher one only after each customer accepts it (by the same
consent e-mail) — see [Price increases need the customer's consent](api-reference.md#price-increases-need-the-customers-consent).

### How Customers Cancel

Cancellation is **self-service** — no customer account or password. Each merchant has a **Manage page**:

1. The customer opens the merchant's Manage page and enters their **email address**
2. They receive a **6-digit code by email**
3. They enter the code and see the subscription(s) they hold **with that merchant**
4. They cancel

A code is sent only to an address that has a **live** subscription with you that really started (active, in a
trial, past due or canceled). To try the Manage page with **test** subscriptions, use your own account or company
e-mail address — other addresses with only test subscriptions get no code. The page answers the same way in
every case, so it does not reveal who your subscribers are.

Cancellation is **cancel-at-period-end**: the subscription stays active until the end of the period already paid for, then stops — **no refund** for the current period. The Manage page is **merchant-scoped**: the manage link carries the merchant's token, so the same email used at different merchants only ever shows that merchant's subscriptions. Identity is proven by the 6-digit email code.

### Fees and Records

- GembaPay's platform fee for subscriptions (Stripe or PayPal) is **1% per billing cycle, no fixed part** (one-off payments: 1% + €0.20). It is collected on every billing cycle, automatically, as a Stripe application fee or a PayPal platform fee.
- A billing cycle can be refunded from the dashboard in the plan's currency — card cycles through the cycle's Stripe invoice payment, PayPal cycles including renewals of older subscriptions billed by PayPal itself. Refunds made directly in your Stripe or PayPal account are recognised too.
- Each successful billing cycle is recorded in the merchant's **Transactions** and fires the merchant's **`subscription.payment`** webhook. Subscriptions use dedicated `subscription.*` events with a flat payload (no `orderId`), **not** `payment.completed` — see [Webhooks](webhooks.md#subscription-events).

### For Developers

Plans are created with your API key or in the dashboard; the hosted subscribe and manage pages use public endpoints. See the [Subscriptions API endpoints](api-reference.md#subscriptions) and which of them accept an API key.

---

## API Integration

### Basic Payment Flow

```
1. Customer ready to pay
       │
       ▼
2. Your server creates payment request (POST /api/merchant/payment-request)
       │
       ▼
3. Redirect customer to paymentUrl
       │
       ▼
4. Customer selects payment method (card or PayPal) and pays
       │
       ▼
5. Customer sees GembaPay's confirmation page (no automatic return to your site)
       │
       ▼
6. GembaPay sends the payment.completed webhook to your server
   (and/or your server checks GET /api/merchant/payment-status/:orderId)
       │
       ▼
7. You fulfill the order
```

### Create Payment Request

```bash
curl -X POST https://api.gembapay.com/api/merchant/payment-request \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "amount": 49.99,
    "currency": "EUR",
    "orderId": "ORDER-12345",
    "description": "Premium Subscription"
  }'
```

**Response:**
```json
{
  "success": true,
  "orderId": "ORDER-12345",
  "shortRef": "GP-7K2M9QXA",
  "paymentUrl": "https://payment.gembapay.com/checkout/3f9c1e7a-2b4d-4c8e-9f10-a2b3c4d5e6f7",
  "amountUsd": "54.69",
  "amountOriginal": 49.99,
  "currencyOriginal": "EUR",
  "exchangeRate": 0.914,
  "allowedMethods": ["stripe", "paypal"],
  "expiresAt": "2026-01-25T12:00:00.000Z"
}
```

`exchangeRate` is units of the order currency per 1 USD (`amountUsd = amountOriginal / exchangeRate`).
`allowedMethods` lists what the checkout will offer. Only `orderId`, `amount`, `currency`, `description`,
`expiresInMinutes` and `metadata` are read. `metadata` (optional) is your own key/value data — e.g. a partner
code and its commission — stored with the order, passed to Stripe and PayPal, returned in the API and in
webhooks (`payment.metadata`) and used for the [partner statements](partner-statements.md); rules in the
[API reference](api-reference.md#metadata). Without `currency` the request is in **EUR** (since 2026-12-07; before that the
default was USD — if your integration relied on it, send `"currency": "USD"` explicitly).

**Amount decimals.** Send at most the decimals the currency allows — 2 (EUR, USD …), none for whole-unit currencies
(JPY, ISK …), none for HUF/TWD when PayPal may charge the amount. More is refused with `400` and
`"code": "too_many_decimals"` (since 26.12.2026); round on your side. Details:
[Amount decimals](api-reference.md#amount-decimals).

**Payment reference.** `shortRef` (since 27.12.2026) is a short reference for people, e.g. `GP-7K2M9QXA`: the customer
sees it on the receipt and can quote it to you; it is in your dashboard transactions (searchable) and in the payment
webhooks as `payment.shortRef`. Keep using `orderId` as the id of the order.

**Expiry.** The request can be paid for 24 hours. Send `expiresInMinutes` (whole number, 5 … 1440) to
make it shorter, for example while you hold tickets or stock:

```bash
curl -X POST https://api.gembapay.com/api/merchant/payment-request \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "amount": 25.00,
    "currency": "EUR",
    "orderId": "TICKET-1001",
    "description": "2 tickets",
    "expiresInMinutes": 30
  }'
```

After `expiresAt` the checkout says that the time is up and the request can no longer be paid. See
[Expiry](api-reference.md#expiry) for the details.

### Checkout and redirect

Send the customer to the `paymentUrl`:

> **Important:** Always use the `paymentUrl` returned by the API — never construct the checkout URL yourself from your orderId. It contains an unguessable token.

```javascript
// Frontend JavaScript
window.location.href = paymentRequest.paymentUrl;
```

Or open in a new window:

```javascript
window.open(paymentRequest.paymentUrl, '_blank');
```

The checkout opens in the customer's browser language (English, Bulgarian or Spanish) and device theme. To fix
them, append `lang=en|bg|es` and/or `theme=light|dark` to the `paymentUrl` query. Error messages are shown in the
same language, and amounts are written the local way (`€12.50` in English, `12,50 €` in Bulgarian and Spanish).
The checkout is built to WCAG 2.1 AA: it works by keyboard, fields and errors are announced to screen readers,
focus is visible, contrast holds in both themes, and reduced motion is respected (the card and PayPal steps themselves
are Stripe's and PayPal's pages).

**After paying, the customer stays on GembaPay.** They land on `payment.gembapay.com/success/…`,
which shows the customer the result; there is no return URL and no automatic redirect back to your site.
This page is for the customer only — it is **not** proof of payment for your shop: mark an order paid only
from the `payment.completed` webhook (or `payment-status` from your server).
Opening the checkout in a new tab while your own page waits for the result (your backend polling
`payment-status` or receiving the webhook) gives the smoothest experience.

**No iframe.** The checkout is sent with `X-Frame-Options: SAMEORIGIN`, so it cannot be embedded in
your page. Use a redirect or a new tab.

**One order, one payment.** The checkout lets an order be paid only once: at most one open card session and one PayPal
order at a time, and a PayPal payment is not taken when the card page has already been paid (or the other way round). A
second payment that still gets through is refunded to the customer in full automatically and does not count as a payment
of the order (GembaPay's fee is not returned). Details:
[An order is paid only once](api-reference.md#checkout-redirect-and-what-happens-after-payment).

### Handle Webhook

```javascript
// Express.js example
const crypto = require('crypto');

// Verify X-GembaPay-Signature-V2 (timestamped — rejects replays) over the RAW body (express.raw).
// Every event — Stripe and PayPal alike — carries it. See docs/webhooks.md for the full contract.
const TOLERANCE_SEC = 300;

function verifyGembaPay(rawBody, header, secret) {
  if (!header) return false;
  const parts = header.split(',').map((p) => p.trim());
  const t = Number((parts.find((p) => p.startsWith('t=')) || '').slice(2));
  const sigs = parts.filter((p) => p.startsWith('v1=')).map((p) => p.slice(3));
  if (!t || !sigs.length || Math.abs(Date.now() / 1000 - t) > TOLERANCE_SEC) return false;
  const expected = crypto.createHmac('sha256', secret).update(`${t}.${rawBody}`).digest('hex');
  return sigs.some((s) => s.length === expected.length &&
    crypto.timingSafeEqual(Buffer.from(s), Buffer.from(expected)));
}

app.post('/webhooks/gembapay',
  express.raw({ type: 'application/json' }),
  (req, res) => {
    if (!verifyGembaPay(req.body.toString('utf8'), req.get('X-GembaPay-Signature-V2'), process.env.GEMBAPAY_WEBHOOK_SECRET)) {
      return res.status(401).send('Invalid signature');
    }

    const evt = JSON.parse(req.body.toString('utf8'));
    if (evt.test) return res.status(200).send('OK');          // dashboard "Send test"
    if (evt.event === 'payment.completed') {
      // evt.payment.paymentProvider: 'stripe' or 'paypal'
      // Ship only what was paid: compare with YOUR stored order before fulfilling —
      // the mode too (evt.testMode true = a test payment, never for a live order).
      const order = findOrder(evt.payment.orderId);
      if (order && evt.testMode === order.isTest && Number(evt.payment.amountOriginal) === Number(order.amount)
          && evt.payment.currencyOriginal === order.currency) {
        fulfillOrder(evt.payment.orderId, evt.payment);       // once per orderId / eventId
      }
    } else if (evt.event === 'subscription.payment') {
      recordSubscriptionCycle(evt);                           // flat payload, no orderId; use eventId
    }
    res.status(200).send('OK');
  });
```

### Check Payment Status

For additional verification, check payment status from your backend (API key, scoped to your account):

```bash
curl -H "Authorization: Bearer $GEMBAPAY_API_KEY" https://api.gembapay.com/api/merchant/payment-status/ORDER-12345
```

```json
{ "success": true, "orderId": "ORDER-12345", "status": "completed", "amountUsd": "54.69",
  "completedAt": "2026-11-30T07:03:10.000Z", "isTestMode": false }
```

`status` is `pending`, `completed`, `expired` or `refunded`. The response may also carry `network` — a legacy
field; for card and PayPal orders it holds a fixed placeholder, so ignore it. For the full record — the provider
payment id (`payment.txHash`), how the customer paid (`payment.paymentMethod`) and the provider of the payment
(`payment.provider`: `stripe` or `paypal`) — use `GET /api/merchant/payment/:orderId`. Decide card vs. PayPal
from `payment.provider`, never from the order-level `network`.

---

## Code Examples

### Node.js

```javascript
const axios = require('axios');

const GEMBAPAY_API_KEY = process.env.GEMBAPAY_API_KEY;
const GEMBAPAY_API_URL = 'https://api.gembapay.com';

async function createPayment(amount, currency, orderId, description) {
  const response = await axios.post(
    `${GEMBAPAY_API_URL}/api/merchant/payment-request`,
    {
      amount,
      currency,
      orderId,
      description
    },
    {
      headers: {
        'Authorization': `Bearer ${GEMBAPAY_API_KEY}`,
        'Content-Type': 'application/json'
      }
    }
  );
  
  return response.data;
}

// Usage
const payment = await createPayment(99.99, 'EUR', 'ORDER-001', 'Product Purchase');
console.log('Redirect to:', payment.paymentUrl);
console.log('Allowed methods:', payment.allowedMethods);
```

### Python

```python
import requests
import os

GEMBAPAY_API_KEY = os.environ['GEMBAPAY_API_KEY']
GEMBAPAY_API_URL = 'https://api.gembapay.com'

def create_payment(amount, currency, order_id, description):
    response = requests.post(
        f'{GEMBAPAY_API_URL}/api/merchant/payment-request',
        json={
            'amount': amount,
            'currency': currency,
            'orderId': order_id,
            'description': description
        },
        headers={
            'Authorization': f'Bearer {GEMBAPAY_API_KEY}',
            'Content-Type': 'application/json'
        }
    )
    
    return response.json()

# Usage
payment = create_payment(99.99, 'EUR', 'ORDER-001', 'Product Purchase')
print(f"Redirect to: {payment['paymentUrl']}")
print(f"Allowed methods: {payment['allowedMethods']}")
```

### PHP

```php
<?php
$apiKey = getenv('GEMBAPAY_API_KEY');
$apiUrl = 'https://api.gembapay.com';

function createPayment($amount, $currency, $orderId, $description) {
    global $apiKey, $apiUrl;
    
    $ch = curl_init();
    
    curl_setopt_array($ch, [
        CURLOPT_URL => "$apiUrl/api/merchant/payment-request",
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer $apiKey",
            "Content-Type: application/json"
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => $amount,
            'currency' => $currency,
            'orderId' => $orderId,
            'description' => $description
        ])
    ]);
    
    $response = curl_exec($ch);
    curl_close($ch);
    
    return json_decode($response, true);
}

// Usage
$payment = createPayment(99.99, 'EUR', 'ORDER-001', 'Product Purchase');
echo "Redirect to: " . $payment['paymentUrl'] . "\n";
echo "Allowed methods: " . implode(', ', $payment['allowedMethods']) . "\n";
```

### React Frontend

```javascript
import { useState } from 'react';

function CheckoutButton({ product }) {
  const [loading, setLoading] = useState(false);
  const [currency, setCurrency] = useState('EUR');
  
  const currencies = ['USD', 'EUR', 'GBP', 'JPY', 'CAD', 'AUD'];
  
  const handleCheckout = async () => {
    setLoading(true);
    
    try {
      const response = await fetch('/api/create-payment', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        // Only the product and the wanted currency. Never send the price from the browser:
        // your server looks it up in its own catalogue and creates the payment request with it.
        body: JSON.stringify({ productId: product.id, currency })
      });
      
      const data = await response.json();
      
      if (data.success) {
        // Redirect to GembaPay unified checkout
        // Customer chooses Stripe or PayPal there
        window.location.href = data.paymentUrl;
      }
    } catch (error) {
      console.error('Payment error:', error);
    } finally {
      setLoading(false);
    }
  };
  
  return (
    <div className="checkout-container">
      <select 
        value={currency} 
        onChange={(e) => setCurrency(e.target.value)}
        className="currency-select"
      >
        {currencies.map(c => (
          <option key={c} value={c}>{c}</option>
        ))}
      </select>
      
      <button 
        onClick={handleCheckout} 
        disabled={loading}
        className="checkout-button"
      >
        {loading ? 'Processing...' : 'Proceed to Payment'}
      </button>
      
      <p className="payment-methods">
        Accepts: Cards • PayPal
      </p>
    </div>
  );
}
```

---

## WordPress Integration

For WooCommerce stores, use the GembaPay WordPress plugin.

See [WordPress Plugin Documentation](wordpress-plugin.md) for installation and configuration.

**Quick Install:**
1. Plugins → Add New → search "Ivanov Payment Gateway with GembaPay", or upload the ZIP from
   https://gembapay.com/ivanov-payment-gateway-with-gembapay-1.6.7.zip
2. Activate, then WooCommerce → Settings → Payments → GembaPay: API key + webhook secret
3. Copy the plugin's webhook URL into the GembaPay dashboard (Webhooks → Endpoint and secret)

---

## Testing

### Test Environment

Use a test API key (`gembapay_test_…`) during development. Test keys work before KYC approval, but
the account still needs a connected and enabled Stripe or PayPal method (otherwise
`400 NO_PAYMENT_METHOD`). Test payments run in Stripe test mode and the PayPal sandbox and have
`testMode: true` in webhooks and `isTestMode: true` in the API.

An `orderId` is unique across test and live in your account — use different ids (e.g. a `TEST-`
prefix) so a later live order does not collide with `409`.

### Test Cards and Accounts

- Stripe: `4242 4242 4242 4242` (success), `4000 0000 0000 0002` (declined → `payment.failed`),
  `4000 0000 0000 0259` (success, then a dispute → `dispute.created`); any future expiry date and any CVC.
- PayPal: a PayPal sandbox buyer account.
- Dashboard → Webhooks → **Send test** delivers a sample of an event to your URL (`"test": true`).

### Test Checklist

- [ ] Payment request creation
- [ ] Customer redirect to payment page
- [ ] Stripe payment completion
- [ ] PayPal payment completion
- [ ] Webhook receipt and verification
- [ ] Order fulfillment
- [ ] Error handling

---

## Going Live

### Pre-Launch Checklist

- [ ] KYC verification approved (live keys answer `403 kyc_required` before that); in Limited mode, a legal representative verified to lift the €3,000/month and €100/day limits
- [ ] Stripe and/or PayPal connected and enabled
- [ ] Live API key generated (with the permissions you need)
- [ ] Update webhook URL to production
- [ ] Test with small real payments
- [ ] Review Terms of Service compliance

### Switch to Production

1. Replace test API key with production key
2. Verify webhook URL points to production server
3. Verify webhook signatures with production secret
4. Monitor first transactions in dashboard

---

## Support

For technical support:
- Developer page: https://gembapay.com/developers
- Documentation: https://gembapay.com/docs
- Contact: https://gembapay.com/contact

---

## Related Documentation

- [API Reference](api-reference.md)
- [Webhooks](webhooks.md)
- [WordPress Plugin](wordpress-plugin.md)
