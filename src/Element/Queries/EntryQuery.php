<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\Concerns\Entry\QueriesAuthors;
use CraftCms\Cms\Element\Queries\Concerns\Entry\QueriesEntryDates;
use CraftCms\Cms\Element\Queries\Concerns\Entry\QueriesEntryTypes;
use CraftCms\Cms\Element\Queries\Concerns\Entry\QueriesRef;
use CraftCms\Cms\Element\Queries\Concerns\Entry\QueriesSections;
use CraftCms\Cms\Element\Queries\Concerns\QueriesNestedElements;
use CraftCms\Cms\Element\Queries\Contracts\NestedElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Override;

use function CraftCms\Cms\currentUser;

/**
 * @template T of Entry
 *
 * @extends ElementQuery<T>
 *
 * @implements NestedElementQueryInterface<T>
 *
 * @since 6.0.0
 */
class EntryQuery extends ElementQuery implements NestedElementQueryInterface
{
    use QueriesAuthors;
    use QueriesEntryDates;
    use QueriesEntryTypes;
    use QueriesNestedElements {
        cacheTags as nestedTraitCacheTags;
        fieldLayouts as nestedTraitFieldLayouts;
    }
    use QueriesRef;
    use QueriesSections;

    #[Override]
    public bool $withStructure {
        get {
            if (! isset($this->withStructure)) {
                $this->withStructure = true;
            }

            return $this->withStructure;
        }
    }

    #[Override]
    protected string $table = Table::ENTRIES;

    /** @var array<string, int> */
    #[Override]
    protected array $defaultOrderBy = [
        'entries.postDate' => SORT_DESC,
        'entries.id' => SORT_DESC,
    ];

    public static function getFieldIdColumn(): string
    {
        return 'entries.fieldId';
    }

    public static function getPrimaryOwnerIdColumn(): string
    {
        return 'entries.primaryOwnerId';
    }

    public static function mustHaveField(): bool
    {
        return false;
    }

    public static function mustHaveOwner(): bool
    {
        return false;
    }

    /**
     * @var bool|null Whether to only return entries that the user has permission to view.
     *
     * @used-by editable()
     */
    public ?bool $editable = null;

    /**
     * @var bool|null Whether to only return entries that the user has permission to save.
     *
     * @used-by savable()
     */
    public ?bool $savable = null;

    /**
     * The “now” the status conditions compare dates to, set the first time they’re applied. Copies of the query, such
     * as the ones made to look up when statuses change, keep it so they compare to the same time.
     */
    private ?DateTimeInterface $statusTime = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        // Default status
        $config['status'] ??= [
            Entry::STATUS_LIVE,
        ];

        parent::__construct(Entry::class, $config);

        $this->query->addSelect([
            'entries.sectionId as sectionId',
            'entries.fieldId as fieldId',
            'entries.primaryOwnerId as primaryOwnerId',
            'entries.typeId as typeId',
            'entries.postDate as postDate',
            'entries.expiryDate as expiryDate',
        ]);

        if (Cms::config()->staticStatuses) {
            $this->query->addSelect(['entries.status as status']);
        }

        $this->beforeQuery(static function (self $query) {
            static::applyEditable($query, $query->editable, $query);
            static::applySavable($query, $query->savable, $query);
        });
    }

    /**
     * Section entries need a section with URLs and a template or route in the site. Nested entries need a Matrix field
     * with a URI format and a template or route in the site, and no derived, draft, revision or trashed element
     * anywhere in their owner chain, including themselves.
     *
     * In headless mode Craft renders no templates; the front end serves the URLs, so a section with URLs, or a Matrix
     * field with a URI format, is enough.
     */
    #[Override]
    protected function routableCondition(Site $site): Closure
    {
        $headless = Cms::config()->headlessMode;

        $sectionIds = Sections::getAllSections()
            ->filter(function (Section $section) use ($site, $headless) {
                $settings = $section->getSiteSettings()[$site->id] ?? null;

                return $settings?->hasUrls && ($headless || ($settings->template ?? '') !== '' || $settings->route);
            })
            ->map(fn (Section $section) => $section->id)
            ->values()
            ->all();

        $fieldIds = Fields::getFieldsByType(Matrix::class, false)
            ->filter(function (Matrix $field) use ($site, $headless) {
                $settings = $field->siteSettingsForSite($site->uid);

                return ($settings->uriFormat ?? '') !== '' && ($headless || ($settings->template ?? '') !== '' || $settings->route);
            })
            ->map(fn (Matrix $field) => $field->id)
            ->values()
            ->all();

        // Section entries have no fieldId and nested entries no sectionId; guard both so neither side is NULL.
        return fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->whereNotNull('entries.sectionId')
                ->whereIn('entries.sectionId', $sectionIds))
            ->orWhere(fn (Builder $query) => $query
                ->whereNotNull('entries.fieldId')
                ->whereIn('entries.fieldId', $fieldIds)
                ->whereNull('elements.canonicalId')
                ->whereRaw(self::ownersAreLiveSql($query)));
    }

    /**
     * Returns SQL that checks that none of a nested entry’s primary owners, up to the root, is derived
     * (`canonicalId` set), a draft, a revision or trashed. Owners can be entries, content blocks or addresses, which
     * each keep their own `primaryOwnerId`. The caller checks the entry itself.
     *
     * The CTE walks down from those owners once and collects every element nested under them, instead of walking up
     * from each row, and it doesn’t refer to the outer query, which MariaDB doesn’t allow inside a recursive CTE.
     * It doesn’t start at revisions. Craft copies a revision’s nested entries as revisions, which `routable()` already
     * leaves out, and starting there would collect every nested copy in every revision.
     * `UNION` (not `UNION ALL`) stops the walk if the chain ever loops. `SELECT DISTINCT` lowers Postgres’s row
     * estimate for the CTE so it hashes the set instead of scanning it for every row. The set never holds NULL, so
     * the condition is never NULL either.
     */
    private static function ownersAreLiveSql(Builder $query): string
    {
        $grammar = $query->getGrammar();
        $entriesTable = $grammar->wrapTable(Table::ENTRIES);
        $contentBlocksTable = $grammar->wrapTable(Table::CONTENTBLOCKS);
        $addressesTable = $grammar->wrapTable(Table::ADDRESSES);
        $elementsTable = $grammar->wrapTable(Table::ELEMENTS);
        $outerEntryId = $grammar->wrap('entries.id');
        $chain = $grammar->wrap('routable_owner_chain');
        $id = $grammar->wrap('id');
        $primaryOwnerId = $grammar->wrap('primaryOwnerId');
        $canonicalId = $grammar->wrap('canonicalId');
        $draftId = $grammar->wrap('draftId');
        $revisionId = $grammar->wrap('revisionId');
        $dateDeleted = $grammar->wrap('dateDeleted');

        $owned = "SELECT $id, $primaryOwnerId FROM $entriesTable WHERE $primaryOwnerId IS NOT NULL"
            ." UNION ALL SELECT $id, $primaryOwnerId FROM $contentBlocksTable WHERE $primaryOwnerId IS NOT NULL"
            ." UNION ALL SELECT $id, $primaryOwnerId FROM $addressesTable WHERE $primaryOwnerId IS NOT NULL";

        return <<<SQL
            $outerEntryId NOT IN (
                WITH RECURSIVE $chain ($id) AS (
                    SELECT x.$id FROM ($owned) x
                    INNER JOIN $elementsTable o ON o.$id = x.$primaryOwnerId
                    WHERE o.$revisionId IS NULL AND (o.$canonicalId IS NOT NULL OR o.$draftId IS NOT NULL OR o.$dateDeleted IS NOT NULL)
                    UNION
                    SELECT x.$id FROM ($owned) x
                    INNER JOIN $chain c ON x.$primaryOwnerId = c.$id
                )
                SELECT DISTINCT $id FROM $chain
            )
            SQL;
    }

    #[Override]
    protected function statusCondition(string $status): Closure
    {
        if (
            Cms::config()->staticStatuses &&
            in_array($status, [Entry::STATUS_LIVE, Entry::STATUS_PENDING, Entry::STATUS_EXPIRED])
        ) {
            return fn (Builder $query) => $query
                ->whereBool('elements.enabled', true)
                ->whereBool('elements_sites.enabled', true)
                ->where('entries.status', $status);
        }

        // Always consider “now” to be the current time @ 59 seconds into the minute.
        // This makes entry queries more cacheable, since they only change once every minute (https://github.com/craftcms/cms/issues/5389),
        // while not excluding any entries that may have just been published in the past minute (https://github.com/craftcms/cms/issues/7853).
        $currentTime = $this->statusTime ??= now()->endOfMinute()->toImmutable();

        return match ($status) {
            Entry::STATUS_LIVE => fn (Builder $query) => $query
                ->whereBool('elements.enabled', true)
                ->whereBool('elements_sites.enabled', true)
                ->where('entries.postDate', '<=', $currentTime)
                ->where(function (Builder $query) use ($currentTime) {
                    $query->whereNull('entries.expiryDate')
                        ->orWhere('entries.expiryDate', '>', $currentTime);
                }),
            Entry::STATUS_PENDING => fn (Builder $query) => $query
                ->whereBool('elements.enabled', true)
                ->whereBool('elements_sites.enabled', true)
                ->where('entries.postDate', '>', $currentTime),
            Entry::STATUS_EXPIRED => fn (Builder $query) => $query
                ->whereBool('elements.enabled', true)
                ->whereBool('elements_sites.enabled', true)
                ->whereNotNull('entries.expiryDate')
                ->where('entries.expiryDate', '<=', $currentTime),
            default => parent::statusCondition($status),
        };
    }

    /**
     * Sets the [[$editable]] property.
     *
     * @param  bool|null  $value  The property value (defaults to true)
     *
     * @uses $editable
     */
    /** @phpstan-return static */
    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Whether to only return {elements} that the user has permission to edit.')]
    public function editable(?bool $value = true): self
    {
        $this->editable = $value;

        return $this;
    }

    /**
     * Sets the [[$savable]] property.
     *
     * @param  bool|null  $value  The property value (defaults to true)
     * @return self self reference
     *
     * @uses $savable
     */
    /** @phpstan-return static */
    public function savable(?bool $value = true): self
    {
        $this->savable = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the entries’ statuses.
     *
     * Possible values include:
     *
     * | Value | Fetches entries…
     * | - | -
     * | `'live'` _(default)_ | that are live.
     * | `'pending'` | that are pending (enabled with a Post Date in the future).
     * | `'expired'` | that are expired (enabled with an Expiry Date in the past).
     * | `'disabled'` | that are disabled.
     * | `['live', 'pending']` | that are live or pending.
     * | `['not', 'live', 'pending']` | that are not live or pending.
     *
     * ---
     *
     * ```twig
     * {# Fetch disabled entries #}
     * {% set {elements-var} = {twig-method}
     *   .status('disabled')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch disabled entries
     * ${elements-var} = {element-class}::find()
     *     ->status('disabled')
     *     ->all();
     * ```
     */
    #[Override]
    public function status(array|string|null $value): static
    {
        /** @var static */
        return parent::status($value);
    }

    /** @param EntryQuery<Entry> $entryQuery */
    public static function applyEditable(BuilderContract $query, ?bool $value, EntryQuery $entryQuery): void
    {
        self::applyAuthParam($query, $value, $entryQuery, 'viewEntries', 'viewPeerEntries', 'viewPeerEntryDrafts');
    }

    /** @param EntryQuery<Entry> $entryQuery */
    public static function applySavable(BuilderContract $query, ?bool $value, EntryQuery $entryQuery): void
    {
        self::applyAuthParam($query, $value, $entryQuery, 'saveEntries', 'savePeerEntries', 'savePeerEntryDrafts');
    }

    /**
     * @param  self<T>  $query
     * @param  EntryQuery<Entry>  $entryQuery
     */
    private static function applyAuthParam(
        BuilderContract $query,
        ?bool $value,
        EntryQuery $entryQuery,
        string $permissionPrefix,
        string $peerPermissionPrefix,
        string $peerDraftPermissionPrefix,
    ): void {
        if ($value === null) {
            return;
        }

        $user = currentUser();

        if (! $user) {
            $query->whereRaw('0 = 1');

            return;
        }

        $sections = Sections::getAllSections();

        if ($sections->isEmpty()) {
            return;
        }

        $outerQuery = $query;

        $query->where(function (Builder $query) use ($outerQuery, $value, $entryQuery, $peerDraftPermissionPrefix, $peerPermissionPrefix, $permissionPrefix, $user, $sections) {
            $partialAccessSections = [];
            $fullyAuthorizedSectionIds = [];

            foreach ($sections as $section) {
                if (! $user->can("$permissionPrefix:$section->uid")) {
                    continue;
                }

                $excludePeerEntries = $section->type !== SectionType::Single && ! $user->can("$peerPermissionPrefix:$section->uid");
                $excludePeerDrafts = $entryQuery->drafts !== false && ! $user->can("$peerDraftPermissionPrefix:$section->uid");

                if ($excludePeerEntries || $excludePeerDrafts) {
                    $partialAccessSections[] = $section->id;

                    $userId = $user->getCraftUserId();

                    $query->orWhere(function (Builder $query) use ($excludePeerDrafts, $userId, $excludePeerEntries, $section) {
                        $query->where('entries.sectionId', $section->id);

                        if ($excludePeerEntries) {
                            $query->whereExists(
                                DB::table(Table::ENTRIES_AUTHORS, 'entries_authors')
                                    ->whereColumn('entries_authors.entryId', 'entries.id')
                                    ->where('entries_authors.authorId', $userId)
                            );
                        }

                        if ($excludePeerDrafts) {
                            $query->where(function (Builder $query) use ($userId) {
                                $query->whereNull('elements.draftId')
                                    ->orWhere('drafts.creatorId', $userId);
                            });
                        }
                    });
                } else {
                    $fullyAuthorizedSectionIds[] = $section->id;
                }
            }

            if (! empty($fullyAuthorizedSectionIds)) {
                if (count($fullyAuthorizedSectionIds) === count($sections)) {
                    // They have access to everything
                    if (! $value) {
                        $outerQuery->whereRaw('0 = 1');

                        return;
                    }

                    return;
                }

                $query->orWhereIn('entries.sectionId', $fullyAuthorizedSectionIds);
            }

            // They don't have access to anything
            if (empty($partialAccessSections) && empty($fullyAuthorizedSectionIds) && $value) {
                $outerQuery->whereRaw('0 = 1');

                return;
            }
        }, boolean: $value ? 'and' : 'and not');
    }

    /**
     * Returns when the next entry this query could match changes status in a way that changes the result: a pending
     * entry going live, when the query matches live or pending entries but not both, or a live or pending entry
     * expiring, when it matches live or expired entries but not both.
     */
    #[Override]
    protected function nextStatusChangeDate(): ?DateTimeInterface
    {
        if (Cms::config()->staticStatuses || $this->archived || ! $this->status) {
            return null;
        }

        // The glue is ignored: negating the statuses flips both sides of each comparison below
        $statuses = array_map(strtolower(...), self::parseStatusParam($this->status)['statuses']);
        $matches = fn (string $status) => in_array($status, $statuses, true) || in_array(Entry::STATUS_ENABLED, $statuses, true);

        // Compare to the “now” the status conditions used, so an entry going live as the minute changes isn’t missed
        $after = $this->statusTime ?? now()->endOfMinute();

        $dates = array_filter([
            $matches(Entry::STATUS_LIVE) !== $matches(Entry::STATUS_PENDING)
                ? $this->nextColumnDate([Entry::STATUS_PENDING], 'entries.postDate', $after)
                : null,
            // Pending entries can expire too, once they’ve gone live
            $matches(Entry::STATUS_LIVE) !== $matches(Entry::STATUS_EXPIRED)
                ? $this->nextColumnDate([Entry::STATUS_LIVE, Entry::STATUS_PENDING], 'entries.expiryDate', $after)
                : null,
        ]);

        return $dates ? min($dates) : null;
    }

    #[Override]
    protected function cacheTags(): array
    {
        $tags = [];

        // If the type is set, go with that instead of the section
        if ($this->typeId) {
            foreach (Arr::wrap($this->typeId) as $typeId) {
                $tags[] = "entryType:$typeId";
            }
        } elseif ($this->sectionId) {
            foreach (Arr::wrap($this->sectionId) as $sectionId) {
                $tags[] = "section:$sectionId";
            }
        }

        array_push($tags, ...$this->nestedTraitCacheTags());

        return $tags;
    }

    /** @return Collection<int, FieldLayout> */
    #[Override]
    protected function fieldLayouts(): Collection
    {
        $this->normalizeTypeId($this);
        $this->normalizeSectionId($this);

        $fieldLayouts = [];

        if ($this->typeId) {
            foreach ($this->typeId as $entryTypeId) {
                $entryType = EntryTypes::getEntryTypeById($entryTypeId);
                if ($entryType) {
                    $fieldLayouts[] = $entryType->getFieldLayout();
                }
            }

            return collect($fieldLayouts);
        }

        if ($this->sectionId) {
            foreach ($this->sectionId as $sectionId) {
                if ($section = Sections::getSectionById($sectionId)) {
                    foreach ($section->getEntryTypes() as $entryType) {
                        $fieldLayouts[] = $entryType->getFieldLayout();
                    }
                }
            }

            return collect($fieldLayouts);
        }

        return $this->nestedTraitFieldLayouts();
    }
}
