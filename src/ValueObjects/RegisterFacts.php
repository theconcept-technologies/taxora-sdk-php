<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

/**
 * What the official commercial register says about a company (Spain: BORME, France: BODACC) — why
 * a VAT ID may not (yet / any more) be valid. Never contains a VAT number the register confirmed
 * and never changes the result status. Fields that do not apply to the register stay null / empty.
 *
 * Spain ($source 'borme'): $status 'newly_founded', 'dissolved', 'extinct' (see $successors),
 * 'renamed' (see $newName), 'sheet_closed' or 'active'.
 * France ($source 'bodacc', by SIREN): 'struck_off' ($reason 'merger' / 'liquidation' /
 * 'ex_officio', absorbing company as counterpart), 'merging', 'insolvency', 'sold' (buyer as
 * counterpart), 'newly_registered', 'renamed', 'moved'. Open insolvency proceedings are also given
 * in $proceeding — on confirmed results too.
 */
final readonly class RegisterFacts
{
    public function __construct(
        /** 'borme' | 'bodacc' */
        public string $source,
        public string $status,
        public ?string $companyName = null,
        /** France: the SIREN looked up. */
        public ?string $siren = null,
        /** France: date of the decisive event (Y-m-d). */
        public ?string $date = null,
        /** Spain: incorporation date (Y-m-d). */
        public ?string $incorporatedOn = null,
        /** Spain: dissolution date (Y-m-d). */
        public ?string $dissolvedOn = null,
        /** Spain: extinction date (Y-m-d). */
        public ?string $extinctOn = null,
        /** Spain: 'merger' | 'split' | 'global_transfer' | 'voluntary' | 'other'; France: 'merger' | 'liquidation' | 'ex_officio'. */
        public ?string $reason = null,
        public ?string $newName = null,
        public ?string $previousName = null,
        /**
         * Spain: the companies that took over.
         *
         * @var list<string>
         */
        public array $successors = [],
        /**
         * Spain: the companies this one came from (split, transfer).
         *
         * @var list<string>
         */
        public array $predecessors = [],
        /** Spain: 'transferee' when the predecessors transferred their business, otherwise a split. */
        public ?string $predecessorRole = null,
        /** Spain: the predecessors no longer exist. */
        public ?bool $predecessorsExtinct = null,
        /** Spain: registered seat. */
        public ?string $domicile = null,
        public ?string $province = null,
        /** France: the absorbing company / buyer. */
        public ?string $counterpartName = null,
        public ?string $counterpartSiren = null,
        /** France: the counterpart's VAT ID computed from its SIREN — not verified. */
        public ?string $counterpartVat = null,
        /** France: only a branch / part of the business was sold. */
        public ?bool $partial = null,
        /** France: the new city after a move. */
        public ?string $city = null,
        /**
         * France: open insolvency proceedings — type 'liquidation' | 'redressement' | 'sauvegarde',
         * since (Y-m-d).
         *
         * @var array{type: string, since: string|null}|null
         */
        public ?array $proceeding = null,
        /** @var list<RegisterPublication> */
        public array $publications = [],
    ) {
    }

    /** @param array<array-key,mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $source = self::str($data['source'] ?? null);
        $status = self::str($data['status'] ?? null);
        if ($source === null || $status === null) {
            return null;
        }

        $proceeding = null;
        if (is_array($data['proceeding'] ?? null) && self::str($data['proceeding']['type'] ?? null) !== null) {
            $proceeding = [
                'type' => (string) self::str($data['proceeding']['type']),
                'since' => self::str($data['proceeding']['since'] ?? null),
            ];
        }

        return new self(
            source: $source,
            status: $status,
            companyName: self::str($data['companyName'] ?? null),
            siren: self::str($data['siren'] ?? null),
            date: self::str($data['date'] ?? null),
            incorporatedOn: self::str($data['incorporatedOn'] ?? null),
            dissolvedOn: self::str($data['dissolvedOn'] ?? null),
            extinctOn: self::str($data['extinctOn'] ?? null),
            reason: self::str($data['reason'] ?? null),
            newName: self::str($data['newName'] ?? null),
            previousName: self::str($data['previousName'] ?? null),
            successors: self::strings($data['successors'] ?? null),
            predecessors: self::strings($data['predecessors'] ?? null),
            predecessorRole: self::str($data['predecessorRole'] ?? null),
            predecessorsExtinct: is_bool($data['predecessorsExtinct'] ?? null) ? $data['predecessorsExtinct'] : null,
            domicile: self::str($data['domicile'] ?? null),
            province: self::str($data['province'] ?? null),
            counterpartName: self::str($data['counterpartName'] ?? null),
            counterpartSiren: self::str($data['counterpartSiren'] ?? null),
            counterpartVat: self::str($data['counterpartVat'] ?? null),
            partial: is_bool($data['partial'] ?? null) ? $data['partial'] : null,
            city: self::str($data['city'] ?? null),
            proceeding: $proceeding,
            publications: RegisterPublication::listFrom($data['publications'] ?? null),
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'status' => $this->status,
            'companyName' => $this->companyName,
            'siren' => $this->siren,
            'date' => $this->date,
            'incorporatedOn' => $this->incorporatedOn,
            'dissolvedOn' => $this->dissolvedOn,
            'extinctOn' => $this->extinctOn,
            'reason' => $this->reason,
            'newName' => $this->newName,
            'previousName' => $this->previousName,
            'successors' => $this->successors,
            'predecessors' => $this->predecessors,
            'predecessorRole' => $this->predecessorRole,
            'predecessorsExtinct' => $this->predecessorsExtinct,
            'domicile' => $this->domicile,
            'province' => $this->province,
            'counterpartName' => $this->counterpartName,
            'counterpartSiren' => $this->counterpartSiren,
            'counterpartVat' => $this->counterpartVat,
            'partial' => $this->partial,
            'city' => $this->city,
            'proceeding' => $this->proceeding,
            'publications' => array_map(
                static fn (RegisterPublication $p): array => $p->toArray(),
                $this->publications,
            ),
        ];
    }

    private static function str(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $list = [];
        foreach ($value as $entry) {
            $string = self::str($entry);
            if ($string !== null) {
                $list[] = $string;
            }
        }

        return $list;
    }
}
