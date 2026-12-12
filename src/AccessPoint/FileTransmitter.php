<?php

namespace SilverShop\Peppol\AccessPoint;

use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * The access point without a provider: writes each document to a folder, with a small JSON file that says where it goes, for a
 * manual upload (the provider's portal) and for testing. It can't look receivers up or see deliveries: a written file is "sent".
 *
 * ```yaml
 * SilverShop\Peppol\AccessPoint\FileTransmitter:
 *   folder: '/var/peppol-outbox'
 * ```
 */
class FileTransmitter implements AccessPoint
{
    use Configurable;
    use Injectable;

    /**
     * An absolute path, or relative to the project. Keep it out of the web root.
     */
    private static string $folder = 'peppol-outbox';

    public function name(): string
    {
        return _t(self::class . '.NAME', 'Files in {folder}, to upload by hand', ['folder' => $this->folder()]);
    }

    public function lookup(ParticipantId $receiver, DocumentType $type): LookupResult
    {
        return LookupResult::unknown(_t(self::class . '.NO_LOOKUP', 'Files are not looked up on Peppol.'));
    }

    public function send(SendRequest $request): SendResult
    {
        $folder = $this->folder();
        if (!is_dir($folder) && !@mkdir($folder, 0770, true) && !is_dir($folder)) {
            throw new TransmissionException('The folder ' . $folder . ' could not be made.');
        }
        $base = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $request->documentNumber), '-.') ?: 'document';
        $base .= '-' . substr($request->checksum, 0, 8);
        $written = @file_put_contents($folder . '/' . $base . '.xml', $request->xml);
        $meta = json_encode([
            'receiver' => $request->receiver->full(),
            'sender' => $request->sender->full(),
            'documentType' => DocumentType::DOCUMENT_SCHEME . '::' . $request->type->identifier(),
            'process' => DocumentType::PROCESS_SCHEME . '::' . DocumentType::PROCESS,
            'sha256' => $request->checksum,
            'written' => DBDatetime::now()->getValue(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($written !== strlen($request->xml) || @file_put_contents($folder . '/' . $base . '.json', $meta) === false) {
            throw new TransmissionException('The file could not be written to ' . $folder . '.');
        }

        return new SendResult('file:' . $base . '.xml', false, _t(
            self::class . '.WRITTEN',
            'Written to {file}. Upload it to Peppol by hand.',
            ['file' => $folder . '/' . $base . '.xml']
        ));
    }

    public function status(string $messageId): StatusResult
    {
        return new StatusResult(StatusResult::PENDING, _t(self::class . '.NO_STATUS', 'A file has no delivery status.'));
    }

    public function folder(): string
    {
        $folder = rtrim((string) $this->config()->get('folder'), '/');
        if ($folder === '') {
            $folder = 'peppol-outbox';
        }

        return str_starts_with($folder, '/') ? $folder : Director::baseFolder() . '/' . $folder;
    }
}
