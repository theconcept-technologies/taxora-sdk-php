<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Http\Factory\Guzzle\RequestFactory;
use Http\Factory\Guzzle\StreamFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Taxora\Sdk\Endpoints\EReportingEndpoint;
use Taxora\Sdk\Enums\ApiVersion;
use Taxora\Sdk\Http\ApiKeyMiddleware;
use Taxora\Sdk\Http\AuthMiddleware;
use Taxora\Sdk\Http\InMemoryTokenStorage;
use Taxora\Sdk\Tests\Fixtures\SequenceHttpClient;
use Taxora\Sdk\ValueObjects\ComplianceEnrollment;

/** Contact on e-invoices (cac:Contact, #926): only what is given goes out, null removes a field. */
final class ComplianceInvoiceContactTest extends TestCase
{
    public function testTheContactIsSentAndRead(): void
    {
        $http = new SequenceHttpClient([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'success' => true,
            'data' => [
                'id' => 21, 'country' => 'NO', 'status' => 'active',
                'invoice_contact' => ['email' => 'post@acme.no', 'phone' => null, 'contact_person' => 'Kari Nordmann'],
            ],
        ]))]);

        $enrollment = $this->endpoint($http)->updateEnrollmentSettings(21, invoiceContact: ['email' => 'post@acme.no', 'phone' => null]);

        self::assertSame('PATCH', $http->requests[0]->getMethod());
        self::assertStringEndsWith('/compliance/enrollments/21/settings', (string) $http->requests[0]->getUri());
        self::assertSame(
            ['invoice_contact' => ['email' => 'post@acme.no', 'phone' => null]],
            json_decode((string) $http->requests[0]->getBody(), true)
        );
        self::assertSame('post@acme.no', $enrollment->invoiceContact?->email);
        self::assertNull($enrollment->invoiceContact->phone);
        self::assertSame('Kari Nordmann', $enrollment->invoiceContact->contactPerson);
    }

    public function testWithoutTheFeatureThereIsNoContact(): void
    {
        self::assertNull(ComplianceEnrollment::fromArray(['id' => 3, 'status' => 'active'])->invoiceContact);
    }

    /** @param array<string,mixed>|null $contact */
    #[DataProvider('nothingToChange')]
    public function testNothingOrUnknownFieldsAreRefusedBeforeSending(?array $contact): void
    {
        $http = new SequenceHttpClient([]);

        try {
            $this->endpoint($http)->updateEnrollmentSettings(21, invoiceContact: $contact);
            self::fail('expected an InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::assertCount(0, $http->requests);
        }
    }

    /** @return iterable<string, array{array<string,mixed>|null}> */
    public static function nothingToChange(): iterable
    {
        yield 'no setting at all' => [null];
        yield 'empty contact' => [[]];
        yield 'unknown field' => [['contactPerson' => 'Kari']];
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
