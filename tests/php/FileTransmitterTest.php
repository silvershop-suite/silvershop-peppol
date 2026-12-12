<?php

namespace SilverShop\Peppol\Tests;

use SilverShop\Peppol\AccessPoint\DocumentType;
use SilverShop\Peppol\AccessPoint\FileTransmitter;
use SilverShop\Peppol\AccessPoint\ParticipantId;
use SilverShop\Peppol\AccessPoint\SendRequest;
use SilverShop\Peppol\AccessPoint\StatusResult;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * The access point without a provider: a folder.
 */
class FileTransmitterTest extends SapphireTest
{
    private string $folder = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir() . '/peppol-test-' . bin2hex(random_bytes(4));
        Config::modify()->set(FileTransmitter::class, 'folder', $this->folder);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
        parent::tearDown();
    }

    public function testWritesTheFileAndWhereItGoes(): void
    {
        $transmitter = new FileTransmitter();
        $xml = '<Invoice/>';
        $result = $transmitter->send(new SendRequest(
            $xml,
            new ParticipantId('0208', '0123456749'),
            new ParticipantId('0208', '0987654394'),
            DocumentType::invoice(),
            'INV-2026/00001',
            hash('sha256', $xml)
        ));

        $base = 'INV-2026-00001-' . substr(hash('sha256', $xml), 0, 8);
        $this->assertSame('file:' . $base . '.xml', $result->messageId);
        $this->assertSame($xml, file_get_contents($this->folder . '/' . $base . '.xml'));
        $meta = json_decode((string) file_get_contents($this->folder . '/' . $base . '.json'), true);
        $this->assertSame('iso6523-actorid-upis::0208:0987654394', $meta['receiver']);
        $this->assertStringStartsWith('busdox-docid-qns::urn:oasis:names:specification:ubl:schema:xsd:Invoice-2::Invoice##', $meta['documentType']);
        $this->assertFalse($result->isDelivered);
        $this->assertStringContainsString($this->folder, $transmitter->name());
        $this->assertNull($transmitter->lookup(new ParticipantId('0208', '0987654394'), DocumentType::invoice())->isRegistered);
        $this->assertSame(StatusResult::PENDING, $transmitter->status($result->messageId)->status);
    }

    public function testParticipantIds(): void
    {
        $id = ParticipantId::parse('iso6523-actorid-upis::0208:0123456749');
        $this->assertSame('0208:0123456749', (string) $id);
        $this->assertSame('iso6523-actorid-upis::0208:0123456749', $id?->full());
        $this->assertNull(ParticipantId::parse('BE0123456749'));
        $this->assertStringContainsString('CreditNote-2::CreditNote##', DocumentType::creditNote()->identifier());
    }
}
