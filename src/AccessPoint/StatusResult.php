<?php

namespace SilverShop\Peppol\AccessPoint;

/**
 * Where a sent document is.
 */
final class StatusResult
{
    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    /**
     * @param string $status pending, delivered or failed
     * @param ?string $detail what the provider says, such as why it failed
     * @param ?string $receipt the receipt or message level response, as text
     * @param ?string $at when it was delivered or failed (Y-m-d H:i:s)
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $detail = null,
        public readonly ?string $receipt = null,
        public readonly ?string $at = null,
    ) {
    }
}
