<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Data\EagerLoadPlan;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Events\SetEagerLoadedElements;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Field\Concerns\ProvidesLinkField;
use CraftCms\Cms\Field\Conditions\LinkFieldConditionRule;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Field\Contracts\InlineEditableFieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Contracts\TracksReferencesFieldInterface;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Data\MissingLinkData;
use CraftCms\Cms\Field\LinkTypes\BaseElementLinkType;
use CraftCms\Cms\Field\LinkTypes\BaseLinkType;
use CraftCms\Cms\Field\LinkTypes\Url as UrlType;
use CraftCms\Cms\Gql\GqlHelper as Gql;
use CraftCms\Cms\Gql\GqlInputSchema;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Gql\Types\Generators\LinkDataType;
use CraftCms\Cms\Gql\Types\Input\LinkData as LinkDataInput;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Override;
use ReflectionMethod;
use WeakReference;

use function CraftCms\Cms\t;

/**
 * Link represents a Link field.
 *
 * @phpstan-import-type EagerLoadingMap from ElementInterface
 *
 * @since 6.0.0
 */
class Link extends Field implements EagerLoadingFieldInterface, InlineEditableFieldInterface, InputSchemaFieldInterface, MergeableFieldInterface, TracksReferencesFieldInterface
{
    use ProvidesLinkField;

    /**
     * @var array<class-string<BaseLinkType>, bool> Whether each link type’s elements can be eager-loaded
     *
     * @see canEagerLoad()
     */
    private static array $eagerLoadableTypes = [];

    #[Override]
    public static function displayName(): string
    {
        return t('Link');
    }

    #[Override]
    public static function icon(): string
    {
        return 'link';
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%s|null', LinkData::class);
    }

    #[Override]
    public static function dbType(): array
    {
        return [
            'value' => Query::TYPE_STRING,
            'type' => Query::TYPE_STRING,
            'label' => Query::TYPE_STRING,
            'urlSuffix' => Query::TYPE_STRING,
            'target' => Query::TYPE_STRING,
            'title' => Query::TYPE_STRING,
            'class' => Query::TYPE_STRING,
            'id' => Query::TYPE_STRING,
            'rel' => Query::TYPE_STRING,
            'ariaLabel' => Query::TYPE_STRING,
            'download' => Query::TYPE_BOOLEAN,
            'filename' => Query::TYPE_STRING,
        ];
    }

    /**
     * @return array<string,class-string<BaseLinkType>>
     */
    public static function types(): array
    {
        return app(LinkTypes::class)->typesById()->all();
    }

    /**
     * @var bool Whether the Label field should be shown.
     */
    public bool $showLabelField = false;

    /**
     * @var string[] Attribute fields to show.
     *
     * @phpstan-var array<'urlSuffix'|'target'|'title'|'class'|'id'|'rel'|'ariaLabel'|'download'>
     */
    public array $advancedFields = [];

    /**
     * @see linkResolver()
     */
    private LinkResolver $_linkResolver;

    /**
     * @var string[] Allowed link types
     */
    public array $types = [
        'entry',
        'url',
    ];

    /**
     * @var array<string, array<string, mixed>> Settings for the allowed types
     */
    public array $typeSettings = [];

    /**
     * @var int The maximum length (in bytes) the field can hold
     */
    public int $maxLength = 255;

    /**
     * @var bool Whether GraphQL values should be returned as objects with `type`,
     *           `value`, `label`, `urlSuffix`, and `url` keys.
     */
    public bool $fullGraphqlData = true;

    public function __construct($config = [])
    {
        $config = $this->prepareLegacyAdvancedFieldConfig($config);
        $config = $this->prepareLinkSettingsConfig($config);

        if (array_key_exists('placeholder', $config)) {
            unset($config['placeholder']);
        }

        if (isset($config['graphqlMode'])) {
            $config['fullGraphqlData'] = Arr::pull($config, 'graphqlMode') === 'full';
        }

        // Default fullGraphqlData to false for existing fields
        if (isset($config['id']) && ! isset($config['fullGraphqlData'])) {
            $config['fullGraphqlData'] = false;
        }

        parent::__construct($config);
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'maxLength' => ['required', 'integer', 'min:10'],
        ], $this->linkSettingsRules());
    }

    #[Override]
    public function attributeLabels(): array
    {
        return [
            ...parent::attributeLabels(),
            ...$this->linkSettingsAttributeLabels(),
            'maxLength' => t('Max Length'),
        ];
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return Ui::make($this->linkSettingsNodes())->add(
            UiField::make(t('Max Length'))
                ->instructions(t('The maximum length (in bytes) the field can hold.'))
                ->control(Number::make('maxLength')->min(10)->value($this->maxLength)),
        )->when(
            app(GqlSettings::class)->enabled,
            fn (Ui $ui): Ui => $ui->add(
                UiField::make(t('GraphQL Mode'))
                    ->control(Choice::make('graphqlMode')->options([
                        ['label' => t('Full data'), 'value' => 'full'],
                        ['label' => t('URL only'), 'value' => 'url'],
                    ])->value($this->fullGraphqlData ? 'full' : 'url')),
            ),
        );
    }

    /**
     * Returns the link types available to the field.
     *
     * @return array<string,BaseLinkType>
     */
    public function getLinkTypes(): array
    {
        return $this->linkResolver()->linkTypes();
    }

    private function linkResolver(): LinkResolver
    {
        return $this->_linkResolver ??= new LinkResolver(
            types: $this->types,
            typeSettings: $this->typeSettings,
            showLabelField: $this->showLabelField,
            advancedFields: $this->advancedFields,
            maxLength: $this->maxLength,
        );
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $control = $this->linkResolver()->control($context->path, $context->value);

        // Links to elements are limited to the elements the field’s link types can select, so a field that can link
        // to them only takes values copied from itself.
        foreach ($this->getLinkTypes() as $linkType) {
            if ($linkType instanceof BaseElementLinkType) {
                return $control->valueScope($this->uid ?? static::class);
            }
        }

        return $control;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function prepareLegacyAdvancedFieldConfig(array $config): array
    {
        $config['advancedFields'] ??= [];

        if (Arr::pull($config, 'showTargetField') === true) {
            $config['advancedFields'][] = 'target';
        }

        if (Arr::pull($config, 'showUrlSuffixField') === true) {
            $config['advancedFields'][] = 'urlSuffix';
        }

        return $config;
    }

    /** @return array<string, BaseLinkType> */
    protected function configuredLinkTypesForSettings(): array
    {
        return $this->getLinkTypes();
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): ?LinkData
    {
        $resolver = $this->linkResolver();

        if ($value instanceof LinkData && $element && $this->isPropagatingAcrossTranslations($element)) {
            return $resolver->localize($value, $element);
        }

        if (is_array($value) && is_string($value['type'] ?? null) && ! isset(self::types()[$value['type']])) {
            return is_string($value['value'] ?? null) && $value['value'] !== '' ? new MissingLinkData($value) : null;
        }

        $link = $resolver->normalize($value);

        if ($link !== null && $link !== $value && $element !== null && isset($this->id, $this->handle) && self::canEagerLoad($link)) {
            $this->setEagerLoader($link, $element, $this->id, $this->handle);
        }

        return $link;
    }

    #[Override]
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        $link = $this->normalizeValue($value, $element);
        if ($link instanceof MissingLinkData && $element && isset($this->handle)) {
            // The picker can only remove an unavailable link, but it posts empty attributes for it.
            $saved = $element->getFieldValue($this->handle);
            if ($saved instanceof MissingLinkData && $saved->getType() === $link->getType() &&
                $saved->serialize()['value'] === $link->serialize()['value']) {
                return $saved;
            }
        }

        return $link;
    }

    /**
     * Fetches the link’s element together with the elements this field links to on the other elements from the same
     * query, the first time it’s needed.
     */
    private function setEagerLoader(LinkData $link, ElementInterface $element, int $fieldId, string $handle): void
    {
        $owner = WeakReference::create($element);

        $link->setEagerLoader(static function () use ($owner, $fieldId, $handle): void {
            $element = $owner->get();

            if (! isset($element->elementQueryResult)) {
                return;
            }

            $valuesByType = [];
            foreach ($element->elementQueryResult as $sibling) {
                if ($sibling->getFieldLayout()?->getFieldByHandle($handle)?->id !== $fieldId) {
                    continue;
                }

                $link = $sibling->getFieldValue($handle);

                if ($link instanceof LinkData && self::canEagerLoad($link)) {
                    $valuesByType[self::elementLinkType($link)::class][] = $link->serialize()['value'] ?? '';
                }
            }

            foreach ($valuesByType as $type => $values) {
                $type::preloadElements($values);
            }
        });
    }

    /**
     * @param  list<ElementInterface>  $sourceElements
     * @return list<EagerLoadingMap>|null|false
     */
    public function getEagerLoadingMap(array $sourceElements): array|null|false
    {
        $valuesByType = [];
        foreach ($sourceElements as $sourceElement) {
            $link = $sourceElement->getFieldValue((string) $this->handle);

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
    public static function handleSetEagerLoadedElements(SetEagerLoadedElements $event): void
    {
        if ($event->plan->alias !== $event->plan->handle) {
            return;
        }

        $handle = Str::after((string) $event->plan->handle, ':');

        if (! $event->element->getFieldLayout()?->getFieldByHandle($handle) instanceof self) {
            return;
        }

        $event->handled = true;

        if ($event->elements === []) {
            return;
        }

        $link = $event->element->getFieldValue($handle);

        if ($link instanceof LinkData && self::loadsLinkedElement($event->plan)) {
            $link->setEagerLoadedElement($event->elements[0]);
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
        return $plan->configureQuery === null &&
            $plan->siteIds === null &&
            array_diff(array_keys($plan->criteria), ['status', 'drafts', 'revisions', 'withTransforms']) === [];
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

        return self::$eagerLoadableTypes[$type] ??= is_subclass_of($type, BaseElementLinkType::class) &&
            new ReflectionMethod($type, 'element')->class === BaseElementLinkType::class &&
            new ReflectionMethod($type, 'elementQuery')->class === BaseElementLinkType::class &&
            new ReflectionMethod($type, 'referencedElementsQuery')->class === BaseElementLinkType::class;
    }

    #[Override]
    public function useFieldset(): bool
    {
        return true;
    }

    /** @return list<Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        return [
            function (string $attribute, ?LinkData $value, Closure $fail) use ($element): void {
                if ($value === null) {
                    return;
                }
                if ($value instanceof MissingLinkData) {
                    $source = $element->propagatingFrom ?? $element;
                    $changed = $source instanceof Element && $source->resaving
                        ? in_array($this->handle, $source->getExplicitlyDirtyFields(), true)
                        : $element->isFieldDirty($this->handle);
                    if ($changed) {
                        $fail(t('This link type is no longer available.'));
                    }

                    return;
                }
                $error = $this->linkResolver()->validate($value, ':attribute');

                if ($error !== null) {
                    $fail($error);
                }
            },
        ];
    }

    #[Override]
    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        if (parent::isValueEmpty($value, $element)) {
            return true;
        }

        /** @var LinkData $value */
        $value = $element->getFieldValue($this->handle);

        return $this->linkResolver()->isEmpty($value);
    }

    public function getElementConditionRuleType(): string
    {
        return LinkFieldConditionRule::class;
    }

    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        $html = $value instanceof LinkData ? (string) $value->getLink() : '';

        return $html === '' ? '' : Html::tag('craft-link', $html);
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (! $value) {
            $url = Sites::getPrimarySite()->getBaseUrl() ?? 'https://craftcms.com/';
            $value = new LinkData($url, new UrlType);
        }

        return $this->getPreviewHtml($value, new EntryElement);
    }

    /** @return array{name:string|null, type:Type, resolve:Closure} */
    #[Override]
    public function getContentGqlType(): array
    {
        return [
            'name' => $this->handle,
            'type' => $this->fullGraphqlData ? LinkDataType::generateType($this) : Type::string(),
            'resolve' => function ($source, array $arguments, $context, ResolveInfo $resolveInfo) {
                $value = $source->getFieldValue(Gql::getFieldNameWithAlias($resolveInfo, $source, $context));

                // Leave out links to elements the schema can't query
                if ($value instanceof LinkData && ! self::canQueryLinkedElementWithGql($value)) {
                    $value = null;
                }

                return Gql::applyDirectives($source, $resolveInfo, $value);
            },
        ];
    }

    /**
     * Returns whether the active GraphQL schema can query the element a link links to, if it links to one.
     *
     * @internal
     */
    public static function canQueryLinkedElementWithGql(LinkData $link): bool
    {
        $element = $link->getElement();
        if (! $element instanceof ElementInterface) {
            return true;
        }

        // Use the link's own type, which may no longer be one of the field's types
        $linkType = $link->getLinkType();
        $resolverClass = $linkType instanceof BaseElementLinkType ? $linkType::elementResolverClass() : null;
        if ($resolverClass === null) {
            return true;
        }

        $allowedSiteIds = array_map(fn (Site $site): int => $site->id, Gql::getAllowedSites());
        if (! in_array($element->siteId, $allowedSiteIds, true)) {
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

    /** @return array{name: string, type: Type, description: string|null, inputSchema: array<string, mixed>} */
    #[Override]
    public function getContentGqlMutationArgumentType(): Type|array
    {
        return [
            'name' => $this->handle,
            'type' => $this->fullGraphqlData ? LinkDataInput::getType() : Type::string(),
            'description' => $this->instructions,
            // MCP describes values nested in other fields’ input, such as Matrix entries, with this field’s own schema
            'inputSchema' => $this->getInputSchema(),
        ];
    }

    public function getReferenceTargetIds(ElementInterface $element): array
    {
        /** @var LinkData|null $value */
        $value = $element->getFieldValue($this->handle);

        return $this->linkResolver()->referenceTargetIds($value);
    }

    public function replaceReferences(ElementInterface $element, array $oldTargetIds, int $newTargetId): bool
    {
        /** @var LinkData|null $value */
        $value = $element->getFieldValue($this->handle);
        $newValue = $this->linkResolver()->replaceReference($value, $oldTargetIds, $newTargetId);

        if ($newValue === null) {
            return false;
        }

        $element->setFieldValue($this->handle, $newValue);

        return true;
    }

    /** @return array<string, mixed> */
    public function getInputSchema(): array
    {
        // MCP accepts whole links whatever the GraphQL mode is, and still accepts the URL strings that fields in the
        // “URL only” mode took before
        $schema = GqlInputSchema::fromType(LinkDataInput::getType());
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
