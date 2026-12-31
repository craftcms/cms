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
 * - **Flat** ({@see self::flat()}) — no element of its own, so its children
 *   join the surrounding grid. For fields that come and go together, such as
 *   an importer type's own settings, without setting them apart.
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

    public const string VIEW_MODE_INLINE = 'inline';

    public const string VIEW_MODE_GROUPED = 'grouped';

    public const string VIEW_MODE_PANE = 'pane';

    private bool $collapsible = false;

    private bool $expanded = false;

    private bool $heading = false;

    private bool $asField = false;

    private bool $flat = false;

    private bool $fieldset = false;

    /** @var self::VIEW_MODE_*|null */
    private ?string $viewMode = null;

    private ?int $headingLevel = null;

    private bool $labelHidden = false;

    /** The heading level for a labelled section that doesn’t set its own. */
    private static int $nextHeadingLevel = 2;

    private ?int $width = null;

    /** @var list<string>|null */
    private ?array $dependsOn = null;

    private ?string $outlet = null;

    private ?string $summary = null;

    private int $headerCount = 0;

    private bool $expandable = true;

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        $label = $node->props['label'] ?? null;

        if ($node->props['asField'] ?? false) {
            return self::fieldHtml($node, $payload, $renderer);
        }

        if ($node->props['flat'] ?? false) {
            return Html::tag('div', $renderer->renderNodes($node->children ?? [], $payload), [
                'class' => 'group-flat',
                'data-ui-node' => $node->uid,
                ...self::visibilityAttributes($node->props),
            ]);
        }

        $collapsible = $node->props['collapsible'] ?? false;
        $heading = $collapsible && ($node->props['heading'] ?? false);
        $labelHidden = $label && ! $collapsible && ($node->props['labelHidden'] ?? false);
        $section = $label && ! $labelHidden && (! $collapsible || $heading);
        // Nested sections take the next heading level down.
        $outerLevel = self::$nextHeadingLevel;
        $level = $node->props['headingLevel'] ?? $outerLevel;

        if ($section) {
            self::$nextHeadingLevel = min($level + 1, 6);
        }

        try {
            $children = self::childrenHtml($node, $payload, $renderer, [
                'slot' => $collapsible ? 'content' : null,
            ]);
        } finally {
            self::$nextHeadingLevel = $outerLevel;
        }

        $attributes = [
            'data-ui-node' => $node->uid,
            ...self::visibilityAttributes($node->props),
        ];

        if (isset($node->props['width'])) {
            $attributes['class'] = trim(($attributes['class'] ?? '')." width-{$node->props['width']}");
        }

        // A collapsible inline group's disclosure already sets it apart, as in `GroupNode.vue`.
        if (isset($node->props['viewMode']) && (! $collapsible || in_array($node->props['viewMode'], ['grouped', 'pane'], true))) {
            $attributes['class'] = trim(($attributes['class'] ?? '')." group-view-mode group-view-mode--{$node->props['viewMode']}");
        }

        if ($collapsible) {
            return Html::tag('craft-disclosure', $children, [
                'label' => isset($node->props['summary']) ? "$label {$node->props['summary']}" : $label,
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

        if ($labelHidden) {
            return Html::tag('div', $children, [...$attributes, 'role' => 'group', 'aria-label' => $label]);
        }

        $labelSrOnly = $node->props['labelSrOnly'] ?? false;

        if ($node->props['fieldset'] ?? false) {
            return Html::tag('fieldset', Html::tag('legend', Html::encode($label), [
                'class' => $labelSrOnly ? 'sr-only' : null,
            ]).$children, $attributes);
        }

        $labelAttributes = ['class' => $labelSrOnly ? 'group-label sr-only' : 'group-label'];

        if (isset($node->props['viewMode'])) {
            $labelAttributes['id'] = $renderer->scopedId(Html::id("$node->uid-label"), $payload);
            $attributes['role'] = 'group';
            $attributes['aria-labelledby'] = $labelAttributes['id'];
        }

        return Html::tag('div', Html::tag("h$level", Html::encode($label), $labelAttributes).$children, $attributes);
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
     * form rather than tucking away a few settings. In forms rendered with Vue,
     * each person's open and closed ones are remembered. Ignored unless the group is
     * {@see self::collapsible()}, as other sections' labels are already headings.
     */
    public function heading(bool $heading = true): static
    {
        $this->heading = $heading;

        return $this;
    }

    /**
     * Sets the group apart from the fields around it: in a box, in a filled
     * pane, or as an inline group, which gets a line between it and an inline group
     * right above it when both are full width. Its label names it for assistive
     * technology. A collapsible group's box or pane shows while it's open.
     * Section appearance only.
     *
     * @param  self::VIEW_MODE_*|null  $viewMode
     */
    public function viewMode(?string $viewMode): static
    {
        $this->viewMode = $viewMode;

        return $this;
    }

    /**
     * Only gives the label to assistive technology, for a group whose fields
     * speak for themselves. Section appearance only; ignored when the group is
     * {@see self::collapsible()}, as its label is its button.
     */
    public function labelHidden(bool $labelHidden = true): static
    {
        $this->labelHidden = $labelHidden;

        return $this;
    }

    /**
     * The level of the group’s label, when it comes under a heading that isn’t
     * one of the groups it’s in. Those are counted already.
     */
    public function headingLevel(?int $level): static
    {
        $this->headingLevel = $level;

        return $this;
    }

    /**
     * Renders the group's children straight into the surrounding grid — see the
     * class docblock. Ignored when {@see self::asField()} is set.
     */
    public function flat(bool $flat = true): static
    {
        $this->flat = $flat;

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

    /**
     * Whether a collapsible group can be expanded. When it can't, the group stays collapsed and its expand button is
     * disabled, such as while a header lightswitch has the group's settings turned off. Ignored unless the group is
     * {@see self::collapsible()}.
     */
    public function expandable(bool $expandable = true): static
    {
        $this->expandable = $expandable;

        return $this;
    }

    /**
     * Short text beside a collapsible group's label, such as how many filters it holds, so the group can be scanned
     * while it's collapsed. Ignored unless the group is {@see self::collapsible()}.
     */
    public function summary(?string $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    /**
     * Renders nodes on a collapsible group's header row, after the button that expands it, such as a lightswitch that
     * turns the group's settings on. They stay visible and focusable while the group is collapsed. Ignored unless the
     * group is {@see self::collapsible()}.
     */
    public function header(Node ...$nodes): static
    {
        $children = $this->nodeList();
        array_splice($children, $this->headerCount, 0, $nodes);
        $this->setNodeList($children);
        $this->headerCount += count($nodes);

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
            ...($this->collapsible && ! $this->asField && $this->expanded && $this->expandable ? ['expanded' => true] : []),
            ...($this->collapsible && ! $this->asField && ! $this->expandable ? ['expandable' => false] : []),
            ...($this->collapsible && ! $this->asField && $this->heading ? ['heading' => true] : []),
            ...($this->asField ? ['asField' => true] : []),
            ...($this->flat && ! $this->asField ? ['flat' => true] : []),
            ...($this->fieldset && ! $this->asField && ! $this->collapsible ? ['fieldset' => true] : []),
            ...($this->asField && $this->required ? ['required' => true] : []),
            ...($this->asField ? [] : Arr::whereNotNull([
                'viewMode' => $this->viewMode,
                'headingLevel' => $this->headingLevel,
                'labelHidden' => $this->labelHidden ?: null,
            ])),
            ...Arr::whereNotNull([
                'instructions' => $this->instructions,
                ...$this->fieldPresentationProps(),
                'width' => $this->width,
                'dependsOn' => $this->dependsOn,
                'outlet' => $this->outlet,
                ...($this->collapsible && ! $this->asField ? ['summary' => $this->summary, 'headerCount' => $this->headerCount ?: null] : []),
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
