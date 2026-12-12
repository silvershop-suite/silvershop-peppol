<?php

namespace SilverShop\Peppol\AccessPoint;

/**
 * A Peppol access point: the service that puts an e-invoice on the Peppol network. A shop has a contract with one provider; an
 * adapter for its API implements this interface and is set through Injector:
 *
 * ```yaml
 * SilverStripe\Core\Injector\Injector:
 *   SilverShop\Peppol\AccessPoint\AccessPoint:
 *     class: App\Peppol\MyProviderAccessPoint
 * ```
 *
 * The default is the {@link FileTransmitter}, which writes the files to a folder for a manual upload.
 */
interface AccessPoint
{
    /**
     * For staff: which access point this is, such as "Files in /var/www/peppol-outbox".
     */
    public function name(): string;

    /**
     * Whether the receiver is on Peppol and accepts this kind of document (an SMP lookup). Never throws for a receiver that
     * isn't there: that is a result.
     *
     * @throws TransmissionException when the lookup itself fails (try again later)
     */
    public function lookup(ParticipantId $receiver, DocumentType $type): LookupResult;

    /**
     * Sends the UBL document, exactly as it is given.
     *
     * @throws TransmissionException with isRetryable() when it is worth trying again
     */
    public function send(SendRequest $request): SendResult;

    /**
     * Where a sent document is now.
     *
     * @throws TransmissionException
     */
    public function status(string $messageId): StatusResult;
}
