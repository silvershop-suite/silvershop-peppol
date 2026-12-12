<?php

namespace SilverShop\Peppol\Tests;

use SilverShop\Peppol\AccessPoint\AccessPoint;
use SilverShop\Peppol\AccessPoint\DocumentType;
use SilverShop\Peppol\AccessPoint\LookupResult;
use SilverShop\Peppol\AccessPoint\ParticipantId;
use SilverShop\Peppol\AccessPoint\SendRequest;
use SilverShop\Peppol\AccessPoint\SendResult;
use SilverShop\Peppol\AccessPoint\StatusResult;
use SilverShop\Peppol\AccessPoint\TransmissionException;
use SilverStripe\Dev\TestOnly;

/**
 * An access point in memory: who is on Peppol, what fails, what was sent. No network.
 */
class FakeAccessPoint implements AccessPoint, TestOnly
{
    /** @var array<string, bool> "0208:…" => whether it is on Peppol; not listed: unknown */
    public array $registered = [];

    /** @var list<TransmissionException> thrown by the next sends, one each */
    public array $failures = [];

    /** @var list<SendRequest> */
    public array $sent = [];

    /** @var list<string> */
    public array $lookups = [];

    /** @var array<string, StatusResult> message id => status */
    public array $statuses = [];

    public function name(): string
    {
        return 'Test access point';
    }

    public function lookup(ParticipantId $receiver, DocumentType $type): LookupResult
    {
        $this->lookups[] = (string) $receiver;
        $isRegistered = $this->registered[(string) $receiver] ?? null;

        return $isRegistered === null ? LookupResult::unknown() : new LookupResult($isRegistered, $isRegistered);
    }

    public function send(SendRequest $request): SendResult
    {
        $failure = array_shift($this->failures);
        if ($failure) {
            throw $failure;
        }
        $this->sent[] = $request;

        return new SendResult('msg-' . count($this->sent), false, 'Accepted by the test access point');
    }

    public function status(string $messageId): StatusResult
    {
        return $this->statuses[$messageId] ?? new StatusResult(StatusResult::PENDING);
    }
}
