<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Taxora\Sdk\Enums\ComplianceTransactionState;
use Taxora\Sdk\Webhooks\ComplianceLedgerStateChangedEvent;
use Taxora\Sdk\Webhooks\ComplianceTransactionPaymentChangedEvent;
use Taxora\Sdk\Webhooks\ComplianceTransactionStateChangedEvent;
use Taxora\Sdk\Webhooks\WebhookEventType;
use Taxora\Sdk\Webhooks\WebhookSignature;

final class ComplianceWebhookEventsTest extends TestCase
{
    private const SECRET = 'whsec_test';
    private const NOW = 1700000000;

    public function testTransactionStateChangedFromSignedPayload(): void
    {
        $body = (string) json_encode([
            'id' => '6f1c2f9e-0000-4000-8000-000000000001',
            'event' => 'compliance.transaction.state_changed',
            'timestamp' => self::NOW,
            'data' => ['object' => [
                'id' => 88,
                'state' => 'submitted',
                'provider_state' => 'sent',
                'country' => 'no',
                'invoice_number' => 'NO-2026-0001',
            ]],
        ]);
        $header = WebhookSignature::generateHeader($body, self::SECRET, self::NOW);
        $event = WebhookSignature::constructEvent($body, $header, self::SECRET, now: self::NOW);

        self::assertSame(WebhookEventType::COMPLIANCE_TRANSACTION_STATE_CHANGED, WebhookEventType::tryFrom($event['event']));

        $changed = ComplianceTransactionStateChangedEvent::fromEvent($event);
        self::assertSame('6f1c2f9e-0000-4000-8000-000000000001', $changed->id);
        self::assertSame(self::NOW, $changed->timestamp);
        self::assertSame(88, $changed->transactionId);
        self::assertSame(ComplianceTransactionState::SUBMITTED, $changed->state);
        self::assertSame('sent', $changed->providerState);
        self::assertSame('no', $changed->country);
        self::assertSame('NO-2026-0001', $changed->invoiceNumber);
    }

    public function testTransactionStateChangedCarriesTheFullPayload(): void
    {
        $changed = ComplianceTransactionStateChangedEvent::fromEvent([
            'id' => 'evt-refused',
            'event' => 'compliance.transaction.state_changed',
            'timestamp' => self::NOW,
            'data' => ['object' => [
                'id' => 88,
                'invoice_number' => 'NO-2026-0001',
                'internal_reference' => 'ERP-4711',
                'country' => 'no',
                'state' => 'submitted',
                'previous_state' => 'submitted',
                'provider_state' => 'refused',
                'previous_provider_state' => 'accepted',
                'buyer_rejected' => true,
                'rejection_reason' => 'Wrong order number',
                'submission_error' => null,
                'delivery_check' => null,
            ]],
        ]);

        self::assertSame('ERP-4711', $changed->internalReference);
        self::assertSame(ComplianceTransactionState::SUBMITTED, $changed->previousState);
        self::assertSame('refused', $changed->providerState);
        self::assertSame('accepted', $changed->previousProviderState);
        self::assertTrue($changed->buyerRejected);
        self::assertTrue($changed->isBuyerRejected());
        self::assertFalse($changed->isNotRequired());
        self::assertSame('Wrong order number', $changed->rejectionReason);
        self::assertNull($changed->submissionError);
        self::assertNull($changed->deliveryCheck);
    }

    public function testTransactionStateChangedNotRequiredAndErrorFields(): void
    {
        $notRequired = ComplianceTransactionStateChangedEvent::fromEvent([
            'id' => 'evt-nr', 'event' => 'compliance.transaction.state_changed', 'timestamp' => self::NOW,
            'data' => ['object' => [
                'id' => 89, 'state' => 'not_required', 'previous_state' => 'pending', 'delivery_check' => 'not_reachable',
            ]],
        ]);
        self::assertTrue($notRequired->isNotRequired());
        self::assertSame(ComplianceTransactionState::PENDING, $notRequired->previousState);
        self::assertSame('not_reachable', $notRequired->deliveryCheck);

        $error = ComplianceTransactionStateChangedEvent::fromEvent([
            'id' => 'evt-err', 'event' => 'compliance.transaction.state_changed', 'timestamp' => self::NOW,
            'data' => ['object' => ['id' => 90, 'state' => 'error', 'submission_error' => 'Provider rejected the document']],
        ]);
        self::assertSame(ComplianceTransactionState::ERROR, $error->state);
        self::assertSame('Provider rejected the document', $error->submissionError);
    }

    public function testTransactionStateChangedToleratesOlderDeliveries(): void
    {
        $changed = ComplianceTransactionStateChangedEvent::fromEvent([
            'id' => 'evt-old', 'event' => 'compliance.transaction.state_changed', 'timestamp' => self::NOW,
            'data' => ['object' => ['id' => 88, 'state' => 'submitted', 'provider_state' => 'sent', 'country' => 'no', 'invoice_number' => 'NO-1']],
        ]);

        self::assertNull($changed->internalReference);
        self::assertNull($changed->previousState);
        self::assertNull($changed->previousProviderState);
        self::assertFalse($changed->buyerRejected);
        self::assertFalse($changed->isBuyerRejected());
        self::assertNull($changed->rejectionReason);
        self::assertNull($changed->submissionError);
        self::assertNull($changed->deliveryCheck);
    }

    public function testLedgerStateChanged(): void
    {
        $ledger = ComplianceLedgerStateChangedEvent::fromEvent([
            'id' => 'evt-ledger',
            'event' => 'compliance.ledger.state_changed',
            'timestamp' => self::NOW,
            'data' => ['object' => ['id' => 3, 'state' => 'registered', 'ledger_type' => 'transactions', 'ledger_date' => '2026-10-01']],
        ]);

        self::assertSame('evt-ledger', $ledger->id);
        self::assertSame(3, $ledger->ledgerId);
        self::assertSame('registered', $ledger->state);
        self::assertSame('transactions', $ledger->ledgerType);
        self::assertSame('2026-10-01', $ledger->ledgerDate);
    }

    public function testRejectsWrongEventTypeAndMissingObject(): void
    {
        try {
            ComplianceTransactionStateChangedEvent::fromEvent([
                'id' => 'x', 'event' => 'vat.validated', 'timestamp' => self::NOW, 'data' => ['object' => []],
            ]);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('compliance.transaction.state_changed', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        ComplianceLedgerStateChangedEvent::fromEvent([
            'id' => 'x', 'event' => 'compliance.ledger.state_changed', 'timestamp' => self::NOW, 'data' => [],
        ]);
    }

    public function testEventTypeCoversEveryBackendEvent(): void
    {
        self::assertSame([
            'vat.validated',
            'vat.state_changed',
            'compliance.ledger.state_changed',
            'compliance.transaction.state_changed',
            'compliance.transaction.payment_changed',
            'enrichment.completed',
            'enrichment.updated',
            'webhook.test',
        ], array_column(WebhookEventType::cases(), 'value'));
        self::assertNull(WebhookEventType::tryFrom('some.future_event'));
    }

    public function testTransactionPaymentChangedFromSignedPayload(): void
    {
        $body = (string) json_encode([
            'id' => 'evt-paid',
            'event' => 'compliance.transaction.payment_changed',
            'timestamp' => self::NOW,
            'data' => ['object' => [
                'id' => 88,
                'invoice_number' => 'NO-2026-0001',
                'internal_reference' => 'ERP-4711',
                'country' => 'no',
                'state' => 'submitted',
                'provider_state' => 'paid',
                'is_paid' => true,
                'paid_at' => '2026-12-10',
                'paid_source' => 'buyer',
            ]],
        ]);
        $header = WebhookSignature::generateHeader($body, self::SECRET, self::NOW);
        $event = WebhookSignature::constructEvent($body, $header, self::SECRET, now: self::NOW);

        self::assertSame(WebhookEventType::COMPLIANCE_TRANSACTION_PAYMENT_CHANGED, WebhookEventType::tryFrom($event['event']));

        $payment = ComplianceTransactionPaymentChangedEvent::fromEvent($event);
        self::assertSame(88, $payment->transactionId);
        self::assertTrue($payment->isPaid);
        self::assertSame('2026-12-10', $payment->paidAt);
        self::assertSame('buyer', $payment->paidSource);
        self::assertTrue($payment->isReportedByBuyer());
        self::assertSame(ComplianceTransactionState::SUBMITTED, $payment->state);
        self::assertSame('ERP-4711', $payment->internalReference);
        self::assertSame('paid', $payment->providerState);
    }

    public function testTransactionPaymentChangedUnmarked(): void
    {
        $payment = ComplianceTransactionPaymentChangedEvent::fromEvent([
            'id' => 'evt-unpaid',
            'event' => 'compliance.transaction.payment_changed',
            'timestamp' => self::NOW,
            'data' => ['object' => ['id' => 88, 'state' => 'submitted', 'is_paid' => false, 'paid_at' => null, 'paid_source' => null]],
        ]);
        self::assertFalse($payment->isPaid);
        self::assertNull($payment->paidAt);
        self::assertNull($payment->paidSource);
        self::assertFalse($payment->isReportedByBuyer());
    }

    public function testTransactionPaymentChangedRejectsOtherEvents(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ComplianceTransactionPaymentChangedEvent::fromEvent([
            'id' => 'evt-x',
            'event' => 'compliance.transaction.state_changed',
            'timestamp' => self::NOW,
            'data' => ['object' => ['id' => 88]],
        ]);
    }
}
