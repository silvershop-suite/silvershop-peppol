<?php

namespace SilverShop\Peppol;

use Psr\Log\LoggerInterface;
use SilverShop\EInvoice\Build\Identifiers;
use SilverShop\EInvoice\Build\PartyBuilder;
use SilverShop\EInvoice\EInvoiceService;
use SilverShop\EInvoice\NotAvailableException;
use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Peppol\AccessPoint\AccessPoint;
use SilverShop\Peppol\AccessPoint\DocumentType;
use SilverShop\Peppol\AccessPoint\ParticipantId;
use SilverShop\Peppol\AccessPoint\SendRequest;
use SilverShop\Peppol\AccessPoint\StatusResult;
use SilverShop\Peppol\AccessPoint\TransmissionException;
use SilverShop\Peppol\Model\PeppolTransmission;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\SiteConfig\SiteConfig;
use Throwable;

/**
 * Sends invoices and credit memos through Peppol, with the e-invoice of silvershop-suite/e-invoice:
 *
 * - **which**: Settings → Shop → Peppol. Off by default. "Where the law asks for it": a document to a business with a VAT number
 *   of the shop's own country, when the country profile has `domestic_business_einvoice` (Belgium since 2026). "Every business
 *   customer on Peppol": also the others, when the lookup finds them.
 * - **when**: a document is queued when it is issued, without any network (it may be in the middle of a payment). The queue
 *   ({@link Task\PeppolQueueTask}, or the job of symbiote/silverstripe-queuedjobs) looks the receiver up, sends, tries again with
 *   a growing wait, and asks for the delivery.
 * - **what**: the kept e-invoice, Peppol BIS Billing 3.0, whose SHA-256 is recorded with the transmission the first time.
 */
class PeppolService
{
    use Configurable;
    use Injectable;

    public const MODE_OFF = 'off';

    public const MODE_REQUIRED = 'required';

    public const MODE_BUSINESS = 'business';

    /**
     * The e-invoice syntax that Peppol carries.
     */
    private static string $syntax = 'peppol-bis-3';

    /**
     * Minutes to wait after each failed try; after the last one it has failed.
     *
     * @var list<int>
     */
    private static array $retry_minutes = [5, 15, 60, 240, 720, 1440];

    /**
     * How often to ask for the delivery of a sent document (minutes), and for how many days.
     */
    private static int $status_minutes = 30;

    private static int $status_days = 7;

    public function accessPoint(): AccessPoint
    {
        return Injector::inst()->get(AccessPoint::class);
    }

    public function mode(): string
    {
        $mode = (string) SiteConfig::current_site_config()->getField('PeppolMode');

        return in_array($mode, [self::MODE_REQUIRED, self::MODE_BUSINESS], true) ? $mode : self::MODE_OFF;
    }

    /**
     * The receiver of the document on Peppol: the customer's electronic address of the e-invoice. Null for a consumer.
     */
    public function receiverOf(ShopInvoice|ShopCreditMemo $document): ?ParticipantId
    {
        try {
            $buyer = $document->isIssued()
                ? EInvoiceService::singleton()->data($document)->buyer
                : Injector::inst()->get(PartyBuilder::class)->buyer($document);
        } catch (NotAvailableException $e) {
            return null;
        }

        return ParticipantId::fromIdentifier($buyer->endpoint);
    }

    /**
     * Whether the country's rules ask for an e-invoice for this document (the profile's `domestic_business_einvoice`): a
     * business with a VAT number of the shop's country, on or after the date in the profile.
     */
    public function isRequired(ShopInvoice|ShopCreditMemo $document): bool
    {
        $profile = CountryProfile::current();
        $rule = (array) $profile->get('domestic_business_einvoice', []);
        $from = trim((string) ($rule['from'] ?? ''));
        $country = (string) $profile->country();
        $vat = Identifiers::vat((string) $document->BuyerVat());
        $date = date('Y-m-d', strtotime((string) ($document->Issued ?: DBDatetime::now()->getValue())));

        return $from !== '' && $country !== '' && $vat !== '' && $date >= $from
            && Identifiers::country(substr($vat, 0, 2)) === Identifiers::country($country);
    }

    /**
     * Why this document is sent through Peppol by itself: required, business, or null when it isn't.
     */
    public function autoSendReason(ShopInvoice|ShopCreditMemo $document): ?string
    {
        $mode = $this->mode();
        if ($mode === self::MODE_OFF || !$this->receiverOf($document)) {
            return null;
        }
        if ($this->isRequired($document)) {
            return 'required';
        }

        return $mode === self::MODE_BUSINESS ? 'business' : null;
    }

    /**
     * When a document is issued: queues it when it is sent by itself. Never throws, it may be in the middle of a payment.
     */
    public function queueAtIssue(ShopInvoice|ShopCreditMemo $document): void
    {
        try {
            $reason = $this->autoSendReason($document);
            if ($reason !== null) {
                $this->queue($document, $reason);
            }
        } catch (Throwable $e) {
            $this->log('could not be queued', $document, $e);
        }
    }

    /**
     * Queues the document: its transmission, to be sent by the queue. Null when it has no receiver on Peppol. A document is sent
     * once; a failed one is queued again.
     */
    public function queue(ShopInvoice|ShopCreditMemo $document, string $reason = 'manual'): ?PeppolTransmission
    {
        $receiver = $this->receiverOf($document);
        if (!$document->isIssued() || !$receiver) {
            return null;
        }
        $transmission = PeppolTransmission::of($document);
        if ($transmission) {
            if (in_array($transmission->Status, [PeppolTransmission::FAILED, PeppolTransmission::SKIPPED], true)) {
                $transmission->Status = PeppolTransmission::QUEUED;
                $transmission->NextAttempt = null;
                $transmission->Reason = $reason;
                $transmission->Attempts = 0;
                $transmission->LookedUp = false;
                $transmission->NoticeSent = false;
                $transmission->write();
            }

            return $transmission;
        }
        $transmission = PeppolTransmission::create();
        $transmission->DocumentID = $document->ID;
        $transmission->DocumentClass = $document->ClassName;
        $transmission->Reason = $reason;
        $transmission->Receiver = (string) $receiver;
        $transmission->DocumentType = $document instanceof ShopCreditMemo ? DocumentType::CREDIT_NOTE : DocumentType::INVOICE;
        $transmission->Status = PeppolTransmission::QUEUED;
        $transmission->write();
        $this->wakeQueue();

        return $transmission;
    }

    /**
     * With symbiote/silverstripe-queuedjobs: the queue job runs soon (one at a time, queuedjobs leaves out a second one).
     */
    private function wakeQueue(): void
    {
        $jobs = 'Symbiote\\QueuedJobs\\Services\\QueuedJobService';
        if (!class_exists($jobs) || !class_exists(Job\PeppolQueueJob::class)) {
            return;
        }
        try {
            $jobs::singleton()->queueJob(new Job\PeppolQueueJob());
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->warning('Peppol: the queue job could not be queued', ['exception' => $e]);
        }
    }

    /**
     * Works through the queue: sends what is due, asks for the delivery of what was sent.
     *
     * @return array{sent: int, failed: int, delivered: int, skipped: int}
     */
    public function process(int $limit = 50): array
    {
        $counts = ['sent' => 0, 'failed' => 0, 'delivered' => 0, 'skipped' => 0];
        $now = DBDatetime::now()->getValue();
        $due = PeppolTransmission::get()
            ->filter('Status', PeppolTransmission::QUEUED)
            ->filterAny(['NextAttempt' => null, 'NextAttempt:LessThanOrEqual' => $now])
            ->sort('Created', 'ASC')
            ->limit($limit);
        $keys = [PeppolTransmission::SENT => 'sent', PeppolTransmission::DELIVERED => 'delivered',
            PeppolTransmission::SKIPPED => 'skipped', PeppolTransmission::FAILED => 'failed'];
        foreach ($due as $transmission) {
            $key = $keys[(string) $this->send($transmission)->Status] ?? null;
            if ($key !== null) {
                $counts[$key]++;
            }
        }

        $since = date('Y-m-d H:i:s', strtotime($now) - 86400 * (int) $this->config()->get('status_days'));
        $checkBefore = date('Y-m-d H:i:s', strtotime($now) - 60 * (int) $this->config()->get('status_minutes'));
        $sent = PeppolTransmission::get()
            ->filter(['Status' => PeppolTransmission::SENT, 'SentAt:GreaterThanOrEqual' => $since])
            ->filterAny(['LastCheckedAt' => null, 'LastCheckedAt:LessThanOrEqual' => $checkBefore])
            ->limit($limit);
        foreach ($sent as $transmission) {
            $status = $this->checkStatus($transmission)->Status;
            $counts['delivered'] += $status === PeppolTransmission::DELIVERED ? 1 : 0;
            $counts['failed'] += $status === PeppolTransmission::FAILED ? 1 : 0;
        }

        return $counts;
    }

    /**
     * One try: the lookup (once), then the sending.
     */
    public function send(PeppolTransmission $transmission): PeppolTransmission
    {
        $document = $transmission->Document();
        $accessPoint = $this->accessPoint();
        $transmission->AccessPoint = $accessPoint->name();
        $type = DocumentType::of((string) $transmission->DocumentType);
        $receiver = ParticipantId::parse((string) $transmission->Receiver);
        if (!$document instanceof ShopInvoice && !$document instanceof ShopCreditMemo || !$receiver) {
            return $this->fail($transmission, _t(self::class . '.NO_DOCUMENT', 'The document or its receiver is gone.'));
        }

        try {
            $xml = $this->fixedXml($transmission, $document);
            $sender = ParticipantId::fromIdentifier(EInvoiceService::singleton()->data($document)->seller->endpoint);
            if (!$sender) {
                return $this->fail($transmission, _t(
                    self::class . '.NO_SENDER',
                    'The shop has no electronic address (Peppol ID). Fill it in under Settings → Shop → E-invoice.'
                ));
            }
            if (!$transmission->LookedUp) {
                $lookup = $accessPoint->lookup($receiver, $type);
                $transmission->LookedUp = true;
                if ($lookup->isRefused()) {
                    $message = _t(
                        self::class . '.NOT_ON_PEPPOL',
                        '{receiver} is not on Peppol, or doesn\'t take this document. {detail}',
                        ['receiver' => (string) $receiver, 'detail' => (string) $lookup->detail]
                    );

                    return $transmission->Reason === 'business' ? $this->skip($transmission, $message) : $this->fail($transmission, $message);
                }
            }
            $result = $accessPoint->send(new SendRequest(
                $xml,
                $sender,
                $receiver,
                $type,
                (string) $document->Number,
                (string) $transmission->Checksum
            ));
        } catch (NotAvailableException $e) {
            return $this->fail($transmission, $e->getMessage());
        } catch (TransmissionException $e) {
            return $e->isRetryable() ? $this->retry($transmission, $e->getMessage()) : $this->fail($transmission, $e->getMessage());
        } catch (Throwable $e) {
            $this->log('could not be sent', $document, $e);

            return $this->retry($transmission, $e->getMessage());
        }

        $now = DBDatetime::now()->getValue();
        $transmission->Attempts = (int) $transmission->Attempts + 1;
        $transmission->MessageId = $result->messageId;
        $transmission->Receipt = $result->receipt;
        $transmission->SentAt = $now;
        $transmission->LastError = null;
        $transmission->NextAttempt = null;
        $transmission->Status = $result->isDelivered ? PeppolTransmission::DELIVERED : PeppolTransmission::SENT;
        $transmission->DeliveredAt = $result->isDelivered ? $now : null;
        $transmission->write();

        return $transmission;
    }

    /**
     * Asks the access point where a sent document is.
     */
    public function checkStatus(PeppolTransmission $transmission): PeppolTransmission
    {
        if ($transmission->Status !== PeppolTransmission::SENT || !$transmission->MessageId) {
            return $transmission;
        }
        $transmission->LastCheckedAt = DBDatetime::now()->getValue();
        try {
            $status = $this->accessPoint()->status((string) $transmission->MessageId);
        } catch (Throwable $e) {
            $transmission->LastError = $e->getMessage();
            $transmission->write();

            return $transmission;
        }
        if ($status->receipt) {
            $transmission->Receipt = $status->receipt;
        }
        if ($status->status === StatusResult::DELIVERED) {
            $transmission->Status = PeppolTransmission::DELIVERED;
            $transmission->DeliveredAt = $status->at ?: DBDatetime::now()->getValue();
            $transmission->LastError = null;
            $transmission->write();

            return $transmission;
        }
        if ($status->status === StatusResult::FAILED) {
            return $this->fail($transmission, (string) ($status->detail ?: _t(self::class . '.REFUSED', 'The receiver did not take it.')));
        }
        $transmission->write();

        return $transmission;
    }

    /**
     * The XML to send: the kept e-invoice of the document, its checksum recorded with the transmission the first time and
     * checked every time after that.
     *
     * @throws NotAvailableException
     * @throws TransmissionException when the kept file is not what was recorded
     */
    private function fixedXml(PeppolTransmission $transmission, ShopInvoice|ShopCreditMemo $document): string
    {
        $service = EInvoiceService::singleton();
        $syntax = (string) $this->config()->get('syntax');
        $file = $service->file($document, $syntax, 'peppol');
        $xml = $service->xml($document, $syntax, 'peppol');
        $checksum = hash('sha256', $xml);
        if ((string) $transmission->Checksum === '') {
            $transmission->Checksum = $checksum;
            $transmission->EInvoiceFileID = $file->ID;
            $transmission->write();
        } elseif (!hash_equals((string) $transmission->Checksum, $checksum)) {
            throw new TransmissionException(_t(
                self::class . '.CHANGED',
                'The kept e-invoice is not the one that was recorded for this transmission (SHA-256 {checksum}). Put it back from a '
                . 'backup.',
                ['checksum' => $transmission->Checksum]
            ), false);
        }

        return $xml;
    }

    private function retry(PeppolTransmission $transmission, string $error): PeppolTransmission
    {
        $attempts = (int) $transmission->Attempts + 1;
        $waits = array_values(array_map('intval', (array) $this->config()->get('retry_minutes')));
        if ($attempts > count($waits)) {
            $transmission->Attempts = $attempts;

            return $this->fail($transmission, $error);
        }
        $transmission->Attempts = $attempts;
        $transmission->LastError = $error;
        $transmission->NextAttempt = date('Y-m-d H:i:s', strtotime(DBDatetime::now()->getValue()) + 60 * $waits[$attempts - 1]);
        $transmission->write();

        return $transmission;
    }

    private function fail(PeppolTransmission $transmission, string $error): PeppolTransmission
    {
        $transmission->Status = PeppolTransmission::FAILED;
        $transmission->LastError = $error;
        $transmission->FailedAt = DBDatetime::now()->getValue();
        $transmission->NextAttempt = null;
        $transmission->write();
        $this->notify($transmission);

        return $transmission;
    }

    private function skip(PeppolTransmission $transmission, string $message): PeppolTransmission
    {
        $transmission->Status = PeppolTransmission::SKIPPED;
        $transmission->LastError = $message;
        $transmission->NextAttempt = null;
        $transmission->write();

        return $transmission;
    }

    /**
     * Tells staff, once per failure: the log, and an email to Settings → Shop → Peppol → Email on failure (else the admin
     * email). The documents lists show it too.
     */
    private function notify(PeppolTransmission $transmission): void
    {
        $document = $transmission->Document();
        Injector::inst()->get(LoggerInterface::class)->error(sprintf(
            'Peppol, %s to %s: %s',
            $document?->Number,
            $transmission->Receiver,
            $transmission->LastError
        ));
        if ($transmission->NoticeSent) {
            return;
        }
        $to = trim((string) SiteConfig::current_site_config()->getField('PeppolNoticeEmail'))
            ?: trim((string) Email::config()->get('admin_email'));
        if ($to === '') {
            return;
        }
        try {
            $email = Email::create();
            $email->setTo($to);
            $email->setSubject(_t(self::class . '.NOTICE_SUBJECT', 'Peppol: {number} was not sent', ['number' => $document?->Number]));
            $email->setBody(htmlspecialchars(_t(
                self::class . '.NOTICE_BODY',
                '{number} could not be sent through Peppol to {receiver}: {error} The document is fine, but the customer has not '
                . 'received it as an e-invoice. Open it in the CMS to send it again, or send it in another way.',
                ['number' => $document?->Number, 'receiver' => $transmission->Receiver, 'error' => $transmission->LastError]
            )));
            $email->send();
            $transmission->NoticeSent = true;
            $transmission->write();
        } catch (Throwable $e) {
            $this->log('the notice could not be sent', $document, $e);
        }
    }

    private function log(string $problem, ?DataObject $document, Throwable $e): void
    {
        Injector::inst()->get(LoggerInterface::class)->error(
            sprintf('Peppol, %s: %s', $document?->Number, $problem),
            ['exception' => $e]
        );
    }
}
