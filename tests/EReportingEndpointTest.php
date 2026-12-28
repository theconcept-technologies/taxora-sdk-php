<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Http\Factory\Guzzle\RequestFactory;
use Http\Factory\Guzzle\StreamFactory;
use PHPUnit\Framework\TestCase;
use Taxora\Sdk\Endpoints\EReportingEndpoint;
use Taxora\Sdk\Enums\ComplianceDeliveryAction;
use Taxora\Sdk\Enums\ApiVersion;
use Taxora\Sdk\Enums\ComplianceDocumentType;
use Taxora\Sdk\Enums\ComplianceEInvoiceFormat;
use Taxora\Sdk\Enums\ComplianceInvoiceDelivery;
use Taxora\Sdk\Enums\ComplianceEnrollmentStatus;
use Taxora\Sdk\Enums\ComplianceService;
use Taxora\Sdk\Enums\ComplianceTaxReportState;
use Taxora\Sdk\Enums\ComplianceTransactionState;
use Taxora\Sdk\Enums\ComplianceInvoicePaymentMeans;
use Taxora\Sdk\Enums\ComplianceTransactionType;
use Taxora\Sdk\Enums\Language;
use Taxora\Sdk\Enums\PeppolLookupStatus;
use Taxora\Sdk\Exceptions\HttpException;
use Taxora\Sdk\Exceptions\ValidationException;
use Taxora\Sdk\Http\ApiKeyMiddleware;
use Taxora\Sdk\Http\AuthMiddleware;
use Taxora\Sdk\Http\InMemoryTokenStorage;
use Taxora\Sdk\Http\Token;
use Taxora\Sdk\Tests\Fixtures\SequenceHttpClient;
use Taxora\Sdk\ValueObjects\ComplianceEurEquivalent;
use Taxora\Sdk\ValueObjects\ComplianceInvoiceLine;
use Taxora\Sdk\ValueObjects\ComplianceLineTax;
use Taxora\Sdk\ValueObjects\ComplianceNotificationSettings;
use Taxora\Sdk\ValueObjects\ComplianceTransaction;
use Taxora\Sdk\ValueObjects\PeppolLookupResult;
use Taxora\Sdk\ValueObjects\RegistryCompany;
use Taxora\Sdk\ValueObjects\RevenueStatistics;
use Taxora\Sdk\ValueObjects\RevenueTimeBucket;
use Taxora\Sdk\ValueObjects\RevenueTotals;

final class EReportingEndpointTest extends TestCase
{
    private RequestFactory $requestFactory;
    private StreamFactory $streamFactory;

    protected function setUp(): void
    {
        $this->requestFactory = new RequestFactory();
        $this->streamFactory = new StreamFactory();
    }

    /* ---------- enrollments ---------- */

    public function testCreateEnrollmentPostsSnakeCaseBodyAndReturnsEnrollment(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload(),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $enrollment = $this->createEndpoint($http)->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: new DateTimeImmutable('2026-09-01'),
            siret: '12345678900012',
            vatNumber: 'FR32123456789',
            companyName: 'Acme SARL',
            address: '10 Rue de la Paix',
            city: 'Paris',
            postalcode: '75001',
            autoActivate: false,
        );

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/compliance/enrollments', $request->getUri()->getPath());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));

        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame('12345678900012', $payload['siret']);
        self::assertSame('FR32123456789', $payload['vat_number']);
        self::assertSame('Acme SARL', $payload['company_name']);
        self::assertSame('tax@acme.fr', $payload['email']);
        self::assertSame('47', $payload['naf_code']);
        self::assertSame('pme', $payload['enterprise_size']);
        self::assertSame('mixed', $payload['type_operation']);
        self::assertSame('2026-09-01', $payload['reporting_start_date']);
        self::assertFalse($payload['auto_activate'], 'auto_activate=false must survive the null filter');
        self::assertArrayNotHasKey('siren', $payload, 'null fields are not sent');
        self::assertArrayNotHasKey('province', $payload);

        self::assertSame(12, $enrollment->id);
        self::assertSame(42, $enrollment->companyId);
        self::assertSame(ComplianceEnrollmentStatus::REGIME_ACTIVATED, $enrollment->status);
        self::assertSame('Regime activated', $enrollment->statusLabel);
        self::assertSame('83428', $enrollment->providerAccountId);
        self::assertSame('FR32123456789', $enrollment->taxId);
        self::assertSame('12345678900012', $enrollment->companyRegisterId);
        self::assertSame(['naf_code' => '47', 'enterprise_size' => 'pme', 'type_operation' => 'mixed'], $enrollment->regimeConfig);
        self::assertSame('2026-09-01', $enrollment->reportingStartDate);
        self::assertSame('tax@acme.fr', $enrollment->notificationEmail);
        self::assertTrue($enrollment->autoSend);
    }

    public function testCreateEnrollmentSendsVatRegimeAndMigrationCode(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload(),
            ])),
        ]);

        $this->createEndpoint($http)->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'goods',
            reportingStartDate: '2026-09-01',
            siret: '12345678900012',
            vatRegime: 'reel_normal_mensuel',
            migrationCode: '  MIG-123  ',
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('reel_normal_mensuel', $payload['vat_regime']);
        self::assertTrue($payload['migrating']);
        self::assertSame('MIG-123', $payload['migration_code']);
    }

    public function testCreateEnrollmentRejectsUnknownVatRegimeAndEmptyMigrationCode(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        try {
            $endpoint->createEnrollment(email: 'tax@acme.fr', nafCode: '47', enterpriseSize: 'pme', typeOperation: 'goods', reportingStartDate: '2026-09-01', siret: '12345678900012', vatRegime: 'monthly');
            self::fail('unknown vatRegime must be rejected');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('vatRegime', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $endpoint->createEnrollment(email: 'tax@acme.fr', nafCode: '47', enterpriseSize: 'pme', typeOperation: 'goods', reportingStartDate: '2026-09-01', siret: '12345678900012', vatRegime: 'simplifie', migrationCode: ' ');
    }

    public function testCreateEnrollmentWithSirenOnlyOmitsNullFields(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload(),
            ])),
        ]);

        $this->createEndpoint($http)->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '62',
            enterpriseSize: 'micro',
            typeOperation: 'services',
            reportingStartDate: '2026-09-01',
            siren: '123456789',
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('123456789', $payload['siren']);
        self::assertArrayNotHasKey('siret', $payload);
        self::assertArrayNotHasKey('auto_activate', $payload, 'unset auto_activate defers to the server default (true)');
        self::assertSame(
            ['siren', 'email', 'naf_code', 'enterprise_size', 'type_operation', 'reporting_start_date'],
            array_keys($payload),
        );
    }

    public function testCreateEnrollmentRequiresSiretOrSiren(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->createEnrollment(
                email: 'tax@acme.fr',
                nafCode: '47',
                enterpriseSize: 'pme',
                typeOperation: 'mixed',
                reportingStartDate: '2026-09-01',
            );
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('At least one of siret or siren is required.', $exception->getMessage());
        }

        self::assertCount(0, $http->requests, 'No HTTP request should be made when validation fails.');
    }

    public function testCreateEnrollmentRejectsWrongSiretLength(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('siret must be exactly 14 characters.');

        $endpoint->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siret: '123456789',
        );
    }

    public function testCreateEnrollmentRejectsWrongSirenLength(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('siren must be exactly 9 characters.');

        $endpoint->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siren: '12345678900012',
        );
    }

    public function testCreateEnrollmentRejectsEmailWithoutAtSign(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('email must be a valid e-mail address.');

        $endpoint->createEnrollment(
            email: 'not-an-email',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siret: '12345678900012',
        );
    }

    public function testCreateEnrollmentRejectsBlankEmail(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('email must be a valid e-mail address.');

        $endpoint->createEnrollment(
            email: '   ',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siret: '12345678900012',
        );
    }

    public function testCreateEnrollmentRejectsNonTwoDigitNafCode(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nafCode must be exactly 2 digits');

        $endpoint->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47.91Z',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siret: '12345678900012',
        );
    }

    public function testCreateEnrollmentRejectsUnknownEnterpriseSize(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('enterpriseSize must be one of "micro", "pme", "eti", "ge", got "huge".');

        $endpoint->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'huge',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siret: '12345678900012',
        );
    }

    public function testCreateEnrollmentRejectsUnknownTypeOperation(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('typeOperation must be one of "services", "goods", "mixed", got "consulting".');

        $endpoint->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'consulting',
            reportingStartDate: '2026-09-01',
            siret: '12345678900012',
        );
    }

    public function testCreateEnrollmentRejectsMalformedReportingStartDate(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Date string must be in Y-m-d format.');

        $endpoint->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '01.09.2026',
            siret: '12345678900012',
        );
    }

    public function testCreateEnrollmentSurfacesProviderErrorAs502HttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(502, ['Content-Type' => 'application/json'], json_encode([
                'success' => false,
                'message' => 'Provider error: B2Brouter account creation failed',
            ])),
        ]);

        try {
            $this->createEndpoint($http)->createEnrollment(
                email: 'tax@acme.fr',
                nafCode: '47',
                enterpriseSize: 'pme',
                typeOperation: 'mixed',
                reportingStartDate: '2026-09-01',
                siret: '12345678900012',
            );
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(502, $exception->getStatusCode());
            self::assertStringContainsString('Provider error', $exception->getMessage());
            self::assertCount(1, $http->requests);
        }
    }

    public function testCreateEnrollmentThrowsValidationExceptionOn422(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"message":"The siret has already been taken.","errors":{"siret":["The siret has already been taken."]}}'),
        ]);

        try {
            $this->createEndpoint($http)->createEnrollment(
                email: 'tax@acme.fr',
                nafCode: '47',
                enterpriseSize: 'pme',
                typeOperation: 'mixed',
                reportingStartDate: '2026-09-01',
                siret: '12345678900012',
            );
            $this->fail('Expected ValidationException to be thrown.');
        } catch (ValidationException $exception) {
            self::assertSame(422, $exception->getCode());
            self::assertSame('The siret has already been taken.', $exception->getMessage());
            self::assertSame(['siret' => ['The siret has already been taken.']], $exception->getErrors());
            self::assertCount(1, $http->requests);
        }
    }

    public function testGetEnrollmentFetchesByIdAndMapsUnknownStatusToUnknown(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload(['status' => 'something_new', 'status_label' => 'Something new']),
            ])),
        ]);

        $enrollment = $this->createEndpoint($http)->getEnrollment(12);

        self::assertSame('GET', $http->requests[0]->getMethod());
        self::assertSame('/v1/compliance/enrollments/12', $http->requests[0]->getUri()->getPath());
        self::assertSame(ComplianceEnrollmentStatus::UNKNOWN, $enrollment->status);
        self::assertSame('Something new', $enrollment->statusLabel, 'The server label is still available for unknown statuses');
    }

    public function testGetEnrollmentRejectsNonPositiveId(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('id must be a positive integer.');

        $endpoint->getEnrollment(0);
    }

    public function testListEnrollmentsUnwrapsDoubleEnvelope(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [self::enrollmentPayload(), self::enrollmentPayload(['id' => 13, 'status' => 'error_activation'])],
                    'meta' => ['current_page' => 2, 'per_page' => 2, 'total' => 5, 'last_page' => 3],
                ],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listEnrollments(page: 2, perPage: 2);

        self::assertCount(2, $page);
        self::assertSame(2, $page->currentPage);
        self::assertSame(2, $page->perPage);
        self::assertSame(5, $page->total);
        self::assertSame(3, $page->lastPage);
        self::assertSame(12, $page->rows[0]->id);
        self::assertSame(ComplianceEnrollmentStatus::ERROR_ACTIVATION, $page->rows[1]->status);
        self::assertTrue($page->rows[1]->status->isError());

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/enrollments', $request->getUri()->getPath());
        self::assertSame('page=2&per_page=2', $request->getUri()->getQuery());
    }

    public function testListEnrollmentsDefaultsMetaWhenMissing(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['data' => [self::enrollmentPayload()]],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listEnrollments();

        self::assertCount(1, $page);
        self::assertSame(1, $page->currentPage);
        self::assertSame(1, $page->perPage, 'Missing per_page falls back to the row count');
        self::assertSame(1, $page->total);
        self::assertSame(1, $page->lastPage);
        self::assertSame('page=1&per_page=25', $http->requests[0]->getUri()->getQuery());
    }

    public function testListEnrollmentsFiltersByCountryAndService(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['data' => [self::enrollmentPayload()], 'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1]],
            ])),
        ]);

        $this->createEndpoint($http)->listEnrollments(country: 'no', service: ComplianceService::E_INVOICING);

        self::assertSame('page=1&per_page=25&country=NO&service=e_invoicing', $http->requests[0]->getUri()->getQuery());
    }

    public function testGetEnrollmentForCountryReturnsTheEnrollment(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload(['id' => 4711]),
            ])),
        ]);

        $enrollment = $this->createEndpoint($http)->getEnrollmentForCountry('no', ComplianceService::E_INVOICING);

        self::assertNotNull($enrollment);
        self::assertSame(4711, $enrollment->id);
        self::assertSame('GET', $http->requests[0]->getMethod());
        self::assertSame('/v1/compliance/enrollments/country/NO', $http->requests[0]->getUri()->getPath());
        self::assertSame('service=e_invoicing', $http->requests[0]->getUri()->getQuery());
    }

    public function testGetEnrollmentForCountryReturnsNullWhenNoneInThisEnvironment(): void
    {
        $http = new SequenceHttpClient([
            new Response(404, ['Content-Type' => 'application/json'], json_encode([
                'error' => 'No enrollment for NO in this environment',
                'code' => 'no_enrollment_for_country',
                'country' => 'NO',
            ])),
        ]);

        self::assertNull($this->createEndpoint($http)->getEnrollmentForCountry('NO'));
        self::assertSame('', $http->requests[0]->getUri()->getQuery());
    }

    public function testGetEnrollmentForCountryThrowsWhenTheServiceIsAmbiguous(): void
    {
        $http = new SequenceHttpClient([
            new Response(409, ['Content-Type' => 'application/json'], json_encode([
                'error' => 'FR has more than one service; pass service=e_reporting or service=e_invoicing',
                'code' => 'service_required',
                'services' => ['e_reporting', 'e_invoicing'],
            ])),
        ]);

        try {
            $this->createEndpoint($http)->getEnrollmentForCountry('FR');
            self::fail('expected an HttpException');
        } catch (HttpException $e) {
            self::assertSame(409, $e->getStatusCode());
            self::assertStringContainsString('service_required', (string) $e->getResponseBody());
        }
    }

    public function testGetEnrollmentForCountryValidatesInputLocally(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        try {
            $endpoint->getEnrollmentForCountry('Norway');
            self::fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('ISO 3166-1 alpha-2', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $endpoint->getEnrollmentForCountry('NO', ComplianceService::UNKNOWN);
    }

    public function testSireneLookupSendsEncodedQueryAndParsesResult(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'company_name' => 'ACME SARL',
                    'siren' => '123456789',
                    'siret' => '12345678900012',
                    'naf_code' => '47',
                    'naf_full' => '47.91B',
                    'enterprise_size' => 'pme',
                    'address' => '10 Rue de la Paix',
                    'city' => 'Paris',
                    'postalcode' => '75001',
                ],
            ])),
        ]);

        $result = $this->createEndpoint($http)->sireneLookup('123 456 789');

        self::assertSame('ACME SARL', $result->companyName);
        self::assertSame('123456789', $result->siren);
        self::assertSame('12345678900012', $result->siret);
        self::assertSame('47', $result->nafCode);
        self::assertSame('47.91B', $result->nafFull);
        self::assertSame('pme', $result->enterpriseSize);
        self::assertSame('Paris', $result->city);
        self::assertSame('75001', $result->postalcode);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/sirene-lookup', $request->getUri()->getPath());
        self::assertSame('q=123%20456%20789', $request->getUri()->getQuery());
    }

    public function testSireneLookupRejectsEmptyQuery(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('q must not be empty.');

        $endpoint->sireneLookup('   ');
    }

    /* ---------- transactions ---------- */

    public function testCreateTransactionSendsPaymentMeansByNameAndPaidAmount(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::transactionPayload()], JSON_UNESCAPED_SLASHES)),
        ]);

        $this->createEndpoint($http)->createTransaction(
            enrollmentId: 12,
            transactionType: ComplianceTransactionType::B2C_OUTBOUND,
            invoiceNumber: 'SHOP-1',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [new ComplianceInvoiceLine(description: 'Item', quantity: 1, price: 100, taxes: [new ComplianceLineTax(name: 'VAT', percent: 20, category: 'S')])],
            taxAmount: 20,
            paymentMethod: \Taxora\Sdk\Enums\ComplianceInvoicePaymentMeans::ONLINE_PAYMENT,
            paymentMethodText: 'PayPal',
            paidAmount: 120,
        );

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('online_payment', $body['payment_method']);
        self::assertSame('PayPal', $body['payment_method_text']);
        self::assertSame('120.00', $body['paid_amount']);
    }

    public function testCreateTransactionSendsOwnNokVatAmount(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::transactionPayload()], JSON_UNESCAPED_SLASHES)),
        ]);

        $this->createEndpoint($http)->createTransaction(
            enrollmentId: 12,
            transactionType: ComplianceTransactionType::B2B_DOMESTIC_OUTBOUND,
            invoiceNumber: 'NO-1',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 125,
            invoiceLines: [new ComplianceInvoiceLine(description: 'Item', quantity: 1, price: 100, taxes: [new ComplianceLineTax(name: 'MVA', percent: 25, category: 'S')])],
            taxAmount: 25,
            currency: 'EUR',
            taxAmountInTaxCurrency: 293.125,
        );

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('293.13', $body['tax_amount_in_tax_currency']);
    }

    public function testTransactionOmitsOwnNokVatAmountUnlessGivenAndRejectsNonNumeric(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::transactionPayload()], JSON_UNESCAPED_SLASHES)),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::transactionPayload()], JSON_UNESCAPED_SLASHES)),
        ]);
        $endpoint = $this->createEndpoint($http);

        $endpoint->updateTransaction(id: 5, taxAmountInTaxCurrency: '120.5');
        $endpoint->updateTransaction(id: 5, extraInfo: 'note');

        self::assertSame('120.50', json_decode((string) $http->requests[0]->getBody(), true)['tax_amount_in_tax_currency']);
        self::assertArrayNotHasKey('tax_amount_in_tax_currency', json_decode((string) $http->requests[1]->getBody(), true));

        $this->expectException(\InvalidArgumentException::class);
        $endpoint->updateTransaction(id: 5, taxAmountInTaxCurrency: 'abc');
    }

    public function testPaymentServicesByNameNeedNoText(): void
    {
        $response = static fn (): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => true, 'data' => self::transactionPayload()]));
        $http = new SequenceHttpClient([$response(), $response(), $response(), $response(), $response(), $response(), $response()]);
        $endpoint = $this->createEndpoint($http);
        $create = static fn (ComplianceInvoicePaymentMeans|string|int|null $method, ?string $text = null): ComplianceTransaction => $endpoint->createTransaction(
            enrollmentId: 12,
            transactionType: ComplianceTransactionType::B2B_DOMESTIC_OUTBOUND,
            invoiceNumber: 'SHOP-3',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [new ComplianceInvoiceLine(description: 'Item', quantity: 1, price: 100, taxes: [new ComplianceLineTax(name: 'VAT', percent: 20, category: 'S')])],
            taxAmount: 20,
            paymentMethod: $method,
            paymentMethodText: $text,
        );

        $create('klarna');
        $create(' bankTransfer_IBAN ');
        $create('klarna', 'Klarna Rechnung');
        $endpoint->updateTransaction(id: 5, paymentMethod: 'paypal');
        // As before: our own names in any case, digits as provider ids, enum cases.
        $create('Cash');
        $create('58');
        $create(ComplianceInvoicePaymentMeans::SEPA_DIRECT_DEBIT);

        $sent = array_map(static function ($request): array {
            $body = (array) json_decode((string) $request->getBody(), true);

            return [$body['payment_method'] ?? null, $body['payment_method_text'] ?? null];
        }, $http->requests);
        self::assertSame([
            ['klarna', null], ['bankTransfer_IBAN', null], ['klarna', 'Klarna Rechnung'], ['paypal', null],
            ['cash', null], [58, null], ['sepa_direct_debit', null],
        ], $sent);
    }

    public function testCreateTransactionRefusesBadPaymentInputBeforeHttp(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));
        $base = [
            'enrollmentId' => 12, 'transactionType' => ComplianceTransactionType::B2C_OUTBOUND, 'invoiceNumber' => 'SHOP-2',
            'invoiceDate' => '2026-06-15', 'subtotal' => 100, 'total' => 120, 'taxAmount' => 20,
            'invoiceLines' => [new ComplianceInvoiceLine(description: 'Item', quantity: 1, price: 100, taxes: [new ComplianceLineTax(name: 'VAT', percent: 20, category: 'S')])],
        ];

        foreach ([
            ['paymentMethod' => ' '],
            ['paymentMethod' => 'online_payment'],
            ['paymentMethod' => ' Other '],
            ['paymentMethod' => \Taxora\Sdk\Enums\ComplianceInvoicePaymentMeans::OTHER],
            ['paidAmount' => -1],
        ] as $bad) {
            try {
                $endpoint->createTransaction(...($base + $bad));
                self::fail('expected InvalidArgumentException for ' . json_encode(array_keys($bad)));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testCreateTransactionPostsWireBodyAndReturnsTransaction(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload(),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $tx = $this->createEndpoint($http)->createTransaction(
            enrollmentId: 12,
            transactionType: ComplianceTransactionType::B2C_OUTBOUND,
            invoiceNumber: 'TKT-2026-00001',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [
                new ComplianceInvoiceLine(
                    description: 'Museum ticket',
                    quantity: 2,
                    price: 50,
                    taxes: [new ComplianceLineTax(name: 'TVA', percent: 20, category: 'S')],
                    unit: 9,
                ),
            ],
            currency: 'EUR',
            taxAmount: 20,
            submitNow: false,
        );

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/compliance/transactions', $request->getUri()->getPath());

        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame(12, $payload['compliance_enrollment_id']);
        self::assertSame('b2c_outbound', $payload['transaction_type']);
        self::assertSame('TKT-2026-00001', $payload['invoice_number']);
        self::assertSame('2026-06-15', $payload['invoice_date']);
        self::assertSame('EUR', $payload['currency']);
        self::assertSame(100, $payload['subtotal']);
        self::assertSame(20, $payload['tax_amount']);
        self::assertSame(120, $payload['total']);
        self::assertFalse($payload['submit_now']);
        self::assertArrayNotHasKey('due_date', $payload, 'null fields are not sent');
        self::assertArrayNotHasKey('counterparty_name', $payload);
        self::assertSame([
            [
                'description' => 'Museum ticket',
                'quantity' => 2,
                'price' => 50,
                'unit' => 9,
                'taxes_attributes' => [
                    ['name' => 'TVA', 'percent' => 20, 'category' => 'S'],
                ],
            ],
        ], $payload['invoice_lines_attributes'], 'Lines use the invoice_lines_attributes/taxes_attributes wire naming');

        self::assertInstanceOf(ComplianceTransaction::class, $tx);
        self::assertSame(77, $tx->id);
        self::assertSame(12, $tx->complianceEnrollmentId);
        self::assertSame(ComplianceTransactionType::B2C_OUTBOUND, $tx->transactionType);
        self::assertSame(ComplianceTransactionState::PENDING, $tx->state);
        self::assertFalse($tx->state->isTerminal());
        self::assertSame('100.0000', $tx->subtotal, 'Monetary values stay precision-safe strings');
        self::assertSame('120.0000', $tx->total);
        self::assertNull($tx->taxReport);
    }

    public function testCreateTransactionAcceptsIdempotentReplayWith200(): void
    {
        // A retried create matches the invoice's natural key server-side and
        // returns the existing transaction with 200 instead of 201.
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload(['state' => 'submitted', 'state_label' => 'Submitted']),
            ])),
        ]);

        $tx = $this->createEndpoint($http)->createTransaction(
            enrollmentId: 12,
            transactionType: 'b2c_outbound',
            invoiceNumber: 'TKT-2026-00001',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [self::sampleLine()],
        );

        self::assertSame(77, $tx->id);
        self::assertSame(ComplianceTransactionState::SUBMITTED, $tx->state);
        self::assertTrue($tx->state->isTerminal());
    }

    public function testCreateTransactionRejectsNonPositiveEnrollmentId(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('enrollmentId must be a positive integer.');

        $endpoint->createTransaction(
            enrollmentId: 0,
            transactionType: 'b2c_outbound',
            invoiceNumber: 'INV-1',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [self::sampleLine()],
        );
    }

    public function testCreateTransactionRejectsUnknownTransactionType(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('transactionType must be one of "b2c_outbound", "b2b_domestic_outbound", "b2b_domestic_inbound", "crossborder_outbound", "crossborder_inbound", got "b2x".');

        $endpoint->createTransaction(
            enrollmentId: 12,
            transactionType: 'b2x',
            invoiceNumber: 'INV-1',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [self::sampleLine()],
        );
    }

    public function testCreateTransactionRejectsEmptyInvoiceNumber(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invoiceNumber must not be empty.');

        $endpoint->createTransaction(
            enrollmentId: 12,
            transactionType: 'b2c_outbound',
            invoiceNumber: '   ',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [self::sampleLine()],
        );
    }

    public function testCreateTransactionRejectsOverlongInvoiceNumber(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invoiceNumber must not exceed 50 characters.');

        $endpoint->createTransaction(
            enrollmentId: 12,
            transactionType: 'b2c_outbound',
            invoiceNumber: str_repeat('X', 51),
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [self::sampleLine()],
        );
    }

    public function testCreateTransactionRejectsEmptyInvoiceLines(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invoiceLines requires at least one line.');

        $endpoint->createTransaction(
            enrollmentId: 12,
            transactionType: 'b2c_outbound',
            invoiceNumber: 'INV-1',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [],
        );
    }

    public function testCreateTransactionRejectsMalformedInvoiceDate(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Date string must be in Y-m-d format.');

        $endpoint->createTransaction(
            enrollmentId: 12,
            transactionType: 'b2c_outbound',
            invoiceNumber: 'INV-1',
            invoiceDate: '15/06/2026',
            subtotal: 100,
            total: 120,
            invoiceLines: [self::sampleLine()],
        );
    }

    public function testCreateTransactionRejectsInvalidCurrency(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('currency must be an ISO 4217 code, three letters');

        $endpoint->createTransaction(
            enrollmentId: 12,
            transactionType: 'b2c_outbound',
            invoiceNumber: 'INV-1',
            invoiceDate: '2026-06-15',
            subtotal: 100,
            total: 120,
            invoiceLines: [self::sampleLine()],
            currency: 'EURO',
        );
    }

    public function testCreateTransactionRejectsNonNumericSubtotal(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('subtotal must be numeric.');

        $endpoint->createTransaction(
            enrollmentId: 12,
            transactionType: 'b2c_outbound',
            invoiceNumber: 'INV-1',
            invoiceDate: '2026-06-15',
            subtotal: 'a lot',
            total: 120,
            invoiceLines: [self::sampleLine()],
        );
    }

    public function testInvoiceLineRejectsEmptyDescription(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invoice line description must not be empty.');

        new ComplianceInvoiceLine(
            description: '  ',
            quantity: 1,
            price: 10,
            taxes: [new ComplianceLineTax(name: 'TVA', percent: 20, category: 'S')],
        );
    }

    public function testInvoiceLineRejectsEmptyTaxes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invoice line requires at least one tax.');

        new ComplianceInvoiceLine(description: 'Ticket', quantity: 1, price: 10, taxes: []);
    }

    public function testLineTaxRejectsEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax name must not be empty.');

        new ComplianceLineTax(name: ' ', percent: 20, category: 'S');
    }

    public function testLineTaxSerializesOptionalVatexComment(): void
    {
        $tax = new ComplianceLineTax(name: 'TVA', percent: 0, category: 'E', comment: 'VATEX-EU-132-1F');

        self::assertSame(
            ['name' => 'TVA', 'percent' => 0, 'category' => 'E', 'comment' => 'VATEX-EU-132-1F'],
            $tax->toArray(),
        );
    }

    public function testListTransactionsBuildsFilterQueryFromEnums(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [],
                    'meta' => ['current_page' => 3, 'per_page' => 50, 'total' => 120, 'last_page' => 3],
                ],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listTransactions(
            dateFrom: '2026-01-01',
            dateTo: new DateTimeImmutable('2026-06-30'),
            state: ComplianceTransactionState::SUBMITTED,
            transactionType: ComplianceTransactionType::CROSSBORDER_OUTBOUND,
            page: 3,
            perPage: 50,
        );

        self::assertCount(0, $page);
        self::assertSame(3, $page->currentPage);
        self::assertSame(120, $page->total);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/transactions', $request->getUri()->getPath());
        self::assertSame(
            'date_from=2026-01-01&date_to=2026-06-30&state=submitted&transaction_type=crossborder_outbound&page=3&per_page=50',
            $request->getUri()->getQuery(),
        );
    }

    public function testListTransactionsRejectsMalformedDateFilter(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Date string must be in Y-m-d format.');

        $endpoint->listTransactions(dateFrom: '2026-13-99x');
    }

    public function testListTransactionsParsesRowsWithNestedTaxReportAndUnknownState(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [
                        self::transactionPayload([
                            'state' => 'half_submitted',
                            'state_label' => 'Half submitted',
                            'tax_report' => self::taxReportPayload(),
                        ]),
                    ],
                    'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1],
                ],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listTransactions();

        self::assertCount(1, $page);
        $tx = $page->rows[0];
        self::assertSame(ComplianceTransactionState::UNKNOWN, $tx->state, 'Unknown states degrade gracefully');
        self::assertSame('Half submitted', $tx->stateLabel);
        self::assertNotNull($tx->taxReport);
        self::assertSame(5, $tx->taxReport->id);
        self::assertSame(ComplianceTaxReportState::REGISTERED, $tx->taxReport->state);
        self::assertTrue($tx->taxReport->isTerminal);
        self::assertSame('page=1&per_page=25', $http->requests[0]->getUri()->getQuery(), 'Filterless calls still send the pagination defaults');
    }

    public function testGetTransactionFetchesById(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload(),
            ])),
        ]);

        $tx = $this->createEndpoint($http)->getTransaction(77);

        self::assertSame(77, $tx->id);
        self::assertSame('GET', $http->requests[0]->getMethod());
        self::assertSame('/v1/compliance/transactions/77', $http->requests[0]->getUri()->getPath());
    }

    public function testGetTransactionRejectsNonPositiveId(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('id must be a positive integer.');

        $endpoint->getTransaction(-1);
    }

    public function testUpdateTransactionSendsOnlyProvidedFieldsViaPut(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload(['invoice_number' => 'TKT-2026-00002']),
            ])),
        ]);

        $tx = $this->createEndpoint($http)->updateTransaction(
            id: 77,
            invoiceNumber: 'TKT-2026-00002',
            total: '130.00',
        );

        self::assertSame('TKT-2026-00002', $tx->invoiceNumber);

        $request = $http->requests[0];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/v1/compliance/transactions/77', $request->getUri()->getPath());

        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame(['invoice_number' => 'TKT-2026-00002', 'total' => '130.00'], $payload, 'Only the provided fields are sent');
    }

    public function testUpdateTransactionRequiresAtLeastOneField(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('updateTransaction requires at least one field to update.');

        $endpoint->updateTransaction(77);
    }

    public function testDeleteTransactionSendsDeleteAndAccepts204(): void
    {
        $http = new SequenceHttpClient([
            new Response(204, [], null),
        ]);

        $this->createEndpoint($http)->deleteTransaction(77);

        self::assertCount(1, $http->requests);
        self::assertSame('DELETE', $http->requests[0]->getMethod());
        self::assertSame('/v1/compliance/transactions/77', $http->requests[0]->getUri()->getPath());
    }

    public function testDeleteTransactionThrowsValidationExceptionWhenNotPending(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"error":"Only pending transactions can be deleted"}'),
        ]);

        try {
            $this->createEndpoint($http)->deleteTransaction(77);
            $this->fail('Expected ValidationException to be thrown.');
        } catch (ValidationException $exception) {
            self::assertSame(422, $exception->getCode());
            self::assertSame('Only pending transactions can be deleted', $exception->getMessage());
            self::assertCount(1, $http->requests);
        }
    }

    public function testDeleteTransactionThrowsHttpExceptionOnNotFound(): void
    {
        $http = new SequenceHttpClient([
            new Response(404, ['Content-Type' => 'application/json'], '{"error":"Transaction not found"}'),
        ]);

        try {
            $this->createEndpoint($http)->deleteTransaction(77);
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }
    }

    public function testDeleteTransactionRejectsSuccessFalseEnvelopeOn200(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"message":"Deletion failed"}'),
        ]);

        try {
            $this->createEndpoint($http)->deleteTransaction(77);
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame('Deletion failed', $exception->getMessage());
            self::assertSame(200, $exception->getStatusCode());
        }
    }

    public function testSubmitTransactionPostsToSubmitPath(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload([
                    'state' => 'submitted',
                    'state_label' => 'Submitted',
                    'provider_invoice_id' => 'INV-83428-1',
                    'tax_report' => self::taxReportPayload(['state' => 'new', 'state_label' => 'New', 'is_terminal' => false]),
                ]),
            ])),
        ]);

        $tx = $this->createEndpoint($http)->submitTransaction(77);

        self::assertSame(ComplianceTransactionState::SUBMITTED, $tx->state);
        self::assertSame('INV-83428-1', $tx->providerInvoiceId);
        self::assertNotNull($tx->taxReport);
        self::assertSame(ComplianceTaxReportState::NEW, $tx->taxReport->state);
        self::assertFalse($tx->taxReport->isTerminal);

        self::assertSame('POST', $http->requests[0]->getMethod());
        self::assertSame('/v1/compliance/transactions/77/submit', $http->requests[0]->getUri()->getPath());
    }

    public function testSubmitTransactionSurfacesProviderErrorAs502(): void
    {
        $http = new SequenceHttpClient([
            new Response(502, ['Content-Type' => 'application/json'], '{"error":"Provider error: DGFiP unavailable"}'),
        ]);

        try {
            $this->createEndpoint($http)->submitTransaction(77);
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(502, $exception->getStatusCode());
            self::assertCount(1, $http->requests);
        }
    }

    public function testImportTransactionsSendsMultipartBodyAndParsesResult(): void
    {
        $csv = "invoice_number;invoice_date;transaction_type;subtotal;total;line_description;line_quantity;line_price;tax_name;tax_percent;tax_category\n"
            . "INV-1;2026-06-15;b2c_outbound;100;120;Ticket;2;50;TVA;20;S\n";

        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'created' => 2,
                    'skipped_duplicates' => 1,
                    'errors' => ["Row 4 (INV-9): invalid transaction_type 'b2x'"],
                ],
            ])),
        ]);

        $result = $this->createEndpoint($http)->importTransactions(12, $csv, 'june.csv');

        self::assertSame(2, $result->created);
        self::assertSame(1, $result->skippedDuplicates);
        self::assertSame(["Row 4 (INV-9): invalid transaction_type 'b2x'"], $result->errors);

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/compliance/transactions/import', $request->getUri()->getPath());

        $contentType = $request->getHeaderLine('Content-Type');
        self::assertMatchesRegularExpression('/^multipart\/form-data; boundary=[0-9a-f]{32}$/', $contentType);
        $boundary = substr($contentType, strlen('multipart/form-data; boundary='));

        $body = (string) $request->getBody();
        self::assertStringContainsString('--' . $boundary . "\r\n", $body);
        self::assertStringContainsString(
            'Content-Disposition: form-data; name="compliance_enrollment_id"' . "\r\n\r\n" . '12' . "\r\n",
            $body,
        );
        self::assertStringContainsString('Content-Disposition: form-data; name="file"; filename="june.csv"' . "\r\n", $body);
        self::assertStringContainsString('Content-Type: text/csv' . "\r\n\r\n", $body);
        self::assertStringContainsString($csv, $body, 'The raw CSV payload is embedded verbatim');
        self::assertStringContainsString('--' . $boundary . '--' . "\r\n", $body, 'The body ends with the closing boundary');
    }

    public function testImportTransactionsRejectsEmptyCsvContent(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('csvContent must not be empty.');

        $endpoint->importTransactions(12, "  \n ");
    }

    public function testImportTransactionsRejectsNonPositiveEnrollmentId(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('enrollmentId must be a positive integer.');

        $endpoint->importTransactions(0, 'invoice_number;...');
    }

    public function testImportTransactionsSanitizesFilename(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['created' => 0, 'skipped_duplicates' => 0, 'errors' => []],
            ])),
        ]);

        $this->createEndpoint($http)->importTransactions(12, 'invoice_number;x', "ju\"ne\r\n.csv");

        $body = (string) $http->requests[0]->getBody();
        self::assertStringContainsString('filename="june.csv"', $body, 'Quotes and CR/LF are stripped from the filename');
    }

    public function testImportTransactionsThrowsValidationExceptionOnMissingColumns(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"error":"Missing CSV columns: tax_category"}'),
        ]);

        try {
            $this->createEndpoint($http)->importTransactions(12, "invoice_number;invoice_date\nINV-1;2026-06-15\n");
            $this->fail('Expected ValidationException to be thrown.');
        } catch (ValidationException $exception) {
            self::assertSame('Missing CSV columns: tax_category', $exception->getMessage());
            self::assertSame([], $exception->getErrors());
        }
    }

    public function testImportTransactionsThrowsHttpExceptionOnServerError(): void
    {
        $http = new SequenceHttpClient([
            new Response(500, ['Content-Type' => 'application/json'], '{"error":"Internal server error"}'),
        ]);

        try {
            $this->createEndpoint($http)->importTransactions(12, "a;b\n1;2\n");
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->getStatusCode());
        }
    }

    public function testImportTransactionsRejectsSuccessFalseEnvelope(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"message":"Import failed"}'),
        ]);

        try {
            $this->createEndpoint($http)->importTransactions(12, "a;b\n1;2\n");
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame('Import failed', $exception->getMessage());
        }
    }

    /* ---------- tax reports ---------- */

    public function testListTaxReportsBuildsQueryAndParsesPage(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [self::taxReportPayload()],
                    'meta' => ['current_page' => 1, 'per_page' => 10, 'total' => 1, 'last_page' => 1],
                ],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listTaxReports(page: 1, perPage: 10, state: ComplianceTaxReportState::REGISTERED);

        self::assertCount(1, $page);
        self::assertSame(10, $page->perPage);
        self::assertSame(ComplianceTaxReportState::REGISTERED, $page->rows[0]->state);
        self::assertTrue($page->rows[0]->state->isSuccess());

        $request = $http->requests[0];
        self::assertSame('/v1/compliance/tax-reports', $request->getUri()->getPath());
        self::assertSame('page=1&per_page=10&state=registered', $request->getUri()->getQuery());
    }

    public function testListTaxReportsPassesUnknownStateFilterThrough(): void
    {
        // The backend accepts any state string for tax reports, so the SDK
        // forwards unknown values instead of whitelisting them — states added
        // in future API versions stay filterable without an SDK update.
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['data' => [], 'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 0, 'last_page' => 1]],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listTaxReports(state: 'archived');

        self::assertCount(0, $page);
        self::assertSame('page=1&per_page=25&state=archived', $http->requests[0]->getUri()->getQuery());
    }

    public function testGetTaxReportParsesReportWithEnumAndAmounts(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::taxReportPayload([
                    'state' => 'refused',
                    'state_label' => 'Refused',
                    'refusal_reason' => 'CDV 301: invalid ledger totals',
                    'registered_at' => null,
                    'refused_at' => '2026-06-17T04:00:00+00:00',
                ]),
            ])),
        ]);

        $report = $this->createEndpoint($http)->getTaxReport(5);

        self::assertSame(5, $report->id);
        self::assertSame(77, $report->complianceTransactionId);
        self::assertSame(ComplianceTaxReportState::REFUSED, $report->state);
        self::assertTrue($report->isTerminal);
        self::assertTrue($report->state->isFailure());
        self::assertSame('100.0000', $report->baseAmount, 'Amounts stay precision-safe strings');
        self::assertSame('20.0000', $report->taxAmount);
        self::assertSame('120.0000', $report->totalAmount);
        self::assertSame('CDV 301: invalid ledger totals', $report->refusalReason);
        self::assertSame('2026-06-17T04:00:00+00:00', $report->refusedAt);
        self::assertNull($report->registeredAt);
        self::assertSame('/v1/compliance/tax-reports/5', $http->requests[0]->getUri()->getPath());
    }

    public function testGetTaxReportRejectsNonPositiveId(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('id must be a positive integer.');

        $endpoint->getTaxReport(0);
    }

    /* ---------- vat rates ---------- */

    public function testGetVatRatesParsesCatalogue(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'country' => 'FR',
                    'currency' => 'EUR',
                    'rates' => [
                        ['percent' => 20, 'category' => 'S', 'label_key' => 'fr_standard', 'tax_name' => 'TVA'],
                        ['percent' => 5.5, 'category' => 'AA', 'label_key' => 'fr_reduced_55', 'tax_name' => 'TVA'],
                        ['percent' => 0, 'category' => 'E', 'label_key' => 'exempt', 'tax_name' => 'TVA', 'requires_vatex' => true],
                    ],
                ],
            ])),
        ]);

        $rates = $this->createEndpoint($http)->getVatRates('FR');

        self::assertSame('FR', $rates->country);
        self::assertSame('EUR', $rates->currency);
        self::assertCount(3, $rates->rates);
        self::assertSame(20.0, $rates->rates[0]->percent);
        self::assertSame('S', $rates->rates[0]->category);
        self::assertSame('fr_standard', $rates->rates[0]->labelKey);
        self::assertSame('TVA', $rates->rates[0]->taxName);
        self::assertFalse($rates->rates[0]->requiresVatex, 'requires_vatex defaults to false when absent');
        self::assertSame(5.5, $rates->rates[1]->percent);
        self::assertTrue($rates->rates[2]->requiresVatex);

        $request = $http->requests[0];
        self::assertSame('/v1/compliance/vat-rates', $request->getUri()->getPath());
        self::assertSame('country=FR', $request->getUri()->getQuery());
    }

    public function testGetVatRatesWithoutCountrySendsNoQuery(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['country' => 'FR', 'currency' => 'EUR', 'rates' => []],
            ])),
        ]);

        $rates = $this->createEndpoint($http)->getVatRates();

        self::assertSame([], $rates->rates);
        self::assertSame('', $http->requests[0]->getUri()->getQuery());
    }

    /* ---------- e-invoicing Norway (EHF / Peppol) ---------- */

    public function testCreateNorwayEnrollmentPostsNorwayBodyWithNormalizedOrgNumber(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::norwayEnrollmentPayload(),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $enrollment = $this->createEndpoint($http)->createNorwayEnrollment(
            email: 'faktura@equinor.no',
            orgNumber: 'NO 923 609 016 MVA',
            companyName: 'EQUINOR ASA',
            address: 'Forusbeen 50',
            city: 'Stavanger',
            postalcode: '4035',
            enterpriseRegister: true,
            reception: false,
            autoActivate: true,
        );

        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/compliance/enrollments', $request->getUri()->getPath());

        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame([
            'country' => 'NO',
            'service' => 'e_invoicing',
            'org_number' => '923609016',
            'company_name' => 'EQUINOR ASA',
            'address' => 'Forusbeen 50',
            'city' => 'Stavanger',
            'postalcode' => '4035',
            'email' => 'faktura@equinor.no',
            'enterprise_register' => true,
            'reception' => false,
            'auto_activate' => true,
        ], $payload, 'Only provided fields are sent; vat_registered defers to the server default (true)');

        self::assertSame(ComplianceService::E_INVOICING, $enrollment->service);
        self::assertSame('peppol_bis3', $enrollment->regime);
        self::assertSame('no', $enrollment->country);
        self::assertSame('0192', $enrollment->companyRegisterScheme);
        self::assertSame(ComplianceEnrollmentStatus::REGIME_ACTIVATED, $enrollment->status);
    }

    public function testCreateNorwayEnrollmentRejectsInvalidOrgNumberBeforeHttp(): void
    {
        $http = new SequenceHttpClient([]);

        try {
            $this->createEndpoint($http)->createNorwayEnrollment(
                email: 'faktura@equinor.no',
                orgNumber: '923609017',
                companyName: 'EQUINOR ASA',
                address: 'Forusbeen 50',
                city: 'Stavanger',
                postalcode: '4035',
            );
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('orgNumber must be a valid Norwegian organisation number', $exception->getMessage());
        }

        self::assertCount(0, $http->requests, 'No HTTP request should be made when validation fails.');
    }

    public function testCreateNorwayEnrollmentRequiresCompanyData(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('city must not be empty.');

        $endpoint->createNorwayEnrollment(
            email: 'faktura@equinor.no',
            orgNumber: '923609016',
            companyName: 'EQUINOR ASA',
            address: 'Forusbeen 50',
            city: ' ',
            postalcode: '4035',
        );
    }

    public function testCreateEnrollmentRedirectsNorwayToDedicatedMethod(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Norwegian enrollments use createNorwayEnrollment().');

        $endpoint->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siren: '123456789',
            country: 'no',
        );
    }

    public function testCreateEnrollmentSendsOptionalServiceAndParsesIt(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload(['service' => 'e_invoicing']),
            ])),
        ]);

        $enrollment = $this->createEndpoint($http)->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siren: '123456789',
            service: ComplianceService::E_INVOICING,
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('e_invoicing', $payload['service']);
        self::assertSame(ComplianceService::E_INVOICING, $enrollment->service);
    }

    public function testCreateEnrollmentRejectsUnknownService(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('service must be one of "e_reporting", "e_invoicing", got "e_archiving".');

        $endpoint->createEnrollment(
            email: 'tax@acme.fr',
            nafCode: '47',
            enterpriseSize: 'pme',
            typeOperation: 'mixed',
            reportingStartDate: '2026-09-01',
            siren: '123456789',
            service: 'e_archiving',
        );
    }

    public function testEnrollmentServiceParsingIsTolerant(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [
                        self::enrollmentPayload(['service' => 'e_reporting']),
                        self::enrollmentPayload(['id' => 13, 'service' => 'e_archiving']),
                        self::enrollmentPayload(['id' => 14]),
                    ],
                    'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 3, 'last_page' => 1],
                ],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listEnrollments();

        self::assertSame(ComplianceService::E_REPORTING, $page->rows[0]->service);
        self::assertSame(ComplianceService::UNKNOWN, $page->rows[1]->service, 'Unknown services degrade gracefully');
        self::assertNull($page->rows[2]->service, 'Older servers omit the field');
    }

    public function testServiceNotActiveSurfacesAs403HttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(403, ['Content-Type' => 'application/json'], json_encode([
                'success' => false,
                'message' => 'E-Invoicing is not active for your account.',
                'code' => 'service_not_active',
                'service' => 'e_invoicing',
            ])),
        ]);

        try {
            $this->createEndpoint($http)->createNorwayEnrollment(
                email: 'faktura@equinor.no',
                orgNumber: '923609016',
                companyName: 'EQUINOR ASA',
                address: 'Forusbeen 50',
                city: 'Stavanger',
                postalcode: '4035',
            );
            self::fail('Expected HttpException was not thrown.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
            $body = json_decode((string) $exception->getResponseBody(), true);
            self::assertSame('service_not_active', $body['code']);
        }
    }

    public function testRegistryLookupByOrgNumberSendsNormalizedQueryAndParsesResults(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['results' => [self::registryCompanyPayload()]],
            ])),
        ]);

        $results = $this->createEndpoint($http)->registryLookup('no', 'NO 923 609 016 MVA');

        self::assertCount(1, $results);
        self::assertInstanceOf(RegistryCompany::class, $results[0]);
        self::assertSame('923609016', $results[0]->orgNumber);
        self::assertSame('EQUINOR ASA', $results[0]->companyName);
        self::assertTrue($results[0]->vatRegistered);
        self::assertSame('NO923609016MVA', $results[0]->vatNumber);
        self::assertTrue($results[0]->enterpriseRegister);
        self::assertFalse($results[0]->isInsolvent());

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/registry-lookup', $request->getUri()->getPath());
        self::assertSame('country=NO&q=923609016', $request->getUri()->getQuery());
    }

    public function testRegistryLookupByNameSendsQueryAsIs(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['results' => [
                    self::registryCompanyPayload(),
                    self::registryCompanyPayload(['org_number' => '974760673', 'company_name' => 'EQUINOR ENERGY AS']),
                ]],
            ])),
        ]);

        $results = $this->createEndpoint($http)->registryLookup('NO', 'Equinor');

        self::assertCount(2, $results);
        self::assertSame('974760673', $results[1]->orgNumber);
        self::assertSame('country=NO&q=Equinor', $http->requests[0]->getUri()->getQuery());
    }

    public function testRegistryLookupRejectsInvalidOrgNumberBeforeHttp(): void
    {
        $http = new SequenceHttpClient([]);

        try {
            $this->createEndpoint($http)->registryLookup('NO', '923609017');
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('q must be a valid Norwegian organisation number', $exception->getMessage());
        }

        self::assertCount(0, $http->requests);
    }

    public function testRegistryLookupRejectsUnsupportedCountry(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('country must be one of "NO", got "FR".');

        $endpoint->registryLookup('FR', '123456789');
    }

    public function testRegistryLookupNotFoundThrows404HttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(404, ['Content-Type' => 'application/json'], '{"success":false,"message":"No company found for \"Nonexistent\"."}'),
        ]);

        try {
            $this->createEndpoint($http)->registryLookup('NO', 'Nonexistent');
            self::fail('Expected HttpException was not thrown.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }

        self::assertCount(1, $http->requests, '404 is not retried');
    }

    public function testPeppolLookupReachableBuyer(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'status' => 'reachable',
                    'reachable' => true,
                    'country' => 'NO',
                    'scheme' => '0192',
                    'id' => '923609016',
                    'document_types' => ['xml.ubl.invoice.bis3', 'xml.ubl.credit_note.bis3'],
                    'transport_type_code' => 'peppol',
                    'checked_at' => '2026-09-25T10:00:00+00:00',
                ],
            ])),
        ]);

        $result = $this->createEndpoint($http)->peppolLookup('NO', '923 609 016');

        self::assertInstanceOf(PeppolLookupResult::class, $result);
        self::assertSame(PeppolLookupStatus::REACHABLE, $result->status);
        self::assertTrue($result->status->isSuccess());
        self::assertTrue($result->reachable);
        self::assertSame(['xml.ubl.invoice.bis3', 'xml.ubl.credit_note.bis3'], $result->documentTypes);
        self::assertSame('peppol', $result->transportTypeCode);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/peppol-lookup', $request->getUri()->getPath());
        self::assertSame('country=NO&id=923609016', $request->getUri()->getQuery(), 'scheme defaults server-side to 0192');
    }

    public function testPeppolLookupPendingHasNullReachable(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'status' => 'pending',
                    'reachable' => null,
                    'country' => 'NO',
                    'scheme' => '0192',
                    'id' => '974760673',
                    'document_types' => [],
                    'transport_type_code' => null,
                    'checked_at' => '2026-09-25T10:00:00+00:00',
                ],
            ])),
        ]);

        $result = $this->createEndpoint($http)->peppolLookup('NO', '974760673', scheme: '0192');

        self::assertSame(PeppolLookupStatus::PENDING, $result->status);
        self::assertFalse($result->status->isTerminal(), 'pending → poll again');
        self::assertNull($result->reachable);
        self::assertSame([], $result->documentTypes);
        self::assertNull($result->transportTypeCode);
        self::assertSame('country=NO&id=974760673&scheme=0192', $http->requests[0]->getUri()->getQuery());
    }

    public function testPeppolLookupRejectsInvalidOrgNumberBeforeHttp(): void
    {
        $http = new SequenceHttpClient([]);

        try {
            $this->createEndpoint($http)->peppolLookup('NO', '923609017');
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('id must be a valid Norwegian organisation number', $exception->getMessage());
        }

        self::assertCount(0, $http->requests);
    }

    public function testPeppolLookupRejectsMalformedScheme(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('scheme must be a 4-digit Peppol identifier scheme, e.g. "0192".');

        $endpoint->peppolLookup('NO', 'abc', scheme: '19');
    }

    public function testCreateTransactionSendsNorwayInvoiceFields(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::norwayTransactionPayload(),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $tx = $this->createEndpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: ComplianceTransactionType::B2B_DOMESTIC_OUTBOUND,
            invoiceNumber: 'NO-2026-0001',
            invoiceDate: '2026-09-25',
            subtotal: 1000,
            total: 1250,
            invoiceLines: [self::norwayLine()],
            currency: 'NOK',
            taxAmount: 250,
            counterpartyName: 'EQUINOR ASA',
            counterpartyCountry: 'NO',
            counterpartyVatNumber: 'NO923609016MVA',
            counterpartyRegisterId: '923 609 016',
            counterpartyAddress: 'Forusbeen 50',
            counterpartyCity: 'Stavanger',
            counterpartyPostalcode: '4035',
            counterpartyEmail: 'ap@equinor.no',
            buyerReference: 'PO-4711',
            extraInfo: 'Thank you for your business.',
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('b2b_domestic_outbound', $payload['transaction_type']);
        self::assertSame('923609016', $payload['counterparty_register_id'], 'org number is normalised');
        self::assertSame('Forusbeen 50', $payload['counterparty_address']);
        self::assertSame('Stavanger', $payload['counterparty_city']);
        self::assertSame('4035', $payload['counterparty_postalcode']);
        self::assertSame('ap@equinor.no', $payload['counterparty_email']);
        self::assertSame('PO-4711', $payload['buyer_reference']);
        self::assertSame('Thank you for your business.', $payload['extra_info']);
        self::assertArrayNotHasKey('is_credit_note', $payload);
        self::assertArrayNotHasKey('amended_number', $payload);

        self::assertSame('923609016', $tx->counterpartyRegisterId);
        self::assertSame('Forusbeen 50', $tx->counterpartyAddress);
        self::assertSame('Stavanger', $tx->counterpartyCity);
        self::assertSame('4035', $tx->counterpartyPostalcode);
        self::assertSame('ap@equinor.no', $tx->counterpartyEmail);
        self::assertSame('PO-4711', $tx->buyerReference);
        self::assertSame(ComplianceDocumentType::INVOICE, $tx->documentType);
        self::assertFalse($tx->isCreditNote());
        self::assertSame('accepted', $tx->providerState);
        self::assertCount(1, $tx->invoiceLines);
        self::assertSame('Consulting', $tx->invoiceLines[0]['description']);
    }

    public function testCreateTransactionSendsCreditNoteReference(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::norwayTransactionPayload([
                    'document_type' => 'credit_note',
                    'amended_number' => 'NO-2026-0001',
                    'amended_date' => '2026-09-25',
                    'provider_state' => null,
                ]),
            ])),
        ]);

        $tx = $this->createEndpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'NO-CN-2026-0001',
            invoiceDate: '2026-09-30',
            subtotal: 1000,
            total: 1250,
            invoiceLines: [self::norwayLine()],
            counterpartyName: 'EQUINOR ASA',
            counterpartyRegisterId: '923609016',
            isCreditNote: true,
            amendedNumber: 'NO-2026-0001',
            amendedDate: new DateTimeImmutable('2026-09-25'),
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertTrue($payload['is_credit_note']);
        self::assertSame('NO-2026-0001', $payload['amended_number']);
        self::assertSame('2026-09-25', $payload['amended_date']);

        self::assertSame(ComplianceDocumentType::CREDIT_NOTE, $tx->documentType);
        self::assertTrue($tx->isCreditNote());
        self::assertSame('NO-2026-0001', $tx->amendedNumber);
        self::assertSame('2026-09-25', $tx->amendedDate);
        self::assertNull($tx->providerState);
    }

    public function testCreateTransactionDoesNotCheckNonNorwegianBuyerIdsAsOrgNumbers(): void
    {
        $this->expectNotToPerformAssertions();
        $http = new SequenceHttpClient([new Response(201, [], json_encode(['data' => ['id' => 1]], JSON_THROW_ON_ERROR))]);

        try {
            $this->createEndpoint($http)->createTransaction(
                enrollmentId: 21,
                transactionType: 'b2b_domestic_outbound',
                invoiceNumber: 'FR-1',
                invoiceDate: '2026-09-25',
                currency: 'EUR',
                subtotal: 10,
                taxAmount: 2,
                total: 12,
                counterpartyCountry: 'FR',
                counterpartyRegisterId: '552100554',
            );
        } catch (InvalidArgumentException $e) {
            self::fail('A French SIREN must not be checked as a Norwegian organisation number: ' . $e->getMessage());
        } catch (Throwable) {
            // the rest of the response mapping is irrelevant here
        }
    }

    public function testCreateTransactionRejectsInvalidCounterpartyOrgNumber(): void
    {
        $http = new SequenceHttpClient([]);

        try {
            $this->createEndpoint($http)->createTransaction(
                enrollmentId: 21,
                transactionType: 'b2b_domestic_outbound',
                invoiceNumber: 'NO-2026-0001',
                invoiceDate: '2026-09-25',
                subtotal: 1000,
                total: 1250,
                invoiceLines: [self::norwayLine()],
                counterpartyCountry: 'NO',
                counterpartyRegisterId: '923609017',
            );
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('counterpartyRegisterId must be a valid Norwegian organisation number', $exception->getMessage());
        }

        self::assertCount(0, $http->requests);
    }

    public function testCreateTransactionRejectsOverlongBuyerReference(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('buyerReference must not exceed 100 characters.');

        $endpoint->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'NO-2026-0001',
            invoiceDate: '2026-09-25',
            subtotal: 1000,
            total: 1250,
            invoiceLines: [self::norwayLine()],
            buyerReference: str_repeat('x', 101),
        );
    }

    public function testCreateTransactionRejectsMalformedAmendedDate(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Date string must be in Y-m-d format.');

        $endpoint->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'NO-CN-2026-0001',
            invoiceDate: '2026-09-25',
            subtotal: 1000,
            total: 1250,
            invoiceLines: [self::norwayLine()],
            isCreditNote: true,
            amendedNumber: 'NO-2026-0001',
            amendedDate: '25.09.2026',
        );
    }

    public function testUpdateTransactionSendsOnlyProvidedInvoiceFields(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::norwayTransactionPayload(['buyer_reference' => 'PO-4712']),
            ])),
        ]);

        $tx = $this->createEndpoint($http)->updateTransaction(
            id: 88,
            buyerReference: 'PO-4712',
            isCreditNote: false,
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame(['buyer_reference' => 'PO-4712', 'is_credit_note' => false], $payload);
        self::assertSame('PO-4712', $tx->buyerReference);
    }

    /* ---------- e-invoicing Germany (ZUGFeRD / XRechnung) + Peppol countries ---------- */

    public function testCreateGermanyEnrollmentPostsGermanyBody(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload(['id' => 31, 'country' => 'de', 'regime' => 'en16931_de', 'service' => 'e_invoicing']),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $enrollment = $this->createEndpoint($http)->createGermanyEnrollment(
            email: 'rechnung@beispiel.de',
            vatNumber: 'de 123 456 789',
            companyName: 'Beispiel GmbH',
            address: 'Hauptstraße 1',
            city: 'Berlin',
            postalcode: '10115',
        );

        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/compliance/enrollments', $request->getUri()->getPath());
        self::assertSame([
            'country' => 'DE',
            'service' => 'e_invoicing',
            'vat_number' => 'DE123456789',
            'company_name' => 'Beispiel GmbH',
            'address' => 'Hauptstraße 1',
            'city' => 'Berlin',
            'postalcode' => '10115',
            'email' => 'rechnung@beispiel.de',
        ], json_decode((string) $request->getBody(), true));

        self::assertSame(ComplianceService::E_INVOICING, $enrollment->service);
        self::assertSame('en16931_de', $enrollment->regime);
    }

    public function testCreateGermanyEnrollmentSendsSellerContactAndIban(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload(['id' => 32, 'country' => 'de', 'regime' => 'en16931_de', 'service' => 'e_invoicing']),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $this->createEndpoint($http)->createGermanyEnrollment(
            email: 'rechnung@beispiel.de',
            vatNumber: 'DE123456789',
            companyName: 'Beispiel GmbH',
            address: 'Hauptstraße 1',
            city: 'Berlin',
            postalcode: '10115',
            contactPerson: ' Erika Muster ',
            phone: '+49 30 123456',
            iban: 'de89 3704 0044 0532 0130 00',
            bic: 'cobadeffxxx',
        );

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('Erika Muster', $body['contact_person']);
        self::assertSame('+49 30 123456', $body['phone']);
        self::assertSame('DE89370400440532013000', $body['iban']);
        self::assertSame('COBADEFFXXX', $body['bic']);
    }

    public function testCreateGermanyEnrollmentRejectsAnInvalidIbanBeforeHttp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createEndpoint(new SequenceHttpClient([]))->createGermanyEnrollment(
            email: 'rechnung@beispiel.de',
            vatNumber: 'DE123456789',
            companyName: 'Beispiel GmbH',
            address: 'Hauptstraße 1',
            city: 'Berlin',
            postalcode: '10115',
            iban: 'not-an-iban',
        );
    }

    public function testCreateGermanyEnrollmentRejectsNonGermanVatNumberBeforeHttp(): void
    {
        $http = new SequenceHttpClient([]);

        try {
            $this->createEndpoint($http)->createGermanyEnrollment(
                email: 'rechnung@beispiel.de',
                vatNumber: 'ATU12345678',
                companyName: 'Beispiel GmbH',
                address: 'Hauptstraße 1',
                city: 'Berlin',
                postalcode: '10115',
            );
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('vatNumber must be a German VAT number', $exception->getMessage());
        }

        self::assertCount(0, $http->requests);
    }

    public function testCreatePeppolEnrollmentPostsPeppolIdWithTheCountrysScheme(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::enrollmentPayload([
                    'id' => 41,
                    'country' => 'be',
                    'regime' => 'peppol_bis3',
                    'service' => 'e_invoicing',
                    'company_register_id' => '0123456749',
                    'company_register_scheme' => '0208',
                ]),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $enrollment = $this->createEndpoint($http)->createPeppolEnrollment(
            country: 'be',
            email: 'facturen@voorbeeld.be',
            vatNumber: 'BE 0123.456.749',
            peppolId: '0123.456.749',
            companyName: 'Voorbeeld BV',
            address: 'Grote Markt 1',
            city: 'Brussel',
            postalcode: '1000',
            reception: true,
        );

        self::assertSame([
            'country' => 'BE',
            'service' => 'e_invoicing',
            'vat_number' => 'BE0123456749',
            'peppol_id' => '0208:0123456749',
            'company_name' => 'Voorbeeld BV',
            'address' => 'Grote Markt 1',
            'city' => 'Brussel',
            'postalcode' => '1000',
            'email' => 'facturen@voorbeeld.be',
            'reception' => true,
        ], json_decode((string) $http->requests[0]->getBody(), true));
        self::assertSame('peppol_bis3', $enrollment->regime);
        self::assertSame('0208', $enrollment->companyRegisterScheme);
    }

    public function testCreatePeppolEnrollmentRejectsUnsupportedCountryAndWrongVatPrefix(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        try {
            $endpoint->createPeppolEnrollment('DE', 'a@b.de', 'DE123456789', '0204:991-1', 'X', 'Y', 'Z', '1');
            self::fail('DE is not a Peppol enrollment country.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('createGermanyEnrollment()', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('vatNumber must be a NL VAT number starting with "NL".');
        $endpoint->createPeppolEnrollment('NL', 'a@b.nl', 'BE0123456749', '12345678', 'X', 'Y', 'Z', '1');
    }

    public function testCreateEnrollmentRedirectsGermanyAndPeppolCountries(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));
        $args = ['email' => 'tax@acme.fr', 'nafCode' => '47', 'enterpriseSize' => 'pme', 'typeOperation' => 'mixed', 'reportingStartDate' => '2026-09-01', 'siren' => '123456789'];

        foreach (['de' => 'German enrollments use createGermanyEnrollment().', 'SE' => 'SE enrollments use createPeppolEnrollment().'] as $country => $message) {
            try {
                $endpoint->createEnrollment(...$args, country: $country);
                self::fail('Expected InvalidArgumentException was not thrown.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testCreateTransactionSendsGermanFormatAndDelivery(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::norwayTransactionPayload(['country' => 'de', 'counterparty_country' => 'DE']),
            ])),
        ]);

        $this->createEndpoint($http)->createTransaction(
            enrollmentId: 31,
            transactionType: ComplianceTransactionType::B2B_DOMESTIC_OUTBOUND,
            invoiceNumber: 'DE-2027-0001',
            invoiceDate: '2027-01-15',
            subtotal: 1000,
            total: 1190,
            invoiceLines: [new ComplianceInvoiceLine('Beratung', 10, 100, [ComplianceLineTax::rate(19)])],
            currency: 'EUR',
            taxAmount: 190,
            counterpartyName: 'Kunde GmbH',
            counterpartyCountry: 'de',
            counterpartyAddress: 'Marktplatz 2',
            counterpartyCity: 'München',
            counterpartyPostalcode: '80331',
            eInvoiceFormat: ComplianceEInvoiceFormat::XRECHNUNG,
            delivery: 'download',
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('xrechnung', $payload['e_invoice_format']);
        self::assertSame('download', $payload['delivery']);
        self::assertSame('DE', $payload['counterparty_country']);
        self::assertArrayNotHasKey('counterparty_email', $payload);
    }

    public function testCreateTransactionOmitsUnsetFormatAndDelivery(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::norwayTransactionPayload()])),
        ]);

        $this->createEndpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'NO-2026-0001',
            invoiceDate: '2026-09-25',
            subtotal: 1000,
            total: 1250,
            invoiceLines: [self::norwayLine()],
            counterpartyRegisterId: '923609016',
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertArrayNotHasKey('e_invoice_format', $payload);
        self::assertArrayNotHasKey('delivery', $payload);
    }

    public function testFormatAndDeliveryAreValidatedBeforeHttp(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        foreach ([
            [['eInvoiceFormat' => 'pdf'], 'eInvoiceFormat must be one of "zugferd", "xrechnung", got "pdf".'],
            [['delivery' => 'peppol'], 'delivery must be one of "email", "download", got "peppol".'],
            [['delivery' => ComplianceInvoiceDelivery::EMAIL, 'counterpartyCountry' => 'AT'], 'eInvoiceFormat and delivery apply to German e-invoices only (buyer in DE).'],
        ] as [$args, $message]) {
            try {
                $endpoint->updateTransaction(88, ...$args);
                self::fail('Expected InvalidArgumentException was not thrown.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        self::assertCount(0, $http->requests);
    }

    public function testUpdateTransactionSendsFormatAndDelivery(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::norwayTransactionPayload()])),
        ]);

        $this->createEndpoint($http)->updateTransaction(88, eInvoiceFormat: 'zugferd', delivery: ComplianceInvoiceDelivery::EMAIL);

        self::assertSame(
            ['e_invoice_format' => 'zugferd', 'delivery' => 'email'],
            json_decode((string) $http->requests[0]->getBody(), true),
        );
    }

    public function testCreateTransactionPassesPeppolBuyerIdThroughUnchecked(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::norwayTransactionPayload(['country' => 'be'])])),
        ]);

        $this->createEndpoint($http)->createTransaction(
            enrollmentId: 41,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'BE-2026-0001',
            invoiceDate: '2026-11-12',
            subtotal: 100,
            total: 121,
            invoiceLines: [new ComplianceInvoiceLine('Advies', 1, 100, [ComplianceLineTax::rate(21)])],
            counterpartyName: 'Koper NV',
            counterpartyCountry: 'BE',
            counterpartyRegisterId: '0208:0987654321',
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('0208:0987654321', $payload['counterparty_register_id']);
    }

    public function testListTransactionsFiltersByEnrollmentAndCountry(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [self::norwayTransactionPayload()],
                    'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1],
                ],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listTransactions(complianceEnrollmentId: 21, country: 'no');

        self::assertCount(1, $page);
        self::assertSame('923609016', $page->rows[0]->counterpartyRegisterId);
        self::assertSame(
            'compliance_enrollment_id=21&country=NO&page=1&per_page=25',
            $http->requests[0]->getUri()->getQuery(),
        );
    }

    public function testListTransactionsRejectsMalformedCountryFilter(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('country must be an ISO 3166-1 alpha-2 code (exactly 2 letters).');

        $endpoint->listTransactions(country: 'NOR');
    }

    public function testCreateTransactionSendsAndParsesInternalReference(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload(['internal_reference' => 'ERP-4711']),
            ])),
        ]);

        $tx = $this->createEndpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2c_outbound',
            invoiceNumber: 'TKT-2026-00001',
            invoiceDate: '2026-06-15',
            subtotal: '100.00',
            total: '120.00',
            invoiceLines: [self::sampleLine()],
            internalReference: 'ERP-4711',
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('ERP-4711', $payload['internal_reference']);
        self::assertSame('ERP-4711', $tx->internalReference);
    }

    public function testCreateTransactionOmitsUnsetInternalReference(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload(),
            ])),
        ]);

        $tx = $this->createEndpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2c_outbound',
            invoiceNumber: 'TKT-2026-00001',
            invoiceDate: '2026-06-15',
            subtotal: '100.00',
            total: '120.00',
            invoiceLines: [self::sampleLine()],
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertArrayNotHasKey('internal_reference', $payload);
        self::assertNull($tx->internalReference);
    }

    public function testCreateTransactionRejectsOverlongInternalReference(): void
    {
        $http = new SequenceHttpClient([]);

        try {
            $this->createEndpoint($http)->createTransaction(
                enrollmentId: 21,
                transactionType: 'b2c_outbound',
                invoiceNumber: 'TKT-2026-00001',
                invoiceDate: '2026-06-15',
                subtotal: '100.00',
                total: '120.00',
                invoiceLines: [self::sampleLine()],
                internalReference: str_repeat('x', 101),
            );
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('internalReference must not exceed 100 characters.', $exception->getMessage());
        }

        self::assertCount(0, $http->requests);
    }

    public function testUpdateTransactionSendsInternalReferenceAndEmptyStringClearsIt(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload(['internal_reference' => 'ERP-1']),
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::transactionPayload(['internal_reference' => null]),
            ])),
        ]);
        $endpoint = $this->createEndpoint($http);

        $tx = $endpoint->updateTransaction(id: 88, internalReference: 'ERP-1');
        self::assertSame('ERP-1', $tx->internalReference);
        $cleared = $endpoint->updateTransaction(id: 88, internalReference: '');
        self::assertNull($cleared->internalReference);

        self::assertSame(['internal_reference' => 'ERP-1'], json_decode((string) $http->requests[0]->getBody(), true));
        self::assertSame(['internal_reference' => ''], json_decode((string) $http->requests[1]->getBody(), true));
    }

    public function testUpdateTransactionRejectsOverlongInternalReference(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('internalReference must not exceed 100 characters.');

        $endpoint->updateTransaction(id: 88, internalReference: str_repeat('x', 101));
    }

    public function testListTransactionsFiltersBySearchAndInternalReference(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [self::transactionPayload(['internal_reference' => 'ERP-4711'])],
                    'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1],
                ],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listTransactions(search: 'ACME 2026', internalReference: 'ERP-4711');

        self::assertSame('ERP-4711', $page->rows[0]->internalReference);
        self::assertSame(
            'search=ACME%202026&internal_reference=ERP-4711&page=1&per_page=25',
            $http->requests[0]->getUri()->getQuery(),
        );
    }

    public function testListTransactionsFiltersByProviderState(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [self::transactionPayload([
                        'provider_state' => 'refused',
                        'buyer_rejected' => true,
                        'rejection_reason' => 'Wrong order number',
                    ])],
                    'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1],
                ],
            ])),
        ]);

        $page = $this->createEndpoint($http)->listTransactions(providerState: 'refused');

        self::assertSame('provider_state=refused&page=1&per_page=25', $http->requests[0]->getUri()->getQuery());
        self::assertTrue($page->rows[0]->buyerRejected);
        self::assertSame('Wrong order number', $page->rows[0]->rejectionReason);
    }

    public function testListTransactionsRejectsMalformedProviderState(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        foreach (['Refused', 'not-ok', '', str_repeat('a', 31)] as $value) {
            try {
                $endpoint->listTransactions(providerState: $value);
                self::fail('Expected InvalidArgumentException was not thrown.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('providerState must be', $exception->getMessage());
            }
        }
        self::assertCount(0, $http->requests);
    }

    public function testTransactionBuyerRejectionDefaultsWhenAbsent(): void
    {
        $tx = ComplianceTransaction::fromArray(self::transactionPayload());

        self::assertFalse($tx->buyerRejected);
        self::assertNull($tx->rejectionReason);
    }

    public function testListTransactionsRejectsOverlongSearchAndInternalReference(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        foreach (['search', 'internalReference'] as $param) {
            try {
                $endpoint->listTransactions(...[$param => str_repeat('x', 101)]);
                self::fail('Expected InvalidArgumentException was not thrown.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($param . ' must not exceed 100 characters.', $exception->getMessage());
            }
        }

        self::assertCount(0, $http->requests);
    }

    public function testRequestEReportingAccessSendsServiceAndCountries(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"success":true}'),
        ]);

        $this->createEndpoint($http)->requestEReportingAccess(
            message: 'We invoice Norwegian customers.',
            service: ComplianceService::E_INVOICING,
            countries: ['no', 'FR'],
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame([
            'message' => 'We invoice Norwegian customers.',
            'service' => 'e_invoicing',
            'countries' => ['NO', 'FR'],
        ], $payload);
    }

    public function testRequestEReportingAccessRejectsMalformedCountry(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('countries[1] must be an ISO 3166-1 alpha-2 code (exactly 2 letters).');

        $endpoint->requestEReportingAccess(countries: ['NO', 'Norway']);
    }

    /* ---------- access request ---------- */

    public function testRequestEReportingAccessPostsProvidedFieldsOnly(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"success":true}'),
        ]);

        $this->createEndpoint($http)->requestEReportingAccess(
            company: 'Acme SARL',
            message: 'Please activate e-reporting for us.',
            language: 'fr',
        );

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/compliance/e-reporting-request', $request->getUri()->getPath());

        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame(
            ['company' => 'Acme SARL', 'message' => 'Please activate e-reporting for us.', 'language' => 'fr'],
            $payload,
            'Identity fields default server-side to the authenticated user',
        );
    }

    public function testRequestEReportingAccessFailureEnvelopeThrowsHttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => false,
                'message' => 'Cannot save e-reporting request! Error: mail gateway down',
            ])),
        ]);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Cannot save e-reporting request!');

        $this->createEndpoint($http)->requestEReportingAccess(message: 'Activate please');
    }

    /* ---------- revenue statistics ---------- */

    public function testGetRevenueStatisticsSendsGetWithQueryAndHydratesDto(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data'    => self::statisticsPayload(),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $endpoint = $this->createEndpoint($http);

        $result = $endpoint->getRevenueStatistics(
            dateFrom: new \DateTimeImmutable('2026-01-01'),
            dateTo: '2026-06-30',
            interval: 'month',
            transactionType: 'b2c_outbound',
            state: 'submitted',
        );

        // Request assertions
        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/revenue-statistics', $request->getUri()->getPath());

        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame('2026-01-01', $query['date_from']);
        self::assertSame('2026-06-30', $query['date_to']);
        self::assertSame('month', $query['interval']);
        self::assertSame('b2c_outbound', $query['transaction_type']);
        self::assertSame('submitted', $query['state']);

        // DTO assertions
        self::assertInstanceOf(RevenueStatistics::class, $result);
        self::assertSame('EUR', $result->primaryCurrency);
        self::assertFalse($result->isMultiCurrency);
        self::assertSame('2026-01-01', $result->dateFrom);
        self::assertSame('month', $result->interval);

        self::assertInstanceOf(RevenueTotals::class, $result->totals);
        self::assertSame(3, $result->totals->count);
        self::assertSame('350.0000', $result->totals->subtotal);
        self::assertSame('410.0000', $result->totals->total);

        self::assertCount(2, $result->timeSeries);
        self::assertInstanceOf(RevenueTimeBucket::class, $result->timeSeries[0]);
        self::assertSame('2026-01', $result->timeSeries[0]->bucket);
        self::assertSame('360.0000', $result->timeSeries[0]->total);

        self::assertSame('b2c_outbound', $result->byType[0]['type']);
        self::assertSame('de', $result->byCountry[0]['country']);
        self::assertSame('submitted', $result->byState[0]['state']);
        self::assertSame('EUR', $result->byCurrency[0]['currency']);
    }

    public function testGetRevenueStatisticsOmitsUnsetQueryParameters(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data'    => self::statisticsPayload(),
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $this->createEndpoint($http)->getRevenueStatistics();

        parse_str($http->requests[0]->getUri()->getQuery(), $query);
        self::assertSame([], $query);
    }

    public function testGetRevenueStatisticsThrowsValidationExceptionOn422(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], json_encode([
                'message' => 'The date to field must be a date after or equal to date from.',
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $this->expectException(ValidationException::class);

        $this->createEndpoint($http)->getRevenueStatistics(dateFrom: '2026-06-30', dateTo: '2026-01-01');
    }

    public function testGetRevenueStatisticsRejectsInvalidIntervalBeforeRequest(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->getRevenueStatistics(interval: 'year');
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('interval must be one of "day", "week", "month", got "year".', $exception->getMessage());
        }

        self::assertCount(0, $http->requests, 'No HTTP request should be made when validation fails.');
    }

    public function testGetRevenueStatisticsAcceptsEnumFilters(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::statisticsPayload(),
            ])),
        ]);

        $this->createEndpoint($http)->getRevenueStatistics(
            transactionType: ComplianceTransactionType::B2C_OUTBOUND,
            state: ComplianceTransactionState::SUBMITTED,
        );

        self::assertSame('transaction_type=b2c_outbound&state=submitted', $http->requests[0]->getUri()->getQuery());
    }

    public function testGetRevenueStatisticsAcceptsStringOneSuccessEnvelope(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => '1',
                'data' => self::statisticsPayload(),
            ])),
        ]);

        $result = $this->createEndpoint($http)->getRevenueStatistics();

        self::assertSame(3, $result->totals->count, "A success='1' string envelope is accepted like the other endpoints");
    }

    /* ---------- shared error paths ---------- */

    public function testFailedSuccessEnvelopeThrowsHttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => false,
                'message' => 'E-Reporting access is not active.',
            ])),
        ]);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('E-Reporting access is not active.');

        $this->createEndpoint($http)->listEnrollments();
    }

    public function testForbiddenResponseThrowsHttpExceptionWithStatusCode(): void
    {
        $http = new SequenceHttpClient([
            new Response(403, ['Content-Type' => 'application/json'], '{"success":false,"message":"E-Reporting access is not active."}'),
        ]);

        try {
            $this->createEndpoint($http)->listTransactions();
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
            self::assertStringContainsString('E-Reporting access is not active.', (string) $exception->getResponseBody());
        }
    }

    public function testServerErrorThrowsHttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(500, ['Content-Type' => 'text/plain'], 'server error'),
        ]);

        try {
            $this->createEndpoint($http)->getTransaction(77);
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->getStatusCode());
            self::assertSame('server error', $exception->getMessage());
            self::assertCount(1, $http->requests);
        }
    }

    public function testInvalidJsonBodyThrowsHttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], 'not-json'),
        ]);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Failed to decode JSON response from Taxora API.');

        $this->createEndpoint($http)->getEnrollment(12);
    }

    public function testUnauthorizedResponseTriggersRefreshAndRetry(): void
    {
        $http = new SequenceHttpClient([
            new Response(401, ['Content-Type' => 'application/json'], '{"message":"expired"}'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [self::enrollmentPayload()],
                    'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1],
                ],
            ])),
        ]);

        $tokenStorage = new InMemoryTokenStorage();
        $tokenStorage->set(new Token('stale-token', 'Bearer', new DateTimeImmutable('+10 minutes')));

        $refreshes = 0;
        $endpoint = $this->createEndpoint(
            $http,
            tokenStorage: $tokenStorage,
            refreshCallback: static function () use ($tokenStorage, &$refreshes): void {
                $refreshes++;
                $tokenStorage->set(new Token('refreshed-token', 'Bearer', new DateTimeImmutable('+10 minutes')));
            },
        );

        $page = $endpoint->listEnrollments();

        self::assertCount(1, $page);
        self::assertSame(1, $refreshes);
        self::assertCount(2, $http->requests);
        self::assertSame(['Bearer stale-token'], $http->requests[0]->getHeader('Authorization'));
        self::assertSame(['Bearer refreshed-token'], $http->requests[1]->getHeader('Authorization'));
    }

    /* ---------- e-invoicing delivery: PDF, document, not_required ---------- */

    public function testCreateTransactionEncodesRawPdfBytesAsBase64(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::norwayTransactionPayload([
                    'invoice_pdf' => ['filename' => 'NO-2026-0001.pdf', 'size' => 18, 'attached' => true],
                ]),
            ])),
        ]);

        $pdf = "%PDF-1.4\nfake pdf\n";
        $tx = $this->createEndpoint($http)->createTransaction(
            enrollmentId: 21,
            transactionType: 'b2b_domestic_outbound',
            invoiceNumber: 'NO-2026-0001',
            invoiceDate: '2026-09-25',
            subtotal: 1000,
            total: 1250,
            invoiceLines: [self::norwayLine()],
            counterpartyRegisterId: '923609016',
            invoicePdf: $pdf,
            invoicePdfFilename: 'NO-2026-0001.pdf',
        );

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame(base64_encode($pdf), $payload['invoice_pdf']);
        self::assertSame('NO-2026-0001.pdf', $payload['invoice_pdf_filename']);

        self::assertNotNull($tx->invoicePdf);
        self::assertSame('NO-2026-0001.pdf', $tx->invoicePdf->filename);
        self::assertSame(18, $tx->invoicePdf->size);
        self::assertTrue($tx->invoicePdf->attached);
    }

    public function testCreateTransactionReadsPdfFromPathAndDefaultsFilename(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'taxora');
        self::assertIsString($path);
        $file = $path . '-invoice.pdf';
        rename($path, $file);
        file_put_contents($file, "%PDF-1.7\nfrom disk\n");

        try {
            $http = new SequenceHttpClient([
                new Response(201, ['Content-Type' => 'application/json'], json_encode([
                    'success' => true,
                    'data' => self::transactionPayload(),
                ])),
            ]);

            $this->createEndpoint($http)->createTransaction(
                enrollmentId: 12,
                transactionType: 'b2c_outbound',
                invoiceNumber: 'TKT-2026-00001',
                invoiceDate: '2026-06-15',
                subtotal: 100,
                total: 120,
                invoiceLines: [self::sampleLine()],
                invoicePdf: $file,
            );

            $payload = json_decode((string) $http->requests[0]->getBody(), true);
            self::assertSame(base64_encode("%PDF-1.7\nfrom disk\n"), $payload['invoice_pdf']);
            self::assertSame(basename($file), $payload['invoice_pdf_filename']);
        } finally {
            @unlink($file);
        }
    }

    public function testUpdateTransactionPassesBase64AndDataUriPdfThrough(): void
    {
        $pdf = "%PDF-1.4\nupdated\n";
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::transactionPayload()])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::transactionPayload()])),
        ]);
        $endpoint = $this->createEndpoint($http);

        $endpoint->updateTransaction(77, invoicePdf: base64_encode($pdf));
        $endpoint->updateTransaction(77, invoicePdf: 'data:application/pdf;base64,' . base64_encode($pdf));

        foreach ($http->requests as $request) {
            $payload = json_decode((string) $request->getBody(), true);
            self::assertSame(['invoice_pdf' => base64_encode($pdf)], $payload, 'a PDF alone is a valid update');
        }
    }

    public function testInvoicePdfIsValidatedBeforeHttp(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        foreach ([
            ['not a pdf at all', null],
            [base64_encode('PK zip file'), null],
            ["%PDF-1.4\n" . str_repeat('x', 10 * 1024 * 1024), null],
            ["%PDF-1.4\n", str_repeat('n', 121)],
        ] as [$pdf, $filename]) {
            try {
                $endpoint->updateTransaction(77, invoicePdf: $pdf, invoicePdfFilename: $filename);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                // expected
            }
        }

        try {
            $endpoint->updateTransaction(77, invoicePdfFilename: 'invoice.pdf');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('requires invoicePdf', $e->getMessage());
        }

        self::assertCount(0, $http->requests);
    }

    public function testTransactionExposesDocumentUrlDeliveryCheckAndNotRequired(): void
    {
        $tx = ComplianceTransaction::fromArray(self::norwayTransactionPayload([
            'state' => 'not_required',
            'state_label' => 'No e-invoice required',
            'document_url' => null,
            'delivery_check' => ['status' => 'not_reachable', 'reachable' => false, 'checked_at' => '2026-10-01T10:00:00+00:00'],
            'invoice_pdf' => null,
        ]));

        self::assertSame(ComplianceTransactionState::NOT_REQUIRED, $tx->state);
        self::assertTrue($tx->state->isTerminal());
        self::assertTrue($tx->isNotRequired());
        self::assertFalse($tx->hasDocument());
        self::assertNull($tx->invoicePdf);
        self::assertNotNull($tx->deliveryCheck);
        self::assertSame(PeppolLookupStatus::NOT_REACHABLE, $tx->deliveryCheck->status);
        self::assertFalse($tx->deliveryCheck->reachable);
        self::assertSame('2026-10-01T10:00:00+00:00', $tx->deliveryCheck->checkedAt);

        $sent = ComplianceTransaction::fromArray(self::norwayTransactionPayload([
            'document_url' => 'https://sandbox.taxora.io/v1/compliance/transactions/88/document',
        ]));
        self::assertTrue($sent->hasDocument());
        self::assertSame('https://sandbox.taxora.io/v1/compliance/transactions/88/document', $sent->documentUrl);
        self::assertNull($sent->deliveryCheck);

        $pending = ComplianceTransaction::fromArray(self::transactionPayload([
            'delivery_check' => ['status' => 'pending', 'reachable' => null, 'checked_at' => null],
        ]));
        self::assertNotNull($pending->deliveryCheck);
        self::assertSame(PeppolLookupStatus::PENDING, $pending->deliveryCheck->status);
        self::assertNull($pending->deliveryCheck->reachable);
    }

    public function testListTransactionsAcceptsNotRequiredStateFilter(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['data' => [], 'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 0, 'last_page' => 1]],
            ])),
        ]);

        $this->createEndpoint($http)->listTransactions(state: ComplianceTransactionState::NOT_REQUIRED);

        parse_str($http->requests[0]->getUri()->getQuery(), $query);
        self::assertSame('not_required', $query['state']);
    }

    public function testGetTransactionDocumentReturnsContentTypeAndFilename(): void
    {
        $xml = '<?xml version="1.0"?><Invoice/>';
        $http = new SequenceHttpClient([
            new Response(200, [
                'Content-Type' => 'application/xml',
                'Content-Disposition' => 'attachment; filename="NO-2026-0001.xml"',
            ], $xml),
        ]);

        $document = $this->createEndpoint($http)->getTransactionDocument(88);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/transactions/88/document', $request->getUri()->getPath());
        self::assertSame($xml, $document->content);
        self::assertSame('application/xml', $document->contentType);
        self::assertSame('NO-2026-0001.xml', $document->filename);
        self::assertSame(strlen($xml), $document->size());

        $target = tempnam(sys_get_temp_dir(), 'taxora-doc');
        self::assertIsString($target);
        try {
            self::assertSame(strlen($xml), $document->saveTo($target));
            self::assertSame($xml, file_get_contents($target));
        } finally {
            @unlink($target);
        }
    }

    public function testGetTransactionDocumentFallsBackToGeneratedFilenameAndStripsPaths(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/xml; charset=UTF-8'], '<Invoice/>'),
            new Response(200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="../../etc/passwd"',
            ], '%PDF-'),
        ]);
        $endpoint = $this->createEndpoint($http);

        self::assertSame('e-invoice-88.xml', $endpoint->getTransactionDocument(88)->filename);
        self::assertSame('passwd', $endpoint->getTransactionDocument(88)->filename);
    }

    public function testGetTransactionDocumentNotSentYetThrows409(): void
    {
        $http = new SequenceHttpClient([
            new Response(409, ['Content-Type' => 'application/json'], '{"error":"The e-invoice has not been sent yet, so there is no legal document to download."}'),
        ]);

        try {
            $this->createEndpoint($http)->getTransactionDocument(88);
            self::fail('Expected HttpException');
        } catch (HttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        self::assertCount(1, $http->requests, '409 is not retried');
    }

    public function testGetTransactionPdfReturnsBytesContentTypeAndFilename(): void
    {
        $pdf = "%PDF-1.7\nfake invoice";
        $http = new SequenceHttpClient([
            new Response(200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="RE-2026-0201.pdf"',
            ], $pdf),
            new Response(200, ['Content-Type' => 'application/pdf'], $pdf),
        ]);
        $endpoint = $this->createEndpoint($http);

        $document = $endpoint->getTransactionPdf(88);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/transactions/88/pdf', $request->getUri()->getPath());
        self::assertSame($pdf, $document->content);
        self::assertSame('application/pdf', $document->contentType);
        self::assertSame('RE-2026-0201.pdf', $document->filename);
        self::assertSame(strlen($pdf), $document->size());

        self::assertSame('invoice-88.pdf', $endpoint->getTransactionPdf(88)->filename);
    }

    public function testGetTransactionPdfWithoutPdfThrows409(): void
    {
        $http = new SequenceHttpClient([
            new Response(409, ['Content-Type' => 'application/json'], '{"error":"No PDF is available for this transaction yet."}'),
        ]);

        try {
            $this->createEndpoint($http)->getTransactionPdf(88);
            self::fail('Expected HttpException');
        } catch (HttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        self::assertCount(1, $http->requests, '409 is not retried');
    }

    public function testGetTransactionPdfUnknownTransactionThrows404(): void
    {
        $http = new SequenceHttpClient([
            new Response(404, ['Content-Type' => 'application/json'], '{"error":"Not found."}'),
        ]);

        try {
            $this->createEndpoint($http)->getTransactionPdf(88);
            self::fail('Expected HttpException');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    public function testTransactionPdfUrlIsParsedAndNullWhenAbsent(): void
    {
        $withPdf = ComplianceTransaction::fromArray(self::transactionPayload([
            'pdf_url' => 'https://sandbox.taxora.io/v1/compliance/transactions/77/pdf',
        ]));
        self::assertSame('https://sandbox.taxora.io/v1/compliance/transactions/77/pdf', $withPdf->pdfUrl);
        self::assertTrue($withPdf->hasPdf());

        $withoutPdf = ComplianceTransaction::fromArray(self::transactionPayload(['pdf_url' => null]));
        self::assertNull($withoutPdf->pdfUrl);
        self::assertFalse($withoutPdf->hasPdf());
        self::assertNull(ComplianceTransaction::fromArray(self::transactionPayload())->pdfUrl);
    }

    /* ---------- tax-rate CSV + per-country filters ---------- */

    public function testExportRevenueTaxRatesCsvReturnsRawBytesWithFilters(): void
    {
        $csv = "\xEF\xBB\xBFmonth;currency;tax_category;tax_rate_percent;lines;net;vat;gross\n2026-09;EUR;S;20;3;300.00;60.00;360.00\n";
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], $csv),
        ]);

        $result = $this->createEndpoint($http)->exportRevenueTaxRatesCsv(
            dateFrom: '2026-01-01',
            dateTo: new DateTimeImmutable('2026-09-30'),
            transactionType: ComplianceTransactionType::B2C_OUTBOUND,
            state: 'submitted',
            complianceEnrollmentId: 12,
        );

        self::assertSame($csv, $result, 'bytes (incl. a BOM) are returned untouched');
        $request = $http->requests[0];
        self::assertSame('/v1/compliance/revenue-statistics/tax-rates.csv', $request->getUri()->getPath());
        self::assertStringContainsString('text/csv', $request->getHeaderLine('Accept'));
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame([
            'date_from' => '2026-01-01',
            'date_to' => '2026-09-30',
            'transaction_type' => 'b2c_outbound',
            'state' => 'submitted',
            'compliance_enrollment_id' => '12',
        ], $query);
    }

    public function testExportRevenueTaxRatesCsvThrowsValidationExceptionOn422(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"message":"The given data was invalid.","errors":{"date_to":["invalid"]}}'),
        ]);

        $this->expectException(ValidationException::class);
        $this->createEndpoint($http)->exportRevenueTaxRatesCsv();
    }

    /* ---------- transactions CSV export + EUR equivalent ---------- */

    public function testExportTransactionsCsvReturnsRawBytesWithListFilters(): void
    {
        $csv = "invoice_number;internal_reference;invoice_date;currency;total;eur_rate;eur_total\nINV-1;ERP-1;2026-09-15;NOK;1150.00;11.6250;98.92\n";
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], $csv),
        ]);

        $result = $this->createEndpoint($http)->exportTransactionsCsv(
            dateFrom: '2026-01-01',
            dateTo: new DateTimeImmutable('2026-09-30'),
            state: ComplianceTransactionState::SUBMITTED,
            transactionType: 'crossborder_outbound',
            complianceEnrollmentId: 12,
            country: 'no',
            search: 'ACME',
            internalReference: 'ERP-1',
            providerState: 'refused',
        );

        self::assertSame($csv, $result);
        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/compliance/transactions/export.csv', $request->getUri()->getPath());
        self::assertStringContainsString('text/csv', $request->getHeaderLine('Accept'));
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame([
            'date_from' => '2026-01-01',
            'date_to' => '2026-09-30',
            'state' => 'submitted',
            'transaction_type' => 'crossborder_outbound',
            'compliance_enrollment_id' => '12',
            'country' => 'NO',
            'search' => 'ACME',
            'internal_reference' => 'ERP-1',
            'provider_state' => 'refused',
        ], $query);
    }

    public function testExportTransactionsCsvWithoutFiltersSendsNoQueryOrPagination(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], "invoice_number\n"),
        ]);

        $this->createEndpoint($http)->exportTransactionsCsv();

        self::assertSame('', $http->requests[0]->getUri()->getQuery());
    }

    public function testExportTransactionsCsvValidatesFiltersBeforeHttp(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        foreach ([
            ['providerState' => 'Refused'],
            ['country' => 'NOR'],
            ['search' => str_repeat('x', 101)],
            ['complianceEnrollmentId' => 0],
        ] as $args) {
            try {
                $endpoint->exportTransactionsCsv(...$args);
                self::fail('Expected InvalidArgumentException was not thrown.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }

        self::assertCount(0, $http->requests);
    }

    public function testExportTransactionsCsvThrowsValidationExceptionOn422(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"message":"The given data was invalid.","errors":{"date_to":["invalid"]}}'),
        ]);

        $this->expectException(ValidationException::class);
        $this->createEndpoint($http)->exportTransactionsCsv();
    }

    public function testTransactionParsesEurEquivalent(): void
    {
        $tx = ComplianceTransaction::fromArray(self::transactionPayload([
            'currency' => 'NOK',
            'eur_equivalent' => [
                'subtotal' => '79.14',
                'tax_amount' => '19.78',
                'total' => '98.92',
                'rate' => '11.6250',
                'rate_date' => '2026-09-15',
                'source' => 'ECB',
            ],
        ]));

        self::assertInstanceOf(ComplianceEurEquivalent::class, $tx->eurEquivalent);
        self::assertSame('79.14', $tx->eurEquivalent->subtotal);
        self::assertSame('19.78', $tx->eurEquivalent->taxAmount);
        self::assertSame('98.92', $tx->eurEquivalent->total);
        self::assertSame('11.6250', $tx->eurEquivalent->rate);
        self::assertSame('2026-09-15', $tx->eurEquivalent->rateDate);
        self::assertSame('ECB', $tx->eurEquivalent->source);
        self::assertSame([
            'subtotal' => '79.14',
            'tax_amount' => '19.78',
            'total' => '98.92',
            'rate' => '11.6250',
            'rate_date' => '2026-09-15',
            'source' => 'ECB',
        ], $tx->eurEquivalent->toArray());
    }

    public function testTransactionEurEquivalentIsNullForEurOrWhenAbsent(): void
    {
        self::assertNull(ComplianceTransaction::fromArray(self::transactionPayload())->eurEquivalent);
        self::assertNull(ComplianceTransaction::fromArray(self::transactionPayload(['eur_equivalent' => null]))->eurEquivalent);
    }

    public function testGetRevenueStatisticsFiltersByEnrollment(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::statisticsPayload()])),
        ]);

        $this->createEndpoint($http)->getRevenueStatistics(complianceEnrollmentId: 21);

        self::assertSame('compliance_enrollment_id=21', $http->requests[0]->getUri()->getQuery());
    }

    public function testListTaxReportsFiltersByCountry(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['data' => [], 'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 0, 'last_page' => 1]],
            ])),
        ]);
        $endpoint = $this->createEndpoint($http);

        $endpoint->listTaxReports(country: 'fr');
        parse_str($http->requests[0]->getUri()->getQuery(), $query);
        self::assertSame('FR', $query['country']);

        $this->expectException(InvalidArgumentException::class);
        $endpoint->listTaxReports(country: 'FRA');
    }

    public function testReadOnlyRoleWriteSurfacesAs403HttpException(): void
    {
        $body = '{"message":"Your role is read-only. Ask an admin of your company to make this change.","code":"read_only_role"}';
        $http = new SequenceHttpClient([new Response(403, ['Content-Type' => 'application/json'], $body)]);

        try {
            $this->createEndpoint($http)->submitTransaction(77);
            self::fail('Expected HttpException');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertSame('read_only_role', json_decode((string) $e->getResponseBody(), true)['code']);
        }
    }

    /* ---------- self-service checkout ---------- */

    public function testGetOfferingsParsesFullEnvelope(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'data' => [[
                        'country' => 'NO',
                        'service' => 'e_invoicing',
                        'currency' => 'EUR',
                        'active' => false,
                        'via_stripe' => false,
                        'plan' => null,
                        'status' => null,
                        'enrolled' => false,
                        'plans' => [[
                            'key' => 'standard',
                            'monthly_fee' => 99.0,
                            'setup_fee' => 199.0,
                            'usage_tiers' => [['up_to' => 100, 'unit_price' => 0.5]],
                            'volume_limit' => null,
                            'contact_only' => false,
                            'checkout_available' => true,
                            'requires' => ['country' => 'FR', 'service' => 'e_reporting'],
                            'eligible' => true,
                        ]],
                    ]],
                    'coverage' => [
                        ['country' => 'NO', 'availability' => 'bookable', 'services' => ['e_invoicing'], 'network' => 'peppol', 'format' => 'ehf', 'mandate' => null],
                        ['country' => 'BE', 'availability' => 'on_request', 'services' => ['e_invoicing'], 'network' => 'peppol', 'format' => null, 'mandate' => '2026-01-01'],
                        ['country' => 'GR', 'availability' => 'on_request', 'services' => ['e_invoicing'], 'network' => 'peppol', 'format' => null, 'mandate' => null, 'support' => 'cross_border_only'],
                    ],
                    'access' => ['e_reporting' => true, 'e_invoicing' => false],
                    'access_by_country' => ['FR' => ['e_reporting' => true, 'e_invoicing' => false], 'NO' => ['e_invoicing' => false]],
                ],
            ])),
        ]);

        $offerings = $this->createEndpoint($http)->getOfferings();

        self::assertSame('/v1/compliance/offerings', $http->requests[0]->getUri()->getPath());
        // Regression: the API nests everything under `data` (returnSuccess envelope).
        self::assertCount(1, $offerings->offerings);
        self::assertSame('NO', $offerings->offerings[0]->country);
        self::assertNotSame([], $offerings->coverage);
        self::assertSame(['FR', 'NO'], array_keys($offerings->accessByCountry));
        $no = $offerings->forCountry('no');
        self::assertNotNull($no);
        self::assertSame(ComplianceService::E_INVOICING, $no->service);
        $plan = $no->findPlan('standard');
        self::assertNotNull($plan);
        self::assertSame(99.0, $plan->monthlyFee);
        self::assertSame(199.0, $plan->setupFee);
        self::assertTrue($plan->checkoutAvailable);
        self::assertSame(['country' => 'FR', 'service' => 'e_reporting'], $plan->requires);
        self::assertCount(3, $offerings->coverage);
        self::assertTrue($offerings->coverage[0]->isBookable());
        self::assertFalse($offerings->coverage[1]->isBookable());
        self::assertTrue($offerings->coverage[1]->isFullySupported()); // no `support` sent: 'yes'
        self::assertSame('cross_border_only', $offerings->coverage[2]->support);
        self::assertFalse($offerings->coverage[2]->isFullySupported());
        self::assertTrue($offerings->eReportingAccess);
        self::assertFalse($offerings->eInvoicingAccess);
        self::assertTrue($offerings->hasAccess('fr', 'e_reporting'));
        self::assertFalse($offerings->hasAccess('NO', 'e_invoicing'));
        self::assertNull($offerings->forCountry('DE'));
    }

    public function testCreateCheckoutPostsCountryAndPlan(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['id' => 'cs_test_123', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_123'],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $session = $this->createEndpoint($http)->createCheckout('no', 'standard');

        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/compliance/checkout', $request->getUri()->getPath());
        self::assertSame(['country' => 'NO', 'plan' => 'standard'], json_decode((string) $request->getBody(), true));
        self::assertSame('cs_test_123', $session->id);
        self::assertSame('https://checkout.stripe.com/c/pay/cs_test_123', $session->url);
    }

    public function testCreateCheckoutValidatesInputAndSurfaces422(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"error":"A plan for NO is already active."}'),
        ]);
        $endpoint = $this->createEndpoint($http);

        foreach ([['NOR', 'standard'], ['NO', ' '], ['NO', str_repeat('p', 31)]] as [$country, $plan]) {
            try {
                $endpoint->createCheckout($country, $plan);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        self::assertCount(0, $http->requests);

        $this->expectException(ValidationException::class);
        $endpoint->createCheckout('NO', 'standard');
    }

    public function testConfirmCheckoutReturnsSubscriptionState(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['active' => true, 'country' => 'NO', 'service' => 'e_invoicing', 'plan' => 'standard', 'status' => 'active'],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['active' => false, 'country' => null, 'service' => null, 'plan' => null, 'status' => null],
            ])),
        ]);
        $endpoint = $this->createEndpoint($http);

        $state = $endpoint->confirmCheckout('cs_test_123');
        self::assertSame('/v1/compliance/checkout/confirm', $http->requests[0]->getUri()->getPath());
        self::assertSame(['session_id' => 'cs_test_123'], json_decode((string) $http->requests[0]->getBody(), true));
        self::assertTrue($state->active);
        self::assertSame('NO', $state->country);
        self::assertSame('e_invoicing', $state->service);
        self::assertSame('standard', $state->plan);
        self::assertSame('active', $state->status);

        $unknown = $endpoint->confirmCheckout('cs_foreign');
        self::assertFalse($unknown->active);
        self::assertNull($unknown->country);

        $this->expectException(InvalidArgumentException::class);
        $endpoint->confirmCheckout('');
    }

    public function testCreateBillingPortalSessionReturnsUrlAnd404WithoutPlan(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['url' => 'https://billing.stripe.com/p/session/test_123'],
            ], JSON_UNESCAPED_SLASHES)),
            new Response(404, ['Content-Type' => 'application/json'], '{"error":"No plan was bought via Stripe."}'),
        ]);
        $endpoint = $this->createEndpoint($http);

        self::assertSame('https://billing.stripe.com/p/session/test_123', $endpoint->createBillingPortalSession());
        self::assertSame('POST', $http->requests[0]->getMethod());
        self::assertSame('/v1/compliance/billing-portal', $http->requests[0]->getUri()->getPath());

        try {
            $endpoint->createBillingPortalSession();
            self::fail('Expected HttpException');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    /* ---------- notification emails ---------- */

    public function testGetNotificationSettingsParsesResponse(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'recipients' => ['accounting@example.com', 'cfo@example.com'],
                    'language' => 'en',
                    'not_on_peppol' => true,
                    'digest' => 'weekly',
                    'digest_sent_at' => '2026-10-26T08:00:00+00:00',
                ],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['recipients' => [], 'language' => 'de', 'not_on_peppol' => false, 'digest' => 'off', 'digest_sent_at' => null],
            ])),
        ]);
        $endpoint = $this->createEndpoint($http);

        $settings = $endpoint->getNotificationSettings();
        self::assertSame('GET', $http->requests[0]->getMethod());
        self::assertSame('/v1/compliance/notification-settings', $http->requests[0]->getUri()->getPath());
        self::assertInstanceOf(ComplianceNotificationSettings::class, $settings);
        self::assertSame(['accounting@example.com', 'cfo@example.com'], $settings->recipients);
        self::assertSame('en', $settings->language);
        self::assertTrue($settings->notOnPeppol);
        self::assertSame('weekly', $settings->digest);
        self::assertSame('2026-10-26T08:00:00+00:00', $settings->digestSentAt);
        self::assertSame([
            'recipients' => ['accounting@example.com', 'cfo@example.com'],
            'language' => 'en',
            'not_on_peppol' => true,
            'digest' => 'weekly',
            'digest_sent_at' => '2026-10-26T08:00:00+00:00',
        ], $settings->toArray());

        $empty = $endpoint->getNotificationSettings();
        self::assertSame([], $empty->recipients);
        self::assertFalse($empty->notOnPeppol);
        self::assertSame('off', $empty->digest);
        self::assertNull($empty->digestSentAt);
    }

    public function testUpdateNotificationSettingsSendsOnlyGivenFields(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['recipients' => ['accounting@example.com'], 'language' => 'en', 'not_on_peppol' => true, 'digest' => 'daily', 'digest_sent_at' => null],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['recipients' => ['accounting@example.com'], 'language' => 'en', 'not_on_peppol' => false, 'digest' => 'daily', 'digest_sent_at' => null],
            ])),
        ]);
        $endpoint = $this->createEndpoint($http);

        $settings = $endpoint->updateNotificationSettings(
            recipients: [' accounting@example.com '],
            language: Language::ENGLISH,
            notOnPeppol: true,
            digest: 'daily',
        );
        self::assertSame('PUT', $http->requests[0]->getMethod());
        self::assertSame('/v1/compliance/notification-settings', $http->requests[0]->getUri()->getPath());
        self::assertSame(
            ['recipients' => ['accounting@example.com'], 'language' => 'en', 'not_on_peppol' => true, 'digest' => 'daily'],
            json_decode((string) $http->requests[0]->getBody(), true)
        );
        self::assertTrue($settings->notOnPeppol);
        self::assertSame('daily', $settings->digest);

        $endpoint->updateNotificationSettings(notOnPeppol: false);
        self::assertSame(['not_on_peppol' => false], json_decode((string) $http->requests[1]->getBody(), true));
    }

    public function testUpdateNotificationSettingsCanClearRecipients(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['recipients' => [], 'language' => 'de', 'not_on_peppol' => false, 'digest' => 'off', 'digest_sent_at' => null],
            ])),
        ]);
        $endpoint = $this->createEndpoint($http);

        $endpoint->updateNotificationSettings(recipients: [], digest: 'off');
        self::assertSame(['recipients' => [], 'digest' => 'off'], json_decode((string) $http->requests[0]->getBody(), true));
    }

    public function testUpdateNotificationSettingsValidatesBeforeRequest(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $cases = [
            'no field' => static fn () => $endpoint->updateNotificationSettings(),
            'too many recipients' => static fn () => $endpoint->updateNotificationSettings(
                recipients: ['a@x.io', 'b@x.io', 'c@x.io', 'd@x.io', 'e@x.io', 'f@x.io'],
            ),
            'invalid email' => static fn () => $endpoint->updateNotificationSettings(recipients: ['not-an-email']),
            'empty email' => static fn () => $endpoint->updateNotificationSettings(recipients: ['  ']),
            'unknown language' => static fn () => $endpoint->updateNotificationSettings(language: 'fr'),
            'unknown digest' => static fn () => $endpoint->updateNotificationSettings(digest: 'monthly'),
        ];

        foreach ($cases as $name => $call) {
            try {
                $call();
                self::fail('Expected InvalidArgumentException for ' . $name);
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        self::assertSame([], $http->requests);
    }

    public function testUpdateNotificationSettingsWithoutRecipientIsValidationException(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"success":false,"message":"Add at least one recipient to switch an email on."}'),
        ]);

        $this->expectException(ValidationException::class);
        $this->createEndpoint($http)->updateNotificationSettings(digest: 'weekly');
    }

    public function testUpdateNotificationSettingsByNonAdminSurfacesAs403HttpException(): void
    {
        $body = '{"message":"Only company admins can change this.","code":"admin_only"}';
        $http = new SequenceHttpClient([new Response(403, ['Content-Type' => 'application/json'], $body)]);

        try {
            $this->createEndpoint($http)->updateNotificationSettings(digest: 'daily');
            self::fail('Expected HttpException');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertSame('admin_only', json_decode((string) $e->getResponseBody(), true)['code']);
        }
    }

    /* ---------- fixtures ---------- */

    private static function sampleLine(): ComplianceInvoiceLine
    {
        return new ComplianceInvoiceLine(
            description: 'Ticket',
            quantity: 1,
            price: 100,
            taxes: [new ComplianceLineTax(name: 'TVA', percent: 20, category: 'S')],
        );
    }

    /* ---------- credit notes & delivery decision ---------- */

    public function testCreateCreditNoteCopiesBuyerLinesAndReferencesTheInvoice(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => self::norwayTransactionPayload(['id' => 99, 'invoice_number' => 'GS-1', 'document_type' => 'credit_note', 'amended_number' => 'NO-2026-0001']),
            ])),
        ]);
        $original = ComplianceTransaction::fromArray(self::norwayTransactionPayload());

        $creditNote = $this->createEndpoint($http)->createCreditNote($original, 'GS-1', '2026-10-01', internalReference: 'RMA-5');

        self::assertSame(ComplianceDocumentType::CREDIT_NOTE, $creditNote->documentType);
        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame(21, $body['compliance_enrollment_id']);
        self::assertSame('b2b_domestic_outbound', $body['transaction_type']);
        self::assertSame('GS-1', $body['invoice_number']);
        self::assertSame('2026-10-01', $body['invoice_date']);
        self::assertSame('NOK', $body['currency']);
        self::assertTrue($body['is_credit_note']);
        self::assertSame('NO-2026-0001', $body['amended_number']);
        self::assertSame('2026-09-25', $body['amended_date']);
        self::assertSame('923609016', $body['counterparty_register_id']);
        self::assertSame('EQUINOR ASA', $body['counterparty_name']);
        self::assertSame('PO-4711', $body['buyer_reference']);
        self::assertSame('1250.0000', (string) $body['total']);
        self::assertSame('Consulting', $body['invoice_lines_attributes'][0]['description']);
        self::assertSame('MVA', $body['invoice_lines_attributes'][0]['taxes_attributes'][0]['name']);
        self::assertSame('RMA-5', $body['internal_reference']);
    }

    public function testCreateCreditNoteForPartAcceptsExplicitLinesAndAmounts(): void
    {
        $http = new SequenceHttpClient([
            new Response(201, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => self::norwayTransactionPayload(['id' => 100])])),
        ]);
        $original = ComplianceTransaction::fromArray(self::norwayTransactionPayload());

        $this->createEndpoint($http)->createCreditNote(
            $original,
            'GS-2',
            '2026-10-01',
            invoiceLines: [new ComplianceInvoiceLine('Consulting', 2, 100, [new ComplianceLineTax('MVA', 25, 'S')])],
            subtotal: 200,
            taxAmount: 50,
            total: 250,
        );

        $body = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertEquals(250, $body['total']);
        self::assertEquals(2, $body['invoice_lines_attributes'][0]['quantity']);
    }

    public function testCreateCreditNoteRejectsPartialArgumentsWithoutSendingARequest(): void
    {
        $http = new SequenceHttpClient([]);
        $original = ComplianceTransaction::fromArray(self::norwayTransactionPayload());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invoiceLines, subtotal, taxAmount and total together');
        try {
            $this->createEndpoint($http)->createCreditNote($original, 'GS-3', total: 10);
        } finally {
            self::assertCount(0, $http->requests);
        }
    }

    public function testCreateCreditNoteRefusesNotRequiredInvoicesAndCreditNotes(): void
    {
        $endpoint = $this->createEndpoint(new SequenceHttpClient([]));

        foreach ([
            ['state' => 'not_required'],
            ['document_type' => 'credit_note'],
        ] as $overrides) {
            try {
                $endpoint->createCreditNote(ComplianceTransaction::fromArray(self::norwayTransactionPayload($overrides)), 'GS-4');
                self::fail('Expected InvalidArgumentException for ' . json_encode($overrides));
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testDecideDeliveryMapsTheDirectoryAnswerToAnAction(): void
    {
        foreach ([
            ['reachable', true, ComplianceDeliveryAction::EINVOICE],
            ['not_reachable', false, ComplianceDeliveryAction::REGULAR_INVOICE],
            ['pending', null, ComplianceDeliveryAction::EINVOICE_PENDING],
        ] as [$status, $reachable, $expected]) {
            $http = new SequenceHttpClient([
                new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'success' => true,
                    'data' => ['status' => $status, 'reachable' => $reachable, 'country' => 'NO', 'scheme' => '0192', 'id' => '923609016', 'document_types' => []],
                ])),
            ]);

            $decision = $this->createEndpoint($http)->decideDelivery('NO', '923609016');

            self::assertSame($expected, $decision->action);
            self::assertSame($status, $decision->lookup->status->value);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function enrollmentPayload(array $overrides = []): array
    {
        return array_merge([
            'id' => 12,
            'company_id' => 42,
            'country' => 'fr',
            'regime' => 'dgfip_flux10',
            'provider' => 'b2brouter',
            'status' => 'regime_activated',
            'status_label' => 'Regime activated',
            'status_error' => null,
            'provider_account_id' => '83428',
            'tax_id' => 'FR32123456789',
            'company_register_id' => '12345678900012',
            'company_register_scheme' => '0009',
            'regime_config' => ['naf_code' => '47', 'enterprise_size' => 'pme', 'type_operation' => 'mixed'],
            'reporting_start_date' => '2026-09-01',
            'notification_email' => 'tax@acme.fr',
            'auto_send' => true,
            'created_at' => '2026-07-01T10:00:00+00:00',
            'updated_at' => '2026-07-01T10:00:00+00:00',
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function transactionPayload(array $overrides = []): array
    {
        return array_merge([
            'id' => 77,
            'company_id' => 42,
            'compliance_enrollment_id' => 12,
            'country' => 'fr',
            'regime' => 'dgfip_flux10',
            'transaction_type' => 'b2c_outbound',
            'transaction_type_label' => 'B2C outbound',
            'state' => 'pending',
            'state_label' => 'Pending',
            'invoice_number' => 'TKT-2026-00001',
            'invoice_date' => '2026-06-15',
            'due_date' => null,
            'currency' => 'EUR',
            'subtotal' => '100.0000',
            'tax_amount' => '20.0000',
            'total' => '120.0000',
            'counterparty_name' => null,
            'counterparty_country' => null,
            'counterparty_vat_number' => null,
            'is_paid' => false,
            'paid_at' => null,
            'provider_invoice_id' => null,
            'submission_error' => null,
            'reported_at' => null,
            'tax_report' => null,
            'created_at' => '2026-06-15T10:00:00+00:00',
            'updated_at' => '2026-06-15T10:00:00+00:00',
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function taxReportPayload(array $overrides = []): array
    {
        return array_merge([
            'id' => 5,
            'company_id' => 42,
            'compliance_transaction_id' => 77,
            'ledger_id' => 3,
            'country' => 'fr',
            'regime' => 'dgfip_flux10',
            'state' => 'registered',
            'state_label' => 'Registered',
            'is_terminal' => true,
            'provider_tax_report_id' => 'TR-2026-06-16-1',
            'provider_ledger_id' => 'L-2026-06-16',
            'base_amount' => '100.0000',
            'tax_amount' => '20.0000',
            'total_amount' => '120.0000',
            'refusal_reason' => null,
            'registered_at' => '2026-06-16T04:00:00+00:00',
            'refused_at' => null,
            'created_at' => '2026-06-16T02:00:00+00:00',
            'updated_at' => '2026-06-16T04:00:00+00:00',
        ], $overrides);
    }

    private static function norwayLine(): ComplianceInvoiceLine
    {
        return new ComplianceInvoiceLine(
            description: 'Consulting',
            quantity: 10,
            price: 100,
            taxes: [new ComplianceLineTax(name: 'MVA', percent: 25, category: 'S')],
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function norwayEnrollmentPayload(array $overrides = []): array
    {
        return self::enrollmentPayload(array_merge([
            'id' => 21,
            'country' => 'no',
            'regime' => 'peppol_bis3',
            'service' => 'e_invoicing',
            'tax_id' => 'NO923609016MVA',
            'company_register_id' => '923609016',
            'company_register_scheme' => '0192',
            'regime_config' => ['vat_registered' => true, 'enterprise_register' => true, 'reception' => false],
            'reporting_start_date' => null,
            'notification_email' => 'faktura@equinor.no',
        ], $overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function norwayTransactionPayload(array $overrides = []): array
    {
        return self::transactionPayload(array_merge([
            'id' => 88,
            'compliance_enrollment_id' => 21,
            'country' => 'no',
            'regime' => 'peppol_bis3',
            'transaction_type' => 'b2b_domestic_outbound',
            'transaction_type_label' => 'B2B domestic outbound',
            'state' => 'submitted',
            'state_label' => 'Submitted',
            'invoice_number' => 'NO-2026-0001',
            'invoice_date' => '2026-09-25',
            'currency' => 'NOK',
            'subtotal' => '1000.0000',
            'tax_amount' => '250.0000',
            'total' => '1250.0000',
            'counterparty_name' => 'EQUINOR ASA',
            'counterparty_country' => 'NO',
            'counterparty_vat_number' => 'NO923609016MVA',
            'counterparty_register_id' => '923609016',
            'counterparty_address' => 'Forusbeen 50',
            'counterparty_city' => 'Stavanger',
            'counterparty_postalcode' => '4035',
            'counterparty_email' => 'ap@equinor.no',
            'buyer_reference' => 'PO-4711',
            'document_type' => 'invoice',
            'amended_number' => null,
            'amended_date' => null,
            'provider_invoice_id' => '991122',
            'provider_state' => 'accepted',
            'provider_payload' => [
                'invoice' => [
                    'invoice_lines_attributes' => [
                        [
                            'description' => 'Consulting',
                            'quantity' => 10,
                            'price' => 100,
                            'taxes_attributes' => [['name' => 'MVA', 'percent' => 25, 'category' => 'S']],
                        ],
                    ],
                ],
            ],
        ], $overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function registryCompanyPayload(array $overrides = []): array
    {
        return array_merge([
            'org_number' => '923609016',
            'company_name' => 'EQUINOR ASA',
            'organisation_form' => 'ASA',
            'vat_registered' => true,
            'vat_number' => 'NO923609016MVA',
            'enterprise_register' => true,
            'bankrupt' => false,
            'under_liquidation' => false,
            'address' => 'Forusbeen 50',
            'postalcode' => '4035',
            'city' => 'STAVANGER',
            'country' => 'NO',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private static function statisticsPayload(): array
    {
        return [
            'range'             => ['date_from' => '2026-01-01', 'date_to' => '2026-06-30', 'interval' => 'month'],
            'primary_currency'  => 'EUR',
            'is_multi_currency' => false,
            'totals'            => ['count' => 3, 'subtotal' => '350.0000', 'tax_amount' => '60.0000', 'total' => '410.0000'],
            'time_series'       => [
                ['bucket' => '2026-01', 'count' => 2, 'subtotal' => '300.0000', 'tax_amount' => '60.0000', 'total' => '360.0000'],
                ['bucket' => '2026-02', 'count' => 1, 'subtotal' => '50.0000', 'tax_amount' => '0.0000', 'total' => '50.0000'],
            ],
            'by_type'     => [['type' => 'b2c_outbound', 'type_label' => 'B2C outbound', 'count' => 2, 'total' => '360.0000']],
            'by_country'  => [['country' => 'de', 'count' => 2, 'total' => '360.0000']],
            'by_state'    => [['state' => 'submitted', 'state_label' => 'Submitted', 'count' => 2, 'total' => '360.0000']],
            'by_currency' => [['currency' => 'EUR', 'count' => 3, 'subtotal' => '350.0000', 'tax_amount' => '60.0000', 'total' => '410.0000']],
        ];
    }

    private function createEndpoint(
        SequenceHttpClient $http,
        ?InMemoryTokenStorage $tokenStorage = null,
        ?callable $refreshCallback = null
    ): EReportingEndpoint {
        $tokenStorage ??= new InMemoryTokenStorage();

        return new EReportingEndpoint(
            http: $http,
            req: $this->requestFactory,
            stream: $this->streamFactory,
            apiKey: new ApiKeyMiddleware('test-key'),
            auth: new AuthMiddleware($tokenStorage),
            tokens: $tokenStorage,
            refreshCallback: $refreshCallback ?? static function (): void {
            },
            baseUrl: 'https://sandbox.taxora.io',
            apiVersion: ApiVersion::V1
        );
    }
}
