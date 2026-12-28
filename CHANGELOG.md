# Changelog

Release notes for earlier versions are on the GitHub releases page.

## [Unreleased]

## [1.25.0] - 2026-12-28

Payment services by name (needs Taxora API 1.326.0). Existing calls work as before.

- `createTransaction()` / `updateTransaction()`: `paymentMethod` also takes the name of a payment service as Stripe
  and Adyen spell it (`klarna`, `paypal`, `vipps`, `apple_pay`, `ideal`, `card` …), without `paymentMethodText`. The
  invoice gets `online_payment` with the service's name; a text you send wins.
- An unknown `paymentMethod` string is no longer refused in the SDK but by the API (422, `ValidationException`),
  because the API knows the list of names.

## [1.24.0] - 2026-12-27

Contact on your e-invoices (UBL cac:Contact, Norway; needs Taxora API 1.324.0 and the feature enabled for
the account). Nothing changes for existing calls.

- `updateEnrollmentSettings($id, invoiceContact: ['email' => 'post@acme.no', 'phone' => '+47 22 12 34 56'])`:
  changes the contact on invoices sent from then on. Only the fields you give change; `null` removes phone
  or contact person.
- `ComplianceEnrollment::$invoiceContact` (`ComplianceInvoiceContact`) shows it; `null` when it cannot be changed.
- `updateEnrollmentSettings()`: `roundingAutoBalance` is now optional, give at least one setting.

## [1.23.0] - 2026-12-15

Rounding amount on e-invoices (EN 16931 BT-114, needs rounding enabled for the account; the field is
ignored otherwise). Nothing changes for invoices without a rounding amount.

- `createTransaction()` / `updateTransaction()` take `roundingAmount` (at most ±0.99, two decimals; sent
  as `rounding_amount`; `0` on update removes it). `total` is then subtotal + tax + roundingAmount.
- `updateEnrollmentSettings($id, roundingAutoBalance: true)`: Taxora balances differences of up to ±0.99
  between the total and lines + VAT itself (`PATCH /compliance/enrollments/{id}/settings`).
- `ComplianceEnrollment::$invoiceRounding` / `$roundingAutoBalance`;
  `ComplianceTransaction::$roundingAmount` / `$roundingAmountSource` (`request` or `auto`).
- `createCreditNote()` takes over the rounding amount on a full credit.

## [1.22.0] - 2026-12-14

Discounts on e-invoices, per line and on the whole invoice (needs discounts enabled for the account;
the API answers 422 otherwise). Nothing changes for invoices without discounts.

- `ComplianceLineDiscount::percent()` / `::amount()` as the new optional `discount` of
  `ComplianceInvoiceLine` (sent as `invoice_lines_attributes[].discount`).
- `ComplianceInvoiceDiscount::percent()` / `::amount()` with optional `taxPercent` / `taxCategory`;
  `createTransaction()` / `updateTransaction()` take `discounts` (sent as `discounts`; `[]` on update
  removes them).
- `ComplianceInvoiceTotals::fromLines($lines, discounts: ...)` computes the amounts after all
  discounts exactly as the API does (VAT per tax rate on the reduced base).
- `ComplianceTransaction::$discounts`; `createCreditNote()` takes over line and invoice discounts on a
  full credit.

## 1.21.0

- New webhook event `compliance.transaction.payment_changed`
  (`WebhookEventType::COMPLIANCE_TRANSACTION_PAYMENT_CHANGED`) with the typed
  `ComplianceTransactionPaymentChangedEvent` (`isPaid`, `paidAt`, `paidSource` `buyer` | `manual`,
  `isReportedByBuyer()`). Opt-in: subscribe your endpoint to it. Fires when a sent e-invoice becomes
  paid (buyer's Peppol payment report or marked paid in Taxora) or a manual mark is taken back.
- `Version::SDK` is 1.21.0.

## 1.20.0

Norway: state the VAT in NOK at your own exchange rate. Needs no new API version (the API has
accepted the field since 1.84.0).

- `createTransaction()` / `updateTransaction()` take `taxAmountInTaxCurrency` (Norway): the VAT in
  NOK at your own exchange rate for an invoice in another currency, sent as
  `tax_amount_in_tax_currency` (two decimals). Without it Taxora keeps converting the VAT at the
  ECB reference rate of the invoice date. Ignored for invoices in NOK. The API has accepted the
  field since 1.84.0, so this release needs no new API version.
- If no ECB rate is available within 10 days before the invoice date, `createTransaction()` throws a
  `ValidationException` (422) but the transaction is stored as `pending`; it is not retried
  automatically — add your NOK amount with `updateTransaction()` and call `submitTransaction()`.
- `Version::SDK` is 1.20.0.

## 1.19.0

France results that rest only on the DGFiP list. **Requires API version 1.230.0** — do not
release before that API version is live.

- `VatResource::$pending_vies_confirmation` (`bool`, default `false`, also in `toArray()`):
  `true` when FinanzOnline and VIES were unavailable and a French VAT number was checked against
  the DGFiP list of active intra-EU VAT numbers. `provider_valid` then carries the DGFiP verdict
  (listed = `true`). VIES is asked again automatically; once it answers, the next result has
  `pending_vies_confirmation = false`.
- `eReporting()->getEnrollmentForCountry($country, $service = null)`:
  `GET /v1/compliance/enrollments/country/{country}` returns the enrollment to send transactions
  with for one country (a ready one first, then the newest), or `null` when the company has none
  in this environment. Enrollment ids differ between sandbox and live, so look the id up in each
  environment instead of hard-coding it. A country with both e-invoicing and e-reporting needs
  `$service`; without it the API answers 409 (`HttpException`, code `service_required`).
  **Requires API version 1.231.0.**
- `eReporting()->listEnrollments()` takes `country` and `service` filters (API 1.231.0).
- `Version::SDK` is 1.19.0.

## 1.18.0

Not published on its own; these changes ship with 1.19.0.

Register facts (Spain: BORME, France: BODACC). **Requires API version 1.135.0** — do not
release before that API version is live.

- `vat()->registerFacts($uuid, fetch: false, refresh: false)`: `GET /v1/vat/history/{uuid}/register-facts`
  as `VatRegisterFacts` — what the official commercial register says about a checked company
  (struck off, merged, sold, insolvency proceedings, newly registered, renamed, moved), with
  `note` and the `announcements` timeline. Without `fetch` only a cached result is returned
  (`not_checked` when there is none); `refresh: true` retries after a register `error` and
  implies `fetch`. Status as the new `RegisterFactsStatus` enum (`found`, `empty`, `error`,
  `not_checked`, `unavailable`; unknown values map to `UNKNOWN`).
- `SmartEnrichmentResource::$registerFacts` (`RegisterFacts`) and `$registerNote`
  (`RegisterNote`: `event`, `meaning`, `action`, `warning`, `severity`, `params`, `source`,
  `textEn` / `textDe`, `text($locale)`, `hasWarning()`), also in `toArray()`.
- `smartEnrichment()->export(..., locale: 'en'|'de')`: language of the new `registerNote` CSV
  column (next to `registerSourceUrl`); an unknown locale is refused before the request.
- `Version::SDK` is 1.18.0.

## 1.17.0

Germany: XRechnung needs the seller contact.

- `createGermanyEnrollment()` takes `contactPerson` and `phone`. They are the seller contact
  printed on every XRechnung (BT-41/42), which is always used for public buyers. **The API now
  requires both for Germany** and answers 422 without them.
- `createGermanyEnrollment()` takes an optional `iban` (+ `bic`). Every German invoice without its
  own payment method then goes out as SEPA credit transfer (58) to that account. Without it, an
  XRechnung needs `paymentMethod` on each invoice.
- New enum `ComplianceInvoicePaymentMeans` for `paymentMethod` on `createTransaction()` /
  `updateTransaction()`: `SEPA_CREDIT_TRANSFER`, `CREDIT_TRANSFER`, `SEPA_DIRECT_DEBIT`,
  `DIRECT_DEBIT`, `CREDIT_CARD`, `DEBIT_CARD`, `ONLINE_PAYMENT` (PayPal, Klarna, …), `CASH`,
  `CHEQUE`, `OTHER`. `ONLINE_PAYMENT` and `OTHER` need `paymentMethodText` (e.g. "PayPal").
  Older integer ids still work.
- New `paidAmount` on `createTransaction()` / `updateTransaction()`: for orders already paid at
  checkout. The e-invoice shows the amount as prepaid and nothing as due.

## 1.16.0

France enrollment: VAT regime and switching from another platform.

- `createEnrollment()`: new `vatRegime` (`EReportingEndpoint::VAT_REGIMES`:
  `reel_normal_mensuel`, `reel_normal_trimestriel`, `simplifie`, `franchise_en_base`).
  The API now requires it for France and answers 422 without it. Most foreign companies
  with a French VAT number file monthly: `reel_normal_mensuel`.
- `createEnrollment()`: new `migrationCode` for a company already registered with another
  approved platform (PA). Pass the one-time code that platform issued; it is used once
  and never returned.

## 1.15.0

E-invoicing for Germany and nine Peppol countries.

- `createGermanyEnrollment()`: Germany e-invoicing (EN 16931, ZUGFeRD / XRechnung 3.0);
  the VAT number (DE + 9 digits) is checked before any request.
- `createPeppolEnrollment()`: e-invoicing over Peppol BIS 3.0 for BE, NL, AT, IE, DK, SE,
  FI, EE and GB (`EReportingEndpoint::PEPPOL_COUNTRIES`), with the company's Peppol id
  (`peppolId`, "scheme:value" or the bare value under the country's usual scheme) and
  optional `reception`.
- `createTransaction()` / `updateTransaction()` / `createCreditNote()`: new Germany-only
  `eInvoiceFormat` (`ComplianceEInvoiceFormat`: `zugferd` default, `xrechnung`) and
  `delivery` (`ComplianceInvoiceDelivery`: `email` default, `download`). Refused for a
  buyer outside Germany. For Peppol countries the buyer's Peppol id goes into
  `counterpartyRegisterId`.
- New `Taxora\Sdk\Support\PeppolId` (`DEFAULT_SCHEMES`, `parse()`, `format()`,
  `isValid()`), mirroring the server's Peppol id parsing.
- `createEnrollment()` now points DE and the Peppol countries to their own methods.
- `Version::SDK` is 1.15.0 (the constant had stayed at 1.13.0 for the v1.14.0 tag).
