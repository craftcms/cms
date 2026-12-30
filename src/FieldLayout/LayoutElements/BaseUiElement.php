<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements;

use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Html;
use Override;

use function CraftCms\Cms\t;

/**
 * BaseUiElement is the base class for UI elements that can be included in field layouts.
 *
 * @since 6.0.0
 */
abstract class BaseUiElement extends FieldLayoutElement
{
    #[Override]
    public function isMultiInstance(): bool
    {
        return true;
    }

    public function selectorHtml(): string
    {
        $icon = $this->selectorIcon();
        $label = $this->selectorLabel();

        return
            Html::beginTag('div', [
                'class' => 'fld-ui-element',
                'data' => [
                    'type' => str_replace('\\', '-', static::class),
                ],
            ]).
            Html::beginTag('div', ['class' => 'fld-element-icon']).
            ($icon ? Icons::svg($icon, $label) : Icons::fallbackSvg($label)).
            Html::endTag('div'). // .fld-element-icon
            Html::beginTag('div', ['class' => 'field-name']).
            Html::beginTag('div', Arr::merge(
                ['class' => ['fld-element-label']],
                $this->selectorLabelAttributes(),
            )).
            Html::tag('h4', Html::encode($label)).
            $this->selectorIndicatorHtml().
            Html::endTag('div'). // .fld-element-label
            Html::endTag('div'). // .field-name
            Html::endTag('div'); // .fld-ui-element
    }

    /**
     * Returns the selector label.
     */
    abstract protected function selectorLabel(): string;

    /**
     * Returns the HTML for the indicators beside the selector label.
     */
    protected function selectorIndicatorHtml(): string
    {
        return $this->hasConditions() ? Html::tag('div', Icons::svg('diamond'), [
            'class' => ['cp-icon', 'puny', 'orange'],
            'title' => t('This element is conditional'),
            'aria' => ['label' => t('This element is conditional')],
        ]) : '';
    }

    /**
     * Returns the selector label HTML attributes.
     *
     * @return array{class?: list<string>}
     */
    protected function selectorLabelAttributes(): array
    {
        return [];
    }

    /**
     * Returns the UI element’s SVG icon, if it has one.
     *
     * The returned icon can be a system icon’s name (e.g. `'whiskey-glass-ice'`),
     * the path to an SVG file, or raw SVG markup.
     *
     * System icons can be found in `src/icons/solid/`.
     */
    protected function selectorIcon(): ?string
    {
        return null;
    }
}
