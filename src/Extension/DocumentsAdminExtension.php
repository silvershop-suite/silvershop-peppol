<?php

namespace SilverShop\Peppol\Extension;

use SilverShop\Peppol\Admin\FailedTransmissionsNotice;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\GridField\GridField;

/**
 * Invoices and Credit memos say when documents did not go through Peppol.
 *
 * @extends Extension<\SilverShop\Invoicing\InvoiceAdmin|\SilverShop\Invoicing\CreditMemoAdmin>
 */
class DocumentsAdminExtension extends Extension
{
    protected function updateDocumentsGridField(GridField $grid): void
    {
        $grid->getConfig()->addComponent(FailedTransmissionsNotice::create());
    }
}
