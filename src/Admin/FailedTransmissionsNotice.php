<?php

namespace SilverShop\Peppol\Admin;

use SilverShop\Peppol\Model\PeppolTransmission;
use SilverStripe\Admin\AdminRootController;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\GridField\AbstractGridFieldComponent;
use SilverStripe\Forms\GridField\GridField_HTMLProvider;

/**
 * A message above the documents while transmissions have failed, with a link to them.
 */
class FailedTransmissionsNotice extends AbstractGridFieldComponent implements GridField_HTMLProvider
{
    public function getHTMLFragments($gridField)
    {
        $count = PeppolTransmission::get()->filter('Status', PeppolTransmission::FAILED)->count();
        if (!$count) {
            return [];
        }
        $link = Controller::join_links(AdminRootController::admin_url(), PeppolAdmin::config()->get('url_segment'));

        return ['before' => sprintf(
            '<p class="message bad">%s <a href="%s">%s</a></p>',
            Convert::raw2xml(_t(
                self::class . '.NOTICE',
                'Documents that did not go through Peppol: {count}. The customers have not received them as e-invoices.',
                ['count' => $count]
            )),
            Convert::raw2att($link),
            Convert::raw2xml(_t(self::class . '.LINK', 'See them'))
        )];
    }
}
