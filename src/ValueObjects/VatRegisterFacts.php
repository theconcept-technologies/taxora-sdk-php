<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

use Taxora\Sdk\Enums\RegisterFactsStatus;

/**
 * What the official commercial register says about a checked company
 * (VatEndpoint::registerFacts()): France via BODACC (by the SIREN in the VAT ID), Spain via BORME.
 * On demand only — never part of the VAT validation.
 */
final readonly class VatRegisterFacts
{
    public function __construct(
        public RegisterFactsStatus $status,
        public ?string $country = null,
        /** 'bodacc' | 'borme', null when no register covers the country. */
        public ?string $register = null,
        /** False when there is no register source for this country (or in the sandbox). */
        public bool $available = false,
        /** France: the SIREN read off the VAT ID. */
        public ?string $siren = null,
        /** When the register was asked (ISO 8601). */
        public ?string $checkedAt = null,
        /** When the cached result expires and the register is asked again (ISO 8601). */
        public ?string $retryAfter = null,
        /** True after a register error (retry with refresh: true) or when nothing was checked yet. */
        public bool $canRetry = false,
        /** The explanation (same shape as SmartEnrichmentResource::$registerNote). */
        public ?RegisterNote $note = null,
        /**
         * The register announcements as a timeline (id, date, kind, severity, url).
         *
         * @var list<RegisterPublication>
         */
        public array $announcements = [],
    ) {
    }

    /** @param array<array-key,mixed> $data */
    public static function fromArray(array $data): self
    {
        $str = static function (mixed $value): ?string {
            if (!is_scalar($value)) {
                return null;
            }
            $trimmed = trim((string) $value);

            return $trimmed === '' ? null : $trimmed;
        };

        return new self(
            status: RegisterFactsStatus::fromValue($data['status'] ?? null),
            country: $str($data['country'] ?? null),
            register: $str($data['register'] ?? null),
            available: ($data['available'] ?? false) === true,
            siren: $str($data['siren'] ?? null),
            checkedAt: $str($data['checkedAt'] ?? null),
            retryAfter: $str($data['retryAfter'] ?? null),
            canRetry: ($data['canRetry'] ?? false) === true,
            note: is_array($data['note'] ?? null) ? RegisterNote::fromArray($data['note']) : null,
            announcements: RegisterPublication::listFrom($data['announcements'] ?? null),
        );
    }

    /** True when the register reported something (see $note). */
    public function found(): bool
    {
        return $this->status === RegisterFactsStatus::FOUND;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'country' => $this->country,
            'register' => $this->register,
            'available' => $this->available,
            'status' => $this->status->value,
            'siren' => $this->siren,
            'checkedAt' => $this->checkedAt,
            'retryAfter' => $this->retryAfter,
            'canRetry' => $this->canRetry,
            'note' => $this->note?->toArray(),
            'announcements' => array_map(
                static fn (RegisterPublication $p): array => $p->toArray(),
                $this->announcements,
            ),
        ];
    }
}
