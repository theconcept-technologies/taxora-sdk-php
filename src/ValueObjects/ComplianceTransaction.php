<?php

declare(strict_types=1);

namespace Taxora\Sdk\ValueObjects;

use Taxora\Sdk\Enums\ComplianceDocumentType;
use Taxora\Sdk\Enums\ComplianceTransactionState;
use Taxora\Sdk\Enums\ComplianceTransactionType;

/**
 * A recorded compliance (e-reporting) transaction. Monetary values are kept as
 * decimal strings exactly as returned by the API to preserve precision.
 *
 * The trailing fields (buyer register id/address, document type, credit-note
 * reference, provider state, invoice lines) were added with e-invoicing
 * (Norway / Peppol) and default to null / [] when an older server omits them.
 * So do $documentUrl, $deliveryCheck and $invoicePdf (e-invoicing delivery),
 * and $internalReference / $pdfUrl / $buyerRejected / $rejectionReason / $eurEquivalent.
 */
final readonly class ComplianceTransaction
{
    /**
     * @param string|null $providerState latest provider-side delivery state (e.g. sent, accepted, refused, paid) — richer than $state for e-invoicing
     * @param list<array<string,mixed>> $invoiceLines the stored invoice lines in wire shape (invoice_lines_attributes / taxes_attributes)
     * @param string|null $documentUrl e-invoicing: where to download the legal e-invoice once it was sent (API-key auth) — see EReportingEndpoint::getTransactionDocument()
     * @param ComplianceDeliveryCheck|null $deliveryCheck e-invoicing: the Peppol directory answer when it held the invoice back (state not_required or pending)
     * @param ComplianceInvoicePdf|null $invoicePdf e-invoicing: the seller's own PDF sent along with the e-invoice
     * @param string|null $internalReference your own reference (order number, ERP id) for searching — never sent to the buyer or the tax authority
     * @param string|null $pdfUrl where to download the invoice as a readable PDF (the attached seller PDF or the provider's rendering of the e-invoice; API-key auth) — see EReportingEndpoint::getTransactionPdf(); null while none is available
     * @param bool $buyerRejected e-invoicing: the buyer refused the invoice (provider state refused) — correct it with a credit note
     * @param string|null $rejectionReason e-invoicing: the buyer's reason for the rejection, when given
     * @param list<ComplianceInvoiceDiscount> $discounts e-invoicing: the discounts on the whole invoice, in the order applied (line discounts are in $invoiceLines)
     * @param string|null $roundingAmount e-invoicing: the rounding amount on the e-invoice (BT-114, e.g. "0.48"), included in $total; null without one
     * @param string|null $roundingAmountSource "request" (you sent it) or "auto" (balanced automatically for the enrollment)
     * @param ComplianceEurEquivalent|null $eurEquivalent non-EUR invoices: the amounts in EUR at the ECB reference rate of the invoice date; null for EUR invoices or when no rate is known
     */
    public function __construct(
        public int $id,
        public ?int $companyId,
        public ?int $complianceEnrollmentId,
        public ?string $country,
        public ?string $regime,
        public ComplianceTransactionType $transactionType,
        public ?string $transactionTypeLabel,
        public ComplianceTransactionState $state,
        public ?string $stateLabel,
        public ?string $invoiceNumber,
        public ?string $invoiceDate,
        public ?string $dueDate,
        public ?string $currency,
        public string $subtotal,
        public string $taxAmount,
        public string $total,
        public ?string $counterpartyName,
        public ?string $counterpartyCountry,
        public ?string $counterpartyVatNumber,
        public bool $isPaid,
        public ?string $paidAt,
        public ?string $providerInvoiceId,
        public ?string $submissionError,
        public ?string $reportedAt,
        public ?ComplianceTaxReport $taxReport,
        public ?string $createdAt,
        public ?string $updatedAt,
        public ?string $counterpartyRegisterId = null,
        public ?string $counterpartyAddress = null,
        public ?string $counterpartyCity = null,
        public ?string $counterpartyPostalcode = null,
        public ?string $counterpartyEmail = null,
        public ?string $buyerReference = null,
        public ?ComplianceDocumentType $documentType = null,
        public ?string $amendedNumber = null,
        public ?string $amendedDate = null,
        public ?string $providerState = null,
        public array $invoiceLines = [],
        public ?string $documentUrl = null,
        public ?ComplianceDeliveryCheck $deliveryCheck = null,
        public ?ComplianceInvoicePdf $invoicePdf = null,
        public ?string $internalReference = null,
        public ?string $pdfUrl = null,
        public bool $buyerRejected = false,
        public ?string $rejectionReason = null,
        public ?ComplianceEurEquivalent $eurEquivalent = null,
        public array $discounts = [],
        public ?string $roundingAmount = null,
        public ?string $roundingAmountSource = null,
    ) {
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (int) ($data['id'] ?? 0),
            companyId: isset($data['company_id']) ? (int) $data['company_id'] : null,
            complianceEnrollmentId: isset($data['compliance_enrollment_id']) ? (int) $data['compliance_enrollment_id'] : null,
            country: isset($data['country']) ? (string) $data['country'] : null,
            regime: isset($data['regime']) ? (string) $data['regime'] : null,
            transactionType: ComplianceTransactionType::fromValue($data['transaction_type'] ?? 'unknown'),
            transactionTypeLabel: isset($data['transaction_type_label']) ? (string) $data['transaction_type_label'] : null,
            state: ComplianceTransactionState::fromValue($data['state'] ?? 'unknown'),
            stateLabel: isset($data['state_label']) ? (string) $data['state_label'] : null,
            invoiceNumber: isset($data['invoice_number']) ? (string) $data['invoice_number'] : null,
            invoiceDate: isset($data['invoice_date']) ? (string) $data['invoice_date'] : null,
            dueDate: isset($data['due_date']) ? (string) $data['due_date'] : null,
            currency: isset($data['currency']) ? (string) $data['currency'] : null,
            subtotal: (string) ($data['subtotal'] ?? '0'),
            taxAmount: (string) ($data['tax_amount'] ?? '0'),
            total: (string) ($data['total'] ?? '0'),
            counterpartyName: isset($data['counterparty_name']) ? (string) $data['counterparty_name'] : null,
            counterpartyCountry: isset($data['counterparty_country']) ? (string) $data['counterparty_country'] : null,
            counterpartyVatNumber: isset($data['counterparty_vat_number']) ? (string) $data['counterparty_vat_number'] : null,
            isPaid: (bool) ($data['is_paid'] ?? false),
            paidAt: isset($data['paid_at']) ? (string) $data['paid_at'] : null,
            providerInvoiceId: isset($data['provider_invoice_id']) ? (string) $data['provider_invoice_id'] : null,
            submissionError: isset($data['submission_error']) ? (string) $data['submission_error'] : null,
            reportedAt: isset($data['reported_at']) ? (string) $data['reported_at'] : null,
            taxReport: is_array($data['tax_report'] ?? null) ? ComplianceTaxReport::fromArray($data['tax_report']) : null,
            createdAt: isset($data['created_at']) ? (string) $data['created_at'] : null,
            updatedAt: isset($data['updated_at']) ? (string) $data['updated_at'] : null,
            counterpartyRegisterId: isset($data['counterparty_register_id']) ? (string) $data['counterparty_register_id'] : null,
            counterpartyAddress: isset($data['counterparty_address']) ? (string) $data['counterparty_address'] : null,
            counterpartyCity: isset($data['counterparty_city']) ? (string) $data['counterparty_city'] : null,
            counterpartyPostalcode: isset($data['counterparty_postalcode']) ? (string) $data['counterparty_postalcode'] : null,
            counterpartyEmail: isset($data['counterparty_email']) ? (string) $data['counterparty_email'] : null,
            buyerReference: isset($data['buyer_reference']) ? (string) $data['buyer_reference'] : null,
            documentType: isset($data['document_type']) ? ComplianceDocumentType::fromValue($data['document_type']) : null,
            amendedNumber: isset($data['amended_number']) ? (string) $data['amended_number'] : null,
            amendedDate: isset($data['amended_date']) ? (string) $data['amended_date'] : null,
            providerState: isset($data['provider_state']) ? (string) $data['provider_state'] : null,
            invoiceLines: self::invoiceLinesOf($data),
            documentUrl: isset($data['document_url']) && $data['document_url'] !== '' ? (string) $data['document_url'] : null,
            deliveryCheck: is_array($data['delivery_check'] ?? null) ? ComplianceDeliveryCheck::fromArray($data['delivery_check']) : null,
            invoicePdf: is_array($data['invoice_pdf'] ?? null) ? ComplianceInvoicePdf::fromArray($data['invoice_pdf']) : null,
            internalReference: isset($data['internal_reference']) ? (string) $data['internal_reference'] : null,
            pdfUrl: isset($data['pdf_url']) && $data['pdf_url'] !== '' ? (string) $data['pdf_url'] : null,
            buyerRejected: (bool) ($data['buyer_rejected'] ?? false),
            rejectionReason: isset($data['rejection_reason']) ? (string) $data['rejection_reason'] : null,
            eurEquivalent: is_array($data['eur_equivalent'] ?? null) ? ComplianceEurEquivalent::fromArray($data['eur_equivalent']) : null,
            discounts: self::discountsOf($data),
            roundingAmount: isset($data['rounding_amount']) ? (string) $data['rounding_amount'] : null,
            roundingAmountSource: isset($data['rounding_amount_source']) ? (string) $data['rounding_amount_source'] : null,
        );
    }

    /** The transaction is a credit note correcting an earlier invoice. */
    public function isCreditNote(): bool
    {
        return $this->documentType === ComplianceDocumentType::CREDIT_NOTE;
    }

    /** E-invoicing: the legal e-invoice can be downloaded (getTransactionDocument()). */
    public function hasDocument(): bool
    {
        return $this->documentUrl !== null;
    }

    /** The invoice can be downloaded as a readable PDF (getTransactionPdf()). */
    public function hasPdf(): bool
    {
        return $this->pdfUrl !== null;
    }

    /** E-invoicing: the buyer is not on the e-invoicing network, so no e-invoice was sent or billed. */
    public function isNotRequired(): bool
    {
        return $this->state === ComplianceTransactionState::NOT_REQUIRED;
    }

    /**
     * @param array<string,mixed> $data
     * @return list<ComplianceInvoiceDiscount>
     */
    private static function discountsOf(array $data): array
    {
        $result = [];
        foreach ((array) ($data['discounts'] ?? []) as $discount) {
            if (is_array($discount)) {
                /** @var array<string,mixed> $discount */
                $parsed = ComplianceInvoiceDiscount::fromArray($discount);
                if ($parsed !== null) {
                    $result[] = $parsed;
                }
            }
        }

        return $result;
    }

    /**
     * provider_payload.invoice.invoice_lines_attributes, keeping only well-formed rows.
     *
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private static function invoiceLinesOf(array $data): array
    {
        $payload = $data['provider_payload'] ?? null;
        $invoice = is_array($payload) ? ($payload['invoice'] ?? null) : null;
        $lines = is_array($invoice) ? ($invoice['invoice_lines_attributes'] ?? null) : null;

        if (!is_array($lines)) {
            return [];
        }

        $result = [];
        foreach ($lines as $line) {
            if (is_array($line)) {
                /** @var array<string,mixed> $line */
                $result[] = $line;
            }
        }

        return $result;
    }
}
