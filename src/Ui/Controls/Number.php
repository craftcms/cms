<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Controls;

use CraftCms\Cms\Cp\Components\Select;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class Number extends Text
{
    #[\Override]
    protected string $inputType = 'number';

    private ?int $size = null;

    private ?string $locale = null;

    /**
     * @var list<array{label: string, value: string}>|null
     */
    private ?array $units = null;

    private ?string $unitLabel = null;

    #[\Override]
    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        $units = $control->props['units'] ?? null;

        if ($units !== null) {
            return self::renderWithUnitHtml($control, $value, $units, $attributes, $renderer);
        }

        // A bare number is raw, even beside a locale, so it's posted without one.
        if (! isset($control->props['locale']) || ! is_array($value)) {
            return parent::renderHtml($control, $value, $attributes, $renderer);
        }

        $name = $attributes['name'];
        $input = parent::renderHtml($control, $value['value'] ?? null, $name === null ? $attributes : ['name' => "{$name}[value]"] + $attributes, $renderer);

        return $name === null
            ? $input
            : Html::hiddenInput("{$name}[locale]", $value['locale'] ?? $control->props['locale'])->render().$input;
    }

    /**
     * Renders the input with its unit: as a suffix when there's only one, and otherwise as a select in the field's suffix slot.
     *
     * @param  list<array{label: string, value: string}>  $units
     * @param  array<string, mixed>  $attributes
     */
    private static function renderWithUnitHtml(ControlPayload $control, mixed $value, array $units, array $attributes, UiHtmlRenderer $renderer): string
    {
        // A number without a locale is raw, even beside one, so it's posted without one.
        $locale = isset($control->props['locale']) && is_array($value) ? ($value['locale'] ?? null) : null;
        $value = is_array($value) ? $value : ['value' => $value];
        $name = $attributes['name'];
        $unit = $value['unit'] ?? $units[0]['value'] ?? null;

        $html = parent::renderHtml($control, $value['value'] ?? null, $name === null ? $attributes : ['name' => "{$name}[value]"] + $attributes, $renderer);
        $hiddenInputs = $name !== null && $locale !== null ? Html::hiddenInput("{$name}[locale]", $locale)->render() : '';

        // A single unit is shown as the input's suffix (see props()), and a read-only select isn't posted
        if ($name !== null && (count($units) === 1 || $attributes['readonly'])) {
            $hiddenInputs .= Html::hiddenInput("{$name}[unit]", $unit)->render();
        }

        $select = count($units) > 1 ? Select::make()
            ->name($name === null || $attributes['readonly'] ? null : "{$name}[unit]")
            ->options($units)
            ->value($unit)
            ->label($control->props['unitLabel'] ?? t('Unit'))
            ->labelSrOnly()
            ->disabled($attributes['disabled'] || $attributes['readonly'])
            ->attributes(['slot' => 'suffix', 'class' => 'ms-xs'])
            ->toHtml() : '';

        // The input comes first, so it takes the field's `input` slot and keeps the field's label, instructions, and
        // errors. The select goes in the field's suffix slot, as NumberControl.vue places it.
        return $html.$select.$hiddenInputs;
    }

    #[\Override]
    public function component(): string
    {
        return 'craft:number';
    }

    #[\Override]
    public function size(?int $size): static
    {
        $this->size = $size;

        return $this;
    }

    /**
     * Sets the locale the value is formatted in, such as `1,234.5` for `en-US`.
     *
     * The value is then held and posted as `value` and `locale` keys, so it can be read back with
     * `I18N::normalizeNumber()`. A bare number is still treated as raw.
     */
    public function locale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    /**
     * Sets the units authors can choose from, beside the number, with the first one chosen by default.
     *
     * The value is then held and posted with a `unit` key, alongside its `value` key.
     *
     * @param  list<array{label: string, value: string}>|null  $units
     * @param  string|null  $label  The unit menu's accessible name, such as “Weight unit”. Defaults to “Unit”.
     */
    public function units(?array $units, ?string $label = null): static
    {
        $this->units = $units;
        $this->unitLabel = $label;

        return $this;
    }

    #[\Override]
    public function props(mixed $value = null): array
    {
        return array_filter([
            ...parent::props($value),
            'size' => $this->size,
            'locale' => $this->locale,
            'units' => $this->units,
            'unitLabel' => $this->unitLabel,
            // A single unit is shown as the input's suffix
            ...(count($this->units ?? []) === 1 ? ['suffix' => $this->units[0]['label']] : []),
        ], fn (mixed $value): bool => $value !== null);
    }
}
