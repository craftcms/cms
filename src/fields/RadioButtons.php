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
        if ($this->selectsDefaultInstead($value)) {
            // Compare the default against the stored value, so it gets saved even if it's left selected
            Craft::$app->getView()->setInitialDeltaValue($this->handle, $value->value);
            // Encoded, so option values such as `[1,2]` aren't read as serialized input
            $value = $this->normalizeValue($this->encodeValue($this->defaultValue()), null);
        } elseif (!$value->valid && !$this->customOptions) {
            Craft::$app->getView()->setInitialDeltaValue($this->handle, null);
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
        $default = $this->defaultValue();

        if ($value->valid || $default === null) {
            return false;
        }

        if ($value->value === null || $value->value === '') {
            // A blank default option is already selected for an empty value
            return $default !== '';
        }

        return !$this->customOptions;
    }
}
