# Security Policy

[Back to README](README.md)

---

## Reporting Vulnerabilities

If you discover a security vulnerability in GembaPay, please report it responsibly.

**Contact:** https://gembapay.com/contact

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
- Re-authentication ("Confirm it's you") for sensitive actions: connecting or disconnecting Stripe or PayPal, changing the webhook URL, secret or events, creating or deleting API keys and changing their permissions, payment methods, a new website address, KYC submission, subscription plans and plan changes from a dashboard session (API keys unaffected), turning 2FA on or off and pairing a Tap to Pay phone need the current password (and the 2FA code when 2FA is on; an authenticator or e-mailed code is accepted once); a confirmation is valid for 10 minutes and every such change is confirmed by e-mail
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
- Database replication over TLS 1.3 with certificates verified on both sides against GembaPay's own certificate authority; an alert when the standby falls behind; encrypted backups kept off-site
- The GembaPay Tap app (0.3.6) pins the API's certificate authorities, blocks screen capture, and "Disconnect this phone" revokes the phone's key on the server

**Webhook Security**
- HMAC-SHA256 signature verification on every outgoing event
- Replay attack prevention
- Timeout handling and bounded retries

**Payment Link Integrity**
- Single-use links are atomically reserved for one payer while a checkout is in progress, so they cannot be paid twice — a concurrent checkout is rejected until the short reservation expires (it expires automatically if the payer does not complete)
- Duplicate-payment detection: the first completed payment claims a single-use link; any later payment is flagged as a refundable overpayment, excluded from the link's usage total, and the merchant is notified
- Multi-use links enforce their usage-count and total-amount limits

---

## Payment Handling

GembaPay never holds, controls, or has access to merchant or customer funds. Every payment is
executed by Stripe or PayPal — licensed payment institutions — and settles directly into the
merchant's own connected account. This means GembaPay cannot freeze, seize, or redirect a payment,
and a compromise of GembaPay cannot move merchant funds.

Refunds, reversals, and chargebacks are handled under the rules of the merchant's payment
provider.

---

## Infrastructure Security

**Server Security**
- Regular security updates
- Firewall configuration
- DDoS protection (Cloudflare)
- Access logging and monitoring

**Database Security**
- Encrypted connections
- Regular backups and streaming replication to a failover host
- Access control lists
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
- Exchange rates for multi-currency pricing are taken at the moment of checkout and may move
  between quote and settlement
