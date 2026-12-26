# Security Policy

[Back to README](README.md)

---

## Reporting Vulnerabilities

If you discover a security vulnerability in GembaPay, please report it responsibly.

**Contact:** security@gembapay.com (also published in https://gembapay.com/.well-known/security.txt) or the form at
https://gembapay.com/contact. Reports in English or Bulgarian.

**Guidelines:**
- Do not disclose vulnerabilities publicly until they have been addressed
- Provide detailed information to help us reproduce and fix the issue
- Allow reasonable time for us to investigate and patch the vulnerability

---

## API Security

**Authentication**
- JWT tokens for session management
- API key authentication for merchant requests, with separate test and live credentials
- Separate authentication for admin functions
- Optional two-factor authentication (2FA) for merchant dashboard login — authenticator app (TOTP) or 6-digit email code, with one-time backup codes; TOTP secrets are encrypted at rest
- Leaked-password check at sign-in: Cloudflare compares the credentials (hashed) with known data breaches; when the password has leaked, the sign-in also needs a one-time code e-mailed to the account (even without 2FA), the dashboard shows a notice until the password is changed, and a warning e-mail is sent (at most once per 24 h). The signal can only add a step, never remove one
- Re-authentication ("Confirm it's you") for sensitive actions: connecting or disconnecting Stripe or PayPal, changing the webhook URL, secret or events, creating or deleting API keys and changing their permissions, payment methods, a new website address, KYC submission, subscription plans and plan changes from a dashboard session (API keys unaffected), turning 2FA on or off and pairing a Tap to Pay phone need the current password (and the 2FA code when 2FA is on; an authenticator or e-mailed code is accepted once); a confirmation is valid for 10 minutes and every such change is confirmed by e-mail. Since 27.12.2026 that e-mail names exactly what changed and how it was confirmed (password, password + authenticator app, e-mailed code or backup code, or an e-mailed code alone for an account without a password); turning two-factor on or off and signing out on all devices send one too, and every e-mail GembaPay sends has a plain-text part next to the HTML
- Passwords: at least 10 characters, not a common password, not the e-mail address, and not found in known data breaches (Have I Been Pwned range API with k-anonymity — only the first 5 characters of the password's SHA-1 hash leave our servers); a password change inside the dashboard signs out every other session
- Only failed sign-ins count toward the sign-in limits
- Sign-in and code endpoints are rate-limited at Cloudflare and protected by Cloudflare Turnstile

**Data Protection**
- TLS/HTTPS encryption for all traffic
- Password hashing using bcrypt
- Sensitive data encryption at rest
- Card details are never seen or stored by GembaPay — they are handled exclusively by our PCI-DSS certified payment processors

**Request Security**
- Rate limiting on all endpoints
- One spelling per route: paths in another letter case, with empty or dot segments or percent-encoded letters are refused, and the Cloudflare rules compare paths without letter case, so path-based protection cannot be bypassed by spelling
- Payment providers' internal errors are never passed on in API answers or shown in the dashboard or checkout
- CORS policy enforcement
- Input validation and sanitization
- SQL injection prevention (Prisma ORM)

**Infrastructure**
- Every host is served through Cloudflare (WAF, DDoS protection, TLS 1.3); the origin servers accept HTTPS only from Cloudflare, authenticated with GembaPay's own client certificate (Authenticated Origin Pulls with a GembaPay certificate authority, not Cloudflare's shared certificate)
- HSTS for one year on all subdomains; a strict Content Security Policy with a new nonce on every response on gembapay.com; the hosted checkout cannot be framed
- SPF `-all`, DKIM and DMARC `reject` for gembapay.com, MTA-STS enforced
- Automatic failover to a standby server in a second EU data centre, confirmed by an independent witness and Cloudflare health checks; a primary that can reach neither the witness nor the standby turns read-only within 45 seconds (split-brain protection)
- Database replication over TLS 1.3 with certificates verified on both sides against GembaPay's own certificate authority; an alert when the standby falls behind
- Encrypted backups kept off-site (decryption key held offline), including a continuous encrypted off-site backup of every database change with point-in-time recovery — a full restore and a restore to an exact second were tested in December 2026; the servers can only add to the backup store, never read it back or delete from it
- Least-privilege database access: the application's login can only read and write records (no schema changes — migrations run through a separate login), the internal SQL console uses its own read-only login without access to secrets, and database connections are limited per application with a reserve kept for GembaPay
- Hard deadlines on every outgoing call (PayPal, merchant webhooks, Cloudflare Turnstile), so a slow or silent party cannot hold the platform
- The monthly website check of approved merchants runs in a throwaway, locked-down browser container with no access to the internal network
- All GembaPay services run on Node.js 22 LTS
- The GembaPay Tap app (since 0.3.6; current 0.3.7) pins the API's certificate authorities, blocks screen capture, and "Disconnect this phone" revokes the phone's key on the server; since 0.3.7 a cancelled sale stays on the phone until GembaPay confirms the cancellation, and the app asks for no Bluetooth permissions

**Webhook Security**
- HMAC-SHA256 signature verification on every outgoing event
- Replay attack prevention
- Each delivery attempt: 15-second idle timeout, 20-second total deadline, the answer read up to 64 KB; redirects are not followed
- Bounded retries: 3 immediate attempts, then about once an hour for 72 hours

**Payment Link Integrity**
- Single-use links are atomically reserved for one payer while a checkout is in progress (about 35 minutes, longer only while that payer's card session is still open), so they cannot be paid twice — a concurrent checkout is rejected until the reservation expires (it expires automatically if the payer does not complete)
- Multi-use links enforce their usage-count and total-amount limits; the limits count the payment being made and every checkout of the link that is still open (each holds its share until it is paid or ends, under a lock on the link — since 26.12.2026)
- Extra payments: the first completed payment claims a single-use link; a payment a link can no longer take (a second payment on a paid single-use link, or one past a multi-use limit) is excluded from the link's usage total and, for card and PayPal, refunded to the payer in full automatically (`refund.source: "system"`; GembaPay's fee is not returned), and the merchant is notified; if the provider refuses the refund, it stays flagged for the merchant to refund
- A single payment is at most 1,000,000 EUR or its equivalent

---

## Payment Handling

GembaPay never holds, controls, or has access to merchant or customer funds. Every payment is
executed by Stripe or PayPal — licensed payment institutions — and settles directly into the
merchant's own connected account. This means GembaPay cannot freeze, seize, or redirect a payment,
and a compromise of GembaPay cannot move merchant funds.

Refunds, reversals, and chargebacks are handled under the rules of the merchant's payment
provider.

**One order, one payment (since 26.12.2026).** Every step that starts or takes money for an order (opening a card page,
creating a PayPal order, capturing a PayPal payment) runs under one lock per order, shared by both servers. The checkout
keeps at most one open card session and one PayPal order per order; a PayPal payment is captured only after the order's
card page has been closed, and never when that card page has already been paid or the order is paid in any other way; no
card page opens while a PayPal payment is being completed. A second payment that still gets through, or money that does
not match the order, is refunded to the customer in full automatically; GembaPay's platform fee is not returned (Terms 6.5).

---

## Infrastructure Security

**Server Security**
- Regular security updates
- Firewall configuration
- DDoS protection (Cloudflare)
- Access logging and monitoring

**Database Security**
- Encrypted connections
- Encrypted off-site backups with continuous archiving (point-in-time recovery, tested) and streaming replication to a failover host
- Separate logins: the application can only read and write records, migrations use their own login, per-application connection limits
- Query parameterization

---

## Known Limitations

**Third-Party Dependencies**
- Payment availability depends on the uptime of Stripe and PayPal
- Provider-side risk checks may decline an otherwise valid payment
- Changes to provider terms or APIs may require merchant-side updates

**Operational**
- Webhook delivery is retried, but merchants should treat the payment status endpoint as the
  authoritative source of truth
- Card payments are charged in the order currency, so the customer pays exactly the requested amount. The USD
  reporting amount uses GembaPay's rate when the payment request is created, and a PayPal payment in a currency PayPal
  does not take is charged in EUR at GembaPay's rate when the customer starts the PayPal payment; the provider's own
  settlement rate can differ
