<?php

namespace SilverShop\Peppol\Model;

use SilverShop\EInvoice\Storage\EInvoiceFile;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Permission;

/**
 * The sending of one invoice or credit memo through Peppol: queued, sent, delivered, failed, or skipped (an optional send to a
 * customer that is not on Peppol). The document that is sent is the e-invoice that silvershop-suite/e-invoice keeps
 * ({@link EInvoiceFile}); its SHA-256 is recorded here when it is first sent, and checked before every try, so the XML that went
 * out never changes.
 *
 * @property string $Status Queued, Sent, Delivered, Failed or Skipped
 * @property string $Reason required (the country's rule), business (the shop sends to every business on Peppol) or manual
 * @property string $Receiver "0208:0123456749"
 * @property string $Sender
 * @property string $DocumentType invoice or credit_note
 * @property ?string $Checksum
 * @property ?string $AccessPoint
 * @property ?string $MessageId
 * @property ?string $Receipt
 * @property int $Attempts
 * @property ?string $NextAttempt
 * @property bool $LookedUp
 * @property ?string $SentAt
 * @property ?string $DeliveredAt
 * @property ?string $FailedAt
 * @property ?string $LastCheckedAt
 * @property ?string $LastError
 * @property bool $NoticeSent
 * @property int $DocumentID
 * @property string $DocumentClass
 * @property int $EInvoiceFileID
 * @method EInvoiceFile EInvoiceFile()
 */
class PeppolTransmission extends DataObject
{
    public const QUEUED = 'Queued';

    public const SENT = 'Sent';

    public const DELIVERED = 'Delivered';

    public const FAILED = 'Failed';

    public const SKIPPED = 'Skipped';

    private static string $table_name = 'SilverShop_PeppolTransmission';

    private static string $singular_name = 'Peppol transmission';

    private static string $plural_name = 'Peppol transmissions';

    private static array $db = [
        'Status' => "Enum('Queued,Sent,Delivered,Failed,Skipped','Queued')",
        'Reason' => 'Varchar(20)',
        'Receiver' => 'Varchar(100)',
        'Sender' => 'Varchar(100)',
        'DocumentType' => 'Varchar(20)',
        'Checksum' => 'Varchar(64)',
        'AccessPoint' => 'Varchar(255)',
        'MessageId' => 'Varchar(255)',
        'Receipt' => 'Text',
        'Attempts' => 'Int',
        'NextAttempt' => 'Datetime',
        'LookedUp' => 'Boolean',
        'SentAt' => 'Datetime',
        'DeliveredAt' => 'Datetime',
        'FailedAt' => 'Datetime',
        'LastCheckedAt' => 'Datetime',
        'LastError' => 'Text',
        'NoticeSent' => 'Boolean',
    ];

    private static array $has_one = [
        'Document' => DataObject::class, // a ShopInvoice or ShopCreditMemo
        'EInvoiceFile' => EInvoiceFile::class,
    ];

    private static array $indexes = [
        'Document' => ['type' => 'unique', 'columns' => ['DocumentID', 'DocumentClass']],
        'Status' => true,
    ];

    private static string $default_sort = '"Created" DESC';

    private static array $summary_fields = [
        'DocumentNumber' => 'Document',
        'Receiver' => 'Receiver',
        'Status' => 'Status',
        'Attempts' => 'Attempts',
        'SentAt.Nice' => 'Sent',
        'DeliveredAt.Nice' => 'Delivered',
        'LastError' => 'Problem',
    ];

    public function summaryFields(): array
    {
        return [
            'DocumentNumber' => _t(self::class . '.col_Document', 'Document'),
            'Receiver' => _t(self::class . '.col_Receiver', 'Receiver'),
            'StatusLabel' => _t(self::class . '.col_Status', 'Status'),
            'Attempts' => _t(self::class . '.col_Attempts', 'Attempts'),
            'SentAt.Nice' => _t(self::class . '.col_Sent', 'Sent'),
            'DeliveredAt.Nice' => _t(self::class . '.col_Delivered', 'Delivered'),
            'LastError' => _t(self::class . '.col_Problem', 'Problem'),
        ];
    }

    public static function of(DataObject $document): ?self
    {
        return self::get()->filter(['DocumentID' => $document->ID, 'DocumentClass' => $document->ClassName])->first();
    }

    public function DocumentNumber(): string
    {
        return (string) $this->Document()?->Number;
    }

    public function StatusLabel(): string
    {
        return match ((string) $this->Status) {
            self::SENT => _t(self::class . '.SENT', 'Sent'),
            self::DELIVERED => _t(self::class . '.DELIVERED', 'Delivered'),
            self::FAILED => _t(self::class . '.FAILED', 'Failed'),
            self::SKIPPED => _t(self::class . '.SKIPPED', 'Not on Peppol'),
            default => _t(self::class . '.QUEUED', 'Queued'),
        };
    }

    /**
     * Whether it is or will be on Peppol: queued, sent or delivered.
     */
    public function isActive(): bool
    {
        return in_array($this->Status, [self::QUEUED, self::SENT, self::DELIVERED], true);
    }

    public function isDue(): bool
    {
        return $this->Status === self::QUEUED
            && (!$this->NextAttempt || strtotime((string) $this->NextAttempt) <= strtotime(DBDatetime::now()->getValue()));
    }

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();
        if (!$this->isInDB()) {
            return;
        }
        // Once the e-invoice is fixed (its checksum recorded when it is first sent), what is sent stays what it was.
        $changed = $this->getChangedFields(true, DataObject::CHANGE_VALUE);
        $before = (string) (array_key_exists('Checksum', $changed) ? $changed['Checksum']['before'] : $this->Checksum);
        if ($before === '') {
            return;
        }
        foreach (['Checksum', 'EInvoiceFileID', 'Receiver', 'DocumentType', 'DocumentID', 'DocumentClass'] as $field) {
            if (isset($changed[$field])) {
                throw ValidationException::create('What is sent through Peppol can\'t be changed.');
            }
        }
    }

    public function canView($member = null): bool
    {
        return Permission::check('CMS_ACCESS', 'any', $member);
    }

    public function canEdit($member = null): bool
    {
        return false;
    }

    public function canDelete($member = null): bool
    {
        return false;
    }

    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }
}
