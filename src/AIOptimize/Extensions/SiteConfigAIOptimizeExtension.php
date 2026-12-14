<?php

namespace Anytech\SEO\AIOptimize\Extensions;

use Anytech\SEO\AIOptimize\Model\AISettings;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\HeaderField;

class SiteConfigAIOptimizeExtension extends Extension {

    public function updateCMSFields(FieldList $fields) {
        if (!AISettings::tableExists()) {
            return;
        }
        $fields->addFieldToTab('Root.SEO', HeaderField::create(false, 'AI Optimize'));
        $fields->addFieldToTab('Root.SEO', CheckboxField::create('EnableAIOptimize', 'Enable AI Optimize'));
    }

    public function getEnableAIOptimize() {
        return AISettings::current()->EnableAIOptimize;
    }

    public function setEnableAIOptimize($value) {
        $settings = AISettings::current();
        $settings->EnableAIOptimize = $value;
        $settings->write();
    }

    public function getAIProvider() {
        return AISettings::current()->AIProvider;
    }

    public function getAIModel() {
        return AISettings::current()->AIModel;
    }

    public function getAITemperature() {
        return AISettings::current()->AITemperature;
    }

    public function getAIMaxTokens() {
        return AISettings::current()->AIMaxTokens;
    }

    public function getAIRateLimitDelay() {
        return AISettings::current()->AIRateLimitDelay;
    }

    public function getAIRequestTimeout() {
        return AISettings::current()->AIRequestTimeout;
    }

    public function getAIRetryAttempts() {
        return AISettings::current()->AIRetryAttempts;
    }

    public function getAIRetryBaseDelay() {
        return AISettings::current()->AIRetryBaseDelay;
    }

    public function getAIMaxSearchUses() {
        return AISettings::current()->AIMaxSearchUses;
    }

    public function getGSCProperty() {
        return AISettings::current()->GSCProperty;
    }

    public function getGSCLastSynced() {
        return AISettings::current()->GSCLastSynced;
    }

    public function getAIContext() {
        return AISettings::current()->AIContext;
    }

    public function getAIAutoApply() {
        return AISettings::current()->AIAutoApply;
    }

    public function getAIBatchSize() {
        return AISettings::current()->AIBatchSize;
    }

    public function getAIMinImpressions() {
        return AISettings::current()->AIMinImpressions;
    }

    public function getAIPositionMin() {
        return AISettings::current()->AIPositionMin;
    }

    public function getAIPositionMax() {
        return AISettings::current()->AIPositionMax;
    }

    public function getAICooldownDays() {
        return AISettings::current()->AICooldownDays;
    }

    public function getAIGrowthThreshold() {
        return AISettings::current()->AIGrowthThreshold;
    }
}
