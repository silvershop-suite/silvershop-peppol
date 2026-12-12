<?php

namespace SilverShop\Peppol\AccessPoint;

/**
 * The access point took the document.
 */
final class SendResult
{
    /**
     * @param string $messageId the provider's id, to ask for its status
     * @param bool $isDelivered whether the receiver's access point has it already
     * @param ?string $receipt what the provider says, as text (a transport receipt, a timestamp)
     */
    public function __construct(
        public readonly string $messageId,
        public readonly bool $isDelivered = false,
        public readonly ?string $receipt = null,
    ) {
    }
}
