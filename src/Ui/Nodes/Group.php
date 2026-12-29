<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Cp\Components\FieldGroup;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\FieldGridItem;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\Nodes\Concerns\HasFieldPresentation;
use CraftCms\Cms\Ui\Nodes\Concerns\HasLayout;
use CraftCms\Cms\Ui\Nodes\Concerns\HasVisibility;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * A labelled container whose children lay out on a `<craft-field-group>` grid.
 *
 * Children resolve at the surrounding namespace, so each child Control keeps
 * the path it declares and the Group contributes nothing to the Ui's values.
 *
 * Two appearances:
 *
 * - **Section** (default) — a `<div>`, under its label as a heading, or a
 *   `<craft-disclosure>` when {@see self::collapsible()}. For a run of
 *   settings under a heading (“Advanced”). A {@see self::fieldset()} makes it
 *   a `<fieldset>` with the label as its `<legend>`. A collapsible section
 *   that's also a {@see self::heading()} keeps its label a heading.
 * - **Field** ({@see self::asField()}) — a `<craft-field>` in fieldset mode,
 *   for several inputs that make up *one* logical field (“Asset Location” over
 *   a source select and a subpath input). Presentation settings from
 *   HasFieldPresentation apply to this appearance, and the label reads as
 *   a field label rather than a heading.
 *
 * Field appearance renders `role="group"` + `aria-labelledby` rather than a
 * `label[for]`, since one label can't address several inputs — the ARIA17
 * equivalent of the `<fieldset>`/`<legend>` technique (H71). Both are
 * sufficient for WCAG 1.3.1 and 3.3.2. Note that a group name *supplements*
 * per-control labels rather than replacing them, so children still need their
 * own accessible names.
 *
 * @since 6.0.0
 */
class Group extends Container implements FieldGridItem
{
    use HasFieldPresentation;
    use HasLayout;
    use HasVisibility;

    private bool $collapsible = false;

    private bool $expanded = false;

    private bool $heading = false;

    private bool $asField = false;

    private bool $fieldset = false;

    /** How many labelled sections the one being rendered is inside. */
    private static int $sectionDepth = 0;

    private ?int $width = null;

    /** @var list<string>|null */
    private ?array $dependsOn = null;

    private ?string $outlet = null;

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        $label = $node->props['label'] ?? null;

        if ($node->props['asField'] ?? false) {
            return self::fieldHtml($node, $payload, $renderer);
        }

        $collapsible = $node->props['collapsible'] ?? false;
        $heading = $collapsible && ($node->props['heading'] ?? false);
        $section = $label && (! $collapsible || $heading);
        // Nested sections take the next heading level down.
        $level = min(2 + self::$sectionDepth, 6);

        if ($section) {
            self::$sectionDepth++;
        }

        try {
            $children = self::childrenHtml($node, $payload, $renderer, [
                'slot' => $collapsible ? 'content' : null,
            ]);
        } finally {
            if ($section) {
                self::$sectionDepth--;
            }
        }

        $attributes = [
            'data-ui-node' => $node->uid,
            ...self::visibilityAttributes($node->props),
        ];

        if (isset($node->props['width'])) {
            $attributes['class'] = trim(($attributes['class'] ?? '')." width-{$node->props['width']}");
        }

        if ($heading) {
            $fieldNames = implode(', ', array_unique(array_filter(self::fieldLabels($node->children ?? []))));

            if ($fieldNames !== '') {
                // Wrapped, as the page's styles for the names would beat the disclosure's for hiding its summary.
                $children = Html::tag('div', Html::tag('span', Html::encode($fieldNames), [
                    'class' => 'group-field-names',
                ]), ['slot' => 'summary']).$children;
            }
        }

        if ($collapsible) {
            return Html::tag('craft-disclosure', $children, [
                'label' => $label,
                // Without the Vue form, nothing would point to an error in a closed group.
                'open' => ($node->props['expanded'] ?? false) || $renderer->nodeHasErrors($node, $payload),
                'heading-level' => $heading ? $level : null,
                'appearance' => $heading ? 'plain' : null,
                'searchable' => $heading,
                ...$attributes,
            ]);
        }

        if (! $label) {
            return Html::tag('div', $children, $attributes);
        }

        if ($node->props['fieldset'] ?? false) {
            return Html::tag('fieldset', Html::tag('legend', Html::encode($label)).$children, $attributes);
        }

        return Html::tag('div', Html::tag("h$level", Html::encode($label), ['class' => 'group-label']).$children, $attributes);
    }

    /**
     * The labels of the visible fields among the nodes, including ones in groups, but not ones nested in a field.
     * Matches `fields` in `GroupNode.vue`.
     *
     * @param  list<NodePayload>  $nodes
     * @return list<string>
     */
    private static function fieldLabels(array $nodes): array
    {
        return array_merge(...array_map(function (NodePayload $node): array {
            if (($node->props['hidden'] ?? false) || $node->type === HiddenField::class) {
                return [];
            }

            if ($node->control !== null || ($node->props['asField'] ?? false)) {
                return [(string) ($node->props['label'] ?? '')];
            }

            return self::fieldLabels($node->children ?? []);
        }, $nodes));
    }

    /**
     * The group’s children: on the field grid, or in the group’s layout when it has one.
     *
     * @param  array<string, mixed>  $attributes
     */
    private static function childrenHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer, array $attributes = []): string
    {
        $html = $renderer->renderNodes($node->children ?? [], $payload);
        $layout = $node->props['layout'] ?? null;

        if ($layout !== null) {
            return Html::tag('div', $html, [...$attributes, ...self::layoutAttributes($layout)]);
        }

        return FieldGroup::make()
            ->children([new HtmlString($html)])
            ->attributes($attributes)
            ->toHtml();
    }

    /** @param list<Node> $children */
    public static function make(string $uid, array $children = []): self
    {
        return new self($uid, $children);
    }

    /** Section appearance only; ignored when {@see self::asField()} is set. */
    public function collapsible(bool $collapsible = true): static
    {
        $this->collapsible = $collapsible;

        return $this;
    }

    /** Section appearance only; ignored unless the group is {@see self::collapsible()}. */
    public function expanded(bool $expanded = true): static
    {
        $this->expanded = $expanded;

        return $this;
    }

    /**
     * Puts a collapsible group's button in a heading, for one that divides up a
     * form rather than tucking away a few settings. While it's closed, the
     * names of its fields show under the heading. In forms rendered with Vue,
     * each person's open and closed ones are remembered. Ignored unless the group is
     * {@see self::collapsible()}, as other sections' labels are already headings.
     */
    public function heading(bool $heading = true): static
    {
        $this->heading = $heading;

        return $this;
    }

    /**
     * Makes a labelled section a `<fieldset>`, with its label as the `<legend>`,
     * for related inputs that answer one question. Otherwise the label is a heading.
     */
    public function fieldset(bool $fieldset = true): static
    {
        $this->fieldset = $fieldset;

        return $this;
    }

    /**
     * Renders the group as one field rather than a section — see the class
     * docblock. Takes precedence over {@see self::collapsible()}.
     */
    public function asField(bool $asField = true): static
    {
        $this->asField = $asField;

        return $this;
    }

    /** How wide the group itself should be within its own container. */
    public function width(FieldWidth|int|null $width): static
    {
        $this->width = $width instanceof FieldWidth ? $width->value : $width;

        return $this;
    }

    /**
     * Renders the group in a named outlet elsewhere in the form, when one is
     * present, such as the field layout designer's Appearance tab
     * (`field-layout-designer.appearance`). Without one, it renders in place.
     *
     * Outlets are only filled when the form is rendered by Vue; server-rendered
     * HTML always renders the group in place.
     */
    public function outlet(?string $outlet): static
    {
        $this->outlet = $outlet;

        return $this;
    }

    /**
     * Shows a loading state while the reactive control at this absolute path refreshes the Ui.
     *
     * @param  string|list<string>  $path
     */
    public function dependsOn(string|array $path): static
    {
        $segments = is_string($path) ? explode('.', $path) : array_values($path);

        if ($segments === [] || ! array_all($segments, fn (mixed $segment): bool => is_string($segment) && $segment !== '')) {
            throw new InvalidArgumentException('Group loading paths must contain non-empty string segments.');
        }

        $this->dependsOn = $segments;

        return $this;
    }

    public function component(): string
    {
        return 'craft:group';
    }

    public function props(): array
    {
        return [
            'label' => $this->label,
            ...($this->collapsible && ! $this->asField ? ['collapsible' => true] : []),
            ...($this->collapsible && ! $this->asField && $this->expanded ? ['expanded' => true] : []),
            ...($this->collapsible && ! $this->asField && $this->heading ? ['heading' => true] : []),
            ...($this->asField ? ['asField' => true] : []),
            ...($this->fieldset && ! $this->asField && ! $this->collapsible ? ['fieldset' => true] : []),
            ...($this->asField && $this->required ? ['required' => true] : []),
            ...Arr::whereNotNull([
                'instructions' => $this->instructions,
                ...$this->fieldPresentationProps(),
                'width' => $this->width,
                'dependsOn' => $this->dependsOn,
                'outlet' => $this->outlet,
            ]),
            ...$this->layoutProps(),
            ...$this->visibilityProps(),
        ];
    }

    private static function fieldHtml(
        NodePayload $node,
        UiPayload $payload,
        UiHtmlRenderer $renderer,
    ): string {
        $props = $node->props;

        return self::fieldComponent($props)
            ->fieldset()
            ->input(new HtmlString(self::childrenHtml(
                $node,
                $payload,
                $renderer,
                isset($props['layout']) ? [] : ['class' => 'auto-widths'],
            )))
            ->attributes([
                'class' => isset($props['width']) ? "width-{$props['width']}" : null,
                'data-ui-node' => $node->uid,
                'data-layout-element' => $props['layoutUid'] ?? null,
            ])
            ->attributes(self::visibilityAttributes($props))
            ->toHtml();
    }
}
