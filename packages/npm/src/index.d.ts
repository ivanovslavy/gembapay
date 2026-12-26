declare module 'gembapay' {
  export interface GembaPayOptions {
    /** API key (gembapay_test_... or gembapay_live_...) */
    apiKey: string;
    /** Webhook signing secret */
    webhookSecret?: string;
    /** Custom base URL — must be https:// (http:// only for localhost) */
    baseUrl?: string;
    /** Request timeout in ms (default: 30000) */
    timeout?: number;
  }

  /** @deprecated — not offered to merchants */ export interface SplitRecipient { address: string; bps: number; }
  /** @deprecated — not offered to merchants */ export interface PayoutChallenge { id: string; token: string; signUrl: string; label: string | null; expectedAddress: string | null; expiresAt: string; }
  /** @deprecated — not offered to merchants */ export interface PayoutAddress { id: string; address: string; chainId: number | null; kind: 'eoa' | 'contract'; label: string | null; verifiedAt: string; revokedAt: string | null; }
  /** @deprecated — not offered to merchants */ export interface PayoutTemplate { domain: { name: string; version: string }; types: Record<string, { name: string; type: string }[]>; primaryType: string; message: { statement: string }; fill: string[]; maxAgeSeconds: number; supportedChainIds: number[]; }
  /** @deprecated — not offered to merchants */ export interface RegisterPayoutAddressParams { address: string; chainId: number; issuedAt: number; signature: string; label?: string; }

  export interface CreatePaymentParams {
    /** Your unique order identifier */
    orderId: string;
    /** Payment amount (> 0, max 1,000,000; whole units for JPY, KRW, VND, CLP, PYG, ISK, UGX) */
    amount: number | string;
    /** ISO 4217 code — 70 supported (default: 'EUR' since 1.7.2; was 'USD') */
    currency?: string;
    /** Shown on the checkout */
    description?: string;
    /** How long the request can be paid: whole minutes, 5 … 1440 (default 1440 = 24 h) */
    expiresInMinutes?: number;
    /** Your own data (since 1.8.0): ≤ 20 keys [A-Za-z0-9_]{1,40}; string (≤ 500) / number / boolean values, stored as strings.
     *  Sent to Stripe (metadata) and PayPal (custom_id), returned in getPayment() and webhooks (payment.metadata). */
    metadata?: Record<string, string | number | boolean>;
    /** @deprecated — not offered to merchants; ignored for card and PayPal payments. */
    splits?: SplitRecipient[];
  }

  /** Metadata as GembaPay stores and returns it — every value a string. */
  export type Metadata = Record<string, string>;

  export type PaymentRequestStatus = 'pending' | 'completed' | 'expired' | 'refunded' | (string & {});

  export interface PaymentResponse {
    success: true;
    orderId: string;
    /** Short payment reference for people: 'GP-' + 8 characters from 23456789ABCDEFGHJKMNPQRSTUVWXYZ, e.g. 'GP-7K2M9QXA'
     *  (since API 2026-12-27). Shown on the customer's receipt; orderId stays the id of the order. */
    shortRef?: string;
    /** Send the customer here as-is (redirect or new tab; it cannot be framed) */
    paymentUrl: string;
    /** Decimal string, e.g. "13.68" */
    amountUsd: string;
    amountOriginal: number;
    currencyOriginal: string;
    /** Units of currencyOriginal per 1 USD (amountUsd = amountOriginal / exchangeRate) */
    exchangeRate: number;
    allowedMethods: ('stripe' | 'paypal' | (string & {}))[];
    /** Creation + expiresInMinutes (24 h by default) */
    expiresAt: string;
    /** The metadata as stored, or null */
    metadata: Metadata | null;
  }

  export interface PaymentStatus {
    success: true;
    orderId: string;
    status: PaymentRequestStatus;
    amountUsd: string;
    /** Legacy field — a fixed placeholder for card / PayPal orders, NOT the provider (use getPayment() → payment.provider) */
    network: string | null;
    completedAt: string | null;
    isTestMode: boolean;
  }

  /** The provider of a completed payment (Order.payment.provider) */
  export type PaymentProvider = 'stripe' | 'paypal' | 'crypto' | 'gembapayeuro' | (string & {});

  export interface Order {
    orderId: string;
    /** Short payment reference the customer sees, e.g. 'GP-7K2M9QXA' (since API 2026-12-27) */
    shortRef?: string | null;
    status: PaymentRequestStatus;
    amountUsd: string;
    amountOriginal: string | null;
    /** Always 'USD' (accounting currency); see currencyOriginal */
    currency: string;
    currencyOriginal: string | null;
    description: string | null;
    /** Only for payment-link checkouts */
    customerEmail: string | null;
    /** Your metadata from the payment request; for a payment-link checkout the link's checkout data */
    metadata: Metadata | null;
    network: string | null;
    paymentMode: string | null;
    merchantAddress: string | null;
    isTestMode: boolean;
    createdAt: string;
    completedAt: string | null;
    expiresAt: string | null;
    payment: null | {
      /** Provider payment id: Stripe pi_… or PayPal capture id */
      txHash: string;
      /** "0" for card and PayPal */
      blockNumber: string | null;
      status: string;
      paymentMethod: PaymentMethod | null;
      /** Since 1.9.3 (API 2026-12-17): 'stripe' or 'paypal'. null for older payments. */
      network: string | null;
      /** Since 1.9.3 (API 2026-12-17): how the payment was made. Decide card vs. PayPal from this, never from the order-level `network`. */
      provider: PaymentProvider | null;
      confirmedAt: string;
    };
  }

  /** Stripe may add other values over time - treat unknown ones like 'card'. */
  /** 'card_present' = an in-person Tap to Pay sale (a phone wallet shows as 'apple_pay' / 'google_pay'). */
  export type PaymentMethod = 'card' | 'apple_pay' | 'google_pay' | 'link' | 'revolut_pay' | 'bancontact' | 'eps' | 'blik' | 'card_present' | (string & {});

  /** The 14 webhook events (docs/webhooks.md). payment.completed is always on; the others are switched on in the dashboard. */
  export type WebhookEventType =
    | 'payment.completed' | 'payment.refunded' | 'payment.refund_failed' | 'payment.failed' | 'payment.expired'
    | 'dispute.created' | 'dispute.closed'
    | 'subscription.activated' | 'subscription.payment' | 'subscription.payment_failed' | 'subscription.canceled'
    | 'subscription.plan_changed' | 'subscription.plan_change_scheduled' | 'subscription.cancel_scheduled';

  /** Fields every webhook carries. */
  interface WebhookEnvelope {
    /** Unique per event — use it as your idempotency key. */
    eventId: string;
    /** true for test-mode payments (test key, test cards, PayPal sandbox) */
    testMode?: boolean;
    /** true only for dashboard "Send test" samples — never act on them */
    test?: boolean;
    timestamp: string;
  }

  export interface PaymentCompletedEvent extends WebhookEnvelope {
    event: 'payment.completed';
    payment: {
      /** GembaPay's id of this payment — for card and PayPal payments since 2026-12-08 */
      id: string;
      orderId: string;
      /** Short payment reference the customer sees, e.g. 'GP-7K2M9QXA' (since API 2026-12-27; additive — orderId stays the id). null when the payment has no payment request (e.g. a subscription renewal). */
      shortRef?: string | null;
      amount: number;
      currency: string;
      amountOriginal?: number | null;
      currencyOriginal?: string | null;
      /**
       * The amount actually CHARGED (since API 2026-12-26), present only when it was charged in the order currency
       * (currencyPaid === currencyOriginal). Absent when the provider charged another currency (PayPal takes RON, TRY …
       * in EUR) — then amount/currency are that charge. Compare it with your order total only in the same currency.
       */
      amountPaid?: number;
      currencyPaid?: string;
      usdAmount: number;
      exchangeRate?: number | null;
      status: 'completed';
      /** Provider payment id: Stripe PaymentIntent (pi_…) or PayPal capture id */
      txHash: string;
      network: string;
      paymentProvider: 'stripe' | 'paypal' | string;
      /** How the customer paid. null for PayPal and payments recorded before 2026-10-21. */
      paymentMethod: PaymentMethod | null;
      /** Payer email when the provider reports it, else 'stripe-customer' / 'paypal-customer' */
      customerAddress?: string;
      /** PayPal only (= amount) */
      tokenAmount?: number;
      /** The metadata of the payment request, or null */
      metadata?: Metadata | null;
      timestamp?: string;
    };
  }

  export interface PartnerStatementLine {
    type: 'sale' | 'refund';
    id: string;
    /** ISO 8601 (UTC) */
    date: string;
    orderId: string;
    provider: 'stripe' | 'paypal' | 'crypto' | (string & {});
    rail: 'fiat' | 'crypto';
    currency: string;
    /** Negative for refunds */
    amount: number;
    /** partnerFeeAmount of a card or PayPal payment; negative for refunds */
    commission: number;
    feePercent: string | null;
    ticketCount: string | null;
    eventId: string | null;
    source: string | null;
    note: null | 'fiat_only' | 'legacy_refund';
  }

  export interface PartnerStatementTotals {
    currency: string;
    sales: number;
    refunds: number;
    gross: number;
    refundedAmount: number;
    netAmount: number;
    commission: number;
    refundedCommission: number;
    netCommission: number;
  }

  export interface PartnerStatement {
    /** 'YYYY-MM' (UTC) */
    month: string;
    mode: 'live' | 'test';
    partnerRef: string | null;
    generatedAt: string;
    partners: { partnerRef: string; lines: PartnerStatementLine[]; totals: PartnerStatementTotals[] }[];
    totals: PartnerStatementTotals[];
  }

  /** Why a refund is not done (since API 2026-12-26); null while succeeded or pending. Unknown future values are possible. */
  export type RefundFailureCode =
    | 'provider_auth_error' | 'provider_not_configured' | 'provider_unavailable' | 'provider_declined'
    | 'provider_reported_failure' | 'not_confirmed_in_time' | 'refund_unavailable' | 'provider_error' | (string & {});

  export interface Refund {
    id: string;
    orderId: string;
    amount: number;
    /** The currency the customer was charged in (the refund is always in it) — may differ from the order currency */
    currency: string;
    status: 'succeeded' | 'pending' | 'failed';
    reason: string | null;
    /** 'system': GembaPay refunded it on its own — an extra payment a payment link could not take (since 26.12.2026) */
    source: 'api' | 'dashboard' | 'provider' | 'system';
    provider: 'stripe' | 'paypal';
    providerRefundId: string | null;
    failureCode: RefundFailureCode | null;
    /** A fixed English text for failureCode (pending: what it waits for); never the provider's raw message */
    failureReason: string | null;
    /** The provider's own reason code when it is a plain identifier (Stripe expired_or_canceled_card, PayPal REFUND_AMOUNT_EXCEEDED) */
    providerFailureCode: string | null;
    testMode: boolean;
    createdAt: string;
  }

  interface PaymentSummary {
    orderId: string;
    /** Short payment reference the customer sees, e.g. 'GP-7K2M9QXA' (since API 2026-12-27; additive — orderId stays the id). null when the payment has no payment request (e.g. a subscription renewal). */
    shortRef?: string | null;
    amount: number;
    currency: string;
    paymentProvider: 'stripe' | 'paypal' | string;
    paymentMethod: PaymentMethod | null;
    /** Provider payment id (pi_… / PayPal capture id) */
    reference: string;
    /** The metadata of the payment request, or null */
    metadata?: Metadata | null;
  }

  export interface PaymentRefundedEvent extends WebhookEnvelope {
    event: 'payment.refunded';
    refund: Refund;
    payment: PaymentSummary & { refundedTotal: number; remaining: number; fullyRefunded: boolean };
  }

  /**
   * A refund you were told about — payment.refunded (succeeded), or `pending` in the answer to your own refund request —
   * FAILED later at Stripe or PayPal: the money did not reach the customer (since API 2026-12-26, opt-in).
   * `payment` is the state after the failure (the amount counts as refundable again).
   */
  export interface PaymentRefundFailedEvent extends WebhookEnvelope {
    event: 'payment.refund_failed';
    previousStatus: 'succeeded' | 'pending';
    refund: Refund & { status: 'failed' };
    payment: PaymentSummary & { refundedTotal: number; remaining: number; fullyRefunded: boolean };
  }

  export interface PaymentFailedEvent extends WebhookEnvelope {
    event: 'payment.failed';
    payment: {
      orderId: string;
      /** Short payment reference, e.g. 'GP-7K2M9QXA', or null (since API 2026-12-27) */
      shortRef?: string | null;
      amount: number;
      currency: string;
      paymentProvider: 'stripe' | 'paypal' | string;
      paymentMethod: PaymentMethod | null;
      failureCode: string | null;
      failureMessage: string | null;
      /** Always false: the customer may retry until expiresAt */
      final: false;
      expiresAt: string | null;
      metadata?: Metadata | null;
    };
  }

  export interface PaymentExpiredEvent extends WebhookEnvelope {
    event: 'payment.expired';
    payment: { orderId: string; /** e.g. 'GP-7K2M9QXA', or null (since API 2026-12-27) */ shortRef?: string | null; amount: number; currency: string; status: 'expired'; expiresAt: string; metadata?: Metadata | null };
  }

  export interface Dispute {
    id: string;
    provider: 'stripe' | 'paypal';
    providerDisputeId: string;
    orderId: string;
    amount: number | null;
    currency: string | null;
    reason: string | null;
    status: string;
    outcome: 'won' | 'lost' | 'other' | null;
    createdAt: string;
    closedAt: string | null;
  }

  export interface DisputeEvent extends WebhookEnvelope {
    event: 'dispute.created' | 'dispute.closed';
    dispute: Dispute;
    payment: PaymentSummary;
  }

  /** Subscription events use a flat payload (no `payment`, no orderId). */
  export interface SubscriptionEvent {
    event: 'subscription.activated' | 'subscription.payment' | 'subscription.payment_failed' | 'subscription.canceled'
      | 'subscription.plan_changed' | 'subscription.plan_change_scheduled' | 'subscription.cancel_scheduled';
    /** Unique per event (since 15.12.2026; earlier lifecycle events reused the subscription id) — de-duplicate by it. */
    eventId: string;
    subscriptionId: string;
    providerSubscriptionId: string | null;
    planId: string | null;
    planToken: string | null;
    customerEmail: string | null;
    status: string | null;
    isTestMode: boolean;
    /** Same value as isTestMode — the name every other event uses (since 15.12.2026; dashboard "Send test" samples carry it too). */
    testMode?: boolean;
    amount?: number;
    currency?: string;
    paymentMethod?: PaymentMethod | null;
    /**
     * subscription.payment: 'cycle' (renewal) or 'plan_change' (prorated upgrade difference - money, not a
     * period). Sent on Stripe and PayPal; absent only on older deliveries (Stripe before 2026-10-29,
     * PayPal before 2026-12-06) - treat absent as 'cycle'.
     */
    reason?: 'cycle' | 'plan_change' | (string & {});
    /** plan-change events */
    fromPlanToken?: string | null;
    toPlanToken?: string | null;
    fromAmount?: number | null;
    toAmount?: number | null;
    /** plan-change events: billing interval of the plan (every variant) */
    interval?: 'day' | 'week' | 'month' | 'year' | (string & {});
    /** plan-change events: number of intervals per cycle (every variant) */
    intervalCount?: number;
    /** subscription.plan_changed: prorated difference charged (0 when applied at a period end) */
    prorated?: number | null;
    /** subscription.plan_changed: provider reference of the prorated charge, null when nothing was charged */
    proratedRef?: string | null;
    scheduled?: boolean;
    /** plan-change events; subscription.cancel_scheduled: when the subscription ends (the end of the paid period) */
    effectiveAt?: string | null;
    /** subscription.cancel_scheduled: always true */
    cancelAtPeriodEnd?: boolean;
    /** subscription.cancel_scheduled: who asked */
    canceledBy?: 'customer' | 'merchant' | (string & {});
    /** true only for dashboard "Send test" samples (eventId 'evt_test_…') - never act on them */
    test?: boolean;
    timestamp: string;
  }

  export type WebhookEvent =
    | PaymentCompletedEvent | PaymentRefundedEvent | PaymentRefundFailedEvent | PaymentFailedEvent | PaymentExpiredEvent
    | DisputeEvent | SubscriptionEvent;

  export interface CreateRefundParams {
    orderId: string;
    /** In the currency the payment was charged in; omit to refund everything still refundable */
    amount?: number | string;
    /** Since 1.9.9: ISO code the amount is in — must be the charge currency (else 400 currency_mismatch); omitted = the charge currency */
    currency?: string;
    reason?: string;
  }

  export interface IdempotencyOptions {
    /** Reuse the same key when retrying after a timeout so the operation cannot happen twice. */
    idempotencyKey?: string;
  }

  export interface CustomerField { enabled: boolean; required: boolean }

  export interface CreatePaymentLinkParams {
    /** Fixed amount; omit/null to let the payer choose */
    amount?: number | null;
    currency?: string;
    description?: string;
    methods?: ('stripe' | 'paypal')[];
    multiUse?: boolean;
    maxUses?: number | null;
    maxTotalAmount?: number | null;
    expiresAt?: string | null;
    customerFields?: Partial<Record<'name' | 'email' | 'phone' | 'note', CustomerField>>;
    merchantNotify?: boolean;
  }

  export interface PaymentLink {
    id: string;
    token: string;
    amount: number | null;
    openAmount: boolean;
    currency: string;
    description: string | null;
    methods: string[];
    multiUse: boolean;
    maxUses: number | null;
    maxTotalAmount: number | null;
    expiresAt: string | null;
    merchantNotify: boolean;
    isTestMode: boolean;
    mode: 'test' | 'live';
    status: string;
    rawStatus: 'active' | 'disabled';
    usedCount: number;
    totalCollected: number;
    createdAt: string;
    uses?: any[];
    [key: string]: any;
  }

  export interface StatsResponse {
    success: true;
    stats: {
      /** USD, completed payments of the last 30 days */
      totalRevenue: number;
      /** All payments ever recorded */
      totalTransactions: number;
      /** Percent, last 30 days */
      successRate: number;
      /** Completed payments of the last 30 days */
      recentTransactions: number;
    };
  }

  export interface CreatePlanParams {
    name: string;
    amount: number;
    currency?: string;
    interval?: 'day' | 'week' | 'month' | 'year';
    intervalCount?: number;
    description?: string;
    /** Default ['stripe'] */
    allowedMethods?: ('stripe' | 'paypal')[];
    trialDays?: number;
    /** Your own id — makes creation idempotent */
    externalRef?: string;
  }

  export interface Plan {
    id: string;
    /** 40 hex — the subscribe page is https://payment.gembapay.com/sub/<token> */
    token: string;
    name: string;
    /** Decimal string */
    amount: string;
    currency: string;
    interval: 'day' | 'week' | 'month' | 'year';
    intervalCount: number;
    description: string | null;
    allowedMethods: ('stripe' | 'paypal')[];
    trialDays: number | null;
    status: 'active' | 'archived';
    isTestMode: boolean;
    createdAt: string;
    subscriberCount?: number;
    stripeReady?: boolean;
    /** Absent when an existing plan is returned for a repeated externalRef */
    subscribeUrl?: string;
    embedSnippet?: string;
    [key: string]: any;
  }

  export interface SubscribeParams {
    email?: string;
    method?: 'stripe' | 'paypal';
    /** Stripe only */
    firstChargeDiscount?: { percent: number };
  }

  export interface SubscribeResponse {
    url: string;
    provider: 'stripe' | 'paypal';
    sessionId?: string;
    subscriptionId?: string;
  }

  export interface PlanChangeResponse {
    id: string;
    applied?: boolean;
    scheduled: boolean;
    effectiveAt?: string | null;
    plan: Plan;
    pendingPlan: Plan | null;
    prorated?: number | null;
    proratedRef?: string | null;
    fromPlanToken?: string;
    toPlanToken?: string;
    fromAmount?: number;
    toAmount?: number;
    currency?: string;
    interval?: string;
    intervalCount?: number;
    /** A change to a dearer plan is not applied: the customer was e-mailed an offer and must accept it (`applied: false`). */
    consentRequired?: boolean;
    offerExpiresAt?: string;
  }

  /**
   * Error codes of the API (not complete — new ones can appear) and of this SDK.
   * Provider errors (since API 2026-12-26): a payment provider's own HTTP status and text never reach you — 502
   * provider_auth_error / provider_not_configured / provider_unavailable / provider_error, or 400 provider_declined, with
   * `body.providerCode` when the provider gave a plain reason code. Refund currency: currency_mismatch / currency_required
   * (`body.chargeCurrency`), invalid_currency. auth_unavailable (503) and session_* (401) come from dashboard sign-in, not
   * from API keys.
   */
  export type GembaPayErrorCode =
    | 'NO_PAYMENT_METHOD' | 'kyc_required' | 'monthly_limit_reached' | 'daily_limit_reached' | 'merchant_suspended'
    | 'missing_scope' | 'rate_limited' | 'idempotency_key_required' | 'idempotency_key_reused' | 'idempotency_in_progress'
    | 'payment_not_found' | 'not_refundable' | 'already_refunded' | 'amount_too_large' | 'invalid_amount' | 'unsupported_provider'
    | 'refund_unavailable' | 'refund_not_found' | 'currency_mismatch' | 'currency_required' | 'invalid_currency'
    | 'provider_auth_error' | 'provider_not_configured' | 'provider_unavailable' | 'provider_declined' | 'provider_error'
    | 'auth_unavailable' | 'session_missing' | 'session_invalid' | 'session_2fa_pending' | 'session_account_inactive' | 'session_ended'
    | 'AMOUNT_TOO_LARGE' | 'currency_conversion_failed' | 'read_only_failover' | 'customer_unreachable' | 'consent_email_failed'
    | 'currency_retired' | 'too_many_decimals'
    | 'missing_param' | 'invalid_param' | 'invalid_base_url' | 'invalid_signature' | 'network_error' | 'timeout' | 'http_error' | 'parse_error'
    | (string & {});

  export class GembaPayError extends Error {
    statusCode: number | null;
    /** API code (see GembaPayErrorCode) or an SDK code */
    code: GembaPayErrorCode | null;
    /** Parsed error body (or raw text) from the API, if any */
    body: any;
    constructor(message: string, statusCode?: number | null, code?: string | null, body?: any);
  }

  export class GembaPay {
    /** Whether using test mode (determined by API key prefix) */
    readonly isTestMode: boolean;

    constructor(options: GembaPayOptions);

    /** Create a payment request */
    createPayment(params: CreatePaymentParams): Promise<PaymentResponse>;
    /** @deprecated — not offered to merchants */ 
    createPayoutChallenge(params?: { label?: string; expectedAddress?: string }, options?: IdempotencyOptions): Promise<PayoutChallenge>;
    /** @deprecated — not offered to merchants */ 
    getPayoutTemplate(): Promise<PayoutTemplate>;
    /** @deprecated — not offered to merchants */ 
    registerPayoutAddress(params: RegisterPayoutAddressParams, options?: IdempotencyOptions): Promise<PayoutAddress>;
    /** @deprecated — not offered to merchants */ 
    listPayoutAddresses(params?: { includeRevoked?: boolean }): Promise<PayoutAddress[]>;
    /** @deprecated — not offered to merchants */ 
    revokePayoutAddress(id: string): Promise<PayoutAddress>;

    /** Full order record of one of your orders */
    getPayment(orderId: string): Promise<Order>;

    /** Status of one of your orders */
    getPaymentStatus(orderId: string): Promise<PaymentStatus>;

    /** @deprecated Dashboard-only endpoint; always rejects with code 'not_available_with_api_key'. */
    listTransactions(params?: Record<string, string>): Promise<never>;

    /** Merchant statistics (last 30 days) */
    getStats(): Promise<StatsResponse>;

    /** Partner statement of a month (metadata.partnerRef, commission = partnerFeeAmount, fiat only); the key decides test/live */
    getPartnerStatement(params: { month: string; partnerRef?: string }): Promise<PartnerStatement>;
    /** The statement as a CSV or PDF file */
    downloadPartnerStatement(params: { month: string; partnerRef?: string; format?: 'csv' | 'pdf'; lang?: 'en' | 'bg' | 'es' }): Promise<Buffer>;

    /** Subscriptions (the key decides test/live). createPlan, subscribe, repricePlan and cancelSubscription need "subscriptions:write". */
    createPlan(params: CreatePlanParams): Promise<Plan>;
    listPlans(): Promise<Plan[]>;
    subscribe(planToken: string, params?: SubscribeParams): Promise<SubscribeResponse>;
    /** A lower (or equal) price applies to everyone from the next renewal (`migrated`); a HIGHER price is offered to each subscriber,
     *  who must accept it (`consentRequested` e-mails sent, `consentUnreachable` without a known e-mail); until then they keep
     *  their price. `unchanged`: subscribers already at the new price. */
    repricePlan(planToken: string, amount: number): Promise<{ token: string; amount: number; stripePriceId: string; migrated: number; failed: number; total: number;
      priceIncrease: boolean; consentRequested: number; consentUnreachable: number; unchanged: number }>;
    cancelSubscription(subscriptionId: string): Promise<{ id: string; cancelAtPeriodEnd: true }>;
    /** Needs "subscriptions:change_plan" */
    changeSubscriptionPlan(subscriptionId: string, planToken: string, options?: IdempotencyOptions): Promise<PlanChangeResponse>;
    cancelScheduledPlanChange(subscriptionId: string, options?: IdempotencyOptions): Promise<PlanChangeResponse>;

    /** Refund a payment fully or partly (key needs "refunds:write") */
    createRefund(params: CreateRefundParams, options?: IdempotencyOptions): Promise<Refund>;
    listRefunds(params?: { orderId?: string; limit?: number }): Promise<Refund[]>;
    getRefund(refundId: string): Promise<Refund>;

    /** Payment links (key needs "payment_links:write" to create/change) */
    createPaymentLink(params: CreatePaymentLinkParams, options?: IdempotencyOptions): Promise<PaymentLink>;
    listPaymentLinks(): Promise<PaymentLink[]>;
    getPaymentLink(id: string): Promise<PaymentLink>;
    setPaymentLinkStatus(id: string, status: 'active' | 'disabled'): Promise<PaymentLink>;
    deletePaymentLink(id: string): Promise<{ success: boolean; ok: boolean }>;

    /** Verify the X-GembaPay-Signature-V2 header (timestamped, recommended) */
    verifyWebhookV2(rawBody: string | Buffer, header: string, options?: { toleranceSec?: number }): boolean;

    /** Verify the legacy X-GembaPay-Signature header (no replay protection) */
    verifyWebhook(payload: string | Buffer | object, signature: string): boolean;

    /** Parse and verify a webhook request — requires Signature-V2 (requireV2 defaults to true; false allows the legacy signature) */
    parseWebhook(req: { headers: Record<string, string | undefined>; body: any; rawBody?: any }, options?: { requireV2?: boolean }): WebhookEvent;

    /** Express middleware for webhook handling (mount with express.raw); requireV2 defaults to true */
    /** seen (since 1.9.8): return true for an eventId you already processed — the handler is skipped and GembaPay gets 200 */
    webhookHandler(handler: (event: WebhookEvent) => Promise<void>, options?: { requireV2?: boolean; seen?: (eventId: string, event: WebhookEvent) => boolean | Promise<boolean> }): (req: any, res: any) => Promise<void>;
  }

  export default GembaPay;
}
