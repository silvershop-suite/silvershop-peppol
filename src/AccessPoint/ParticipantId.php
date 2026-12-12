<?php

namespace SilverShop\Peppol\AccessPoint;

use SilverShop\EInvoice\Model\Identifier;

/**
 * A Peppol participant identifier: an ISO 6523 scheme of the EAS list and a number, "0208:0123456749".
 */
final class ParticipantId
{
    public const SCHEME = 'iso6523-actorid-upis';

    public function __construct(
        public readonly string $scheme,
        public readonly string $value
    ) {
    }

    public static function fromIdentifier(?Identifier $identifier): ?self
    {
        return $identifier && $identifier->scheme ? new self($identifier->scheme, $identifier->value) : null;
    }

    public static function parse(?string $text): ?self
    {
        return self::fromIdentifier(Identifier::parse($text));
    }

    /**
     * "0208:0123456749"
     */
    public function __toString(): string
    {
        return $this->scheme . ':' . $this->value;
    }

    /**
     * "iso6523-actorid-upis::0208:0123456749", as in an SMP lookup.
     */
    public function full(): string
    {
        return self::SCHEME . '::' . $this;
    }
}
