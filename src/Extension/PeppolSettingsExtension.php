<?php

namespace SilverShop\Peppol\Extension;

use SilverShop\EInvoice\Build\Identifiers;
use SilverShop\EInvoice\Model\Identifier;
use SilverShop\Invoicing\CountryProfile;
use SilverShop\Peppol\PeppolService;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\EmailField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;

/**
 * Settings → Shop → Peppol: which documents go through Peppol by themselves, and who hears about a failure.
 *
 * @property string $PeppolMode off, required or business
 * @property string $PeppolNoticeEmail
 * @extends Extension<\SilverStripe\SiteConfig\SiteConfig>
 */
class PeppolSettingsExtension extends Extension
{
    private static array $db = [
        'PeppolMode' => "Varchar(16)",
        'PeppolNoticeEmail' => 'Varchar(255)',
    ];

    protected function updateCMSFields(FieldList $fields): void
    {
        $owner = $this->getOwner();
        $tab = $fields->fieldByName('Root.Shop') ? 'Root.Shop.ShopTabs.Peppol' : 'Root.Peppol';
        $service = PeppolService::singleton();
        $rule = (array) CountryProfile::current()->get('domestic_business_einvoice', []);
        $isRequiredHere = trim((string) ($rule['from'] ?? '')) !== '';
        $peppolId = Identifier::parse((string) $owner->getField('EInvoicePeppolId')) ?? Identifiers::endpoint(
            (string) CountryProfile::sellerCountry(),
            (string) $owner->InvoiceRegistrationNumberOrDefault(),
            Identifiers::vat((string) $owner->InvoiceVatNumberOrDefault())
        );

        $fields->addFieldsToTab($tab, [
            LiteralField::create('PeppolIntro', '<p class="message notice">' . Convert::raw2xml(_t(
                self::class . '.INTRO',
                'Peppol delivers e-invoices from the shop to the bookkeeping of a business customer. Belgium requires it between '
                . 'Belgian businesses since 2026. The documents go through the access point of a provider: {accessPoint}.',
                ['accessPoint' => $service->accessPoint()->name()]
            )) . '</p>'),
            DropdownField::create('PeppolMode', _t(self::class . '.MODE', 'Send through Peppol'), [
                PeppolService::MODE_OFF => _t(self::class . '.MODE_OFF', 'No, only by hand'),
                PeppolService::MODE_REQUIRED => _t(self::class . '.MODE_REQUIRED', 'Where the law of the country asks for it'),
                PeppolService::MODE_BUSINESS => _t(self::class . '.MODE_BUSINESS', 'To every business customer on Peppol'),
            ])->setDescription($isRequiredHere
                ? _t(self::class . '.MODE_DESC_REQUIRED', 'In {country} a document to a business of the country has to be an e-invoice.', [
                    'country' => (string) CountryProfile::current()->country(),
                ])
                : _t(self::class . '.MODE_DESC', 'Invoices and credit memos to business customers, when they are issued.')),
            EmailField::create('PeppolNoticeEmail', _t(self::class . '.NOTICE_EMAIL', 'Email when sending fails'))
                ->setDescription(_t(self::class . '.NOTICE_EMAIL_DESC', 'Empty: the email address of the site administrator.')),
            LiteralField::create('PeppolSender', '<p class="message ' . ($peppolId ? 'notice' : 'warning') . '">'
                . Convert::raw2xml($peppolId
                    ? _t(self::class . '.SENDER', 'The shop sends as {id} (Settings → Shop → E-invoice).', ['id' => $peppolId->participant()])
                    : _t(self::class . '.NO_SENDER', 'The shop has no electronic address yet: fill it in under Settings → Shop → E-invoice.'))
                . '</p>'),
        ]);
        $fields->findOrMakeTab($tab)->setTitle('Peppol');
    }
}
