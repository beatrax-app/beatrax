# `Ingestion` — architecture

The `Ingestion` module owns every source-format adapter: the
CAMT.053 / MT940 / CSV parsers for ASN, the PDF parser for ICS, the
CSV parser for PayPal, and the preset-driven generic CSV importer that
covers every other bank. Each adapter turns its source format into a
stream of typed `SourceTransactionDto` instances ready for the
`ImportPipeline`'s `NormalizeStage`. The module also exposes the
`HeaderSniffer` the upload wizard calls to validate a file's shape
before parsing, and the `SourceAdapterRegistry` that maps stable
format identifiers to adapters.

## What this module is for

The user chooses which file goes through which adapter — there is no
content-sniffing fallback. The user-facing source-format picker on
the upload wizard is the contract; this module is the implementation.
Each adapter is responsible for the parsing-and-normalisation
boundary: it transforms the source's idiosyncratic shape (CAMT.053
ISO-20020 XML; MT940 `:61:` / `:86:` SWIFT tags; PayPal CSV with
language profiles + transaction rollup; ICS PDF with positional text
extraction; a bank preset's own column names and decimal comma) into a
uniform DTO stream.

What the module explicitly does NOT do:

- It never auto-detects source format from content. The user
  declares the format up front. Auto-detection would silently mis-
  parse a file that happens to look CSV-ish but is something else.
- It never normalises the canonical-transaction shape — that is
  `Import::NormalizeStage`'s job. This module's output is
  `SourceTransactionDto`, a closer-to-source shape.
- It never persists anything. The adapter output is a stream the
  pipeline consumes; the only persistence path is through Ledger's
  `RecordsTransactions`.

## Module boundary

`Public/` exposes the cross-module surface:

- **Contracts/**
  - `SourceAdapter::parse(string $localPath, AccountResolver $accounts): iterable<SourceTransactionDto>`
    — the single adapter contract. Every per-source adapter
    implements it, alongside `format()` and `statementMetadata()`.
  - `AccountResolver::resolve(string $iban): AccountResolution`
    — abstract; the concrete `EloquentAccountResolver` lives in
    [`Import`](../import/architecture.md) and is injected where
    ingestion code needs account routing. It is constructed per import
    run with the user already bound, which is why the method takes
    only the IBAN.
  - `NamesAFormatMismatch` — the marker every "this file is not the
    format you declared" exception carries, so `Import` can tell that
    class of failure apart without naming an `Internal/` exception.
- **Dto/**
  - `SourceTransactionDto` — the close-to-source shape.
  - `SniffResult`, `CsvPreset`, `KnownAccount`, `UnknownAccount`,
    `AccountResolution`.
- **Enums/** — `SourceFormat`, one case per parse — the file's own
  shape, never a bank picked from a list. A bank whose CSV differs only
  in its column mapping is a `CsvPresetRegistry` preset, so a value
  absent from the enum is a preset rather than an error, which is why
  every read of it is a `tryFrom`. `IcsPdf` and `PaypalCsv` remain cases
  because each of those exports needs a parser no column mapping can
  express — ICS's Dutch PDF statement layout, PayPal's parent/child row
  rollup.
- **Services/**
  - `HeaderSniffer::sniff(string $localPath, string $declaredFormat): SniffResult`
    — pre-parse validation of the file against the format the user
    declared.
  - `SourceAdapterRegistry::for(string $formatId): SourceAdapter`
    — maps `'camt053'`, `'mt940'`, `'ics-pdf'`, `'paypal-csv'` plus
    every `CsvPresetRegistry` id to the adapter instance. `'eml'` /
    `'mbox'` are deliberately absent: they are the receipt arm's, not
    the registry's.
  - `CsvPresetRegistry` — the per-issuer CSV dialects, as data.
    `all()` returns the header-name presets `GenericCsvAdapter` is
    instantiated per; `allPositional()` returns the by-index presets
    `PositionalCsvAdapter` is instantiated per.
- **Exceptions/** — `MissingPaypalTransactionTypeMapException`,
  `UnknownPaypalEventTypeException`, `UnsupportedFormatException`,
  `PdfReaderUnavailableException`, `PdfHasNoTextLayerException`,
  `PdfPasswordProtectedException`. The three PDF ones are `Public/`
  together because they are the refusals the import screen has to tell
  apart — a scan, an encrypted file and a build with no reader are three
  different answers, and the reader can act on each. The rest stayed
  `Internal/` —
  `InvalidAmountException`, `InvalidDateException`,
  `SniffMismatchException`, `PdfExtractionFailed`,
  `ReadCeilingExceededException`,
  `UnsupportedPaypalCsvLanguageException`,
  `UnsupportedPaypalCsvShapeException` — because `Import` reaches them
  through the `NamesAFormatMismatch` marker, never by class name.
- **Paypal/** — `PaypalCsvEventTypeMap` (the canonical
  PayPal-event-name → PaymentType mapping table).

`Internal/` houses the adapters:

- **Internal/Adapters/Banking/** — the generic bank-statement parsers:
  `Camt053Adapter`, `Mt940Adapter`, plus helpers (`BankAmountParser`,
  `Camt053XmlReader`, per-format header profile classes, the MT940
  lexer + Tag61 + Tag86 parsers + `Mt940CounterpartyCleaner`).
- **Internal/Adapters/Csv/** — the two preset-driven CSV importers.
  `GenericCsvAdapter` + `GenericCsvAmountParser` address columns by
  header name (N26, Revolut, ING); `PositionalCsvAdapter` addresses
  them by index, for an export that renames columns between revisions
  but keeps their order (ASN). Neither names an issuer: the dialect
  arrives as a `CsvPreset` / `PositionalCsvPreset`.
- **Internal/Adapters/Ics/** — `IcsPdfAdapter`, plus parser
  helpers (`PdfTextExtractor`, `PdfTextLayoutReader`, `IcsAmountParser`,
  `IcsDateParser`, `IcsPdfExtractionMap`,
  `IcsPdfHeaderProfile`). `PdfTextExtractor` prefers poppler's
  `pdftotext` and falls back to `PdfTextLayoutReader`, a pure-PHP
  reader over `smalot/pdfparser`, on any machine without it — which is
  every phone, since neither iOS nor Android permits running a second
  binary. Both readers produce the same 23 rows from the committed
  scenario-1 statement; see
  [ics-pdf-text-extraction.md](ics-pdf-text-extraction.md#reading-a-statement-without-poppler).
- **Internal/Adapters/Paypal/** — `PaypalCsvAdapter`, plus
  parser helpers (`PaypalAmountParser`, `PaypalDateParser`,
  `PaypalCsvColumnMap`, `PaypalCsvLanguageProfile`,
  `PaypalTransactionRollup`).

## Key services + events

- `HeaderSniffer::sniff($localPath, $declaredFormat)` — opens
  the file, reads the first 8 KB, and either throws or returns
  a `SniffResult` naming the format and how to read it
  (delimiter, has-header, encoding, column count). It is not
  advisory: a mismatch is an exception, and every adapter calls
  it again itself on the first line of `parse()`, so a caller
  that skipped the wizard is refused just the same. It is also
  where a file's **read ceiling** is enforced, for the same
  reason — see
  [what a file expands into](what-a-file-expands-into.md).
- `SourceAdapterRegistry::for($formatId)` — keyed lookup;
  unknown id raises `UnsupportedFormatException`.
- `SourceAdapter::parse($localPath, $accounts)` — each concrete
  adapter is stream-based (yields DTOs); memory-efficient against
  multi-megabyte CAMT XML or thousand-row PayPal CSV.
- `PaypalCsvEventTypeMap` — the canonical Public mapping
  table. Adding a new PayPal event type is a single edit in
  this Public file so the runtime hinter chain picks it up
  without crossing the module boundary.

The module raises no events; it's purely a parser layer.

## Data flow

The pre-parse sniff:

```
UploadWizard
  → HeaderSniffer::sniff($localPath, $declaredFormat)
       → read first 8 KB, strip a UTF-8 BOM
       → per-format arm: extension + signature + header row
       → return SniffResult(format, delimiter, hasHeader,
                            encoding, columnCount)
  → on mismatch: throws; the wizard renders the message,
                 and the adapter never runs
```

The parse phase. `ParseStage` is not a member of `ImportPipeline` — it is an
Import-owned collaborator the pipeline takes in its constructor, entered at
`ParseStage::run()`, and it is where this module's adapters are reached. It
has two arms: `eml` / `mbox` go to the receipt adapter, and every other
format is looked up in the registry. A row off the receipt arm keeps
`eml` / `mbox` as its `source_format` all the way into `transactions` —
the matcher key (`paypal-receipt`, `ics-receipt`, …) rides in
`raw_payload` and is never promoted to the column, which is what
[`Import`](../import/architecture.md)'s receipt gate has to match on.

```
ImportPipeline::preview
  → ParseStage::run($localPath, $sourceFormat, $accounts, $user)
       → SourceAdapterRegistry::for($sourceFormat)
       → SourceAdapter::parse($localPath, $accounts)
            yield SourceTransactionDto per row
  → NormalizeStage (Import-owned) — turns the
                                     SourceTransactionDto into a
                                     CanonicalTransaction
```

The PayPal CSV path (most complex):

```
PaypalCsvAdapter::parse
  → PaypalCsvLanguageProfile::detect (en, nl, etc.)
  → read CSV via league/csv (header-aware)
  → for each row:
       → map columns via PaypalCsvColumnMap
       → PaypalAmountParser::parse
       → PaypalDateParser::parse
       → PaypalCsvEventTypeMap::lookup($eventType)
            → UnknownPaypalEventTypeException on miss
       → yield SourceTransactionDto
  → PaypalTransactionRollup::combine (parent-child PayPal events
                                       collapse to one DTO)
```

## Per-adapter format quirks

### The ASN positional CSV preset

`CsvPresetRegistry::ASN` reflects the 20-column shape committed in
`tests/fixtures/asn-sample-1.csv` (an invented statement in the 2026 export layout); the
full Dutch header-cell → field mapping lives next to the fixture at
`tests/fixtures/asn-sample-1.md` — keep the two in sync if ASN changes
the layout. The preset's `acceptedColumnCounts` is `[19, 20]`:
ASN ships the trailing `Categorie` column inconsistently (some accounts
20 columns, some 19); the preset maps neither `Categorie` nor
`Afschriftnummer` so either shape is safe, but older 17/18-column
variants are rejected since `Volgnummer` (column 15, → `source_ref`)
cannot be resolved deterministically against them. `Bedrag bij
/ af` is a signed period-decimal; `Omschrijving` may contain a literal
`\r` which the adapter normalises to a space.

### CAMT.053

Reference policy: `sourceRef` is the TxDtls `EndToEndId` when present,
`NULL` otherwise — weaker SEPA refs (`AcctSvcrRef`/`InstrId`/`TxId`/
`MsgId`/`MandateId`) are never promoted to `sourceRef`; they live
verbatim under `rawPayload['sepa']` for downstream chain resolution.
Booking-date normalisation: when `<BookgDt>` carries a date-only
element, `bookedAt` is zeroed to `00:00:00` to match the CSV adapter's
`startOfDay()` semantics, so a CSV row and a CAMT entry for the same
logical transaction produce identical `FingerprintComposer` v4 hashes;
an `<Ntry>` with neither `<BookgDt>` nor `<ValDt>` is rejected as a
parse error rather than falling back to the wall clock. Size: the sniffer counts
`<Ntry` elements and refuses a statement booking more than
`SourceFileCeilings::MAX_CAMT_ENTRIES` (20,000), because genkgo builds the
whole statement before the adapter yields a row and the cost is per entry, not
per byte — 62,497 entries inside the 10 MB upload cap exhausted a phone's heap
before the first row, where 3,676 entries in the same 9.5 MB did not
([what a file expands into](what-a-file-expands-into.md)). Security: before
any `Reader` construction, `libxml_set_external_entity_loader()` is
installed and returns `null` for every entity — file, scheme-less, or
network — mitigating XXE regardless of the underlying PHP/libxml defaults
(with XSD validation disabled, nothing legitimate needs to resolve);
XSD validation is disabled deliberately (the shipped XSDs are pedantic
and would reject unforeseen optional elements) since the sniffer +
downstream IBAN/amount validators enforce structure instead. Money
handling: `genkgo/camt` exposes amounts as `Money\Money`
(moneyphp/money); the adapter converts to integer minor units at the
boundary and never lets `Money\Money` escape into the Public DTO
surface. A batch booking — one `<Ntry>` carrying several `<TxDtls>` —
reads each child from the child, never from the entry above it: its
`<Amt>` is the leg the account moved by, its `<AmtDtls><TxAmt>` the
underlying transaction in the currency it was made in, and where both
are present they are that row's settled and native pair rather than two
candidates for one column. Its `<CdtDbtInd>` signs it, which costs a
second pass over the XML because `genkgo/camt` hands every child the
entry's indicator and never reads the child's — see [a batch child read
off its entry](a-batch-child-read-off-its-entry.md) for the pass and the
three ordinals it is keyed on. The children are read *as* the entry only
where they add up to it: `Camt053Entries::detailsToBook()` sums them under
each child's own direction against `Ntry/Amt`, and where they disagree —
a batch split across two `<NtryDtls>` blocks, of which the decoder reads
only the first, or children that state no `<Amt>` of their own and so each
fell through to the entry's — the entry is booked whole and once, the way
an entry with no `<TxDtls>` at all already was. Entry status is read too:
`PDNG` and `INFO` entries are not in the closing balance and are not
booked, exactly as the Revolut CSV preset skips a row that is not
`COMPLETED`. Both are [a statement that did not check its own
arithmetic](a-statement-that-did-not-check-its-own-arithmetic.md). `Camt053HeaderProfile::XML_NAMESPACE_REGEX` anchors on the
CAMT.053 family, not a specific sub-version — any
`urn:iso:std:iso:20022:tech:xsd:camt.053.001.NN` URI passes the sniffer;
unknown sub-versions fail at parse time instead, so a future bank
upgrade doesn't fail at the door. The regex accepts either quote
character, because XML permits both and pinning the double quote refused a
conformant export while telling the reader its namespace was wrong.

Account identity is a CHOICE, on both sides of an entry. ISO 20022 models
`Acct/Id` and `CdtrAcct`/`DbtrAcct` `Id` as `IBAN` **or** `Othr`, and
`genkgo/camt` answers the second branch with a sibling of `IbanAccount`
(`OtherAccount`, and `BBANAccount`/`UPICAccount`/`ProprietaryAccount` on the
052/054 decoders) — every one of them exposing `getIdentification()`. The
adapter reads both branches on both sides and normalises a blank identifier to
`NULL`, so a credit-card settlement or a non-IBAN domestic account keeps the
identifier it arrived with. `accounts.iban` already holds synthetic literals
(`Modules\Ingestion\Public\Enums\SyntheticIban`), so "identifier, IBAN or
not" is the established meaning of the column the value lands in; the adapter's
own extractors are named for the identifier rather than for the IBAN.

`RmtInf` is a CHOICE too. `description` is the concatenated `<Ustrd>` blocks and
deliberately nothing else — stringifying `<Strd>` into it would hide "no
remittance" behind "structured-only" — but the structured blocks are no longer
discarded: each `CdtrRefInf/Ref` and `AddtlRmtInf` pair rides under
`rawPayload['sepa']['remittanceStructured']` beside the other SEPA references.
`BkTxCd/Domn` without a `<Fmly>` is read as a domain code with no family;
genkgo leaves its typed `$family` property uninitialised there, and reading it
raised `Error` — with XSD validation off, one non-conformant statement aborted
the whole import.

Multi-statement messages: one `<BkToCstmrStmt>` may carry several
`<Stmt>` records, and the adapter publishes exactly one of them. It
publishes the **first**, with `extras.multiStatement: true` beside it and
`entry_count` covering that first statement only — the same answer
`Mt940Adapter` gives, deliberately, because the two parsers used to
disagree: CAMT silently kept the *last* statement, so a reader importing
a multi-statement export lost the earlier ones from
`statement_summaries` with nothing recording that they had been in the
file. The later statements' entries still yield rows either way, under
their own `ownIban` — which is why the pipeline files the one summary
against the account the summary's own `ibanOwner` resolves to, and never
against the last account a row resolved to. See
[the statement metadata side-channel](../../architecture/ingestion-pipeline.md#statement-metadata-side-channel).
Unlike MT940 there is no paged-statement case to separate out here: CAMT.053
pages across *messages* (`<Pgntn>` in the group header), so a second
`<Stmt>` inside one message — with its own `<Id>` and its own
`OPBD`/`CLBD` balances — is a second statement, never page two of the
first. Both parsers write the flag through
`Modules\Ingestion\Public\Enums\StatementExtraKey`, so the key cannot
drift apart again the way the behaviour did.

Statement self-check: both bank parsers work out `closing - (opening +
every entry)` at parse time and publish a non-zero answer as
`extras.statementDifferenceMinor`. The key is absent where the file
states no opening or closing balance, where the two are in different
currencies, or where an entry is denominated in something they are not —
so on a summary carrying both balances an absent key means the statement
added up. Nothing is corrected on a difference. See [a statement that
did not check its own
arithmetic](a-statement-that-did-not-check-its-own-arithmetic.md).

### MT940

Source-reference policy: when the `:86:` GVC narrative carries a usable
`EREF` keyword, that value becomes `sourceRef`; otherwise the `:61:`
customer-reference (34-char extended variant) is used; otherwise
`sourceRef` stays null — MT940's reference channel is intentionally
weaker than CAMT.053's `EndToEndId`, and a CAMT enrichment pass may
overwrite this value later in the pipeline.

**Usable excludes the sentinels that mean "no reference".** SWIFT fills
`:61:` field 7 with `NONREF` the way SEPA fills an end-to-end field with
`NOTPROVIDED`, and `Mt940Adapter::NO_REFERENCE` drops both on either
channel — the `EREF` arm screened only `NOTPROVIDED`, and the `:61:`
fallback screened nothing at all. Stored as a reference, either sentinel
is a lookup key every such row of the account shares, which is precisely
what [the restatement
lookup](../../architecture/ingestion-pipeline.md#a-reference-the-ledger-already-holds)
must never be handed.
A row is dated on the day the bank BOOKED it — `:61:`'s optional entry
date (MMDD), falling back to the value date where the line states none —
and the value date rides along in `value_date`, which is what CSV and
CAMT.053 do with the same two days. Reading the value date as all three
filed a charge booked in February with a January value date in January,
and gave one transaction two fingerprints across two of one bank's own
exports: the gold `asn-sample-1.csv` books the overdraft-interest row on
05-02 with a value date of 01-02, and `asn-mt940-sample-1.sta` states it
as `:61:2602010205` — the same two days, the same row.
Booking-date normalisation mirrors CSV/CAMT.053 (zeroed to `00:00:00`).
Multi-statement files: when a file carries a second statement — one
that opens after the first has been closed by its FINAL `:62F:` balance
— the *first* statement's metadata is captured for
`statement_summaries` and `entry_count` reflects only that first
statement; the later statements' entries still yield rows **under their
own `:25:` and their own `:60F:` currency**, and
`extras.multiStatement: true` surfaces the fact. Those two follow the
statement being read rather than the summary, which is what CAMT.053
does by computing its own-IBAN inside the per-`Stmt` loop: a bulk
delivery holds one statement per account, and freezing the pair wrote
the second account's entries into the first — read at the first
statement's scale, so a yen statement under a euro one came out a
hundred times the figure. CAMT.053 now answers
the same question the same way — see the section above. A statement PAGED
across several messages is not that: `:62M:` and `:60M:` are the
intermediate close and open that hand one statement from one page to
the next, so only `:62F:` closes the statement, the header fields keep
the first page's values, and the entry count covers every page. A row's
own `:25:` and `:60F:` are captured when its `:61:` is READ, not when it
is written out: `:86:` is optional, so a line that never gets one is held
until the next `:61:` — which in a bulk delivery is the following
statement's first, under a `:25:` and a `:60F:` that have already moved
on. `Mt940StatementAccumulator` holds `pendingOwnIban` and
`pendingCurrency` beside `pendingTag61` for that reason. Source-format integrity: `:25:` (own IBAN) and
`:60F:`/`:60M:` (currency-bearing opening balance) must precede the
first `:61:`, or the file is rejected as malformed — this prevents an
empty IBAN or silent-default-EUR currency reaching the import pipeline.
A `:60F:` that is *present and unreadable* is the same refusal, not a
gap the statement above it fills: it opens a statement, so the currency
in force ended with the one it closed, and the `:61:` beneath it is
refused naming the balance tag that could not be read. Holding the
previous currency there read `:61:2604030403D1000,` under a malformed
yen header as −100000 EUR where the file says JPY 1000 — a hundred
times the figure, in a denomination the statement never named. A
`:60M:` is the other case: it reopens a statement its own `:60F:`
already denominated, so an unreadable one erases nothing.

`Mt940Lexer` is a defensive, bounded tokenizer: total line count is
capped at `MAX_LINE_COUNT` (100,000) and each tag buffer at
`MAX_BUFFER_BYTES` (16,384) — both caps raise `InvalidAmountException`
with a user-readable message so the upload wizard surfaces a fast error
instead of a hung worker on a pathological input (e.g. a crafted file
whose every byte is a newline, or one absurdly long line).

It is also the point where an MT940 file becomes text. Every other reader of
a text file converts what it reads: the CSV adapters attach League's
`CharsetConverter` from the preset's declared encoding, the mail reader
decodes each MIME part at the charset that part names, and the PDF readers
ask poppler for UTF-8. MT940 is read as bytes, and `Mt940HeaderProfile`'s
`SOURCE_ENCODING` was never applied to anything. A bank still exporting
latin-1 therefore put an invalid sequence straight into `counterparty_name`,
`description` and `raw_payload` — where `json_encode()` returned `false`, a
JSON column stored `0`, and the source row of that transaction was gone with
nothing said. Each line is scrubbed to valid UTF-8 as it is read, after the
byte caps above and before anything is matched on it, which is the same
substitution the CSV path already gets. `CanonicalTransaction::toAttributes()`
encodes `raw_payload` under `JSON_THROW_ON_ERROR` as its backstop, the way
the `auto_category_provenance` column beside it always did.

`Mt940Tag61Parser`'s status code maps to amount sign: `C`/`RD` →
positive, `D`/`RC` → negative. The magnitude itself goes through
`BankAmountParser::parseMt940Minor()`, which absorbs the four shapes
SWIFT writes that the strict `parseMinor()` refuses — a comma decimal,
no decimal at all, a single fractional digit, and the canonical `15d`
form whose comma carries no digits after it at all (`1000,`). That last
one is how SWIFT writes a whole amount, and refusing it made
`parseBalance()` return null for a `:60F:C260202EUR1000,` that was right
there in the file; the reader was then told the `:61:` had arrived
"before any balance tag set a currency", which sent them hunting for a
tag the parser had already read. The message now separates the two: a
balance tag that never came, and one that came and could not be read.
The `:60:`/`:62:` balance cells in `Mt940Adapter` reach the same method;
the six normalisation lines used to be written out in both places, and
each caller now keeps only its own exception message. Both `:61:` date
rules live in `Modules\Ingestion\Public\Banking\SwiftDate`, on the
seam rather than inside the parser, because `Modules\DevMode\Internal\Fixtures\Mt940Rebaser`
has to date a rebased fixture exactly as the import will read it back.
The two-digit year resolves to a
four-digit calendar year via the SWIFT sliding-window rule (closest
year within ±50 of "now"). The optional entry date (MMDD, no year)
takes its year from the *distance* between the two months, not from
their order: a gap wider than six months either way is the calendar
turning (entry December under a value date in January is last year;
entry January under a value date in December is next year) and anything
narrower is the value date's own year. Ordering alone read the ordinary
month-end value booked the next working day — value 31-01, entry 01-02
— as belonging to the previous year.

`Mt940Tag86Parser` accepts two shapes: structured (3-digit GVC posting
code + `?NN`-prefixed subfields — name from `?32`+`?33`, IBAN from
`?31` or the `IBAN` GVC keyword, purpose from `?20–?29`+`?60–?65`
scanned for SEPA GVC keywords `EREF`/`MREF`/`CRED`/`SVWZ`/`KREF`/
`PURP`/`IBAN`/`BIC`/`ABWA`/`MDAT`/`COAM`/`OAMT`) or unstructured (free
text, all other fields null). GVC keywords are paired delimiters
(`KEYWORD+value`, value runs to the next `+KEYWORD+` boundary); `BIC`
is the one exception, using a trailing-space convention instead.

`Mt940CounterpartyCleaner` pre-normalises a counterparty name before the
shared `FingerprintComposer::normalize()` step, stripping MT940-specific
noise the shared normaliser doesn't know about: leading GVC posting
codes, leading 4-char transaction-type codes (`NTRF`/`NDDT`/`NMSC`/
`SCHG`/`NREF`/`NRTI`/`NDAS`/`NCMI`/`NCMZ`), embedded BIC codes, and
`/REMI/`/`/NAME/`/`/IBAN/`/`/BIC/`/GVC-keyword `/`-markers.

### ICS PDF

Source-reference policy: the empirical Mijn ICS statement carries no
stable per-transaction identifier, so `sourceRef` is always `null` —
the v3 `FingerprintComposer` tuple is the only dedup anchor, the same
posture MT940 takes when neither of its two reference channels carries
one. Currency policy: EUR-native
rows leave the settled pair `null` (NormalizeStage mirrors native into
settled); foreign-currency rows populate the native pair *and* the
settled-EUR pair via the trailing `Wisselkoers` line. The native amount
is read at the *native* currency's minor-unit scale — `IcsAmountParser`
takes the code the row named — per
[reading an amount at its currency's own scale](#reading-an-amount-at-its-currencys-own-scale).

Card-number security policy: the per-statement card-watermark line is
parsed for the last-four only (`statement_summaries.extras.cardLast4`);
the cardholder name is dropped at the adapter boundary unconditionally.
Any 12+ contiguous digit run or canonical masked-card placeholder
(`****-****-****-XXXX`) inside a per-transaction text block is scrubbed
to a policy literal before it's written into the DTO's `rawPayload`.

Statement-period policy: a genuine Mijn ICS statement prints no
`Periode` field, so the period is derived, and it is derived from the min
and max `posted_at` across the rows parsed — never `booked_at`. ICS books
a charge on or after the day the card was used, and every reader of the
period tests membership on `posted_at`, so a booked-derived period opened
after the earliest charge it billed and no statement could settle. See
[a period derived from one column and tested on
another](../../conventions/invariants-from-shipped-failures.md#a-period-derived-from-one-column-and-tested-on-another).
`openingBalanceDate` / `closingBalanceDate` follow the same two days.

Statement-metadata sign convention: every figure in the four-column
summary block displays as a positive amount with a direction marker
beside it — `Af` meaning "owed to ICS", `Bij` meaning credit — and the
marker decides the sign, exactly as it does on the transaction rows.
`Af` persists negative and `Bij` positive, so ledger semantics line up
with the rest of the project (debits negative, credits positive) and
the four columns still balance: closing = opening + received + charges.
Credit-limit and minimum-due carry no marker; they are informational and
stay positive. Signing them by column instead — which is right for the
one shipped statement and nothing else — is
[the failure that page records](ics-pdf-text-extraction.md#statement-summary-and-signs).

`IcsPdfAdapter::statementMetadata()` is assembled in the parse
generator's terminator step — callers must exhaust the `parse()`
iterator fully (e.g. via a complete `foreach` walk) before reading it;
partial iteration leaves it at `null`.

### PayPal CSV

`PaypalCsvColumnMap` is language-keyed (currently `nl` only); the
`Bruto`/`Kosten` headers ship with a trailing space inside their quoted
cells in the empirical export, so the map lists them *without* the
trailing space and the lookup tries both spellings. `counterpartyIban`
maps to `Bankrekening`, which the NL export ships empty on every row
(funding-source child rows carry no IBAN) — the rollup walker promotes
the empty string to `null`.

`PaypalAmountParser` reads the NL locale the export renders: comma
decimal, and a period grouping thousands. The separator is stripped only
from a figure that actually groups in threes — `1.234,56`, `1.234.567,89`,
and a zero-decimal `1.000` — so a stray period is still a refusal rather
than a hundred times the money, and `12.34` is still not an amount. Passed
through, any payment of a thousand or more was refused and its row dropped
whole; `IcsAmountParser` and `GenericCsvAmountParser` were already
stripping it, so this was the one parser of three that did not.

`PaypalCsvLanguageProfile::detect()` matches a discriminator token
subset per locale; `Reference Txn ID` is universally English (PayPal
never localises it) and is the strongest discriminator against a
non-PayPal CSV that happens to ship a `Datum` column.

`PaypalTransactionRollup` is a three-pass Transaction-ID /
Reference-Txn-ID walker, because PayPal's CSV is an *event* log, not a
transaction log — a single logical payment can produce up to four rows
(parent + funding-source + EUR conversion leg + foreign conversion
leg). Pass 1 drops `'skip'`-classified rows (Hold/Authorization/
Reserve/Reversal) and indexes survivors by Transaction ID. Pass 2
partitions into parents vs children: a row is a child only when
classified `ChildFx` *and* its Reference Txn ID points at another row in
this file; an orphan child (RefId points outside the file — a statement
cut at a month boundary is how that happens) is promoted to a standalone
parent, where the classifier raises
`OrphanedPaypalChildRowException` and the reader is told which row and
that the neighbouring statement holds its parent. Pass 3 folds each parent + its children into one
`SourceTransactionDto`: `amountMinor`/`currency` is the merchant's leg,
`settledAmountMinor`/`settledCurrency` the leg the wallet's own balance
moved by (else null).

A parent PayPal charged a fee on emits a **second** DTO beside it, so the
pair sums to the `Netto` the wallet's `Saldo` stepped by. The payment keeps
`Bruto`; booking `Netto` and the fee would take the fee twice. The fee is
`Netto - Bruto`, not the `Kosten` cell: the cell says nothing three ways —
absent from the export, blank, or reading `0,00` beside a `Netto` that
disagrees — and each of those booked the gross and reported a clean import.
`Kosten` is the fallback for a row stating no readable `Netto`. The fee row
carries the payment's `source_ref`, its counterparty and its day, and is
typed from the fee column's own header. See [a PayPal fee is a row of its
own](a-paypal-fee-is-a-row-of-its-own.md) for the sign and currency rules,
why a header-signature gate was measured and rejected, and what a converted
payment's fee costs the statement's closing balance.

**Which leg is which comes from the file, not from a currency literal.**
A `child-fx` pair restates one payment in two denominations, so the leg
carrying the parent's own currency is the parent restated and the leg in
the other currency is the balance. A pair cut in half by a month boundary
borrows the currency every complete pair in the file agrees on. Both
branches of the fold used to gate on `EUR`, which left a wallet holding
its balance in anything else with no settled leg, no closing balance and
the reader's reporting currency stamped on the account — see [a PayPal
wallet that is not in euros](a-paypal-wallet-that-is-not-in-euros.md).
Never by row order, either way: both legs of a conversion pair share an
event type and a Reference Txn ID.

A conversion leg lends its magnitude and nothing else: PayPal books each
leg in the direction *its own* balance moved, so the euro leg of an
outgoing dollar payment is a credit and the dollar leg of an incoming one
is a debit. The rolled-up DTO takes the direction of the parent payment
for both legs. Reading the leg verbatim settled a $22,50 charge as €20,80
of income — see [Invariants written after a shipped
failure](../../conventions/invariants-from-shipped-failures.md).

PayPal ships no opening/closing balance rows, so `PaypalCsvAdapter` is
the only adapter here that *sums* its closing balance rather than
reading it — ICS takes its balances off the document, CAMT.053 and
MT940 off the file. It sums the **settled** leg of every DTO the rollup
emitted, fee rows included (`settledAmountMinor ?? amountMinor`), and
reports the currency those legs are in, rather than each row's native
minor units under a hardcoded EUR label. That is already wallet-agnostic;
what it depends on is the rollup having filled the settled leg in at all. Summing the native leg added the sample export's
two USD parents into a euro total: `statement_summaries` carried a
figure the ledger's own rows never summed to, and
`/reconcile` rendered "Difference — −€2.72" beside "Toggle cleared
rows…" — a gap no row could close, because no row was ever €2.72. When
the legs are not all in one currency there is no single closing figure,
so the adapter reports **none**: `/reconcile` filters on a non-null
`closing_balance_minor`, so no target is right where a wrong one would
be an instruction the reader cannot carry out.

The opening balance it publishes alongside is **zero**, and that zero is
not a figure read off anything: nothing precedes the first row of the
file. The summary says so — `balancesDerivedFromRows: true` rides into
`statement_summaries.balances_derived_from_rows` — and the account
anchor skips every summary carrying it, because a wallet started at a
zero nobody was asked about is wrong on every balance it goes on to
report ([a summed balance is not a balance anyone
read](../ledger/reconcile-needs-an-anchor.md#a-summed-balance-is-not-a-balance-anyone-read)).
`PaypalCsvStartingBalanceDetector` declines the same figure on the
offering side, and always has.

`PaypalCsvEventTypeMap::MAP` classifies each event type as a
`PaypalEventAction` — `Skip`, `Parent` or `ChildFx` —
and `TRANSACTION_TYPE` maps every `Parent` event type to a
`TransactionType` (`Ledger`'s enum).

Everything that moves the reader's money is a `Parent`. That covers the
standalone top-ups (`Bankstorting` / `General Withdrawal` / `Transfer to
bank`) and, since they are movements too, the per-purchase funding legs
`Bankstorting naar PP-rekening` and `Algemene kaartstorting`. All five
resolve to `transfer_in`, so each surfaces as the PayPal-side leg that
`PairTransferCandidates` matches against the bank-side `transfer_out`.
Classifying the last two as children folded them into their purchase
parent, where only `ChildFx` children change anything — the leg vanished,
the bank debit was left unpaired, and net worth counted the same euros
twice. See [PayPal funding legs](../import/paypal-funding-legs.md).

The one entry in either table that no file carries is `Kosten`, the NL
fee column's own header: the rollup names its derived fee row after that
header and the table types it `fee`. `PaypalCsvColumnMap` owns the header
and is `Internal`, so the two cannot import each other — a test in
`TheFeePaypalTookWasNeverARowOfItsOwnTest` is what holds them in step.

Only `ChildFx` remains a child: a conversion leg restates its parent's
amount in a second denomination and owns no canonical type. Any event
type not in `MAP` raises `UnknownPaypalEventTypeException`; a child event
type reaching `transactionType()` raises
`OrphanedPaypalChildRowException`, because the only way it gets there is
the walker promoting an orphan; and a `Parent` present in `MAP` but
missing from `TRANSACTION_TYPE` raises the narrower
`MissingPaypalTransactionTypeMapException` (a code-internal
inconsistency, since the two tables must stay in lock-step).

### Reading an amount at its currency's own scale

`GenericCsvAmountParser`, `BankAmountParser`, `PaypalAmountParser` and
`IcsAmountParser` each take the row's currency and read the figure at
that currency's own minor-unit count, via
`Ledger\Public\ValueObjects\CurrencyScale`, which asks the `Money` value
object and is the one seam every scale reader in the repo goes through
([minor units](../ledger/minor-units-and-zero-decimal-currencies.md#where-the-scale-comes-from)).
A yen has no minor unit and a dinar has three, so
the repo-wide hundredth read a Revolut line whose own `Currency` column
says `JPY` as a hundred times itself: `-1000` became `-100000`, rendered
`-¥100,000` where the file said ¥1,000. Nothing in the pipeline rejects
a currency code, so the fix belongs at the boundary that reads the
digits. Each parser's shape check follows the same count — a JPY amount
carries no fractional digits and one that does is refused rather than
rounded away — and a caller with no currency to hand keeps the
two-decimal assumption.

`IcsAmountParser` was the last one taking no currency at all, so it
could not honour a scale even in principle: it stripped the currency
token off the figure and then threw the token away, hard-requiring two
fractional digits. That is wrong for the *left* of the ICS statement's
two amount columns — "Bedrag in vreemde valuta", which
`ics-sample-1.txt` prints as `64,00 USD`, `9,25 GBP` and `7,00 USD`, and
which `IcsPdfAdapter` reads as the row's own `amountMinor` +
`currency`. A yen amount there carries no fractional digits, so the
fixed rule refused a legitimate row with "Invalid Dutch amount format".
The euro column and the summary blocks pass
`IcsPdfHeaderProfile::STATEMENT_CURRENCY` explicitly, so the notation
they are checked against is named rather than assumed.

The bank-API path (`EnableBankingSourceAdapter`) is a separate boundary
and is not covered by these four.

### Generic CSV (bank presets)

`GenericCsvAdapter` is preset-driven: one instance per `CsvPreset` (see
`CsvPresetRegistry`), so supporting a new bank/fintech is a matter of
adding a preset, not a class. Columns are matched by a *normalised*
header name (lower-cased, whitespace stripped) so minor spelling
differences (`Naam / Omschrijving` vs `Naam/Omschrijving`) still
resolve. `GenericCsvAmountParser` reads the figure in **the one notation
the preset declares**, and refuses anything else: digits either ungrouped
or grouped in threes by the separator the decimal one is not, an optional
leading sign, parenthesised negatives `(12,34)`, and a currency glyph off
`Money::SYMBOLS`. Spaces and non-breaking spaces are removed wherever they
sit in the cell, not only at the ends, because a plain space is the
thousands separator in several EU exports (`1 234,50`);
`GenericCsvAmountParserTest` pins the non-breaking-space form. The cost of
that one rule is real and accepted: a `12 34` produced by two cells running
together parses as `1234.00` rather than failing loudly.

The strictness is the point, because the loose reading was a hundredfold
error rather than a refusal. Stripping whatever was not a digit or the
preset's decimal separator meant a file in the *other* dialect still
parsed — ING's own export dialog offers the reader a choice of decimal
separator, and a period-decimal ING file read through the comma-decimal
preset lost its period as a thousands separator: `23.45` booked as
€2,345.00. The mirror cost a thousandth: `1.234,56` through a
period-decimal preset became `1.23456` and rounded to €1.23. A separator
that groups nothing is now the signature of the wrong dialect and is
refused. The same strip discarded any glyph carrying a sign — U+2212 MINUS
SIGN, an en or em dash, a fullwidth hyphen-minus — so `−12.50` was booked
as a **credit** of 12.50. Those five glyphs are normalised to a
hyphen-minus before the shape check; a marker the parser cannot place
(`12.50-`, `12.50DR`) is refused rather than guessed at, which is the rule
`BankAmountParser`, `PaypalAmountParser` and `IcsAmountParser` have always
followed.

A row's own currency code is upper-cased before it is used, in both CSV
adapters. The currency table's lookup is case-sensitive, so `jpy` found no
entry, fell back to the repo-wide two decimals, and booked a hundred times
the yen — the same failure the paragraph above describes, reached by the
code's spelling rather than by the figure's.

Native vs settled, and the fee that pays for the distinction: Revolut's
export ships a `Fee` column, and the two amounts it implies are different
numbers. `Amount` is what the merchant charged; what the account was
actually debited is `Amount` minus `Fee`. The adapter writes the first to
the native pair and the second to the settled pair, so `amount_minor`
stays the merchant's charge and `settled_amount_minor` — the column
`AccountBalanceQuery` sums — tracks the export's own running `Balance`.
The subtraction carries no sign branch, because `Balance` in the
empirical export advances by `Amount - Fee` whichever way `Amount`
points: a `-100.00` exchange with a `1.25` fee settles at `-101.25`, and
a `+12.00` refund with a `0.50` fee settles at `+11.50`. Read as a
magnitude to enlarge instead, that refund would credit `12.50` and the
bank's own balance would disagree — the sign error hides on the credit
side, where a fee makes the settled figure smaller, not larger. A row
whose fee is zero (every row of an ordinary card statement) leaves the
settled pair `null` and inherits the native one, the same convention the
ICS adapter uses for its EUR-native rows. None of this reaches the
dedup key: `FingerprintComposer`'s tuple reads `amount_minor` and
`currency` and never the settled pair, so a ledger imported before the
fee was applied keys identically afterwards and re-imports as
duplicates rather than as new rows — no `fingerprint_version` bump, no
backfill. `Fee` is the only preset column of its kind; N26 and ING NL
export none. `raw_payload` keeps the source row, fee cell included,
untouched.

An undated row is refused, not skipped. A CSV carries no opening or
closing balance, so nothing downstream can work out that a row went
missing — and this reader used to drop any row whose date cell was empty,
amount and counterparty and all, renumbering the rows after it over the
gap. It now skips only a row with nothing in any cell, which is the blank
line an export ends on, and raises for anything else, naming the column.
`PositionalCsvAdapter` beside it has always refused one, through the date
parser it has no way around. See [a statement that did not check its own
arithmetic](a-statement-that-did-not-check-its-own-arithmetic.md) for the
formats that can notice a gap and did not.

A row that is not the header's width is refused for the same reason.
`league/csv` combines a record onto the header **by offset**: a surplus
cell is dropped and a missing one becomes `null`, both without a word, and
both are what a single unescaped delimiter inside a description produces —
one comma in `REWE, Berlin` shifts every column after it, so the amount
comes off whichever column landed on the amount's offset. The adapter hands
`getRecords()` a header one column longer than the file's; that sentinel is
filled only by a row that ran past the header, and a `null` in any real
column is a row that stopped short. A row whose every cell is empty still
skips, because that is the blank line an export ends on.

`CsvPreset::DEBIT_CREDIT` is a documented amount strategy no shipped preset
uses yet, and its branches had never been run. Reading it: the reader took
the first *non-empty* of the two columns, and half the two-column exports in
the wild write `0,00` in the column the row did not move through rather than
leaving it blank — so `Debet 0,00 / Credit 23,45` booked **nothing**. The
figure now comes off the column that is not zero; a row stating both at once
is refused rather than settled by which branch was written first, and a row
that is genuinely zero on both sides stays a zero-amount row.

A date is read at the width its format declares. PHP's `Y` matches one to
four digits and raises no parse warning for the short reading, so
`26-05-01` under a `Y-m-d` preset was booked in the year 26.
`SafeDate::fromFormatOrNull()` now refuses a year before 1000, which is
exactly the reading a four-digit `Y` came up short on; MT940's sliding
window is a two-digit year a format declares as two digits (`ymd`) and is
untouched.

### HeaderSniffer

Validates a local file matches its declared source format *before* any
adapter starts parsing: the first 8 KB of bytes, the file extension,
the CSV header row, and (for the XML formats) the document namespace
URI. For a header-name preset the columns checked are
`CsvPreset::requiredHeaders()` — the discriminating `headerSignature`
PLUS every column `GenericCsvAdapter` addresses through `cell()`, whose
miss is a throw. The two are derived from one place because a required
column absent from the check is still refused, just later and worse:
`InvalidAmountException` is not a `NamesAFormatMismatch`, so the reader
got a detail-free "read part-way" instead of the column's name. A column
read through `optionalCell()` (Revolut's `Fee`) stays out of the list. It also holds the two receipt arms — `eml` against an
`EmlHeaderProfile` RFC 822 header signature, `mbox` against the
"From " line the archive opens with — even though neither format
reaches an adapter in this module. The sniff is the wizard's one
validation seam, and moving those two out would give the receipt
transports a different failure message for the same kind of mistake.
It is also where a file's read ceiling is enforced: the CSV arms refuse a file
carrying a line longer than `SourceFileCeilings::MAX_CSV_LINE_BYTES` (64 KB),
and the CAMT arm refuses a statement past `MAX_CAMT_ENTRIES`. Both raise
`ReadCeilingExceededException`, which is deliberately not a
`NamesAFormatMismatch` — the file is the format it claims to be — so the reader
is told the file stopped short rather than sent to check their bank. The
measurements are on
[what a file expands into](what-a-file-expands-into.md).
A leading UTF-8 byte-order mark is stripped before parsing so
files exported through tools that prepend one (Excel, some browser
downloads) sniff cleanly. The PayPal CSV sniff additionally rejects the
Saldorapport (Balance Reconciliation Report) export before the
language-profile check — its `RH`/`RD`/`RF` record-type-prefixed first
cell never appears as a column name in the per-event Rapport
Transactiegegevens export, so detecting it yields an actionable "wrong
export" hint instead of a confusing "language profile not supported"
fallback.
