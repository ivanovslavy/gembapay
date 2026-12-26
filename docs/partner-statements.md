# Partner statements

A monthly statement of the payments your **partners** (affiliates, resellers, ticket outlets…) brought you,
with their commission — built by GembaPay from the [`metadata`](api-reference.md#metadata) you send with each
payment request. It does not depend on the system that sent the metadata: the same statement can be pulled
from GembaPay at any time, from the dashboard or the API.

## What you send

Two metadata keys drive the statement:

| Key | Meaning |
|-----|---------|
| `partnerRef` | The partner's code, e.g. `P-7K2M9Q`. Payments without it are not partner sales and are not listed. |
| `partnerFeeAmount` | The partner's commission for this order, a decimal string in the order currency, e.g. `"2.50"`. Missing or not a plain number → `0`. |

Shown on the lines when present: `partnerFeePercent`, `eventId`, `ticketCount`, `source`.

```json
"metadata": { "source": "gembaticket", "partnerRef": "P-7K2M9Q", "partnerFeePercent": "5.00",
              "partnerFeeAmount": "2.50", "eventId": "evt-123", "ticketCount": 2 }
```

## The rules

- **Month:** a calendar month in **UTC**. A sale counts in the month the payment completed.
- **Mode:** test and live are never mixed. The dashboard has a Live / Test switch; through the API the key
  decides (a test key sees test payments only).
- **Sales:** your completed payments whose payment request carries `metadata.partnerRef` (a payment that was
  refunded later is still a sale of its month).
- **Commission = `partnerFeeAmount`** of each **card or PayPal** payment, in the order currency.
- **Captured in another currency** (since 26.12.2026): a PayPal payment captured in a different currency than
  the order (PayPal does not take every currency) is listed in the **captured** currency and amount, and its
  commission is converted at that capture's own rate (captured ÷ ordered). Its refunds are made in the same
  captured currency, so the sale, its commission and its refund now net out. Example: order 500 RON with
  commission 50 RON, captured as €100.50 → sale €100.50, commission €10.05; a full refund reverses €10.05.
- **Refunds** are negative lines in the month the refund succeeded: a **full** refund reverses the whole
  commission of that payment; a **partial** refund reverses the same share as the refunded amount
  (commission × refunded ÷ paid). Example: €50 order, commission €2.50, €10 refunded → refund line −€10.00,
  commission −€0.50.
- **Totals** per partner and per currency: sales, gross, refunds, refunded amount, net amount, commission,
  refunded commission, **net commission**. Amounts in different currencies are never added together.

## In the dashboard

**Merchant dashboard → Partner statements**: pick the month and Live / Test. Each partner shows its totals;
open a partner for the lines. Download **CSV** or **PDF** for one partner or for all partners (labels in
English, Bulgarian or Spanish — the dashboard language).

The transactions page shows the metadata of each payment, and the transactions CSV has a *Metadata* column. The CSV
(dashboard → Transactions → Export) has the columns Date, Order ID, Amount (EUR), Charged amount, Currency, Method,
Network, Status, Reference, Metadata and Mode — labels and statuses in the dashboard language, amounts as plain numbers
with a dot as decimal separator and the currency in its own column.

## Through the API

`GET /api/merchant/partner-statements` — API key.

| Parameter | Required | Meaning |
|-----------|----------|---------|
| `month` | yes | `YYYY-MM` |
| `partnerRef` | no | Only this partner (exact match). Default: all partners. |
| `format` | no | `json` (default), `csv` or `pdf` |
| `lang` | no | Labels of the CSV / PDF: `en` (default), `bg`, `es` |

```bash
curl "https://api.gembapay.com/api/merchant/partner-statements?month=2026-12&partnerRef=P-7K2M9Q" \
  -H "Authorization: Bearer $GEMBAPAY_API_KEY"
```

```json
{
  "success": true,
  "statement": {
    "month": "2026-12",
    "mode": "live",
    "partnerRef": "P-7K2M9Q",
    "generatedAt": "2026-12-31T23:59:59.000Z",
    "partners": [
      {
        "partnerRef": "P-7K2M9Q",
        "lines": [
          { "type": "sale", "id": "…", "date": "2026-12-07T21:28:30.835Z", "orderId": "TICKET-1002",
            "provider": "stripe", "rail": "fiat", "currency": "EUR", "amount": 50, "commission": 2.5,
            "feePercent": "5.00", "ticketCount": "2", "eventId": "evt-123", "source": "gembaticket", "note": null },
          { "type": "refund", "id": "…", "date": "2026-12-09T10:02:11.000Z", "orderId": "TICKET-1002",
            "provider": "stripe", "rail": "fiat", "currency": "EUR", "amount": -10, "commission": -0.5,
            "feePercent": "5.00", "ticketCount": "2", "eventId": "evt-123", "source": "gembaticket", "note": null }
        ],
        "totals": [
          { "currency": "EUR", "sales": 1, "refunds": 1, "gross": 50, "refundedAmount": 10, "netAmount": 40,
            "commission": 2.5, "refundedCommission": 0.5, "netCommission": 2 }
        ]
      }
    ],
    "totals": [ { "currency": "EUR", "sales": 1, "refunds": 1, "gross": 50, "refundedAmount": 10,
                  "netAmount": 40, "commission": 2.5, "refundedCommission": 0.5, "netCommission": 2 } ]
  }
}
```

- `note`: `null` or `legacy_refund` (a payment marked refunded before refunds were recorded individually —
  treated as one full refund on the sale's date). Treat any other value as informational.
- `provider`: `stripe` or `paypal`.
- Errors: `400` — `month must be YYYY-MM`, `format must be json, csv or pdf`, a `partnerRef` longer than 500
  characters; `401` / `403` as every API-key endpoint.

The CSV is UTF-8 with a byte-order mark, every cell quoted; text cells that begin with `=`, `+`, `-`, `@`
get a leading apostrophe so a spreadsheet never runs them as formulas.

## Related

- [API reference — Metadata](api-reference.md#metadata)
- [Webhooks — payment.metadata](webhooks.md#payment-metadata)
