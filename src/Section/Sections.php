<?php

declare(strict_types=1);

namespace CraftCms\Cms\Section;

use CraftCms\Cms\Activity\OperationTypes\SectionOperation;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Jobs\ApplyNewPropagationMethod;
use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Route\ElementRoute;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\DefaultPlacement;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Events\SectionDeleted;
use CraftCms\Cms\Section\Events\SectionDeleting;
use CraftCms\Cms\Section\Events\SectionDeletionApplying;
use CraftCms\Cms\Section\Events\SectionSaved;
use CraftCms\Cms\Section\Events\SectionSaving;
use CraftCms\Cms\Section\Exceptions\SectionNotFoundException;
use CraftCms\Cms\Section\Models\Section as SectionModel;
use CraftCms\Cms\Section\Models\SectionSiteSettings as SectionSiteSettingsModel;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Events\SiteDeleted;
use CraftCms\Cms\Structure\Data\Structure;
use CraftCms\Cms\Structure\Enums\Mode;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\MemoizableArray;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Update\Updates;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\Workflow\Workflows;
use Exception;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Scoped]
class Sections
{
    /**
     * @var bool Whether entries should be resaved after a section has been updated.
     *
     * ::: tip
     * Entries will be resaved regardless of what this is set to, when a section’s Propagation Method setting changes.
     * :::
     *
     * ::: warning
     * Don’t disable this unless you know what you’re doing, as entries won’t reflect section/entry type changes until
     * they’ve been resaved. (You can resave entries manually by running the `resave:entries` console command.)
     * :::
     */
    public bool $autoResaveEntries = true;

    /**
     * @var MemoizableArray<Section>|null
     *
     * @see _sections()
     */
    private ?MemoizableArray $sections = null;

    /**
     * @var array<int, SectionSiteSettings[]>
     *
     * @see getSectionSiteSettings()
     */
    private array $sectionSiteSettings = [];

    public function __construct(
        private readonly Elements $elements,
        private readonly ElementCaches $elementCaches,
        private readonly ProjectConfig $projectConfig,
        private readonly Workflows $workflows,
    ) {}

    /**
     * Returns all of the section IDs.
     *
     * ---
     *
     * ```php
     * $sectionIds = \CraftCms\Cms\Support\Facades\Sections::getAllSectionIds();
     * ```
     * ```twig
     * {% set sectionIds = Sections.getAllSectionIds() %}
     * ```
     *
     * @return Collection<int, int> All the sections’ IDs.
     */
    public function getAllSectionIds(): Collection
    {
        return $this->getAllSections()->pluck('id');
    }

    /**
     * Returns all of the section IDs that are editable by the current user.
     *
     * ---
     *
     * ```php
     * $sectionIds = \CraftCms\Cms\Support\Facades\Sections::getEditableSectionIds();
     * ```
     * ```twig
     * {% set sectionIds = Sections.getEditableSectionIds() %}
     * ```
     *
     * @return Collection<int, int> All the editable sections’ IDs.
     */
    public function getEditableSectionIds(): Collection
    {
        return $this->getEditableSections()->pluck('id');
    }

    /**
     * Returns a memoizable array of all sections.
     *
     * @return MemoizableArray<Section>
     */
    private function _sections(): MemoizableArray
    {
        if (isset($this->sections)) {
            return $this->sections;
        }

        $results = $this->createSectionQuery()->get();
        $siteSettingsBySection = [];

        if ($results->isNotEmpty() && request()->isCpRequest()) {
            // Eager load the site settings
            $sectionIds = $results->pluck('id')->all();
            $siteSettingsBySection = $this->_createSectionSiteSettingsQuery()
                ->whereIn('sections_sites.sectionId', $sectionIds)
                ->get()
                ->groupBy('sectionId')
                ->map(fn (Collection $collection) => $collection->all())
                ->all();
        }

        /** @var MemoizableArray<Section> $sections */
        $sections = new MemoizableArray(
            elements: $results->all(),
            normalizer: function (object $result) use (&$siteSettingsBySection): Section {
                if (! empty($result->previewTargets) && is_string($result->previewTargets)) {
                    $result->previewTargets = Json::decode($result->previewTargets);
                } else {
                    $result->previewTargets = [];
                }

                $result->type = SectionType::from($result->type);
                $result->propagationMethod = PropagationMethod::from($result->propagationMethod);
                $result->defaultPlacement = DefaultPlacement::from($result->defaultPlacement);

                $section = new Section($result);

                if ($siteSettings = Arr::pull($siteSettingsBySection, $section->id)) {
                    $section->setSiteSettings(
                        array_map(fn ($data): SectionSiteSettings => new SectionSiteSettings($data), $siteSettings),
                    );
                }

                return $section;
            });

        return $this->sections = $sections;
    }

    private function createSectionQuery(): Builder
    {
        $query = DB::table(Table::SECTIONS, 'sections')
            ->select([
                'sections.id',
                'sections.structureId',
                'sections.workflowId',
                'sections.name',
                'sections.handle',
                'sections.type',
                'sections.enableVersioning',
                'sections.maxAuthors',
                'sections.defaultPlacement',
                'sections.propagationMethod',
                'sections.previewTargets',
                'sections.uid',
                'structures.maxLevels',
            ])
            ->leftJoin(Table::STRUCTURES.' as structures', function (JoinClause $join): void {
                $join->whereColumn('structures.id', 'sections.structureId')
                    ->whereNull('structures.dateDeleted');
            })
            ->whereNull('sections.dateDeleted')
            ->orderBy('sections.name');

        if (DB::getReadSchemaBuilder()->hasColumn(Table::SECTIONS, 'minAuthors')) {
            $query->addSelect('sections.minAuthors');
        }

        return $query;
    }

    /**
     * Returns all sections.
     *
     * ---
     *
     * ```php
     * $sections = \CraftCms\Cms\Support\Facades\Sections::getAllSections();
     * ```
     * ```twig
     * {% set sections = Sections.getAllSections() %}
     * ```
     *
     * @return Collection<int, Section> All the sections.
     */
    public function getAllSections(): Collection
    {
        return $this->_sections()->collect();
    }

    /**
     * Returns all editable sections.
     *
     * ---
     *
     * ```php
     * $sections = \CraftCms\Cms\Support\Facades\Sections::getEditableSections();
     * ```
     * ```twig
     * {% set sections = Sections.getEditableSections() %}
     * ```
     *
     * @return Collection<int, Section> All the editable sections.
     */
    public function getEditableSections(): Collection
    {
        if (app()->runningInConsole()) {
            return $this->getAllSections();
        }

        $user = currentUser();

        if (! $user) {
            return collect();
        }

        return $this->getAllSections()->filter(
            fn (Section $section) => $user->can("viewEntries:$section->uid"),
        );
    }

    /**
     * Returns all sections the given user is able to publish.
     *
     * Returned as plain arrays rather than a Collection: array shapes are
     * covariant under static analysis, so branch-narrowed member types stay
     * assignable — Collection's TValue is invariant and rejects them.
     *
     * @throws AuthenticationException
     */
    /** @return Collection<int, Section> */
    public function getPublishableSections(): Collection
    {
        $currentUser = currentUser();

        if (! $currentUser) {
            return Collection::empty();
        }

        if ($this->getEditableSections()->isEmpty()) {
            return Collection::empty();
        }

        return collect($this->getEditableSections())
            ->filter(fn (Section $section): bool => $section->type !== SectionType::Single && $currentUser->can("createEntries:$section->uid"));
    }

    /**
     * @param  array<int, int>  $entryTypeIds
     * @return array<array-key, Section>
     */
    public function getAvailableEntryMoveTargetSections(
        array $entryTypeIds,
        int $siteId,
        string $currentSectionUid,
    ): array {
        $user = currentUser();

        if (! $user) {
            return [];
        }

        return $this->getEditableSections()
            ->filter(fn (Section $section): bool => $this->canUseSectionAsEntryMoveTarget($user, $section, $entryTypeIds, $siteId, $currentSectionUid))
            ->sortBy(fn (Section $section): string => $section->getUiLabel())
            ->all();
    }

    /**
     * Returns all sections of a given type.
     *
     * ---
     *
     * ```php
     * use CraftCms\Cms\Section\Enums\SectionType;
     *
     * $singles = \CraftCms\Cms\Support\Facades\Sections::getSectionsByType(SectionType::Single);
     * ```
     * ```twig
     * {% set singles = Sections.getSectionsByType(enum('CraftCms\\Cms\\Section\\Enums\\SectionType').Single) %}
     * ```
     *
     * @param  SectionType  $type  The section type (`single`, `channel`, or `structure`)
     * @return Collection<int, Section> All the sections of the given type.
     */
    public function getSectionsByType(SectionType $type): Collection
    {
        return $this->_sections()->where('type', $type, true)->collect();
    }

    /**
     * Gets the total number of sections.
     *
     * ---
     *
     * ```php
     * $total = \CraftCms\Cms\Support\Facades\Sections::getTotalSections();
     * ```
     * ```twig
     * {% set total = Sections.getTotalSections() %}
     * ```
     */
    public function getTotalSections(): int
    {
        return $this->getAllSections()->count();
    }

    /**
     * Gets the total number of sections that are editable by the current user.
     *
     * ---
     *
     * ```php
     * $total = \CraftCms\Cms\Support\Facades\Sections::getTotalEditableSections();
     * ```
     * ```twig
     * {% set total = Sections.getTotalEditableSections() %}
     * ```
     */
    public function getTotalEditableSections(): int
    {
        return $this->getEditableSections()->count();
    }

    /**
     * @param  array<int, int>  $entryTypeIds
     */
    private function canUseSectionAsEntryMoveTarget(
        CraftUser $user,
        Section $section,
        array $entryTypeIds,
        int $siteId,
        string $currentSectionUid,
    ): bool {
        if ($section->type === SectionType::Single) {
            return false;
        }

        if (! isset($section->getSiteSettings()[$siteId])) {
            return false;
        }

        if ($section->uid === $currentSectionUid) {
            return false;
        }

        if (! $user->can("saveEntries:$section->uid")) {
            return false;
        }

        $sectionEntryTypeIds = array_map(fn ($entryType) => $entryType->id, $section->getEntryTypes());

        return ! empty($entryTypeIds) && empty(array_diff($entryTypeIds, $sectionEntryTypeIds));
    }

    /**
     * Returns a section by its ID.
     *
     * ---
     *
     * ```php
     * $section = \CraftCms\Cms\Support\Facades\Sections::getSectionById(1);
     * ```
     * ```twig
     * {% set section = Sections.getSectionById(1) %}
     * ```
     */
    public function getSectionById(int $sectionId): ?Section
    {
        return $this->_sections()->firstWhere('id', $sectionId);
    }

    /**
     * Gets a section by its UID.
     *
     * ---
     *
     * ```php
     * $section = \CraftCms\Cms\Support\Facades\Sections::getSectionByUid('b3a9eef3-9444-4995-84e2-6dc6b60aebd2');
     * ```
     * ```twig
     * {% set section = Sections.getSectionByUid('b3a9eef3-9444-4995-84e2-6dc6b60aebd2') %}
     * ```
     */
    public function getSectionByUid(string $uid): ?Section
    {
        return $this->_sections()->firstWhere('uid', $uid, true);
    }

    /**
     * Gets a section by its handle.
     *
     * ---
     *
     * ```php
     * $section = \CraftCms\Cms\Support\Facades\Sections::getSectionByHandle('news');
     * ```
     * ```twig
     * {% set section = Sections.getSectionByHandle('news') %}
     * ```
     */
    public function getSectionByHandle(string $sectionHandle): ?Section
    {
        return $this->_sections()->firstWhere('handle', $sectionHandle, true);
    }

    /**
     * Returns a section’s site-specific settings.
     *
     *
     * @return SectionSiteSettings[] The section’s site-specific settings.
     */
    public function getSectionSiteSettings(int $sectionId): array
    {
        $this->sectionSiteSettings[$sectionId] ??= $this->_createSectionSiteSettingsQuery()
            ->where('sections_sites.sectionId', $sectionId)
            ->get()
            ->mapInto(SectionSiteSettings::class)
            ->all();

        return $this->sectionSiteSettings[$sectionId];
    }

    private function _createSectionSiteSettingsQuery(): Builder
    {
        return DB::table(Table::SECTIONS_SITES, 'sections_sites')
            ->select([
                'sections_sites.id',
                'sections_sites.sectionId',
                'sections_sites.siteId',
                'sections_sites.enabledByDefault',
                'sections_sites.hasUrls',
                'sections_sites.uriFormat',
                'sections_sites.template',
                'sections_sites.route',
            ])
            ->join(Table::SITES.' as sites', function (JoinClause $join): void {
                $join->whereColumn('sections_sites.siteId', 'sites.id')
                    ->whereNull('sites.dateDeleted');
            })
            ->orderBy('sites.sortOrder');
    }

    /**
     * Saves a section.
     *
     * ---
     *
     * ```php
     * use CraftCms\Cms\Section\Data\Section;
     * use CraftCms\Cms\Section\Data\SectionSiteSettings;
     * use CraftCms\Cms\Section\Enums\SectionType;
     * use CraftCms\Cms\Support\Facades\Sections;
     * use CraftCms\Cms\Support\Facades\Sites;
     *
     * $section = new Section(
     *     name: 'News',
     *     handle: 'news',
     *     type: SectionType::Channel,
     *     siteSettings: [
     *         new SectionSiteSettings(
     *             siteId: Sites::getPrimarySite()->id,
     *             enabledByDefault: true,
     *             hasUrls: true,
     *             uriFormat: 'foo/{slug}',
     *             template: 'foo/_entry',
     *         ),
     *     ],
     * );
     *
     * $success = Sections::saveSection($section);
     * ```
     *
     * @param  Section  $section  The section to be saved
     *
     * @throws SectionNotFoundException if $section->id is invalid
     * @throws Throwable if reasons
     */
    public function saveSection(Section $section, bool $runValidation = true): bool
    {
        $isNewSection = ! $section->id;

        event(new SectionSaving($section, $isNewSection));

        if ($runValidation && ! $section->validate()) {
            Log::info('Section not saved due to validation error.', [__METHOD__]);

            return false;
        }

        if ($isNewSection) {
            $section->uid ??= Str::uuid()->toString();
        } elseif (! $section->uid) {
            $section->uid = DB::table(Table::SECTIONS)->uidById($section->id);
        }

        // Main section settings
        if ($section->type === SectionType::Single) {
            $section->propagationMethod = PropagationMethod::All;
        }

        // Assemble the section config
        // -----------------------------------------------------------------

        // Do everything that follows in a transaction so no DB changes will be
        // saved if an exception occurs that ends up preventing the project config
        // changes from getting saved
        DB::beginTransaction();

        try {
            // Save the section config
            // -----------------------------------------------------------------

            $configPath = ProjectConfig::PATH_SECTIONS.'.'.$section->uid;
            $configData = $section->getConfig();
            $this->projectConfig->set($configPath, $configData, "Save section “{$section->handle}”");

            if ($isNewSection) {
                $section->id = DB::table(Table::SECTIONS)->idByUid($section->uid);
            }

            // Special handling for Single sections
            // -----------------------------------------------------------------

            if ($section->type === SectionType::Single) {
                // Ensure single entry
                $this->ensureSingleEntry($section, $configData['siteSettings']);
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return true;
    }

    /**
     * Handle section change
     */
    public function handleChangedSection(ConfigEvent $event): void
    {
        ProjectConfigHelper::ensureAllSitesProcessed();
        ProjectConfigHelper::ensureAllFieldsProcessed();
        ProjectConfigHelper::ensureAllEntryTypesProcessed();
        ProjectConfigHelper::ensureAllWorkflowsProcessed();

        $sectionUid = $event->tokenMatches[0];
        $data = $event->newValue;

        DB::beginTransaction();

        try {
            $siteSettingData = $data['siteSettings'];

            // Basic data
            $sectionModel = $this->getSectionModel($sectionUid, true);
            $oldPropagationMethod = $sectionModel->propagationMethod;
            $oldWorkflowId = $sectionModel->workflowId;

            $sectionModel->uid = $sectionUid;
            $sectionModel->name = $data['name'];
            $sectionModel->handle = $data['handle'];
            $sectionModel->type = $data['type'];
            $workflowUid = $data['workflow'] ?? null;
            $sectionModel->workflowId = $workflowUid === null
                ? null
                : DB::table(Table::WORKFLOWS)->idByUid($workflowUid);
            $sectionModel->enableVersioning = (bool) $data['enableVersioning'];
            $sectionModel->minAuthors = $data['minAuthors'] ?? null;
            $sectionModel->maxAuthors = $data['maxAuthors'] ?? null;
            $sectionModel->propagationMethod = $data['propagationMethod'] ?? PropagationMethod::All->value;
            $sectionModel->defaultPlacement = $data['defaultPlacement'] ?? DefaultPlacement::End;
            $sectionModel->previewTargets = isset($data['previewTargets']) && is_array($data['previewTargets'])
                ? ProjectConfigHelper::unpackAssociativeArray($data['previewTargets'])
                : null;

            $isNewSection = ! $sectionModel->exists;
            $propagationMethodChanged = $sectionModel->propagationMethod != $oldPropagationMethod;

            if ($data['type'] === SectionType::Structure->value) {
                // Save the structure
                $structureUid = $data['structure']['uid'];
                $structure = Structures::getStructureByUid($structureUid, true)
                    ?? new Structure(['uid' => $structureUid]);
                $isNewStructure = empty($structure->id);
                $structure->maxLevels = $data['structure']['maxLevels'];

                // check if we need to soft-delete an old structure
                // see https://github.com/craftcms/cms/issues/16450
                if (
                    $isNewStructure &&
                    ($event->oldValue['type'] ?? null) === SectionType::Structure &&
                    ($event->oldValue['structure']['uid'] ?? null) !== $structureUid &&
                    $sectionModel->structureId
                ) {
                    Structures::deleteStructureById($sectionModel->structureId);
                }

                Structures::saveStructure($structure);
                $sectionModel->structureId = $structure->id;
            } else {
                if ($sectionModel->structureId) {
                    // Delete the old one
                    Structures::deleteStructureById($sectionModel->structureId);
                }

                $sectionModel->structureId = null;
                $isNewStructure = false;
            }

            $resaveEntries = (
                $sectionModel->handle !== $sectionModel->getOriginal('handle') ||
                $sectionModel->type !== $sectionModel->getOriginal('type') ||
                $propagationMethodChanged ||
                $sectionModel->structureId !== $sectionModel->getOriginal('structureId')
            );

            if ($wasTrashed = $sectionModel->dateDeleted) {
                $sectionModel->dateDeleted = null;
                $resaveEntries = true;
            }

            $sectionModel->save();

            // Update the entry type relations
            // -----------------------------------------------------------------

            DB::table(Table::SECTIONS_ENTRYTYPES)
                ->where('sectionId', $sectionModel->id)
                ->delete();

            DB::table(Table::SECTIONS_ENTRYTYPES)
                ->insert(Collection::wrap($data['entryTypes'] ?? [])
                    ->map(fn ($entryType) => EntryTypes::getEntryType($entryType))
                    ->filter()
                    ->map(fn (EntryType $entryType, int $i): array => [
                        'sectionId' => $sectionModel->id,
                        'typeId' => $entryType->id,
                        'sortOrder' => $i + 1,
                        'name' => isset($entryType->original) && $entryType->name !== $entryType->original->name ? $entryType->name : null,
                        'handle' => isset($entryType->original) && $entryType->handle !== $entryType->original->handle ? $entryType->handle : null,
                        'description' => isset($entryType->original) && $entryType->description !== $entryType->original->description ? $entryType->description : null,
                    ])
                    ->all(),
                );

            // Update the site settings
            // -----------------------------------------------------------------

            if (! $isNewSection) {
                // Get the old section site settings
                $allOldSiteSettingsModels = SectionSiteSettingsModel::query()
                    ->where('sectionId', $sectionModel->id)
                    ->get()
                    ->keyBy('siteId');
            } else {
                $allOldSiteSettingsModels = [];
            }

            $siteIdMap = DB::table(Table::SITES)
                ->whereIn('uid', array_keys($siteSettingData))
                ->pluck('id', 'uid')
                ->all();

            $hasNewSite = false;

            foreach ($siteSettingData as $siteUid => $siteSettings) {
                $siteId = $siteIdMap[$siteUid];

                // Was this already selected?
                if (! $isNewSection && isset($allOldSiteSettingsModels[$siteId])) {
                    /** @var SectionSiteSettingsModel $siteSettingsModel */
                    $siteSettingsModel = $allOldSiteSettingsModels[$siteId];
                } else {
                    $siteSettingsModel = new SectionSiteSettingsModel;
                    $siteSettingsModel->sectionId = $sectionModel->id;
                    $siteSettingsModel->siteId = $siteId;
                    $resaveEntries = true;
                    $hasNewSite = true;
                }

                $siteSettingsModel->enabledByDefault = $siteSettings['enabledByDefault'];

                if ($siteSettingsModel->hasUrls = $siteSettings['hasUrls']) {
                    $siteSettingsModel->uriFormat = $siteSettings['uriFormat'];
                    $siteSettingsModel->route = empty($siteSettings['route']) ? null : new ElementRoute($siteSettings['route'])->destination;
                    $siteSettingsModel->template = $siteSettingsModel->route ? null : ($siteSettings['template'] ?? null);
                } else {
                    $siteSettingsModel->uriFormat = $siteSettings['uriFormat'] = null;
                    $siteSettingsModel->template = $siteSettings['template'] = null;
                    $siteSettingsModel->route = null;
                }

                $resaveEntries = (
                    $resaveEntries ||
                    $siteSettingsModel->hasUrls !== $siteSettingsModel->getOriginal('hasUrls') ||
                    $siteSettingsModel->uriFormat !== $siteSettingsModel->getOriginal('uriFormat')
                );

                $siteSettingsModel->save();
            }

            if (! $isNewSection) {
                // Drop any sites that are no longer being used, as well as the associated entry/element site
                // rows
                $affectedSiteUids = array_keys($siteSettingData);

                foreach ($allOldSiteSettingsModels as $siteId => $siteSettingsModel) {
                    $siteUid = array_search($siteId, $siteIdMap, false);
                    if (! in_array($siteUid, $affectedSiteUids, false)) {
                        $siteSettingsModel->delete();
                        $resaveEntries = true;
                    }
                }
            }

            // If the section was just converted to a Structure,
            // add the existing entries to the structure
            // -----------------------------------------------------------------

            if (
                $sectionModel->type === SectionType::Structure &&
                ! $isNewSection &&
                $isNewStructure
            ) {
                $this->populateNewStructure($sectionModel);
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Clear caches, including the section's entry type assignments
        EntryTypes::refreshEntryTypes();

        try {
            if ($wasTrashed) {
                /** @var ElementCollection<int, Entry> $entries */
                $entries = Entry::find()
                    ->sectionId($sectionModel->id)
                    ->drafts(null)
                    ->draftOf(false)
                    ->status(null)
                    ->trashed()
                    ->site('*')
                    ->unique()
                    ->where('entries.deletedWithSection', true)
                    ->get();

                SectionOperation::for($sectionModel->id, $sectionModel->name)->scope(function () use ($entries): void {
                    $entriesByType = $entries->groupBy('typeId');
                    foreach ($entriesByType as $typeEntries) {
                        try {
                            $typeEntries->each(function (Entry $entry): void {
                                $entry->deletedWithSection = false;
                            });

                            $this->elements->restoreElements($typeEntries->all());
                        } catch (RuntimeException) {
                            // the entry type probably wasn't restored
                        }
                    }
                });
            }
        } finally {
            // Deal with the existing entries. This comes after the cache refresh because the sync
            // queue runs the job right away, in this process, and after restoring trashed entries
            // so it covers them, even if restoring them fails.
            // -----------------------------------------------------------------

            if (! $isNewSection && $resaveEntries) {
                // If the propagation method just changed, we definitely need to update entries for that
                if ($propagationMethodChanged) {
                    dispatch(new ApplyNewPropagationMethod(
                        elementType: Entry::class,
                        criteria: [
                            'sectionId' => $sectionModel->id,
                            'structureId' => $sectionModel->structureId,
                        ],
                        description: I18N::prep('Applying new propagation method to {name} entries', [
                            'name' => $sectionModel->name,
                        ]),
                    ))->afterCommit();
                } elseif ($this->autoResaveEntries) {
                    dispatch(new ResaveElements(
                        elementType: Entry::class,
                        criteria: [
                            'sectionId' => $sectionModel->id,
                            'siteId' => array_values($siteIdMap),
                            'preferSites' => [Sites::getPrimarySite()->id],
                            'unique' => true,
                            'status' => null,
                            'drafts' => null,
                            'provisionalDrafts' => null,
                            'revisions' => null,
                        ],
                        updateSearchIndex: $hasNewSite,
                        description: I18N::prep('Resaving {name} entries', [
                            'name' => $sectionModel->name,
                        ]),
                    ))->afterCommit();
                }
            }
        }

        /** @var Section $section */
        $section = $this->getSectionById($sectionModel->id);

        if (! $isNewSection && $oldWorkflowId !== $sectionModel->workflowId) {
            $this->workflows->invalidateSectionRuns($sectionModel->id);
        }

        // If this is a Single, ensure that the section has its one and only entry
        if (! $isNewSection && $section->type === SectionType::Single) {
            $this->ensureSingleEntry($section, $siteSettingData);
        }

        event(new SectionSaved($section, $isNewSection));

        // Invalidate entry caches
        $this->elementCaches->invalidateForElementType(Entry::class);
    }

    public function refreshSections(): void
    {
        $this->sections = null;
        $this->sectionSiteSettings = [];
        $this->_sections();
    }

    /**
     * Adds existing entries to a newly-created structure, if the section type was just converted to Structure.
     *
     *
     * @throws Exception if reasons
     *
     * @see saveSection()
     */
    private function populateNewStructure(SectionModel $sectionModel): void
    {
        // Add all of the entries to the structure
        Entry::find()
            ->sectionId($sectionModel->id)
            ->drafts(null)
            ->draftOf(false)
            ->site('*')
            ->unique()
            ->status(null)
            ->withStructure(false)
            ->orderBy('id')
            ->cursor()
            ->each(function (Entry $entry) use ($sectionModel): void {
                Structures::appendToRoot($sectionModel->structureId, $entry, Mode::Insert);
            });
    }

    /**
     * Ensures that the given Single section has its one and only entry, and returns it.
     *
     *
     * @throws Exception if reasons
     *
     * @see saveSection()
     */
    /** @param array<string, array<string, bool|string|null>>|null $siteSettings */
    private function ensureSingleEntry(Section $section, ?array $siteSettings = null): void
    {
        // Don't resave the entry if we are mid-migrations
        if (app(Updates::class)->isCraftUpdatePending()) {
            return;
        }

        // Get the section's supported sites
        // ---------------------------------------------------------------------

        $siteSettings ??= $this->projectConfig->get(ProjectConfig::PATH_SECTIONS.'.'.$section->uid.'.siteSettings');

        if (empty($siteSettings)) {
            throw new Exception('No site settings exist for section '.$section->id);
        }

        $siteIds = Sites::getAllSites()
            ->filter(fn (Site $site): bool => isset($siteSettings[$site->uid]))
            ->pluck('id')
            ->values()
            ->all();

        // Get the section's entry types
        // ---------------------------------------------------------------------
        $entryTypeIds = EntryTypes::getEntryTypesBySectionId($section->id)
            ->pluck('id')
            ->values()
            ->all();

        // There should always be at least one entry type by the time this is called
        if (empty($entryTypeIds)) {
            throw new Exception('No entry types exist for section '.$section->id);
        }

        // Get/save the entry with updated title, slug, and URI format
        // ---------------------------------------------------------------------

        $baseEntryQuery = Entry::find()
            ->sectionId($section->id)
            ->siteId($siteIds)
            ->status(null);

        // Prefer the primary site if it's enabled for the section
        $primarySiteId = Sites::getPrimarySite()->id;
        if (in_array($primarySiteId, $siteIds)) {
            $baseEntryQuery->preferSites([$primarySiteId]);
        }

        // If there are any existing entries, find the first one with a valid typeId
        /** @var Entry|null $entry */
        $entry = $baseEntryQuery
            ->clone()
            ->typeId($entryTypeIds)
            ->first();

        // if we didn't find any, look for any entry in this section
        // regardless of type ID, and potentially even soft-deleted
        if ($entry === null) {
            /** @var Entry|null $entry */
            $entry = $baseEntryQuery
                ->clone()
                ->typeId(null)
                ->trashed(null)
                ->first();

            if ($entry !== null) {
                if (isset($entry->dateDeleted)) {
                    $this->elements->restoreElement($entry);
                }

                $entry->setTypeId($entryTypeIds[0]);
            }
        }

        // if we still don't have any,
        // try without the typeId with trashed where they were deleted with entry type
        if ($entry === null) {
            /** @var ?Entry $entry */
            $entry = $baseEntryQuery
                ->typeId(null)
                ->trashed(null)
                ->where('entries.deletedWithEntryType', true)
                ->first();

            if ($entry !== null) {
                $entry->setTypeId($entryTypeIds[0]);
            }
        }

        // Finally, if we still don't have an entry, create a new one
        if ($entry === null) {
            // Create one
            $entry = new Entry;
            $entry->siteId = $siteIds[0];
            $entry->sectionId = $section->id;
            $entry->setTypeId($entryTypeIds[0]);
            $entry->title = $section->name;
            $entry->postDate = now();
        }

        // Validate first
        $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $entry->validate();

        // If there are any errors on the URI, re-validate as disabled
        if ($entry->errors()->has('uri') && $entry->enabled) {
            $entry->enabled = false;
            $entry->validate();
        }

        if (
            $entry->errors()->isNotEmpty() ||
            ! $this->elements->saveElement($entry, false)
        ) {
            throw new Exception("Couldn’t save single entry for section $section->name due to validation errors: ".implode(', ',
                $entry->getFirstErrors()));
        }

        // Delete any other entries in the section
        // ---------------------------------------------------------------------

        $otherEntriesQuery = Entry::find()
            ->sectionId($section->id)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->site('*')
            ->unique()
            ->id(['not', $entry->id])
            ->status(null);

        $otherEntriesQuery->cursor()->each(function (Entry $entryToDelete) use ($entry): void {
            if (! $entryToDelete->getIsDraft() || $entry->canonicalId !== $entry->id) {
                $this->elements->deleteElement($entryToDelete, true);
            }
        });
    }

    /**
     * Deletes a section by its ID.
     *
     * ---
     *
     * ```php
     * $success = \CraftCms\Cms\Support\Facades\Sections::deleteSectionById(1);
     * ```
     *
     *
     * @return bool Whether the section was deleted successfully
     *
     * @throws Throwable if reasons
     */
    public function deleteSectionById(int $sectionId): bool
    {
        $section = $this->getSectionById($sectionId);

        if (! $section) {
            return false;
        }

        return $this->deleteSection($section);
    }

    /**
     * Deletes a section.
     *
     * ---
     *
     * ```php
     * $success = \CraftCms\Cms\Support\Facades\Sections::deleteSection($section);
     * ```
     *
     *
     * @return bool Whether the section was deleted successfully
     *
     * @throws Throwable if reasons
     */
    public function deleteSection(Section $section): bool
    {
        event(new SectionDeleting($section));

        // Remove the section from the project config
        $this->projectConfig->remove(
            path: ProjectConfig::PATH_SECTIONS.'.'.$section->uid,
            message: "Delete the “{$section->handle}” section",
        );

        return true;
    }

    /**
     * Handle a section getting deleted
     */
    public function handleDeletedSection(ConfigEvent $event): void
    {
        $uid = $event->tokenMatches[0];
        $sectionModel = $this->getSectionModel($uid);

        if (! $sectionModel->id) {
            return;
        }

        /** @var Section $section */
        $section = $this->getSectionById($sectionModel->id);

        event(new SectionDeletionApplying($section));

        DB::beginTransaction();
        try {
            // Delete the entries
            $condition = fn (Builder $query) => $query->whereNull([
                'elements.canonicalId',
                'elements.revisionId',
                'elements.dateDeleted',
            ]);

            DB::table(Table::ENTRIES, 'entries')
                ->whereIn(
                    'entries.id',
                    DB::table(Table::ELEMENTS, 'elements')
                        ->where($condition)
                        ->select('elements.id'),
                )
                ->where('entries.sectionId', $section->id)
                ->update(['deletedWithSection' => true, 'parentId' => null]);

            if ($sectionModel->structureId) {
                $this->rememberParentIds($section->id, $sectionModel->structureId);
            }

            DB::table(Table::ELEMENTS, 'elements')
                ->whereIn(
                    'elements.id',
                    DB::table(Table::ENTRIES, 'entries')
                        ->where('entries.sectionId', $section->id)
                        ->where('entries.deletedWithSection', true)
                        ->select('entries.id'),
                )
                ->where($condition)
                ->softDelete();

            // Delete the structure
            if ($sectionModel->structureId) {
                Structures::deleteStructureById($sectionModel->structureId);
            }

            // Delete the section
            DB::table(Table::SECTIONS)->softDelete($sectionModel->id);

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Clear caches, including the section's entry type assignments
        EntryTypes::refreshEntryTypes();

        event(new SectionDeleted($section));

        // Invalidate entry caches
        $this->elementCaches->invalidateForElementType(Entry::class);
    }

    /**
     * Records the parent of each entry deleted with a Structure section, as `Entry::beforeDelete()` does,
     * so restoring the section puts the entries back where they were.
     */
    private function rememberParentIds(int $sectionId, int $structureId): void
    {
        $nodes = DB::table(Table::STRUCTUREELEMENTS)
            ->where('structureId', $structureId)
            ->whereNotNull('elementId')
            ->orderBy('lft')
            ->get(['elementId', 'level']);

        $elementIdsByLevel = [];
        $childIdsByParentId = [];

        foreach ($nodes as $node) {
            $elementIdsByLevel[$node->level] = $node->elementId;

            if ($node->level > 1) {
                $childIdsByParentId[$elementIdsByLevel[$node->level - 1]][] = $node->elementId;
            }
        }

        foreach ($childIdsByParentId as $parentId => $childIds) {
            DB::table(Table::ENTRIES)
                ->whereIn('id', $childIds)
                ->where('sectionId', $sectionId)
                ->where('deletedWithSection', true)
                ->update(['parentId' => $parentId]);
        }
    }

    /**
     * Gets a sections's model by uid.
     *
     * @param  bool  $withTrashed  Whether to include trashed sections in search
     */
    private function getSectionModel(string $uid, bool $withTrashed = false): SectionModel
    {
        return SectionModel::query()
            ->when($withTrashed, fn (EloquentBuilder $query) => $query->withTrashed())
            ->where('uid', $uid)
            ->first() ?? new SectionModel;
    }

    /**
     * Prune a deleted site from section site settings.
     */
    public function pruneDeletedSite(SiteDeleted $event): void
    {
        $siteUid = $event->site->uid;
        $sections = $this->projectConfig->get(ProjectConfig::PATH_SECTIONS);

        // Loop through the sections and prune the UID from field layouts.
        if (is_array($sections)) {
            foreach ($sections as $sectionUid => $sectionGroup) {
                $this->projectConfig->remove(
                    path: ProjectConfig::PATH_SECTIONS.'.'.$sectionUid.'.siteSettings.'.$siteUid,
                    message: 'Remove section settings that belong to a site being deleted',
                );
            }
        }
    }

    /**
     * Returns data for the Sections index page in the control panel.
     */
    /** @return array{array<string, int|string|null>, array<int, array<string, int|string|null>>} */
    public function getSectionTableData(
        int $page,
        int $limit,
        ?string $searchTerm = null,
        string $orderBy = 'name',
        int $sortDir = SORT_ASC,
    ): array {
        [$results, $paginator] = $this->prepTableData($this->createSectionQuery()->reorder(), $page, $limit, $searchTerm, $orderBy,
            $sortDir);

        /** @var Collection<int, Section> $sections */
        $sections = $results
            ->map(fn (object $result): mixed => $this->_sections()->firstWhere('id', $result->id))
            ->filter()
            ->values();

        $tableData = [];

        foreach ($sections as $section) {
            $label = $section->getUiLabel();
            $tableData[] = [
                'id' => $section->id,
                'title' => $label,
                'name' => $label,
                'url' => $section->getCpEditUrl(),
                'handle' => $section->handle,
                'type' => $section->type->label(),
            ];
        }

        $pagination = Arr::only($paginator->toArray(), [
            'total',
            'per_page',
            'current_page',
            'last_page',
            'next_page_url',
            'prev_page_url',
            'from',
            'to',
        ]);

        return [$pagination, $tableData];
    }

    /**
     * Returns query results needed for the VueAdminTable accounting for the pagination, search terms and sorting options.
     *
     *
     * @return array{0: Collection<int, object>, 1: LengthAwarePaginator<int, object>}
     */
    private function prepTableData(
        Builder $query,
        int $page,
        int $limit,
        ?string $searchTerm,
        string $orderBy = 'name',
        int $sortDir = SORT_ASC,
    ): array {
        $sortDir = $sortDir === SORT_DESC ? 'desc' : 'asc';
        $searchTerm = $searchTerm ? trim($searchTerm) : $searchTerm;
        $pageParam = Cms::config()->routing->getPageTriggerParam();

        $query = $query->orderBy($orderBy, $sortDir);

        if ($searchTerm !== null && $searchTerm !== '') {
            $searchParams = $this->_getSearchParams($searchTerm);
            if (! empty($searchParams)) {
                $query->where(function (Builder $query) use ($searchParams): void {
                    foreach ($searchParams as $param) {
                        $query->orWhere($param[0], $param[1], $param[2]);
                    }
                });
            }
        }

        $paginator = $query->paginate($limit, ['*'], $pageParam, $page);
        $results = $paginator->getCollection();

        $paginator->appends(request()->except($pageParam));

        return [$results, $paginator];
    }

    /**
     * Returns the sql expression to be used in the 'where' param for the query.
     */
    /** @return array<int, array{string, string, string}> */
    private function _getSearchParams(string $term): array
    {
        $searchParams = ['name', 'handle'];
        $searchQueries = [];

        if ($term !== '') {
            foreach ($searchParams as $param) {
                $searchQueries[] = [$param, 'like', '%'.$term.'%'];
            }
        }

        return $searchQueries;
    }
}
