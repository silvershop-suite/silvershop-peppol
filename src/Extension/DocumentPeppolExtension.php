<?php

namespace SilverShop\Peppol\Extension;

use LeKoala\CmsActions\CustomAction;
use SilverShop\Invoicing\Check\DocumentCheck;
use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Peppol\Model\PeppolTransmission;
use SilverShop\Peppol\PeppolService;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\ORM\FieldType\DBDate;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * On an invoice and a credit memo: queues it for Peppol when it is issued (when the shop sends by itself), shows where it is on
 * Peppol, and has the buttons to send it, send it again or ask for its delivery.
 *
 * Where a country's rules ask for an e-invoice (the profile's `domestic_business_einvoice`, Belgium), invoicing warns staff that
 * the PDF is not the legal invoice. A document that goes through Peppol gets its status instead of that warning.
 *
 * @extends Extension<ShopInvoice|ShopCreditMemo>
 */
class DocumentPeppolExtension extends Extension
{
    protected function onAfterIssue(): void
    {
        PeppolService::singleton()->queueAtIssue($this->getOwner());
    }

    protected function updateDocumentCheck(DocumentCheck &$check, $document): void
    {
        $owner = $this->getOwner();
        $warning = self::eInvoiceWarning($owner);
        if ($warning === null || !in_array($warning, $check->warnings, true)) {
            return;
        }
        $transmission = $owner->isInDB() ? PeppolTransmission::of($owner) : null;
        $service = PeppolService::singleton();
        $status = match (true) {
            $transmission && $transmission->isActive() => $this->statusText($transmission),
            !$transmission && $service->autoSendReason($owner) !== null => _t(
                self::class . '.WILL_SEND',
                'This document goes through Peppol to {receiver} when it is issued: that e-invoice is the legal invoice.',
                ['receiver' => (string) $service->receiverOf($owner)]
            ),
            default => null,
        };
        if ($status === null) {
            if ($transmission && $transmission->Status === PeppolTransmission::FAILED) {
                $check = $check->withWarning($this->statusText($transmission));
            }

            return;
        }
        $warnings = array_values(array_filter($check->warnings, static fn (string $each): bool => $each !== $warning));
        $check = new DocumentCheck($check->errors, [...$warnings, $status]);
    }

    protected function updateDocumentCMSFields(FieldList $fields): void
    {
        $owner = $this->getOwner();
        if (!$owner->isIssued()) {
            return;
        }
        $transmission = PeppolTransmission::of($owner);
        $receiver = PeppolService::singleton()->receiverOf($owner);
        if (!$transmission && !$receiver) {
            return;
        }
        $text = $transmission ? $this->statusText($transmission) : _t(
            self::class . '.NOT_SENT',
            'Not sent. The customer can be reached at {receiver}.',
            ['receiver' => (string) $receiver]
        );
        $field = ReadonlyField::create('SummaryPeppol', 'Peppol', $text);
        foreach (['SummaryEInvoice', 'SummaryFrozen'] as $after) {
            if ($fields->dataFieldByName($after)) {
                $fields->insertAfter($after, $field);
                break;
            }
        }
        if (!$fields->dataFieldByName('SummaryPeppol')) {
            $fields->addFieldToTab('Root.Main', $field);
        }
        if ($transmission && $transmission->Status === PeppolTransmission::FAILED) {
            $fields->insertAfter('SummaryPeppol', LiteralField::create('PeppolFailed', '<p class="message bad">'
                . Convert::raw2xml(_t(
                    self::class . '.FAILED_HELP',
                    'This document did not go through Peppol: {error} The customer has not received it as an e-invoice. Send it '
                    . 'again, or send it in another way.',
                    ['error' => (string) $transmission->LastError]
                )) . '</p>'));
        }
    }

    protected function updateDocumentCMSActions(FieldList $actions): void
    {
        $owner = $this->getOwner();
        if (!$owner->isIssued()) {
            return;
        }
        $transmission = PeppolTransmission::of($owner);
        $status = $transmission?->Status;
        $action = match (true) {
            $status === PeppolTransmission::SENT => CustomAction::create('doPeppolStatus', _t(self::class . '.CHECK', 'Ask Peppol for the delivery')),
            $status === PeppolTransmission::QUEUED => CustomAction::create('doPeppolSend', _t(self::class . '.SEND_NOW', 'Send through Peppol now')),
            in_array($status, [PeppolTransmission::FAILED, PeppolTransmission::SKIPPED], true) =>
                CustomAction::create('doPeppolSend', _t(self::class . '.SEND_AGAIN', 'Send through Peppol again')),
            $status === null && PeppolService::singleton()->receiverOf($owner) !== null =>
                CustomAction::create('doPeppolSend', _t(self::class . '.SEND', 'Send through Peppol')),
            default => null,
        };
        if ($action) {
            $actions->push($action->setButtonIcon('upload'));
        }
    }

    /**
     * cms-actions: queue the document (again) and try to send it now.
     */
    public function doPeppolSend($data = null, $form = null, $controller = null): string
    {
        $owner = $this->getOwner();
        $service = PeppolService::singleton();
        $transmission = $service->queue($owner, PeppolTransmission::of($owner)?->Reason ?: 'manual');
        if (!$transmission) {
            return _t(self::class . '.NO_RECEIVER', 'This customer has no electronic address on Peppol.');
        }
        if ($transmission->Status === PeppolTransmission::QUEUED) {
            $transmission->NextAttempt = null;
            $transmission = $service->send($transmission);
        }

        return $this->statusText($transmission);
    }

    /**
     * cms-actions: ask the access point where the document is.
     */
    public function doPeppolStatus($data = null, $form = null, $controller = null): string
    {
        $transmission = PeppolTransmission::of($this->getOwner());

        return $transmission ? $this->statusText(PeppolService::singleton()->checkStatus($transmission)) : '';
    }

    /**
     * For staff: where the document is on Peppol.
     */
    public function statusText(PeppolTransmission $transmission): string
    {
        $date = static fn (?string $value): string => $value ? (string) DBDatetime::create()->setValue($value)->Nice() : '';
        $injection = [
            'receiver' => (string) $transmission->Receiver,
            'sent' => $date($transmission->SentAt),
            'delivered' => $date($transmission->DeliveredAt),
            'next' => $date($transmission->NextAttempt),
            'attempts' => (int) $transmission->Attempts,
            'error' => (string) $transmission->LastError,
            'id' => (string) $transmission->MessageId,
            'checksum' => (string) $transmission->Checksum,
        ];
        $text = match ((string) $transmission->Status) {
            PeppolTransmission::SENT => _t(
                self::class . '.STATUS_SENT',
                'Sent through Peppol to {receiver} on {sent} (message {id}, SHA-256 {checksum}). Waiting for the delivery.',
                $injection
            ),
            PeppolTransmission::DELIVERED => _t(
                self::class . '.STATUS_DELIVERED',
                'Delivered through Peppol to {receiver} on {delivered} (message {id}, SHA-256 {checksum}).',
                $injection
            ),
            PeppolTransmission::FAILED => _t(
                self::class . '.STATUS_FAILED',
                'Not sent through Peppol to {receiver}, after {attempts} tries: {error}',
                $injection
            ),
            PeppolTransmission::SKIPPED => _t(self::class . '.STATUS_SKIPPED', 'Not sent: {error}', $injection),
            default => (int) $transmission->Attempts > 0
                ? _t(
                    self::class . '.STATUS_RETRY',
                    'Queued for Peppol to {receiver}. Try {attempts} failed ({error}); the next one is on {next}.',
                    $injection
                )
                : _t(self::class . '.STATUS_QUEUED', 'Queued for Peppol to {receiver}.', $injection),
        };

        return trim($text);
    }

    /**
     * The warning of silvershop-suite/invoicing for a document that has to be an e-invoice, as it makes it. Null when the
     * profile has no such rule.
     */
    public static function eInvoiceWarning(ShopInvoice|ShopCreditMemo $document): ?string
    {
        $profile = CountryProfile::current();
        $rule = (array) $profile->get('domestic_business_einvoice', []);
        $from = trim((string) ($rule['from'] ?? ''));
        if ($from === '') {
            return null;
        }
        $injection = ['country' => (string) $profile->country(), 'date' => DBDate::create()->setValue($from)->Nice()];
        $text = CountryProfile::text((string) ($rule['text'] ?? ''), $injection);

        return $text !== '' ? $text : _t(
            'SilverShop\\Invoicing\\Check\\ProfileDocumentValidator.EINVOICE',
            'Since {date} a document to a business with a VAT number of {country} has to be a structured e-invoice. This PDF is '
            . 'not the legal invoice: send an e-invoice as well.',
            $injection
        );
    }
}
