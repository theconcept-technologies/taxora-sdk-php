<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

/**
 * Contact on your e-invoices (UBL cac:Contact). $email is null when it was never set separately:
 * the invoices then carry the e-mail address the enrollment was set up with.
 */
final readonly class ComplianceInvoiceContact
{
    public function __construct(
        public ?string $email,
        public ?string $phone,
        public ?string $contactPerson,
    ) {
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            email: isset($data['email']) ? (string) $data['email'] : null,
            phone: isset($data['phone']) ? (string) $data['phone'] : null,
            contactPerson: isset($data['contact_person']) ? (string) $data['contact_person'] : null,
        );
    }
}
