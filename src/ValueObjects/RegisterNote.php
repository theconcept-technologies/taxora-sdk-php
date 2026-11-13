<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

use Taxora\Sdk\Enums\Language;

/**
 * The explanation of RegisterFacts for your customer, in three parts — what happened ($event),
 * what it means for the VAT ID ($meaning), what to do ($action) — plus, for French insolvency
 * proceedings, an accounts payable/receivable $warning (also on confirmed results). The codes are
 * stable; $params carries their values and $textEn / $textDe the finished sentences.
 *
 * Codes (new ones may be added):
 * - event: founded, founded_by_split, founded_by_transfer, took_over_split, took_over_transfer,
 *   extinct, extinct_split, extinct_merger, extinct_transfer, dissolved, renamed, renamed_from,
 *   sheet_closed, struck_off, struck_off_merger, struck_off_liquidation, struck_off_ex_officio,
 *   merging, insolvency_liquidation, insolvency_redressement, insolvency_sauvegarde, sold,
 *   sold_branch, registered, renamed_from_to, moved
 * - meaning: vat_not_active_yet, vat_ceased, vat_may_be_revoked, vat_under_new_name,
 *   registered_under_old_name, register_closed, vat_ceased_vies_lag, vat_ends_with_merger,
 *   vat_ends_with_liquidation, vat_unaffected_by_proceedings, vat_stays_with_seller,
 *   vat_unchanged_branch_sold, vat_not_in_vies_yet, vat_unchanged_after_move
 * - action: ask_roi_and_recheck, use_successor, ask_customer_status, update_master_data,
 *   use_successor_vat, check_open_items, check_buyer_vat, recheck_later, update_address
 * - warning: insolvency_liquidation, insolvency_redressement, insolvency_sauvegarde
 * - severity: error, warning, info, neutral
 */
final readonly class RegisterNote
{
    public const SEVERITIES = ['error', 'warning', 'info', 'neutral'];

    public function __construct(
        public string $event,
        public ?string $meaning = null,
        public ?string $action = null,
        public ?string $warning = null,
        /** 'error' | 'warning' | 'info' | 'neutral' */
        public string $severity = 'neutral',
        /**
         * Values for the codes: date (Y-m-d), related (company names), relatedExtinct, vatNumber
         * (the confirmed number, or the one the tax authority rejected), newName, previousName and,
         * for France, successorVat (computed from the SIREN — not verified), city, warningDate.
         *
         * @var array<string,mixed>
         */
        public array $params = [],
        /** The official publication: register ('borme' | 'bodacc'), id, date and url. */
        public ?RegisterPublication $source = null,
        /** The finished sentences in English. */
        public ?string $textEn = null,
        /** The finished sentences in German. */
        public ?string $textDe = null,
    ) {
    }

    /** @param array<array-key,mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $event = is_string($data['event'] ?? null) ? trim($data['event']) : '';
        if ($event === '') {
            return null;
        }

        $text = is_array($data['text'] ?? null) ? $data['text'] : [];
        $params = [];
        if (is_array($data['params'] ?? null)) {
            foreach ($data['params'] as $key => $value) {
                $params[(string) $key] = $value;
            }
        }

        return new self(
            event: $event,
            meaning: self::str($data['meaning'] ?? null),
            action: self::str($data['action'] ?? null),
            warning: self::str($data['warning'] ?? null),
            severity: in_array($data['severity'] ?? null, self::SEVERITIES, true) ? $data['severity'] : 'neutral',
            params: $params,
            source: is_array($data['source'] ?? null) ? RegisterPublication::fromArray($data['source']) : null,
            textEn: self::str($text['en'] ?? null),
            textDe: self::str($text['de'] ?? null),
        );
    }

    /** The finished sentences in one language (English when the other is missing). */
    public function text(Language|string $locale = Language::ENGLISH): ?string
    {
        $locale = $locale instanceof Language ? $locale->value : strtolower(trim($locale));

        return $locale === 'de' ? ($this->textDe ?? $this->textEn) : ($this->textEn ?? $this->textDe);
    }

    /** True for an accounts payable/receivable warning (French insolvency proceedings). */
    public function hasWarning(): bool
    {
        return $this->warning !== null;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'event' => $this->event,
            'meaning' => $this->meaning,
            'action' => $this->action,
            'warning' => $this->warning,
            'severity' => $this->severity,
            'params' => $this->params,
            'source' => $this->source?->toArray(),
            'text' => ['en' => $this->textEn, 'de' => $this->textDe],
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
}
