<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Http\Factory\Guzzle\RequestFactory;
use Http\Factory\Guzzle\StreamFactory;
use PHPUnit\Framework\TestCase;
use Taxora\Sdk\Endpoints\EReportingEndpoint;
use Taxora\Sdk\Enums\ApiVersion;
use Taxora\Sdk\Http\ApiKeyMiddleware;
use Taxora\Sdk\Http\AuthMiddleware;
use Taxora\Sdk\Http\InMemoryTokenStorage;
use Taxora\Sdk\Tests\Fixtures\SequenceHttpClient;
use Taxora\Sdk\ValueObjects\ComplianceInvoiceDiscount;
use Taxora\Sdk\ValueObjects\ComplianceInvoiceLine;
use Taxora\Sdk\ValueObjects\ComplianceInvoiceTotals;
use Taxora\Sdk\ValueObjects\ComplianceLineDiscount;
use Taxora\Sdk\ValueObjects\ComplianceLineTax;
use Taxora\Sdk\ValueObjects\ComplianceTransaction;

/**
 * Discounts on e-invoices: per line and on the whole invoice. The totals are computed exactly as
 * the API does (checked against a sent EHF invoice); without discounts nothing changes.
 */
final class ComplianceDiscountsTest extends TestCase
{
    public function testTotalsMatchTheSentEInvoice(): void
    {
        // 10 × 15 at 25 % less 10 % = 135.00; 4 × 20 at 15 % = 80.00; 5 % on everything = 10.75 → 6.75 / 4.00.
        $totals = ComplianceInvoiceTotals::fromLines(
            $this->lines(20),
            discounts: [ComplianceInvoiceDiscount::percent(5, 'Treuerabatt')],
        );

        self::assertSame('204.25', $totals->subtotal);
        self::assertSame('43.46', $totals->taxAmount);   // 32.06 + 11.40
        self::assertSame('247.71', $totals->total);
    }

    public function testInvoiceDiscountsApplyInTheOrderGiven(): void
    {
        $lines = $this->lines(25);
        $fixedFirst = [
            ComplianceInvoiceDiscount::amount(20, 'Treuerabatt', taxPercent: 25, taxCategory: 's'),
            ComplianceInvoiceDiscount::percent(5, 'Rabatt auf alles'),
        ];

        $totals = ComplianceInvoiceTotals::fromLines($lines, discounts: $fixedFirst);

        self::assertSame('203.25', $totals->subtotal);
        self::assertSame('41.36', $totals->taxAmount);   // 27.18 + 14.18
        self::assertSame('244.61', $totals->total);
    }

    public function testTotalsWithoutDiscountsAreUnchanged(): void
    {
        $lines = [
            new ComplianceInvoiceLine('Chair', 3, 111.11, [new ComplianceLineTax('MVA', 25, 'S')]),
            new ComplianceInvoiceLine('Book', 2, 10.00, [new ComplianceLineTax('MVA', 12, 'S')]),
        ];

        $totals = ComplianceInvoiceTotals::fromLines($lines);

        self::assertSame('353.33', $totals->subtotal);
        self::assertSame('85.73', $totals->taxAmount);
    }

    public function testImpossibleDiscountsAreRefusedBeforeARequest(): void
    {
        foreach ([
            static fn () => ComplianceLineDiscount::percent(0),
            static fn () => ComplianceLineDiscount::percent(101),
            static fn () => ComplianceLineDiscount::amount(-5),
            static fn () => ComplianceInvoiceDiscount::percent(5, taxPercent: 120),
            static fn () => ComplianceInvoiceTotals::fromLines(
                [new ComplianceInvoiceLine('X', 1, 10, [ComplianceLineTax::rate(25)], discount: ComplianceLineDiscount::amount(11))],
            ),
            static fn () => ComplianceInvoiceTotals::fromLines(
                [new ComplianceInvoiceLine('X', 1, 10, [ComplianceLineTax::rate(25)])],
                discounts: [ComplianceInvoiceDiscount::amount(1, taxPercent: 15)],
            ),
        ] as $i => $attempt) {
            try {
                $attempt();
                self::fail("attempt $i should have been refused");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testCreateSendsLineAndInvoiceDiscounts(): void
    {
        $http = new SequenceHttpClient([$this->created()]);
        $lines = $this->lines(20);
        $discounts = [ComplianceInvoiceDiscount::percent(5, 'Treuerabatt')];
        $totals = ComplianceInvoiceTotals::fromLines($lines, discounts: $discounts);

        $this->endpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'NO-DISC-1',
            invoiceDate: '2027-01-04',
            subtotal: $totals->subtotal,
            total: $totals->total,
            invoiceLines: $lines,
            taxAmount: $totals->taxAmount,
            counterpartyRegisterId: '923609016',
            discounts: $discounts,
        );

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertEquals(['percent' => 10], $body['invoice_lines_attributes'][0]['discount']);
        self::assertArrayNotHasKey('discount', $body['invoice_lines_attributes'][1]);
        self::assertEquals([['percent' => 5, 'reason' => 'Treuerabatt']], $body['discounts']);
    }

    public function testWithoutDiscountsTheBodyHasNoDiscountFields(): void
    {
        $http = new SequenceHttpClient([$this->created()]);

        $this->endpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'NO-2',
            invoiceDate: '2027-01-04',
            subtotal: 1000,
            total: 1250,
            invoiceLines: [new ComplianceInvoiceLine('Vare', 1, 1000, [ComplianceLineTax::rate(25, 'MVA')])],
            taxAmount: 250,
        );

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertArrayNotHasKey('discounts', $body);
        self::assertArrayNotHasKey('discount', $body['invoice_lines_attributes'][0]);
    }

    public function testUpdateCanRemoveTheInvoiceDiscounts(): void
    {
        $http = new SequenceHttpClient([$this->created(200), $this->created(200)]);

        $this->endpoint($http)->updateTransaction(1, discounts: []);
        $this->endpoint($http)->updateTransaction(1, internalReference: 'PO-1');

        self::assertSame(['discounts' => []], json_decode((string) $http->requests[0]->getBody(), true));
        self::assertArrayNotHasKey('discounts', json_decode((string) $http->requests[1]->getBody(), true));
    }

    public function testTheTransactionCarriesItsDiscountsAndAFullCreditNoteKeepsThem(): void
    {
        $original = ComplianceTransaction::fromArray([
            'id' => 7, 'compliance_enrollment_id' => 21, 'country' => 'no', 'transaction_type' => 'b2b_domestic_outbound',
            'state' => 'submitted', 'document_type' => 'invoice', 'invoice_number' => 'NO-DISC-1', 'invoice_date' => '2027-01-04',
            'currency' => 'NOK', 'subtotal' => '204.25', 'tax_amount' => '43.46', 'total' => '247.71',
            'counterparty_name' => 'Kunde AS', 'counterparty_register_id' => '923609016',
            'discounts' => [['percent' => 5, 'reason' => 'Treuerabatt']],
            'provider_payload' => ['invoice' => ['invoice_lines_attributes' => [
                ['description' => 'Kalender', 'quantity' => 10, 'price' => 15, 'discount' => ['percent' => 10],
                    'taxes_attributes' => [['name' => 'MVA', 'percent' => 25, 'category' => 'S']]],
                ['description' => 'Bok', 'quantity' => 4, 'price' => 20,
                    'taxes_attributes' => [['name' => 'MVA', 'percent' => 15, 'category' => 'S']]],
            ]]],
        ]);
        self::assertCount(1, $original->discounts);
        self::assertSame('5', $original->discounts[0]->percent);

        $http = new SequenceHttpClient([$this->created()]);
        $this->endpoint($http)->createCreditNote($original, 'GS-1', '2027-01-10');

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertEquals([['percent' => 5, 'reason' => 'Treuerabatt']], $body['discounts']);
        self::assertEquals(['percent' => 10], $body['invoice_lines_attributes'][0]['discount']);
        self::assertSame('247.71', (string) $body['total']);
    }

    /** @return list<ComplianceInvoiceLine> */
    private function lines(float $secondPrice): array
    {
        return [
            new ComplianceInvoiceLine('Kalender', 10, 15, [ComplianceLineTax::rate(25, 'MVA')], discount: ComplianceLineDiscount::percent(10)),
            new ComplianceInvoiceLine('Bok', 4, $secondPrice, [ComplianceLineTax::rate(15, 'MVA')]),
        ];
    }

    private function created(int $status = 201): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode([
            'success' => true,
            'data' => [
                'id' => 1, 'compliance_enrollment_id' => 21, 'country' => 'no', 'regime' => 'peppol_bis3',
                'transaction_type' => 'b2b_domestic_outbound', 'state' => 'submitted', 'invoice_number' => 'NO-2',
                'invoice_date' => '2027-01-04', 'currency' => 'NOK', 'subtotal' => '1000', 'tax_amount' => '250', 'total' => '1250',
            ],
        ]));
    }

    private function endpoint(SequenceHttpClient $http): EReportingEndpoint
    {
        $tokens = new InMemoryTokenStorage();

        return new EReportingEndpoint(
            http: $http,
            req: new RequestFactory(),
            stream: new StreamFactory(),
            apiKey: new ApiKeyMiddleware('test-key'),
            auth: new AuthMiddleware($tokens),
            tokens: $tokens,
            refreshCallback: static function (): void {
            },
            baseUrl: 'https://sandbox.taxora.io',
            apiVersion: ApiVersion::V1,
        );
    }
}
