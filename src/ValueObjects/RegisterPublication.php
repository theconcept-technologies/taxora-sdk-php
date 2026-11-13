<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

/**
 * One official register publication: a BORME act (Spain) or a BODACC announcement (France).
 * Used for RegisterFacts::$publications, RegisterNote::$source and VatRegisterFacts::$announcements.
 */
final readonly class RegisterPublication
{
    public function __construct(
        /** e.g. 'BORME-A-2026-182-46' or 'A202602042782'. */
        public ?string $id = null,
        /** Publication date (Y-m-d). */
        public ?string $date = null,
        /** Link to the official publication. */
        public ?string $url = null,
        /** 'borme' | 'bodacc' — set on RegisterNote::$source. */
        public ?string $register = null,
        /** BORME entry number (Spain). */
        public ?int $entry = null,
        /** What the publication is about, e.g. 'proceeding_opened' (France, and the VAT-check timeline). */
        public ?string $kind = null,
        /** Timeline only: 'error' | 'warning' | 'info' | 'neutral'. */
        public ?string $severity = null,
    ) {
    }

    /** @param array<array-key,mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: self::str($data['id'] ?? null),
            date: self::str($data['date'] ?? null),
            url: self::str($data['url'] ?? null),
            register: self::str($data['register'] ?? null),
            entry: is_numeric($data['entry'] ?? null) ? (int) $data['entry'] : null,
            kind: self::str($data['kind'] ?? null),
            severity: self::str($data['severity'] ?? null),
        );
    }

    /**
     * @return list<self>
     */
    public static function listFrom(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $list = [];
        foreach ($value as $entry) {
            if (is_array($entry)) {
                $list[] = self::fromArray($entry);
            }
        }

        return $list;
    }

    /** @return array<string,string|int> only the fields that are set */
    public function toArray(): array
    {
        return array_filter([
            'register' => $this->register,
            'id' => $this->id,
            'entry' => $this->entry,
            'date' => $this->date,
            'kind' => $this->kind,
            'severity' => $this->severity,
            'url' => $this->url,
        ], static fn (mixed $v): bool => $v !== null);
    }

    private static function str(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
