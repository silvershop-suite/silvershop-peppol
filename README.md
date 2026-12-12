# SilverShop Peppol

Sends the invoices and credit memos of [silvershop-suite/invoicing](https://github.com/silvershop-suite/silvershop-invoicing)
through the **Peppol** network, as the e-invoices of
[silvershop-suite/e-invoice](https://github.com/silvershop-suite/silvershop-e-invoice) (Peppol BIS Billing 3.0).

Belgium requires structured e-invoices through Peppol between Belgian VAT-registered businesses since 1 January 2026: for a
Belgian shop, the PDF is not the legal invoice for a Belgian business customer. This module sends that e-invoice.

- **Provider-agnostic.** A shop has a contract with one Peppol access point provider. Its adapter implements
  `SilverShop\Peppol\AccessPoint\AccessPoint`: send a UBL document, look up whether a receiver is on Peppol and takes invoices
  and credit notes, and ask for the delivery. No adapter for a provider is included yet. Until there is one, the
  **file transmitter** writes the documents to a folder, for a manual upload in the provider's portal.
- **When.** Off by default. Settings → Shop → Peppol:
  - *Where the law of the country asks for it*: a document to a business with a VAT number of the shop's own country, when the
    country profile of invoicing has `domestic_business_einvoice` (Belgium from 2026-01-01).
  - *To every business customer on Peppol*: also other business customers, when the lookup finds them. One that isn't on Peppol
    is skipped, without a notice.
  - Staff can send any issued document with a customer's Peppol ID by hand: **Send through Peppol** on the document.
- **A queue.** A document is queued when it is issued, without any network (that may be in the middle of a payment). The queue
  looks the receiver up, sends, tries again after 5, 15, 60, 240, 720 and 1440 minutes, and asks for the delivery for 7 days.
- **What is sent stays as it was.** The XML is the e-invoice that e-invoice keeps for the document; its SHA-256 is recorded with
  the transmission when it is first sent, and checked before every try.
- **Status on the document**, a list under Peppol in the CMS, and a notice for staff when it fails: the log, an email (Settings →
  Shop → Peppol → Email when sending fails, else the admin email), and a message above Invoices and Credit memos.
- invoicing warns staff that a Belgian business document has to be an e-invoice. A document that goes through Peppol shows its
  status instead.

## Requirements

- silvershop-suite/e-invoice 1.0 and silvershop-suite/invoicing 1.6, Silverstripe CMS 6, PHP 8.3 or 8.4.
- silvershop-suite/vat-compliance for the customer's VAT number, from which the Peppol ID is made (Belgium: `0208` and the
  enterprise number; elsewhere the VAT number with the scheme of its country, see e-invoice).
- Optional: symbiote/silverstripe-queuedjobs, to run the queue as a job.

## Installation

```sh
composer require silvershop-suite/peppol
vendor/bin/sake db:build --flush
```

The module adds a table and two settings, so it needs a `dev/build`. Then run the queue every five minutes from cron:

```
*/5 * * * * cd /var/www/shop && vendor/bin/sake tasks:peppol-queue
```

or, with queuedjobs, queue `SilverShop\Peppol\Job\PeppolQueueJob` once: it queues itself again every five minutes, and a new
transmission wakes it up.

## An access point

```yaml
SilverStripe\Core\Injector\Injector:
  SilverShop\Peppol\AccessPoint\AccessPoint:
    class: App\Peppol\MyProviderAccessPoint
```

An adapter:

- `lookup(ParticipantId $receiver, DocumentType $type): LookupResult`: an SMP lookup through the provider. `null` when it can't
  tell.
- `send(SendRequest $request): SendResult`: sends `$request->xml` exactly as it is. Throw a `TransmissionException`: retryable for
  the network or a provider that is down, not retryable for a refusal.
- `status(string $messageId): StatusResult`: pending, delivered or failed, with the receipt or message level response.

The research for the first adapter is in the journal of the suite (REVIEW-peppol-providers-2026).

The file transmitter writes to `peppol-outbox` in the project; set another folder, outside the web root:

```yaml
SilverShop\Peppol\AccessPoint\FileTransmitter:
  folder: '/var/peppol-outbox'
```

## Credits

Built and maintained by **Remy Vaartjes** (<remy@xd.nl>) — part of the **SilverShop-Suite**.

## License

BSD-3-Clause. See [LICENSE](LICENSE).
