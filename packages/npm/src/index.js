'use strict';

const https = require('https');
const http = require('http');
const crypto = require('crypto');

const BASE_URL = 'https://api.gembapay.com';
const VERSION = require('../package.json').version;
const SIGNATURE_TOLERANCE_SEC = 300;
const LOCAL_HOSTS = new Set(['localhost', '127.0.0.1', '::1', '[::1]']);

// The API key is sent as a Bearer token: refuse a base URL that is not HTTPS (localhost excepted, for tests).
function checkBaseUrl(baseUrl) {
  let u;
  try { u = new URL(baseUrl); } catch { throw new GembaPayError('baseUrl must be a valid URL', null, 'invalid_base_url'); }
  if (u.protocol !== 'https:' && !(u.protocol === 'http:' && LOCAL_HOSTS.has(u.hostname))) {
    throw new GembaPayError('baseUrl must start with https:// (http:// only for localhost)', null, 'invalid_base_url');
  }
  return baseUrl.replace(/\/$/, '');
}

function mask(secret) {
  return secret ? `${String(secret).slice(0, 14)}…(hidden)` : secret;
}

class GembaPayError extends Error {
  constructor(message, statusCode, code, body) {
    super(message);
    this.name = 'GembaPayError';
    this.statusCode = statusCode;
    this.code = code;
    /** The parsed error body from the API (or the raw text when it was not JSON), if any. */
    this.body = body === undefined ? null : body;
  }
}

// Metadata rules — the same as the API (docs/api-reference.md#metadata); checked here so a mistake fails fast.
const METADATA_RESERVED = ['orderId', 'merchantId', 'merchantEmail', 'feeRate', 'fixedFeeEur', 'feeInEur',
  'feeInPaymentCurrency', 'paymentCurrency', 'paymentAmount', 'gembapayRefundId', '__proto__', 'constructor', 'prototype'];
// Validation for the `splits` parameter (not offered to merchants; kept for compatibility)
function splitsProblem(list) {
  if (!Array.isArray(list)) return 'splits must be an array of { address, bps }';
  if (list.length > 20) return 'at most 20 split recipients';
  const seen = new Set(); let sum = 0;
  for (const [i, x] of list.entries()) {
    if (!x || typeof x !== 'object') return `splits[${i}]: { address, bps } expected`;
    if (typeof x.address !== 'string' || !/^0x[0-9a-fA-F]{40}$/.test(x.address) || /^0x0{40}$/i.test(x.address)) return `splits[${i}].address is not a valid address`;
    if (seen.has(x.address.toLowerCase())) return `splits[${i}].address appears twice`;
    seen.add(x.address.toLowerCase());
    if (!Number.isInteger(x.bps) || x.bps < 1 || x.bps > 10000) return `splits[${i}].bps must be a whole number from 1 to 10000`;
    sum += x.bps;
  }
  return sum > 10000 ? 'splits exceed 100 % of the amount' : null;
}

function metadataProblem(m) {
  if (m === null || typeof m !== 'object' || Array.isArray(m) || ![Object.prototype, null].includes(Object.getPrototypeOf(m))) {
    return 'metadata must be a plain object of key/value pairs';
  }
  const keys = Object.keys(m);
  if (keys.length > 20) return `metadata may have at most 20 keys (got ${keys.length})`;
  const out = {};
  for (const k of keys) {
    if (!/^[A-Za-z0-9_]{1,40}$/.test(k)) return `metadata key "${k.slice(0, 60)}" is invalid: use 1-40 characters A-Z, a-z, 0-9 or _`;
    if (METADATA_RESERVED.includes(k)) return `metadata key "${k}" is reserved by GembaPay`;
    const v = m[k];
    if (typeof v === 'number' && !Number.isFinite(v)) return `metadata value of "${k}" must be a finite number`;
    if (!['string', 'number', 'boolean'].includes(typeof v)) return `metadata value of "${k}" must be a string, a number or a boolean`;
    const s = String(v);
    if (s.length > 500) return `metadata value of "${k}" is longer than 500 characters`;
    // eslint-disable-next-line no-control-regex
    if (/[\u0000-\u001F\u007F]/.test(s)) return `metadata value of "${k}" contains control characters`;
    out[k] = s;
  }
  if (Buffer.byteLength(JSON.stringify(out), 'utf8') > 4096) return 'metadata is larger than 4096 bytes';
  return null;
}
function statementQuery({ month, partnerRef, format, lang }) {
  if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(String(month || ''))) throw new GembaPayError("month must be 'YYYY-MM'", null, 'invalid_param');
  const q = new URLSearchParams({ month });
  if (partnerRef) q.set('partnerRef', String(partnerRef));
  if (format) q.set('format', format);
  if (lang) q.set('lang', lang);
  return q.toString();
}

class GembaPay {
  /**
   * Initialize GembaPay client
   * @param {Object} options
   * @param {string} options.apiKey - Your API key (gembapay_test_... or gembapay_live_...)
   * @param {string} [options.webhookSecret] - Webhook signing secret for signature verification
   * @param {string} [options.baseUrl] - Custom base URL (default: https://api.gembapay.com)
   * @param {number} [options.timeout] - Request timeout in ms (default: 30000)
   */
  constructor({ apiKey, webhookSecret, baseUrl, timeout } = {}) {
    if (!apiKey) {
      throw new GembaPayError('API key is required. Get yours at https://merchant-dashboard.gembapay.com (API Keys)', null, 'missing_api_key');
    }

    // Not enumerable (since 1.9.8): console.log / util.inspect / JSON.stringify of the client never print them.
    // Reading and setting gembapay.apiKey / gembapay.webhookSecret works as before.
    Object.defineProperty(this, 'apiKey', { value: apiKey, writable: true, configurable: true, enumerable: false });
    Object.defineProperty(this, 'webhookSecret', { value: webhookSecret || null, writable: true, configurable: true, enumerable: false });
    this.baseUrl = checkBaseUrl(baseUrl || BASE_URL);
    this.timeout = timeout || 30000;
    this.isTestMode = apiKey.startsWith('gembapay_test_');
  }

  // ── Payments ─────────────────────────────────────────

  /**
   * Create a payment request
   * @param {Object} params
   * @param {string} params.orderId - Your unique order identifier
   * @param {number} params.amount - Payment amount
   * @param {string} [params.currency='EUR'] - ISO 4217 code (70 supported); EUR when omitted since 1.7.2 (was USD)
   * @param {string} [params.description] - Shown on the checkout
   * @param {number} [params.expiresInMinutes=1440] - How long it can be paid: whole minutes, 5 … 1440
   * @param {Object} [params.metadata] - Your own key/value data (since 1.8.0), e.g. { partnerRef, partnerFeeAmount }:
   *   ≤ 20 keys (A-Z a-z 0-9 _, 1-40 chars), values string ≤ 500 chars / finite number / boolean (stored as strings).
   *   Passed to Stripe (metadata) and PayPal (custom_id), returned by getPayment() and in webhooks (payment.metadata).
   * @param {Array<{address: string, bps: number}>} [params.splits] - Not offered to merchants; kept for compatibility.
   *   Card and PayPal payments ignore it.
   * @returns {Promise<Object>} { success, orderId, paymentUrl, amountUsd, amountOriginal, currencyOriginal,
   *   exchangeRate (units of currencyOriginal per 1 USD), allowedMethods, expiresAt, metadata }.
   *   The request expires at expiresAt (24 h by default). The API has no return URL or customer email parameter.
   */
  async createPayment({ orderId, amount, currency = 'EUR', description, expiresInMinutes, metadata, splits } = {}) {
    if (!orderId) throw new GembaPayError('orderId is required', null, 'missing_param');
    if (!amount || amount <= 0) throw new GembaPayError('amount must be greater than 0', null, 'invalid_param');

    const body = { orderId, amount, currency };
    if (description) body.description = description;
    if (expiresInMinutes !== undefined && expiresInMinutes !== null) {
      if (!Number.isInteger(expiresInMinutes) || expiresInMinutes < 5 || expiresInMinutes > 1440) {
        throw new GembaPayError('expiresInMinutes must be a whole number between 5 and 1440', null, 'invalid_param');
      }
      body.expiresInMinutes = expiresInMinutes;
    }
    if (metadata !== undefined && metadata !== null) {
      const problem = metadataProblem(metadata);
      if (problem) throw new GembaPayError(problem, null, 'invalid_metadata');
      if (Object.keys(metadata).length) body.metadata = metadata;
    }
    if (splits !== undefined && splits !== null) {
      const problem = splitsProblem(splits);
      if (problem) throw new GembaPayError(problem, null, 'invalid_splits');
      if (splits.length) body.splits = splits;
    }

    return this._request('POST', '/api/merchant/payment-request', body);
  }

  // ── Recipient addresses (since 1.9.0) — not offered to merchants; kept for compatibility ──

  /**
   * A single-use link (7 days) for one recipient.
   * @param {Object} [params] - { label, expectedAddress }
   * @param {Object} [options] - { idempotencyKey }
   * @returns {Promise<Object>} { id, token, signUrl, label, expectedAddress, expiresAt }
   */
  async createPayoutChallenge({ label, expectedAddress } = {}, { idempotencyKey } = {}) {
    const body = {};
    if (label) body.label = label;
    if (expectedAddress) body.expectedAddress = expectedAddress;
    return this._request('POST', '/api/v1/payout-addresses/challenges', body, { 'Idempotency-Key': idempotencyKey || crypto.randomUUID() });
  }

  /** Template for registerPayoutAddress() (not offered to merchants; kept for compatibility). */
  async getPayoutTemplate() {
    return this._request('GET', '/api/v1/payout-addresses/portable-template');
  }

  /**
   * Register a recipient address (not offered to merchants; kept for compatibility).
   * @param {Object} params - { address, chainId, issuedAt (unix seconds), signature, label? }
   * @param {Object} [options] - { idempotencyKey }
   * @returns {Promise<Object>} { id, address, chainId, kind, label, verifiedAt }
   */
  async registerPayoutAddress({ address, chainId, issuedAt, signature, label } = {}, { idempotencyKey } = {}) {
    if (!address || !chainId || !issuedAt || !signature) throw new GembaPayError('address, chainId, issuedAt and signature are required', null, 'missing_param');
    const body = { address, chainId, issuedAt, signature };
    if (label) body.label = label;
    return this._request('POST', '/api/v1/payout-addresses', body, { 'Idempotency-Key': idempotencyKey || crypto.randomUUID() });
  }

  /** Proven recipient addresses (active; includeRevoked for all). */
  async listPayoutAddresses({ includeRevoked = false } = {}) {
    const res = await this._request('GET', `/api/v1/payout-addresses${includeRevoked ? '?includeRevoked=true' : ''}`);
    return res.data || res;
  }

  /** Revoke a recipient address (not offered to merchants; kept for compatibility). */
  async revokePayoutAddress(id) {
    if (!id) throw new GembaPayError('id is required', null, 'missing_param');
    return this._request('DELETE', `/api/v1/payout-addresses/${encodeURIComponent(id)}`);
  }

  // ── Partner statements (since 1.8.0) ─────────────────

  /**
   * Partner statement of one calendar month (UTC): your payments grouped by metadata.partnerRef with the
   * partner commission (metadata.partnerFeeAmount; card and PayPal only). The key decides test/live.
   * @param {Object} params
   * @param {string} params.month - 'YYYY-MM'
   * @param {string} [params.partnerRef] - Only this partner
   * @returns {Promise<Object>} the statement: { month, mode, partnerRef, generatedAt, partners: [{ partnerRef, lines, totals }], totals }
   */
  async getPartnerStatement({ month, partnerRef } = {}) {
    const qs = statementQuery({ month, partnerRef });
    const res = await this._request('GET', `/api/merchant/partner-statements?${qs}`);
    return res.statement || res;
  }

  /**
   * The same statement as a file.
   * @param {Object} params
   * @param {string} params.month - 'YYYY-MM'
   * @param {string} [params.partnerRef] - Only this partner
   * @param {'csv'|'pdf'} [params.format='pdf']
   * @param {'en'|'bg'|'es'} [params.lang='en'] - Labels in the file
   * @returns {Promise<Buffer>}
   */
  async downloadPartnerStatement({ month, partnerRef, format = 'pdf', lang = 'en' } = {}) {
    if (!['csv', 'pdf'].includes(format)) throw new GembaPayError("format must be 'csv' or 'pdf'", null, 'invalid_param');
    if (!['en', 'bg', 'es'].includes(lang)) throw new GembaPayError("lang must be 'en', 'bg' or 'es'", null, 'invalid_param');
    const qs = statementQuery({ month, partnerRef, format, lang });
    return this._request('GET', `/api/merchant/partner-statements?${qs}`, null, {}, { raw: true });
  }

  /**
   * Get full order details for one of YOUR orders (authenticated, ownership-scoped).
   * Includes customerEmail + metadata. Returns 404 for orders that aren't yours.
   * (The public /api/customer/payment endpoint is for the checkout page and omits customer PII.)
   * @param {string} orderId - Order identifier
   * @returns {Promise<Object>} The order (orderId, status, amountUsd, customerEmail, metadata, payment, …).
   *   payment.provider ('stripe' | 'paypal') and payment.network ('stripe' | 'paypal') describe the payment itself —
   *   decide card vs. PayPal from payment.provider, not from the order's `network` (a legacy field).
   */
  async getPayment(orderId) {
    if (!orderId) throw new GembaPayError('orderId is required', null, 'missing_param');
    const res = await this._request('GET', `/api/merchant/payment/${encodeURIComponent(orderId)}`);
    return res.order || res;
  }

  /**
   * Check payment status for one of YOUR orders (authenticated, ownership-scoped).
   * @param {string} orderId - Order identifier
   * @returns {Promise<Object>} { success, orderId, status, amountUsd, network, completedAt, isTestMode }.
   *   status: 'pending' | 'completed' | 'expired' | 'refunded'. `network` is a legacy field (a fixed
   *   placeholder for card / PayPal orders), not the payment provider — use getPayment() → payment.txHash, or the webhook.
   */
  async getPaymentStatus(orderId) {
    if (!orderId) throw new GembaPayError('orderId is required', null, 'missing_param');
    return this._request('GET', `/api/merchant/payment-status/${encodeURIComponent(orderId)}`);
  }

  // ── Merchant ─────────────────────────────────────────

  /**
   * @deprecated The transaction list is a dashboard (login) endpoint; the API answers 401 to an API key.
   * Kept so existing code gets a clear error instead of a confusing 401. Use getPaymentStatus(),
   * getPayment() and getStats(), or the dashboard.
   * @returns {Promise<never>}
   */
  async listTransactions() {
    throw new GembaPayError(
      'listTransactions() is not available with an API key: /api/merchant/transactions is a dashboard endpoint. '
      + 'Use getPayment(orderId), getPaymentStatus(orderId) or getStats().', null, 'not_available_with_api_key');
  }

  /**
   * Get merchant statistics (last 30 days, USD).
   * @returns {Promise<Object>} { success, stats: { totalRevenue, totalTransactions, successRate, recentTransactions } }
   */
  async getStats() {
    return this._request('GET', '/api/merchant/stats');
  }

  // ── Webhooks ─────────────────────────────────────────

  /**
   * Verify a webhook's Signature-V2 header (recommended).
   * Header: "t=<unix>,v1=<hex>[,v1=<hex>]", v1 = HMAC-SHA256(secret, "<t>.<raw body>").
   * Rejects timestamps more than `toleranceSec` away from now (replay protection) and accepts any v1
   * (two are sent for 24 h after a secret rotation).
   * @param {string|Buffer} rawBody - Raw request body, exactly as received
   * @param {string} header - Value of the X-GembaPay-Signature-V2 header
   * @param {Object} [options]
   * @param {number} [options.toleranceSec=300]
   * @returns {boolean}
   */
  verifyWebhookV2(rawBody, header, { toleranceSec = SIGNATURE_TOLERANCE_SEC } = {}) {
    if (!this.webhookSecret) {
      throw new GembaPayError('webhookSecret is required for signature verification', null, 'missing_webhook_secret');
    }
    if (typeof header !== 'string' || !header) return false;
    const parts = header.split(',').map((p) => p.trim());
    const t = Number((parts.find((p) => p.startsWith('t=')) || '').slice(2));
    const sigs = parts.filter((p) => p.startsWith('v1=')).map((p) => p.slice(3));
    if (!Number.isInteger(t) || t <= 0 || !sigs.length) return false;
    if (Math.abs(Math.floor(Date.now() / 1000) - t) > toleranceSec) return false;
    const body = Buffer.isBuffer(rawBody) ? rawBody.toString('utf8') : String(rawBody);
    const expected = Buffer.from(crypto.createHmac('sha256', this.webhookSecret).update(`${t}.${body}`).digest('hex'), 'utf8');
    return sigs.some((s) => {
      const got = Buffer.from(s, 'utf8');
      return got.length === expected.length && crypto.timingSafeEqual(got, expected);
    });
  }

  /**
   * Verify the legacy X-GembaPay-Signature header (no timestamp → no replay protection).
   * Prefer verifyWebhookV2 / parseWebhook, which use Signature-V2 whenever it is present.
   * @param {string|Buffer} payload - Raw request body
   * @param {string} signature - Value of x-gembapay-signature header
   * @returns {boolean} Whether the signature is valid
   */
  verifyWebhook(payload, signature) {
    if (!this.webhookSecret) {
      throw new GembaPayError('webhookSecret is required for signature verification', null, 'missing_webhook_secret');
    }

    // `payload` must be the RAW request body (string or Buffer) — the exact bytes GembaPay
    // signed. If an already-parsed object is passed, we best-effort re-serialize (less reliable;
    // mount the webhook route with express.raw and pass the raw body instead).
    const body = Buffer.isBuffer(payload) || typeof payload === 'string'
      ? payload
      : JSON.stringify(payload);
    const expected = crypto
      .createHmac('sha256', this.webhookSecret)
      .update(body)
      .digest('hex'); // bare hex — GembaPay does NOT prefix with "sha256="

    const a = Buffer.from(signature || '', 'utf8');
    const b = Buffer.from(expected, 'utf8');
    // Length-guard first: timingSafeEqual throws on unequal-length buffers.
    return a.length === b.length && crypto.timingSafeEqual(a, b);
  }

  /**
   * Parse and verify a webhook request
   * @param {Object} req - Express/HTTP request object
   * @returns {Object} Parsed webhook event { event, payment, testMode }
   */
  // requireV2 defaults to true since 1.7.0: GembaPay signs every webhook with the timestamped Signature-V2, so a
  // request with only the legacy (untimed, replayable) signature is refused. { requireV2: false } restores the fallback.
  parseWebhook(req, { requireV2 = true } = {}) {
    const signature = req.headers['x-gembapay-signature'];
    const signatureV2 = req.headers['x-gembapay-signature-v2'];
    // Prefer the RAW body — mount the route with express.raw({ type: 'application/json' }).
    // Falls back to req.rawBody, then a re-serialized parsed body (least reliable).
    const raw = Buffer.isBuffer(req.body) ? req.body
      : (req.rawBody != null ? req.rawBody
        : (typeof req.body === 'string' ? req.body : JSON.stringify(req.body)));

    // Signature-V2 (timestamped) whenever GembaPay sent it; the legacy header only as a fallback.
    const valid = signatureV2 ? this.verifyWebhookV2(raw, signatureV2)
      : (!requireV2 && this.verifyWebhook(raw, signature));
    if (!valid) {
      throw new GembaPayError('Invalid webhook signature', 401, 'invalid_signature');
    }

    return (Buffer.isBuffer(raw) || typeof raw === 'string') ? JSON.parse(raw.toString('utf8')) : raw;
  }

  // ── Express Middleware ────────────────────────────────

  /**
   * Express middleware for webhook handling
   * @param {Function} handler - async function(event) called on valid webhooks
   * @returns {Function} Express middleware
   */
  // options.seen (since 1.9.8): optional (eventId, event) => boolean | Promise<boolean>. Return true for an event you have
  // already processed: the handler is skipped and GembaPay gets 200, so a replayed or re-delivered webhook is handled once.
  webhookHandler(handler, options = {}) {
    const { seen, ...parseOptions } = options || {};
    return async (req, res) => {
      try {
        const event = this.parseWebhook(req, parseOptions);
        if (typeof seen === 'function' && event && event.eventId && await seen(event.eventId, event)) {
          res.status(200).json({ received: true, duplicate: true });
          return;
        }
        await handler(event);
        res.status(200).json({ received: true });
      } catch (err) {
        if (err.code === 'invalid_signature') {
          res.status(401).json({ error: 'Invalid signature' });
        } else {
          res.status(500).json({ error: 'Webhook processing failed' });
        }
      }
    };
  }

  // ── Refunds (API v1) ─────────────────────────────────

  /**
   * Refund a completed card or PayPal payment — fully or partly. The API key needs the
   * "refunds:write" permission (Dashboard → API Keys).
   * @param {Object} params
   * @param {string} params.orderId - Your order id
   * @param {number|string} [params.amount] - In the currency the payment was CHARGED in; omit to refund everything left
   * @param {string} [params.currency] - (since 1.9.9) ISO code of the charge currency the amount is in. The API refuses a
   *   refund whose currency is not the charge currency (code `currency_mismatch`) — e.g. PayPal charges a RON order in EUR.
   *   Omitted = the charge currency (as before). The refund object always carries the currency it was made in.
   * @param {string} [params.reason]
   * @param {Object} [options]
   * @param {string} [options.idempotencyKey] - Pass the SAME key when you retry after a timeout, so the
   *   refund cannot happen twice. Default: a new random key (no retry protection).
   * @returns {Promise<Object>} The refund
   */
  async createRefund({ orderId, amount, currency, reason } = {}, { idempotencyKey } = {}) {
    if (!orderId) throw new GembaPayError('orderId is required', null, 'missing_param');
    if (currency !== undefined && currency !== null && !(typeof currency === 'string' && /^[A-Za-z]{3}$/.test(currency))) {
      throw new GembaPayError('currency must be a 3-letter ISO 4217 code', null, 'invalid_param');
    }
    const body = { orderId };
    if (amount !== undefined && amount !== null) body.amount = amount;
    if (currency) body.currency = currency.toUpperCase();
    if (reason) body.reason = reason;
    const res = await this._request('POST', '/api/v1/refunds', body, { 'Idempotency-Key': idempotencyKey || crypto.randomUUID() });
    return res.refund;
  }

  /**
   * List refunds (newest first; this key's mode only).
   * @param {Object} [params] - { orderId, limit }
   * @returns {Promise<Object[]>}
   */
  async listRefunds({ orderId, limit } = {}) {
    const q = new URLSearchParams();
    if (orderId) q.set('orderId', orderId);
    if (limit) q.set('limit', String(limit));
    const res = await this._request('GET', '/api/v1/refunds' + (q.toString() ? `?${q}` : ''));
    return res.refunds;
  }

  /** @param {string} refundId @returns {Promise<Object>} */
  async getRefund(refundId) {
    if (!refundId) throw new GembaPayError('refundId is required', null, 'missing_param');
    const res = await this._request('GET', `/api/v1/refunds/${encodeURIComponent(refundId)}`);
    return res.refund;
  }

  // ── Payment links (API v1) ───────────────────────────

  /**
   * Create a payment link (paid at https://payment.gembapay.com/link/<token>). The API key needs the
   * "payment_links:write" permission. Test keys create test links, live keys live links.
   * @param {Object} params - { amount?, currency?, description?, methods?, multiUse?, maxUses?,
   *   maxTotalAmount?, expiresAt?, customerFields?, merchantNotify? }
   * @param {Object} [options] - { idempotencyKey }
   * @returns {Promise<Object>} The payment link
   */
  async createPaymentLink(params = {}, { idempotencyKey } = {}) {
    const res = await this._request('POST', '/api/v1/payment-links', params, { 'Idempotency-Key': idempotencyKey || crypto.randomUUID() });
    return res.paymentLink;
  }

  /** @returns {Promise<Object[]>} Payment links of this key's mode */
  async listPaymentLinks() {
    const res = await this._request('GET', '/api/v1/payment-links');
    return res.paymentLinks;
  }

  /** @param {string} id @returns {Promise<Object>} The link with its completed payments (uses) */
  async getPaymentLink(id) {
    if (!id) throw new GembaPayError('id is required', null, 'missing_param');
    const res = await this._request('GET', `/api/v1/payment-links/${encodeURIComponent(id)}`);
    return res.paymentLink;
  }

  /** @param {string} id @param {'active'|'disabled'} status @returns {Promise<Object>} */
  async setPaymentLinkStatus(id, status) {
    if (!id) throw new GembaPayError('id is required', null, 'missing_param');
    if (!['active', 'disabled'].includes(status)) throw new GembaPayError('status must be "active" or "disabled"', null, 'invalid_param');
    const res = await this._request('PATCH', `/api/v1/payment-links/${encodeURIComponent(id)}`, { status });
    return res.paymentLink;
  }

  /** Delete a link (its payment history is kept). @param {string} id */
  async deletePaymentLink(id) {
    if (!id) throw new GembaPayError('id is required', null, 'missing_param');
    return this._request('DELETE', `/api/v1/payment-links/${encodeURIComponent(id)}`);
  }

  // ── Subscriptions ────────────────────────────────────
  // With an API key the key decides the mode (test key → test plans only). Getting one plan, archiving a
  // plan, listing subscribers and the metrics are dashboard-only endpoints and are therefore not here.

  /**
   * Create a subscription plan. Returns the plan object (incl. token, subscribeUrl, embedSnippet).
   * With an externalRef that already exists, the stored plan is returned (idempotent sync) — it then has
   * no subscribeUrl; the subscribe page is https://payment.gembapay.com/sub/<token>.
   * @param {Object} params - { name, amount, currency?, interval?: 'day'|'week'|'month'|'year',
   *   intervalCount?, description?, allowedMethods?: ('stripe'|'paypal')[], trialDays?, externalRef? }
   * @returns {Promise<Object>}
   */
  async createPlan(params = {}) {
    if (!params.name) throw new GembaPayError('name is required', null, 'missing_param');
    if (!(Number(params.amount) > 0)) throw new GembaPayError('amount must be greater than 0', null, 'invalid_param');
    const body = { ...params };
    delete body.isTestMode; // the key decides the mode
    return this._request('POST', '/api/subscriptions', body);
  }

  /** @returns {Promise<Object[]>} Plans of this key's mode (array, newest first) */
  async listPlans() {
    return this._request('GET', '/api/subscriptions');
  }

  /**
   * Start a subscription to one of your plans from your server. Redirect the customer to the returned url.
   * @param {string} planToken
   * @param {Object} params - { email, method?: 'stripe'|'paypal', firstChargeDiscount?: { percent } (Stripe only) }
   * @returns {Promise<Object>} { url, sessionId, provider } (PayPal: { url, subscriptionId, provider })
   */
  async subscribe(planToken, { email, method, firstChargeDiscount } = {}) {
    if (!planToken) throw new GembaPayError('planToken is required', null, 'missing_param');
    const body = {};
    if (email) body.email = email;
    if (method) body.method = method;
    if (firstChargeDiscount) body.firstChargeDiscount = firstChargeDiscount;
    return this._request('POST', `/api/subscriptions/plan/${encodeURIComponent(planToken)}/subscribe`, body);
  }

  /**
   * Change the recurring price of a plan for everyone on it (Stripe, no proration — from the next renewal).
   * @param {string} planToken @param {number} amount
   * @returns {Promise<Object>} { token, amount, stripePriceId, migrated, failed, total }
   */
  async repricePlan(planToken, amount) {
    if (!planToken) throw new GembaPayError('planToken is required', null, 'missing_param');
    if (!(Number(amount) > 0)) throw new GembaPayError('amount must be greater than 0', null, 'invalid_param');
    return this._request('POST', `/api/subscriptions/plan/${encodeURIComponent(planToken)}/reprice`, { amount });
  }

  /**
   * Cancel a subscription at the end of the paid period.
   * @param {string} subscriptionId - `subscriptionId` from the subscription.* webhooks
   * @returns {Promise<Object>} { id, cancelAtPeriodEnd: true }
   */
  async cancelSubscription(subscriptionId) {
    if (!subscriptionId) throw new GembaPayError('subscriptionId is required', null, 'missing_param');
    return this._request('POST', `/api/subscriptions/subscribers/${encodeURIComponent(subscriptionId)}/cancel`, {});
  }

  /**
   * Move a subscriber to another plan (same currency + interval). Dearer → now, after the prorated
   * difference is paid (402 otherwise, nothing changes); cheaper → at the next renewal.
   * The API key needs the "subscriptions:change_plan" permission.
   * @param {string} subscriptionId @param {string} planToken
   * @param {Object} [options] - { idempotencyKey } — reuse it when retrying so the difference is not charged twice
   * @returns {Promise<Object>} { id, applied, scheduled, effectiveAt, plan, pendingPlan, prorated, … }
   */
  async changeSubscriptionPlan(subscriptionId, planToken, { idempotencyKey } = {}) {
    if (!subscriptionId) throw new GembaPayError('subscriptionId is required', null, 'missing_param');
    if (!planToken) throw new GembaPayError('planToken is required', null, 'missing_param');
    return this._request('POST', `/api/subscriptions/subscribers/${encodeURIComponent(subscriptionId)}/change-plan`,
      { planToken }, { 'Idempotency-Key': idempotencyKey || crypto.randomUUID() });
  }

  /**
   * Call off a scheduled (cheaper) plan change. Needs "subscriptions:change_plan".
   * @param {string} subscriptionId @param {Object} [options] - { idempotencyKey }
   * @returns {Promise<Object>} { id, scheduled: false, plan, pendingPlan: null }
   */
  async cancelScheduledPlanChange(subscriptionId, { idempotencyKey } = {}) {
    if (!subscriptionId) throw new GembaPayError('subscriptionId is required', null, 'missing_param');
    return this._request('POST', `/api/subscriptions/subscribers/${encodeURIComponent(subscriptionId)}/change-plan/cancel`,
      {}, { 'Idempotency-Key': idempotencyKey || crypto.randomUUID() });
  }

  // console.log(gembapay) / util.inspect: the key and the secret are shown masked (since 1.9.8).
  [Symbol.for('nodejs.util.inspect.custom')]() {
    return { apiKey: mask(this.apiKey), webhookSecret: this.webhookSecret ? '(hidden)' : null,
      baseUrl: this.baseUrl, timeout: this.timeout, isTestMode: this.isTestMode };
  }

  // ── Internal ─────────────────────────────────────────

  _request(method, path, body, extraHeaders = {}, { raw = false } = {}) {
    return new Promise((resolve, reject) => {
      const url = new URL(this.baseUrl + path);
      // http:// only for localhost (checkBaseUrl) — it used to go through https.request and never worked (since 1.9.9)
      const transport = url.protocol === 'http:' ? http : https;

      const options = {
        hostname: url.hostname.replace(/^\[|\]$/g, ''),
        port: url.port || (url.protocol === 'http:' ? 80 : 443),
        path: url.pathname + url.search,
        method,
        headers: {
          'Authorization': `Bearer ${this.apiKey}`,
          'Content-Type': 'application/json',
          'User-Agent': `gembapay-node/${VERSION}`,
          ...extraHeaders,
        },
      };

      // One timer for the WHOLE request (since 1.9.9; it was a socket inactivity timeout, so a slowly dripping answer
      // could take far longer than `timeout`).
      let timer = null;
      const done = (fn) => (v) => { if (timer) { clearTimeout(timer); timer = null; } fn(v); };
      resolve = done(resolve); reject = done(reject);

      const req = transport.request(options, (res) => {
        const chunks = [];
        res.on('data', (chunk) => chunks.push(Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk)));
        res.on('end', () => {
          const buf = Buffer.concat(chunks);
          if (raw && res.statusCode < 400) return resolve(buf);
          const data = buf.toString('utf8');
          let parsed;
          try {
            parsed = JSON.parse(data);
          } catch {
            // Not JSON — e.g. the per-IP rate limiter answers 429 with plain text.
            if (res.statusCode >= 400) {
              const text = String(data || '').trim().slice(0, 300);
              return reject(new GembaPayError(text || `HTTP ${res.statusCode}`, res.statusCode,
                res.statusCode === 429 ? 'rate_limited' : 'http_error', text));
            }
            return reject(new GembaPayError(`Invalid response: ${String(data).slice(0, 300)}`, res.statusCode, 'parse_error'));
          }
          if (res.statusCode >= 400) {
            // The API puts the message in `error` (some answers add a longer `message` or `details`).
            reject(new GembaPayError(
              (parsed && (parsed.error || parsed.message)) || `HTTP ${res.statusCode}`,
              res.statusCode,
              (parsed && parsed.code) || null,
              parsed
            ));
          } else {
            resolve(parsed);
          }
        });
      });

      let timedOut = false;
      req.on('error', (err) => { if (!timedOut) reject(new GembaPayError(err.message, null, 'network_error')); });
      timer = setTimeout(() => {
        timedOut = true;
        reject(new GembaPayError('Request timeout', null, 'timeout'));
        req.destroy();
      }, this.timeout);

      if (body) req.write(JSON.stringify(body));
      req.end();
    });
  }
}

module.exports = GembaPay;
module.exports.GembaPay = GembaPay;
module.exports.GembaPayError = GembaPayError;
module.exports.default = GembaPay;
