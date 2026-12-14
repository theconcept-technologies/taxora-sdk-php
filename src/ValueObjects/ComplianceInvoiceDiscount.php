<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

use InvalidArgumentException;

/**
 * A discount on the whole invoice (e-invoicing), e.g. "10 % on everything" or "100 NOK loyalty
 * discount". It goes into the e-invoice as a document allowance (EN 16931 BG-20) per tax rate:
 *
 * - without a tax rate it is split over the invoice's tax rates in proportion to their net amount
 *   (the rounding cent goes to the largest rate);
 * - with {@see self::$taxPercent} it reduces only that rate (it must be a rate the lines use).
 *
 * A percentage is taken of the net of all lines after their own discounts. Several discounts are
 * applied in the order given, each one reducing what the next one is split over. Needs discounts
 * to be enabled for your account; otherwise the API answers 422 with a message saying so.
 */
final readonly class ComplianceInvoiceDiscount
{
    private function __construct(
        public ?string $percent,
        public ?string $amount,
        public ?string $reason = null,
        public ?string $taxPercent = null,
        public ?string $taxCategory = null,
    ) {
        if ($reason !== null && strlen($reason) > 255) {
            throw new InvalidArgumentException('The discount reason must not exceed 255 characters.');
        }
        if ($taxPercent !== null && (!is_numeric($taxPercent) || (float) $taxPercent < 0 || (float) $taxPercent > 100)) {
            throw new InvalidArgumentException('The discount tax percent must be between 0 and 100.');
        }
        if ($taxCategory !== null && (trim($taxCategory) === '' || strlen($taxCategory) > 5)) {
            throw new InvalidArgumentException('The discount tax category must be a tax category code such as "S".');
        }
    }

    /** A percentage of the invoice net (above 0, at most 100). */
    public static function percent(
        float|int|string $percent,
        ?string $reason = null,
        float|int|string|null $taxPercent = null,
        ?string $taxCategory = null,
    ): self {
        if (!is_numeric($percent) || (float) $percent <= 0 || (float) $percent > 100) {
            throw new InvalidArgumentException('A discount percent must be above 0 and at most 100.');
        }

        return new self(self::decimal($percent), null, $reason, self::optional($taxPercent), self::category($taxCategory));
    }

    /** A fixed amount off the invoice, in the invoice currency (above 0). */
    public static function amount(
        float|int|string $amount,
        ?string $reason = null,
        float|int|string|null $taxPercent = null,
        ?string $taxCategory = null,
    ): self {
        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw new InvalidArgumentException('A discount amount must be above 0.');
        }

        return new self(null, self::decimal($amount), $reason, self::optional($taxPercent), self::category($taxCategory));
    }

    /**
     * Rebuild from the wire shape (one entry of `discounts`); null when it carries neither percent nor amount.
     *
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $reason = isset($data['reason']) && $data['reason'] !== '' ? (string) $data['reason'] : null;
        $taxPercent = is_numeric($data['tax_percent'] ?? null) ? $data['tax_percent'] : null;
        $taxCategory = isset($data['tax_category']) && $data['tax_category'] !== '' ? (string) $data['tax_category'] : null;
        if (is_numeric($data['percent'] ?? null)) {
            return self::percent($data['percent'], $reason, $taxPercent, $taxCategory);
        }
        if (is_numeric($data['amount'] ?? null)) {
            return self::amount($data['amount'], $reason, $taxPercent, $taxCategory);
        }

        return null;
    }

    /** @return array<string,float|string> */
    public function toArray(): array
    {
        return array_filter([
            'percent' => $this->percent !== null ? (float) $this->percent : null,
            'amount' => $this->amount !== null ? (float) $this->amount : null,
            'reason' => $this->reason,
            'tax_percent' => $this->taxPercent !== null ? (float) $this->taxPercent : null,
            'tax_category' => $this->taxCategory,
        ], static fn ($v) => $v !== null);
    }

    private static function decimal(float|int|string $value): string
    {
        return is_string($value) ? trim($value) : (string) $value;
    }

    private static function optional(float|int|string|null $value): ?string
    {
        return $value === null ? null : self::decimal($value);
    }

    private static function category(?string $category): ?string
    {
        return $category === null ? null : strtoupper(trim($category));
    }
}
