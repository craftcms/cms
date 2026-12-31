<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout;

use Closure;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Data\Thumb;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\PreviewableFieldInterface;
use CraftCms\Cms\Field\Exceptions\FieldNotFoundException;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\FieldLayout\Concerns\LegacyConstants;
use CraftCms\Cms\FieldLayout\Contracts\FieldLayoutProviderInterface;
use CraftCms\Cms\FieldLayout\Enums\TabType;
use CraftCms\Cms\FieldLayout\Events\FieldLayoutCustomFieldsResolving;
use CraftCms\Cms\FieldLayout\Events\FieldLayoutUIElementsResolving;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseUiElement;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Heading;
use CraftCms\Cms\FieldLayout\LayoutElements\HorizontalRule;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroup;
use CraftCms\Cms\FieldLayout\LayoutElements\LineBreak;
use CraftCms\Cms\FieldLayout\LayoutElements\Markdown;
use CraftCms\Cms\FieldLayout\LayoutElements\Template;
use CraftCms\Cms\FieldLayout\LayoutElements\Tip;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Validation\Rules\HandleRule;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Override;
use RuntimeException;

use function CraftCms\Cms\t;

/**
 * @phpstan-consistent-constructor
 *
 * @phpstan-type GeneratedField array{uid: string, name?: string, handle?: string, template?: string}
 * @phpstan-type GeneratedFieldConfig array{uid?: string, name?: string, handle?: string, template?: string}
 *
 * @since 6.0.0
 */
class FieldLayout extends Component
{
    use LegacyConstants;

    /**
     * The thumb source key for an entry’s entry type icon.
     */
    public const string ENTRY_TYPE_ICON_THUMB_SOURCE = 'entryTypeIcon';

    public ?int $id = null;

    public string $uid;

    /**
     * @var class-string<ElementInterface>|null The element type
     */
    public ?string $type = null;

    public ?FieldLayoutProviderInterface $provider = null;

    /**
     * @var string[]|null Reserved custom field handles
     */
    public ?array $reservedFieldHandles = null;

    /**
     * @var list<string> The keys of the layout elements that can provide thumbnails for this layout, in order. The
     *                   first one with a thumbnail for an element provides it.
     */
    public array $thumbSources = [] {
        set(array $value) {
            $this->thumbSources = array_values(array_unique(array_filter($value, fn (mixed $key): bool => is_string($key) && $key !== '')));
        }
    }

    /**
     * @var string|null The first of the layout’s [[thumbSources]]. Setting it replaces all of them.
     *
     * @deprecated in 6.0.0. [[thumbSources]] should be used instead.
     */
    public ?string $thumbFieldKey {
        get => $this->thumbSources[0] ?? null;
        set {
            $this->thumbSources = $value !== null ? [$value] : [];
        }
    }

    /**
     * @var BaseField[][]
     *
     * @see getAvailableCustomFields()
     */
    private array $_availableCustomFields;

    /**
     * @var BaseField[]
     *
     * @see getAvailableNativeFields()
     */
    private array $_availableNativeFields;

    /**
     * @var FieldLayoutTab[]
     *
     * @see getTabs()
     * @see setTabs()
     */
    private array $_tabs;

    /**
     * @var FieldInterface[]
     *
     * @see getCustomFields()
     */
    private ?array $_customFields = null;

    /**
     * @var array<string,FieldInterface>|null
     *
     * @see getFieldByHandle()
     */
    private ?array $_indexedCustomFields = null;

    /**
     * @var list<GeneratedField>|null
     *
     * @see getGeneratedFields()
     * @see setGeneratedFields()
     */
    private ?array $_generatedFields = null;

    /**
     * @var list<string>
     *
     * @see getCardView()
     * @see setCardView()
     */
    private array $_cardView;

    /**
     * @var array<string, array{label: string, placeholder?: mixed}>
     *
     * @see cardAttributes()
     */
    private array $_cardAttributes;

    /**
     * @see getCardThumbAlignment()
     * @see setCardThumbAlignment()
     */
    private string $_cardThumbAlignment;

    /**
     * @see getCardThumbStyle()
     * @see setCardThumbStyle()
     */
    private ?string $_cardThumbStyle = null;

    /** @param array<string, mixed> $config */
    public function __construct(
        array $config = [],
    ) {
        Typecast::properties(static::class, $config);
        $tabs = Arr::pull($config, 'tabs');

        parent::__construct($config);

        if (! isset($this->uid)) {
            $this->uid = Str::uuid()->toString();
        }

        // Set the tabs after the rest of the config, so setTabs() sees the layout's type, card view, and thumb sources.
        // Go through setTabs() even without tabs, so any mandatory fields get added.
        $this->setTabs(is_array($tabs) ? $tabs : []);

        if (! isset($this->_cardView)) {
            if ($this->type && class_exists($this->type)) {
                $this->setCardView($this->type::defaultCardAttributes());
            } else {
                $this->setCardView([]);
            }
        }

        if (! isset($this->_cardThumbAlignment)) {
            $this->setCardThumbAlignment();
        }
    }

    public static function defaultTabName(): string
    {
        return t('Content');
    }

    /**
     * @param  class-string<ElementInterface>  $type
     */
    public static function make(string $type): static
    {
        return new static(['type' => $type]);
    }

    /**
     * Creates or modifies a tab by name.
     *
     * Use {@see defaultTabName()} to target the tab created for mandatory fields.
     *
     * @param  Closure(FieldLayoutTab): mixed|null  $configure
     */
    public function tab(string $name, ?Closure $configure = null): static
    {
        $tab = array_find($this->getTabs(), fn (FieldLayoutTab $tab): bool => $tab->name === $name);

        if ($tab === null) {
            $tab = new FieldLayoutTab([
                'layout' => $this,
                'name' => $name,
                'elements' => [],
            ]);
            $this->setTabs([...$this->getTabs(), $tab]);
        }

        $configure?->__invoke($tab);

        return $this;
    }

    public function getTab(string $name): FieldLayoutTab
    {
        return array_find($this->getTabs(), fn (FieldLayoutTab $tab): bool => $tab->name === $name)
            ?? throw new InvalidArgumentException(sprintf('Unknown tab: %s', $name));
    }

    public function removeField(FieldInterface|string $field): static
    {
        if (is_string($field)) {
            $field = Fields::getFieldByHandle($field)
                ?? throw new InvalidArgumentException(sprintf('Unknown field handle: %s', $field));
        }

        foreach ($this->getTabs() as $tab) {
            $elements = array_filter(
                $tab->getElements(),
                fn (FieldLayoutElement $element): bool => ! $element instanceof CustomField || $element->getFieldUid() !== $field->uid,
            );

            if (count($elements) !== count($tab->getElements())) {
                $tab->setElements(array_values($elements));
            }
        }

        return $this;
    }

    public function removeTab(string $name): static
    {
        $tabs = array_values(array_filter(
            $this->getTabs(),
            fn (FieldLayoutTab $tab): bool => $tab->name !== $name,
        ));

        if (count($tabs) !== count($this->getTabs())) {
            $this->setTabs($tabs);
        }

        return $this;
    }

    /**
     * Creates a new field layout from the given config.
     */
    /** @param array<string, mixed> $config */
    public static function createFromConfig(array $config): self
    {
        $tabConfigs = Arr::pull($config, 'tabs');
        $layout = new self($config);

        if (is_array($tabConfigs)) {
            $layout->setTabs(array_values(array_map(
                fn (array $tabConfig): FieldLayoutTab => FieldLayoutTab::createFromConfig(['layout' => $layout] + $tabConfig),
                $tabConfigs,
            )));
        } else {
            $layout->setTabs([]);
        }

        return $layout;
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'id' => ['nullable', 'integer'],
            'customFields' => [function (string $attribute, array $value, Closure $fail): void {
                $this->validateFields($value, $fail);
            }],
        ];
    }

    #[Override]
    public function validationData(): array
    {
        return array_merge(parent::validationData(), [
            'customFields' => $this->getCustomFields(),
        ]);
    }

    #[Override]
    public function afterValidate(?\Illuminate\Validation\Validator $validator = null): void
    {
        foreach ($this->getTabs() as $tabIndex => $tab) {
            $components = ["tabs.$tabIndex" => $tab];

            foreach ($tab->getElements() as $elementIndex => $element) {
                $components["tabs.$tabIndex.elements.$elementIndex"] = $element;

                if ($element instanceof CustomField) {
                    try {
                        $element->getField();
                    } catch (FieldNotFoundException) {
                        $this->errors()->add("tabs.$tabIndex.elements.$elementIndex.fieldUid", t('Field “{uid}” doesn’t exist.', ['uid' => $element->getFieldUid()]));
                    }
                }
            }

            foreach ($components as $path => $component) {
                foreach ($component->validateConditions() as $attribute => $messages) {
                    $this->errors()->merge(["$path.$attribute" => $messages]);
                }
            }
        }
    }

    /** @param list<FieldInterface> $customFields */
    public function validateFields(array $customFields, Closure $fail): void
    {
        // Make sure no field handles are duplicated or using one of our reserved attribute names
        $handles = [];

        foreach ($customFields as $field) {
            if (isset($this->reservedFieldHandles) && in_array($field->handle, $this->reservedFieldHandles, true)) {
                $fail(t('“{handle}” is a reserved word.', [
                    'handle' => $field->handle,
                ]));
            } elseif (isset($handles[$field->handle])) {
                $fail(t('{attribute} “{value}” has already been taken.', [
                    'attribute' => t('Handle'),
                    'value' => $field->handle,
                ]));
            } else {
                $handles[$field->handle] = true;
            }
        }

        $generatedFields = $this->getGeneratedFields();

        if ($generatedFields === []) {
            return;
        }

        $rule = new HandleRule([
            ...Field::RESERVED_HANDLES,
            ...(array) $this->reservedFieldHandles,
        ]);

        foreach ($generatedFields as &$field) {
            $field['name'] = trim($field['name'] ?? '');
            $field['handle'] = trim($field['handle'] ?? '');
            $field['template'] = trim($field['template'] ?? '');

            if ($field['handle'] === '') {
                continue;
            }

            $error = null;
            $validator = Validator::make(['handle' => $field['handle']], ['handle' => $rule]);
            $error = $validator->fails() ? $validator->errors()->first('handle') : null;

            if ($error === null && isset($handles[$field['handle']])) {
                $error = t('{attribute} “{value}” has already been taken.', [
                    'attribute' => t('Handle'),
                    'value' => $field['handle'],
                ]);
            }

            if ($error !== null) {
                $fail($error);
                $this->errors()->add("generatedFields.{$field['uid']}.handle", $error);
            } else {
                $handles[$field['handle']] = true;
            }
        }

        $this->setGeneratedFields($generatedFields);
    }

    /**
     * Returns the layout’s tabs.
     *
     * @return FieldLayoutTab[] The layout’s tabs.
     */
    public function getTabs(): array
    {
        return $this->_tabs;
    }

    /** @return array<string, string> */
    public function objectTemplateSuggestions(): array
    {
        return $this->resolveObjectTemplateSuggestions();
    }

    /**
     * @param  list<int>  $contentBlockStack
     * @return array<string, string>
     */
    private function resolveObjectTemplateSuggestions(
        string $prefix = '',
        array $contentBlockStack = [],
    ): array {
        $suggestions = [];

        foreach ($this->getTabs() as $tab) {
            foreach ($tab->getElements() as $layoutElement) {
                if (! $layoutElement instanceof CustomField) {
                    continue;
                }

                try {
                    $field = $layoutElement->getField();
                } catch (FieldNotFoundException) {
                    continue;
                }

                $attribute = $layoutElement->attribute();
                if ($attribute === '') {
                    continue;
                }

                $property = $prefix.$attribute;
                $suggestions[$property] = t($layoutElement->label() ?? $field->name, category: 'site');

                if (! $field instanceof ContentBlock) {
                    continue;
                }

                $fieldId = spl_object_id($field);
                if (in_array($fieldId, $contentBlockStack, true)) {
                    continue;
                }

                $suggestions = array_merge(
                    $suggestions,
                    $field->getFieldLayout()->resolveObjectTemplateSuggestions(
                        "$property.",
                        [...$contentBlockStack, $fieldId],
                    ),
                );
            }
        }

        return $suggestions;
    }

    /**
     * Sets the layout’s tabs.
     *
     * @param  array  $tabs  An array of the layout’s tabs, which can either be FieldLayoutTab objects or arrays defining the tab’s attributes.
     *
     * @phpstan-param array<array<string, mixed>|FieldLayoutTab> $tabs
     */
    public function setTabs(array $tabs): void
    {
        $this->_tabs = [];

        foreach ($tabs as $tab) {
            if (is_array($tab)) {
                // Set the layout before anything else
                $tab = ['layout' => $this] + $tab;
                $tab = new FieldLayoutTab($tab);
            } else {
                $tab->setLayout($this);
            }

            $this->_tabs[] = $tab;
        }

        // Sidebar tabs always come after content tabs
        usort($this->_tabs, fn (FieldLayoutTab $a, FieldLayoutTab $b): int => ($a->type === TabType::Sidebar) <=> ($b->type === TabType::Sidebar));

        foreach ($this->_tabs as $index => $tab) {
            $tab->sortOrder = $index + 1;
        }

        // Drop repeated native fields, which the designer let people add more than once in early 6.0 betas,
        // and make sure that we aren't missing any mandatory fields
        $includedFields = [];
        $missingFields = [];
        $keptUids = [];
        $removedUidReplacements = [];

        foreach ($this->_tabs as $tab) {
            $elements = $tab->getElements();
            $keptElements = array_filter($elements, function (FieldLayoutElement $element) use (&$includedFields, &$keptUids, &$removedUidReplacements): bool {
                if (! $element instanceof BaseField) {
                    return true;
                }

                try {
                    $attribute = $element->attribute();
                } catch (FieldNotFoundException) {
                    return true;
                }

                if (isset($includedFields[$attribute]) && ! $element instanceof CustomField && ! $element->isMultiInstance()) {
                    if ($element->uid && isset($keptUids[$attribute])) {
                        $removedUidReplacements["layoutElement:$element->uid"] = "layoutElement:$keptUids[$attribute]";
                    }

                    return false;
                }

                $includedFields[$attribute] = true;

                if ($element->uid) {
                    $keptUids[$attribute] = $element->uid;
                }

                return true;
            });

            if (count($keptElements) !== count($elements)) {
                $tab->setElements(array_values($keptElements));
            }
        }

        // Point card view and thumbnail references to removed fields at the ones we kept
        if ($removedUidReplacements !== []) {
            if (isset($this->_cardView)) {
                $this->setCardView(array_values(array_unique(array_map(
                    fn (string $item): string => strtr($item, $removedUidReplacements),
                    $this->_cardView,
                ))));
            }

            $this->thumbSources = array_map(
                fn (string $key): string => strtr($key, $removedUidReplacements),
                $this->thumbSources,
            );
        }

        foreach ($this->getAvailableNativeFields() as $field) {
            if ($field->mandatory()) {
                $attribute = $field->attribute();
                if (! isset($includedFields[$attribute])) {
                    $missingFields[] = $field;
                    $includedFields[$attribute] = true;
                }
            }
        }

        if ($missingFields !== []) {
            $this->prependElements($missingFields);
        }

        // Clear caches
        $this->reset();
    }

    /** @return list<GeneratedField> */
    public function getGeneratedFields(): array
    {
        return $this->_generatedFields ?? [];
    }

    /** @return GeneratedField|null */
    public function getGeneratedFieldByUid(string $uid): ?array
    {
        return array_find($this->getGeneratedFields(), fn (array $field): bool => $field['uid'] === $uid);
    }

    /** @param list<GeneratedFieldConfig>|null $fields */
    public function setGeneratedFields(?array $fields): void
    {
        if (empty($fields)) {
            $this->_generatedFields = null;

            return;
        }

        foreach ($fields as &$field) {
            // make sure it has a UUID
            $field['uid'] ??= Str::uuid()->toString();
        }

        $this->_generatedFields = array_values($fields);
    }

    /** @param list<GeneratedFieldConfig>|null $fields */
    public function generatedFields(?array $fields): static
    {
        $this->setGeneratedFields($fields);

        return $this;
    }

    /** @return list<string> */
    public function getCardView(): array
    {
        if (! isset($this->_cardView)) {
            $this->setCardView([]);
        }

        return $this->_cardView;
    }

    /**
     * Sets the layout’s card view makeup.
     *
     * @param  list<string>|null  $items  An array of the layout’s card view items
     */
    public function setCardView(?array $items): void
    {
        $this->_cardView = array_values($items ?? []);

        $this->reset();
    }

    /** @param list<string>|null $items */
    public function cardView(?array $items): static
    {
        $this->setCardView($items);

        return $this;
    }

    /** @param list<string> $keys */
    public function thumbSources(array $keys): static
    {
        $this->thumbSources = $keys;

        return $this;
    }

    /**
     * @deprecated in 6.0.0. [[thumbSources()]] should be used instead.
     */
    public function thumbFieldKey(?string $key): static
    {
        $this->thumbSources = $key !== null ? [$key] : [];

        return $this;
    }

    /**
     * Returns the thumbnail alignment that should be used in element cards.
     *
     * @return string `start` or `end`
     */
    public function getCardThumbAlignment(): string
    {
        if (! isset($this->_cardThumbAlignment)) {
            $this->setCardThumbAlignment();
        }

        return $this->_cardThumbAlignment;
    }

    /**
     * Sets the thumbnail alignment that should be used in element cards.
     *
     * @param  string|null  $alignment  `start` or `end`
     */
    public function setCardThumbAlignment(?string $alignment = null): void
    {
        $validOptions = ['start', 'end'];

        if (! in_array($alignment, $validOptions)) {
            $alignment = null;
        }

        $this->_cardThumbAlignment = $alignment ?? 'end';
    }

    public function cardThumbAlignment(?string $alignment = null): static
    {
        if ($alignment !== null && ! in_array($alignment, ['start', 'end'], true)) {
            throw new InvalidArgumentException("Invalid card thumbnail alignment: $alignment");
        }

        $this->setCardThumbAlignment($alignment);

        return $this;
    }

    /**
     * Returns how element cards show their thumbnail: `normal`, in a column beside the card's content; `cover`,
     * covering the whole card with the content laid over it, when the thumbnail is an asset's image; or `auto`, covering
     * the card only when the image is a good fit for it (see {@see Asset::canCoverCard()}).
     *
     * Asset volumes' layouts default to `auto`, and all others to `normal`.
     *
     * @return string `normal`, `cover`, or `auto`
     */
    public function getCardThumbStyle(): string
    {
        return $this->_cardThumbStyle ?? ($this->type === Asset::class ? 'auto' : 'normal');
    }

    /**
     * Sets how element cards show their thumbnail.
     *
     * @param  string|null  $style  `normal`, `cover`, or `auto`, or `null` for the element type's default
     */
    public function setCardThumbStyle(?string $style = null): void
    {
        $this->_cardThumbStyle = in_array($style, ['normal', 'cover', 'auto'], true) ? $style : null;
    }

    public function cardThumbStyle(?string $style = null): static
    {
        if ($style !== null && ! in_array($style, ['normal', 'cover', 'auto'], true)) {
            throw new InvalidArgumentException("Invalid card thumbnail style: $style");
        }

        $this->setCardThumbStyle($style);

        return $this;
    }

    /**
     * Returns the available fields, grouped by field group name.
     *
     * @return BaseField[][]
     */
    public function getAvailableCustomFields(): array
    {
        if (isset($this->_availableCustomFields)) {
            return $this->_availableCustomFields;
        }

        $customFields = Fields::getAllFields()->map(fn (FieldInterface $field): CustomField => new CustomField($field, [
            'layout' => $this,
        ]))->all();

        $this->_availableCustomFields = [
            t('Custom Fields') => $customFields,
        ];

        event($event = new FieldLayoutCustomFieldsResolving($this, $this->_availableCustomFields));

        return $this->_availableCustomFields = $event->fields;
    }

    /**
     * Returns the available native fields.
     *
     * @return BaseField[]
     */
    public function getAvailableNativeFields(): array
    {
        if (isset($this->_availableNativeFields)) {
            return $this->_availableNativeFields;
        }

        $this->_availableNativeFields = [];

        // Instantiate them
        foreach (app(NativeFields::class)->apply($this, $this->_availableNativeFields) as $field) {
            $field = match (true) {
                is_string($field) => app()->make($field),
                is_array($field) => app()->make(Arr::pull($field, 'class'), ['config' => $field]),
                default => $field,
            };

            if (! $field instanceof BaseField) {
                throw new RuntimeException('Invalid standard field config');
            }

            $field->setLayout($this);
            $this->_availableNativeFields[] = $field;
        }

        return $this->_availableNativeFields;
    }

    /**
     * Returns the layout elements that are available to the field layout, grouped by the type name and (optionally) group name.
     *
     * @return FieldLayoutElement[]
     */
    public function getAvailableUiElements(): array
    {
        $elements = [
            new Heading,
            ...(app(Experiments::class)->isInstalled('layoutGroups') ? [new LayoutGroup] : []),
            new Tip(['style' => Tip::STYLE_TIP]),
            new Tip(['style' => Tip::STYLE_WARNING]),
            new Markdown,
            new Template,
        ];

        event($event = new FieldLayoutUIElementsResolving($this, $elements));
        $elements = $event->elements;

        // HR and Line Break should always be last
        $elements[] = HorizontalRule::make();
        $elements[] = LineBreak::make();

        // Instantiate them
        foreach ($elements as &$element) {
            $element = match (true) {
                is_string($element) => app()->make($element),
                is_array($element) => app()->make(Arr::pull($element, 'class'), ['config' => $element]),
                default => $element,
            };

            if (! $element instanceof FieldLayoutElement) {
                throw new RuntimeException('Invalid UI element config');
            }
        }

        return $elements;
    }

    public function isFieldIncluded(callable|string $filter): bool
    {
        try {
            $this->getField($filter);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function isUiElementIncluded(callable $filter): bool
    {
        $element = $this->_element(fn (FieldLayoutElement $layoutElement): bool => (
            $layoutElement instanceof BaseUiElement &&
            $filter($layoutElement)
        ));

        return $element !== null;
    }

    /**
     * Returns a field that’s included in the layout by a callback or its attribute name.
     *
     * @throws InvalidArgumentException if the field isn’t included
     */
    public function getField(callable|string $filter): BaseField
    {
        if (is_string($filter)) {
            $attribute = $filter;
            $filter = fn (BaseField $field): bool => $field->attribute() === $attribute;
        }

        /** @var BaseField|null $field */
        $field = $this->_element(fn (FieldLayoutElement $layoutElement): bool => (
            $layoutElement instanceof BaseField &&
            $filter($layoutElement)
        ));

        if (! $field) {
            throw new InvalidArgumentException(isset($attribute) ? "Invalid field: $attribute" : 'Invalid field');
        }

        return $field;
    }

    /**
     * Returns all fields in the layout that match a given callback.
     *
     * @return BaseField[]
     *
     * @throws InvalidArgumentException if the field isn’t included
     */
    public function getFields(callable $filter): array
    {
        return iterator_to_array($this->_elements(fn (FieldLayoutElement $layoutElement): bool => (
            $layoutElement instanceof BaseField &&
            $filter($layoutElement)
        )));
    }

    /**
     * Returns the field layout’s config.
     */
    /**
     * @return array{tabs: list<array<string, mixed>>, generatedFields: list<GeneratedField>, cardView: list<string>, thumbSources: list<string>, cardThumbAlignment: string, cardThumbStyle: string}|null
     */
    public function getConfig(): ?array
    {
        $tabConfigs = array_map(
            fn (FieldLayoutTab $tab): array => $tab->getConfig(),
            $this->getTabs(),
        );

        $generatedFields = $this->getGeneratedFields();
        $cardViewConfig = $this->getCardView();
        $cardThumbAlignment = $this->getCardThumbAlignment();

        if ($generatedFields === [] && $tabConfigs === [] && $cardViewConfig === []) {
            // no point bothering with the thumb alignment if we don't have the card view
            return null;
        }

        return [
            'tabs' => $tabConfigs,
            'generatedFields' => $generatedFields,
            'cardView' => $cardViewConfig,
            'thumbSources' => $this->thumbSources,
            'cardThumbAlignment' => $cardThumbAlignment,
            'cardThumbStyle' => $this->getCardThumbStyle(),
        ];
    }

    public function resetUids(): void
    {
        $this->uid = Str::uuid()->toString();
        $cardViewReplacements = [];

        foreach ($this->getTabs() as $tab) {
            $tab->uid = Str::uuid()->toString();

            foreach ($tab->getElements() as $element) {
                $oldUid = $element->uid;
                $element->uid = Str::uuid()->toString();
                $cardViewReplacements["layoutElement:$oldUid"] = "layoutElement:$element->uid";
            }
        }

        // update the card view items
        // (look for `layoutElement:x` anywhere in the item, in case it also
        // includes a content block field UUID)
        $cardViewItems = [];
        foreach ($this->getCardView() as $item) {
            $cardViewItems[] = strtr($item, $cardViewReplacements);
        }

        $this->setCardView($cardViewItems);
    }

    public function getElementByUid(string $uid): ?FieldLayoutElement
    {
        $filter = fn (FieldLayoutElement $layoutElement): bool => $layoutElement->uid === $uid;

        return $this->_element($filter);
    }

    public function getElementByKey(string $key): ?FieldLayoutElement
    {
        if (str_starts_with($key, 'layoutElement:')) {
            $uid = Str::after($key, 'layoutElement:');

            return $this->getElementByUid($uid);
        }

        if (! str_starts_with($key, 'contentBlock:')) {
            return null;
        }

        $keyParts = explode('.', $key);
        $key = array_shift($keyParts);

        // get the Content Block field
        $uid = Str::after($key, 'contentBlock:');
        $layoutElement = $this->getElementByUid($uid);

        if (! $layoutElement instanceof CustomField) {
            return null;
        }

        try {
            $field = $layoutElement->getField();
        } catch (FieldNotFoundException) {
            return null;
        }

        if (! $field instanceof ContentBlock) {
            return null;
        }

        return $field->getFieldLayout()->getElementByKey(implode('.', $keyParts));
    }

    /**
     * Returns the layout elements of a given type.
     *
     * @return FieldLayoutElement[]
     */
    public function getAllElements(): array
    {
        return iterator_to_array($this->_elements());
    }

    /**
     * Returns the layout elements of a given type.
     *
     * @template T
     *
     * @param  class-string<T>  $class
     * @return T[]
     */
    public function getElementsByType(string $class): array
    {
        $filter = fn (FieldLayoutElement $layoutElement): bool => $layoutElement instanceof $class;

        return iterator_to_array($this->_elements($filter));
    }

    /**
     * Returns the visible layout elements of a given type, taking conditions into account.
     *
     * @template T
     *
     * @param  class-string<T>  $class
     * @return T[]
     */
    public function getVisibleElementsByType(string $class, ElementInterface $element): array
    {
        $filter = fn (FieldLayoutElement $layoutElement): bool => $layoutElement instanceof $class;

        return iterator_to_array($this->_elements($filter, $element));
    }

    /**
     * Returns the first layout element of a given type.
     *
     * @template T of FieldLayoutElement
     *
     * @param  class-string<T>  $class
     * @return FieldLayoutElement|null The layout element, or `null` if none were found
     */
    public function getFirstElementByType(string $class): ?FieldLayoutElement
    {
        $filter = fn (FieldLayoutElement $layoutElement): bool => $layoutElement instanceof $class;

        return $this->_element($filter);
    }

    /**
     * Returns the first visible layout element of a given type, taking conditions into account.
     *
     * @template T of FieldLayoutElement
     *
     * @param  class-string<T>  $class
     * @return FieldLayoutElement|null The layout element, or `null` if none were found
     */
    public function getFirstVisibleElementByType(string $class, ElementInterface $element): ?FieldLayoutElement
    {
        $filter = fn (FieldLayoutElement $layoutElement): bool => $layoutElement instanceof $class;

        return $this->_element($filter, $element);
    }

    /**
     * Returns the layout elements representing custom fields.
     *
     * @return CustomField[]
     */
    public function getCustomFieldElements(): array
    {
        return Collection::make($this->getElementsByType(CustomField::class))
            ->filter(function (CustomField $layoutElement): bool {
                try {
                    $layoutElement->getField();
                } catch (FieldNotFoundException) {
                    return false;
                }

                return true;
            })
            ->values()
            ->all();
    }

    /**
     * Returns the visible layout elements representing custom fields, taking conditions into account.
     *
     * @return CustomField[]
     */
    public function getVisibleCustomFieldElements(ElementInterface $element): array
    {
        return iterator_to_array($this->_elements(function (FieldLayoutElement $layoutElement): bool {
            if (! $layoutElement instanceof CustomField) {
                return false;
            }

            try {
                $layoutElement->getField();
            } catch (FieldNotFoundException) {
                return false;
            }

            return true;
        }, $element));
    }

    /**
     * Returns the editable layout elements representing custom fields, taking conditions into account.
     *
     * @return CustomField[]
     */
    public function getEditableCustomFieldElements(ElementInterface $element): array
    {
        return iterator_to_array($this->_elements(function (FieldLayoutElement $layoutElement) use ($element): bool {
            if (! $layoutElement instanceof CustomField) {
                return false;
            }

            if (! $layoutElement->editable($element)) {
                return false;
            }

            try {
                $layoutElement->getField();
            } catch (FieldNotFoundException) {
                return false;
            }

            return true;
        }, $element));
    }

    /**
     * Prepends elements to the first tab.
     *
     * @param  FieldLayoutElement[]  $elements
     */
    public function prependElements(array $elements): void
    {
        // Make sure there's at least one tab
        $tab = reset($this->_tabs);
        if (! $tab) {
            $this->_tabs[] = $tab = new FieldLayoutTab([
                'layout' => $this,
                'layoutId' => $this->id,
                'name' => static::defaultTabName(),
                'sortOrder' => 1,
                'elements' => [],
            ]);
        }

        $layoutElements = $tab->getElements();
        array_unshift($layoutElements, ...$elements);
        $tab->setElements($layoutElements);
    }

    /**
     * Returns the custom fields included in the layout.
     *
     * @return FieldInterface[]
     */
    public function getCustomFields(): array
    {
        return $this->_customFields ??= $this->_customFields();
    }

    /**
     * Returns the custom fields included in the layout, taking visibility conditions into account.
     *
     * @return FieldInterface[]
     */
    public function getVisibleCustomFields(ElementInterface $element): array
    {
        return $this->_customFields(element: $element);
    }

    /**
     * Returns the custom fields included in the layout, taking editability conditions into account.
     *
     * @return FieldInterface[]
     */
    public function getEditableCustomFields(ElementInterface $element): array
    {
        return $this->_customFields(
            fn (CustomField $layoutElement): bool => $layoutElement->editable($element),
            $element,
        );
    }

    /**
     * Returns whether any of the layout’s [[thumbSources]] is a field that can provide thumbnails, or the entry type icon.
     */
    public function hasThumbField(): bool
    {
        foreach ($this->thumbSources as $key) {
            if ($key === self::ENTRY_TYPE_ICON_THUMB_SOURCE) {
                return true;
            }

            $field = $this->getElementByKey($key);

            if ($field instanceof BaseField && $field->thumbable()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the thumbnail HTML that a thumb source shows for an element.
     *
     * @param  string  $key  The thumb source’s key, such as `layoutElement:X` or `contentBlock:X.layoutElement:Y`.
     * @param  int  $size  The maximum width and height the thumbnail should have.
     */
    public function getThumbHtmlForElement(string $key, ElementInterface $element, int $size, ImageTransformMode $mode = ImageTransformMode::Fit): ?string
    {
        if ($key === self::ENTRY_TYPE_ICON_THUMB_SOURCE) {
            return $this->entryTypeIconThumb($element)?->getHtml($size, $mode);
        }

        $source = $this->thumbSource($key, $element);

        return $source ? $source[0]->thumbHtml($source[1], $size, $mode) : null;
    }

    /**
     * Returns the thumbnail a thumb source provides for an element, if it has one.
     *
     * @param  string  $key  The thumb source’s key, such as `layoutElement:X` or `contentBlock:X.layoutElement:Y`.
     */
    public function getThumbForElement(string $key, ElementInterface $element): ?Thumb
    {
        if ($key === self::ENTRY_TYPE_ICON_THUMB_SOURCE) {
            return $this->entryTypeIconThumb($element);
        }

        $source = $this->thumbSource($key, $element);

        return $source ? $source[0]->thumb($source[1]) : null;
    }

    /**
     * Returns a thumbnail showing an entry’s entry type icon, faintly, in the entry type’s color, if it has an icon.
     */
    private function entryTypeIconThumb(ElementInterface $element): ?Thumb
    {
        if (! $element instanceof Entry) {
            return null;
        }

        $entryType = $element->getType();

        if (in_array($entryType->icon, [null, ''], true)) {
            return null;
        }

        return new Thumb(fn (): string => Icons::thumbHtml($entryType->icon, $entryType->color?->value));
    }

    /**
     * Returns the layout element a thumb source key points to, following it into any Content Blocks, along with the
     * element that holds its value: the element itself, or a Content Block’s value.
     *
     * @return array{BaseField, ElementInterface}|null
     */
    private function thumbSource(string $key, ElementInterface $element): ?array
    {
        if (str_starts_with($key, 'layoutElement:')) {
            $layoutElement = $this->getElementByKey($key);

            return $layoutElement instanceof BaseField ? [$layoutElement, $element] : null;
        }

        if (! str_starts_with($key, 'contentBlock:')) {
            return null;
        }

        [$blockKey, $key] = explode('.', $key, 2) + [1 => ''];
        $layoutElement = $this->getElementByUid(Str::after($blockKey, 'contentBlock:'));

        try {
            $field = $layoutElement instanceof CustomField ? $layoutElement->getField() : null;
        } catch (FieldNotFoundException) {
            return null;
        }

        if (! $field instanceof ContentBlock) {
            return null;
        }

        $block = $element->getFieldValue($field->handle);

        return $block instanceof ElementInterface ? $field->getFieldLayout()->thumbSource($key, $block) : null;
    }

    /**
     * Returns the fields and attributes that should be used in element card bodies in the correct order.
     *
     * @return array<string,string>
     */
    public function getCardBodyElements(?ElementInterface $element = null): array
    {
        $cardElements = [];

        foreach ($this->getCardView() as $key) {
            $html = $this->getCardBodyHtmlForElement($key, $element);

            if ($html) {
                $cardElements[$key] = $html;
            }
        }

        return $cardElements;
    }

    public function getCardBodyHtmlForElement(string $key, ?ElementInterface $element = null): ?string
    {
        return match (true) {
            str_starts_with($key, 'layoutElement:') => $this->cardHtmlForLayoutElement($key, $element),
            str_starts_with($key, 'contentBlock:') => $this->cardHtmlForContentBlock($key, $element),
            str_starts_with($key, 'generatedField:') => $this->cardHtmlForGeneratedField($key, $element),
            default => $this->cardHtmlForAttribute($key, $element),
        };
    }

    private function cardHtmlForLayoutElement(string $key, ?ElementInterface $element): ?string
    {
        $layoutElement = $this->getElementByKey($key);

        if (! $layoutElement instanceof BaseField) {
            return null;
        }

        if ($element) {
            if (! $layoutElement->showInForm($element)) {
                return null;
            }

            return $layoutElement->previewHtml($element);
        }

        if ($layoutElement instanceof CustomField) {
            try {
                $field = $layoutElement->getField();
            } catch (FieldNotFoundException) {
                return null;
            }

            if (! $field instanceof PreviewableFieldInterface) {
                return null;
            }

            return $field->previewPlaceholderHtml(null, null);
        }

        return $layoutElement->previewPlaceholderHtml(null, $element);
    }

    private function cardHtmlForContentBlock(string $key, ?ElementInterface $element): ?string
    {
        // the key will be in the format `contentBlock:X::[...]::layoutElement:X`
        $keyParts = explode('.', $key);
        $key = array_shift($keyParts);

        // get the Content Block field
        $uid = Str::after($key, 'contentBlock:');
        $layoutElement = $this->getElementByUid($uid);

        if (! $layoutElement instanceof CustomField) {
            return null;
        }

        try {
            $field = $layoutElement->getField();
        } catch (FieldNotFoundException) {
            return null;
        }

        if (! $field instanceof ContentBlock) {
            return null;
        }

        return $field->getFieldLayout()->getCardBodyHtmlForElement(
            implode('.', $keyParts),
            $element?->getFieldValue($field->handle),
        );
    }

    private function cardHtmlForGeneratedField(string $key, ?ElementInterface $element): ?string
    {
        $uid = Str::after($key, 'generatedField:');
        $field = $this->getGeneratedFieldByUid($uid);

        if (! $field) {
            return null;
        }

        if ($element) {
            $html = $element->getGeneratedFieldValues()[$uid] ?? null;

            if (! $html) {
                return null;
            }

            return Html::tag('div', $html, ['class' => 'no-truncate']);
        }

        return Html::encode($field['name'] ?? '');
    }

    private function cardHtmlForAttribute(string $key, ?ElementInterface $element): ?string
    {
        if ($element) {
            return (string) $element->getAttributeHtml($key);
        }

        $attribute = $this->cardAttributes()[$key] ?? null;

        if (! $attribute) {
            return null;
        }

        $html = $this->type::attributePreviewHtml([
            ...$attribute,
            'value' => $key,
        ]);

        if (! is_string($html) && is_callable($html)) {
            return $html();
        }

        return $html;
    }

    /** @return array<string, array{label: string, placeholder?: mixed}> */
    private function cardAttributes(): array
    {
        return $this->_cardAttributes ??= $this->type::cardAttributes($this);
    }

    /**
     * @return FieldInterface[]
     */
    private function _customFields(?callable $filter = null, ?ElementInterface $element = null): array
    {
        return array_map(
            fn (CustomField $layoutElement): FieldInterface => $layoutElement->getField(),
            iterator_to_array($this->_elements(function (FieldLayoutElement $layoutElement) use ($filter): bool {
                if (
                    ! $layoutElement instanceof CustomField ||
                    ($filter && ! $filter($layoutElement))
                ) {
                    return false;
                }

                // make sure the field exists
                try {
                    $layoutElement->getField();
                } catch (FieldNotFoundException) {
                    return false;
                }

                return true;
            }, $element)),
        );
    }

    public function getFieldById(int $id): ?FieldInterface
    {
        return array_find($this->getCustomFields(), fn (FieldInterface $field): bool => $field->id === $id);

    }

    public function getFieldByUid(string $uid): ?FieldInterface
    {
        return array_find($this->getCustomFields(), fn (FieldInterface $field): bool => $field->uid === $uid);

    }

    public function getFieldByHandle(string $handle): ?FieldInterface
    {
        $this->_indexedCustomFields ??= Arr::keyBy($this->getCustomFields(), fn (FieldInterface $field): ?string => $field->handle);

        return $this->_indexedCustomFields[$handle] ?? null;
    }

    private function _element(callable $filter, ?ElementInterface $element = null): ?FieldLayoutElement
    {
        return $this->_elements($filter, $element)->current();
    }

    private function _elements(?callable $filter = null, ?ElementInterface $element = null): Generator
    {
        foreach ($this->getTabs() as $tab) {
            if (! $element || ! isset($tab->uid) || $tab->showInForm($element)) {
                foreach ($tab->getElements() as $layoutElement) {
                    if (
                        (! $filter || $filter($layoutElement)) &&
                        (! $element || ! isset($layoutElement->uid) || $layoutElement->showInForm($element))
                    ) {
                        yield $layoutElement;
                    }
                }
            }
        }
    }

    /**
     * Resets the memoized custom fields.
     *
     * @internal
     */
    public function reset(): void
    {
        $this->_customFields = $this->_indexedCustomFields = null;
    }
}
