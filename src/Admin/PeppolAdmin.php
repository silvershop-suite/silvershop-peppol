<?php

namespace SilverShop\Peppol\Admin;

use SilverShop\Peppol\Model\PeppolTransmission;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordViewer;

/**
 * Every document that went, or should go, through Peppol: where it is, and what went wrong. Read only; send again from the
 * document itself.
 */
class PeppolAdmin extends ModelAdmin
{
    private static string $url_segment = 'peppol';

    private static string $menu_title = 'Peppol';

    private static string $menu_icon_class = 'font-icon-upload';

    private static array $managed_models = [
        PeppolTransmission::class,
    ];

    public $showImportForm = false;

    public function getEditForm($id = null, $fields = null)
    {
        $form = parent::getEditForm($id, $fields);
        $grid = $form->Fields()->dataFieldByName($this->sanitiseClassName($this->modelClass));
        if ($grid instanceof GridField) {
            $grid->setConfig(GridFieldConfig_RecordViewer::create());
        }

        return $form;
    }
}
