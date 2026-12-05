# ASN CSV — empirical fixture record

`asn-sample-1.csv` is an invented statement in the layout of an ASN Online
Bankieren CSV export. It drives `PositionalCsvAdapter`'s tests, the snapshot
test and the `IdempotencyContractTest` Pest dataset. The layout below is what
`CsvPresetRegistry::ASN` encodes: a bank's column shape is preset data, not a
class of its own.

Every name, place, date, amount, balance and reference in it is invented. Never
replace it with a bank export, however thoroughly redacted: amounts, dates and
places identify a household on their own.

Its dates are absolute (2026-02 to 2026-04) and stay that way: several tests
assert on specific rows, amounts, IBANs and the file's own `sha256`. To get this
statement inside the date windows the product actually reads — for hand-testing
a build — generate a rebased copy rather than editing these bytes:
[`.docs/local_development/rebasing-a-statement-fixture.md`](../../.docs/local_development/rebasing-a-statement-fixture.md).

## Confirmed format

| Property | Value |
|----------|-------|
| **Delimiter** | comma `,` |
| **Encoding (source)** | `us-ascii` (subset of UTF-8 — `file -bI` reports `text/csv; charset=us-ascii`) |
| **Encoding (committed fixture)** | UTF-8 (merchant names include diacritics, e.g. `Café Plein`) |
| **BOM** | none |
| **Header row** | yes — column names on line 1, data starts on line 2 |
| **Column count** | **20** (community-reported docs from 2018–2021 listed 17–18; 2026 export adds `Afschriftnummer` and `Categorie`) |
| **Date format** | `dd-mm-yyyy` |
| **Decimal separator** | period `.` |
| **Amount sign** | leading `-` for debits, no leading sign for credits, leading `+` not observed in this export |
| **Multi-line cells** | not observed in this fixture; description column may contain literal `\r` sequences per ASN's historical docs |

## Column map

Indices are zero-based, matching the row array produced by `league/csv` after
its default `array_values` step.

| Index | Header (NL) | Field | Notes |
|-------|-------------|-------|-------|
| 0 | `Datum` | posted date | `dd-mm-yyyy` |
| 1 | `Je rekening` | own IBAN | always `NL57ASNB0123456789` in this fixture |
| 2 | `Van / naar` | counterparty IBAN | `NLccBANK00000000NN`, distinct per counterparty; empty on card rows |
| 3 | `Naam` | counterparty name | fictional; empty on card, fee and interest rows |
| 4 | `Adres` | counterparty street address | empty |
| 5 | `Postcode` | counterparty postal code | empty |
| 6 | `Woonplaats` | counterparty city | empty |
| 7 | `Valuta saldo` | saldo currency | `EUR` |
| 8 | `Saldo voor boeking` | running balance before this entry | period-decimal, signed |
| 9 | `Valuta` | mutation currency | `EUR` |
| 10 | `Bedrag bij / af` | signed amount (`-` for debits) | period-decimal |
| 11 | `Verwerkingsdatum` | journal / processing date | `dd-mm-yyyy` |
| 12 | `Valutadatum` | value date | `dd-mm-yyyy` |
| 13 | `Code` | internal transaction code | e.g. `9714`, `7906`, `9806` |
| 14 | `Type` | global transaction type | e.g. `EIC`, `BEA`, `IDE` |
| 15 | `Volgnummer` | sequence number → `source_ref` | unique within an account |
| 16 | `Betalingskenmerk` | payment reference / mandate id | empty |
| 17 | `Omschrijving` | free-text description | wrapped in single quotes |
| 18 | `Afschriftnummer` | statement number | one per week |
| 19 | `Categorie` | ASN-side category label | wrapped in single quotes |

## Differences from the prior assumed layout

Three of four values on the then-`AsnCsvHeaderProfile` required correction.
They now live on the `PositionalCsvPreset` the registry returns for
`CsvPresetRegistry::ASN`:

| Constant | Assumed | Actual | Delta |
|----------|---------|--------|-------|
| `DELIMITER` | `,` | `,` | — |
| `HAS_HEADER` | `false` | `true` | the 2026 export ships a header row |
| `SOURCE_ENCODING` | `windows-1252` | `us-ascii` (UTF-8 compatible) | bank moved to ASCII; CharsetConverter still safe to use for legacy exports |
| `EXPECTED_COLUMN_COUNT` | `18` | `20` | `Afschriftnummer` (18) and `Categorie` (19) added |

Two extra columns (`Afschriftnummer`, `Categorie`) sit at the end of every row;
none of the existing column positions shifted, so the historical layout from
the open-source converters is still correct for indices 0–17.

## Invented values

1. **Own IBAN** — always `NL57ASNB0123456789`, the account
   `tests/TestCase::seedFixtureUserAndAccount()` seeds, so the
   `EloquentAccountResolver` returns `Known(accountId)` without prompting.
2. **Counterparty IBANs** — `NLccBANK00000000NN`, one per fictional
   counterparty, with check digits that pass ISO 7064 mod-97 because the
   CAMT.053 parser validates them.
3. **Balances** — `Saldo voor boeking` chains from row to row, and the same
   ledger is rendered as CSV and CAMT.053, so the two formats agree.

## Derived overlap fixtures

| File | Months covered | Row count | Purpose |
|------|----------------|-----------|---------|
| `asn-sample-1.csv` | 2026-02, 2026-03, 2026-04 | 229 | Snapshot test, full-format coverage |
| `asn-month-a.csv` | 2026-02 | 72 | "Single month" idempotency baseline |
| `asn-month-a-and-b.csv` | 2026-02 + 2026-03 | 143 | Overlapping window: re-importing this after `asn-month-a.csv` must produce zero new rows for February entries and append March entries (idempotency contract) |

Every row in `asn-month-a.csv` also exists in `asn-month-a-and-b.csv` — verified
by `diff` against sorted inputs. `asn-month-a-and-b.csv` has strictly more rows
than `asn-month-a.csv`.
