<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\fields;

use Craft;
use craft\base\ElementInterface;
use craft\base\SortableFieldInterface;
use craft\enums\AttributeStatus;
use craft\fields\data\SingleOptionFieldData;

/**
 * RadioButtons represents a Radio Buttons field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class RadioButtons extends BaseOptionsField implements SortableFieldInterface
{
    protected static bool $allowCustomOptions = true;

    protected static bool $optionIcons = true;

    protected static bool $optionColors = true;

    public static function displayName(): string
    {
        return Craft::t('app', 'Radio Buttons');
    }

    public static function icon(): string
    {
        return 'circle-dot';
    }

    public function useFieldset(): bool
    {
        return true;
    }

    public function getStatus(ElementInterface $element): ?array
    {
        // If the default option is going to be selected in place of an empty or invalid value (via inputHtml()),
        // preemptively mark the field as modified
        /** @var SingleOptionFieldData $value */
        $value = $element->getFieldValue($this->handle);

        if ($this->selectsDefaultInstead($value)) {
            return [
                AttributeStatus::Modified,
                Craft::t('app', 'This field has been modified.'),
            ];
        }

        return parent::getStatus($element);
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        /** @var SingleOptionFieldData $value */
        $selectDefault = $this->selectsDefaultInstead($value);

        if ($selectDefault || (!$value->valid && !$this->customOptions)) {
            Craft::$app->getView()->setInitialDeltaValue($this->handle, null);
        }

        if ($selectDefault) {
            $value = $this->normalizeValue($this->defaultValue(), null);
        }

        $options = $this->translatedOptions(true, $value, $element);
        if ($this->customOptions && $value->valid) {
            // Add the custom option
            $options[] = [
                'label' => null,
                'value' => '',
                'custom' => true,
            ];
        }

        return Craft::$app->getView()->renderTemplate('_includes/forms/radioGroup.twig', [
            'describedBy' => $this->describedBy,
            'name' => $this->handle,
            'value' => $this->encodeValue($value),
            'options' => $options,
        ]);
    }

    protected function optionsSettingLabel(): string
    {
        return Craft::t('app', 'Radio Button Options');
    }

    /**
     * Returns whether the default option should be selected in place of the given value,
     * because the value is empty or doesn’t match an option (and isn’t a custom option).
     */
    private function selectsDefaultInstead(SingleOptionFieldData $value): bool
    {
        if ($value->valid || $this->defaultValue() === null) {
            return false;
        }

        return !$this->customOptions || $value->value === null || $value->value === '';
    }
}
