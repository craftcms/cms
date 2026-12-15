<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Controls;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Component\Contracts\Colorable;
use CraftCms\Cms\Condition\Conditions;
use CraftCms\Cms\Cp\Enums\ChipThumbSize;
use CraftCms\Cms\Cp\FormFields;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Cp\Html\StatusHtml;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Enums\ElementActionContext;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\ReadableValueControl;
use CraftCms\Cms\Ui\Contracts\WritableValueControl;
use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * Selects an ordered list of element IDs through Craft's element selector.
 *
 * @since 6.0.0
 */
class ElementSelect extends Control implements ReadableValueControl, WritableValueControl
{
    #[Override]
    protected mixed $value = [];

    /** @var class-string<ElementInterface>|null */
    private ?string $elementType = null;

    /** @var list<string>|null */
    private ?array $sources = null;

    /** @var array<string, mixed> */
    private array $criteria = [];

    private string $context = ElementSources::CONTEXT_FIELD;

    private ?string $selectionLabel = null;

    private ?int $limit = null;

    private bool $single = false;

    private bool $showSiteMenu = false;

    private bool $maintainHierarchy = false;

    private ?int $branchLimit = null;

    private bool $prevalidate = false;

    /** @var array<string, mixed>|null */
    private ?array $selectionCondition = null;

    /** @var array{referenceElementId: int, referenceElementOwnerId: int|null, referenceElementSiteId: int|null}|null */
    private ?array $referenceElement = null;

    /** @var array{criteria: array<string, mixed>, siteId: int|null}|null */
    private ?array $search = null;

    /** @var list<int> */
    private array $disabledElementIds = [];

    /**
     * The view modes a relation field can be set to, mirroring
     * {@see BaseRelationField::supportedViewModes()}. The
     * field passes its own setting straight through.
     */
    public const string VIEW_MODE_LIST = 'list';

    public const string VIEW_MODE_LIST_INLINE = 'list-inline';

    public const string VIEW_MODE_THUMBS = 'thumbs';

    public const string VIEW_MODE_CARDS = 'cards';

    public const string VIEW_MODE_CARDS_GRID = 'cards-grid';

    private string $viewMode = self::VIEW_MODE_LIST;

    private ?ChipThumbSize $thumbSize = null;

    /** @var array{ids: array<int, true>, elements: array<int, ElementInterface>}|null The elements loaded by {@see loadElements()} */
    private ?array $loadedElements = null;

    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        $editable = $attributes['name'] !== null;

        return Html::tag('div', FormFields::elementSelectHtml([
            'id' => $attributes['id'],
            'name' => $attributes['name'],
            'elements' => self::elements($control->props['elementType'], $value, $control->props['maintainHierarchy'] ?? false),
            'elementType' => $control->props['elementType'],
            'sources' => $control->props['sources'],
            'criteria' => $control->props['criteria'],
            'context' => $control->props['context'],
            'condition' => isset($control->props['selectionCondition'])
                ? app(Conditions::class)->createCondition($control->props['selectionCondition'])
                : null,
            // The modal only needs the reference element's IDs, so pass them through rather than loading it again
            'jsSettings' => $control->props['referenceElement'] ?? [],
            // Sent by AssetSelect, as the Vue control passes them to the selector modal
            'modalSettings' => array_filter([
                'indexSettings' => isset($control->props['showFolders'])
                    ? ['showFolders' => (bool) $control->props['showFolders']]
                    : null,
                'defaultSource' => $control->props['defaultSource'] ?? null,
                'defaultSourcePath' => $control->props['defaultSourcePath'] ?? null,
            ], fn (mixed $setting): bool => $setting !== null),
            'selectionLabel' => $control->props['selectionLabel'],
            'limit' => $control->props['limit'],
            'single' => $control->props['single'] ?? false,
            'showSiteMenu' => $control->props['showSiteMenu'],
            'maintainHierarchy' => $control->props['maintainHierarchy'] ?? false,
            'branchLimit' => $control->props['branchLimit'] ?? null,
            'prevalidate' => $control->props['prevalidate'] ?? false,
            'allowAdd' => $editable,
            'allowRemove' => $editable,
            'sortable' => false,
            'disabled' => ! $editable,
            'useCustomElement' => true,
            'customElement' => $control->props['customElement'],
        ]));
    }

    /**
     * The chips draw from the presentations of the elements the control was rendered with, so its value is read along
     * with them.
     *
     * @return list<string>
     */
    #[Override]
    public function valueProps(): array
    {
        // The element type too, so the elements can be drawn again once copied.
        return ['elements', 'elementType'];
    }

    /** Elements are only copied between controls that select the same element type, unless a narrower scope is set. */
    #[Override]
    public function getValueScope(): ?string
    {
        return parent::getValueScope() ?? $this->elementType;
    }

    public function component(): string
    {
        return 'craft:element-select';
    }

    /** @param class-string<ElementInterface> $elementType */
    public function elementType(string $elementType): static
    {
        if (! is_a($elementType, ElementInterface::class, true)) {
            throw new InvalidArgumentException(sprintf(
                'Element type [%s] must implement %s.',
                $elementType,
                ElementInterface::class,
            ));
        }

        $this->elementType = $elementType;

        return $this;
    }

    /** @param list<string>|null $sources */
    public function sources(?array $sources): static
    {
        $this->sources = $sources;

        return $this;
    }

    /** @param array<string, mixed> $criteria */
    public function criteria(array $criteria): static
    {
        $this->criteria = $criteria;

        return $this;
    }

    /**
     * Sets the element source context, which determines which sources are shown
     * (e.g. {@see ElementSources::CONTEXT_RESTRICTED_MODAL} limits sources to
     * ones the current user can edit).
     */
    public function context(string $context): static
    {
        $this->context = $context;

        return $this;
    }

    public function selectionLabel(string $selectionLabel): static
    {
        $this->selectionLabel = $selectionLabel;

        return $this;
    }

    public function limit(?int $limit): static
    {
        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('Element selection limits must be at least 1.');
        }

        $this->limit = $limit;

        return $this;
    }

    /** Selects and submits one scalar element ID instead of an ID list. */
    public function single(bool $single = true): static
    {
        $this->single = $single;
        if ($this->value === [] || $this->value === null) {
            $this->value = $single ? null : [];
        }

        return $this;
    }

    public function showSiteMenu(bool $showSiteMenu = true): static
    {
        $this->showSiteMenu = $showSiteMenu;

        return $this;
    }

    /**
     * Shows the selected elements nested by their structure level, as a
     * relation field with “Maintain hierarchy” does. New selections get their
     * missing ancestors filled in, and removing an element removes its
     * descendants.
     */
    public function maintainHierarchy(bool $maintainHierarchy = true): static
    {
        $this->maintainHierarchy = $maintainHierarchy;

        return $this;
    }

    /**
     * Opens the selected elements' editors with their validation errors showing, as a relation field with “Validate
     * related elements” does.
     */
    public function prevalidate(bool $prevalidate = true): static
    {
        $this->prevalidate = $prevalidate;

        return $this;
    }

    /** The most branches a hierarchical selection can have. */
    public function branchLimit(?int $branchLimit): static
    {
        $this->branchLimit = $branchLimit;

        return $this;
    }

    public function selectionCondition(?ElementConditionInterface $condition): static
    {
        // Signed, so the condition's element ID templates are trusted when the browser posts it back
        $this->selectionCondition = $condition ? app(Conditions::class)->configForRequest($condition) : null;

        return $this;
    }

    /**
     * Sets the element the selection condition is evaluated against, such as the element being edited, for rules
     * that refer to it.
     */
    public function referenceElement(?ElementInterface $element): static
    {
        $this->referenceElement = $element?->id ? [
            'referenceElementId' => $element->id,
            'referenceElementOwnerId' => $element instanceof NestedElementInterface ? $element->getOwnerId() : null,
            'referenceElementSiteId' => $element->siteId,
        ] : null;

        return $this;
    }

    /**
     * Shows a search input that relates the elements matching `$criteria` it finds, in the site `$siteId`. `null`
     * criteria hide it.
     *
     * @param  array<string, mixed>|null  $criteria
     */
    public function search(?array $criteria, ?int $siteId = null): static
    {
        $this->search = $criteria === null ? null : ['criteria' => $criteria, 'siteId' => $siteId];

        return $this;
    }

    /**
     * Sets the elements that can’t be selected, such as the element being edited when the field doesn’t allow self
     * relations.
     *
     * @param  list<int>  $ids
     */
    public function disabledElementIds(array $ids): static
    {
        $this->disabledElementIds = $ids;

        return $this;
    }

    /**
     * Loads the elements of many values at once, such as a table column’s cells, so copies of the control drawing
     * those values don’t each query for their own.
     *
     * @param  array<mixed>  $values
     */
    public function loadElements(array $values): static
    {
        if ($this->elementType === null) {
            throw new InvalidArgumentException('ElementSelect Controls require an element type.');
        }

        $ids = [];
        foreach ($values as $value) {
            foreach (self::ids($value) as $id) {
                $ids[(int) $id] = true;
            }
        }

        $elements = [];
        foreach (self::elements($this->elementType, array_keys($ids), $this->maintainHierarchy) as $element) {
            $elements[$element->id] = $element;
        }

        $this->loadedElements = ['ids' => $ids, 'elements' => $elements];

        return $this;
    }

    public function viewMode(string $viewMode): static
    {
        if (! in_array($viewMode, self::viewModes(), true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown element select view mode [%s].',
                $viewMode,
            ));
        }

        $this->viewMode = $viewMode;

        return $this;
    }

    /**
     * The thumbnail size, from {@see thumbSizes()} for the view mode. Left
     * unset, or set to one the view mode doesn't offer, it's the view mode's
     * default, as the element index's View menu has it.
     */
    public function thumbSize(ChipThumbSize|string|null $thumbSize): static
    {
        $this->thumbSize = is_string($thumbSize) ? ChipThumbSize::tryFrom($thumbSize) : $thumbSize;

        return $this;
    }

    /**
     * The thumbnail sizes a view mode offers, as the element index's View menu
     * offers them: chips stop at a card's thumbnail size, thumbnail tiles come
     * in every size, and cards have none to choose.
     *
     * @return list<ChipThumbSize>
     */
    public static function thumbSizes(string $viewMode): array
    {
        return match ($viewMode) {
            self::VIEW_MODE_LIST, self::VIEW_MODE_LIST_INLINE => [ChipThumbSize::Sm, ChipThumbSize::Md, ChipThumbSize::Lg],
            self::VIEW_MODE_THUMBS => ChipThumbSize::cases(),
            default => [],
        };
    }

    /**
     * The size a view mode's thumbnails are drawn at: `$thumbSize` if the view
     * mode offers it, or else its default — a chip's own for chips, and a
     * card's for thumbnail tiles. `null` for a view mode without thumbnail sizes.
     */
    public static function resolveThumbSize(string $viewMode, ?ChipThumbSize $thumbSize = null): ?ChipThumbSize
    {
        $sizes = self::thumbSizes($viewMode);

        if ($sizes === []) {
            return null;
        }

        if ($thumbSize !== null && in_array($thumbSize, $sizes, true)) {
            return $thumbSize;
        }

        return $viewMode === self::VIEW_MODE_THUMBS ? ChipThumbSize::Lg : ChipThumbSize::Sm;
    }

    /** @return list<string> */
    public static function viewModes(): array
    {
        return [
            self::VIEW_MODE_LIST,
            self::VIEW_MODE_LIST_INLINE,
            self::VIEW_MODE_THUMBS,
            self::VIEW_MODE_CARDS,
            self::VIEW_MODE_CARDS_GRID,
        ];
    }

    #[Override]
    public function props(mixed $value = null): array
    {
        if ($this->elementType === null) {
            throw new InvalidArgumentException('ElementSelect Controls require an element type.');
        }

        $elements = $this->loadedElementsFor($value) ?? self::elements($this->elementType, $value, $this->maintainHierarchy);
        $thumbSize = self::resolveThumbSize($this->viewMode, $this->thumbSize);

        return [
            'elementType' => $this->elementType,
            'customElement' => self::customElement($this->elementType),
            'elements' => array_map(fn (ElementInterface $element): array => self::presentation($element, $this->viewMode, $thumbSize), $elements),
            'elementDisplayName' => $this->elementType::lowerDisplayName(),
            'elementPluralDisplayName' => $this->elementType::pluralLowerDisplayName(),
            'sources' => $this->sources,
            'criteria' => $this->criteria,
            'context' => $this->context,
            'selectionLabel' => $this->selectionLabel ?? t('Choose'),
            'limit' => $this->single ? 1 : $this->limit,
            'single' => $this->single,
            'showSiteMenu' => $this->showSiteMenu,
            'viewMode' => $this->viewMode,
            'thumbSize' => $thumbSize?->value,
            'maintainHierarchy' => $this->maintainHierarchy,
            'branchLimit' => $this->branchLimit,
            ...($this->prevalidate ? ['prevalidate' => true] : []),
            ...($this->selectionCondition !== null ? ['selectionCondition' => $this->selectionCondition] : []),
            ...($this->referenceElement !== null ? ['referenceElement' => $this->referenceElement] : []),
            ...($this->search !== null ? ['search' => $this->search] : []),
            ...($this->disabledElementIds !== [] ? ['disabledElementIds' => $this->disabledElementIds] : []),
        ];
    }

    /**
     * What the control draws an element from: its chip data, plus whatever the
     * view mode needs on top of that. Elements added client-side, such as pasted
     * ones, are sent in the same shape.
     *
     * @return array<string, mixed>
     */
    public static function presentation(ElementInterface $element, string $viewMode = self::VIEW_MODE_LIST, ?ChipThumbSize $thumbSize = null): array
    {
        return self::elementPayload($element) + self::viewPayload($element, $viewMode, self::resolveThumbSize($viewMode, $thumbSize));
    }

    /**
     * The extra per-element data a view mode needs on top of
     * {@see elementPayload()}.
     *
     * Only the active mode's parts are rendered — a list field shouldn't pay to
     * build card markup it will never show.
     *
     * @return array<string, mixed>
     */
    private static function viewPayload(ElementInterface $element, string $viewMode, ?ChipThumbSize $thumbSize): array
    {
        if (in_array($viewMode, [self::VIEW_MODE_CARDS, self::VIEW_MODE_CARDS_GRID], true)) {
            return self::cardPayload($element);
        }

        if ($thumbSize !== null) {
            return ['thumbHtml' => $element->getThumbHtml($thumbSize->pixels() ?? ElementHtml::CHIP_THUMB_SIZE, ImageTransformMode::Fit)];
        }

        return [];
    }

    /**
     * Card parts in the shape the `ElementCards` component consumes, matching
     * what the element index builds for its own card view.
     *
     * @return array<string, mixed>
     */
    private static function cardPayload(ElementInterface $element): array
    {
        $elementHtml = app(ElementHtml::class);

        // A per-element `id` ties the parts together while staying unique per
        // card. Selection and sorting are the field's job, not the card's.
        $cardConfig = [
            'id' => sprintf('card-%s', mt_rand()),
            'context' => 'field',
            'hyperlink' => $element->getCpEditUrl() !== null,
            'showEditButton' => false,
            'autoReload' => false,
            'selectable' => false,
            'sortable' => false,
        ];

        return $elementHtml->elementCardData($element, $cardConfig);
    }

    /**
     * What a chip needs to draw itself and offer its own actions.
     *
     * The chip's menu mirrors the element's own — View in a new tab, Edit,
     * Copy — which Craft 5 gets from `Element::safeActionMenuItems()`. Those
     * are permission- and state-dependent, so the decisions are made here and
     * sent as flags rather than re-derived on the client.
     *
     * @return array<string, mixed>
     */
    private static function elementPayload(ElementInterface $element): array
    {
        return [
            'id' => $element->getId(),
            'label' => $element->getUiLabel(),
            'siteId' => $element->siteId,
            // Only a routable element can be viewed on the front end.
            'url' => $element->getUrl(),
            // Where the chip's editor slideout loads the element's own edit screen.
            'cpEditUrl' => $element->getCpEditUrl(),
            'canEdit' => Gate::check('view', $element),
            // A revision is a snapshot; there's nothing to copy from it.
            'canCopy' => ! $element->getIsRevision() && Gate::check('copy', $element),
            'draftId' => $element->draftId,
            'revisionId' => $element->revisionId,
            'status' => self::statusPayload($element),
            // Whether the user has unsaved edits to the element, which the chip shows with an “Edited” badge,
            // as `ElementHtml::elementChipHtml()` does
            'edited' => $element->isProvisionalDraft || $element->hasProvisionalChanges,
            // The chip takes the element's color (an entry's type color, say), as element index chips do.
            'color' => $element instanceof Colorable ? $element->getColor()?->value : null,
            // How deep the element sits in its structure, for fields that maintain hierarchy.
            'level' => $element->level,
            'actions' => $element->actionMenuDescriptors(ElementActionContext::Field),
        ];
    }

    /**
     * The chip's status dot, resolved the way an element index chip resolves
     * it — see `Cp\Html\ElementHtml::chipHtml()`, which shows the indicator
     * only for a draft or an element whose type opts in, and colors it from
     * the status definition falling back to {@see StatusHtml::indicatorFill()}.
     *
     * Resolved here rather than on the client because the status definitions,
     * their labels and their colors are all element-type concerns.
     *
     * @return array{fill: string, shape?: string, label: string, draft: bool}|null
     */
    private static function statusPayload(ElementInterface $element): ?array
    {
        if (! $element->getIsDraft() && ! $element->showStatusIndicator()) {
            return null;
        }

        $status = $element->getIsDraft() ? 'draft' : $element->getStatus();

        if (! is_string($status) || $status === '') {
            return null;
        }

        if ($status === 'draft') {
            return ['fill' => Color::Gray->value, 'label' => t('Draft'), 'draft' => true];
        }

        $definition = $element::statuses()[$status] ?? [];
        $definition = is_string($definition) ? ['label' => $definition] : $definition;

        $statusHtml = app(StatusHtml::class);
        $color = $definition['color'] ?? $statusHtml->indicatorFill($status);

        return [
            'fill' => $color instanceof Color ? $color->value : (string) $color,
            'shape' => $statusHtml->statusShape($status),
            'label' => (string) ($definition['label'] ?? ucfirst($status)),
            'draft' => false,
        ];
    }

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @return list<ElementInterface>
     */
    private static function elements(string $elementType, mixed $value, bool $withStructure = false): array
    {
        $value = self::ids($value);
        if ($value === []) {
            return [];
        }

        $query = $elementType::find();

        if ($withStructure) {
            $query->withStructure();
        }

        $elements = $query
            ->site('*')
            ->preferSites(array_filter([app(RequestedSite::class)->get()?->id]))
            ->unique()
            ->status(null)
            ->id(array_values($value))
            ->fixedOrder()
            ->all();

        // Show the user’s unsaved edits, as the elements’ own edit screens do
        app(Drafts::class)->loadProvisionalChanges($elements);

        return $elements;
    }

    /**
     * Returns a value’s elements from those loaded by {@see loadElements()}, or `null` if they weren’t loaded.
     *
     * @return list<ElementInterface>|null
     */
    private function loadedElementsFor(mixed $value): ?array
    {
        if ($this->loadedElements === null) {
            return null;
        }

        $elements = [];
        foreach (self::ids($value) as $id) {
            if (! isset($this->loadedElements['ids'][(int) $id])) {
                return null;
            }

            if (isset($this->loadedElements['elements'][(int) $id])) {
                $elements[] = $this->loadedElements['elements'][(int) $id];
            }
        }

        return $elements;
    }

    /** @return array<int|string> */
    private static function ids(mixed $value): array
    {
        if (is_int($value) || is_string($value) && $value !== '') {
            return [$value];
        }

        return is_array($value) ? $value : [];
    }

    /** @param class-string<ElementInterface> $elementType */
    private static function customElement(string $elementType): string
    {
        if (is_a($elementType, Asset::class, true)) {
            return 'craft-asset-select-input';
        }

        if (is_a($elementType, Entry::class, true)) {
            return 'craft-entry-select-input';
        }

        return 'craft-element-select-input';
    }
}
