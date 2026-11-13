<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Http\Factory\Guzzle\RequestFactory;
use Http\Factory\Guzzle\StreamFactory;
use PHPUnit\Framework\TestCase;
use Taxora\Sdk\Endpoints\SmartEnrichmentEndpoint;
use Taxora\Sdk\Enums\ApiVersion;
use Taxora\Sdk\Enums\Language;
use Taxora\Sdk\Enums\SmartEnrichmentMode;
use Taxora\Sdk\Enums\SmartEnrichmentRejectionReason;
use Taxora\Sdk\Enums\SmartEnrichmentStatus;
use Taxora\Sdk\Exceptions\HttpException;
use Taxora\Sdk\Exceptions\TimeoutException;
use Taxora\Sdk\Exceptions\ValidationException;
use Taxora\Sdk\Http\ApiKeyMiddleware;
use Taxora\Sdk\Http\AuthMiddleware;
use Taxora\Sdk\Http\InMemoryTokenStorage;
use Taxora\Sdk\Http\Token;
use Taxora\Sdk\Tests\Fixtures\SequenceHttpClient;
use Taxora\Sdk\ValueObjects\SmartEnrichmentJob;
use Taxora\Sdk\ValueObjects\SmartEnrichmentStatistics;

final class SmartEnrichmentEndpointTest extends TestCase
{
    private RequestFactory $requestFactory;
    private StreamFactory $streamFactory;

    protected function setUp(): void
    {
        $this->requestFactory = new RequestFactory();
        $this->streamFactory = new StreamFactory();
    }

    public function testLookupReturnsSynchronousFoundResult(): void
    {
        // Matches the backend's flat single response (camelCase, no data wrapper).
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => '11111111-1111-1111-1111-111111111111',
                'status' => 'found',
                'vatNumber' => 'ATU12345678',
                'vatType' => 'vat_id',
                'confidence' => 96.0,
                'matchedCompanyName' => 'Example Company GmbH',
                'matchedAddress' => 'Hauptstraße 10, 1010 Wien, AT',
                'country' => 'AT',
                'source' => 'corpus',
            ])),
        ]);

        $job = $this->createEndpoint($http)->lookup('Example Company GmbH', 'AT', street: 'Main Street 10', city: 'Vienna');

        self::assertInstanceOf(SmartEnrichmentJob::class, $job);
        self::assertSame(SmartEnrichmentStatus::FOUND, $job->status);
        self::assertFalse($job->isProcessing());
        self::assertNotNull($job->result());
        self::assertSame('ATU12345678', $job->result()->vatNumber);
        self::assertSame(96.0, $job->result()->confidence);
        self::assertSame('Hauptstraße 10, 1010 Wien, AT', $job->result()->matchedAddress);
        self::assertSame('Hauptstraße 10, 1010 Wien, AT', $job->result()->toArray()['matchedAddress']);

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/smart-enrichment', $request->getUri()->getPath());

        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame('Example Company GmbH', $payload['companyName']);
        self::assertSame('AT', $payload['country']);
        self::assertSame('Main Street 10', $payload['street']);
        self::assertArrayNotHasKey('postalCode', $payload, 'null fields are not sent');
    }

    public function testLookupReturnsProcessingJobWhenAsync(): void
    {
        $http = new SequenceHttpClient([
            new Response(202, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => '22222222-2222-2222-2222-222222222222',
                'status' => 'processing',
            ])),
        ]);

        $job = $this->createEndpoint($http)->lookup('Unknown Co', 'DE');

        self::assertSame(SmartEnrichmentStatus::PROCESSING, $job->status);
        self::assertTrue($job->isProcessing());
        self::assertNull($job->result());
        self::assertSame('22222222-2222-2222-2222-222222222222', $job->jobId);
    }

    public function testLookupUnwrapsDataEnvelopeResponse(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => true,
                'data' => [
                    'jobId' => '44444444-4444-4444-4444-444444444444',
                    'status' => 'found',
                    'vatNumber' => 'DE123456789',
                    'confidence' => 92.0,
                ],
            ])),
        ]);

        $job = $this->createEndpoint($http)->lookup('Example GmbH', 'DE');

        self::assertSame('44444444-4444-4444-4444-444444444444', $job->jobId);
        self::assertSame(SmartEnrichmentStatus::FOUND, $job->status);
        self::assertSame('DE123456789', $job->result()?->vatNumber);
    }

    public function testLookupRejectsEmptyCompanyName(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('companyName must not be empty.');

        $endpoint->lookup('   ', 'AT');
        self::assertCount(0, $http->requests, 'No HTTP request should be made when validation fails.');
    }

    public function testLookupRejectsInvalidCountryCode(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('country must be an ISO 3166-1 alpha-2 code (exactly 2 characters).');

        $endpoint->lookup('Example GmbH', 'AUT');
        self::assertCount(0, $http->requests);
    }

    public function testBulkLookupPostsItemsAndReturnsProcessingJob(): void
    {
        $http = new SequenceHttpClient([
            new Response(202, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => '33333333-3333-3333-3333-333333333333',
                'status' => 'processing',
                'itemCount' => 2,
            ])),
        ]);

        $job = $this->createEndpoint($http)->bulkLookup([
            ['companyName' => 'A GmbH', 'country' => 'DE'],
            ['companyName' => 'B SARL', 'country' => 'FR'],
        ]);

        self::assertSame(2, $job->itemCount);
        self::assertTrue($job->isProcessing());

        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/smart-enrichment/bulk', $request->getUri()->getPath());
        $payload = json_decode((string) $request->getBody(), true);
        self::assertCount(2, $payload['items']);
        self::assertSame('A GmbH', $payload['items'][0]['companyName']);
    }

    public function testBulkLookupRejectsEmptyItems(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bulkLookup requires at least one item.');

        $endpoint->bulkLookup([]);
        self::assertCount(0, $http->requests);
    }

    public function testBulkLookupRejectsInvalidItemWithIndexInMessage(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('items[1]: country must be an ISO 3166-1 alpha-2 code (exactly 2 characters).');

        $endpoint->bulkLookup([
            ['companyName' => 'A GmbH', 'country' => 'DE'],
            ['companyName' => 'B SARL', 'country' => 'FRA'],
        ]);
        self::assertCount(0, $http->requests);
    }

    public function testBulkLookupRejectsItemWithoutCompanyName(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('items[0]: companyName must not be empty.');

        $endpoint->bulkLookup([
            ['country' => 'DE'],
        ]);
        self::assertCount(0, $http->requests);
    }

    public function testGetParsesBulkJobWithPerItemResults(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => '33333333-3333-3333-3333-333333333333',
                'status' => 'completed',
                'itemCount' => 2,
                'completedCount' => 2,
                'foundCount' => 1,
                'results' => [
                    ['status' => 'found', 'vatNumber' => 'DE123456789', 'confidence' => 91.0, 'country' => 'DE', 'source' => 'ai_web'],
                    ['status' => 'no_vat_exists', 'vatNumber' => null, 'confidence' => 0, 'country' => 'FR', 'source' => 'registry:fr'],
                ],
            ])),
        ]);

        $job = $this->createEndpoint($http)->get('33333333-3333-3333-3333-333333333333');

        self::assertSame(SmartEnrichmentStatus::COMPLETED, $job->status);
        self::assertSame(2, $job->itemCount);
        self::assertSame(1, $job->foundCount);
        self::assertCount(2, $job->results);
        self::assertSame(SmartEnrichmentStatus::FOUND, $job->results[0]->status);
        self::assertSame('DE123456789', $job->results[0]->vatNumber);
        self::assertSame(SmartEnrichmentStatus::NO_VAT_EXISTS, $job->results[1]->status);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/smart-enrichment/33333333-3333-3333-3333-333333333333', $request->getUri()->getPath());
    }

    public function testGetRejectsEmptyJobId(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('jobId must not be empty.');

        $endpoint->get('  ');
        self::assertCount(0, $http->requests);
    }

    public function testGetUrlEncodesJobId(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job id/1',
                'status' => 'completed',
            ])),
        ]);

        $this->createEndpoint($http)->get('job id/1');

        self::assertSame('/v1/smart-enrichment/job%20id%2F1', $http->requests[0]->getUri()->getPath());
    }

    public function testGetMapsUnknownStatusToUnknown(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => '55555555-5555-5555-5555-555555555555',
                'status' => 'something_new',
            ])),
        ]);

        $job = $this->createEndpoint($http)->get('55555555-5555-5555-5555-555555555555');

        self::assertSame(SmartEnrichmentStatus::UNKNOWN, $job->status);
        self::assertFalse($job->isProcessing());
    }

    public function testGetTreatsQueuedJobAsProcessing(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => '66666666-6666-6666-6666-666666666666',
                'status' => 'queued',
            ])),
        ]);

        $job = $this->createEndpoint($http)->get('66666666-6666-6666-6666-666666666666');

        self::assertSame(SmartEnrichmentStatus::QUEUED, $job->status);
        self::assertTrue($job->isProcessing());
    }

    public function testWaitUntilCompletePollsUntilJobLeavesProcessing(): void
    {
        $processing = json_encode(['jobId' => 'wait-1', 'status' => 'processing']);
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], $processing),
            new Response(200, ['Content-Type' => 'application/json'], $processing),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'wait-1',
                'status' => 'completed',
                'itemCount' => 1,
                'foundCount' => 1,
                'results' => [
                    ['status' => 'found', 'vatNumber' => 'ATU12345678', 'confidence' => 95.0],
                ],
            ])),
        ]);

        $sleeps = [];
        $endpoint = $this->createEndpoint($http, sleep: static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $job = $endpoint->waitUntilComplete('wait-1', timeoutSeconds: 30.0, pollIntervalSeconds: 1.5);

        self::assertSame(SmartEnrichmentStatus::COMPLETED, $job->status);
        self::assertSame('ATU12345678', $job->results[0]->vatNumber);
        self::assertCount(3, $http->requests, 'One initial poll plus two follow-ups');
        self::assertSame([1.5, 1.5], $sleeps, 'Sleeps exactly the poll interval between polls');
    }

    public function testWaitUntilCompleteReturnsImmediatelyWhenJobIsAlreadyDone(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'wait-2',
                'status' => 'found',
                'vatNumber' => 'ATU12345678',
            ])),
        ]);

        $sleeps = [];
        $endpoint = $this->createEndpoint($http, sleep: static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $job = $endpoint->waitUntilComplete('wait-2');

        self::assertSame(SmartEnrichmentStatus::FOUND, $job->status);
        self::assertCount(1, $http->requests);
        self::assertSame([], $sleeps, 'Never sleeps when the first poll is already final');
    }

    public function testWaitUntilCompleteThrowsTimeoutExceptionWhenJobStaysProcessing(): void
    {
        $processing = json_encode(['jobId' => 'wait-3', 'status' => 'processing']);
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], $processing),
            new Response(200, ['Content-Type' => 'application/json'], $processing),
            new Response(200, ['Content-Type' => 'application/json'], $processing),
        ]);

        $sleeps = [];
        $endpoint = $this->createEndpoint($http, sleep: static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        try {
            $endpoint->waitUntilComplete('wait-3', timeoutSeconds: 5.0, pollIntervalSeconds: 2.0);
            $this->fail('Expected TimeoutException to be thrown.');
        } catch (TimeoutException $exception) {
            self::assertStringContainsString('wait-3', $exception->getMessage());
            self::assertStringContainsString('5.0 seconds', $exception->getMessage());
            self::assertCount(3, $http->requests, 'Polls at 0s, 2s and 4s — the next poll would exceed the timeout');
            self::assertSame([2.0, 2.0], $sleeps);
        }
    }

    public function testWaitUntilCompleteRejectsNonPositiveTimeout(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('timeoutSeconds must be greater than 0.');

        $endpoint->waitUntilComplete('job-1', timeoutSeconds: 0.0);
        self::assertCount(0, $http->requests);
    }

    public function testWaitUntilCompleteRejectsNonPositivePollInterval(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('pollIntervalSeconds must be greater than 0.');

        $endpoint->waitUntilComplete('job-1', pollIntervalSeconds: -1.0);
        self::assertCount(0, $http->requests);
    }

    public function testHistoryReturnsPaginatedRows(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'data' => [
                    [
                        'jobId' => 'aaaa1111-1111-1111-1111-111111111111',
                        'status' => 'found',
                        'isBulk' => false,
                        'itemCount' => 1,
                        'foundCount' => 1,
                        'query' => ['companyName' => 'Example GmbH', 'country' => 'AT', 'city' => 'Vienna'],
                        'input' => [
                            'companyName' => 'Example GmbH',
                            'street' => 'Main Street 10',
                            'postalCode' => '1010',
                            'city' => 'Vienna',
                            'country' => 'AT',
                        ],
                        'result' => ['status' => 'found', 'vatNumber' => 'ATU12345678', 'confidence' => 96],
                        'createdAt' => '2026-06-23T10:00:00+00:00',
                        'finishedAt' => '2026-06-23T10:00:01+00:00',
                    ],
                ],
                'meta' => ['currentPage' => 1, 'perPage' => 25, 'total' => 1, 'lastPage' => 1],
                'stats' => ['total' => 42, 'found' => 30],
            ])),
        ]);

        $page = $this->createEndpoint($http)->history();

        self::assertCount(1, $page);
        self::assertSame(1, $page->total);
        self::assertSame(SmartEnrichmentStatus::FOUND, $page->rows[0]->status);
        self::assertSame('Example GmbH', $page->rows[0]->queryCompanyName);
        self::assertSame('ATU12345678', $page->rows[0]->result?->vatNumber);
        self::assertNotNull($page->rows[0]->input);
        self::assertSame('Main Street 10', $page->rows[0]->input->street);
        self::assertSame('1010', $page->rows[0]->input->postalCode);
        self::assertSame('AT', $page->rows[0]->input->country);
        self::assertNotNull($page->stats);
        self::assertSame(42, $page->stats->total);
        self::assertSame(30, $page->stats->found);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/smart-enrichment/history', $request->getUri()->getPath());
        self::assertSame('page=1&perPage=25', $request->getUri()->getQuery());
    }

    public function testHistorySendsSearchAndCustomPagination(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'data' => [],
                'meta' => ['currentPage' => 3, 'perPage' => 50, 'total' => 120, 'lastPage' => 3],
            ])),
        ]);

        $page = $this->createEndpoint($http)->history(page: 3, perPage: 50, search: 'Example GmbH');

        self::assertSame(3, $page->currentPage);
        self::assertSame(50, $page->perPage);
        self::assertSame('page=3&perPage=50&search=Example%20GmbH', $http->requests[0]->getUri()->getQuery());
    }

    public function testHistoryHandlesEmptyPageWithoutMetaOrStats(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['data' => []])),
        ]);

        $page = $this->createEndpoint($http)->history();

        self::assertCount(0, $page);
        self::assertSame(1, $page->currentPage);
        self::assertSame(0, $page->perPage);
        self::assertSame(0, $page->total);
        self::assertSame(1, $page->lastPage);
        self::assertNull($page->stats);
    }

    public function testUsageReturnsQuotaInfo(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'period' => '2026-06', 'used' => 312, 'included' => 300, 'remaining' => 0,
                'overageCount' => 12, 'overagePrice' => 0.08, 'hardCap' => null,
            ])),
        ]);

        $usage = $this->createEndpoint($http)->usage();

        self::assertSame(312, $usage->used);
        self::assertSame(300, $usage->included);
        self::assertSame(12, $usage->overageCount);
        self::assertSame(0.08, $usage->overagePrice);
        self::assertNull($usage->hardCap);
        self::assertSame([], $usage->history, 'Missing history defaults to an empty list');
        self::assertSame('/v1/smart-enrichment/usage', $http->requests[0]->getUri()->getPath());
    }

    public function testUsageParsesBillingHistoryAndHardCap(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'period' => '2026-06', 'used' => 420, 'included' => 300, 'remaining' => 0,
                'overageCount' => 120, 'overagePrice' => 0.08, 'overageAmount' => 9.60, 'hardCap' => 500,
                'history' => [
                    ['period' => '2026-05', 'matches' => 420, 'amount' => '9.60', 'state' => 'billed', 'billingType' => 'manual', 'manualReference' => 'INV-2026-0042'],
                    ['period' => '2026-04', 'matches' => 280, 'amount' => '0.00', 'state' => 'pending'],
                ],
            ])),
        ]);

        $usage = $this->createEndpoint($http)->usage();

        self::assertSame(500, $usage->hardCap);
        self::assertSame(9.60, $usage->overageAmount);
        self::assertCount(2, $usage->history);
        self::assertSame('2026-05', $usage->history[0]->period);
        self::assertSame(420, $usage->history[0]->matches);
        self::assertSame('9.60', $usage->history[0]->amount);
        self::assertSame('billed', $usage->history[0]->state);
        self::assertSame('manual', $usage->history[0]->billingType);
        self::assertSame('INV-2026-0042', $usage->history[0]->manualReference);
        self::assertSame('pending', $usage->history[1]->state);
        self::assertNull($usage->history[1]->billingType);
        self::assertNull($usage->history[1]->manualReference);
    }

    public function testExportBuildsFilterQueryAndReturnsCsvVerbatim(): void
    {
        $csv = "\xEF\xBB\xBF" . "companyName,street,postalCode,city,country,vatNumber\nExample GmbH,Main Street 10,1010,Vienna,AT,ATU12345678\n";
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], $csv),
        ]);

        $body = $this->createEndpoint($http)->export(
            dateFrom: '2026-01-01',
            dateTo: '2026-06-30',
            minConfidence: 80.0,
            status: ['found', SmartEnrichmentStatus::NOT_FOUND],
            onlyFound: true,
        );

        self::assertSame($csv, $body, 'CSV body is returned verbatim (incl. UTF-8 BOM)');

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/smart-enrichment/export', $request->getUri()->getPath());
        self::assertSame(
            'date_from=2026-01-01&date_to=2026-06-30&min_confidence=80&status%5B%5D=found&status%5B%5D=not_found&only_found=1',
            $request->getUri()->getQuery()
        );
        self::assertSame('text/csv, application/json', $request->getHeaderLine('Accept'));
    }

    public function testExportWithoutFiltersSendsNoQuery(): void
    {
        $csv = "\xEF\xBB\xBF" . "companyName,street,postalCode,city,country,vatNumber\n";
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], $csv),
        ]);

        $body = $this->createEndpoint($http)->export();

        self::assertSame($csv, $body);
        self::assertSame('', $http->requests[0]->getUri()->getQuery());
    }

    public function testExportSerializesOnlyFoundFalseAsZero(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], 'header-only'),
        ]);

        $this->createEndpoint($http)->export(onlyFound: false);

        self::assertSame('only_found=0', $http->requests[0]->getUri()->getQuery());
    }

    public function testExportThrowsValidationExceptionOn422(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"message":"date_to must be after or equal to date_from"}'),
        ]);

        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->export(dateFrom: '2026-06-30', dateTo: '2026-01-01');
            $this->fail('Expected ValidationException to be thrown.');
        } catch (ValidationException $exception) {
            self::assertSame(422, $exception->getCode());
            self::assertCount(1, $http->requests);
        }
    }

    public function testStatisticsMapsFullPayload(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'range' => ['date_from' => '2026-01-01', 'date_to' => '2026-06-30', 'interval' => 'day'],
                'totals' => ['jobs' => 42, 'items' => 120, 'found' => 96, 'found_rate' => 80, 'avg_confidence' => 87.4],
                'time_series' => [
                    ['bucket' => '2026-06-01', 'jobs' => 3, 'items' => 10, 'found' => 8],
                    ['bucket' => '2026-06-02', 'jobs' => 1, 'items' => 2, 'found' => 1],
                ],
                'by_source' => [
                    ['source' => 'api', 'jobs' => 30, 'found' => 70],
                    ['source' => 'dashboard', 'jobs' => 12, 'found' => 26],
                ],
                'by_outcome' => [
                    ['outcome' => 'found', 'count' => 96],
                    ['outcome' => 'not_found', 'count' => 20],
                ],
                'confidence_buckets' => [
                    ['bucket' => 'high', 'count' => 80],
                    ['bucket' => 'medium', 'count' => 12],
                    ['bucket' => 'low', 'count' => 4],
                ],
            ])),
        ]);

        $stats = $this->createEndpoint($http)->statistics(dateFrom: '2026-01-01', dateTo: '2026-06-30', interval: 'day');

        self::assertInstanceOf(SmartEnrichmentStatistics::class, $stats);
        self::assertSame('2026-01-01', $stats->dateFrom);
        self::assertSame('2026-06-30', $stats->dateTo);
        self::assertSame('day', $stats->interval);
        self::assertSame(42, $stats->totals->jobs);
        self::assertSame(120, $stats->totals->items);
        self::assertSame(96, $stats->totals->found);
        self::assertSame(80.0, $stats->totals->foundRate);
        self::assertSame(87.4, $stats->totals->avgConfidence);
        self::assertCount(2, $stats->timeSeries);
        self::assertSame('2026-06-01', $stats->timeSeries[0]->bucket);
        self::assertSame(3, $stats->timeSeries[0]->jobs);
        self::assertSame(10, $stats->timeSeries[0]->items);
        self::assertSame(8, $stats->timeSeries[0]->found);
        self::assertSame([['source' => 'api', 'jobs' => 30, 'found' => 70], ['source' => 'dashboard', 'jobs' => 12, 'found' => 26]], $stats->bySource);
        self::assertSame([['outcome' => 'found', 'count' => 96], ['outcome' => 'not_found', 'count' => 20]], $stats->byOutcome);
        self::assertSame('high', $stats->confidenceBuckets[0]['bucket']);
        self::assertSame(80, $stats->confidenceBuckets[0]['count']);

        $request = $http->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/smart-enrichment/statistics', $request->getUri()->getPath());
        self::assertSame('date_from=2026-01-01&date_to=2026-06-30&interval=day', $request->getUri()->getQuery());
    }

    public function testStatisticsOmitsNullParamsFromQuery(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'range' => ['date_from' => '2025-07-06', 'date_to' => '2026-07-06', 'interval' => 'month'],
                'totals' => ['jobs' => 0, 'items' => 0, 'found' => 0, 'found_rate' => 0, 'avg_confidence' => 0],
                'time_series' => [],
                'by_source' => [],
                'by_outcome' => [],
                'confidence_buckets' => [],
            ])),
        ]);

        $stats = $this->createEndpoint($http)->statistics();

        self::assertSame('month', $stats->interval);
        self::assertSame(0, $stats->totals->jobs);
        self::assertSame([], $stats->timeSeries);
        self::assertSame('', $http->requests[0]->getUri()->getQuery());
    }

    public function testStatisticsRejectsInvalidInterval(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('interval must be one of "day", "week", "month", got "year".');

        $endpoint->statistics(interval: 'year');
        self::assertCount(0, $http->requests);
    }

    public function testValidationErrorThrowsValidationException(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], '{"message":"The country field must be 2 characters."}'),
        ]);

        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->lookup('Example GmbH', 'XX');
            $this->fail('Expected ValidationException to be thrown.');
        } catch (ValidationException $exception) {
            self::assertSame(422, $exception->getCode());
            self::assertCount(1, $http->requests);
        }
    }

    public function testServerErrorThrowsHttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(500, ['Content-Type' => 'text/plain'], 'server error'),
        ]);

        $endpoint = $this->createEndpoint($http);

        try {
            $endpoint->get('job-1');
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->getStatusCode());
            self::assertSame('server error', $exception->getMessage());
            self::assertCount(1, $http->requests);
        }
    }

    public function testFailedSuccessEnvelopeThrowsHttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => false,
                'message' => 'Smart Enrichment access not active.',
            ])),
        ]);

        $endpoint = $this->createEndpoint($http);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Smart Enrichment access not active.');

        $endpoint->usage();
    }

    public function testInvalidJsonBodyThrowsHttpException(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], 'not-json'),
        ]);

        $endpoint = $this->createEndpoint($http);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Failed to decode JSON response from Taxora API.');

        $endpoint->get('job-1');
    }

    public function testUnauthorizedResponseTriggersRefreshAndRetry(): void
    {
        $http = new SequenceHttpClient([
            new Response(401, ['Content-Type' => 'application/json'], '{"message":"expired"}'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'period' => '2026-06', 'used' => 1, 'included' => 300, 'remaining' => 299,
                'overageCount' => 0, 'overagePrice' => 0.08,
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

        $usage = $endpoint->usage();

        self::assertSame(1, $usage->used);
        self::assertSame(1, $refreshes);
        self::assertCount(2, $http->requests);
        self::assertSame(['Bearer stale-token'], $http->requests[0]->getHeader('Authorization'));
        self::assertSame(['Bearer refreshed-token'], $http->requests[1]->getHeader('Authorization'));
    }

    // ---------------------------------------------------------------------
    // Search mode
    // ---------------------------------------------------------------------

    public function testRecheckPostsTheRowsAndReturnsWhatItStarted(): void
    {
        $http = new SequenceHttpClient([
            new Response(202, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-1',
                'rows' => [0, 3],
                'checks' => 2,
                'skipped' => ['cooldown' => 1],
                'dryRun' => false,
            ])),
        ]);

        $recheck = $this->createEndpoint($http)->recheck('job-1', [0, 3, 3]);

        self::assertSame([0, 3], $recheck->rows);
        self::assertSame(2, $recheck->checks);
        self::assertSame(['cooldown' => 1], $recheck->skipped);
        self::assertFalse($recheck->dryRun);

        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/smart-enrichment/job-1/recheck', $request->getUri()->getPath());
        self::assertSame(['rows' => [0, 3]], $this->decodeBody($http), 'duplicates dropped, dryRun only sent when set');
    }

    public function testRecheckDryRunWithoutRowsAsksForEveryRowThatQualifies(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-1',
                'rows' => [1],
                'checks' => 2,
                'skipped' => [],
                'dryRun' => true,
            ])),
        ]);

        $recheck = $this->createEndpoint($http)->recheck('job-1', dryRun: true);

        self::assertTrue($recheck->dryRun);
        self::assertSame(2, $recheck->checks);
        self::assertSame(['dryRun' => true], $this->decodeBody($http));
    }

    public function testRecheckWithNothingToCheckThrowsValidationException(): void
    {
        $http = new SequenceHttpClient([
            new Response(422, ['Content-Type' => 'application/json'], json_encode([
                'message' => 'None of these rows can be checked again right now.',
                'code' => 'smart_enrichment_recheck_nothing',
                'skipped' => ['running' => 2],
            ])),
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('None of these rows can be checked again right now.');

        $this->createEndpoint($http)->recheck('job-1');
    }

    public function testRecheckRejectsBadInputBeforeAnyRequest(): void
    {
        $http = new SequenceHttpClient([]);
        $endpoint = $this->createEndpoint($http);

        foreach ([['', null], ['job-1', []], ['job-1', [-1]], ['job-1', ['1']]] as [$jobId, $rows]) {
            try {
                $endpoint->recheck($jobId, $rows);
                self::fail('Expected InvalidArgumentException for ' . json_encode([$jobId, $rows]));
            } catch (InvalidArgumentException) {
                // expected
            }
        }

        self::assertCount(0, $http->requests);
    }

    public function testGetParsesRecheckStateAndRowRecheckFields(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-1',
                'status' => 'completed',
                'itemCount' => 2,
                'results' => [
                    ['status' => 'not_found', 'recheckCount' => 1, 'lastRecheckedAt' => '2026-10-25T10:00:00+00:00'],
                    ['status' => 'not_found'],
                ],
                'recheck' => [
                    'eligible' => [1],
                    'runs' => ['0' => ['state' => 'running']],
                    'maxPerRow' => 3,
                    'cooldownDays' => 7,
                ],
            ])),
        ]);

        $job = $this->createEndpoint($http)->get('job-1');

        self::assertNotNull($job->recheck);
        self::assertSame([1], $job->recheck->eligible);
        self::assertSame(['state' => 'running'], $job->recheck->runs[0]);
        self::assertTrue($job->recheck->isActive());
        self::assertSame(1, $job->results[0]->recheckCount);
        self::assertSame('2026-10-25T10:00:00+00:00', $job->results[0]->lastRecheckedAt);
        self::assertNull($job->results[1]->recheckCount);
    }

    private function processingResponse(string $jobId = 'job-1'): Response
    {
        return new Response(202, ['Content-Type' => 'application/json'], json_encode([
            'jobId' => $jobId,
            'status' => 'processing',
        ]));
    }

    /** @return array<string,mixed> */
    private function decodeBody(SequenceHttpClient $http, int $index = 0): array
    {
        /** @var array<string,mixed> $decoded */
        $decoded = json_decode((string) $http->requests[$index]->getBody(), true);

        return $decoded;
    }

    public function testLookupOmitsModeWhenTheCallerDoesNotPickOne(): void
    {
        $http = new SequenceHttpClient([$this->processingResponse()]);

        $this->createEndpoint($http)->lookup('Example GmbH', 'DE');

        // The server default must stay the server's decision — sending an explicit 'default'
        // would pin the SDK to today's default if that ever changes.
        self::assertArrayNotHasKey('mode', $this->decodeBody($http));
    }

    public function testLookupSendsTheRequestedMode(): void
    {
        $http = new SequenceHttpClient([$this->processingResponse()]);

        $this->createEndpoint($http)->lookup(
            'Vodafone D2 GmbH',
            'DE',
            postalCode: '40547',
            mode: SmartEnrichmentMode::COMPLEX,
        );

        $body = $this->decodeBody($http);
        self::assertSame('complex', $body['mode']);
        self::assertSame('40547', $body['postalCode']);
    }

    public function testLookupAcceptsTheModeAsAString(): void
    {
        $http = new SequenceHttpClient([$this->processingResponse()]);

        $this->createEndpoint($http)->lookup('Example GmbH', 'DE', mode: 'COMPLEX');

        self::assertSame('complex', $this->decodeBody($http)['mode']);
    }

    public function testLookupRejectsAnUnknownModeBeforeCallingTheApi(): void
    {
        $http = new SequenceHttpClient([$this->processingResponse()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mode must be one of');

        $this->createEndpoint($http)->lookup('Example GmbH', 'DE', mode: 'thorough');
    }

    public function testBulkLookupSendsABatchLevelMode(): void
    {
        $http = new SequenceHttpClient([$this->processingResponse('bulk-1')]);

        $this->createEndpoint($http)->bulkLookup(
            [
                ['companyName' => 'A GmbH', 'country' => 'DE'],
                ['companyName' => 'B GmbH', 'country' => 'AT'],
            ],
            SmartEnrichmentMode::COMPLEX,
        );

        $body = $this->decodeBody($http);
        self::assertSame('complex', $body['mode']);
        self::assertCount(2, $body['items']);
    }

    public function testBulkLookupLetsAPerRowModeRideAlong(): void
    {
        $http = new SequenceHttpClient([$this->processingResponse('bulk-2')]);

        $this->createEndpoint($http)->bulkLookup([
            ['companyName' => 'Cheap GmbH', 'country' => 'DE'],
            ['companyName' => 'Hard GmbH', 'country' => 'DE', 'mode' => 'complex'],
        ]);

        $body = $this->decodeBody($http);
        self::assertArrayNotHasKey('mode', $body);
        self::assertSame('complex', $body['items'][1]['mode']);
    }

    public function testResultExposesModeAndCrossCheckDiagnostics(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-verdicts',
                'status' => 'found',
                'vatNumber' => 'DE811704788',
                'confidence' => 92.0,
                'country' => 'DE',
                'source' => 'ai_web:consensus',
                'mode' => 'complex',
                'providerVerdicts' => [
                    ['provider' => 'gemini', 'model' => 'gemini-3.1-flash-lite', 'status' => 'not_found', 'vatNumber' => null, 'confidence' => 0, 'grounded' => true, 'sourceUrl' => null],
                    ['provider' => 'perplexity', 'model' => 'sonar-pro', 'status' => 'found', 'vatNumber' => 'DE811704788', 'confidence' => 92, 'grounded' => true, 'sourceUrl' => 'https://example.test/impressum'],
                ],
                'addressQuality' => [
                    'providedPostalCode' => '40547',
                    'providedCity' => null,
                    'postalCodeTrusted' => true,
                    'derivedPlace' => 'Düsseldorf',
                    'warnings' => ['city_derived_from_postal_code'],
                ],
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Vodafone D2 GmbH', 'DE')->result();

        self::assertNotNull($result);
        self::assertSame(SmartEnrichmentMode::COMPLEX, $result->mode);
        self::assertCount(2, $result->providerVerdicts);
        self::assertSame('perplexity', $result->providerVerdicts[1]['provider']);
        self::assertSame('Düsseldorf', $result->addressQuality['derivedPlace'] ?? null);
        self::assertSame('complex', $result->toArray()['mode']);
    }

    public function testResultLeavesModeNullWhenTheApiDoesNotReportOne(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-plain',
                'status' => 'not_found',
                'country' => 'DE',
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Example GmbH', 'DE')->result();

        self::assertNotNull($result);
        self::assertNull($result->mode);
        self::assertSame([], $result->providerVerdicts);
        self::assertNull($result->addressQuality);
    }

    public function testNotFoundResultExposesRejectedCandidates(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-rejected',
                'status' => 'not_found',
                'vatNumber' => null,
                'country' => 'DE',
                'rejectedCandidates' => [
                    ['vatNumber' => 'DE176664507', 'reason' => 'vat_invalid'],
                    ['vatNumber' => 'DE811704788', 'reason' => 'name_mismatch'],
                ],
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Ambulance Köpke GmbH', 'DE')->result();

        self::assertNotNull($result);
        self::assertSame(SmartEnrichmentStatus::NOT_FOUND, $result->status);
        self::assertNull($result->vatNumber);
        self::assertTrue($result->hasRejectedCandidates());
        self::assertCount(2, $result->rejectedCandidates);
        self::assertSame('DE176664507', $result->rejectedCandidates[0]->vatNumber);
        self::assertSame(SmartEnrichmentRejectionReason::VAT_INVALID, $result->rejectedCandidates[0]->reason);
        self::assertSame(SmartEnrichmentRejectionReason::NAME_MISMATCH, $result->rejectedCandidates[1]->reason);
        self::assertSame(
            [
                ['vatNumber' => 'DE176664507', 'reason' => 'vat_invalid'],
                ['vatNumber' => 'DE811704788', 'reason' => 'name_mismatch'],
            ],
            $result->toArray()['rejectedCandidates'],
        );
    }

    public function testRejectedCandidatesAreParsedTolerantly(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-rejected-odd',
                'status' => 'not_found',
                'rejectedCandidates' => [
                    ['vatNumber' => 'ATU12345678', 'reason' => 'some_future_reason'],
                    ['vatNumber' => 'ATU87654321'],
                    ['reason' => 'vat_invalid'],
                    ['vatNumber' => '   ', 'reason' => 'vat_invalid'],
                    'not-an-object',
                ],
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Example GmbH', 'AT')->result();

        self::assertNotNull($result);
        // Entries without a VAT number carry nothing to report and are dropped.
        self::assertCount(2, $result->rejectedCandidates);
        // An unknown or missing reason must not break parsing for older SDK versions.
        self::assertSame(SmartEnrichmentRejectionReason::UNKNOWN, $result->rejectedCandidates[0]->reason);
        self::assertSame(SmartEnrichmentRejectionReason::UNKNOWN, $result->rejectedCandidates[1]->reason);
    }

    public function testFoundResultExposesSourceUrlAndRegisteredOwner(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-owner',
                'status' => 'found',
                'vatNumber' => 'DE313050507',
                'matchedCompanyName' => 'Abschleppdienst Kawelke e.K.',
                'country' => 'DE',
                'sourceUrl' => 'https://kawelke-abschlepp.de/Impressum',
                'sourceUrls' => ['https://kawelke-abschlepp.de/Impressum', 'https://www.northdata.de/Kawelke'],
                'registeredOwner' => 'Kevin Seibel',
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Abschleppdienst Kawelke e.K.', 'DE')->result();

        self::assertNotNull($result);
        self::assertSame('https://kawelke-abschlepp.de/Impressum', $result->sourceUrl);
        self::assertSame('Kevin Seibel', $result->registeredOwner);
        self::assertSame('Abschleppdienst Kawelke e.K.', $result->matchedCompanyName);
        self::assertSame('https://kawelke-abschlepp.de/Impressum', $result->toArray()['sourceUrl']);
        self::assertSame('Kevin Seibel', $result->toArray()['registeredOwner']);
        self::assertSame(['https://kawelke-abschlepp.de/Impressum', 'https://www.northdata.de/Kawelke'], $result->sourceUrls);
        self::assertSame($result->sourceUrls, $result->toArray()['sourceUrls']);
    }

    public function testSourceUrlOnlyAcceptsWebAddresses(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-bad-url',
                'status' => 'found',
                'vatNumber' => 'DE313050507',
                'sourceUrl' => 'javascript:alert(1)',
                'sourceUrls' => ['javascript:alert(1)', 'https://ok.example', 'https://ok.example', 42, null],
                'registeredOwner' => '   ',
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Example GmbH', 'DE')->result();

        self::assertNotNull($result);
        self::assertNull($result->sourceUrl);
        self::assertNull($result->registeredOwner);
        self::assertSame(['https://ok.example'], $result->sourceUrls);
    }

    public function testFoundResultExposesTheOfficialVatCheck(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-check',
                'status' => 'found',
                'vatNumber' => 'DE313050507',
                'matchedCompanyName' => 'Abschleppdienst Kawelke e.K.',
                'registeredOwner' => 'Kevin Seibel',
                'vatValid' => true,
                'aiScore' => 18,
                'nameMatch' => 'mismatch',
                'officialName' => 'Seibel Kevin',
                'officialAddress' => ['street' => 'Beethovenstr. 2', 'postal_code' => '67258', 'city' => 'Heßheim', 'country' => 'DE', 'junk' => 'x'],
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Abschleppdienst Kawelke e.K.', 'DE')->result();

        self::assertNotNull($result);
        self::assertTrue($result->vatValid);
        self::assertSame(18.0, $result->aiScore);
        self::assertTrue($result->nameMismatch());
        self::assertSame('Seibel Kevin', $result->officialName);
        self::assertSame(['street' => 'Beethovenstr. 2', 'postal_code' => '67258', 'city' => 'Heßheim', 'country' => 'DE'], $result->officialAddress);
        self::assertSame('mismatch', $result->toArray()['nameMatch']);
    }

    public function testNotFoundResultExposesATaxNumberInsteadOfAVatId(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-tax',
                'status' => 'not_found',
                'vatNumber' => null,
                'taxNumber' => '21815953301',
                'taxNumberType' => 'de_steuernummer',
                'taxNumberLabel' => 'Steuernummer',
                'taxNumberSource' => 'company_website',
                'vatValid' => null,
                'nameMatch' => 'something-else',
                'officialAddress' => 'not-an-object',
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Fritz Schiller Fußbodenverlegung OHG', 'DE')->result();

        self::assertNotNull($result);
        self::assertSame('21815953301', $result->taxNumber);
        self::assertSame('de_steuernummer', $result->taxNumberType);
        self::assertSame('company_website', $result->taxNumberSource);
        self::assertNull($result->vatNumber);
        self::assertNull($result->vatValid);
        self::assertNull($result->nameMatch, 'unknown values are dropped, not passed through');
        self::assertFalse($result->nameMismatch());
        self::assertNull($result->officialAddress);
    }

    public function testFoundResultExposesTheLocalTaxNumberReadOffTheVatId(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-local',
                'status' => 'found',
                'vatNumber' => 'PL5260250995',
                'taxNumber' => '5260250995',
                'taxNumberType' => 'pl_nip',
                'taxNumberLabel' => ' NIP ',
                'taxNumberSource' => 'vat_id',
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Orlen S.A.', 'PL')->result();

        self::assertNotNull($result);
        self::assertSame('5260250995', $result->taxNumber);
        self::assertSame('pl_nip', $result->taxNumberType);
        self::assertSame('NIP', $result->taxNumberLabel);
        self::assertSame('vat_id', $result->taxNumberSource);
        self::assertSame('pl_nip', $result->toArray()['taxNumberType']);
        self::assertSame('NIP', $result->toArray()['taxNumberLabel']);
        self::assertSame('vat_id', $result->toArray()['taxNumberSource']);
    }

    public function testLocalTaxNumberFieldsDropUnknownOrEmptyValues(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-local-none',
                'status' => 'not_found',
                'taxNumber' => null,
                'taxNumberType' => '',
                'taxNumberLabel' => 42,
                'taxNumberSource' => 'somewhere-else',
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Unknown GmbH', 'DE')->result();

        self::assertNotNull($result);
        self::assertNull($result->taxNumber);
        self::assertNull($result->taxNumberType);
        self::assertNull($result->taxNumberLabel);
        self::assertNull($result->taxNumberSource, 'unknown sources are dropped, not passed through');
    }

    public function testRejectedCandidatesDefaultToEmpty(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-none',
                'status' => 'not_found',
                'rejectedCandidates' => null,
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Example GmbH', 'DE')->result();

        self::assertNotNull($result);
        self::assertSame([], $result->rejectedCandidates);
        self::assertFalse($result->hasRejectedCandidates());
        self::assertSame([], $result->toArray()['rejectedCandidates']);
    }

    public function testExportSendsTheRegisterNoteLocale(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], 'header-only'),
            new Response(200, ['Content-Type' => 'text/csv; charset=UTF-8'], 'header-only'),
        ]);
        $endpoint = $this->createEndpoint($http);

        $endpoint->export(onlyFound: false, locale: 'de');
        $endpoint->export(locale: Language::ENGLISH);

        self::assertSame('only_found=0&locale=de', $http->requests[0]->getUri()->getQuery());
        self::assertSame('locale=en', $http->requests[1]->getUri()->getQuery());
    }

    public function testExportRejectsAnUnknownLocaleBeforeTheRequest(): void
    {
        $http = new SequenceHttpClient([]);

        try {
            $this->createEndpoint($http)->export(locale: 'fr');
            $this->fail('Expected InvalidArgumentException to be thrown.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('"fr"', $exception->getMessage());
            self::assertCount(0, $http->requests);
        }
    }

    public function testNotFoundResultCarriesRegisterFactsAndNote(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-borme',
                'status' => 'not_found',
                'vatNumber' => null,
                'country' => 'ES',
                'rejectedCandidates' => [['vatNumber' => 'ESB93983641', 'reason' => 'vat_invalid']],
                'registerFacts' => [
                    'source' => 'borme',
                    'status' => 'newly_founded',
                    'companyName' => 'DIRESA MAS BAR SOCIEDAD LIMITADA',
                    'incorporatedOn' => '2026-09-02',
                    'dissolvedOn' => null,
                    'extinctOn' => null,
                    'reason' => null,
                    'successors' => [],
                    'predecessors' => ['DISTRIBUCIONES REGION ESTE SOCIEDAD ANONIMA', ''],
                    'predecessorRole' => 'split',
                    'predecessorsExtinct' => true,
                    'province' => 'VALENCIA/VALÈNCIA',
                    'publications' => [[
                        'id' => 'BORME-A-2026-182-46',
                        'entry' => 422979,
                        'date' => '2026-09-21',
                        'url' => 'https://www.boe.es/diario_borme/txt.php?id=BORME-A-2026-182-46',
                    ]],
                ],
                'registerNote' => [
                    'event' => 'founded_by_split',
                    'meaning' => 'vat_not_active_yet',
                    'action' => 'ask_roi_and_recheck',
                    'warning' => null,
                    'severity' => 'info',
                    'params' => [
                        'date' => '2026-09-02',
                        'related' => ['DISTRIBUCIONES REGION ESTE SOCIEDAD ANONIMA'],
                        'relatedExtinct' => true,
                        'vatNumber' => 'ESB93983641',
                        'newName' => null,
                        'previousName' => null,
                    ],
                    'source' => [
                        'register' => 'borme',
                        'id' => 'BORME-A-2026-182-46',
                        'date' => '2026-09-21',
                        'url' => 'https://www.boe.es/diario_borme/txt.php?id=BORME-A-2026-182-46',
                    ],
                    'text' => ['en' => 'Founded on 2 Sep 2026 by a split.', 'de' => 'Gegründet am 02.09.2026 durch Abspaltung.'],
                ],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $result = $this->createEndpoint($http)->lookup('Diresa Mas Bar SL', 'ES')->result();

        self::assertNotNull($result);
        $facts = $result->registerFacts;
        self::assertNotNull($facts);
        self::assertSame('borme', $facts->source);
        self::assertSame('newly_founded', $facts->status);
        self::assertSame('2026-09-02', $facts->incorporatedOn);
        self::assertSame(['DISTRIBUCIONES REGION ESTE SOCIEDAD ANONIMA'], $facts->predecessors);
        self::assertTrue($facts->predecessorsExtinct);
        self::assertNull($facts->proceeding);
        self::assertCount(1, $facts->publications);
        self::assertSame(422979, $facts->publications[0]->entry);

        $note = $result->registerNote;
        self::assertNotNull($note);
        self::assertSame('founded_by_split', $note->event);
        self::assertSame('vat_not_active_yet', $note->meaning);
        self::assertSame('ask_roi_and_recheck', $note->action);
        self::assertFalse($note->hasWarning());
        self::assertSame('info', $note->severity);
        self::assertSame('ESB93983641', $note->params['vatNumber']);
        self::assertSame('borme', $note->source?->register);
        self::assertSame('https://www.boe.es/diario_borme/txt.php?id=BORME-A-2026-182-46', $note->source?->url);
        self::assertSame('Founded on 2 Sep 2026 by a split.', $note->text());
        self::assertSame('Gegründet am 02.09.2026 durch Abspaltung.', $note->text(Language::GERMAN));
        self::assertSame('Gegründet am 02.09.2026 durch Abspaltung.', $note->text('de'));

        $array = $result->toArray();
        self::assertSame('newly_founded', $array['registerFacts']['status']);
        self::assertSame('founded_by_split', $array['registerNote']['event']);
        self::assertSame('Founded on 2 Sep 2026 by a split.', $array['registerNote']['text']['en']);
    }

    public function testFoundResultCarriesAnInsolvencyWarning(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-bodacc',
                'status' => 'found',
                'vatNumber' => 'FR40123456789',
                'country' => 'FR',
                'registerFacts' => [
                    'source' => 'bodacc',
                    'siren' => '123456789',
                    'status' => 'insolvency',
                    'date' => '2026-10-01',
                    'partial' => false,
                    'proceeding' => ['type' => 'redressement', 'since' => '2026-10-01'],
                    'publications' => [[
                        'id' => 'A202602042782',
                        'date' => '2026-10-03',
                        'url' => 'https://www.bodacc.fr/annonce/detail/A202602042782',
                        'kind' => 'proceeding_opened',
                    ]],
                ],
                'registerNote' => [
                    'event' => 'insolvency_redressement',
                    'meaning' => 'vat_unaffected_by_proceedings',
                    'action' => 'check_open_items',
                    'warning' => 'insolvency_redressement',
                    'severity' => 'warning',
                    'params' => ['warningDate' => '2026-10-01', 'successorVat' => null],
                    'source' => ['register' => 'bodacc', 'id' => 'A202602042782', 'date' => '2026-10-03', 'url' => 'https://www.bodacc.fr/annonce/detail/A202602042782'],
                    'text' => ['en' => 'Receivership since 1 Oct 2026.'],
                ],
            ], JSON_UNESCAPED_SLASHES)),
        ]);

        $result = $this->createEndpoint($http)->lookup('Exemple SAS', 'FR')->result();

        self::assertNotNull($result);
        self::assertSame(SmartEnrichmentStatus::FOUND, $result->status, 'register facts never change the status');
        self::assertSame(['type' => 'redressement', 'since' => '2026-10-01'], $result->registerFacts?->proceeding);
        self::assertSame('123456789', $result->registerFacts?->siren);
        self::assertFalse($result->registerFacts?->partial);
        self::assertSame('proceeding_opened', $result->registerFacts?->publications[0]->kind);
        self::assertTrue($result->registerNote?->hasWarning());
        self::assertSame('insolvency_redressement', $result->registerNote?->warning);
        // German text missing → English fallback.
        self::assertSame('Receivership since 1 Oct 2026.', $result->registerNote?->text(Language::GERMAN));
    }

    public function testRegisterFactsAndNoteAreNullWhenAbsentOrMalformed(): void
    {
        $http = new SequenceHttpClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'jobId' => 'job-plain',
                'status' => 'found',
                'vatNumber' => 'ATU12345678',
                'registerFacts' => ['status' => 'extinct'], // no source
                'registerNote' => ['event' => '', 'severity' => 'loud'],
            ])),
        ]);

        $result = $this->createEndpoint($http)->lookup('Example GmbH', 'AT')->result();

        self::assertNotNull($result);
        self::assertNull($result->registerFacts);
        self::assertNull($result->registerNote);
        self::assertNull($result->toArray()['registerNote']);
    }

    private function createEndpoint(
        SequenceHttpClient $http,
        ?callable $sleep = null,
        ?InMemoryTokenStorage $tokenStorage = null,
        ?callable $refreshCallback = null
    ): SmartEnrichmentEndpoint {
        $tokenStorage ??= new InMemoryTokenStorage();

        return new SmartEnrichmentEndpoint(
            http: $http,
            req: $this->requestFactory,
            stream: $this->streamFactory,
            apiKey: new ApiKeyMiddleware('test-key'),
            auth: new AuthMiddleware($tokenStorage),
            tokens: $tokenStorage,
            refreshCallback: $refreshCallback ?? static function (): void {
            },
            baseUrl: 'https://sandbox.taxora.io',
            apiVersion: ApiVersion::V1,
            sleep: $sleep
        );
    }
}
