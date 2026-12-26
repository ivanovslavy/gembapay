# Tap to Pay — accept cards in person on an Android phone

[Back to Documentation Index](README.md)

---

GembaPay Tap to Pay turns the merchant's own Android phone into a contactless card reader. The customer taps a
contactless card, or a phone or watch with Google Pay or Apple Pay, on the back of the merchant's phone (Revolut Pay,
offered on the online checkout, is not available in person). The payment is
processed by **Stripe Terminal (Tap to Pay on Android)** and settles **directly into the merchant's own Stripe account**,
like every GembaPay card payment.

- No card terminal to buy or rent, no extra device, no setup fee and no monthly fee.
- The fee is the usual GembaPay fee for a card payment: **1% + €0.20 per payment**. Stripe's processing fee for
  in-person payments is charged separately by Stripe, as for online card payments.
- Every sale appears in the dashboard with the online payments and is refunded the same way.

> **Fiscal receipts (Bulgaria):** Tap to Pay replaces the bank's POS card terminal, not the cash register. A sale made
> in person still needs a fiscal receipt under the merchant's own obligations.

---

## Requirements

**The merchant's phone** (Stripe's requirements for Tap to Pay on Android):

| Requirement | |
|---|---|
| Android | 13 or later, unmodified manufacturer OS, a security update from the last 12 months |
| Hardware | a working built-in NFC sensor, an ARM processor |
| Google | Google Mobile Services and the Google Play Store app installed |
| Device state | not rooted, bootloader locked, **Developer options turned off** |
| While paying | internet connection; no screen recording and no apps drawing over the screen |

iPhone is not supported yet. Android emulators are not supported by Stripe.

**The GembaPay account:**

- A Stripe account connected through GembaPay is required. Test mode works for every account with a connected
  Stripe account.
- Live payments need a verified account (see [Merchant verification](../README.md#merchant-verification)); the
  limits of the Limited mode apply to in-person payments too. A suspended account cannot take live payments.
- Tap to Pay is available where Stripe offers Tap to Pay on Android for the merchant's Stripe account country.

---

## Install the app

The GembaPay Tap app (`com.gembapay.tap`) is installed directly until it is published on Google Play:

- from the website: **https://gembapay.com/tap-to-pay** (download button), or
- from GitHub Releases: **https://github.com/ivanovslavy/gembapay/releases** (tag `tap-android-v…`).

Android asks once to allow installing apps from the browser you downloaded it with. Every release lists the SHA-256 of
the APK and of the signing certificate:

| | |
|---|---|
| Signing certificate SHA-256 | `1e22fc3d549fbfe8b80a0bc17d354edb52395e3d149b7ffaee2d3c6ffdceeb0c` |

Updates install over the previous version and keep the pairing.

From 0.3.6 the app accepts the GembaPay API only through its known certificate authorities (certificate pinning) and
blocks screenshots and screen recording of its own screen (amounts, pairing code). The release build is minified (R8).

0.3.7 (26.12.2026): **Cancel sale** keeps the sale on the phone until GembaPay confirms the cancellation (no answer →
the cancellation is saved and sent again automatically, also after a restart), so a sale can never be lost or paid
twice; the reader starts again by itself after a network or server error; a failed sales list says so instead of
looking empty; the app no longer asks for Bluetooth permissions (Tap to Pay does not need them).

---

## Connect the phone

1. In the merchant dashboard open **Tap to Pay → Connect a phone** and confirm with your current password (and the
   two-factor code when 2FA is on). A single-use code `XXXX-XXXX` appears; it is valid for 10 minutes.
2. Type the code in the app.
3. Allow location access when the app asks (a Stripe requirement for card readers).

The phone receives its own device key. That key can **only** take Tap to Pay payments and read the account's
**last 20 Tap to Pay sales** (the list in the app) — it cannot read or change anything else in the account. On the
phone it is kept encrypted in the Android Keystore and is excluded from backups; GembaPay stores only its hash. The
dashboard lists every connected phone with the time it was last used, and **Disconnect** revokes it at once.
**Disconnect this phone** in the app does the same from the phone: it revokes the key on the server and forgets it on
the phone (offline, the phone still forgets it and asks you to remove it in the dashboard).

Because pairing needs the current password (and the two-factor code with 2FA on), a stolen dashboard session alone
cannot connect another phone. **All** connected phones are disconnected automatically on a password reset, on
**Sign out everywhere**, and when the account is suspended; they are then paired again from the dashboard.

---

## Take a payment

1. Enter the amount in EUR (minimum €0.50) and, optionally, what it is for. Both `12,50` and `12.50` work, and
   thousands separators as written in your language (`1.234,50`, `1,234.50`); an ambiguous amount is refused with a
   clear message.
2. Tap **Charge**. Stripe's payment screen opens.
3. The customer holds the card or phone **flat and still on the back of the phone until the beep** (about 2 seconds).
   A phone or watch works best **back to back**, moved slowly — the NFC antennas sit in different places.
4. The app shows **Paid** and the sale appears in the dashboard.

If the connection drops while a sale is being created, **trying again continues the same sale** (the same payment key
is reused), and **Cancel sale** cancels exactly that sale — nothing is charged twice and no sale is left open.

If a card is not read (moved too early, or timed out), the app reopens the payment screen for the **same** sale, up to
two times. A card that was not read never reaches Stripe or the bank, so nothing is charged twice. The merchant can
then try again or cancel the sale.

The switch between **test mode** and **live mode** (real money) is in the app; live mode asks for confirmation. In test
mode Stripe accepts only its test cards — a real card is declined with `test_mode_live_card` and is never sent to the
bank.

---

## In the dashboard and the API

- Each sale is a payment request with an order id starting with **`TAP-`**, currency EUR.
- The payment method shows as **Tap to Pay** (`card_present`) or as the wallet used (`google_pay`, `apple_pay`).
- Refunds: from the dashboard or with `POST /api/v1/refunds` (Refunds API), exactly as for online card payments.
- Webhooks: the usual `payment.completed` (and `payment.refunded` when it is switched on); a sale cancelled in the app
  sends `payment.expired` (reason `canceled`) when that event is on. The payment metadata carries
  `channel: "tap_to_pay"`. See [Webhooks](webhooks.md).

---

## Privacy and security

- Card data is read and processed only by Stripe's Tap to Pay component; neither the GembaPay app nor the GembaPay
  servers ever see the card number.
- The app sends GembaPay the amount and the description of each sale. When pairing, it sends the phone's name
  (manufacturer and model), which is shown in the dashboard.
- When a payment fails on the phone, the app sends GembaPay the error stage, code and message, Stripe's decline code,
  API error code and payment id when there are any, the mode (test/live), the app version and the Android version
  (no card data), so that support can see what went wrong. The report is stored with the paired phone, so its
  model is known from the name sent at pairing.
- With its device key the app can read the account's last 20 Tap to Pay sales (shown in the app) and nothing else.
- The app needs internet, NFC and location (location only while preparing the reader — a Stripe requirement).
