<?php

namespace SilverShop\Peppol\Tests;

use SilverShop\EInvoice\EInvoiceService;
use SilverShop\EInvoice\Storage\EInvoiceFile;
use SilverShop\EInvoice\Tests\EInvoiceTestHelpers;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tests\ExclusiveTaxTestModifier;
use SilverShop\Invoicing\Tests\NamedTestModifier;
use SilverShop\Invoicing\Tests\RatedCostTestExtension;
use SilverShop\Invoicing\Tests\TestDetailedOrderItem;
use SilverShop\Model\Order;
use SilverShop\Peppol\AccessPoint\AccessPoint;
use SilverShop\Peppol\AccessPoint\DocumentType;
use SilverShop\Peppol\AccessPoint\StatusResult;
use SilverShop\Peppol\AccessPoint\TransmissionException;
use SilverShop\Peppol\Admin\FailedTransmissionsNotice;
use SilverShop\Peppol\Extension\DocumentPeppolExtension;
use SilverShop\Peppol\Model\PeppolTransmission;
use SilverShop\Peppol\PeppolService;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Peppol with a test access point: what is queued when, the lookup, the sending of the kept e-invoice, the tries with a growing
 * wait, the delivery, the notices, and the Belgian warning of invoicing that becomes the status.
 */
class PeppolServiceTest extends SapphireTest
{
    use EInvoiceTestHelpers {
        setUp as private setUpOrdersAndPayments;
    }

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ExclusiveTaxTestModifier::class,
        NamedTestModifier::class,
        TestDetailedOrderItem::class,
    ];

    protected static $required_extensions = [
        ShopInvoiceLine::class => [RatedCostTestExtension::class],
        ShopCreditMemoLine::class => [RatedCostTestExtension::class],
    ];

    private FakeAccessPoint $accessPoint;

    protected function setUp(): void
    {
        $this->setUpOrdersAndPayments();
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->requireModule('silvershop-suite/store-profile');
        $this->accessPoint = new FakeAccessPoint();
        Injector::inst()->registerService($this->accessPoint, AccessPoint::class);
        $this->belgianSeller(['PeppolMode' => PeppolService::MODE_REQUIRED, 'EInvoiceEmbedPdf' => false]);
        $this->language('nl_NL');
    }

    public function testABelgianBusinessInvoiceGoesThroughPeppol(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        $transmission = PeppolTransmission::of($invoice);

        // Queued at issue, nothing sent yet: no network during a payment.
        $this->assertNotNull($transmission);
        $this->assertSame(PeppolTransmission::QUEUED, $transmission->Status);
        $this->assertSame('required', $transmission->Reason);
        $this->assertSame('0208:0987654394', $transmission->Receiver);
        $this->assertSame([], $this->accessPoint->sent);

        $counts = PeppolService::singleton()->process();
        $this->assertSame(1, $counts['sent']);
        $transmission = PeppolTransmission::of($invoice);
        $this->assertSame(PeppolTransmission::SENT, $transmission->Status);
        $this->assertSame('msg-1', $transmission->MessageId);
        $this->assertSame(['0208:0987654394'], $this->accessPoint->lookups);

        // What was sent is the kept e-invoice, and its checksum is recorded.
        $request = $this->accessPoint->sent[0];
        $file = EInvoiceFile::of($invoice, 'peppol-bis-3');
        $this->assertSame('peppol', $file->Reason);
        $this->assertSame($file->keptXml(), $request->xml);
        $this->assertSame(hash('sha256', $request->xml), $transmission->Checksum);
        $this->assertSame($file->ID, (int) $transmission->EInvoiceFileID);
        $this->assertSame('0208:0123456749', (string) $request->sender);
        $this->assertSame(DocumentType::INVOICE, $request->type->kind);
        $this->assertStringContainsString('Invoice-2::Invoice##urn:cen.eu:en16931:2017', $request->type->identifier());

        // The delivery.
        $this->accessPoint->statuses['msg-1'] = new StatusResult(StatusResult::DELIVERED, null, 'MLR AP', '2026-12-10 12:05:00');
        DBDatetime::set_mock_now('2026-12-10 13:00:00');
        $this->assertSame(1, PeppolService::singleton()->process()['delivered']);
        $transmission = PeppolTransmission::of($invoice);
        $this->assertSame(PeppolTransmission::DELIVERED, $transmission->Status);
        $this->assertSame('2026-12-10 12:05:00', $transmission->DeliveredAt);
        $this->assertSame('MLR AP', $transmission->Receipt);
    }

    public function testCreditNoteToo(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        $memo = CreditMemoService::creditMemoForInvoice($invoice);
        PeppolService::singleton()->process();

        $this->assertSame(PeppolTransmission::SENT, PeppolTransmission::of($memo)->Status);
        $this->assertSame(DocumentType::CREDIT_NOTE, $this->accessPoint->sent[1]->type->kind);
        $this->assertStringContainsString('<CreditNote', $this->accessPoint->sent[1]->xml);
    }

    public function testWhatIsNotQueued(): void
    {
        // A consumer: no electronic address.
        $consumer = InvoiceService::invoiceForOrder($this->addressed($this->mugs(), 'BE'));
        $this->assertNull(PeppolTransmission::of($consumer));

        // A business in another country: the law doesn't ask, the shop sends only where it does.
        $dutch = InvoiceService::invoiceForOrder($this->addressed($this->mugs(), 'NL', 'Bakkerij De Korrel B.V.', 'NL123456782B01'));
        $this->assertNull(PeppolTransmission::of($dutch));

        // Off.
        $this->belgianSeller(['PeppolMode' => PeppolService::MODE_OFF]);
        $this->assertNull(PeppolTransmission::of(InvoiceService::invoiceForOrder($this->belgianBusiness())));
    }

    /**
     * Every business on Peppol: a customer that is not there is skipped, without a notice.
     */
    public function testEveryBusinessOnPeppol(): void
    {
        $this->belgianSeller(['PeppolMode' => PeppolService::MODE_BUSINESS]);
        $dutch = InvoiceService::invoiceForOrder($this->addressed($this->mugs(), 'NL', 'Bakkerij De Korrel B.V.', 'NL123456782B01'));
        $this->assertSame('business', PeppolTransmission::of($dutch)->Reason);
        $this->accessPoint->registered['9944:NL123456782B01'] = false;
        $this->clearEmails();

        $this->assertSame(1, PeppolService::singleton()->process()['skipped']);
        $this->assertSame(PeppolTransmission::SKIPPED, PeppolTransmission::of($dutch)->Status);
        $this->assertSame([], $this->accessPoint->sent);
        $this->assertNull($this->findEmail('shop@example.com'));
    }

    /**
     * Where the law asks for it, a customer that is not on Peppol is a failure that staff hear about.
     */
    public function testRequiredButNotOnPeppol(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        $this->accessPoint->registered['0208:0987654394'] = false;
        $this->clearEmails();

        PeppolService::singleton()->process();
        $transmission = PeppolTransmission::of($invoice);
        $this->assertSame(PeppolTransmission::FAILED, $transmission->Status);
        $this->assertStringContainsString('0208:0987654394', (string) $transmission->LastError);
        $email = $this->findEmail('shop@example.com');
        $this->assertNotNull($email);
        $this->assertStringContainsString($invoice->Number, $email['Subject']);
        $this->assertTrue((bool) $transmission->NoticeSent);

        $grid = GridField::create('Invoices', 'Invoices', ShopInvoice::get());
        $fragments = (new FailedTransmissionsNotice())->getHTMLFragments($grid);
        $this->assertStringContainsString('message bad', $fragments['before']);
    }

    public function testTriesAgainWithAGrowingWait(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        $this->accessPoint->failures = [new TransmissionException('Timeout'), new TransmissionException('Timeout')];
        $service = PeppolService::singleton();

        $service->process();
        $transmission = PeppolTransmission::of($invoice);
        $this->assertSame(PeppolTransmission::QUEUED, $transmission->Status);
        $this->assertSame(1, (int) $transmission->Attempts);
        $this->assertSame('2026-12-10 12:05:00', $transmission->NextAttempt);
        $this->assertSame('Timeout', $transmission->LastError);

        // Not due yet.
        DBDatetime::set_mock_now('2026-12-10 12:04:00');
        $service->process();
        $this->assertSame(1, (int) PeppolTransmission::of($invoice)->Attempts);

        DBDatetime::set_mock_now('2026-12-10 12:05:00');
        $service->process();
        $this->assertSame('2026-12-10 12:20:00', PeppolTransmission::of($invoice)->NextAttempt, '15 minutes after the second');

        DBDatetime::set_mock_now('2026-12-10 12:20:00');
        $service->process();
        $transmission = PeppolTransmission::of($invoice);
        $this->assertSame(PeppolTransmission::SENT, $transmission->Status);
        $this->assertSame(3, (int) $transmission->Attempts);
        $this->assertNull($transmission->LastError);
        $this->assertSame(['0208:0987654394'], $this->accessPoint->lookups, 'Looked up once');
    }

    public function testGivesUpAfterTheLastTry(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        $service = PeppolService::singleton();
        $tries = count((array) PeppolService::config()->get('retry_minutes')) + 1;
        $this->accessPoint->failures = array_fill(0, $tries, new TransmissionException('Provider down'));
        for ($i = 0; $i < $tries; $i++) {
            DBDatetime::set_mock_now(date('Y-m-d H:i:s', strtotime('2026-12-10 12:00:00') + 86400 * $i));
            $service->process();
        }

        $transmission = PeppolTransmission::of($invoice);
        $this->assertSame(PeppolTransmission::FAILED, $transmission->Status);
        $this->assertSame($tries, (int) $transmission->Attempts);
    }

    public function testARefusalIsNotTriedAgain(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        $this->accessPoint->failures = [new TransmissionException('Document refused by the receiver', false)];

        PeppolService::singleton()->process();
        $transmission = PeppolTransmission::of($invoice);
        $this->assertSame(PeppolTransmission::FAILED, $transmission->Status);
        $this->assertSame('Document refused by the receiver', $transmission->LastError);

        // Staff send it again.
        $message = $invoice->doPeppolSend();
        $this->assertSame(PeppolTransmission::SENT, PeppolTransmission::of($invoice)->Status);
        $this->assertStringContainsString('0208:0987654394', $message);
    }

    public function testWhatWasSentCannotChange(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        PeppolService::singleton()->process();
        $transmission = PeppolTransmission::of($invoice);
        $transmission->Receiver = '0208:0123456749';

        $this->expectException(ValidationException::class);
        $transmission->write();
    }

    /**
     * A failed delivery that is reported later.
     */
    public function testAFailedDelivery(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        PeppolService::singleton()->process();
        $this->accessPoint->statuses['msg-1'] = new StatusResult(StatusResult::FAILED, 'Rejected: unknown buyer reference');
        $this->clearEmails();

        $invoice->doPeppolStatus();
        $transmission = PeppolTransmission::of($invoice);
        $this->assertSame(PeppolTransmission::FAILED, $transmission->Status);
        $this->assertSame('Rejected: unknown buyer reference', $transmission->LastError);
        $this->assertNotNull($this->findEmail('shop@example.com'));
    }

    /**
     * invoicing warns that a Belgian business needs an e-invoice; a document that goes through Peppol shows its status instead.
     */
    public function testTheBelgianWarningBecomesTheStatus(): void
    {
        $this->belgianSeller(['PeppolMode' => PeppolService::MODE_REQUIRED, 'InvoiceAutoOnCapture' => false]);
        $order = $this->belgianBusiness();
        $draft = ShopInvoice::create(['OrderID' => $order->ID]);
        $draft->write();
        $warning = DocumentPeppolExtension::eInvoiceWarning($draft);
        $this->assertNotNull($warning);

        $warnings = $draft->checkBeforeIssue()->warnings;
        $this->assertNotContains($warning, $warnings);
        $this->assertStringContainsString('0208:0987654394', implode(' ', $warnings));

        $this->belgianSeller(['PeppolMode' => PeppolService::MODE_OFF]);
        $this->assertContains($warning, $draft->checkBeforeIssue()->warnings, 'Without Peppol the warning stays');

        $this->belgianSeller(['PeppolMode' => PeppolService::MODE_REQUIRED]);
        $draft->issue();
        $warnings = $draft->checkBeforeIssue()->warnings;
        $this->assertNotContains($warning, $warnings);
        $this->assertContains($draft->statusText(PeppolTransmission::of($draft)), $warnings, 'The status (queued) instead');
    }

    public function testTheStatusOnTheDocument(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->belgianBusiness());
        PeppolService::singleton()->process();

        $fields = $invoice->getCMSFields();
        $this->assertStringContainsString('msg-1', (string) $fields->dataFieldByName('SummaryPeppol')->getValue());
        $this->assertNotNull($invoice->getCMSActions()->fieldByName('action_doCustomAction[doPeppolStatus]'));
    }

    private function belgianBusiness(): Order
    {
        return $this->addressed($this->sale(
            ['Koffiebonen' => [27.50, 2, 0.06], 'Espressokopje' => [8.95, 6, 0.21]],
            ['Verzendkosten' => 7.95]
        ), 'BE', 'Brasserie Het Anker BV', 'BE0987654394', '2026-12-08 10:00:00');
    }
}
