# ASN CAMT.053 — empirical fixture record

`asn-camt053-sample-1.xml` is the invented ledger of `asn-sample-1.csv` in the
layout of an ASN Online Bankieren CAMT.053 export. It drives
`Camt053AdapterTest`'s snapshot test and the tests that read one period through
more than one format.

Every name, place, date, amount, balance and reference in it is invented. Never
replace it with a bank export, however thoroughly redacted: amounts, dates and
places identify a household on their own.

## Confirmed format

| Property | Value |
|----------|-------|
| **ISO 20022 schema** | `urn:iso:std:iso:20022:tech:xsd:camt.053.001.02` (sub-version 001.02) |
| **Encoding** | UTF-8 with `<?xml version='1.0' encoding='UTF-8'?>` |
| **Default namespace** | bound to the empty prefix on `<Document>` |
| **Statement count** | 1 (`<BkToCstmrStmt>/<Stmt>` once) |
| **Entry count** | 229 (`<Ntry>`) — 214 debit + 15 credit |
| **Booking date range** | 2026-02-02 → 2026-04-30 (3 statement months, single export) |
| **Bank-transaction families** | `CCRD` (103), `RDDT` (91), `ICDT` (13), `RRCT` (11), `MDOP` (6), `RCDT` (4), `IRCT` (1) |
| **Opening balance (OPBD)** | `1843.62 EUR` at 2026-02-01 |
| **Closing balance (CLBD)** | `723.91 EUR` at 2026-04-30 |
| **Own IBAN** | `NL57ASNB0123456789` (shared with the CSV fixture) |
| **BIC** | `ASNBNL21` (public BIC) |

## Why `001.02` and not `001.08`

ASN's CAMT.053 download endpoint currently serves the older `001.02`
sub-version of the schema (`xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"`).
An earlier expectation was `001.08`; the live empirical export contradicts
that assumption. `genkgo/camt 2.10` supports all three published sub-versions
(`001.02`, `001.03`, `001.08`), so the adapter pins detection on the
`xmlns` URI rather than assuming the newest variant.

## Sub-element omissions

ASN's CAMT.053 export does not populate `<PstlAdr>` (postal address) on any
counterparty, so neither does this file. Card, interest and fee entries carry an
empty `<TxDtls />`.

## What this fixture exercises

| Test surface | Path |
|--------------|------|
| Snapshot test for the CAMT.053 adapter happy path | `Modules/Ingestion/tests/Unit/AsnCamt053AdapterTest.php` |
| Namespace / sub-version detection (001.02 path) | `Modules/Ingestion/tests/Unit/AsnCamt053AdapterNamespaceTest.php` |
| Batch-entry handling (multiple `<NtryDtls>` per `<Ntry>`) | `Modules/Ingestion/tests/Unit/AsnCamt053AdapterBatchEntryTest.php` |
| Cross-format dedup (when paired with the same-period CSV) | `Modules/Import/tests/Feature/CrossFormatDedupTest.php` |
