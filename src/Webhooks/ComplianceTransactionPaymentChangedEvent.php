<?php

declare(strict_types=1);

namespace Taxora\Sdk\Webhooks;

use Taxora\Sdk\Enums\ComplianceTransactionState;

/**
 * Typed `compliance.transaction.payment_changed` webhook event. Sent when a sent e-invoice
 * becomes paid or unpaid: the buyer reported the payment over Peppol (`paidSource` "buyer"),
 * or someone marked / unmarked it in Taxora (`paidSource` "manual"). Opt-in: only endpoints
 * that subscribe to this event get it. Never for French DGFiP e-reporting transactions.
 *
 * ```php
 * $event = WebhookSignature::constructEvent($rawBody, $header, $secret);
 * if ($event['event'] === WebhookEventType::COMPLIANCE_TRANSACTION_PAYMENT_CHANGED->value) {
 *     $payment = ComplianceTransactionPaymentChangedEvent::fromEvent($event);
 *     $payment->transactionId; $payment->isPaid; $payment->paidAt; $payment->paidSource;
 * }
 * ```
 */
final readonly class ComplianceTransactionPaymentChangedEvent
{
    /**
     * @param string $id delivery UUID (= Taxora-Webhook-Id header), stable across retries — dedupe on it
     * @param int $timestamp unix seconds when the event was created
     * @param bool $isPaid the invoice is paid now (false: a manual mark was taken back)
     * @param string|null $paidAt payment date, Y-m-d (null when unpaid)
     * @param string|null $paidSource "buyer" (reported over Peppol) or "manual" (marked in Taxora); null when unpaid
     * @param string|null $country lowercase ISO 3166-1 alpha-2 code, e.g. "no"
     * @param string|null $internalReference your own reference of the transaction
     * @param string|null $providerState provider-side document state (e.g. accepted, paid)
     */
    public function __construct(
        public string $id,
        public int $timestamp,
        public int $transactionId,
        public bool $isPaid,
        public ?string $paidAt,
        public ?string $paidSource,
        public ComplianceTransactionState $state,
        public ?string $country = null,
        public ?string $invoiceNumber = null,
        public ?string $internalReference = null,
        public ?string $providerState = null,
    ) {
    }

    /**
     * @param array{id: string, event: string, timestamp: int, data: array<string, mixed>} $event as returned by WebhookSignature::constructEvent()
     */
    public static function fromEvent(array $event): self
    {
        $object = WebhookEventObject::of($event, WebhookEventType::COMPLIANCE_TRANSACTION_PAYMENT_CHANGED);

        return new self(
            id: $event['id'],
            timestamp: $event['timestamp'],
            transactionId: (int) ($object['id'] ?? 0),
            isPaid: (bool) ($object['is_paid'] ?? false),
            paidAt: isset($object['paid_at']) ? (string) $object['paid_at'] : null,
            paidSource: isset($object['paid_source']) ? (string) $object['paid_source'] : null,
            state: ComplianceTransactionState::fromValue($object['state'] ?? null),
            country: isset($object['country']) ? (string) $object['country'] : null,
            invoiceNumber: isset($object['invoice_number']) ? (string) $object['invoice_number'] : null,
            internalReference: isset($object['internal_reference']) ? (string) $object['internal_reference'] : null,
            providerState: isset($object['provider_state']) ? (string) $object['provider_state'] : null,
        );
    }

    /** The buyer reported the payment over Peppol (not a manual mark). */
    public function isReportedByBuyer(): bool
    {
        return $this->paidSource === 'buyer';
    }
}
