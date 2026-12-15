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
use Taxora\Sdk\ValueObjects\ComplianceEnrollment;
use Taxora\Sdk\ValueObjects\ComplianceInvoiceLine;
use Taxora\Sdk\ValueObjects\ComplianceInvoiceTotals;
use Taxora\Sdk\ValueObjects\ComplianceLineTax;
use Taxora\Sdk\ValueObjects\ComplianceTransaction;

/**
 * Rounding amount on e-invoices (EN 16931 BT-114, #920): sent only when given, at most ±0.99,
 * a full credit note keeps it, and the enrollment setting for automatic balancing.
 */
final class ComplianceRoundingTest extends TestCase
{
    public function testCreateSendsTheRoundingDifferenceOfTheExpectedTotal(): void
    {
        // 5 × 70.4832 at 25 %: lines 352.42 + VAT 88.11 = 440.53; the invoicing software shows 441.
        $lines = [new ComplianceInvoiceLine('Vare', 5, '70.4832', [ComplianceLineTax::rate(25, 'MVA')])];
        $totals = ComplianceInvoiceTotals::fromLines($lines, expectedTotal: 441, tolerance: 0.99);
        self::assertSame('0.47', $totals->roundingDifference);

        $http = new SequenceHttpClient([$this->created()]);
        $this->endpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'NO-R-1',
            invoiceDate: '2027-01-04',
            subtotal: $totals->subtotal,
            total: 441,
            invoiceLines: $lines,
            taxAmount: $totals->taxAmount,
            roundingAmount: $totals->roundingDifference,
        );

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('0.47', $body['rounding_amount']);
    }

    public function testWithoutOrWithZeroRoundingTheBodyHasNoRoundingField(): void
    {
        $http = new SequenceHttpClient([$this->created(), $this->created()]);
        foreach ([null, 0] as $rounding) {
            $this->endpoint($http)->createTransaction(
                enrollmentId: 21,
                transactionType: 'b2b_domestic_outbound',
                invoiceNumber: 'NO-2',
                invoiceDate: '2027-01-04',
                subtotal: 1000,
                total: 1250,
                invoiceLines: [new ComplianceInvoiceLine('Vare', 1, 1000, [ComplianceLineTax::rate(25, 'MVA')])],
                taxAmount: 250,
                roundingAmount: $rounding,
            );
        }

        foreach ($http->requests as $request) {
            self::assertArrayNotHasKey('rounding_amount', json_decode((string) $request->getBody(), true));
        }
    }

    public function testImpossibleRoundingAmountsAreRefusedBeforeARequest(): void
    {
        foreach ([1, '-1.00', 0.995, '0.123', 'abc'] as $rounding) {
            $http = new SequenceHttpClient([]);
            try {
                $this->endpoint($http)->updateTransaction(1, roundingAmount: $rounding);
                self::fail('Expected an exception for ' . var_export($rounding, true));
            } catch (InvalidArgumentException) {
                self::assertCount(0, $http->requests);
            }
        }
    }

    public function testUpdateSendsZeroToRemoveTheRoundingAmount(): void
    {
        $http = new SequenceHttpClient([$this->created(200), $this->created(200)]);

        $this->endpoint($http)->updateTransaction(1, roundingAmount: 0);
        $this->endpoint($http)->updateTransaction(1, roundingAmount: '-0.39');

        self::assertSame(['rounding_amount' => '0.00'], json_decode((string) $http->requests[0]->getBody(), true));
        self::assertSame(['rounding_amount' => '-0.39'], json_decode((string) $http->requests[1]->getBody(), true));
    }

    public function testTheTransactionCarriesItsRoundingAndAFullCreditNoteKeepsIt(): void
    {
        $original = ComplianceTransaction::fromArray([
            'id' => 7, 'compliance_enrollment_id' => 21, 'country' => 'no', 'transaction_type' => 'b2b_domestic_outbound',
            'state' => 'submitted', 'document_type' => 'invoice', 'invoice_number' => 'NO-R-1', 'invoice_date' => '2027-01-04',
            'currency' => 'NOK', 'subtotal' => '352.42', 'tax_amount' => '88.11', 'total' => '441.00',
            'rounding_amount' => '0.47', 'rounding_amount_source' => 'auto',
            'counterparty_name' => 'Kunde AS', 'counterparty_register_id' => '923609016',
            'provider_payload' => ['invoice' => ['invoice_lines_attributes' => [
                ['description' => 'Vare', 'quantity' => 5, 'price' => 70.4832,
                    'taxes_attributes' => [['name' => 'MVA', 'percent' => 25, 'category' => 'S']]],
            ]]],
        ]);
        self::assertSame('0.47', $original->roundingAmount);
        self::assertSame('auto', $original->roundingAmountSource);

        $http = new SequenceHttpClient([$this->created()]);
        $this->endpoint($http)->createCreditNote($original, 'GS-1', '2027-01-10');

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('0.47', $body['rounding_amount']);
        self::assertSame('441.00', (string) $body['total']);
    }

    public function testEnrollmentSettingsAreSentAndRead(): void
    {
        $http = new SequenceHttpClient([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'success' => true,
            'data' => [
                'id' => 21, 'country' => 'NO', 'status' => 'active', 'regime_config' => [],
                'invoice_rounding' => true, 'rounding_auto_balance' => true,
            ],
        ]))]);

        $enrollment = $this->endpoint($http)->updateEnrollmentSettings(21, roundingAutoBalance: true);

        self::assertSame('PATCH', $http->requests[0]->getMethod());
        self::assertStringEndsWith('/compliance/enrollments/21/settings', (string) $http->requests[0]->getUri());
        self::assertSame(['rounding_auto_balance' => true], json_decode((string) $http->requests[0]->getBody(), true));
        self::assertTrue($enrollment->invoiceRounding);
        self::assertTrue($enrollment->roundingAutoBalance);

        $plain = ComplianceEnrollment::fromArray(['id' => 3, 'status' => 'active']);
        self::assertFalse($plain->invoiceRounding);
        self::assertNull($plain->roundingAutoBalance);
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
