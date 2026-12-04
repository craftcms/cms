<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Components;

use CraftCms\Cms\Cp\Concerns\HasDisabled;
use CraftCms\Cms\Cp\Concerns\HasId;
use CraftCms\Cms\Cp\Concerns\HasSize;
use CraftCms\Cms\Cp\Enums\Size;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Controls\Concerns\HasTextExpander;
use Stringable;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * PHP counterpart to the `<craft-input>` web component, mirroring the
 * `_includes/forms/text` template. The native input renders in the light DOM
 * (the web component adopts it as its form control), so input namespacing,
 * form posting and legacy JS hooks (chars-left counters, combobox wiring)
 * keep working.
 *
 *     Input::make()
 *         ->name('siteName')
 *         ->value($site->name)
 *         ->maxlength(255);
 *
 * `size()` is the shared control size (`small`/`medium`/`large`); the native
 * input's character-width `size` attribute is {@see self::inputSize()}.
 *
 * @phpstan-import-type TextExpanderTriggers from HasTextExpander
 *
 * @since 6.0.0
 */
class Input extends ViewComponent
{
    use HasDisabled;
    use HasId;
    use HasSize;

    protected string $type = 'text';

    protected ?string $name = null;

    protected string|int|float|Stringable|null $value = null;

    protected ?int $maxlength = null;

    /** Native input `size` attribute (character width). */
    protected ?int $inputSize = null;

    protected ?string $width = null;

    protected bool $center = false;

    protected bool $monospace = false;

    protected bool $inlineSuffix = false;

    protected bool $hiddenInput = false;

    protected bool $autofocus = false;

    protected bool|string $autocomplete = false;

    protected bool $autocorrect = true;

    protected bool $autocapitalize = true;

    protected bool $readOnly = false;

    protected ?string $title = null;

    protected ?string $placeholder = null;

    protected string|int|float|null $min = null;

    protected string|int|float|null $max = null;

    protected string|int|float|null $step = null;

    protected ?string $inputmode = null;

    protected ?string $orientation = null;

    protected ?string $role = null;

    protected bool|string|null $expanded = null;

    protected string|Stringable|null $prefix = null;

    protected string|Stringable|null $suffix = null;

    protected ?string $descriptionId = null;

    protected bool $showCharsLeft = false;

    protected ?string $labelledBy = null;

    protected ?string $describedBy = null;

    /** @var array<string, mixed> Additional attributes for the native input. */
    protected array $inputAttributes = [];

    /** @var TextExpanderTriggers */
    protected array $textExpanderTriggers = [];

    protected function tagName(): string
    {
        return 'craft-input';
    }

    public function type(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function name(?string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function value(string|int|float|Stringable|null $value): static
    {
        $this->value = $value;

        return $this;
    }

    /**
     * Maximum character count. Reflected on the host, where it also shrinks
     * the control to the expected character width (see {@see self::width()}).
     */
    public function maxlength(?int $maxlength): static
    {
        $this->maxlength = $maxlength;

        return $this;
    }

    /** The native input's character-width `size` attribute. */
    public function inputSize(?int $inputSize): static
    {
        $this->inputSize = $inputSize;

        return $this;
    }

    /**
     * Overrides the inferred width behavior: `full` spans the column despite
     * a `maxlength`; `auto` shrinks to the input's intrinsic width without
     * one.
     */
    public function width(?string $width): static
    {
        $this->width = $width;

        return $this;
    }

    /**
     * @deprecated in 6.0.0. `size('small')` should be used instead.
     */
    public function small(bool $small = true): static
    {
        Deprecator::log('Input::small()', '`CraftCms\Cms\Cp\Components\Input::small()` has been deprecated. `size(\'small\')` should be used instead.');

        if ($small) {
            return $this->size(Size::Small);
        }

        return $this->getSize() === Size::Small->value ? $this->size(null) : $this;
    }

    /** Center-aligns the input text. */
    public function center(bool $center = true): static
    {
        $this->center = $center;

        return $this;
    }

    /** Renders the input value in a monospace font. */
    public function monospace(bool $monospace = true): static
    {
        $this->monospace = $monospace;

        return $this;
    }

    /**
     * Draws suffix content inside the input's border, with no divider before
     * it, leaving a button there at its own size.
     */
    public function inlineSuffix(bool $inlineSuffix = true): static
    {
        $this->inlineSuffix = $inlineSuffix;

        return $this;
    }

    /**
     * Visually hides the control while keeping it form-bound, so its value
     * still submits.
     */
    public function hiddenInput(bool $hiddenInput = true): static
    {
        $this->hiddenInput = $hiddenInput;

        return $this;
    }

    /** Honored only when the current user prefers autofocus (and not on mobile). */
    public function autofocus(bool $autofocus = true): static
    {
        $this->autofocus = $autofocus;

        return $this;
    }

    /** Booleans render as `on`/`off`; strings (e.g. `postal-code`) pass through. */
    public function autocomplete(bool|string $autocomplete): static
    {
        $this->autocomplete = $autocomplete;

        return $this;
    }

    /** `false` renders `autocorrect="off"`; `true` omits the attribute. */
    public function autocorrect(bool $autocorrect = true): static
    {
        $this->autocorrect = $autocorrect;

        return $this;
    }

    /** `false` renders `autocapitalize="none"`; `true` omits the attribute. */
    public function autocapitalize(bool $autocapitalize = true): static
    {
        $this->autocapitalize = $autocapitalize;

        return $this;
    }

    public function readOnly(bool $readOnly = true): static
    {
        $this->readOnly = $readOnly;

        return $this;
    }

    public function title(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function min(string|int|float|null $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(string|int|float|null $max): static
    {
        $this->max = $max;

        return $this;
    }

    public function step(string|int|float|null $step): static
    {
        $this->step = $step;

        return $this;
    }

    public function inputmode(?string $inputmode): static
    {
        $this->inputmode = $inputmode;

        return $this;
    }

    /** Writing direction (`ltr`/`rtl`); defaults to the app locale's orientation. */
    public function orientation(?string $orientation): static
    {
        $this->orientation = $orientation;

        return $this;
    }

    public function role(?string $role): static
    {
        $this->role = $role;

        return $this;
    }

    /** `aria-expanded` state; defaults to `false` when the role is `combobox`. */
    public function expanded(bool|string|null $expanded): static
    {
        $this->expanded = $expanded;

        return $this;
    }

    /**
     * Display-only text rendered in the `prefix` slot, such as a currency
     * symbol, with a hidden description ("Value prefixed by …") linked via
     * `aria-describedby`.
     */
    public function prefix(string|Stringable|null $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    /**
     * Display-only unit suffix rendered in the `suffix` slot, with a hidden
     * description ("Value suffixed by …") linked via `aria-describedby`.
     */
    public function suffix(string|Stringable|null $suffix): static
    {
        $this->suffix = $suffix;

        return $this;
    }

    /** Id of the prefix and suffix description element; defaults to `{id}-desc`, or a generated id without an `id`. */
    public function descriptionId(?string $descriptionId): static
    {
        $this->descriptionId = $descriptionId;

        return $this;
    }

    /**
     * Shows how many characters are left before the `maxlength`, at the end of
     * the input.
     */
    public function showCharsLeft(bool $showCharsLeft = true): static
    {
        $this->showCharsLeft = $showCharsLeft;

        return $this;
    }

    public function labelledBy(?string $labelledBy): static
    {
        $this->labelledBy = $labelledBy;

        return $this;
    }

    public function describedBy(?string $describedBy): static
    {
        $this->describedBy = $describedBy;

        return $this;
    }

    /**
     * Merges additional HTML attributes onto the native input element. These
     * win over the computed defaults, so they can also override things like
     * `type` or `dir`.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function inputAttributes(array $attributes): static
    {
        $this->inputAttributes = Arr::merge(
            static::normalizeClasses($this->inputAttributes),
            static::normalizeClasses($attributes),
        );

        return $this;
    }

    /** @param TextExpanderTriggers $triggers */
    public function textExpanderTriggers(array $triggers): static
    {
        $this->textExpanderTriggers = $triggers;

        return $this;
    }

    #[\Override]
    public function toHtml(): string
    {
        $html = parent::toHtml();

        if ($this->name === null || $this->textExpanderTriggers === []) {
            return $html;
        }

        return $html.Html::tag('craft-text-expander', '', [
            'for' => $this->getId(),
            'triggers' => Json::encode($this->textExpanderTriggers),
        ]);
    }

    #[\Override]
    protected function hostAttributes(): array
    {
        return [
            'maxlength' => $this->maxlength,
            'size' => $this->getSize(),
            'width' => $this->width,
            'center' => $this->center,
            'monospace' => $this->monospace,
            'inline-suffix' => $this->inlineSuffix,
            'hidden-input' => $this->hiddenInput,
            'show-chars-left' => $this->showCharsLeft,
            // The component pushes the host properties it's given onto the
            // slotted input, and styles itself from them. The native input
            // keeps them too, for pre-upgrade correctness (form posts,
            // password masking, CSS).
            'type' => $this->type !== 'text' ? $this->type : null,
            'inputmode' => $this->inputmode,
            'placeholder' => $this->placeholder !== null && $this->placeholder !== '' ? $this->placeholder : null,
            'name' => $this->name !== null && $this->name !== '' ? $this->name : null,
            'disabled' => $this->isDisabled(),
            'readonly' => $this->readOnly,
            'aria-invalid' => $this->inputAttributes['aria-invalid'] ?? null,
        ];
    }

    #[\Override]
    protected function renderSlots(): string
    {
        return $this->descriptionHtml().$this->prefixHtml().$this->inputHtml().$this->suffixHtml().parent::renderSlots();
    }

    protected function inputHtml(): string
    {
        $orientation = $this->getOrientation();
        $expanded = $this->expanded ?? ($this->role === 'combobox' ? false : null);

        $attributes = Arr::merge([
            'slot' => 'input',
            'type' => $this->type,
            'id' => $this->getId(),
            'class' => array_filter([
                'text',
                $this->inputSize === null ? 'fullwidth' : null,
                'form-control',
            ]),
            'inputmode' => $this->inputmode,
            'size' => $this->inputSize,
            'name' => $this->name,
            'value' => $this->value !== null ? (string) $this->value : null,
            'maxlength' => $this->maxlength,
            'autofocus' => $this->autofocus
                && (currentUserElement()?->getAutofocusPreferred() ?? false)
                && ! request()->isMobileBrowser(true),
            'autocomplete' => is_bool($this->autocomplete) ? ($this->autocomplete ? 'on' : 'off') : $this->autocomplete,
            'autocorrect' => $this->autocorrect ? null : 'off',
            'autocapitalize' => $this->autocapitalize ? null : 'none',
            'disabled' => $this->isDisabled(),
            'readonly' => $this->readOnly,
            'title' => $this->title,
            'placeholder' => $this->placeholder,
            'step' => $this->step,
            'min' => $this->min,
            'max' => $this->max,
            'dir' => $orientation,
            'role' => $this->role,
            'aria' => [
                'labelledby' => $this->labelledBy,
                'describedby' => implode(' ', array_filter([
                    $this->describedBy,
                    $this->hasPrefix() || $this->hasSuffix() ? $this->getDescriptionId() : null,
                ])) ?: null,
                'expanded' => is_bool($expanded) ? ($expanded ? 'true' : 'false') : $expanded,
            ],
            'data' => [
                'show-chars-left' => $this->showCharsLeft ?: null,
            ],
        ], $this->inputAttributes);

        return Html::tag('input', '', $attributes);
    }

    /**
     * Renders the hidden description the input's `aria-describedby` points
     * at, saying which prefix and suffix surround the value (mirroring the
     * legacy markup).
     */
    protected function descriptionHtml(): string
    {
        if (! $this->hasPrefix() && ! $this->hasSuffix()) {
            return '';
        }

        $text = implode(' ', array_filter([
            $this->hasPrefix() ? t('Value prefixed by “{prefix}”.', ['prefix' => (string) $this->prefix]) : null,
            $this->hasSuffix() ? t('Value suffixed by “{suffix}”.', ['suffix' => (string) $this->suffix]) : null,
        ]));

        return Html::tag('span', Html::encode($text), [
            'id' => $this->getDescriptionId(),
            'hidden' => true,
        ]);
    }

    /** Renders the prefix into the web component's `prefix` slot. */
    protected function prefixHtml(): string
    {
        if (! $this->hasPrefix()) {
            return '';
        }

        return Html::tag('div', Html::encode((string) $this->prefix), [
            'slot' => 'prefix',
            'class' => ['label', 'light'],
            'aria' => ['hidden' => 'true'],
        ]);
    }

    /** Renders the suffix into the web component's `suffix` slot. */
    protected function suffixHtml(): string
    {
        if (! $this->hasSuffix()) {
            return '';
        }

        return Html::tag('div', Html::encode((string) $this->suffix), [
            'slot' => 'suffix',
            'class' => ['label', 'light'],
            'aria' => ['hidden' => 'true'],
        ]);
    }

    protected function hasPrefix(): bool
    {
        return $this->prefix !== null && (string) $this->prefix !== '';
    }

    protected function hasSuffix(): bool
    {
        return $this->suffix !== null && (string) $this->suffix !== '';
    }

    protected function getDescriptionId(): ?string
    {
        if ($this->descriptionId !== null) {
            return $this->descriptionId;
        }

        $id = $this->getId();

        return $id !== null ? "$id-desc" : $this->descriptionId = sprintf('input-desc-%s', mt_rand());
    }

    protected function getOrientation(): string
    {
        return (string) (
            $this->orientation
            ?? $this->inputAttributes['dir']
            ?? I18N::getLocale()->getOrientation()
        );
    }
}
