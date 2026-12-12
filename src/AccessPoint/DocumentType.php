<?php

namespace SilverShop\Peppol\AccessPoint;

/**
 * The Peppol document type and process of a Peppol BIS Billing 3.0 invoice or credit note.
 */
final class DocumentType
{
    public const INVOICE = 'invoice';

    public const CREDIT_NOTE = 'credit_note';

    public const PROCESS = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

    public const PROCESS_SCHEME = 'cenbii-procid-ubl';

    public const DOCUMENT_SCHEME = 'busdox-docid-qns';

    private const CUSTOMIZATION = 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0';

    private function __construct(public readonly string $kind)
    {
    }

    public static function invoice(): self
    {
        return new self(self::INVOICE);
    }

    public static function creditNote(): self
    {
        return new self(self::CREDIT_NOTE);
    }

    public static function of(string $kind): self
    {
        return $kind === self::CREDIT_NOTE ? self::creditNote() : self::invoice();
    }

    /**
     * The document type identifier, as an SMP lists it.
     */
    public function identifier(): string
    {
        $root = $this->kind === self::CREDIT_NOTE ? 'CreditNote' : 'Invoice';

        return 'urn:oasis:names:specification:ubl:schema:xsd:' . $root . '-2::' . $root . '##' . self::CUSTOMIZATION . '::2.1';
    }
}
