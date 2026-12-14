<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

/**
 * Subtotal, VAT and total of invoice lines, computed the way the e-invoice is built: every line is
 * quantity × price rounded to cents, VAT per line at the rates of its taxes. Use it so the header
 * amounts of {@see \Taxora\Sdk\Endpoints\EReportingEndpoint::createTransaction()} always match the
 * lines (the API refuses an e-invoice whose amounts disagree with its lines).
 *
 *   $totals = ComplianceInvoiceTotals::fromLines($lines);
 *   $client->eReporting()->createTransaction(..., subtotal: $totals->subtotal,
 *       taxAmount: $totals->taxAmount, total: $totals->total, invoiceLines: $lines);
 *
 * With discounts (line discounts on the lines, invoice discounts as $discounts) the amounts are
 * computed as Taxora sends them: the net after all discounts, VAT per tax rate on the reduced
 * base, rounded once per rate.
 */
final readonly class ComplianceInvoiceTotals
{
    /**
     * @param string $subtotal sum of the line net amounts, 2 decimals
     * @param string $taxAmount sum of the line VAT amounts, 2 decimals
     * @param string $total subtotal + tax, 2 decimals
     * @param string $roundingDifference expected total minus computed total (0.00 when no expected total was given)
     */
    public function __construct(
        public string $subtotal,
        public string $taxAmount,
        public string $total,
        public string $roundingDifference = '0.00',
    ) {
    }

    /**
     * @param list<ComplianceInvoiceLine> $lines
     * @param float|int|string|null $expectedTotal the total your own system shows the buyer. The totals always follow the
     *                                             lines (the e-invoice is built from them); this only checks that your total
     *                                             is within rounding distance and reports the difference in cents.
     * @param float $tolerance largest accepted difference to the expected total
     * @param list<ComplianceInvoiceDiscount> $discounts discounts on the whole invoice, in the order you send them
     */
    public static function fromLines(
        array $lines,
        float|int|string|null $expectedTotal = null,
        float $tolerance = 0.05,
        array $discounts = [],
    ): self {
        $hasDiscounts = $discounts !== [];
        foreach ($lines as $line) {
            $hasDiscounts = $hasDiscounts || $line->discount !== null;
        }
        if ($hasDiscounts) {
            [$net, $tax] = self::discounted($lines, $discounts);

            return self::finish($net, $tax, $expectedTotal, $tolerance);
        }

        $net = 0.0;
        $tax = 0.0;
        foreach ($lines as $line) {
            $lineNet = round((float) $line->quantity * (float) $line->price, 2);
            $percent = 0.0;
            foreach ($line->taxes as $lineTax) {
                $percent += (float) $lineTax->percent;
            }
            $net += $lineNet;
            $tax += round($lineNet * $percent / 100.0, 2);
        }

        return self::finish(round($net, 2), round($tax, 2), $expectedTotal, $tolerance);
    }

    private static function finish(float $net, float $tax, float|int|string|null $expectedTotal, float $tolerance): self
    {
        $total = round($net + $tax, 2);
        $difference = 0.0;
        if ($expectedTotal !== null) {
            if (!is_numeric($expectedTotal)) {
                throw new \InvalidArgumentException('The expected total must be numeric.');
            }
            $difference = round((float) $expectedTotal - $total, 2);
            if (abs($difference) > $tolerance) {
                throw new \InvalidArgumentException(sprintf(
                    'The expected total %s differs from the invoice lines (%s) by %s, more than the rounding tolerance of %s. Check quantities, prices and tax rates.',
                    number_format((float) $expectedTotal, 2, '.', ''),
                    number_format($total, 2, '.', ''),
                    number_format($difference, 2, '.', ''),
                    number_format($tolerance, 2, '.', ''),
                ));
            }
        }

        return new self(
            number_format($net, 2, '.', ''),
            number_format($tax, 2, '.', ''),
            number_format($total, 2, '.', ''),
            number_format($difference, 2, '.', ''),
        );
    }

    /**
     * Net and VAT with discounts, in whole cents, exactly as the API computes them.
     *
     * @param list<ComplianceInvoiceLine> $lines
     * @param list<ComplianceInvoiceDiscount> $discounts
     * @return array{0: float, 1: float}
     */
    private static function discounted(array $lines, array $discounts): array
    {
        /** @var array<string, array{base: int, percent: float, category: string}> $groups */
        $groups = [];
        $net = 0;
        foreach ($lines as $index => $line) {
            $gross = self::cents(round((float) $line->quantity * (float) $line->price, 2));
            $lineNet = $gross;
            if ($line->discount !== null) {
                if ($gross <= 0) {
                    throw new \InvalidArgumentException(sprintf('Line %d: a discount needs a line with a positive amount (quantity × price).', $index + 1));
                }
                $off = $line->discount->percent !== null
                    ? self::percentOf($gross, (float) $line->discount->percent)
                    : self::cents((float) $line->discount->amount);
                if ($off > $gross) {
                    throw new \InvalidArgumentException(sprintf('Line %d: the discount is higher than the line amount.', $index + 1));
                }
                $lineNet = $gross - $off;
            }
            $net += $lineNet;
            foreach ($line->taxes as $tax) {
                $key = $tax->category . '|' . number_format((float) $tax->percent, 4, '.', '');
                $groups[$key] ??= ['base' => 0, 'percent' => (float) $tax->percent, 'category' => $tax->category];
                $groups[$key]['base'] += $lineNet;
            }
        }

        $off = 0;
        foreach ($discounts as $d => $discount) {
            if (!$discount instanceof ComplianceInvoiceDiscount) {
                throw new \InvalidArgumentException(sprintf('discounts[%d] must be a %s instance.', $d, ComplianceInvoiceDiscount::class));
            }
            $amount = $discount->percent !== null
                ? self::percentOf($net, (float) $discount->percent)
                : self::cents((float) $discount->amount);

            if ($discount->taxPercent !== null) {
                $matches = array_keys(array_filter(
                    $groups,
                    static fn (array $g): bool => $g['percent'] === (float) $discount->taxPercent
                        && ($discount->taxCategory === null || $g['category'] === $discount->taxCategory),
                ));
                if (count($matches) !== 1) {
                    throw new \InvalidArgumentException(sprintf('discounts[%d]: no invoice line has the tax rate %s %%.', $d, $discount->taxPercent));
                }
                if ($amount > $groups[$matches[0]]['base']) {
                    throw new \InvalidArgumentException(sprintf('discounts[%d] is higher than what is left at this tax rate.', $d));
                }
                $groups[$matches[0]]['base'] -= $amount;
                $off += $amount;

                continue;
            }

            $positive = array_filter($groups, static fn (array $g): bool => $g['base'] > 0);
            $splitBase = array_sum(array_column($positive, 'base'));
            if ($splitBase <= 0 || $amount > $splitBase) {
                throw new \InvalidArgumentException(sprintf('discounts[%d] is higher than the invoice net left.', $d));
            }
            $shares = [];
            $largest = (string) array_key_first($positive);
            foreach ($positive as $key => $g) {
                $shares[$key] = (int) round((float) ($amount * $g['base']) / (float) $splitBase);
                if ($g['base'] > $positive[$largest]['base']) {
                    $largest = $key;
                }
            }
            $shares[$largest] += $amount - array_sum($shares);
            foreach ($shares as $key => $share) {
                $groups[$key]['base'] -= $share;
            }
            $off += $amount;
        }

        $tax = 0;
        foreach ($groups as $g) {
            $tax += (int) round((float) $g['base'] * $g['percent'] / 100.0);
        }

        return [($net - $off) / 100, $tax / 100];
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100.0);
    }

    private static function percentOf(int $cents, float $percent): int
    {
        return (int) round((float) $cents * $percent / 100.0);
    }
}
