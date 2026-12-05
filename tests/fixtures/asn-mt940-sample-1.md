# ASN MT940 — empirical fixture record

`asn-mt940-sample-1.sta` is an invented ASN MT940 statement. The bank no longer
ships an MT940 download, only CAMT.053 and CSV, so the fixture renders twelve
entries of the invented ledger behind `asn-camt053-sample-1.xml` in ASN's
published MT940 dialect.

## Confirmed format

| Property | Value |
|----------|-------|
| **Dialect** | ASN MT940 (extended `:61:` customer reference, 34 chars vs SWIFT-standard 16) |
| **Encoding** | UTF-8 with `\n` line terminators |
| **End-of-message marker** | trailing `-` on its own line |
| **Statement count** | 1 (single-statement file) |
| **Entry count** | 12 |
| **Booking date range** | 2026-02-02 → 2026-03-12 |
| **Bank-transaction families covered** | RDDT (SEPA direct debit), ICDT/RCDT (transfers), CCRD (card payment), OTHR (cash withdrawal), ACMT (bank charge) — at least one per family the hand-rolled parser needs to recognise |
| **`:86:` structure** | structured `?NN`-prefixed subfields with SEPA narrative inside `?20–?29`, counterparty IBAN in `?31`, counterparty name in `?32` |
| **GVC keywords present** | `SVWZ` (purpose) and `EREF` (end-to-end reference) in narrative |
| **Own IBAN** | `NL57ASNB0123456789` (`:25:` tag) |
| **Opening balance** | `C260202EUR1000,00` (a round figure, not the balance of the CAMT file) |
| **Closing balance** | matches the running sum (computed at write time; do not edit by hand) |

## ASN `:61:` Tag layout — illustrated

The hand-rolled adapter in `Modules\Ingestion\Internal\Adapters\Banking\Mt940Adapter`
must read the **34-char** extended customer-reference variant. Example
from this fixture (line 19):

```
:61:2602050205C18,35NTRFRET-51802564
```

| Field | Value | Position |
|-------|-------|----------|
| Value date | `260205` (2026-02-05) | 1–6 |
| Entry month / day | `0205` (Feb 5) | 7–10 |
| Status | `C` (credit, positive amountMinor) | 11 |
| Amount | `18,35` (comma-decimal) | 12–17 |
| Transaction-type id | `NTRF` (non-SWIFT transfer) | 18–21 |
| Customer reference (ASN-extended 34 chars) | `RET-51802564` (SEPA EndToEndId) | 22+ |

Status mapping the parser must implement:

| Status | Sign |
|--------|------|
| `C` | credit (positive amountMinor) |
| `D` | debit (negative amountMinor) |
| `RC` | reversal of credit (negative amountMinor) |
| `RD` | reversal of debit (positive amountMinor) |

## ASN `:86:` Tag layout — illustrated

```
:86:100?20SVWZ+NL27BANK0000000060-J. de Vries EREF+20260213-1207468?31NL27BANK0000000060?32J. de Vries
```

| Subfield | Meaning | Maps to `SourceTransactionDto` |
|----------|---------|-------------------------------|
| `100` (first 3 chars after `:86:`) | GVC posting code — `100` = SEPA Credit Transfer | rawPayload only |
| `?20–?29` | Purpose / SEPA narrative — concatenate in order, includes embedded GVC keywords | `description` + `sourceRef` (via EREF) |
| `?31` | Counterparty IBAN | `counterpartyIban` |
| `?32–?33` | Counterparty name (continuation) — concatenate | `counterpartyName` |

GVC keywords inside `?20–?29` the parser must promote:

| Code | Behaviour |
|------|-----------|
| `EREF` | Promote to `sourceRef` when non-empty and not literal `NOTPROVIDED` |
| `SVWZ` | Purpose narrative — `description` text |
| `MREF`, `CRED`, `KREF`, `PURP`, `BIC` (trailing space), `ABWA`, `MDAT`, `COAM`/`OAMT` | rawPayload only |
| `IBAN` (when `?31` is absent) | Counterparty IBAN fallback |

## What this fixture exercises

| Test surface | Path |
|--------------|------|
| Lexical scanner happy path | `Modules/Ingestion/tests/Unit/AsnMt940LexerTest.php` |
| `:61:` parser (ASN 34-char variant) | `Modules/Ingestion/tests/Unit/AsnMt940Tag61ParserTest.php` |
| `:86:` GVC structured-subfield decoder | `Modules/Ingestion/tests/Unit/AsnMt940Tag86ParserTest.php` |
| MT940 counterparty pre-normalisation (strip GVC codes before fingerprinting) | `Modules/Ingestion/tests/Unit/AsnMt940CounterpartyCleanerTest.php` |
| End-to-end adapter snapshot | `Modules/Ingestion/tests/Unit/Mt940AdapterTest.php` |
| Wizard import happy path | `Modules/Import/tests/Feature/AsnMt940ImportTest.php` |

## Caveats

+ Opening and closing balances are invented, and do not match the CAMT file's
  3-month window. `statement_summaries` records them per import run, which is
  correct for a single-statement MT940 import.
+ The `:20:` file reference is the static literal `ASN-SYN-MT940-001`;
  real ASN exports use a bank-generated reference per export. This does
  not affect parser tests because `:20:` content is opaque per the
  protocol.
+ Transaction-type ids (`NTRF`, `NDDT`, `NMSC`, `SCHG`) are derived from
  the CAMT `BkTxCd/Domn/Fmly/Cd` family using the conventional ASN MT940
  family-to-id mapping. A real ASN export may emit slightly different
  `:61:` ids in edge cases; the parser must treat the 4-char id as
  **informational only** (it is shadowed by the `:86:` GVC code).
