<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Conditions\TextFieldConditionRule;
use CraftCms\Cms\Field\Contracts\InlineEditableFieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\MaskableFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Support\Facades\Security;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Override;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Email represents an Email field.
 *
 * @since 6.0.0
 */
class Email extends Field implements InlineEditableFieldInterface, InputSchemaFieldInterface, MaskableFieldInterface, MergeableFieldInterface
{
    #[Override]
    public static function isSensitiveByDefault(): bool
    {
        return true;
    }

    #[Override]
    public static function exportMasks(): array
    {
        return array_map(fn (array $mask): array => $mask['value'] === self::EXPORT_MASK_REDACT
            ? [...$mask, 'info' => t('Replace the value with <code>redacted@example.invalid</code>.')]
            : $mask, parent::exportMasks());
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Email');
    }

    #[Override]
    public static function icon(): string
    {
        return 'at';
    }

    #[Override]
    public static function phpType(): string
    {
        return 'string|null';
    }

    #[Override]
    public static function dbType(): string
    {
        return Query::TYPE_STRING;
    }

    /**
     * @var string|null The input’s placeholder text
     */
    public ?string $placeholder = null;

    public function __construct($config = [])
    {
        if (($config['placeholder'] ?? null) === '') {
            unset($config['placeholder']);
        }
        parent::__construct($config);
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return Ui::make([
            UiField::make(t('Placeholder Text'))
                ->instructions(t('The text that will be shown if the field doesn’t have a value.'))
                ->control(Text::make('placeholder')->value($this->placeholder)),
        ]);
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        return Text::make($context->path)
            ->inputType('email')
            ->placeholder(t($this->placeholder, category: 'site'))
            ->value($context->value);
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element = null): mixed
    {
        return $value !== '' ? $value : null;
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element = null): mixed
    {
        return $value !== null ? Str::idnToUtf8Email($value) : null;
    }

    #[Override]
    public function prepareForElementValidation(mixed $value): mixed
    {
        if (is_string($value)) {
            return trim($value);
        }

        return $value;
    }

    /** @return list<string> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        return [
            'email:rfc',
        ];
    }

    /**
     * Returns an address on the reserved `example.invalid` domain, which can never receive email.
     */
    public function redactValue(mixed $value, ?ElementInterface $element): mixed
    {
        return in_array($value, [null, ''], true) ? $value : 'redacted@example.invalid';
    }

    /**
     * Returns the hash as an address on the reserved `example.invalid` domain, which can never receive email. The
     * hash is 64 characters, the most an address allows before the `@`.
     */
    public function hashValue(mixed $value, ?ElementInterface $element): mixed
    {
        return in_array($value, [null, ''], true)
            ? $value
            : Security::exportHash($this->serializeValue($value, $element)).'@example.invalid';
    }

    public function getElementConditionRuleType(): string
    {
        return TextFieldConditionRule::class;
    }

    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        if (! $value) {
            return '';
        }
        $value = Html::encode($value);

        return Html::tag('craft-link', "<a href=\"mailto:$value\">$value</a>");
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (! $value) {
            $value = currentUser()?->asElement()->email;
        }

        return $this->getPreviewHtml($value, $element ?? new Entry);
    }

    /** @return array<string, mixed> */
    public function getInputSchema(): array
    {
        return ['type' => 'string', 'format' => 'email'];
    }
}
