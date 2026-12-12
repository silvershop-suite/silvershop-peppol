<?php

namespace SilverShop\Peppol\AccessPoint;

/**
 * What to send: the UBL document as it was kept, its sender and receiver, and its type.
 */
final class SendRequest
{
    public function __construct(
        public readonly string $xml,
        public readonly ParticipantId $sender,
        public readonly ParticipantId $receiver,
        public readonly DocumentType $type,
        public readonly string $documentNumber,
        public readonly string $checksum,
    ) {
    }
}
