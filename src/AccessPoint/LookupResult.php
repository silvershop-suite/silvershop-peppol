<?php

namespace SilverShop\Peppol\AccessPoint;

/**
 * Whether a receiver is on Peppol and takes the document type. Null where the access point can't tell (the file transmitter).
 */
final class LookupResult
{
    public function __construct(
        public readonly ?bool $isRegistered,
        public readonly ?bool $acceptsDocument = null,
        public readonly ?string $detail = null,
    ) {
    }

    public static function unknown(?string $detail = null): self
    {
        return new self(null, null, $detail);
    }

    /**
     * Whether it is known that the document can't be delivered there.
     */
    public function isRefused(): bool
    {
        return $this->isRegistered === false || $this->acceptsDocument === false;
    }
}
