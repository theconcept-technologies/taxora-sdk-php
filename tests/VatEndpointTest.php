<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Http\Factory\Guzzle\RequestFactory;
use Http\Factory\Guzzle\StreamFactory;
use PHPUnit\Framework\TestCase;
use Taxora\Sdk\Endpoints\VatEndpoint;
use Taxora\Sdk\Enums\ApiVersion;
use Taxora\Sdk\Enums\Language;
use Taxora\Sdk\Enums\RegisterFactsStatus;
use Taxora\Sdk\Exceptions\HttpException;
use Taxora\Sdk\Exceptions\ValidationException;
use Taxora\Sdk\Http\ApiKeyMiddleware;
use Taxora\Sdk\Http\AuthMiddleware;
use Taxora\Sdk\Http\InMemoryTokenStorage;
use Taxora\Sdk\Http\RetryPolicy;
use Taxora\Sdk\Tests\Fixtures\FakeNetworkException;
use Taxora\Sdk\Tests\Fixtures\SequenceHttpClient;
use Taxora\Sdk\ValueObjects\LocalTaxNumberRow;
use Taxora\Sdk\ValueObjects\VatCertificateExport;
use Taxora\Sdk\ValueObjects\VatResource;
use Taxora\Sdk\ValueObjects\VatRegisterFacts;
use Taxora\Sdk\ValueObjects\VatValidationAddressInput;

final class VatEndpointTest extends TestCase
{
    private RequestFactory $requestFactory;
    private StreamFactory $streamFactory;

    protected function setUp(): void
    {
        $this->requestFactory = new RequestFactory();
        $this->streamFactory = new StreamFactory();
    }

    public function testCertificatesBulkExportFormatsDateTimeParameters(): void
    {
        $http = new SequenceHttpClient([
            new Response(202, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'export_id' => 'exp_123',
                    'message' => 'VAT certificates export initiated. You will receive an email with a download link when the export is complete.',
                ],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $endpoint = $this->createEndpoint($http);

        $result = $endpoint->certificatesBulkExport(
            new \DateTimeImmutable('2024-01-01'),
            new \DateTimeImmutable('2024-01-31'),
            ['AT', 'DE'],
            Language::ENGLISH
        );

        self::assertInstanceOf(VatCertificateExport::class, $result);
        self::assertSame('exp_123', $result->exportId);
        self::assertSame(
            'VAT certificates export initiated. You will receive an email with a download link when the export is complete.',
            $result->message
        );

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/vat/certificates/bulk-export', $request->getUri()->getPath());

        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame('2024-01-01', $payload['from_date']);
        self::assertSame('2024-01-31', $payload['to_date']);
        self::assertSame(['AT', 'DE'], $payload['countries']);
        self::assertSame('en', $payload['lang']);
    }

    public function testCertificatesBulkExportAllowsStringDates(): void
    {
        $http = new SequenceHttpClient([
            new Response(202, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['export_id' => 'exp_456'],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $endpoint = $this->createEndpoint($http);

        $result = $endpoint->certificatesBulkExport('2024-02-01', '2024-02-29');

        self::assertInstanceOf(VatCertificateExport::class, $result);
        self::assertSame('exp_456', $result->exportId);
        self::assertNull($result->message);

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('2024-02-01', $payload['from_date']);
        self::assertSame('2024-02-29', $payload['to_date']);
    }

    public function testCertificatesListExportFormatsDateTimeParameters(): void
    {
        $http = new SequenceHttpClient([
            new Response(202, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'export_id' => 'exp_list_123',
                    'message' => 'VAT certificates list export initiated.',
                ],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $endpoint = $this->createEndpoint($http);

        $result = $endpoint->certificatesListExport(
            new \DateTimeImmutable('2024-04-01'),
            new \DateTimeImmutable('2024-04-30'),
            ['AT'],
            Language::GERMAN
        );

        self::assertInstanceOf(VatCertificateExport::class, $result);
        self::assertSame('exp_list_123', $result->exportId);
        self::assertSame('VAT certificates list export initiated.', $result->message);

        $request = $http->requests[0];
        self::assertSame('/v1/vat/certificates/list-export', $request->getUri()->getPath());
        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame('2024-04-01', $payload['from_date']);
        self::assertSame('2024-04-30', $payload['to_date']);
        self::assertSame(['AT'], $payload['countries']);
        self::assertSame('de', $payload['lang']);
    }

    public function testCertificatesBulkExportRejectsInvalidDateString(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Date string must be in Y-m-d format.');

        $endpoint->certificatesBulkExport('2024/01/01', '2024-01-31');
        self::assertCount(0, $http->requests, 'No HTTP request should be made when validation fails.');
    }

    public function testCertificatesBulkExportRequiresExportId(): void
    {
        $http = new SequenceHttpClient([
            new Response(202, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['message' => 'missing id'],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $endpoint = $this->createEndpoint($http);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Export response is missing export_id.');

        $endpoint->certificatesBulkExport('2024-03-01', '2024-03-31');
    }

    public function testDownloadBulkExportSupportsPdfOrZip(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/pdf'], 'PDF_BYTES'),
            new Response(200, ['Content-Type' => 'application/zip'], 'ZIP_BYTES'),
        ]);

        $endpoint = $this->createEndpoint($http);

        $pdf = $endpoint->downloadBulkExport('exp_pdf');
        $zip = $endpoint->downloadBulkExport('exp_zip');

        self::assertSame('PDF_BYTES', $pdf);
        self::assertSame('ZIP_BYTES', $zip);
        self::assertSame('/v1/vat/certificates/download/exp_pdf', $http->requests[0]->getUri()->getPath());
        self::assertSame('/v1/vat/certificates/download/exp_zip', $http->requests[1]->getUri()->getPath());
    }

    public function testValidateIncludesOptionalAddressInputFields(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'vat_uid' => 'ATU12345678',
                    'state' => 'valid',
                    'requested_company_name' => 'Example Company GmbH',
                    'has_api_error' => true,
                    'error_message' => 'Official registry temporarily unavailable.',
                    'next_api_recheck_at' => '2026-04-24T14:00:00Z',
                ],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $endpoint = $this->createEndpoint($http);

        $result = $endpoint->validate(
            'ATU12345678',
            'John Doe',
            'vies',
            [
                'addressLine1' => ' Example Company GmbH ',
                'addressLine2' => 'Second Floor',
                'postalCode' => '1010',
                'city' => 'Vienna',
                'countryCode' => 'at',
            ]
        );

        self::assertTrue($result->has_api_error);
        self::assertSame('Official registry temporarily unavailable.', $result->error_message);
        self::assertSame('2026-04-24T14:00:00Z', $result->next_api_recheck_at);

        self::assertCount(1, $http->requests);
        $payload = json_decode((string) $http->requests[0]->getBody(), true);

        self::assertSame('ATU12345678', $payload['vat_uid']);
        self::assertSame('John Doe', $payload['company_name']);
        self::assertSame('vies', $payload['provider']);
        self::assertSame('Example Company GmbH', $payload['addressLine1']);
        self::assertSame('Second Floor', $payload['addressLine2']);
        self::assertSame('1010', $payload['postalCode']);
        self::assertSame('Vienna', $payload['city']);
        self::assertSame('AT', $payload['countryCode']);
    }

    public function testValidateAcceptsVatValidationAddressInputObject(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'vat_uid' => 'ATU12345678',
                    'state' => 'valid',
                ],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $endpoint = $this->createEndpoint($http);
        $addressInput = new VatValidationAddressInput(
            addressLine1: 'Example Company GmbH',
            addressLine2: 'Second Floor',
            postalCode: '1010',
            city: 'Vienna',
            countryCode: 'at'
        );

        $endpoint->validate('ATU12345678', 'John Doe', 'vies', $addressInput);

        $payload = json_decode((string) $http->requests[0]->getBody(), true);
        self::assertSame('Example Company GmbH', $payload['addressLine1']);
        self::assertSame('Second Floor', $payload['addressLine2']);
        self::assertSame('1010', $payload['postalCode']);
        self::assertSame('Vienna', $payload['city']);
        self::assertSame('AT', $payload['countryCode']);
    }

    public function testValidateRetriesOnGatewayTimeoutAndReturnsVatResource(): void
    {
        $html504 = '<html><body>via _upstream (504 -)</body></html>';
        $http = new SequenceHttpClient([
            new Response(504, ['Content-Type' => 'text/html'], $html504),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'vat_uid' => 'ATU12345678',
                    'state' => 'valid',
                ],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $endpoint = $this->createEndpoint($http);

        $result = $endpoint->validate('ATU12345678', 'Example GmbH');

        self::assertInstanceOf(VatResource::class, $result);
        self::assertSame('ATU12345678', $result->vat_uid);
        self::assertCount(2, $http->requests);
    }

    public function testValidateThrowsCleanMessageAfterExhaustingRetries(): void
    {
        $html504 = '<html><body>via _upstream (504 -)</body></html>';
        $http = new SequenceHttpClient([
            new Response(504, ['Content-Type' => 'text/html'], $html504),
            new Response(504, ['Content-Type' => 'text/html'], $html504),
            new Response(504, ['Content-Type' => 'text/html'], $html504),
        ]);

        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->validate('ATU12345678');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(504, $exception->getStatusCode());
            self::assertSame(
                'Taxora VAT validation failed after 3 attempts (HTTP 504 Gateway Timeout).',
                $exception->getMessage()
            );
            self::assertSame($html504, $exception->getResponseBody());
            self::assertCount(3, $http->requests);

            // The gateway error page must not leak into the chained messages
            // either -- integrators log the whole chain, not just the top one.
            for ($previous = $exception->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
                self::assertStringNotContainsString('<', $previous->getMessage());
                self::assertSame('Taxora API request failed (HTTP 504 Gateway Timeout).', $previous->getMessage());
            }
        }
    }

    public function testHtmlErrorPageNeverBecomesTheExceptionMessage(): void
    {
        $html = <<<'HTML'
            <!DOCTYPE html>
            <html>
            <head><meta name="robots" content="noindex"></head>
            <body><p class="code">Error code: 502</p></body>
            </html>
            HTML;

        $http = new SequenceHttpClient([
            new Response(502, ['Content-Type' => 'text/html'], $html),
        ]);

        $endpoint = $this->createEndpoint($http, RetryPolicy::disabled());

        try {
            $endpoint->validate('ATU12345678');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame('Taxora API request failed (HTTP 502 Bad Gateway).', $exception->getMessage());
            self::assertStringNotContainsString('<', $exception->getMessage());
            // The raw page stays available for debugging.
            self::assertSame($html, $exception->getResponseBody());
        }
    }

    public function testRateLimitIsRetriedOnlyWhenTheApiSaysHowLongToWait(): void
    {
        $slept = [];
        $policy = new RetryPolicy(sleeper: static function (int $ms) use (&$slept): void {
            $slept[] = $ms;
        });

        $http = new SequenceHttpClient([
            new Response(429, ['Content-Type' => 'application/json', 'Retry-After' => '2'], '{"message":"Too Many Requests"}'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['vat_uid' => 'ATU12345678', 'state' => 'valid'],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $result = $this->createEndpoint($http, $policy)->validate('ATU12345678');

        self::assertInstanceOf(VatResource::class, $result);
        self::assertCount(2, $http->requests);
        self::assertSame([2000], $slept, 'waits exactly as long as the API asked');
    }

    public function testRateLimitWithoutRetryAfterFailsImmediately(): void
    {
        $http = new SequenceHttpClient([
            new Response(429, ['Content-Type' => 'application/json'], '{"message":"Too Many Requests"}'),
        ]);

        try {
            $this->createEndpoint($http)->validate('ATU12345678');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(429, $exception->getStatusCode());
            self::assertSame('Too Many Requests', $exception->getMessage());
            self::assertCount(1, $http->requests);
        }
    }

    public function testRetryAfterLongerThanTheCapFailsImmediately(): void
    {
        $http = new SequenceHttpClient([
            new Response(504, ['Content-Type' => 'text/html', 'Retry-After' => '120'], '<html><body>504</body></html>'),
        ]);

        try {
            $this->createEndpoint($http)->validate('ATU12345678');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame('120', $exception->getRetryAfter());
            self::assertCount(1, $http->requests, 'blocking the caller for two minutes is worse than failing');
        }
    }

    public function testTransportFailureIsRetried(): void
    {
        $request = new Request('POST', 'https://sandbox.taxora.io/v1/vat/validate');
        $http = new SequenceHttpClient([
            new FakeNetworkException($request),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['vat_uid' => 'ATU12345678', 'state' => 'valid'],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $result = $this->createEndpoint($http)->validate('ATU12345678');

        self::assertInstanceOf(VatResource::class, $result);
        self::assertCount(2, $http->requests);
    }

    public function testTransportFailureIsRethrownUnchangedWhenRetriesAreUsedUp(): void
    {
        $request = new Request('POST', 'https://sandbox.taxora.io/v1/vat/validate');
        $http = new SequenceHttpClient([
            new FakeNetworkException($request),
            new FakeNetworkException($request),
            new FakeNetworkException($request),
        ]);

        try {
            $this->createEndpoint($http)->validate('ATU12345678');
            $this->fail('Expected FakeNetworkException to be thrown.');
        } catch (FakeNetworkException $exception) {
            // Callers keep seeing their own HTTP client's error type and message.
            self::assertSame('cURL error 28: Operation timed out', $exception->getMessage());
            self::assertCount(3, $http->requests);
        }
    }

    public function testTransportFailureIsNotRetriedWhenDisabled(): void
    {
        $request = new Request('POST', 'https://sandbox.taxora.io/v1/vat/validate');
        $http = new SequenceHttpClient([
            new FakeNetworkException($request),
            new FakeNetworkException($request),
        ]);

        $endpoint = $this->createEndpoint($http, new RetryPolicy(initialDelayMs: 0, retryOnNetworkErrors: false));

        try {
            $endpoint->validate('ATU12345678');
            $this->fail('Expected FakeNetworkException to be thrown.');
        } catch (FakeNetworkException) {
            self::assertCount(1, $http->requests);
        }
    }

    public function testRetriesCanBeTurnedOffCompletely(): void
    {
        // Callers that do their own retrying (queue workers, cron jobs) opt out
        // with RetryPolicy::disabled() and get the failure on the first attempt.
        $http = new SequenceHttpClient([
            new Response(504, ['Content-Type' => 'text/html'], '<html><body>504</body></html>'),
        ]);

        $endpoint = $this->createEndpoint($http, RetryPolicy::disabled());

        try {
            $endpoint->validate('ATU12345678');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(504, $exception->getStatusCode());
            self::assertSame('Taxora API request failed (HTTP 504 Gateway Timeout).', $exception->getMessage());
            self::assertCount(1, $http->requests, 'no second attempt when retrying is disabled');
        }
    }

    public function testRetryAttemptsAreConfigurable(): void
    {
        $http = new SequenceHttpClient([
            new Response(504, ['Content-Type' => 'text/html'], '<html><body>504</body></html>'),
            new Response(504, ['Content-Type' => 'text/html'], '<html><body>504</body></html>'),
        ]);

        $endpoint = $this->createEndpoint($http, RetryPolicy::withoutDelay(maxAttempts: 2));

        try {
            $endpoint->validate('ATU12345678');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(
                'Taxora VAT validation failed after 2 attempts (HTTP 504 Gateway Timeout).',
                $exception->getMessage()
            );
            self::assertCount(2, $http->requests);
        }
    }

    public function testValidateRetriesOn502And503AndWaitsBetweenAttempts(): void
    {
        $slept = [];
        $policy = new RetryPolicy(sleeper: static function (int $ms) use (&$slept): void {
            $slept[] = $ms;
        });

        $http = new SequenceHttpClient([
            new Response(502, ['Content-Type' => 'text/html'], '<html><body>bad gateway</body></html>'),
            new Response(503, ['Content-Type' => 'text/html'], '<html><body>unavailable</body></html>'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['vat_uid' => 'ATU12345678', 'state' => 'valid'],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $result = $this->createEndpoint($http, $policy)->validate('ATU12345678');

        self::assertInstanceOf(VatResource::class, $result);
        self::assertCount(3, $http->requests);
        self::assertSame([500, 1000], $slept, 'exponential backoff between attempts');
    }

    public function testStateLookupIsRetried(): void
    {
        $http = new SequenceHttpClient([
            new Response(504, ['Content-Type' => 'text/html'], '<html><body>504</body></html>'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['vat_uid' => 'ATU12345678', 'state' => 'valid'],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $result = $this->createEndpoint($http)->state('ATU12345678');

        self::assertInstanceOf(VatResource::class, $result);
        self::assertCount(2, $http->requests);
    }

    public function testCertificateExportIsNotRetried(): void
    {
        // Triggers a server-side job and an e-mail: a gateway timeout does not tell
        // us whether it already ran, so this must fail fast instead of duplicating it.
        $http = new SequenceHttpClient([
            new Response(504, ['Content-Type' => 'text/html'], '<html><body>504</body></html>'),
        ]);

        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->certificatesBulkExport('2024-01-01', '2024-01-31');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(504, $exception->getStatusCode());
            self::assertSame('Taxora API request failed (HTTP 504 Gateway Timeout).', $exception->getMessage());
            self::assertCount(1, $http->requests);
        }
    }

    public function testValidateDoesNotRetryOnNonGatewayHttpError(): void
    {
        $http = new SequenceHttpClient([
            new Response(500, ['Content-Type' => 'text/plain'], 'server error'),
        ]);

        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->validate('ATU12345678');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->getStatusCode());
            self::assertSame('server error', $exception->getMessage());
            self::assertCount(1, $http->requests);
        }
    }

    public function testValidateDoesNotRetryOnValidationError(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"message":"invalid vat"}'),
        ]);

        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->validate('ATU12345678');
            $this->fail('Expected ValidationException to be thrown.');
        } catch (ValidationException $exception) {
            self::assertSame(422, $exception->getCode());
            self::assertCount(1, $http->requests);
        }
    }

    public function testValidateRejectsUnsupportedAddressInputField(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported address input field "line1".');

        $endpoint->validate('ATU12345678', 'Example', null, ['line1' => 'x']);
        self::assertCount(0, $http->requests);
    }

    public function testValidateRejectsAddressLine3InputField(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported address input field "addressLine3".');

        $endpoint->validate('ATU12345678', 'Example', null, ['addressLine3' => 'x']);
        self::assertCount(0, $http->requests);
    }

    public function testValidateRejectsAddressLineLongerThan255Characters(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('addressLine1 exceeds maximum length of 255 characters.');

        $endpoint->validate('ATU12345678', 'Example', null, ['addressLine1' => str_repeat('x', 256)]);
        self::assertCount(0, $http->requests);
    }

    public function testValidateRejectsInvalidCountryCodeLength(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('countryCode must be exactly 2 characters.');

        $endpoint->validate('ATU12345678', 'Example', null, ['countryCode' => 'AUT']);
        self::assertCount(0, $http->requests);
    }

    public function testValidateThrowsForInvalidUtf8RequestData(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Failed to encode request body as JSON:');

        $endpoint->validate('ATU12345678', "\xB1\x31");
        self::assertCount(0, $http->requests);
    }

    private const LOCAL_TAX_NUMBERS_CSV = "\xEF\xBB\xBF"
        . "companyName,requestedName,country,vatNumber,vatStatus,taxNumber,taxNumberName,taxNumberSource,source,checkedAt,checkId\n"
        . "\"Eni S.p.A., Roma\",,IT,IT00905811006,valid,\"\t00905811006\",\"Partita IVA\",vat_id,vat_check,2026-10-22T09:15:00+00:00,uuid-1\n"
        . "\"Fritz Schiller OHG\",\"Fritz Schiller\",DE,,no_vat_id,\"\t21815953301\",Steuernummer,company_website,smart_enrichment,2026-10-21T08:00:00+00:00,job-2\n"
        . "\"Unknown GmbH\",,AT,,not_found,,,,smart_enrichment,2026-10-20T07:00:00+00:00,job-3\n";

    public function testLocalTaxNumbersCsvSendsTheFiltersAndReturnsTheRawBody(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], self::LOCAL_TAX_NUMBERS_CSV),
        ]);

        $csv = $this->createEndpoint($http)->localTaxNumbersCsv(
            new \DateTimeImmutable('2026-10-01'),
            '2026-10-23',
            ['pl', 'IT'],
            true
        );

        self::assertSame(self::LOCAL_TAX_NUMBERS_CSV, $csv);
        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/reports/local-tax-numbers', $request->getUri()->getPath());
        self::assertSame(
            'date_from=2026-10-01&date_to=2026-10-23&countries%5B%5D=PL&countries%5B%5D=IT&only_with_tax_number=1',
            $request->getUri()->getQuery()
        );
        self::assertStringContainsString('text/csv', $request->getHeaderLine('Accept'));
    }

    public function testLocalTaxNumbersParsesRowsDropsTheBomAndTrimsTheExcelTab(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], self::LOCAL_TAX_NUMBERS_CSV),
        ]);

        $rows = $this->createEndpoint($http)->localTaxNumbers();

        self::assertCount(3, $rows);
        self::assertContainsOnlyInstancesOf(LocalTaxNumberRow::class, $rows);
        self::assertSame('Eni S.p.A., Roma', $rows[0]->companyName, 'BOM is not part of the first value');
        self::assertNull($rows[0]->requestedName);
        self::assertSame('00905811006', $rows[0]->taxNumber, 'leading TAB and zeros: tab trimmed, zeros kept');
        self::assertSame('Partita IVA', $rows[0]->taxNumberName);
        self::assertSame('vat_id', $rows[0]->taxNumberSource);
        self::assertSame('vat_check', $rows[0]->source);
        self::assertSame('uuid-1', $rows[0]->checkId);
        self::assertSame('21815953301', $rows[1]->taxNumber);
        self::assertSame('company_website', $rows[1]->taxNumberSource);
        self::assertNull($rows[1]->vatNumber);
        self::assertNull($rows[2]->taxNumber);
        self::assertNull($rows[2]->taxNumberSource);
        self::assertSame('not_found', $rows[2]->vatStatus);
        self::assertSame('', $http->requests[0]->getUri()->getQuery(), 'no filters, no query');
    }

    public function testParseLocalTaxNumbersCsvHandlesAnEmptyReport(): void
    {
        self::assertSame([], VatEndpoint::parseLocalTaxNumbersCsv(
            "\xEF\xBB\xBFcompanyName,requestedName,country,vatNumber,vatStatus,taxNumber,taxNumberName,taxNumberSource,source,checkedAt,checkId\n"
        ));
        self::assertSame([], VatEndpoint::parseLocalTaxNumbersCsv(''));
    }

    public function testLocalTaxNumbersSummaryReturnsTheCounts(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['companies' => 120, 'withTaxNumber' => 87])),
        ]);

        $summary = $this->createEndpoint($http)->localTaxNumbersSummary('2026-10-01', null, ['PL']);

        self::assertSame(120, $summary->companies);
        self::assertSame(87, $summary->withTaxNumber);
        self::assertSame(['companies' => 120, 'withTaxNumber' => 87], $summary->toArray());
        self::assertSame('/v1/reports/local-tax-numbers/summary', $http->requests[0]->getUri()->getPath());
        self::assertSame('date_from=2026-10-01&countries%5B%5D=PL', $http->requests[0]->getUri()->getQuery());
    }

    public function testLocalTaxNumbersCsvTurnsAnInvalidFilterIntoAValidationException(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], json_encode([
                'message' => 'The date to field must be a date after or equal to date from.',
                'errors' => ['date_to' => ['The date to field must be a date after or equal to date from.']],
            ])),
        ]);

        $this->expectException(ValidationException::class);
        $this->createEndpoint($http)->localTaxNumbersCsv('2026-10-23', '2026-10-01');
    }

    public function testRegisterFactsReadsTheCacheOnlyByDefault(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'country' => 'FR',
                    'register' => 'bodacc',
                    'available' => true,
                    'siren' => '123456789',
                    'status' => 'not_checked',
                    'checkedAt' => null,
                    'retryAfter' => null,
                    'canRetry' => true,
                    'note' => null,
                    'announcements' => [],
                ],
            ])),
        ]);

        $facts = $this->createEndpoint($http)->registerFacts('5f0c6a3e-1111-4c4c-9d9d-000000000001');

        self::assertInstanceOf(VatRegisterFacts::class, $facts);
        self::assertSame(RegisterFactsStatus::NOT_CHECKED, $facts->status);
        self::assertFalse($facts->found());
        self::assertTrue($facts->available);
        self::assertTrue($facts->canRetry);
        self::assertSame('bodacc', $facts->register);
        self::assertSame('123456789', $facts->siren);
        self::assertNull($facts->note);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/vat/history/5f0c6a3e-1111-4c4c-9d9d-000000000001/register-facts', $request->getUri()->getPath());
        self::assertSame('', $request->getUri()->getQuery());
    }

    public function testRegisterFactsFetchReturnsTheNoteAndTimeline(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'country' => 'FR',
                    'register' => 'bodacc',
                    'available' => true,
                    'siren' => '123456789',
                    'status' => 'found',
                    'checkedAt' => '2026-11-12T10:00:00+00:00',
                    'retryAfter' => '2026-11-19T10:00:00+00:00',
                    'canRetry' => false,
                    'note' => [
                        'event' => 'struck_off_merger',
                        'meaning' => 'vat_ceased_vies_lag',
                        'action' => 'use_successor_vat',
                        'warning' => null,
                        'severity' => 'error',
                        'params' => [
                            'date' => '2026-06-30',
                            'related' => ['ABSORBANTE SA'],
                            'successorVat' => 'FR83987654321',
                        ],
                        'source' => ['register' => 'bodacc', 'id' => 'A202601234567', 'date' => '2026-07-04', 'url' => 'https://www.bodacc.fr/annonce/detail/A202601234567'],
                        'text' => ['en' => 'Struck off after a merger.', 'de' => 'Nach einer Fusion gelöscht.'],
                    ],
                    'announcements' => [
                        ['id' => 'A202601234567', 'date' => '2026-07-04', 'kind' => 'struck_off', 'severity' => 'error', 'url' => 'https://www.bodacc.fr/annonce/detail/A202601234567'],
                        'not-an-announcement',
                    ],
                ],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $facts = $this->createEndpoint($http)->registerFacts('uuid-1', fetch: true);

        self::assertSame('fetch=1', $http->requests[0]->getUri()->getQuery());
        self::assertTrue($facts->found());
        self::assertSame('2026-11-19T10:00:00+00:00', $facts->retryAfter);
        self::assertFalse($facts->canRetry);
        self::assertSame('struck_off_merger', $facts->note?->event);
        self::assertSame('error', $facts->note?->severity);
        self::assertSame('FR83987654321', $facts->note?->params['successorVat']);
        self::assertSame('Nach einer Fusion gelöscht.', $facts->note?->text(Language::GERMAN));
        self::assertCount(1, $facts->announcements);
        self::assertSame('struck_off', $facts->announcements[0]->kind);
        self::assertSame('error', $facts->announcements[0]->severity);
        self::assertSame('found', $facts->toArray()['status']);
        self::assertSame('struck_off_merger', $facts->toArray()['note']['event']);
    }

    public function testRegisterFactsRefreshAlsoFetches(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['country' => 'ES', 'register' => 'borme', 'available' => true, 'status' => 'error', 'canRetry' => true],
            ])),
        ]);

        $facts = $this->createEndpoint($http)->registerFacts('uuid-2', refresh: true);

        self::assertSame('fetch=1&refresh=1', $http->requests[0]->getUri()->getQuery());
        self::assertSame(RegisterFactsStatus::ERROR, $facts->status);
        self::assertTrue($facts->canRetry);
    }

    public function testRegisterFactsMapsAnUnavailableCountryAndUnknownStatus(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['country' => 'DE', 'register' => null, 'available' => false, 'status' => 'unavailable', 'note' => null, 'announcements' => []],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => ['status' => 'something_new'],
            ])),
        ]);
        $endpoint = $this->createEndpoint($http);

        $unavailable = $endpoint->registerFacts('uuid-3');
        self::assertSame(RegisterFactsStatus::UNAVAILABLE, $unavailable->status);
        self::assertFalse($unavailable->available);
        self::assertNull($unavailable->register);

        self::assertSame(RegisterFactsStatus::UNKNOWN, $endpoint->registerFacts('uuid-3')->status);
    }

    public function testRegisterFactsThrowsHttpExceptionWhenTheCheckIsUnknown(): void
    {
        $http = new SequenceHttpClient([
            new Response(404, ['Content-Type' => 'application/json'], json_encode(['success' => false, 'message' => 'VAT history entry not found.'])),
        ]);

        try {
            $this->createEndpoint($http)->registerFacts('missing');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
            self::assertCount(1, $http->requests, 'a 404 is not retried');
        }
    }

    public function testRegisterFactsRejectsAnEmptyUuid(): void
    {
        $http = new SequenceHttpClient([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->createEndpoint($http)->registerFacts('  ');
    }

    private function createEndpoint(SequenceHttpClient $http, ?RetryPolicy $retryPolicy = null): VatEndpoint
    {
        $tokenStorage = new InMemoryTokenStorage();

        return new VatEndpoint(
            http: $http,
            req: $this->requestFactory,
            stream: $this->streamFactory,
            apiKey: new ApiKeyMiddleware('test-key'),
            auth: new AuthMiddleware($tokenStorage),
            tokens: $tokenStorage,
            refreshCallback: static function (): void {
            },
            baseUrl: 'https://sandbox.taxora.io',
            apiVersion: ApiVersion::V1,
            // No waiting between attempts: the backoff itself is covered in RetryPolicyTest.
            retryPolicy: $retryPolicy ?? RetryPolicy::withoutDelay()
        );
    }
}
