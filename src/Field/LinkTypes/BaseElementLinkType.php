<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\LinkTypes;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Gql\Resolvers\ElementResolver;
use CraftCms\Cms\Site\Exceptions\SiteNotFoundException;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ConditionBuilder;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Override;
use WeakReference;

use function CraftCms\Cms\t;

/**
 * Base element link type.
 *
 * @phpstan-import-type EagerLoadingMap from ElementInterface
 *
 * @since 6.0.0
 */
abstract class BaseElementLinkType extends BaseLinkType
{
    /**
     * Fetched elements, by link type and value. Eager-loaded elements are only weakly referenced, as their links keep
     * them, and they keep the elements they were eager-loaded for.
     *
     * @var array<class-string,array<string,ElementInterface|WeakReference<ElementInterface>|false>>
     *
     * @see element()
     * @see rememberElement()
     */
    private static array $fetchedElements = [];

    /**
     * Forgets the linked elements fetched so far, so a long-lived worker doesn't keep them between requests.
     *
     * @internal
     */
    public static function forgetFetchedElements(): void
    {
        self::$fetchedElements = [];
    }

    /**
     * Returns whether the element linked by the given value has been fetched.
     *
     * @internal
     */
    public static function hasFetchedElement(string $value): bool
    {
        return self::fetchedElement($value) !== null;
    }

    /**
     * Remembers the eager-loaded element linked by the given value, so element() doesn’t fetch it again.
     *
     * The element is only weakly referenced: the link it was eager-loaded for keeps it, and it keeps the elements it was
     * eager-loaded for through its eager-loading info.
     *
     * @internal
     */
    public static function rememberElement(string $value, ElementInterface $element): void
    {
        self::$fetchedElements[static::class][$value] = WeakReference::create($element);
    }

    /**
     * Returns the fetched element linked by the given value, `false` if there is none, or `null` if it hasn’t been
     * fetched or is no longer kept.
     */
    private static function fetchedElement(string $value): ElementInterface|false|null
    {
        $element = self::$fetchedElements[static::class][$value] ?? null;

        if ($element instanceof WeakReference) {
            $element = $element->get();

            if ($element === null) {
                unset(self::$fetchedElements[static::class][$value]);
            }
        }

        return $element;
    }

    /**
     * Returns the element type this link type is for.
     *
     * @return class-string<ElementInterface>
     */
    abstract protected static function elementType(): string;

    public static function id(): string
    {
        return static::elementType()::refHandle();
    }

    #[Override]
    public static function displayName(): string
    {
        return static::elementType()::displayName();
    }

    /**
     * Returns the GraphQL type that elements of this type should
     *
     * @since 5.7.0
     */
    public static function elementGqlType(): Type
    {
        return static::elementType()::baseGqlType();
    }

    /**
     * Returns the [[ElementResolver]] class whose top-level query linked elements should run through in GraphQL, so
     * links only resolve to elements the active schema can read.
     *
     * Link types that don’t override this (the default) resolve to any element, for backwards compatibility.
     *
     * @return class-string<ElementResolver>|null
     *
     * @since 5.12.7
     */
    public static function elementResolverClass(): ?string
    {
        return null;
    }

    /** @var list<string>|null The element sources elements can be linked from */
    public ?array $sources = null;

    /**
     * @phpstan-var ElementConditionInterface|array{class:class-string<ElementConditionInterface>}|null
     *
     * @see getSelectionCondition()
     * @see setSelectionCondition()
     */
    private array|null|ElementConditionInterface $_selectionCondition = null;

    /** @param array<string, bool|list<string>|null> $config */
    public function __construct($config = [])
    {
        if (
            isset($config['sources']) &&
            (! is_array($config['sources']) || empty($config['sources']) || $config['sources'] === ['*'])
        ) {
            unset($config['sources']);
        }

        parent::__construct($config);
    }

    public function supports(string $value): bool
    {
        return (bool) preg_match(sprintf('/^\{%s:(\d+)(@(\d+))?:url\}$/', static::elementType()::refHandle()), $value);
    }

    #[Override]
    public function settingsNodes(string $prefix): array
    {
        // Some element types expose an “All …” source of their own (entries);
        // it becomes the group's All checkbox rather than rendering beside it.
        [$allSources, $sources] = Collection::make($this->availableSources())
            ->map(fn (array $source): array => [
                'label' => (string) $source['label'],
                'value' => $source['key'],
            ])
            ->partition(fn (array $source): bool => $source['value'] === Choice::ALL_VALUE);

        if ($sources->isEmpty() && $allSources->isEmpty()) {
            return [];
        }

        return [
            UiField::make(t('{type} Sources', ['type' => static::elementType()::displayName()]))
                ->control(Choice::make($this->settingPath($prefix, 'sources'))
                    ->multiple()
                    ->presentation(ChoicePresentation::Checkboxes)
                    ->options($sources->values()->all())
                    ->allOption($allSources->pluck('label')->first())
                    ->value($this->sources ?? ['*'])),
            $this->selectionConditionField($prefix),
        ];
    }

    /**
     * Returns the selection condition builder setting.
     */
    protected function selectionConditionField(string $prefix): UiField
    {
        $selectionCondition = $this->getSelectionCondition() ?? $this->createSelectionCondition();
        $elementType = static::elementType();

        return UiField::make(t('Selectable {type} Condition', ['type' => $elementType::pluralDisplayName()]))
            ->instructions(mb_ucfirst(t('Only allow {type} to be selected if they match the following rules:', [
                'type' => $elementType::pluralLowerDisplayName(),
            ])))
            ->control(ConditionBuilder::make($this->settingPath($prefix, 'selectionCondition'))
                ->conditionClass($selectionCondition::class)
                ->queryParams(['site'])
                ->forProjectConfig()
                ->value($selectionCondition->getConfig()));
    }

    #[Override]
    public function renderValue(string $value): string
    {
        return $this->element($value)?->getUrl() ?? '';
    }

    public function linkLabel(string $value): string
    {
        $element = $this->element($value);

        return $element ? (string) $element : '';
    }

    /**
     * Returns all sources available to the field, based on
     * [[availableSources()]] plus any custom sources for the element type.
     *
     * @return array<int, array{key:string, label:string, type:string}>
     */
    protected function availableSources(): array
    {
        $availableSourceKeys = array_flip($this->availableSourceKeys());

        return ElementSources::getSources(
            static::elementType(),
            ElementSources::CONTEXT_FIELD,
        )->filter(fn (array $source): bool => (
            ($source['type'] === ElementSources::TYPE_NATIVE && isset($availableSourceKeys[$source['key']])) ||
            $source['type'] === ElementSources::TYPE_CUSTOM
        ))
            ->all();
    }

    /**
     * Returns an array of source keys for the element type, filtering out any sources that can’t be linked to.
     *
     * @return list<string>
     */
    protected function availableSourceKeys(): array
    {
        return [];
    }

    /**
     * Returns the config array that will be passed to [[\CraftCms\Cms\Cp\FormFields::elementSelectHtml()]].
     *
     * @return array{
     *     elementType: class-string<ElementInterface>,
     *     limit: int,
     *     single: bool,
     *     sources: string|array<int, string>,
     *     criteria: array<string, bool|list<string>|string|null>,
     *     condition: array<string, mixed>|null,
     * }
     */
    protected function elementSelectConfig(): array
    {
        return [
            'elementType' => static::elementType(),
            'limit' => 1,
            'single' => true,
            'sources' => $this->sources ?? '*',
            'criteria' => $this->selectionCriteria(),
            'condition' => ($condition = $this->getSelectionCondition()) ? Conditions::configForRequest($condition) : null,
        ];
    }

    /** @return array<string, bool|list<string>|string|null> */
    protected function selectionCriteria(): array
    {
        return [
            'uri' => 'not :empty:',
        ];
    }

    /**
     * Returns the element condition that should be used to determine which elements are selectable by this link type.
     */
    public function getSelectionCondition(): ?ElementConditionInterface
    {
        if ($this->_selectionCondition !== null && ! $this->_selectionCondition instanceof ConditionInterface) {
            /** @var ElementConditionInterface $condition */
            $condition = Conditions::createCondition($this->_selectionCondition);
            if (! empty($condition->getConditionRules()->getRules())) {
                $this->_selectionCondition = $condition;
            } else {
                $this->_selectionCondition = null;
            }
        }

        return $this->_selectionCondition;
    }

    /**
     * Sets the element condition that should be used to determine which elements are selectable by this link type.
     *
     * @param  ElementConditionInterface|string|array|null  $condition
     *
     * @phpstan-param ElementConditionInterface|string|array{class:string}|null $condition
     */
    public function setSelectionCondition(mixed $condition): void
    {
        if ($condition instanceof ConditionInterface && ! $condition->getConditionRules()->getRules()) {
            $condition = null;
        }

        // Don't instantiate it unless we actually end up needing it.
        $this->_selectionCondition = $condition;
    }

    /**
     * Creates an element condition that should be used to determine which elements are selectable by this link type.
     */
    protected function createSelectionCondition(): ElementConditionInterface
    {
        return static::elementType()::createCondition();
    }

    /**
     * Returns whether the link type is configured with a selection condition.
     */
    protected function hasSelectionCondition(): bool
    {
        return isset($this->_selectionCondition);
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     kind: string,
     *     elementType: class-string<ElementInterface>,
     *     refHandle: string,
     *     elementSelectConfig: array{
     *         elementType: class-string<ElementInterface>,
     *         limit: int,
     *         single: bool,
     *         sources: string|array<int, string>,
     *         criteria: array<string, bool|list<string>|string|null>,
     *         condition: array<string, mixed>|null,
     *     },
     * }
     */
    #[Override]
    public function pickerConfig(): array
    {
        return array_merge(parent::pickerConfig(), [
            'kind' => 'element',
            'elementType' => static::elementType(),
            'refHandle' => static::elementType()::refHandle(),
            'elementSelectConfig' => $this->elementSelectConfig(),
        ]);
    }

    public function validateValue(string $value, ?string &$error = null): bool
    {
        return true;
    }

    #[Override]
    public function isValueEmpty(string $value): bool
    {
        // check if the element we're linking to still exists (e.g. it wasn't deleted)
        // we already validated the link type, so getting the element type as string
        // (instead of getting all element types ref handles) should be fine
        preg_match("/^{(?P<elementType>[\w\\\\]+):(?P<elementId>\d+)(?:@(?P<siteId>\d+))?/", $value, $matches);

        // if we couldn't get an element ID, treat the value as not empty
        // as we already checked for empty string, null and empty array in base\Field::isValueEmpty()
        if (empty($matches['elementId'])) {
            return false;
        }

        /** @var class-string<ElementInterface>|null $elementType */
        $elementType = Elements::getElementTypeByRefHandle($matches['elementType']);
        if (! $elementType) {
            return true;
        }

        return ! $elementType::find()
            ->id($matches['elementId'])
            ->siteId($matches['siteId'] ?? null)
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->revisions(null)
            ->exists();
    }

    #[Override]
    public function normalizeValue(ElementInterface|int|string $value): string
    {
        if ($value instanceof ElementInterface) {
            if (! is_a($value, static::elementType())) {
                throw new InvalidArgumentException(sprintf('$value must be an %s instance, ID, or reference tag.', static::elementType()::lowerDisplayName()));
            }
            $value = sprintf('{%s:%s@%s:url}',
                static::elementType()::refHandle(),
                $value->id,
                $value->siteId,
            );
        }
        if (is_numeric($value)) {
            $value = sprintf('{%s:%s@%s:url}',
                static::elementType()::refHandle(),
                $value,
                Sites::getCurrentSite()->id,
            );
        }

        return parent::normalizeValue($value);
    }

    /**
     * Returns an element query that will fetch the element the field is supposed to link to.
     *
     * @since 5.6.0
     */
    public function elementQuery(?string $value): ?ElementQueryInterface
    {
        $reference = static::parseReference($value);

        if (! $reference) {
            return null;
        }

        return static::referencedElementsQuery([$reference['id']], $reference['siteId']);
    }

    /**
     * Fetches the elements linked by the given values with one query per site, so later element() calls are cached.
     *
     * @param  list<string>  $values
     */
    public static function preloadElements(array $values): void
    {
        $idsBySite = [];
        foreach (array_unique($values) as $value) {
            $reference = static::parseReference($value);

            if ($reference && self::fetchedElement($value) === null) {
                $idsBySite[$reference['siteId'] ?? 0][$value] = $reference['id'];
            }
        }

        foreach ($idsBySite as $siteId => $ids) {
            $elements = collect(static::referencedElementsQuery(array_values($ids), $siteId ?: null)->all())
                ->keyBy('id');

            foreach ($ids as $value => $id) {
                self::$fetchedElements[static::class][$value] = $elements->get($id) ?? false;
            }
        }
    }

    /**
     * @return array{id: int, siteId: int|null}|null
     */
    protected static function parseReference(?string $value): ?array
    {
        if (
            ! $value ||
            ! preg_match(sprintf('/^\{%s:(\d+)(?:@(\d+))?:url\}$/', static::elementType()::refHandle()), $value, $match)
        ) {
            return null;
        }

        return [
            'id' => (int) $match[1],
            'siteId' => isset($match[2]) ? (int) $match[2] : null,
        ];
    }

    /**
     * Returns the eager-loading maps for the elements linked by the given values, with one map per site.
     *
     * @param  array<int, string>  $valuesBySourceId  Link values, indexed by the IDs of the elements that link with them
     * @return list<EagerLoadingMap>
     */
    public static function eagerLoadingMaps(array $valuesBySourceId): array
    {
        $mapsBySite = [];
        foreach ($valuesBySourceId as $sourceId => $value) {
            $reference = static::parseReference($value);

            if ($reference) {
                $mapsBySite[$reference['siteId'] ?? 0][] = ['source' => $sourceId, 'target' => $reference['id']];
            }
        }

        $maps = [];
        foreach ($mapsBySite as $siteId => $map) {
            $maps[] = [
                'elementType' => static::elementType(),
                'map' => $map,
                'criteria' => static::referencedElementsCriteria($siteId ?: null),
            ];
        }

        return $maps;
    }

    /**
     * @param  list<int>  $ids
     */
    protected static function referencedElementsQuery(array $ids, ?int $siteId): ElementQueryInterface
    {
        $query = static::elementType()::find()->id($ids);
        Typecast::configure($query, static::referencedElementsCriteria($siteId));

        return $query;
    }

    /**
     * Returns the criteria for fetching linked elements, which ignore their status and include drafts and revisions.
     *
     * @return array<string, mixed>
     */
    protected static function referencedElementsCriteria(?int $siteId): array
    {
        $criteria = [
            'status' => null,
            'drafts' => null,
            'revisions' => null,
        ];

        if ($siteId) {
            return [...$criteria, 'siteId' => $siteId];
        }

        return [
            ...$criteria,
            'site' => '*',
            'unique' => true,
            'preferSites' => [Sites::getCurrentSite()->id],
        ];
    }

    /**
     * Returns an Element that the field is supposed to link to.
     *
     * @throws SiteNotFoundException
     */
    public function element(?string $value): ?ElementInterface
    {
        $element = self::fetchedElement($value ?? '');

        if ($element !== null) {
            // Include it in any active caches, as fetching it would have
            $dependencyCollector = app(CacheDependencyCollector::class);
            if ($element) {
                $dependencyCollector->addElement($element);
            } elseif ($dependencyCollector->isCollecting() && ($query = $this->elementQuery($value)) instanceof ElementQuery) {
                $dependencyCollector->addTags($query->getCacheTags());
            }

            return $element ?: null;
        }

        $query = $this->elementQuery($value);

        if (! $query) {
            return null;
        }

        $element = $query->one();
        self::$fetchedElements[static::class][$value] = $element ?? false;

        return $element;
    }
}
