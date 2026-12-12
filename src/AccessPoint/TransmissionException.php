<?php

namespace SilverShop\Peppol\AccessPoint;

use RuntimeException;
use Throwable;

/**
 * An access point could not do what was asked. Retryable: the network, a timeout, a provider that is down. Not retryable: the
 * document or the receiver is refused.
 */
class TransmissionException extends RuntimeException
{
    public function __construct(string $message, private readonly bool $retryable = true, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
