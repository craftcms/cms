<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use CommerceGuys\Addressing\Country\Country as CountryModel;
use CommerceGuys\Addressing\Exception\UnknownCountryException;
use CraftCms\Cms\Address\Addresses;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\Conditions\CountryFieldConditionRule;
use CraftCms\Cms\Field\Contracts\InlineEditableFieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use Override;

use function CraftCms\Cms\t;

/**
 * Country represents a Country field.
 *
 * @since 6.0.0
 */
class Country extends Field implements InlineEditableFieldInterface, InputSchemaFieldInterface, MergeableFieldInterface
{
    #[Override]
    public static function displayName(): string
    {
        return t('Country');
    }

    #[Override]
    public static function icon(): string
    {
        return 'flag';
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%s|null', CountryModel::class);
    }

    #[Override]
    public static function dbType(): string
    {
        return Query::TYPE_STRING;
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element = null): mixed
    {
        if ($value instanceof CountryModel) {
            return $value;
        }

        if (! is_string($value) || $value === '' || strtolower($value) === '__blank__') {
            return null;
        }

        try {
            return app(Addresses::class)->getCountryRepository()->get($value, app()->getLocale());
        } catch (UnknownCountryException) {
            return null;
        }
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $options = collect(app(Addresses::class)->getCountryList(app()->getLocale()))
            ->map(fn (string $label, string $value): array => ['label' => $label, 'value' => $value])
            ->values()
            ->all();

        return Choice::make($context->path)
            ->options($options)
            ->value($this->serializeValue($context->value, $context->element));
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element = null): mixed
    {
        /** @var CountryModel|null $value */
        return $value?->getCountryCode();
    }

    public function getElementConditionRuleType(): string
    {
        return CountryFieldConditionRule::class;
    }

    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        /** @var CountryModel|null $value */
        return $value?->getName() ?? '';
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (! $value) {
            $countries = app(Addresses::class)->getCountryRepository()->getList(app()->getLocale());
            $value = $countries[array_rand($countries)];
        } else {
            if ($value instanceof CountryModel) {
                $value = $value->getName();
            }
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public function getInputSchema(): array
    {
        return ['type' => 'string'];
    }
}
