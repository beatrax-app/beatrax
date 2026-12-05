# PayPal CSV — empirical fixture record

`paypal-sample-1.csv` is an invented PayPal "Activity Download" CSV in the
layout PayPal's NL export uses, covering 2026-04-02 → 2026-05-14.
Every name, place, date, amount, balance and reference in it is invented. Never
replace it with a bank export, however thoroughly redacted: amounts, dates and
places identify a household on their own.

## Invented values

| Column | Value |
|--------|-------|
| `Transactiereferentie`, `Reference Txn ID` | `O-<17-digit-counter>`, so parent / child links can be followed by eye |
| `Van e-mailadres` | `kaarthouder@example.test` |
| `Naam` | fictional merchants, including a comma, a URL-shaped name and `Ltd.` / `Limited` spelling variants |
| `Factuurreferentie` | random tokens in the shapes merchants use |

## Empirical column layout

| # | Header | Notes |
|---|--------|-------|
| 0 | `Datum` | M/D/YYYY (US-style numeric date, NOT Dutch dd-mm-yyyy) |
| 1 | `Tijd` | HH:MM:SS, 24-hour |
| 2 | `Tijdzone` | IANA zone, e.g. `Europe/Berlin` |
| 3 | `Omschrijving` | Localised NL event-type string (acts as the `Type` column other PayPal exports may name `Type`) |
| 4 | `Valuta` | ISO 4217 |
| 5 | `Bruto` | NL-locale signed decimal-comma amount (trailing space in header is verbatim) |
| 6 | `Kosten` | Always `"0,00"` in this export; trailing space verbatim |
| 7 | `Netto` | Gross minus Fee |
| 8 | `Saldo` | Per-row balance — resets to `"0,00"` after each parent-children group is fully settled |
| 9 | `Transactiereferentie` | Unique per row; the "Transaction ID" rollup key |
| 10 | `Van e-mailadres` | Merchant counterparty email (placeholder) |
| 11 | `Naam` | Merchant counterparty name (invented) |
| 12 | `Naam bank` | Counterparty bank name — empty in this export |
| 13 | `Bankrekening` | Counterparty IBAN — empty in this export |
| 14 | `Verzendkosten` | Shipping fees — `"0,00"` everywhere |
| 15 | `Btw` | VAT — `"0,00"` everywhere |
| 16 | `Factuurreferentie` | Merchant invoice reference — present on most rows |
| 17 | `Reference Txn ID` | Parent Transaction ID for child rows (empty for one Express Checkout root row in this export) |

The header row carries a UTF-8 BOM (`\xEF\xBB\xBF`). Parsers must see
the byte-shape a fresh PayPal export has.

## Event types observed

PayPal's NL export uses Dutch event-type strings (account locale NL). Five distinct values are present in this
export:

| Count | `Omschrijving` (NL) | Canonical action | Notes |
|------:|--------------------|-------------------------|-------|
| 39 | `Vooraf goedgekeurde betaling – rekening betaald door gebruiker` | `parent` → `expense` | Pre-approved billing-agreement payment (subscription / recurring charge). The most common row in a recurring-subscription-heavy account. |
| 37 | `Bankstorting naar PP-rekening` | `parent` → `transfer_in` | Per-payment funding-source movement — the reader's own money entering PayPal to settle the matched debit. It moves money, so it owns a row: folded into the parent instead, the leg vanished and the bank-side debit was left unpaired. |
| 4 | `Algemene kaartstorting` | `parent` → `transfer_in` | Card-funded payment — same as above but funded by a credit card on file instead of a bank account. Same canonical action. |
| 4 | `Algemene valutaomrekening` | `child-fx` | Currency conversion leg. USD payments produce a pair: one Algemene valutaomrekening EUR leg and one Algemene valutaomrekening USD leg, both sharing the Reference Txn ID of the USD parent. |
| 2 | `Express Checkout-betaling` | `parent` → `expense` | One-off Express Checkout payment (no billing agreement). |

**No Holds, Authorizations, Reserves, or Reversals** are present in
this export. The skipped-event-type set is therefore
EMPTY for this fixture. If a future export surfaces any of
those, `PaypalCsvEventTypeMap::MAP['nl']` gets an entry mapping them
to `'skip'`.

## Row count + period

| Property | Value |
|----------|-------|
| Total rows | 86 |
| Distinct Transaction IDs | 86 (every row has its own ID) |
| Period start | 2026-04-02 |
| Period end | 2026-05-14 |
| Distinct days | 28 |
| Currencies | EUR (82 rows), USD (4 rows) |

## Parent-child chain shapes

The rollup walker keys on `Transactiereferentie`; children
walk via `Reference Txn ID`.

| Property | Value |
|----------|-------|
| Rows with empty `Reference Txn ID` | 1 (the lone "root" parent: an Express Checkout payment whose Funding-Source row points BACK to it instead of vice versa — see "Express Checkout exception" below) |
| Rows whose Reference Txn ID points OUTSIDE this file (orphan) | 40 |
| Rows whose Reference Txn ID points to a Transaction ID inside this file | 45 |
| Parents (Transaction IDs that some child row references) | 41 |
| Parents with exactly 1 child | 39 |
| Parents with exactly 3 children | 2 (both USD Express Checkout chains — see "FX representation" below) |
| Currency-conversion rows | 4 — exactly two pairs, each pair sharing a Reference Txn ID with a USD parent |

**Orphans (40)** stand for billing-agreement IDs, which PayPal
prefixes with `B-`. Billing-agreement IDs
are external references that never appear as a Transaction ID inside
any single Activity Download — they identify the long-running
billing agreement that authorised the parent payment, not a row in
this report. The adapter treats orphan-child rows as
standalone canonical rows under their own Transaction ID and bumps
`import_runs.extras.orphanChildCount`.

**Express Checkout exception:** one Express Checkout payment (Txn
`O-00000000000000066`, the 5/8/2026 Maaltijdbus row) has an empty
Reference Txn ID, and its funding-source companion row's
`Reference Txn ID` points BACK to the parent. This is the "normal"
parent-child orientation for one-off Express Checkout payments. The
other Express Checkout payment (5/11/2026 Groenhal BV row) DOES have a
Reference Txn ID — pointing at a billing-agreement-like ID
(`O-00000000000000069`) that is itself an orphan in this export. So
the two Express Checkout rows demonstrate both orientations the
rollup walker has to tolerate.

## FX representation

USD payments produce a 3-children chain. Concretely the
4/19 Domeinhuis row:

```
Parent:  O-...034 USD  -11.35  "Vooraf goedgekeurde betaling …"     Domeinhuis Inc
Child 1: O-...033 EUR  +10.06  "Bankstorting naar PP-rekening"     (funding source: EUR credit into PayPal)
Child 2: O-...035 EUR  -10.06  "Algemene valutaomrekening"          (currency conversion: EUR leg out)
Child 3: O-...097 USD  +11.35  "Algemene valutaomrekening"          (currency conversion: USD leg in)
```

All four rows share the same `Factuurreferentie` value
(`d8e49876d40cce85-AMS-4403255559-voorbeeldwinkel.example-1-create_payment_intent`).
The parent's `Reference Txn ID` points OUTSIDE the file (an orphan
billing-agreement-like ID); the three child rows all reference the
parent's Transaction ID.

The canonical `SourceTransactionDto` for this group folds into:

- `amountMinor = -1135`, `currency = 'USD'` (from the parent — the
  non-EUR leg is the native leg)
- `settledAmountMinor = -1006`, `settledCurrency = 'EUR'` (from the
  EUR `Algemene valutaomrekening` child — the leg that landed in
  EUR)
- The Bankstorting child rides in `rawPayload.events` as the funding-
  source manifest entry; the USD `Algemene valutaomrekening` child
  rides in `rawPayload.events` as the FX-leg sibling. The importer
  derives `fxRateUsed` from `settled / native` at BigDecimal scale 8.

Two USD chains are present (Domeinhuis-voorbeeldwinkel and
Domeinhuis-proefblog); both follow the same 4-row shape.

## Reconciliation gate

This export has **no explicit opening / closing balance rows**. The
`Saldo` column shows a per-parent-group running balance that resets
to `"0,00"` after each parent-children group is fully settled
(PayPal's pre-approved payments and Express Checkout payments are
funded immediately by the source bank account or card on file, so the
PayPal balance never accumulates — every parent debit is matched by
an instant funding credit).

`sum(Netto)` over all rows:

- EUR: `0.00`
- USD: `0.00`

Both currencies net to zero across the full export — which is what a
wallet looks like when every payment is funded from an external source rather
than from a PayPal balance. The
reconciliation gate therefore reports CLEAN (zero gap, since
the inferred opening + closing balances are both zero).

The adapter computes `opening = closing − sum(net)`. For this
export both halves are zero. If a future export surfaces an
accumulated balance (e.g. an incoming PayPal payment from another
PayPal user that wasn't immediately swept), the rollup walker MUST
NOT misclassify the unbalanced flow — the reconciliation check is
the canary.

## source_ref availability

Every row has a unique `Transactiereferentie` value. The canonical row's `source_ref` is the
parent's `Transactiereferentie`.

## Funding-source column

No explicit "Funding Source" column. PayPal's NL Activity Download
expresses the funding source as a CHILD row (`Bankstorting naar
PP-rekening` for bank-funded payments / `Algemene kaartstorting` for
card-funded payments) whose `Reference Txn ID` points back at the
parent. Both are classified `parent`, not child: each is a movement of
the reader's own money and carries its own canonical row, and the
`Reference Txn ID` is what pairs it with the purchase it funded.
`ChildFx` is the only child action left. The rawPayload manifest
carries the full child set forward so the chain resolver can use it
without re-reading the source CSV.

## Transfer-to-bank row shape

This export contains **no `Transfer to bank` / PayPal → ASN sweep
rows**. The funding model is pull-only
(bank → PayPal at payment time). The Layer-1 transfer-pair detector
will therefore never produce a paired transfer between PayPal and
ASN from this fixture. If a future export contains a sweep, the
fixture-record `.md` for that fixture will document the row shape
empirically (counterparty IBAN populated? memo line carrying the
IBAN?).

## Anti-patterns the fixture defends against

- **Currency-direction guesswork** in the FX rollup would misclassify
  whichever USD leg ships "first" in the file as the native leg.
  The fixture has both USD chains present so the
  rollup walker's "EUR leg → settled, non-EUR leg → native"
  invariant is testable.
- **Filtering by event-type substring** instead of exact match would
  drop the long Dutch `Vooraf goedgekeurde betaling – …` string by
  accident. The fixture preserves the verbatim em-dash + space
  separator so the parser must handle the full sentence as a single
  key.
