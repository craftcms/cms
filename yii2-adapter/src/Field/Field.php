<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Field;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\Field as CoreField;
use CraftCms\Cms\Support\Html;
use CraftCms\Yii2Adapter\Field\Concerns\LegacyFieldControl;
use CraftCms\Yii2Adapter\Field\Concerns\LegacyFieldHtml;
use CraftCms\Yii2Adapter\Field\Contracts\LegacyField;
use CraftCms\Yii2Adapter\Ui\Concerns\LegacySettingsUi;
use CraftCms\Yii2Adapter\Ui\Contracts\LegacySettingsComponent;
use CraftCms\Yii2Adapter\Ui\LegacyHtml;

abstract class Field extends CoreField implements LegacyField, LegacySettingsComponent
{
    use LegacyFieldControl;
    use LegacyFieldHtml;
    use LegacySettingsUi;

    public function __construct($config = [])
    {
        parent::__construct($config);
        $this->init();
    }

    /**
     * Initializes the field after it’s configured, as Yii’s `BaseObject` did.
     */
    public function init(): void
    {
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        return parent::normalizeValueFromRequest(app(LegacyHtml::class)->capturedFieldValue($value, $this->handle, $element?->getFieldParamNamespace()), $element);
    }

    public function getSettingsHtml(): ?string
    {
        return null;
    }

    public function getReadOnlySettingsHtml(): ?string
    {
        return Html::disableInputs(fn(): ?string => $this->getSettingsHtml());
    }
}
