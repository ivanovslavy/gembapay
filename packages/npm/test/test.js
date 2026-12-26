// GembaPay SDK tests — plain Node, no dependencies. Exits 1 on the first failure.
const assert = require('assert');
const crypto = require('crypto');
const GembaPay = require('../src/index');
const { GembaPayError } = GembaPay;

let passed = 0;
async function test(name, fn) {
  try { await fn(); passed++; console.log('✓', name); }
  catch (e) { console.error('✗', name, '\n ', e.message); process.exit(1); }
}

const SECRET = 'whsec_test_secret';
const client = new GembaPay({ apiKey: 'gembapay_test_demo_key', webhookSecret: SECRET });
const body = JSON.stringify({ event: 'payment.completed', eventId: 'evt_1', payment: { orderId: 'TEST-1' } });
const now = () => Math.floor(Date.now() / 1000);
const v1 = (secret, t, b = body) => crypto.createHmac('sha256', secret).update(`${t}.${b}`).digest('hex');
const legacy = (secret, b = body) => crypto.createHmac('sha256', secret).update(b).digest('hex');

(async () => {
  console.log('── GembaPay SDK tests ──\n');

  await test('throws without apiKey', () => assert.throws(() => new GembaPay({}), GembaPayError));
  await test('test mode from key prefix', () => assert.strictEqual(client.isTestMode, true));

  // ── Signature V2 ──
  await test('V2: valid signature', () => assert.strictEqual(client.verifyWebhookV2(body, `t=${now()},v1=${v1(SECRET, now())}`), true));
  await test('V2: Buffer body', () => assert.strictEqual(client.verifyWebhookV2(Buffer.from(body), `t=${now()},v1=${v1(SECRET, now())}`), true));
  await test('V2: rotation — second v1 matches', () => {
    const t = now();
    assert.strictEqual(client.verifyWebhookV2(body, `t=${t},v1=${v1('whsec_other', t)},v1=${v1(SECRET, t)}`), true);
  });
  await test('V2: stale timestamp rejected (> 300 s)', () => { const t = now() - 301; assert.strictEqual(client.verifyWebhookV2(body, `t=${t},v1=${v1(SECRET, t)}`), false); });
  await test('V2: future timestamp rejected (> 300 s)', () => { const t = now() + 301; assert.strictEqual(client.verifyWebhookV2(body, `t=${t},v1=${v1(SECRET, t)}`), false); });
  await test('V2: tampered body rejected', () => { const t = now(); assert.strictEqual(client.verifyWebhookV2(body.replace('TEST-1', 'TEST-2'), `t=${t},v1=${v1(SECRET, t)}`), false); });
  await test('V2: wrong secret rejected', () => { const t = now(); assert.strictEqual(client.verifyWebhookV2(body, `t=${t},v1=${v1('whsec_wrong', t)}`), false); });
  await test('V2: malformed headers rejected', () => {
    for (const h of ['', 'garbage', `v1=${v1(SECRET, now())}`, `t=${now()}`, `t=abc,v1=${v1(SECRET, now())}`]) assert.strictEqual(client.verifyWebhookV2(body, h), false, h);
  });
  await test('V2: custom tolerance', () => { const t = now() - 100; assert.strictEqual(client.verifyWebhookV2(body, `t=${t},v1=${v1(SECRET, t)}`, { toleranceSec: 60 }), false); });
  await test('V2: needs webhookSecret', () => assert.throws(() => new GembaPay({ apiKey: 'gembapay_test_x' }).verifyWebhookV2(body, 't=1,v1=a'), GembaPayError));

  // ── Legacy ──
  await test('legacy: valid', () => assert.strictEqual(client.verifyWebhook(body, legacy(SECRET)), true));
  await test('legacy: "sha256=" prefix rejected (bare hex only)', () => assert.strictEqual(client.verifyWebhook(body, 'sha256=' + legacy(SECRET)), false));

  // ── parseWebhook / webhookHandler ──
  const req = (headers, b = body) => ({ headers, body: Buffer.from(b) });
  await test('parseWebhook: V2 used when present', () => {
    const t = now();
    const evt = client.parseWebhook(req({ 'x-gembapay-signature-v2': `t=${t},v1=${v1(SECRET, t)}`, 'x-gembapay-signature': 'wrong' }));
    assert.strictEqual(evt.eventId, 'evt_1');
  });
  await test('parseWebhook: invalid V2 is NOT rescued by a valid legacy signature', () => {
    assert.throws(() => client.parseWebhook(req({ 'x-gembapay-signature-v2': `t=${now() - 3600},v1=${v1(SECRET, now() - 3600)}`, 'x-gembapay-signature': legacy(SECRET) })), /Invalid webhook signature/);
  });
  await test('parseWebhook: legacy-only refused by default (1.7.0)', () => assert.throws(() => client.parseWebhook(req({ 'x-gembapay-signature': legacy(SECRET) })), /Invalid webhook signature/));
  await test('parseWebhook: legacy accepted with { requireV2: false }, only without V2', () => assert.strictEqual(client.parseWebhook(req({ 'x-gembapay-signature': legacy(SECRET) }), { requireV2: false }).event, 'payment.completed'));
  await test('parseWebhook: requireV2 refuses legacy-only', () => assert.throws(() => client.parseWebhook(req({ 'x-gembapay-signature': legacy(SECRET) }), { requireV2: true }), /Invalid/));

  const run = async (headers) => {
    let status = null, got = null;
    const res = { status(c) { status = c; return this; }, json() { return this; } };
    await client.webhookHandler(async (e) => { got = e; })(req(headers), res);
    return { status, got };
  };
  await test('webhookHandler: valid V2 → 200 + handler called', async () => {
    const t = now(); const r = await run({ 'x-gembapay-signature-v2': `t=${t},v1=${v1(SECRET, t)}` });
    assert.strictEqual(r.status, 200); assert.ok(r.got);
  });
  await test('webhookHandler: forged → 401, handler not called', async () => {
    const r = await run({ 'x-gembapay-signature-v2': `t=${now()},v1=${'a'.repeat(64)}` });
    assert.strictEqual(r.status, 401); assert.strictEqual(r.got, null);
  });
  await test('webhookHandler: legacy-only → 401 by default', async () => { const r = await run({ 'x-gembapay-signature': legacy(SECRET) }); assert.strictEqual(r.status, 401); assert.strictEqual(r.got, null); });

  // ── 1.9.8: seen(eventId), hidden key, https-only baseUrl ──
  await test('webhookHandler: seen(eventId) true → 200 duplicate, handler not called', async () => {
    let status = null, body2 = null, got = null, asked = null; const t = now();
    const res = { status(c) { status = c; return this; }, json(j) { body2 = j; return this; } };
    await client.webhookHandler(async (e) => { got = e; }, { seen: async (id) => { asked = id; return true; } })(req({ 'x-gembapay-signature-v2': `t=${t},v1=${v1(SECRET, t)}` }), res);
    assert.strictEqual(status, 200); assert.strictEqual(got, null); assert.strictEqual(asked, 'evt_1'); assert.strictEqual(body2.duplicate, true);
  });
  await test('webhookHandler: seen(eventId) false → handler called', async () => {
    let status = null, got = null; const t = now();
    const res = { status(c) { status = c; return this; }, json() { return this; } };
    await client.webhookHandler(async (e) => { got = e; }, { seen: () => false })(req({ 'x-gembapay-signature-v2': `t=${t},v1=${v1(SECRET, t)}` }), res);
    assert.strictEqual(status, 200); assert.ok(got);
  });
  await test('webhookHandler: seen is not asked for a forged webhook', async () => {
    let asked = false; let status = null;
    const res = { status(c) { status = c; return this; }, json() { return this; } };
    await client.webhookHandler(async () => {}, { seen: () => { asked = true; return true; } })(req({ 'x-gembapay-signature-v2': `t=${now()},v1=${'a'.repeat(64)}` }), res);
    assert.strictEqual(status, 401); assert.strictEqual(asked, false);
  });
  await test('apiKey and webhookSecret are not printed by util.inspect / JSON.stringify, but still readable', () => {
    const util = require('util');
    const c = new GembaPay({ apiKey: 'gembapay_live_SECRETKEY123', webhookSecret: 'whsec_SECRETWH' });
    for (const out of [util.inspect(c), JSON.stringify(c), String(Object.keys(c))]) {
      assert.ok(!out.includes('SECRETKEY123') && !out.includes('SECRETWH'), out);
    }
    assert.strictEqual(c.apiKey, 'gembapay_live_SECRETKEY123'); assert.strictEqual(c.webhookSecret, 'whsec_SECRETWH');
    c.apiKey = 'gembapay_live_other'; assert.strictEqual(c.apiKey, 'gembapay_live_other');
  });
  await test('baseUrl: http:// refused except localhost; https kept (trailing slash removed)', () => {
    assert.throws(() => new GembaPay({ apiKey: 'gembapay_test_x', baseUrl: 'http://api.example.com' }), /https/);
    assert.throws(() => new GembaPay({ apiKey: 'gembapay_test_x', baseUrl: 'not a url' }), GembaPayError);
    assert.strictEqual(new GembaPay({ apiKey: 'gembapay_test_x', baseUrl: 'http://localhost:3000/' }).baseUrl, 'http://localhost:3000');
    assert.strictEqual(new GembaPay({ apiKey: 'gembapay_test_x', baseUrl: 'https://api.example.com/' }).baseUrl, 'https://api.example.com');
  });

  // ── API methods build the right requests (transport mocked) ──
  const calls = [];
  client._request = async (method, path, b, headers) => { calls.push({ method, path, b, headers }); return { refund: { id: 'r1' }, refunds: [], paymentLink: { id: 'l1' }, paymentLinks: [] }; };
  await test('createRefund: POST /api/v1/refunds with Idempotency-Key', async () => {
    await client.createRefund({ orderId: 'O-1', amount: '5.00', reason: 'x' }, { idempotencyKey: 'key-12345678' });
    const c = calls.pop(); assert.strictEqual(c.method, 'POST'); assert.strictEqual(c.path, '/api/v1/refunds');
    assert.deepStrictEqual(c.b, { orderId: 'O-1', amount: '5.00', reason: 'x' }); assert.strictEqual(c.headers['Idempotency-Key'], 'key-12345678');
  });
  await test('createRefund: generates an Idempotency-Key when none given', async () => {
    await client.createRefund({ orderId: 'O-1' }); assert.match(calls.pop().headers['Idempotency-Key'], /^[0-9a-f-]{36}$/);
  });
  await test('createRefund: orderId required', () => assert.rejects(client.createRefund({}), /orderId is required/));
  // ── 1.9.9 (audit 26.12.2026 A26-11): the refund currency ──
  await test('createRefund: currency is sent (upper case) — the API refuses one that is not the charge currency', async () => {
    await client.createRefund({ orderId: 'O-1', amount: '5.00', currency: 'eur' }, { idempotencyKey: 'refund-O-1-currency' });
    assert.deepStrictEqual(calls.pop().b, { orderId: 'O-1', amount: '5.00', currency: 'EUR' });
  });
  await test('createRefund: no currency → no currency field (as before: the charge currency)', async () => {
    await client.createRefund({ orderId: 'O-1', amount: 2 }); assert.deepStrictEqual(calls.pop().b, { orderId: 'O-1', amount: 2 });
  });
  await test('createRefund: a malformed currency never leaves the client', async () => {
    const before = calls.length;
    await assert.rejects(client.createRefund({ orderId: 'O-1', amount: 1, currency: 'EURO' }), (e) => e instanceof GembaPayError && e.code === 'invalid_param');
    assert.strictEqual(calls.length, before);
  });
  await test('listRefunds: query string', async () => { await client.listRefunds({ orderId: 'O 1', limit: 5 }); assert.strictEqual(calls.pop().path, '/api/v1/refunds?orderId=O+1&limit=5'); });
  await test('getRefund: path encoded', async () => { await client.getRefund('a/b'); assert.strictEqual(calls.pop().path, '/api/v1/refunds/a%2Fb'); });
  await test('createPaymentLink: POST with Idempotency-Key', async () => {
    await client.createPaymentLink({ amount: 10 }); const c = calls.pop();
    assert.strictEqual(c.path, '/api/v1/payment-links'); assert.ok(c.headers['Idempotency-Key']);
  });
  await test('setPaymentLinkStatus: validates status', () => assert.rejects(client.setPaymentLinkStatus('l1', 'paused'), /status must be/));
  await test('setPaymentLinkStatus: PATCH', async () => { await client.setPaymentLinkStatus('l1', 'disabled'); const c = calls.pop(); assert.strictEqual(c.method, 'PATCH'); assert.deepStrictEqual(c.b, { status: 'disabled' }); });
  await test('deletePaymentLink: DELETE', async () => { await client.deletePaymentLink('l1'); assert.strictEqual(calls.pop().method, 'DELETE'); });
  await test('createPayment: validates params', () => assert.rejects(client.createPayment({}), /orderId is required/));
  await test('createPayment: metadata is sent as given', async () => {
    const metadata = { source: 'gembaticket', partnerRef: 'P-7K2M9Q', partnerFeePercent: '5.00', partnerFeeAmount: '2.50', eventId: 'evt-1', ticketCount: 2, vip: true };
    await client.createPayment({ orderId: 'O-M', amount: 50, currency: 'EUR', metadata }); const c = calls.pop();
    assert.deepStrictEqual(c.b.metadata, metadata);
  });
  await test('createPayment: splits validated and sent', async () => {
    const A = '0x' + '1'.repeat(40), B = '0x' + '2'.repeat(40);
    await client.createPayment({ orderId: 'O-S', amount: 5, splits: [{ address: A, bps: 500 }, { address: B, bps: 250 }] });
    assert.deepStrictEqual(calls.pop().b.splits, [{ address: A, bps: 500 }, { address: B, bps: 250 }]);
    for (const bad of [[{ address: A, bps: 6000 }, { address: B, bps: 4001 }], [{ address: A, bps: 1 }, { address: A.toUpperCase().replace('0X', '0x'), bps: 1 }], [{ address: '0x12', bps: 1 }], [{ address: A, bps: 0 }], 'x'])
      await assert.rejects(client.createPayment({ orderId: 'O-S', amount: 5, splits: bad }), (e) => e.code === 'invalid_splits');
    await client.createPayment({ orderId: 'O-S', amount: 5, splits: [] }); assert.strictEqual('splits' in calls.pop().b, false);
  });
  await test('payout addresses: challenge, template, register, list, revoke', async () => {
    await client.createPayoutChallenge({ label: 'Partner A' }); let c = calls.pop();
    assert.strictEqual(c.path, '/api/v1/payout-addresses/challenges'); assert.match(c.headers['Idempotency-Key'], /^[0-9a-f-]{36}$/);
    await client.getPayoutTemplate(); assert.strictEqual(calls.pop().path, '/api/v1/payout-addresses/portable-template');
    await client.registerPayoutAddress({ address: '0x' + '1'.repeat(40), chainId: 11155111, issuedAt: 1, signature: '0xab' }, { idempotencyKey: 'k-1' }); c = calls.pop();
    assert.strictEqual(c.path, '/api/v1/payout-addresses'); assert.strictEqual(c.headers['Idempotency-Key'], 'k-1');
    await assert.rejects(client.registerPayoutAddress({ address: '0x1' }), (e) => e.code === 'missing_param');
    await client.listPayoutAddresses({ includeRevoked: true }); assert.strictEqual(calls.pop().path, '/api/v1/payout-addresses?includeRevoked=true');
    await client.revokePayoutAddress('a/b'); c = calls.pop(); assert.strictEqual(c.method, 'DELETE'); assert.strictEqual(c.path, '/api/v1/payout-addresses/a%2Fb');
  });
  await test('createPayment: no metadata → no metadata field (as before)', async () => {
    await client.createPayment({ orderId: 'O-N', amount: 5 }); assert.strictEqual('metadata' in calls.pop().b, false);
    await client.createPayment({ orderId: 'O-N', amount: 5, metadata: {} }); assert.strictEqual('metadata' in calls.pop().b, false);
  });
  await test('createPayment: invalid metadata rejected before any request', async () => {
    const before = calls.length;
    for (const metadata of ['x', ['a'], { a: { b: 1 } }, { 'a-b': '1' }, { orderId: 'X' }, { a: NaN }, { a: 'x'.repeat(501) }, { a: 'line\nbreak' },
      Object.fromEntries(Array.from({ length: 21 }, (_, i) => ['k' + i, 'v'])), Object.fromEntries(Array.from({ length: 10 }, (_, i) => ['k' + i, 'v'.repeat(450)]))]) {
      await assert.rejects(client.createPayment({ orderId: 'O-B', amount: 5, metadata }), (e) => e.code === 'invalid_metadata', JSON.stringify(metadata).slice(0, 40));
    }
    assert.strictEqual(calls.length, before);
  });
  await test('getPartnerStatement: GET with month + partnerRef, returns the statement', async () => {
    const orig = client._request;
    client._request = async (m, p) => { calls.push({ method: m, path: p }); return { success: true, statement: { month: '2026-12', partners: [] } }; };
    try {
      const st = await client.getPartnerStatement({ month: '2026-12', partnerRef: 'P 1' });
      const c = calls.pop(); assert.strictEqual(c.method, 'GET'); assert.strictEqual(c.path, '/api/merchant/partner-statements?month=2026-12&partnerRef=P+1');
      assert.strictEqual(st.month, '2026-12');
      await assert.rejects(client.getPartnerStatement({ month: '2026-13' }), /YYYY-MM/);
      await assert.rejects(client.downloadPartnerStatement({ month: '2026-12', format: 'xlsx' }), /format/);
      await assert.rejects(client.downloadPartnerStatement({ month: '2026-12', lang: 'de' }), /lang/);
    } finally { client._request = orig; }
  });
  await test('createPayment: expiresInMinutes is sent as given', async () => {
    await client.createPayment({ orderId: 'O-3', amount: 5, currency: 'EUR', expiresInMinutes: 30 }); const c = calls.pop();
    assert.strictEqual(c.b.expiresInMinutes, 30);
  });
  await test('createPayment: a bad expiresInMinutes never leaves the client', async () => {
    for (const v of [4, 1441, 30.5, '30', NaN]) await assert.rejects(client.createPayment({ orderId: 'x', amount: 1, expiresInMinutes: v }), /expiresInMinutes/);
  });
  await test('createPayment: currency defaults to EUR when omitted (1.7.2), an explicit USD is kept', async () => {
    await client.createPayment({ orderId: 'O-4', amount: 7 }); assert.strictEqual(calls.pop().b.currency, 'EUR');
    await client.createPayment({ orderId: 'O-5', amount: 7, currency: 'USD' }); assert.strictEqual(calls.pop().b.currency, 'USD');
  });
  await test('createPayment: POST /api/merchant/payment-request with the four documented fields', async () => {
    await client.createPayment({ orderId: 'O-2', amount: 12.5, currency: 'EUR', description: 'd' }); const c = calls.pop();
    assert.strictEqual(c.method, 'POST'); assert.strictEqual(c.path, '/api/merchant/payment-request');
    assert.deepStrictEqual(c.b, { orderId: 'O-2', amount: 12.5, currency: 'EUR', description: 'd' });
  });
  await test('getPayment / getPaymentStatus: merchant endpoints, orderId encoded', async () => {
    await client.getPayment('A/1'); assert.strictEqual(calls.pop().path, '/api/merchant/payment/A%2F1');
    await client.getPaymentStatus('A/1'); assert.strictEqual(calls.pop().path, '/api/merchant/payment-status/A%2F1');
  });
  await test('getStats: GET /api/merchant/stats', async () => { await client.getStats(); assert.strictEqual(calls.pop().path, '/api/merchant/stats'); });
  await test('listTransactions: refused locally (dashboard-only endpoint), no request made', async () => {
    const n = calls.length;
    await assert.rejects(client.listTransactions(), (e) => e.code === 'not_available_with_api_key');
    assert.strictEqual(calls.length, n);
  });

  // ── Subscriptions ──
  await test('createPlan: POST /api/subscriptions, isTestMode stripped (key decides)', async () => {
    await client.createPlan({ name: 'Pro', amount: 19.99, currency: 'EUR', interval: 'month', isTestMode: false });
    const c = calls.pop(); assert.strictEqual(c.method, 'POST'); assert.strictEqual(c.path, '/api/subscriptions');
    assert.deepStrictEqual(c.b, { name: 'Pro', amount: 19.99, currency: 'EUR', interval: 'month' });
  });
  await test('createPlan: validates name and amount', async () => {
    await assert.rejects(client.createPlan({ amount: 1 }), /name is required/);
    await assert.rejects(client.createPlan({ name: 'x', amount: 0 }), /amount must be/);
  });
  await test('listPlans: GET /api/subscriptions', async () => { await client.listPlans(); const c = calls.pop(); assert.strictEqual(c.method, 'GET'); assert.strictEqual(c.path, '/api/subscriptions'); });
  await test('subscribe: POST /api/subscriptions/plan/:token/subscribe', async () => {
    await client.subscribe('tok', { email: 'a@b.c', method: 'stripe', firstChargeDiscount: { percent: 20 } }); const c = calls.pop();
    assert.strictEqual(c.path, '/api/subscriptions/plan/tok/subscribe');
    assert.deepStrictEqual(c.b, { email: 'a@b.c', method: 'stripe', firstChargeDiscount: { percent: 20 } });
  });
  await test('repricePlan: POST …/reprice { amount }', async () => {
    await client.repricePlan('tok', 34.99); const c = calls.pop();
    assert.strictEqual(c.path, '/api/subscriptions/plan/tok/reprice'); assert.deepStrictEqual(c.b, { amount: 34.99 });
  });
  await test('cancelSubscription: POST /api/subscriptions/subscribers/:id/cancel', async () => {
    await client.cancelSubscription('s1'); assert.strictEqual(calls.pop().path, '/api/subscriptions/subscribers/s1/cancel');
  });
  await test('changeSubscriptionPlan: planToken + Idempotency-Key', async () => {
    await client.changeSubscriptionPlan('s1', 'p2', { idempotencyKey: 'chg-12345678' }); const c = calls.pop();
    assert.strictEqual(c.path, '/api/subscriptions/subscribers/s1/change-plan'); assert.deepStrictEqual(c.b, { planToken: 'p2' });
    assert.strictEqual(c.headers['Idempotency-Key'], 'chg-12345678');
  });
  await test('cancelScheduledPlanChange: …/change-plan/cancel with a generated Idempotency-Key', async () => {
    await client.cancelScheduledPlanChange('s1'); const c = calls.pop();
    assert.strictEqual(c.path, '/api/subscriptions/subscribers/s1/change-plan/cancel'); assert.match(c.headers['Idempotency-Key'], /^[0-9a-f-]{36}$/);
  });

  // ── Transport: error bodies as the API really sends them (https mocked) ──
  const https = require('https');
  const { EventEmitter } = require('events');
  const realRequest = https.request;
  const fakeHttps = (status, text) => {
    https.request = (opts, cb) => {
      const req = new EventEmitter();
      req.write = () => {}; req.setTimeout = () => {}; req.destroy = () => {};
      req.end = () => { const res = new EventEmitter(); res.statusCode = status; cb(res); res.emit('data', Buffer.from(text)); res.emit('end'); };
      return req;
    };
  };
  const raw = new GembaPay({ apiKey: 'gembapay_test_demo_key' });
  try {
    await test('errors: {error, code} → message + code + body', async () => {
      fakeHttps(400, JSON.stringify({ error: 'No payment method is enabled for this merchant.', code: 'NO_PAYMENT_METHOD' }));
      await assert.rejects(raw.createPayment({ orderId: 'x', amount: 1 }), (e) => e.statusCode === 400 && e.code === 'NO_PAYMENT_METHOD' && /No payment method/.test(e.message) && e.body.code === 'NO_PAYMENT_METHOD');
    });
    await test('errors: KYC 403 keeps the `error` text as message', async () => {
      fakeHttps(403, JSON.stringify({ error: 'KYC verification required', message: 'Please complete KYC verification to use the API', kycStatus: 'pending' }));
      await assert.rejects(raw.getStats(), (e) => e.statusCode === 403 && e.message === 'KYC verification required' && e.body.kycStatus === 'pending');
    });
    await test('errors: Limited-mode 403 daily_limit_reached → code + limits in body', async () => {
      fakeHttps(403, JSON.stringify({ error: 'Daily limit reached', code: 'daily_limit_reached', message: 'This payment would exceed the daily limit of 100 €', kycTier: 'limited', limits: { monthlyCapEur: 3000, dailyCapEur: 100, monthUsedEur: 40, dayUsedEur: 60 } }));
      await assert.rejects(raw.createPayment({ orderId: 'x', amount: 50, currency: 'EUR' }), (e) => e.statusCode === 403 && e.code === 'daily_limit_reached' && e.message === 'Daily limit reached' && e.body.limits.dailyCapEur === 100);
    });
    await test('errors: plain-text 429 from the per-IP limiter → rate_limited', async () => {
      fakeHttps(429, 'Too many requests from this IP, please try again later.');
      await assert.rejects(raw.getStats(), (e) => e.statusCode === 429 && e.code === 'rate_limited' && /Too many requests/.test(e.message));
    });
    await test('success: JSON body resolved', async () => {
      fakeHttps(201, JSON.stringify({ success: true, orderId: 'x', paymentUrl: 'https://payment.gembapay.com/checkout/t' }));
      const r = await raw.createPayment({ orderId: 'x', amount: 1 }); assert.strictEqual(r.paymentUrl, 'https://payment.gembapay.com/checkout/t');
    });
    await test('downloadPartnerStatement: binary body returned as a Buffer, byte for byte', async () => {
      const pdf = Buffer.concat([Buffer.from('%PDF-1.3\n'), Buffer.from([0xe2, 0x80, 0xa6, 0xff, 0x00, 0x9c])]);
      https.request = (opts, cb) => {
        const req = new EventEmitter(); req.write = () => {}; req.setTimeout = () => {}; req.destroy = () => {};
        req.end = () => { const res = new EventEmitter(); res.statusCode = 200; cb(res); res.emit('data', pdf.subarray(0, 10)); res.emit('data', pdf.subarray(10)); res.emit('end'); };
        req.opts = opts; return req;
      };
      const out = await raw.downloadPartnerStatement({ month: '2026-12', format: 'pdf' });
      assert.ok(Buffer.isBuffer(out)); assert.ok(out.equals(pdf));
    });
    await test('downloadPartnerStatement: an error is still a GembaPayError', async () => {
      fakeHttps(400, JSON.stringify({ error: 'month must be YYYY-MM (2020-2100)' }));
      await assert.rejects(raw.downloadPartnerStatement({ month: '2019-12', format: 'csv' }), (e) => e.statusCode === 400 && /month/.test(e.message));
    });
    await test('JSON split across chunks inside a multi-byte character still parses', async () => {
      const b = Buffer.from(JSON.stringify({ success: true, orderId: 'Ü-€', paymentUrl: 'u' }));
      https.request = (opts, cb) => {
        const req = new EventEmitter(); req.write = () => {}; req.setTimeout = () => {}; req.destroy = () => {};
        req.end = () => { const res = new EventEmitter(); res.statusCode = 201; cb(res); for (const byte of b) res.emit('data', Buffer.from([byte])); res.emit('end'); };
        return req;
      };
      const r = await raw.createPayment({ orderId: 'x', amount: 1 }); assert.strictEqual(r.orderId, 'Ü-€');
    });
  } finally { https.request = realRequest; }

  // ── 1.9.9 (audit 26.12.2026 A26-102): http://localhost really works; the timeout covers the whole request ──
  const http = require('http');
  const local = (handler, host = '127.0.0.1') => new Promise((resolve) => { const srv = http.createServer(handler); srv.listen(0, host, () => resolve(srv)); });
  await test('baseUrl http://localhost: the request goes over http (it was always sent with https)', async () => {
    const srv = await local((q, r) => { r.writeHead(200, { 'content-type': 'application/json' }); r.end(JSON.stringify({ success: true, stats: { totalRevenue: 1 } })); }, 'localhost');
    try {
      const c = new GembaPay({ apiKey: 'gembapay_test_demo_key', baseUrl: `http://localhost:${srv.address().port}` });
      const r = await c.getStats(); assert.strictEqual(r.stats.totalRevenue, 1);
    } finally { srv.close(); }
  });
  await test('timeout: a slowly dripping answer is cut at `timeout` (total time, not only inactivity)', async () => {
    const srv = await local((q, r) => {
      r.writeHead(200, { 'content-type': 'application/json' });
      const body = JSON.stringify({ success: true, pad: 'x'.repeat(20) }); let i = 0;
      const iv = setInterval(() => { if (i < body.length) r.write(body[i++]); else { clearInterval(iv); r.end(); } }, 60);
      r.on('close', () => clearInterval(iv));
    });
    try {
      const c = new GembaPay({ apiKey: 'gembapay_test_demo_key', baseUrl: `http://127.0.0.1:${srv.address().port}`, timeout: 400 });
      const t0 = Date.now();
      await assert.rejects(c.getStats(), (e) => e instanceof GembaPayError && e.code === 'timeout');
      assert.ok(Date.now() - t0 < 1500, `cut after ${Date.now() - t0} ms`);
    } finally { srv.close(); }
  });
  await test('engines: node >= 18 (crypto.randomUUID needs 14.17+; 14 and 16 are end-of-life)', () => {
    assert.strictEqual(require('../package.json').engines.node, '>=18');
  });

  // ── 1.9.9 types (audit 26.12.2026 A26-102, A26-44): every webhook event of the API is typed ──
  await test('types: the 14 webhook events incl. subscription.cancel_scheduled and payment.refund_failed', () => {
    const dts = require('fs').readFileSync(require('path').join(__dirname, '../src/index.d.ts'), 'utf8');
    const m = /export type WebhookEventType =([^;]+);/.exec(dts); assert.ok(m, 'WebhookEventType');
    const listed = [...m[1].matchAll(/'([a-z_.]+)'/g)].map((x) => x[1]);
    const all = ['payment.completed', 'payment.refunded', 'payment.refund_failed', 'payment.failed', 'payment.expired', 'dispute.created', 'dispute.closed',
      'subscription.activated', 'subscription.payment', 'subscription.payment_failed', 'subscription.canceled', 'subscription.plan_changed',
      'subscription.plan_change_scheduled', 'subscription.cancel_scheduled'];
    assert.deepStrictEqual([...listed].sort(), [...all].sort());
    assert.match(dts, /interface PaymentRefundFailedEvent[\s\S]*previousStatus: 'succeeded' \| 'pending'/);
    assert.match(dts, /failureCode: RefundFailureCode \| null/);
    assert.match(dts, /providerFailureCode: string \| null/);
    assert.match(dts, /charge currency[^\n]*\n\s*currency\?: string;/i, 'CreateRefundParams.currency');
    assert.match(dts, /amountPaid\?: number;/);
  });

  // ── 1.9.12 types (audit 26.12.2026 UX-42): the short payment reference GP-XXXXXXXX on the create/get answers and webhooks ──
  await test('types: shortRef on PaymentResponse, Order and every payment webhook payload', () => {
    const dts = require('fs').readFileSync(require('path').join(__dirname, '../src/index.d.ts'), 'utf8');
    assert.match(dts, /interface PaymentResponse \{[^}]*shortRef\?: string;/);
    assert.match(dts, /interface Order \{[^}]*shortRef\?: string \| null;/);
    assert.match(dts, /interface PaymentSummary \{[^}]*shortRef\?: string \| null;/);
    for (const ev of ['PaymentCompletedEvent', 'PaymentFailedEvent', 'PaymentExpiredEvent']) {
      assert.match(dts, new RegExp(`interface ${ev} extends WebhookEnvelope \\{[\\s\\S]*?shortRef\\?: string \\| null;[\\s\\S]*?\\n  \\}`), ev);
    }
  });

  // ── Signature exactly as the GembaPay server builds it (body serialised once, t in seconds) ──
  await test('V2: payload with unicode signed like the server verifies', () => {
    const payload = { event: 'payment.completed', eventId: 'evt_x', payment: { orderId: 'Ü-1 €', note: 'кирилица "quotes" 🎉' } };
    const b = JSON.stringify(payload); const t = now();
    const header = `t=${t},v1=${crypto.createHmac('sha256', SECRET).update(`${t}.${b}`).digest('hex')}`;
    assert.strictEqual(client.verifyWebhookV2(Buffer.from(b, 'utf8'), header), true);
  });

  console.log(`\n── All ${passed} tests passed ──`);
})();
