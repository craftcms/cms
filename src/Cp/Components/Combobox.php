<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Components;

use CraftCms\Cms\Cp\Concerns\HasDisabled;
use CraftCms\Cms\Cp\Concerns\HasId;
use CraftCms\Cms\Support\Json;
use InvalidArgumentException;

/**
 * PHP counterpart to the `<craft-combobox>` web component.
 *
 * @since 6.0.0
 */
class Combobox extends ViewComponent
{
    use HasDisabled;
    use HasId;

    protected ?string $name = null;

    /** @var string|list<string>|null */
    protected string|array|null $value = null;

    protected bool $multiple = false;

    /** @var list<array<string, mixed>> */
    protected array $options = [];

    protected ?string $placeholder = null;

    protected bool $required = false;

    protected bool $readOnly = false;

    protected int $limit = 150;

    protected bool $clearable = false;

    protected bool $requireOptionMatch = false;

    protected bool $showAllOnEmpty = false;

    protected bool $showSelectedHint = false;

    protected bool $monospace = false;

    protected ?string $orientation = null;

    protected ?string $describedBy = null;

    protected ?string $labelledBy = null;

    protected function tagName(): string
    {
        return 'craft-combobox';
    }

    public function name(?string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /** @param string|list<string>|null $value */
    public function value(string|array|null $value): static
    {
        $this->value = $value;

        return $this;
    }

    /** @param list<array<string, mixed>> $options */
    public function options(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function required(bool $required = true): static
    {
        $this->required = $required;

        return $this;
    }

    public function readOnly(bool $readOnly = true): static
    {
        $this->readOnly = $readOnly;

        return $this;
    }

    public function limit(int $limit): static
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Combobox limits must be at least 1.');
        }

        $this->limit = $limit;

        return $this;
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        return $this;
    }

    public function clearable(bool $clearable = true): static
    {
        $this->clearable = $clearable;

        return $this;
    }

    public function requireOptionMatch(bool $requireOptionMatch = true): static
    {
        $this->requireOptionMatch = $requireOptionMatch;

        return $this;
    }

    public function showAllOnEmpty(bool $showAllOnEmpty = true): static
    {
        $this->showAllOnEmpty = $showAllOnEmpty;

        return $this;
    }

    /** Renders the textbox value in a monospace font. */
    public function monospace(bool $monospace = true): static
    {
        $this->monospace = $monospace;

        return $this;
    }

    public function showSelectedHint(bool $showSelectedHint = true): static
    {
        $this->showSelectedHint = $showSelectedHint;

        return $this;
    }

    public function orientation(?string $orientation): static
    {
        $this->orientation = $orientation;

        return $this;
    }

    public function describedBy(?string $describedBy): static
    {
        $this->describedBy = $describedBy;

        return $this;
    }

    /**
     * Names the element labelling this combobox, for a caller that provides the
     * label itself rather than through the `label` slot — a table column
     * heading, say.
     */
    public function labelledBy(?string $labelledBy): static
    {
        $this->labelledBy = $labelledBy;

        return $this;
    }

    #[\Override]
    protected function hostAttributes(): array
    {
        return [
            'id' => $this->getId(),
            'name' => $this->name,
            'multiple' => $this->multiple,
            'value' => $this->multiple ? Json::encode($this->value ?? []) : $this->value,
            'options' => Json::encode($this->options),
            'placeholder' => $this->placeholder,
            'required' => $this->required,
            'readonly' => $this->readOnly,
            'disabled' => $this->isDisabled(),
            'limit' => $this->limit,
            'clearable' => $this->clearable,
            'require-option-match' => $this->requireOptionMatch,
            'show-all-on-empty' => $this->showAllOnEmpty,
            'show-selected-hint' => $this->showSelectedHint,
            'monospace' => $this->monospace,
            'dir' => $this->orientation,
            'aria' => [
                'describedby' => $this->describedBy,
                'labelledby' => $this->labelledBy,
            ],
        ];
    }
}
