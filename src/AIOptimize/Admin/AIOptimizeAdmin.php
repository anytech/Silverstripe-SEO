<?php

namespace Anytech\SEO\AIOptimize\Admin;

use Anytech\SEO\AIOptimize\Model\AISettings;
use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormAction;

class AIOptimizeAdmin extends ModelAdmin {
    private static $menu_title = 'AI Optimize';
    private static $url_segment = 'ai-optimize';
    private static $menu_icon_class = 'font-icon-rocket';

    private static $managed_models = [
        AIOptimizeTarget::class => [
            'title' => 'Targets',
        ],
        AISettings::class => [
            'title' => 'Settings',
        ],
    ];

    private static $allowed_actions = [
        'doSaveSettings',
    ];

    public function canView($member = null) {
        return AISettings::current()->EnableAIOptimize && parent::canView($member);
    }

    public function getEditForm($id = null, $fields = null) {
        // Render the singleton settings record as a direct form, not a one-row grid.
        if ($this->getModelClass() === AISettings::class) {
            $settings = AISettings::current();
            $form = Form::create(
                $this,
                'EditForm',
                $settings->getCMSFields(),
                FieldList::create(
                    FormAction::create('doSaveSettings', 'Save')->addExtraClass('btn-primary font-icon-save')
                )
            )->setHTMLID('Form_EditForm');
            $form->loadDataFrom($settings);
            $form->setTemplate($this->getTemplatesWithSuffix('_EditForm'));
            return $form;
        }

        return parent::getEditForm($id, $fields);
    }

    public function doSaveSettings($data, $form) {
        $settings = AISettings::current();
        $form->saveInto($settings);
        $settings->write();
        $form->sessionMessage('Settings saved', 'good');
        return $this->redirectBack();
    }
}
