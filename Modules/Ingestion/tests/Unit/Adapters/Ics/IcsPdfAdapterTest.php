<?php

declare(strict_types=1);

use Modules\Core\Public\Support\PatternScan;
use Modules\Ingestion\Internal\Adapters\Ics\IcsAmountParser;
use Modules\Ingestion\Internal\Adapters\Ics\IcsDateParser;
use Modules\Ingestion\Internal\Adapters\Ics\IcsPdfAdapter;
use Modules\Ingestion\Internal\Adapters\Ics\IcsPdfHeaderProfile;
use Modules\Ingestion\Internal\Adapters\Ics\IcsStatementHeader;
use Modules\Ingestion\Internal\Adapters\Ics\PdfTextExtractor;
use Modules\Ingestion\Internal\Exceptions\SniffMismatchException;
use Modules\Ingestion\Public\Contracts\AccountResolver;
use Modules\Ingestion\Public\Dto\AccountResolution;
use Modules\Ingestion\Public\Dto\SourceTransactionDto;
use Modules\Ingestion\Public\Services\HeaderSniffer;
use Modules\Ingestion\Public\Services\SourceAdapterRegistry;
use Modules\Ledger\Public\Dto\StatementSummaryData;

// The PdfTextExtractor double returns the committed ics-sample-1.txt verbatim,
// so the adapter runs against a real Mijn ICS statement's text layout without
// ever shelling out to pdftotext. The sniffer is the real one, hence the
// tiny .pdf as the path argument.

beforeEach(function (): void {
    $this->resolver = new class implements AccountResolver
    {
        public function resolve(string $iban): AccountResolution
        {
            return AccountResolution::unknown($iban);
        }
    };

    $this->fixtureTxt = base_path('Modules/Ingestion/tests/fixtures/ics/ics-sample-1.txt');
    $this->tinyPdf = base_path('Modules/Ingestion/tests/fixtures/ics/ics-sample-tiny.pdf');

    $this->extractorDouble = new class($this->fixtureTxt) extends PdfTextExtractor
    {
        public function __construct(private readonly string $fixtureTxt)
        {
            parent::__construct();
        }

        public function extract(string $pdfPath): string
        {
            $contents = file_get_contents($this->fixtureTxt);
            if ($contents === false) {
                throw new RuntimeException('Could not read ICS text fixture.');
            }

            return $contents;
        }
    };

    $this->adapter = new IcsPdfAdapter(
        new HeaderSniffer,
        $this->extractorDouble,
        new IcsAmountParser,
        new IcsStatementHeader(new IcsDateParser),
    );
});

it('reports its stable format identifier as ics-pdf', function (): void {
    expect($this->adapter->format())->toBe('ics-pdf');
})->group('phase-3');

it('parses the redacted .txt fixture into the expected SourceTransactionDto stream', function (): void {
    /** @var list<SourceTransactionDto> $dtos */
    $dtos = iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    // 22 transactions on page 1 plus 16 on page 2, with each Wisselkoers FX
    // line folded into its merchant row rather than counted separately.
    expect($dtos)->toHaveCount(38);

    foreach ($dtos as $dto) {
        expect($dto)->toBeInstanceOf(SourceTransactionDto::class);
    }

    $serialized = array_map(
        static fn (SourceTransactionDto $dto): array => [
            'sourceRowIndex' => $dto->sourceRowIndex,
            'bookedAt' => $dto->bookedAt->toDateString(),
            'postedAt' => $dto->postedAt->toDateString(),
            'currency' => $dto->currency,
            'amountMinor' => $dto->amountMinor,
            'settledAmountMinor' => $dto->settledAmountMinor,
            'settledCurrency' => $dto->settledCurrency,
            'counterpartyName' => $dto->counterpartyName,
            'description' => $dto->description,
        ],
        $dtos,
    );

    expect($serialized)->toMatchSnapshot();
})->group('phase-3');

it('preserves the per-transaction extracted-text block in rawPayload under the ics-pdf format discriminator', function (): void {
    /** @var list<SourceTransactionDto> $dtos */
    $dtos = iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    foreach ($dtos as $dto) {
        expect($dto->rawPayload)->toHaveKey('format');
        expect($dto->rawPayload['format'])->toBe('ics-pdf');
        expect($dto->rawPayload)->toHaveKey('extractedText');
        expect($dto->rawPayload['extractedText'])->toBeString();
        expect($dto->rawPayload['extractedText'])->not->toBe('');
    }
})->group('phase-3');

it('emits monotonically increasing sourceRowIndex starting at zero', function (): void {
    /** @var list<SourceTransactionDto> $dtos */
    $dtos = iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    foreach ($dtos as $i => $dto) {
        expect($dto->sourceRowIndex)->toBe($i);
    }
})->group('phase-3');

it('rejects a file that fails the magic-byte sniff before reading any transaction', function (): void {
    // The redacted `.txt` fixture neither begins with %PDF- nor carries a
    // `.pdf` extension, so the real sniffer rejects it.
    expect(function (): void {
        iterator_to_array(
            $this->adapter->parse($this->fixtureTxt, $this->resolver),
            false,
        );
    })->toThrow(SniffMismatchException::class);
})->group('phase-3');

it('yields native + settled pair for a foreign-currency row', function (): void {
    /** @var list<SourceTransactionDto> $dtos */
    $dtos = iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    $pixelForge = null;
    foreach ($dtos as $dto) {
        if ($dto->counterpartyName !== null && str_contains($dto->counterpartyName, 'PIXEL FORGE')) {
            $pixelForge = $dto;
            break;
        }
    }

    expect($pixelForge)->not->toBeNull();
    /** @var SourceTransactionDto $pixelForge */
    expect($pixelForge->currency)->toBe('USD');
    expect($pixelForge->amountMinor)->toBe(-6400);
    expect($pixelForge->settledAmountMinor)->toBe(-5556);
    expect($pixelForge->settledCurrency)->toBe('EUR');
})->group('phase-3');

it('yields settledAmountMinor = null for an EUR-native row', function (): void {
    /** @var list<SourceTransactionDto> $dtos */
    $dtos = iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    // The first row (`IDEAL BETALING, DANK U`) is EUR-native and credited (`Bij`).
    $first = $dtos[0];
    expect($first->currency)->toBe('EUR');
    expect($first->settledAmountMinor)->toBeNull();
    expect($first->settledCurrency)->toBeNull();
})->group('phase-3');

it('discards card-number text from the per-transaction block before writing rawPayload', function (): void {
    /** @var list<SourceTransactionDto> $dtos */
    $dtos = iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    foreach ($dtos as $dto) {
        $block = $dto->rawPayload['extractedText'] ?? '';
        expect($block)->toBeString();
        /** @var string $block */
        expect(PatternScan::matches('/\*{4}-\*{4}-\*{4}-/u', $block))->toBeFalse();
        expect(PatternScan::matches('/\d{12,}/', $block))->toBeFalse();
    }
})->group('phase-3');

it('exposes statement-summary tokens via statementMetadata() after parse() completes', function (): void {
    iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    $metadata = $this->adapter->statementMetadata();

    expect($metadata)->toBeInstanceOf(StatementSummaryData::class);
    /** @var StatementSummaryData $metadata */
    expect($metadata->openingBalanceMinor)->not->toBeNull();
    expect($metadata->closingBalanceMinor)->not->toBeNull();
    expect($metadata->extras)->not->toBeNull();
    /** @var array<string, mixed> $extras */
    $extras = $metadata->extras;
    expect($extras)->toHaveKey('issuer');
    expect($extras['issuer'])->toBe('Mastercard');
    expect($extras)->toHaveKey('cardholderName');
    expect($extras['cardholderName'])->toBe('STRIPPED');
    expect($extras)->toHaveKey('cardLast4');
    // Empirical fixture's last-four is redacted to `XXXX`.
    expect($extras['cardLast4'])->toBe('XXXX');
})->group('phase-3');

it('parses the six empirical summary amounts column-by-column from the four-token header + the two-column limit block', function (): void {
    iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    $metadata = $this->adapter->statementMetadata();

    expect($metadata)->toBeInstanceOf(StatementSummaryData::class);
    /** @var StatementSummaryData $metadata */
    // Both balances are signed negative because both are marked `Af`, which is
    // owed to ICS. The numbers come off page 1's four-column header, which
    // reads `€ 512,38 Af  € 512,38 Bij  € 1.396,85 Af  € 1.396,85 Af` — every
    // column of it in the direction the fixed per-column sign assumed.
    expect($metadata->openingBalanceMinor)->toBe(-51238);
    expect($metadata->closingBalanceMinor)->toBe(-139685);

    /** @var array<string, mixed> $extras */
    $extras = $metadata->extras;
    expect($extras['totalReceivedMinor'])->toBe(51238);
    expect($extras['totalChargesMinor'])->toBe(-139685);
    expect($extras['creditLimitMinor'])->toBe(300000);
    expect($extras['minimumDueMinor'])->toBe(139685);
})->group('phase-3');

// Line 57 of the committed statement: "Het minimaal te betalen bedrag ad
// EUR 1.396,85 verwachten wij voor 8 maart 2026". The app used to date this
// statement 2026-02-17 -- period_end plus a constant grace -- nineteen days
// before the day the issuer asked for.
/**
 * @link ../../../../../../.docs/conventions/invariants-from-shipped-failures.md#a-tolerance-calibrated-on-a-synthesised-fixture-while-a-real-one-disagrees
 */
it('reads the payment deadline the statement prints for itself', function (): void {
    iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    $metadata = $this->adapter->statementMetadata();

    expect($metadata)->toBeInstanceOf(StatementSummaryData::class);
    /** @var StatementSummaryData $metadata */
    expect($metadata->paymentDueDate?->toDateString())->toBe('2026-03-08');
    expect($metadata->periodEnd?->toDateString())->toBe('2026-02-12');
})->group('phase-3');

it('reads the statement sequence number from the Volgnummer column', function (): void {
    iterator_to_array($this->adapter->parse($this->tinyPdf, $this->resolver), false);

    $metadata = $this->adapter->statementMetadata();

    expect($metadata)->toBeInstanceOf(StatementSummaryData::class);
    /** @var StatementSummaryData $metadata */
    expect($metadata->statementNumber)->toBe('2');
})->group('phase-3');

it('registers under the ics-pdf key in the SourceAdapterRegistry', function (): void {
    $registry = app(SourceAdapterRegistry::class);

    $adapter = $registry->for(IcsPdfHeaderProfile::FORMAT);

    expect($adapter)->toBeInstanceOf(IcsPdfAdapter::class);
    expect($registry->supportedFormats())->toContain('ics-pdf');
})->group('phase-3');
