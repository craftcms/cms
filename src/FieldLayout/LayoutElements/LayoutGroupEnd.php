<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements;

use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Node;
use Override;

/**
 * LayoutGroupEnd marks where a {@see LayoutGroup}’s elements end.
 *
 * The field layout designer adds and moves it along with its group, and never shows it.
 *
 * @since 6.0.0
 */
class LayoutGroupEnd extends FieldLayoutElement
{
    public static function make(): static
    {
        $element = app(static::class);
        $element->uid = Str::uuid()->toString();

        return $element;
    }

    #[Override]
    public function isMultiInstance(): bool
    {
        return true;
    }

    /** The field layout designer reads it to nest the group’s elements, then removes it. */
    public function selectorHtml(): string
    {
        return Html::tag('template', '', ['class' => 'fld-group-end']);
    }

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?Node
    {
        return null;
    }
}
