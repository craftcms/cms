<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Condition\Conditions as ConditionsService;
use CraftCms\Cms\Condition\Contracts\ConditionComponentInterface;
use CraftCms\Cms\Condition\Contracts\ConditionGroupInterface;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Condition\Enums\GroupOperator;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Cp\Navigation;
use CraftCms\Cms\Database\Expressions\JsonExtract;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Conditions\Contracts\FieldLayoutConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Events\ElementSourceSortOptionsResolving;
use CraftCms\Cms\Element\Events\ElementSourcesResolving;
use CraftCms\Cms\Element\Events\ElementSourceTableAttributesResolving;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\PreviewableFieldInterface;
use CraftCms\Cms\Field\Contracts\SortableFieldInterface;
use CraftCms\Cms\Field\Exceptions\FieldNotFoundException;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Exceptions\SiteNotFoundException;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * @phpstan-type SourceConfig array{sites?: array<array-key, int|string>|false, ...}
 *
 * @since 6.0.0
 */
#[Scoped]
class ElementSources
{
    public const string TYPE_HEADING = 'heading';

    public const string TYPE_NATIVE = 'native';

    public const string TYPE_CUSTOM = 'custom';

    public const string CONTEXT_FIELD = 'field';

    public const string CONTEXT_INDEX = 'index';

    public const string CONTEXT_NAVIGATION = 'navigation';

    public const string CONTEXT_MODAL = 'modal';

    public const string CONTEXT_RESTRICTED_MODAL = 'restricted-modal';

    public const string CONTEXT_SETTINGS = 'settings';

    public const string CONTEXT_EMBEDDED_INDEX = 'embeddedIndex';

    /**
     * @var array<class-string,array<string,SourceConfig[]>>
     *
     * @see defineSources()
     */
    private array $sources = [];

    /**
     * @var array<class-string,array<string,FieldLayout[]>>
     *
     * @see getFieldLayoutsForSource()
     */
    private array $fieldLayouts;

    public function __construct(
        private readonly ProjectConfig $projectConfig,
    ) {}

    /**
     * Filters out any unnecessary headings from a given source list.
     *
     * @param  SourceConfig[]|Collection<int,SourceConfig>  $sources
     * @return Collection<int,SourceConfig>
     */
    public static function filterExtraHeadings(array|Collection $sources): Collection
    {
        return collect($sources)
            ->filter(function (array $source, int $i) use ($sources): bool {
                if ($source['type'] !== self::TYPE_HEADING) {
                    return true;
                }

                if (! isset($sources[$i + 1])) {
                    return false;
                }

                return $sources[$i + 1]['type'] !== self::TYPE_HEADING;
            })
            ->values();
    }

    /**
     * Whether a source is available for the given site.
     *
     * A source with no `sites` key isn't site-specific and is available
     * everywhere; one scoped to an empty set is available nowhere.
     *
     * @param  SourceConfig  $source
     */
    public static function sourceIsAvailableForSite(array $source, int $siteId): bool
    {
        if (! isset($source['sites'])) {
            return true;
        }

        return in_array($siteId, (array) $source['sites']);
    }

    /**
     * Filters a source list down to the sources available for the given site,
     * dropping any heading that ends up standing over nothing.
     *
     * @param  SourceConfig[]|Collection<int,SourceConfig>  $sources
     * @return Collection<int,SourceConfig>
     */
    public static function filterSourcesBySite(array|Collection $sources, int $siteId): Collection
    {
        $filtered = collect($sources)
            ->filter(fn (array $source): bool => (
                $source['type'] === self::TYPE_HEADING ||
                self::sourceIsAvailableForSite($source, $siteId)
            ))
            ->values();

        return self::filterExtraHeadings($filtered);
    }

    /**
     * Creates a custom source's condition for the source's element type.
     *
     * Conditions saved without an element type can have rules that the type doesn't allow, such as Site rules for
     * users. Those are created as saved, so their rules stay editable instead of being dropped.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  array<string, mixed>  $config
     */
    public function createSourceCondition(string $elementType, array $config): ConditionInterface
    {
        $conditions = app(ConditionsService::class);

        try {
            return $conditions->createCondition([...$config, 'elementType' => $elementType]);
        } catch (InvalidArgumentException) {
            return $conditions->createCondition($config);
        }
    }

    /**
     * Returns the element index sources in the custom groupings/order.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @param  string  $context  The context
     * @param  bool  $withDisabled  Whether disabled sources should be included
     * @param  string|null  $page  The page to fetch sources for
     * @param  int|null  $siteId  A site to limit the sources to, or `null` for every source
     * @return Collection<int,SourceConfig>
     */
    public function getSources(
        string $elementType,
        string $context = self::CONTEXT_INDEX,
        bool $withDisabled = false,
        ?string $page = null,
        ?int $siteId = null,
    ): Collection {
        // Source listeners expect the full index metadata and the existing context.
        if ($context === self::CONTEXT_NAVIGATION && (
            ! in_array($elementType, [Entry::class, Asset::class], true) ||
            isset($this->sources[$elementType][self::CONTEXT_INDEX]) ||
            Event::hasListeners(ElementSourcesResolving::class)
        )) {
            $context = self::CONTEXT_INDEX;
        }

        $sources = $this
            ->sources($elementType, $context)
            ->unless(
                $withDisabled,
                fn (Collection $sources) => $sources->reject(fn (array $source): bool => (bool) ($source['disabled'] ?? false))->values(),
            );

        if (
            $page &&
            isset($sources[0]['page']) &&
            // ignore if there's only one page and it has a blank name; otherwise there's no way to fix
            // (https://github.com/craftcms/cms/issues/18321)
            ($sources[0]['page'] !== '' || count($this->getPages($elementType, $context)) !== 1)
        ) {
            $pageNameId = $this->pageNameId($page);
            $sources = $sources->filter(fn (array $source): bool => (
                isset($source['page']) &&
                $this->pageNameId($source['page']) === $pageNameId
            ));
        }

        if ($siteId !== null) {
            return self::filterSourcesBySite($sources->values(), $siteId);
        }

        return $sources->values();
    }

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @return Collection<int,SourceConfig>
     */
    private function sources(string $elementType, string $context): Collection
    {
        $this->sources[$elementType][$context] ??= $this->defineSources($elementType, $context);

        return collect($this->sources[$elementType][$context]);
    }

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @return SourceConfig[]
     */
    private function defineSources(string $elementType, string $context): array
    {
        $nativeSources = $this->nativeSources($elementType, $context);
        $sourceConfigs = $this->sourceConfigs($elementType);

        if (! empty($sourceConfigs)) {
            // Merge native source settings into the configs
            $sources = [];
            $nativeSourceKeys = [];
            $indexedNativeSources = collect($nativeSources)
                ->where('type', self::TYPE_NATIVE)
                ->keyBy('key')
                ->all();

            // Sources that aren't saved yet, such as new sections', go on the
            // first page with an enabled source, which is the first one shown.
            $firstPage = Arr::first(
                $sourceConfigs,
                fn (array $source): bool => $source['type'] !== self::TYPE_HEADING && ! ($source['disabled'] ?? false),
            )['page'] ?? $sourceConfigs[0]['page'] ?? null;

            foreach ($sourceConfigs as $source) {
                if ($source['type'] === self::TYPE_NATIVE) {
                    if (isset($indexedNativeSources[$source['key']])) {
                        $sources[] = $source + $indexedNativeSources[$source['key']];
                        $nativeSourceKeys[$source['key']] = true;
                    }

                    continue;
                }

                if ($source['type'] === self::TYPE_CUSTOM) {
                    if (in_array($context, [self::CONTEXT_INDEX, self::CONTEXT_NAVIGATION], true) && ! $this->showCustomSource($source)) {
                        continue;
                    }

                    $source = $elementType::modifyCustomSource($source);
                }

                if ($source['type'] === self::TYPE_HEADING) {
                    $source['heading'] ??= '';
                }

                $sources[] = $source;
            }

            // Make sure all native sources are accounted for
            $missingSources = array_filter($nativeSources, fn (array $s): bool => (
                $s['type'] === self::TYPE_NATIVE &&
                isset($indexedNativeSources[$s['key']]) &&
                ! isset($nativeSourceKeys[$s['key']])
            ));

            if (! empty($missingSources)) {
                // If there are any headings, add a blank heading
                if (Arr::first($sources, fn (array $source): bool => $source['type'] === self::TYPE_HEADING)) {
                    $sources[] = [
                        'type' => self::TYPE_HEADING,
                        'heading' => '',
                        'page' => $firstPage,
                    ];
                }

                array_push($sources, ...array_map(fn (array $source): array => [
                    ...$source,
                    'page' => $firstPage,
                ], $missingSources));
            }
        } else {
            $sources = $nativeSources;
        }

        // Normalize the site IDs
        foreach ($sources as &$source) {
            if (! isset($source['sites'])) {
                continue;
            }

            $source['sites'] = $this->normalizeSiteIds($source['sites']);
        }

        return $sources;
    }

    /**
     * @param  array<array-key, int|string>|false  $siteIds
     * @return array<array-key, int>
     */
    private function normalizeSiteIds(array|false $siteIds): array
    {
        return collect($siteIds ?: [])
            ->map(function (int|string $siteId) {
                if (! is_string($siteId)) {
                    return $siteId;
                }

                if (! Str::isUuid($siteId)) {
                    return (int) $siteId;
                }

                try {
                    return Sites::getSiteByUid($siteId)->id;
                } catch (SiteNotFoundException) {
                    return null;
                }
            })
            ->filter()
            ->all();
    }

    /**
     * Returns whether the given source exists.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @param  string  $sourceKey  The source key
     * @param  string  $context  The context
     * @param  bool  $withDisabled  Whether disabled sources should be included
     * @param  string|null  $page  The page to fetch sources for
     */
    public function sourceExists(
        string $elementType,
        string $sourceKey,
        string $context = self::CONTEXT_INDEX,
        bool $withDisabled = false,
        ?string $page = null,
    ): bool {
        return $this->getSources($elementType, $context, $withDisabled, $page)->contains(
            fn (array $source): bool => ($source['key'] ?? null) === $sourceKey,
        );
    }

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @return SourceConfig|null
     */
    public function findSource(
        string $elementType,
        string $sourceKey,
        string $context = self::CONTEXT_INDEX,
        bool $withDisabled = false,
        ?string $page = null,
    ): ?array {
        $path = explode('/', $sourceKey);
        $sources = $this->getSources($elementType, $context, $withDisabled, $page)->all();
        $rootSource = null;

        while ($path) {
            $key = array_shift($path);
            $source = null;

            foreach ($sources as $candidate) {
                if (($candidate['key'] ?? null) === $key) {
                    $source = $candidate;
                    break;
                }
            }

            if ($source === null) {
                break;
            }

            if (empty($path)) {
                if ($rootSource !== null) {
                    $source['type'] = $rootSource['type'];
                    $source['keyPath'] = $sourceKey;
                }

                return $source;
            }

            $rootSource ??= $source;

            $sources = $source['nested'] ?? [];
        }

        if (! str_starts_with($sourceKey, 'custom:')) {
            $source = $elementType::findSource($sourceKey, $context);

            if ($source) {
                $source['type'] = self::TYPE_NATIVE;

                return $source;
            }
        }

        return null;
    }

    /**
     * Returns the unique pages found for the given element type’s sources.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @return Collection<int,string>
     */
    public function getPages(string $elementType, string $context = self::CONTEXT_INDEX): Collection
    {
        $pages = [];
        foreach ($this->getSources($elementType, $context) as $source) {
            // divide all sources into pages
            if (isset($source['page'])) {
                $pages[$source['page']][] = $source;
            }
        }

        // Remove pages that only have disabled sources
        $pages = array_filter(
            $pages,
            fn (array $sources) => collect($sources)->contains(fn (array $source): bool => ! ($source['disabled'] ?? false)),
        );

        // Remove pages that only have headings, disabled sources, and sources not available for the user
        $pages = array_filter($pages, fn (array $sources) => collect($sources)->contains(function (array $source): bool {
            if ($source['type'] === self::TYPE_HEADING) {
                return false;
            }

            if ($source['disabled'] ?? false) {
                return false;
            }

            if (! $this->showCustomSource($source)) {
                return false;
            }

            return true;
        }));

        // Numeric page names, such as “2026”, are integer array keys.
        return collect(array_keys($pages))->map(fn (int|string $page): string => (string) $page);
    }

    /**
     * Returns the first page found for the given element type’s sources.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @param  string  $context  The context
     * @param  bool  $withDisabled  Whether disabled sources should be included
     */
    public function getFirstPage(string $elementType, string $context = self::CONTEXT_INDEX, bool $withDisabled = false): ?string
    {
        foreach ($this->getSources($elementType, $context, $withDisabled) as $source) {
            if (isset($source['page'])) {
                return $source['page'];
            }
        }

        return null;
    }

    /**
     * Returns whether the given page exists for an element type.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @param  string  $context  The context
     * @param  bool  $withDisabled  Whether disabled sources should be included
     */
    public function pageExists(string $elementType, string $page, string $context = self::CONTEXT_INDEX, bool $withDisabled = false): bool
    {
        $nameId = $this->pageNameId($page);

        return $this->getSources($elementType, $context, $withDisabled)
            ->contains(fn (array $source): bool => isset($source['page']) && $nameId === $this->pageNameId($source['page']));
    }

    /**
     * Returns a normalized ID for a given page name.
     */
    public function pageNameId(string $page): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}\p{M}]/u', '', $page));
    }

    /**
     * Returns the URL segment for a given page name, as in `content/{slug}`.
     *
     * Pages are looked up by {@see pageNameId()}, so the slug keeps every letter, number and mark of the name, in
     * any script, and has the same ID as the name. Whitespace, dashes and underscores become single dashes, and
     * other characters are dropped.
     */
    public static function pageSlug(string $page): string
    {
        $slug = (string) preg_replace('/[\s_-]+/u', '-', mb_strtolower($page));
        $slug = (string) preg_replace('/[^\p{L}\p{N}\p{M}-]+/u', '', $slug);

        return trim((string) preg_replace('/-+/', '-', $slug), '-');
    }

    /**
     * Returns whether the given custom source should be available for the current user.
     */
    /** @param SourceConfig $source */
    private function showCustomSource(array $source): bool
    {
        if (! isset($source['userGroups'])) {
            // Show for everyone
            return true;
        }

        $user = currentUserElement();

        if (! $user) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ($source['userGroups'] === false) {
            return false;
        }

        return array_any(
            $user->getGroups(),
            fn ($group): bool => in_array($group->uid, $source['userGroups'], true),
        );
    }

    /**
     * Returns whether a source should show a count of its elements in the nav.
     *
     * `defaultBadgeCount` is ignored for the element types the main nav counts,
     * which only check project config before deferring their counts.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  SourceConfig  $source
     */
    public function showsBadgeCount(string $elementType, array $source): bool
    {
        if (! $elementType::sourceSupportsBadgeCount($source)) {
            return false;
        }

        $default = Navigation::countsSources($elementType) ? false : ($source['defaultBadgeCount'] ?? false);

        return (bool) ($source['showBadgeCount'] ?? $default);
    }

    /**
     * Returns whether an admin has turned on a count for any of the given element types’ sources.
     *
     * Reads project config alone, so it's cheap enough to ask on every request.
     *
     * @param  array<class-string<ElementInterface>>  $elementTypes
     */
    public function hasBadgeCountsEnabled(array $elementTypes): bool
    {
        return array_any($elementTypes, function (string $elementType): bool {
            $configs = $this->sourceConfigs($elementType);

            return is_array($configs) && array_any(
                $configs,
                fn (mixed $config): bool => is_array($config) && filter_var($config['showBadgeCount'] ?? false, FILTER_VALIDATE_BOOLEAN),
            );
        });
    }

    /**
     * Saves an element’s source configs.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  SourceConfig[]  $sources
     */
    public function saveSources(string $elementType, array $sources): void
    {
        $errors = [];

        foreach ($sources as $index => $source) {
            if (($source['type'] ?? null) !== self::TYPE_CUSTOM || empty($source['condition'])) {
                continue;
            }

            $condition = $source['condition'] instanceof ConditionInterface
                ? $source['condition']
                : Conditions::createCondition($source['condition']);
            $key = $source['key'] ?? $index;

            foreach (Conditions::validate($condition) as $path => $messages) {
                $errors["sources.$key.condition.$path"] = $messages;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // config cleanup
        $sources = new Collection($sources)
            ->map(fn (array $s): array => array_filter([
                'type' => $s['type'] ?? self::TYPE_NATIVE,
                'key' => $s['key'] ?? null,
                'page' => $s['page'] ?? null,
                'tableAttributes' => $s['tableAttributes'] ?? null,
                'defaultSort' => $s['defaultSort'] ?? null,
                'defaultViewMode' => $s['defaultViewMode'] ?? null,
                ...match ($s['type'] ?? self::TYPE_NATIVE) {
                    self::TYPE_CUSTOM => [
                        // Blank labels post as null; store them as '' as Craft 5 did.
                        'label' => $s['label'] ?? '',
                        'condition' => ($s['condition'] ?? false)
                            ? ($s['condition'] instanceof ConditionInterface ? $s['condition']->getConfig() : $s['condition'])
                            : null,
                        'sites' => $s['sites'] ?? null,
                        'userGroups' => $s['userGroups'] ?? null,
                        'showBadgeCount' => isset($s['showBadgeCount']) ? filter_var($s['showBadgeCount'], FILTER_VALIDATE_BOOLEAN) : null,
                    ],
                    self::TYPE_HEADING => [
                        'heading' => $s['heading'] ?? '',
                    ],
                    default => [
                        'disabled' => $s['disabled'] ?? null,
                        'showBadgeCount' => isset($s['showBadgeCount']) ? filter_var($s['showBadgeCount'], FILTER_VALIDATE_BOOLEAN) : null,
                    ],
                },
            ], fn ($val): bool => $val !== null))
            ->all();

        $path = sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, $elementType);
        $this->projectConfig->set($path, $sources);

        // Resolved sources are memoized per request; drop them so anything read
        // after saving — the URL to land on, say — sees what was just saved.
        unset($this->sources[$elementType]);
    }

    /**
     * Forgets the memoized sources of an element type, along with the native sources they're built from, so sources
     * read later in the request include records saved since, such as a new section.
     *
     * @param  class-string<ElementInterface>  $elementType
     *
     * @internal
     */
    public function forgetSources(string $elementType): void
    {
        $elementType::forgetSources();
        unset($this->sources[$elementType]);
    }

    /**
     * Returns the common table attributes that are available for a given element type, across all its sources.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @return Collection<string,array<string,mixed>>
     */
    public function getAvailableTableAttributes(string $elementType): Collection
    {
        $attributes = $elementType::tableAttributes();

        // Normalize
        foreach ($attributes as $key => $info) {
            if (! is_array($info)) {
                $attributes[$key] = ['label' => $info];
            } elseif (! isset($info['label'])) {
                $attributes[$key]['label'] = '';
            }

            if (isset($attributes[$key]['icon']) && in_array($attributes[$key]['icon'], ['world', 'earth'])) {
                $attributes[$key]['icon'] = Icons::earth();
            }
        }

        return collect($attributes);
    }

    /**
     * Returns the attributes that should be shown for a given element type source.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @param  string  $sourceKey  The element type source key
     * @param  string[]|null  $customAttributes  Custom attributes to show rather than the defaults
     * @param  FieldLayout[]|null  $fieldLayouts  The field layouts that should be factored in
     * @return Collection<int,array{0:mixed,1:array<string,mixed>}>
     */
    public function getTableAttributes(
        string $elementType,
        string $sourceKey,
        ?array $customAttributes = null,
        ?array $fieldLayouts = null,
    ): Collection {
        // If this is a source path, use the first segment
        if (($slash = strpos($sourceKey, '/')) !== false) {
            $sourceKey = substr($sourceKey, 0, $slash);
        }

        $sourceAttributes = match (true) {
            $fieldLayouts !== null => $this->getTableAttributesForFieldLayouts($fieldLayouts),
            $sourceKey === '__IMP__' => $this->getTableAttributesForFieldLayouts($elementType::fieldLayouts(null)),
            default => $this->getSourceTableAttributes($elementType, $sourceKey),
        };

        $availableAttributes = $this->getAvailableTableAttributes($elementType)->merge($sourceAttributes);

        $attributeKeys = $customAttributes
            ?? $this->sourceConfig($elementType, $sourceKey)['tableAttributes']
            ?? $elementType::defaultTableAttributes($sourceKey);

        $attributes = [
            // Start with the element type’s display name
            ['title', ['label' => $elementType::displayName()]],
        ];

        if (is_array($attributeKeys)) {
            // Saved keys can name any instance of a field instance group
            $attributeKeys = array_unique(array_map(
                function (mixed $key) use ($elementType, $sourceKey, &$fieldLayouts): mixed {
                    if (! is_string($key) || ! str_starts_with($key, 'fieldInstance:')) {
                        return $key;
                    }

                    $fieldLayouts ??= $this->fieldLayoutsForSourceKey($elementType, $sourceKey);

                    return $this->resolveFieldInstanceAttribute($elementType, $sourceKey, $key, $fieldLayouts);
                },
                $attributeKeys,
            ), SORT_REGULAR);

            foreach ($attributeKeys as $key) {
                if (isset($availableAttributes[$key])) {
                    $attributes[] = [$key, $availableAttributes[$key]];
                }
            }
        }

        return collect($attributes);
    }

    /**
     * Returns all the field layouts available for the given element source.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @return Collection<int,FieldLayout>
     */
    public function getFieldLayoutsForSource(string $elementType, string $sourceKey): Collection
    {
        if (isset($this->fieldLayouts[$elementType][$sourceKey])) {
            return collect($this->fieldLayouts[$elementType][$sourceKey]);
        }

        if (! str_starts_with($sourceKey, 'custom:')) {
            return collect($this->fieldLayouts[$elementType][$sourceKey] = $elementType::fieldLayouts($sourceKey));
        }

        // Don't bother the element type for custom sources
        $source = $this->sourceConfig($elementType, $sourceKey);

        if (empty($source['condition'])) {
            return Fields::getLayoutsByType($elementType);
        }

        /** @var ElementConditionInterface $condition */
        $condition = Conditions::createCondition($source['condition']);
        $condition->forQuery = true;
        $fieldLayouts = null;

        // Each rule gets its own query, since a query only applies one of its section and entry type params
        foreach ($this->fieldLayoutRules($condition->getConditionRules()) as $rule) {
            $query = $elementType::find();

            try {
                $ruleFieldLayouts = collect($rule->modifyFieldLayoutQuery($query) ? $query->getFieldLayouts() : [])->keyBy('uid');
            } catch (RuntimeException) {
                // The rule is misconfigured
                continue;
            }

            $fieldLayouts = $fieldLayouts?->intersectByKeys($ruleFieldLayouts) ?? $ruleFieldLayouts;
        }

        return collect($this->fieldLayouts[$elementType][$sourceKey] = ($fieldLayouts?->values() ?? collect($elementType::find()->getFieldLayouts()))->all());
    }

    /**
     * Returns the rules in a condition group that limit field layouts and that every matching element must match.
     *
     * Rules in an “or” group with other rules don’t count, since elements can match one of the others instead.
     *
     * @return FieldLayoutConditionRuleInterface[]
     */
    private function fieldLayoutRules(ConditionGroupInterface $group): array
    {
        $rules = $group->getRules();

        if ($group->operator !== GroupOperator::And && count($rules) > 1) {
            return [];
        }

        return collect($rules)
            ->flatMap(fn (ConditionComponentInterface $rule): array => match (true) {
                $rule instanceof ConditionGroupInterface => $this->fieldLayoutRules($rule),
                $rule instanceof FieldLayoutConditionRuleInterface => [$rule],
                default => [],
            })
            ->all();
    }

    /**
     * Returns additional sort options that should be available for a given element source.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @param  string  $sourceKey  The element source key
     * @param  array<int,FieldLayout>|Collection<int,FieldLayout>|null  $fieldLayouts
     * @return Collection<array-key,mixed>
     */
    public function getSourceSortOptions(
        string $elementType,
        string $sourceKey,
        array|Collection|null $fieldLayouts = null,
    ): Collection {
        $fieldLayouts ??= $this->fieldLayoutsForSourceKey($elementType, $sourceKey);

        $sortOptions = $this->getSortOptionsForFieldLayouts($fieldLayouts);

        event($event = new ElementSourceSortOptionsResolving(
            elementType: $elementType,
            source: $sourceKey,
            sortOptions: $sortOptions,
        ));

        $sortOptions = $event->sortOptions;

        // Combine duplicate attributes. If any attributes map to multiple sort
        // options and each option's orderBy value is a column name or an SQL
        // expression, combine them with a Coalesce expression.
        return $sortOptions
            ->groupBy('attribute')
            ->map($this->combineSortOptionGroup(...));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $group
     * @return array<string, mixed>
     */
    private function combineSortOptionGroup(Collection $group): array
    {
        $orderBys = $group->pluck('orderBy');
        $option = $group->firstOrFail();

        if ($orderBys->count() === 1 || $orderBys->contains(fn ($orderBy): bool => ! is_string($orderBy) && ! $orderBy instanceof Expression)) {
            return $option;
        }

        return array_merge($option, [
            'orderBy' => new Coalesce($orderBys->all()),
        ]);
    }

    /**
     * Returns additional sort options that should be available for an element index source that includes the given
     * field layouts.
     *
     * @param  FieldLayout[]|Collection<int,FieldLayout>  $fieldLayouts
     * @return Collection<array-key,mixed>
     */
    public function getSortOptionsForFieldLayouts(array|Collection $fieldLayouts): Collection
    {
        $sortOptions = [];
        $fieldInstanceUids = $this->fieldInstanceUids($fieldLayouts);

        foreach ($fieldLayouts as $fieldLayout) {
            foreach ($fieldLayout->getCustomFieldElements() as $layoutElement) {
                $field = $layoutElement->getField();

                if (! $field instanceof SortableFieldInterface) {
                    continue;
                }

                $sortOption = $field->getSortOption();
                if (($sortOption['attribute'] ?? null) === "fieldInstance:$layoutElement->uid") {
                    // Match the shared table attribute, so getSourceSortOptions() combines every layout's value
                    $sortOption['attribute'] = 'fieldInstance:'.$fieldInstanceUids[$layoutElement->uid];
                }
                $sortOption['attribute'] ??= $sortOption['orderBy'];
                $sortOption['defaultDir'] ??= 'asc';
                $sortOptions[] = $sortOption;
            }

            foreach ($fieldLayout->getGeneratedFields() as $field) {
                if (($field['name'] ?? '') === '') {
                    continue;
                }

                $sortOptions[] = [
                    'label' => t($field['name'], category: 'site'),
                    'attribute' => "generatedField:{$field['uid']}",
                    'orderBy' => new JsonExtract('elements_sites.content', [$field['uid']]),
                    'defaultDir' => 'asc',
                ];
            }
        }

        return collect($sortOptions);
    }

    /**
     * Returns any table attributes that should be available for a given source, in addition to the [[getAvailableTableAttributes()|common attributes]].
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @param  string  $sourceKey  The element source key
     * @return Collection<array-key,array<string,mixed>>
     */
    public function getSourceTableAttributes(string $elementType, string $sourceKey): Collection
    {
        if ($sourceKey === '__IMP__') {
            return collect();
        }

        $fieldLayouts = $this->getFieldLayoutsForSource($elementType, $sourceKey);
        $attributes = $this->getTableAttributesForFieldLayouts($fieldLayouts);

        event($event = new ElementSourceTableAttributesResolving(
            elementType: $elementType,
            source: $sourceKey,
            attributes: $attributes,
        ));

        return $event->attributes;
    }

    /**
     * Returns any table attributes that should be available for an element index source that includes the given
     * field layouts.
     *
     * @param  FieldLayout[]|Collection<int,FieldLayout>  $fieldLayouts
     * @return Collection<string,array<string,mixed>>
     */
    public function getTableAttributesForFieldLayouts(array|Collection $fieldLayouts): Collection
    {
        $user = currentUserElement();

        $attributes = [];
        /** @var CustomField[][] $groupedFieldElements */
        $groupedFieldElements = [];
        /** @var CustomField[] $groupedContentBlocks */
        $groupedContentBlocks = [];
        $fieldInstanceUids = $this->fieldInstanceUids($fieldLayouts);

        foreach ($fieldLayouts as $fieldLayout) {
            foreach ($fieldLayout->getTabs() as $tab) {
                // Factor in the user condition for non-admins
                if ($user && ! $user->isAdmin() && ! ($tab->getUserCondition()?->matchElement($user) ?? true)) {
                    continue;
                }

                foreach ($tab->getElements() as $layoutElement) {
                    if (! $layoutElement instanceof CustomField) {
                        continue;
                    }

                    try {
                        $field = $layoutElement->getField();
                    } catch (FieldNotFoundException) {
                        continue;
                    }

                    if (! $user || $user->isAdmin() || ($layoutElement->getUserCondition()?->matchElement($user) ?? true)) {
                        if ($field instanceof ContentBlock) {
                            // Combine it with any other instances of the same Content Block field
                            // (from other layouts) that share the same handle, so its nested fields
                            // are only listed once
                            $key = $field->uid.' - '.($layoutElement->handle ?? $field->handle);
                            $groupedContentBlocks[$key] ??= $layoutElement;
                        } elseif ($field instanceof PreviewableFieldInterface) {
                            if ($layoutElement->handle === null) {
                                // The handle wasn't overridden, so combine it with any other instances (from other layouts)
                                // where the handle also wasn't overridden
                                $groupedFieldElements[$field->id][] = $layoutElement;
                            } else {
                                // The handle was overridden, so it shares a table attribute with any instances
                                // (from other layouts) with the same field, label, and handle
                                $attributes['fieldInstance:'.$fieldInstanceUids[$layoutElement->uid]] ??= [
                                    'label' => t($layoutElement->label(), category: 'site'),
                                    'align' => $field instanceof Field ? $field->tableAttributeAlignment() : 'start',
                                ];
                            }
                        }
                    }
                }
            }

            foreach ($fieldLayout->getGeneratedFields() as $field) {
                if (($field['name'] ?? '') !== '') {
                    $attributes["generatedField:{$field['uid']}"] = [
                        'label' => t($field['name'], category: 'site'),
                    ];
                }
            }
        }

        foreach ($groupedContentBlocks as $layoutElement) {
            /** @var ContentBlock $field */
            $field = $layoutElement->getField();
            foreach ($this->getTableAttributesForFieldLayouts([$field->getFieldLayout()]) as $key => $attribute) {
                $attributes["contentBlock:$layoutElement->uid.$key"] = $attribute;
            }
        }

        foreach ($groupedFieldElements as $fieldElements) {
            $field = $fieldElements[0]->getField();
            $labels = array_unique(array_map(fn (CustomField $layoutElement): CustomField|string|null => $layoutElement->label(), $fieldElements));
            $attributes["field:$field->uid"] = [
                // The field's own name, as the layout's copy carries its layout's label (or `__blank__`)
                'label' => count($labels) === 1 ? $labels[0] : t(Fields::getFieldById($field->id)->name ?? $field->name, category: 'site'),
                'align' => $field instanceof Field ? $field->tableAttributeAlignment() : 'start',
            ];
        }

        return collect($attributes);
    }

    /**
     * Returns the key that groups a custom field instance with an overridden handle with the instances in other field
     * layouts that have the same field, label, and handle. Each group shares one `fieldInstance:` table attribute and
     * sort option.
     *
     * Returns `null` for instances that keep the field’s own handle.
     *
     * @since 6.0.0
     */
    public function fieldInstanceGroupKey(CustomField $layoutElement): ?string
    {
        if ($layoutElement->handle === null) {
            return null;
        }

        $field = $layoutElement->getField();

        // The untranslated label, so the groups don’t depend on the viewer’s language. The layout’s copy of the field
        // carries the label override, so only a blank override needs the field’s own name.
        $label = in_array($layoutElement->label, ['', '__blank__'], true)
            ? (Fields::getFieldByUid($field->uid)->name ?? $field->name)
            : $field->name;

        return "$field->uid - $label - $layoutElement->handle";
    }

    /**
     * Resolves a `fieldInstance:` table attribute or sort option key to the key its group uses for a source, so keys
     * saved before the instances were grouped, or chosen from another list of the source’s field layouts, still work.
     *
     * Other attributes are returned unchanged.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  FieldLayout[]|Collection<int,FieldLayout>|null  $fieldLayouts  The source’s field layouts, if not its own
     *
     * @since 6.0.0
     */
    public function resolveFieldInstanceAttribute(
        string $elementType,
        string $sourceKey,
        string $attribute,
        array|Collection|null $fieldLayouts = null,
    ): string {
        if (! str_starts_with($attribute, 'fieldInstance:')) {
            return $attribute;
        }

        $fieldLayouts ??= $this->fieldLayoutsForSourceKey($elementType, $sourceKey);
        $uid = substr($attribute, strlen('fieldInstance:'));

        // The instance can be in a layout the source doesn’t list, such as one a saved key came from
        $layoutElement = collect($fieldLayouts)
            ->concat(Fields::getLayoutsByType($elementType))
            ->flatMap(fn (FieldLayout $fieldLayout): array => $fieldLayout->getCustomFieldElements())
            ->first(fn (CustomField $layoutElement): bool => $layoutElement->uid === $uid);

        if ($layoutElement === null) {
            return $attribute;
        }

        $groupKey = $this->fieldInstanceGroupKey($layoutElement);

        foreach ($fieldLayouts as $fieldLayout) {
            foreach ($fieldLayout->getCustomFieldElements() as $sourceLayoutElement) {
                if ($this->fieldInstanceGroupKey($sourceLayoutElement) === $groupKey) {
                    return "fieldInstance:$sourceLayoutElement->uid";
                }
            }
        }

        return $attribute;
    }

    /**
     * Maps each custom field instance with an overridden handle to the UID of the first instance in its group, across
     * the given field layouts.
     *
     * Every instance counts, regardless of user conditions, so the table attribute and sort option keys don’t
     * depend on who’s viewing the index.
     *
     * @param  FieldLayout[]|Collection<int,FieldLayout>  $fieldLayouts
     * @return array<string,string>
     *
     * @see fieldInstanceGroupKey()
     */
    private function fieldInstanceUids(array|Collection $fieldLayouts): array
    {
        $uids = [];
        $firstUids = [];

        foreach ($fieldLayouts as $fieldLayout) {
            foreach ($fieldLayout->getCustomFieldElements() as $layoutElement) {
                $key = $this->fieldInstanceGroupKey($layoutElement);

                if ($key !== null) {
                    $uids[$layoutElement->uid] = $firstUids[$key] ??= $layoutElement->uid;
                }
            }
        }

        return $uids;
    }

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @return FieldLayout[]|Collection<int,FieldLayout>
     */
    private function fieldLayoutsForSourceKey(string $elementType, string $sourceKey): array|Collection
    {
        return $sourceKey === '__IMP__'
            ? $elementType::fieldLayouts(null)
            : $this->getFieldLayoutsForSource($elementType, $sourceKey);
    }

    /**
     * Returns the native sources for a given element type and context, normalized with `type` keys.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @return SourceConfig[]
     */
    private function nativeSources(string $elementType, string $context): array
    {
        $sources = $elementType::sources($context);
        $normalized = [];

        foreach ($sources as $source) {
            if (! isset($source['type'])) {
                if (array_key_exists('heading', $source)) {
                    $source['type'] = self::TYPE_HEADING;
                } elseif (isset($source['key'])) {
                    $source['type'] = self::TYPE_NATIVE;
                } else {
                    continue;
                }
            }

            $this->normalizeNativeSource($source);
            $normalized[] = $source;
        }

        return $normalized;
    }

    /** @param SourceConfig $source */
    private function normalizeNativeSource(array &$source): void
    {
        if (isset($source['defaultFilter']) && $source['defaultFilter'] instanceof ConditionInterface) {
            $source['defaultFilter'] = $source['defaultFilter']->getConfig();
        }

        if (isset($source['nested'])) {
            foreach ($source['nested'] as &$nested) {
                $this->normalizeNativeSource($nested);
            }
        }
    }

    /**
     * Returns the source configs for a given element type.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type class
     * @return SourceConfig[]|null
     */
    private function sourceConfigs(string $elementType): ?array
    {
        return $this->projectConfig->get(ProjectConfig::PATH_ELEMENT_SOURCES.".$elementType");
    }

    /**
     * Returns the source config for a given native source key.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @return SourceConfig|null
     */
    private function sourceConfig(string $elementType, string $sourceKey): ?array
    {
        $sourceConfigs = $this->sourceConfigs($elementType);
        if (empty($sourceConfigs)) {
            return null;
        }

        return Arr::first(
            $sourceConfigs,
            fn ($s): bool => $s['type'] !== self::TYPE_HEADING && $s['key'] === $sourceKey,
        );
    }

    /**
     * Returns the page settings for a given element type.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @return array<string,mixed>
     */
    public function getPageSettings(string $elementType): array
    {
        return $this->projectConfig->get(
            sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCE_PAGES, $elementType),
        ) ?? [];
    }

    /**
     * Saves the page settings for a given element type.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  array<string,mixed>  $pageSettings
     */
    public function savePageSettings(string $elementType, array $pageSettings): void
    {
        $path = sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCE_PAGES, $elementType);
        $this->projectConfig->set($path, $pageSettings);
    }
}
