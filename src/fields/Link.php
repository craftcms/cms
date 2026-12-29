<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\fields;

use Craft;
use craft\base\CrossSiteCopyableFieldInterface;
use craft\base\EagerLoadingFieldInterface;
use craft\base\ElementInterface;
use craft\base\Event;
use craft\base\Field;
use craft\base\InlineEditableFieldInterface;
use craft\base\InputSchemaFieldInterface;
use craft\base\MergeableFieldInterface;
use craft\base\RelationalFieldInterface;
use craft\base\RelationalFieldTrait;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry as EntryElement;
use craft\events\RegisterComponentTypesEvent;
use craft\events\SetEagerLoadedElementsEvent;
use craft\fields\conditions\LinkFieldConditionRule;
use craft\fields\data\LinkData;
use craft\fields\data\MissingLinkData;
use craft\fields\linktypes\Asset;
use craft\fields\linktypes\BaseElementLinkType;
use craft\fields\linktypes\BaseLinkType;
use craft\fields\linktypes\BaseTextLinkType;
use craft\fields\linktypes\Category;
use craft\fields\linktypes\Email as EmailType;
use craft\fields\linktypes\Entry;
use craft\fields\linktypes\Phone;
use craft\fields\linktypes\Sms;
use craft\fields\linktypes\Url as UrlType;
use craft\gql\GqlEntityRegistry;
use craft\gql\GqlInputSchema;
use craft\gql\types\generators\LinkDataType;
use craft\helpers\ArrayHelper;
use craft\helpers\Component;
use craft\helpers\Cp;
use craft\helpers\Gql;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\Template;
use craft\models\Site;
use craft\validators\ArrayValidator;
use craft\validators\StringValidator;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Collection;
use ReflectionMethod;
use WeakReference;
use yii\db\Schema;

/**
 * Link represents a Link field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.3.0
 */
class Link extends Field implements InlineEditableFieldInterface, RelationalFieldInterface, MergeableFieldInterface, CrossSiteCopyableFieldInterface, InputSchemaFieldInterface, EagerLoadingFieldInterface
{
    use RelationalFieldTrait;

    /**
     * @event RegisterComponentTypesEvent The event that is triggered when registering the link types for Link fields.
     * @see types()
     */
    public const EVENT_REGISTER_LINK_TYPES = 'registerLinkTypes';

    /** @deprecated in 5.3.0 */
    public const TYPE_URL = 'url';
    /** @deprecated in 5.3.0 */
    public const TYPE_TEL = 'tel';
    /** @deprecated in 5.3.0 */
    public const TYPE_EMAIL = 'email';

    private static array $_types;

    /**
     * @var array<class-string<BaseLinkType>,bool> Whether each link type’s elements can be eager-loaded
     * @see canEagerLoad()
     */
    private static array $_eagerLoadableTypes = [];

    public static function displayName(): string
    {
        return Craft::t('app', 'Link');
    }

    public static function icon(): string
    {
        return 'link';
    }

    public static function phpType(): string
    {
        return sprintf('\\%s|null', LinkData::class);
    }

    public static function dbType(): array
    {
        return [
            'value' => Schema::TYPE_STRING,
            'type' => Schema::TYPE_STRING,
            'label' => Schema::TYPE_STRING,
            'urlSuffix' => Schema::TYPE_STRING,
            'target' => Schema::TYPE_STRING,
            'title' => Schema::TYPE_STRING,
            'class' => Schema::TYPE_STRING,
            'id' => Schema::TYPE_STRING,
            'rel' => Schema::TYPE_STRING,
            'ariaLabel' => Schema::TYPE_STRING,
            'download' => Schema::TYPE_BOOLEAN,
            'filename' => Schema::TYPE_STRING,
        ];
    }

    /**
     * @return array<string,class-string<BaseLinkType>>
     */
    public static function types(): array
    {
        if (!isset(self::$_types)) {
            /** @var class-string<BaseLinkType>[] $types */
            $types = [
                Asset::class,
                Category::class,
                EmailType::class,
                Entry::class,
                Phone::class,
                Sms::class,
            ];

            // Fire a registerLinkTypes event
            if (Event::hasHandlers(self::class, self::EVENT_REGISTER_LINK_TYPES)) {
                $event = new RegisterComponentTypesEvent([
                    'types' => $types,
                ]);
                Event::trigger(self::class, self::EVENT_REGISTER_LINK_TYPES, $event);
                $types = $event->types;
            }

            // URL *has* to be there
            $types[] = UrlType::class;

            self::$_types = array_combine(
                array_map(fn (string $type) => $type::id(), $types),
                $types,
            );
        }

        return self::$_types;
    }

    /**
     * @var bool Whether the Label field should be shown.
     * @since 5.5.0
     */
    public bool $showLabelField = false;

    /**
     * @var array<'urlSuffix'|'target'|'title'|'class'|'id'|'rel'|'ariaLabel'|'download'> Attribute fields to show.
     * @since 5.6.0
     */
    public array $advancedFields = [];

    /**
     * @var array<string,BaseLinkType>
     * @see getLinkTypes())
     */
    private array $_linkTypes;

    /**
     * @var string[] Allowed link types
     */
    public array $types = [
        'entry',
        'url',
    ];

    /**
     * @var array<string,array> Settings for the allowed types
     */
    public array $typeSettings = [];

    /**
     * @var int The maximum length (in bytes) the field can hold
     */
    public int $maxLength = 255;

    /**
     * @var bool Whether GraphQL values should be returned as objects with `type`,
     * `value`, `label`, `urlSuffix`, and `url` keys.
     * @since 5.6.0
     */
    public bool $fullGraphqlData = true;

    public function __construct($config = [])
    {
        if (isset($config['types'], $config['typeSettings'])) {
            // Filter out any unneeded type settings
            foreach (array_keys($config['typeSettings']) as $typeId) {
                if (!in_array($typeId, $config['types'])) {
                    unset($config['typeSettings'][$typeId]);
                }
            }
        }

        if (array_key_exists('placeholder', $config)) {
            unset($config['placeholder']);
        }

        $config['advancedFields'] ??= [];

        if (isset($config['showTargetField'])) {
            if ($config['showTargetField'] === true) {
                $config['advancedFields'][] = 'target';
            }
            unset($config['showTargetField']);
        }

        if (isset($config['showUrlSuffixField'])) {
            if ($config['showUrlSuffixField'] === true) {
                $config['advancedFields'][] = 'urlSuffix';
            }
            unset($config['showUrlSuffixField']);
        }

        if (isset($config['graphqlMode'])) {
            $config['fullGraphqlData'] = ArrayHelper::remove($config, 'graphqlMode') === 'full';
        }

        // Default fullGraphqlData to false for existing fields
        if (isset($config['id']) && !isset($config['fullGraphqlData'])) {
            $config['fullGraphqlData'] = false;
        }

        parent::__construct($config);
    }

    public function fields(): array
    {
        $fields = parent::fields();
        unset($fields['placeholder']);
        return $fields;
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['types'], ArrayValidator::class];
        $rules[] = [['types', 'maxLength'], 'required'];
        $rules[] = [['maxLength'], 'number', 'integerOnly' => true, 'min' => 10];
        return $rules;
    }

    /**
     * @deprecated in 5.6.0
     */
    public function getShowTargetField(): bool
    {
        return in_array('target', $this->advancedFields);
    }

    /**
     * @deprecated in 5.6.0
     */
    public function setShowTargetField(bool $showTargetField): void
    {
        if (!$this->getShowTargetField()) {
            $this->advancedFields[] = 'target';
        }
    }

    /**
     * Returns the link types available to the field.
     *
     * @return array<string,BaseLinkType>
     */
    public function getLinkTypes(): array
    {
        if (!isset($this->_linkTypes)) {
            $this->_linkTypes = [];
            $types = self::types();

            foreach ($this->types as $typeId) {
                if (isset($types[$typeId])) {
                    $this->_linkTypes[$typeId] = Component::createComponent([
                        'type' => $types[$typeId],
                        'settings' => $this->typeSettings[$typeId] ?? [],
                    ], BaseLinkType::class);
                }
            }
        }

        return $this->_linkTypes;
    }

    private function resolveType(string $value): string
    {
        $linkTypes = $this->getLinkTypes();

        // check URL last, if it's selected
        $urlType = ArrayHelper::remove($linkTypes, UrlType::id());
        if ($urlType) {
            $linkTypes[UrlType::id()] = $urlType;
        }

        foreach ($linkTypes as $id => $linkType) {
            if ($linkType->supports($value)) {
                return $id;
            }
        }

        // See if any unselected types support it
        foreach (self::types() as $typeId => $type) {
            if (!isset($linkTypes[$typeId]) && $type !== UrlType::class) {
                $linkType = Component::createComponent($type, BaseLinkType::class);
                if ($linkType->supports($value)) {
                    return $linkType::id();
                }
            }
        }

        return UrlType::id();
    }

    public function getSettingsHtml(): ?string
    {
        return $this->settingsHtml(false);
    }

    public function getReadOnlySettingsHtml(): ?string
    {
        return $this->settingsHtml(true);
    }

    private function settingsHtml(bool $readOnly): string
    {
        // Sort types by the order from the config and if anything remains by the label, with URL at the top
        // get only the selected types
        /** @var Collection<string,class-string<BaseLinkType>> $selectedTypes */
        $selectedTypes = Collection::make();
        foreach (self::types() as $typeId => $type) {
            if (in_array($typeId, $this->types)) {
                $selectedTypes[$typeId] = $type;
            }
        }

        // now get the remaining types (if there are any)
        $remainingTypes = Collection::make();
        if ($selectedTypes->count() < count(self::types())) {
            $remainingTypes = Collection::make(self::types())
                ->filter(fn ($value, $key): bool => !isset($selectedTypes[$key]))
                // and sort them by label, with URL at the top
                ->sort(function (string $a, string $b): int {
                    /** @var class-string<BaseLinkType> $a */
                    /** @var class-string<BaseLinkType> $b */
                    if ($a === UrlType::class) {
                        return -1;
                    }
                    if ($b === UrlType::class) {
                        return 1;
                    }
                    return $a::displayName() <=> $b::displayName();
                });
        }

        // combine both array of types
        $types = $selectedTypes->merge($remainingTypes);

        $linkTypeOptions = $types->map(fn (string $type): array => [
            'label' => $type::displayName(),
            'value' => $type::id(),
        ])->all();

        $html = Cp::checkboxSelectFieldHtml([
            'label' => Craft::t('app', 'Allowed Link Types'),
            'id' => 'types',
            'fieldClass' => 'mb-0',
            'name' => 'types',
            'options' => $linkTypeOptions,
            'values' => $this->types,
            'required' => true,
            'targetPrefix' => 'types-',
            'sortable' => true,
            'disabled' => $readOnly,
        ]);

        $linkTypes = $this->getLinkTypes();
        $view = Craft::$app->getView();

        foreach ($types->all() as $typeId => $typeClass) {
            /** @var BaseLinkType $linkType */
            $linkType = $linkTypes[$typeId] ?? Component::createComponent($typeClass, BaseLinkType::class);
            $typeSettingsHtml = $view->namespaceInputs(
                fn () => $readOnly ? $linkType->getReadOnlySettingsHtml() : $linkType->getSettingsHtml(),
                "typeSettings[$typeId]",
            );
            if ($typeSettingsHtml) {
                $html .=
                    Html::beginTag('div', [
                        'id' => "types-$typeId",
                        'class' => array_keys(array_filter([
                            'pt-xl' => true,
                            'hidden' => !isset($linkTypes[$typeId]),
                        ])),
                    ]) .
                    Html::tag('hr') .
                    $typeSettingsHtml .
                    Html::endTag('div');
            }
        }

        $html .=
            Html::tag('hr') .
            Cp::lightswitchFieldHtml([
                'label' => Craft::t('app', 'Show the “Label” field'),
                'id' => 'show-label-field',
                'name' => 'showLabelField',
                'on' => $this->showLabelField,
                'disabled' => $readOnly,
            ]) .
            Cp::checkboxSelectFieldHtml([
                'label' => Craft::t('app', 'Advanced Fields'),
                'id' => 'attribute-fields',
                'name' => 'advancedFields',
                'options' => [
                    ['label' => Craft::t('app', 'URL Suffix'), 'value' => 'urlSuffix'],
                    ['label' => Craft::t('app', 'Target'), 'value' => 'target'],
                    ['label' => Craft::t('app', 'Title Text'), 'value' => 'title'],
                    ['label' => Craft::t('app', 'Class Name'), 'value' => 'class'],
                    ['label' => Craft::t('app', 'ID'), 'value' => 'id'],
                    ['label' => Template::raw(Craft::t('app', 'Relation ({ex})', ['ex' => '<code>rel</code>'])), 'value' => 'rel'],
                    ['label' => Craft::t('app', 'ARIA Label'), 'value' => 'ariaLabel'],
                    ['label' => Craft::t('app', 'Download'), 'value' => 'download'],
                ],
                'values' => $this->advancedFields,
                'sortable' => true,
                'disabled' => $readOnly,
            ]) .
            Html::tag('hr') .
            Html::button(Craft::t('app', 'Advanced'), options: [
                'class' => 'fieldtoggle',
                'data' => ['target' => 'advanced'],
            ]) .
            Html::beginTag('div', [
                'id' => 'advanced',
                'class' => 'hidden',
            ]) .
            Cp::textFieldHtml([
                'label' => Craft::t('app', 'Max Length'),
                'instructions' => Craft::t('app', 'The maximum length (in bytes) the field can hold.'),
                'id' => 'maxLength',
                'name' => 'maxLength',
                'type' => 'number',
                'min' => '10',
                'step' => '10',
                'value' => $this->maxLength,
                'errors' => $this->getErrors('maxLength'),
                'data' => ['error-key' => 'maxLength'],
                'disabled' => $readOnly,
            ]);

        if (Craft::$app->getConfig()->getGeneral()->enableGql) {
            $html .=
                Cp::selectFieldHtml([
                    'label' => Craft::t('app', 'GraphQL Mode'),
                    'id' => 'graphql-mode',
                    'name' => 'graphqlMode',
                    'options' => [
                        ['label' => Craft::t('app', 'Full data'), 'value' => 'full'],
                        ['label' => Craft::t('app', 'URL only'), 'value' => 'url'],
                    ],
                    'value' => $this->fullGraphqlData ? 'full' : 'url',
                    'disabled' => $readOnly,
                ]);
        }

        $html .= Html::endTag('div');

        return $html;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        // if this was set due to propagateAll for a fresh element (as opposed to the translation method),
        // and an element is selected, swap it with the same element in the current site (if it exists);
        // this flow will kick in for all cases apart from nested entries when field uses "none" propagation method
        if (
            $value instanceof LinkData &&
            $element?->propagating &&
            ($element->propagateAll || ($element->isNewForSite && !isset($element->duplicateOf))) &&
            isset($element->propagatingFrom) &&
            $this->getTranslationKey($element) !== $this->getTranslationKey($element->propagatingFrom)
        ) {
            $value = $this->localizeLinkValue($value, $element);
        }

        // as above but specifically for nested entries when field uses "none" propagation method
        if (
            $value instanceof LinkData &&
            !$element?->propagating &&
            isset($element->duplicateOf) &&
            ($element->propagateAll || $element->isNewForSite)
        ) {
            if ($this->getTranslationKey($element) !== $this->getTranslationKey($element->duplicateOf)) {
                $value = $this->localizeLinkValue($value, $element);
            }
        }

        if ($value instanceof LinkData) {
            return $value;
        }

        $linkTypes = $this->getLinkTypes();

        if (is_array($value)) {
            $typeId = $value['type'] ?? UrlType::id();
            if (!is_string($typeId)) {
                return null;
            }

            if (!isset(self::types()[$typeId])) {
                return is_string($value['value'] ?? null) && $value['value'] !== '' ? new MissingLinkData($value) : null;
            }

            foreach (['label', 'urlSuffix', 'target', 'title', 'class', 'id', 'rel', 'ariaLabel', 'filename'] as $attribute) {
                if (isset($value[$attribute]) && !is_string($value[$attribute])) {
                    unset($value[$attribute]);
                }
            }

            $config = array_filter([
                'label' => (!empty($value['label']) && $this->showLabelField) ? $value['label'] : null,
                'urlSuffix' => (!empty($value['urlSuffix']) && in_array('urlSuffix', $this->advancedFields)) ? $value['urlSuffix'] : null,
                'target' => (!empty($value['target']) && in_array('target', $this->advancedFields)) ? $value['target'] : null,
                'title' => (!empty($value['title']) && in_array('title', $this->advancedFields)) ? $value['title'] : null,
                'class' => (!empty($value['class']) && in_array('class', $this->advancedFields))
                    ? (implode(' ', array_map(Html::id(...), explode(' ', $value['class']))))
                    : null,
                'id' => (!empty($value['id']) && in_array('id', $this->advancedFields)) ? Html::id($value['id']) : null,
                'rel' => (!empty($value['rel']) && in_array('rel', $this->advancedFields))
                    ? (implode(' ', array_map(Html::id(...), explode(' ', $value['rel']))))
                    : null,
                'ariaLabel' => (!empty($value['ariaLabel']) && in_array('ariaLabel', $this->advancedFields)) ? $value['ariaLabel'] : null,
                'download' => (!empty($value['download']) && in_array('download', $this->advancedFields)) ? (bool)$value['download'] : null,
                'filename' => (!empty($value['filename']) && in_array('download', $this->advancedFields)) ? $value['filename'] : null,
            ]);

            $value = $value['value'] ?? $value[$typeId]['value'] ?? '';

            if (is_string($value)) {
                $value = trim($value);
            }

            if (!$value || is_array($value)) {
                return null;
            }

            if (isset($config['urlSuffix']) && !str_starts_with($config['urlSuffix'], '#')) {
                $config['urlSuffix'] = StringHelper::ensureLeft($config['urlSuffix'], '?');
            }

            $linkType = $linkTypes[$typeId] ?? Component::createComponent(self::types()[$typeId], BaseLinkType::class);
            $value = $linkType->normalizeValue($value);
        } else {
            if (!$value) {
                return null;
            }

            $typeId = $this->resolveType($value);
            $linkType = $linkTypes[$typeId] ?? Component::createComponent(self::types()[$typeId], BaseLinkType::class);
            $config = [];
        }

        $link = new LinkData($value, $linkType, $config);

        if ($element && isset($this->id, $this->handle) && self::canEagerLoad($link)) {
            $this->setEagerLoader($link, $element, $this->id, $this->handle);
        }

        return $link;
    }

    /**
     * Eager-loads the link’s element together with the elements this field links to on the other elements from the
     * same query, the first time it’s needed.
     */
    private function setEagerLoader(LinkData $link, ElementInterface $element, int $fieldId, string $handle): void
    {
        $owner = WeakReference::create($element);

        $link->setEagerLoader(static function () use ($owner, $fieldId, $handle): void {
            $element = $owner->get();

            if (!isset($element->elementQueryResult)) {
                return;
            }

            // Only the links whose elements haven’t been fetched, so eager-loaded elements aren’t replaced
            $elements = array_values(array_filter(
                $element->elementQueryResult,
                function (ElementInterface $sibling) use ($fieldId, $handle): bool {
                    if ($sibling->getFieldLayout()?->getFieldByHandle($handle)?->id !== $fieldId) {
                        return false;
                    }

                    // Leave a link of an unknown type for its own element to report
                    $value = $sibling->getBehavior('customFields')->$handle ?? null;
                    if (is_array($value) && !isset(self::types()[$value['type'] ?? UrlType::id()])) {
                        return false;
                    }

                    $link = $sibling->getFieldValue($handle);

                    return (
                        $link instanceof LinkData &&
                        self::canEagerLoad($link) &&
                        !self::elementLinkType($link)::hasFetchedElement($link->serialize()['value'] ?? '')
                    );
                },
            ));

            if (count($elements) < 2) {
                return;
            }

            Craft::$app->getElements()->eagerLoadElements($element::class, $elements, [$handle]);
        });
    }

    /**
     * @since 5.13.0
     */
    public function getEagerLoadingMap(array $sourceElements): array|null|false
    {
        $valuesByType = [];
        foreach ($sourceElements as $sourceElement) {
            $link = $sourceElement->getFieldValue($this->handle);

            if ($link instanceof LinkData && self::canEagerLoad($link)) {
                $valuesByType[self::elementLinkType($link)::class][$sourceElement->id] = $link->serialize()['value'] ?? '';
            }
        }

        $maps = [];
        foreach ($valuesByType as $type => $values) {
            array_push($maps, ...$type::eagerLoadingMaps($values));
        }

        return $maps ?: false;
    }

    /**
     * Sets eager-loaded elements on the Link field values they were eager-loaded for, rather than on the elements,
     * so the field values remain links.
     *
     * Aliased plans are left alone, so the elements are stored under the alias, as they are for other fields. Plans
     * that could load other elements than the links resolve to are discarded, see loadsLinkedElement().
     *
     * @internal
     */
    public static function handleSetEagerLoadedElements(SetEagerLoadedElementsEvent $event): void
    {
        /** @var ElementInterface $element */
        $element = $event->sender;
        $plan = $event->plan;

        if ($plan->alias !== $plan->handle) {
            return;
        }

        $handle = (string)$plan->handle;
        $layout = $element->getFieldLayout();

        // Plans for a field layout provider’s field only map the elements of that provider
        if (str_contains($handle, ':')) {
            [$providerHandle, $handle] = explode(':', $handle, 2);

            if ($layout?->provider?->getHandle() !== $providerHandle) {
                return;
            }
        }

        if (!$layout?->getFieldByHandle($handle) instanceof self) {
            return;
        }

        $event->handled = true;
        $link = $element->getFieldValue($handle);

        if (!$link instanceof LinkData || !self::canEagerLoad($link) || !self::loadsLinkedElement($plan)) {
            return;
        }

        if (!empty($event->elements)) {
            $link->setEagerLoadedElement($event->elements[0]);
            return;
        }

        // Looked up by this plan; the elements it finds replace this
        $type = self::elementLinkType($link);
        $value = $link->serialize()['value'] ?? '';

        if (!$type::hasFetchedElement($value)) {
            $type::rememberElement($value, null);
        }
    }

    /**
     * Returns whether the plan loads the elements the links resolve to.
     *
     * Plans with extra criteria or a query callback could load other elements, and plans limited to some sites could
     * change which site a link without one resolves to.
     */
    private static function loadsLinkedElement(EagerLoadPlan $plan): bool
    {
        return (
            $plan->configureQuery === null &&
            $plan->siteIds === null &&
            empty(array_diff(array_keys($plan->criteria), ['status', 'drafts', 'revisions', 'withTransforms']))
        );
    }

    /**
     * Returns the element link type of a link that can be eager-loaded.
     */
    private static function elementLinkType(LinkData $link): BaseElementLinkType
    {
        /** @var BaseElementLinkType */
        return $link->getLinkType();
    }

    /**
     * Returns whether the link’s element can be eager-loaded, which requires an element link type that fetches
     * elements the default way.
     */
    private static function canEagerLoad(LinkData $link): bool
    {
        $type = $link->getLinkType()::class;

        return self::$_eagerLoadableTypes[$type] ??= (
            is_subclass_of($type, BaseElementLinkType::class) &&
            (new ReflectionMethod($type, 'element'))->class === BaseElementLinkType::class &&
            (new ReflectionMethod($type, 'elementQuery'))->class === BaseElementLinkType::class
        );
    }

    /**
     * Localize the value of the link field when linking to an element.
     */
    private function localizeLinkValue(LinkData $value, ElementInterface $element): LinkData|array
    {
        $linkedElement = $value->getElement();
        if ($linkedElement && $linkedElement::isLocalized()) {
            $localizedQuery = $linkedElement->getLocalized();
            if (
                $localizedQuery instanceof ElementQueryInterface &&
                $localizedQuery->siteId($element->siteId)->exists()
            ) {
                $type = $value->getType();
                return [
                    'type' => $type,
                    'value' => sprintf('{%s:%s@%s:url}', $linkedElement::refHandle(), $linkedElement->id, $element->siteId),
                ];
            }
        }

        return $value;
    }

    public function useFieldset(): bool
    {
        return true;
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        $linkTypes = $this->getLinkTypes();
        $valueTypeId = null;

        /** @var LinkData|null $value */
        if ($value) {
            $valueTypeId = $value->type;

            if (!isset($linkTypes[$valueTypeId])) {
                $type = self::types()[$valueTypeId] ?? null;
                if ($type) {
                    $linkTypes[$valueTypeId] = Component::createComponent($type, BaseLinkType::class);
                } else {
                    $value = null;
                }
            }
        }

        if (!$value) {
            $valueTypeId = array_key_first($linkTypes);
        }

        $id = $this->getInputId();
        $view = Craft::$app->getView();

        $view->registerJsWithVars(fn ($id): string => <<<JS
new Craft.LinkField($('#' + $id));
JS, [
            $view->namespaceInputId($id),
        ]);

        $typeInputName = "$this->handle[type]";

        if (count($linkTypes) === 1) {
            $innerHtml = Html::hiddenInput($typeInputName, $valueTypeId);
        } else {
            $namespacedId = $view->namespaceInputId($id);
            $js = <<<JS
$('#$namespacedId-type').on('change', e => {
  const type = $('#$namespacedId-type').val();
  $('#$namespacedId')
    .attr('type', type)
    .attr('inputmode', type);
});
JS;
            $view->registerJs($js);

            $innerHtml = Cp::selectHtml([
                'id' => "$id-type",
                'describedBy' => $this->describedBy,
                'name' => $typeInputName,
                'options' => array_map(fn (BaseLinkType $linkType): array => [
                    'label' => $linkType::displayName(),
                    'value' => $linkType::id(),
                ], $linkTypes),
                'value' => $valueTypeId,
                'inputAttributes' => [
                    'aria' => [
                        'label' => Craft::t('app', 'URL type'),
                    ],
                ],
                'toggle' => true,
                'targetPrefix' => "$id-",
            ]);
        }

        foreach ($linkTypes as $typeId => $linkType) {
            $containerId = "$id-$typeId";
            $nsContainerId = $view->namespaceInputId($containerId);
            $selected = $typeId === $valueTypeId;
            $typeValue = $selected ? $value?->serialize()['value'] : null;
            $isTextLink = is_subclass_of($linkType, BaseTextLinkType::class);
            $innerHtml .=
                Html::beginTag('div', [
                    'id' => $containerId,
                    'class' => array_keys(array_filter([
                        'flex-grow' => true,
                        'hidden' => !$selected,
                        'text-link' => $isTextLink,
                    ])),
                    'data' => ['link-type' => $typeId],
                ]) .
                $view->namespaceInputs(
                    fn () => $linkType->inputHtml($this, $typeValue, $nsContainerId),
                    "$this->handle[$typeId]",
                ) .
                Html::endTag('div');
        }

        $pane = $this->showLabelField || $this->advancedFields !== [];
        $html =
            Html::beginTag('div', [
                'id' => $id,
                'class' => $pane ? ['pane', 'hairline', 'padding-m'] : null,
            ]) .
            Html::beginTag('div', [
                'class' => 'link-input',
                'data' => ['link-field' => true],
            ]) .
            Html::tag('div', $innerHtml, [
                'class' => ['flex', 'flex-nowrap'],
            ]) .
            Html::endTag('div');

        if ($this->showLabelField) {
            $html .= Cp::textFieldHtml([
                'fieldClass' => 'my-m',
                'fieldAttributes' => [
                    'data' => ['label-field' => true],
                ],
                'label' => Craft::t('app', 'Label'),
                'id' => "$id-label",
                'name' => "$this->handle[label]",
                'value' => $value?->getLabel(true),
                'placeholder' => $value?->getLabel(false),
            ]);
        }

        if ($this->advancedFields !== []) {
            $html .=
                Html::button(Craft::t('app', 'Advanced'), options: [
                    'class' => ['fieldtoggle', 'mb-0'],
                    'data' => ['target' => "$id-advanced"],
                ]) .
                Html::beginTag('div', [
                    'id' => "$id-advanced",
                    'class' => ['hidden', 'meta', 'pane', 'hairline'],
                ]);

            foreach ($this->advancedFields as $field) {
                $html .= match ($field) {
                    'urlSuffix' => Cp::textFieldHtml([
                        'fieldClass' => 'info-icon-instructions',
                        'label' => Craft::t('app', 'URL Suffix'),
                        'instructions' => Craft::t('app', 'Query params (e.g. {ex1}) or a URI fragment (e.g. {ex2}) that should be appended to the URL.', [
                            'ex1' => '`?p1=foo&p2=bar`',
                            'ex2' => '`#anchor`',
                        ]),
                        'id' => "$id-url-suffix",
                        'name' => "$this->handle[urlSuffix]",
                        'value' => $value?->urlSuffix,
                    ]),
                    'target' => Cp::lightswitchFieldHtml([
                        'label' => Craft::t('app', 'Open in a new tab'),
                        'id' => "$id-target",
                        'name' => "$this->handle[target]",
                        'on' => $value?->target,
                        'value' => '_blank',
                    ]),
                    'title' => Cp::textFieldHtml([
                        'label' => Craft::t('app', 'Title Text'),
                        'id' => "$id-title",
                        'name' => "$this->handle[title]",
                        'value' => $value?->title,
                    ]),
                    'class' => Cp::textFieldHtml([
                        'fieldClass' => 'info-icon-instructions',
                        'class' => 'code',
                        'label' => Craft::t('app', 'Class Name'),
                        'instructions' => Craft::t('app', 'Separate multiple values with spaces.'),
                        'id' => "$id-class",
                        'name' => "$this->handle[class]",
                        'value' => $value?->class,
                    ]),
                    'id' => Cp::textFieldHtml([
                        'class' => 'code',
                        'label' => Craft::t('app', 'ID'),
                        'id' => "$id-id",
                        'name' => "$this->handle[id]",
                        'value' => $value?->id,
                    ]),
                    'rel' => Cp::textfieldHtml([
                        'fieldClass' => 'info-icon-instructions',
                        'class' => 'code',
                        'label' => Craft::t('app', 'Relation ({ex})', ['ex' => '<code>rel</code>']),
                        'instructions' => Craft::t('app', 'Separate multiple values with spaces.'),
                        'id' => "$id-rel",
                        'name' => "$this->handle[rel]",
                        'value' => $value?->rel,
                    ]),
                    'ariaLabel' => Cp::textFieldHtml([
                        'label' => Craft::t('app', 'ARIA Label'),
                        'id' => "$id-aria-label",
                        'name' => "$this->handle[ariaLabel]",
                        'value' => $value?->ariaLabel,
                    ]),
                    'download' =>
                        Cp::lightswitchFieldHtml([
                            'label' => Craft::t('app', 'Download'),
                            'id' => "$id-download",
                            'name' => "$this->handle[download]",
                            'on' => $value?->download,
                            'toggle' => "$id-filename-field",
                        ]) .
                        Cp::textFieldHtml([
                            'fieldClass' => !$value?->download ? 'hidden' : null,
                            'fieldAttributes' => [
                                'data' => ['filename-field' => true],
                            ],
                            'label' => Craft::t('app', 'Filename'),
                            'id' => "$id-filename",
                            'name' => "$this->handle[filename]",
                            'value' => $value?->getFilename(),
                            'placeholder' => $value?->getFilename(false),
                        ]),
                };
            }

            $html .= Html::endTag('div');
        }

        $html .= Html::endTag('div');

        return $html;
    }

    public function getElementValidationRules(): array
    {
        return [
            [
                function (ElementInterface $element): void {
                    /** @var LinkData $value */
                    $value = $element->getFieldValue($this->handle);
                    if ($value instanceof MissingLinkData) {
                        $source = $element->propagatingFrom ?? $element;
                        if ($source->resaving || !$source->isFieldDirty($this->handle)) {
                            return;
                        }
                    }
                    $linkTypes = $this->getLinkTypes();
                    if (!isset($linkTypes[$value->type])) {
                        $type = self::types()[$value->type] ?? null;
                        $element->addError("field:$this->handle", Craft::t('app', '{attribute} no longer allows {type} links.', [
                            'attribute' => $this->getUiLabel(),
                            'type' => is_subclass_of($type, BaseLinkType::class) ? $type::displayName() : $type,
                        ]));
                        return;
                    }
                    $linkType = $linkTypes[$value->type];
                    $value = $value->serialize()['value'];
                    $error = null;
                    if (!$linkType->validateValue($value, $error)) {
                        /** @var string|null $error */
                        $element->addError("field:$this->handle", $error ?? Craft::t('yii', '{attribute} is invalid.', [
                            'attribute' => $this->getUiLabel(),
                        ]));
                        return;
                    }

                    $stringValidator = new StringValidator(['max' => $this->maxLength]);
                    if (!$stringValidator->validate($value, $error)) {
                        $element->addError("field:$this->handle", $error);
                    }
                },
            ],
        ];
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        if (parent::isValueEmpty($value, $element)) {
            return true;
        }

        /** @var LinkData $value */
        $value = $element->getFieldValue($this->handle);
        $linkTypes = $this->getLinkTypes();
        $linkType = $linkTypes[$value->type] ?? $linkTypes[UrlType::id()] ?? new UrlType();
        $value = $value->serialize()['value'];

        return $linkType->isValueEmpty($value);
    }

    public function getElementConditionRuleType(): array|string|null
    {
        return LinkFieldConditionRule::class;
    }

    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        return $value instanceof LinkData ? (string)$value->getLink() : '';
    }

    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (!$value) {
            $url = Craft::$app->getSites()->getPrimarySite()->getBaseUrl() ?? 'https://craftcms.com/';
            $value = new LinkData($url, new UrlType());
        }

        return $this->getPreviewHtml($value, new EntryElement());
    }

    public function getContentGqlType(): Type|array
    {
        return [
            'name' => $this->handle,
            'type' => $this->fullGraphqlData ? LinkDataType::generateType($this) : Type::string(),
            'resolve' => function ($source, array $arguments, $context, ResolveInfo $resolveInfo) {
                $value = $source->getFieldValue(Gql::getFieldNameWithAlias($resolveInfo, $source, $context));

                // Leave out links to elements the schema can't query
                if ($value instanceof LinkData && !$this->canQueryLinkedElementWithGql($value)) {
                    $value = null;
                }

                return Gql::applyDirectives($source, $resolveInfo, $value);
            },
        ];
    }

    /**
     * Returns whether the active GraphQL schema can query the element a link links to, if it links to one.
     */
    private function canQueryLinkedElementWithGql(LinkData $value): bool
    {
        $element = $value->getElement();
        if (!$element) {
            return true;
        }

        // Use the link's own type, which may no longer be one of the field's types
        $linkType = $value->getLinkType();
        $resolverClass = $linkType instanceof BaseElementLinkType ? $linkType::elementResolverClass() : null;
        if ($resolverClass === null) {
            return true;
        }

        $allowedSiteIds = array_map(fn (Site $site): int => $site->id, Gql::getAllowedSites());
        if (!in_array($element->siteId, $allowedSiteIds)) {
            return false;
        }

        // Check the linked element itself through the schema-scoped query, with the default status and without
        // drafts or revisions, unless the schema can query them
        $arguments = [
            'id' => $element->id,
            'siteId' => $element->siteId,
            'drafts' => Gql::canQueryDrafts() ? null : false,
            'revisions' => Gql::canQueryRevisions() ? null : false,
        ];
        if (Gql::canQueryInactiveElements()) {
            $arguments['status'] = null;
        }

        $query = $resolverClass::prepareRootQuery($arguments);
        return $query instanceof ElementQueryInterface && $query->exists();
    }

    public function getContentGqlMutationArgumentType(): Type|array
    {
        return [
            'name' => $this->handle,
            'type' => $this->fullGraphqlData ? self::linkDataInputType() : Type::string(),
            'description' => $this->instructions,
            // MCP describes values nested in other fields’ input, such as Matrix entries, with this field’s own schema
            'inputSchema' => $this->getInputSchema(),
        ];
    }

    private static function linkDataInputType(): InputObjectType
    {
        $typeName = 'LinkDataInput';
        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => [
                'type' => Type::string(),
                'value' => Type::string(),
                'label' => Type::string(),
                'urlSuffix' => Type::string(),
                'target' => [
                    'type' => Type::string(),
                    'description' => 'Set to `_blank` to open the link in a new tab.',
                ],
                'title' => Type::string(),
                'class' => Type::string(),
                'id' => Type::string(),
                'rel' => Type::string(),
                'ariaLabel' => Type::string(),
                'download' => Type::boolean(),
                'filename' => Type::string(),
            ],
        ]));
    }

    public function getRelationTargetIds(ElementInterface $element): array
    {
        $targetIds = [];
        /** @var LinkData|null $value */
        $value = $element->getFieldValue($this->handle);
        $element = $value?->getElement();
        if ($element) {
            $targetIds[] = $element->id;
        }
        return $targetIds;
    }

    /**
     * @since 5.12.0
     */
    public function getInputSchema(): array
    {
        // MCP accepts whole links whatever the GraphQL mode is, and still accepts the URL strings that fields in the
        // “URL only” mode took before
        $schema = GqlInputSchema::fromType(self::linkDataInputType());
        $schema['type'] = ['object', 'string', 'null'];

        // LinkDataInput is shared by all Link fields, so leave out the advanced fields this one doesn’t show
        $accepted = ['type', 'value', 'label', ...$this->advancedFields];
        if (in_array('download', $this->advancedFields)) {
            $accepted[] = 'filename';
        }
        $schema['properties'] = array_intersect_key($schema['properties'], array_flip($accepted));
        // MCP merges link values with the current ones
        $schema['description'] = 'A string, such as a URL or an element reference tag, changes only the link’s URL and keeps its label and advanced attributes. Advanced attributes left out of an object keep their current values. Set one to null to clear it.';

        return $schema;
    }
}
