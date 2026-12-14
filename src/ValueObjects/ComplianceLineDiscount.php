<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

use InvalidArgumentException;

/**
 * A discount on one invoice line (e-invoicing): a percentage of quantity × price or a fixed amount.
 * It goes into the e-invoice as a line allowance (EN 16931 BG-27), so the buyer sees the discount
 * instead of a negative line. Needs discounts to be enabled for your account; otherwise the API
 * answers 422 with a message saying so.
 *
 *   new ComplianceInvoiceLine('Calendar', 10, 15, [ComplianceLineTax::rate(25)],
 *       discount: ComplianceLineDiscount::percent(10));
 */
final readonly class ComplianceLineDiscount
{
    private function __construct(
        public ?string $percent,
        public ?string $amount,
        public ?string $reason = null,
    ) {
        if ($reason !== null && strlen($reason) > 255) {
            throw new InvalidArgumentException('The discount reason must not exceed 255 characters.');
        }
    }

    /** A percentage of the line (above 0, at most 100). */
    public static function percent(float|int|string $percent, ?string $reason = null): self
    {
        if (!is_numeric($percent) || (float) $percent <= 0 || (float) $percent > 100) {
            throw new InvalidArgumentException('A discount percent must be above 0 and at most 100.');
        }

        return new self(self::decimal($percent), null, $reason);
    }

    /** A fixed amount off the line, in the invoice currency (above 0, at most the line). */
    public static function amount(float|int|string $amount, ?string $reason = null): self
    {
        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw new InvalidArgumentException('A discount amount must be above 0.');
        }

        return new self(null, self::decimal($amount), $reason);
    }

    /**
     * Rebuild from the wire shape ({percent|amount, reason}); null when it carries neither.
     *
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $reason = isset($data['reason']) && $data['reason'] !== '' ? (string) $data['reason'] : null;
        if (is_numeric($data['percent'] ?? null)) {
            return self::percent($data['percent'], $reason);
        }
        if (is_numeric($data['amount'] ?? null)) {
            return self::amount($data['amount'], $reason);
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
        ], static fn ($v) => $v !== null);
    }

    private static function decimal(float|int|string $value): string
    {
        return is_string($value) ? trim($value) : (string) $value;
    }
}
