<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Operations;

use Closure;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\ElementStatuses;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementPropagated;
use CraftCms\Cms\Element\Events\ElementPropagating;
use CraftCms\Cms\Element\Events\ElementResaved;
use CraftCms\Cms\Element\Events\ElementResaving;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementSearchIndexUpdating;
use CraftCms\Cms\Element\Events\ElementsPropagated;
use CraftCms\Cms\Element\Events\ElementsPropagating;
use CraftCms\Cms\Element\Events\ElementsResaved;
use CraftCms\Cms\Element\Events\ElementsResaving;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\Models\Draft;
use CraftCms\Cms\Element\Models\Element as ElementModel;
use CraftCms\Cms\Element\Models\ElementSiteSettings;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\Exceptions\ElementNotFoundException;
use CraftCms\Cms\Element\Queries\Exceptions\QueryAbortedException;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Search\Search;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\BulkOps;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use WeakMap;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\normalizeValue;
use function CraftCms\Cms\renderObjectTemplate;
use function CraftCms\Cms\t;

/**
 * @internal
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class ElementWrites
{
    /** @var WeakMap<ElementInterface, array<int, ElementInterface>> */
    private WeakMap $propagationSites;

    /** @var WeakMap<ElementInterface, list<Closure(): void>> */
    private WeakMap $saveFailureCallbacks;

    public function __construct(
        private Elements $elements,
        private Drafts $drafts,
        private ElementUris $elementUris,
        private ElementCaches $elementCaches,
        private CacheInvalidator $cacheInvalidator,
        private Search $search,
        private Sites $sites,
    ) {
        $this->propagationSites = new WeakMap;
        $this->saveFailureCallbacks = new WeakMap;
    }

    /**
     * Registers a callback that undoes something done for an element while it’s being saved, such as saving a file
     * uploaded with it as an asset, in case the save doesn’t succeed.
     *
     * The callback runs once the element’s current save returns `false` or throws before it’s committed, and is
     * discarded once it’s committed. A callback that throws is reported, and the remaining callbacks still run.
     *
     * @param  Closure(): void  $callback
     */
    public function onSaveFailure(ElementInterface $element, Closure $callback): void
    {
        $this->saveFailureCallbacks[$element] = [...$this->saveFailureCallbacks[$element] ?? [], $callback];
    }

    /** @param array<int, ElementInterface> $siteElements */
    public function afterPropagate(ElementInterface $element, bool $isNew, array $siteElements): void
    {
        $previous = $this->propagationSites[$element] ?? null;
        $this->propagationSites[$element] = $siteElements;

        try {
            $element->afterPropagate($isNew);
        } finally {
            if ($previous !== null) {
                $this->propagationSites[$element] = $previous;
            } else {
                unset($this->propagationSites[$element]);
            }
        }
    }

    public function completeGeneratedFields(ElementInterface $element): void
    {
        $siteElements = $this->propagationSites[$element] ?? [$element];
        unset($this->propagationSites[$element]);

        foreach ($siteElements as $siteElement) {
            $generatedFields = $siteElement->getFieldLayout()?->getGeneratedFields() ?? [];
            if (empty($generatedFields)) {
                continue;
            }

            $record = ElementSiteSettings::findOrFail($siteElement->siteSettingsId);
            $content = $record->content ?? [];
            if (is_string($content)) {
                $content = $content !== '' ? Json::decode($content) : [];
            }
            $generatedFieldValues = [];
            $updated = false;
            $language = $siteElement->getSite()->getLanguage();

            foreach ($generatedFields as $field) {
                $template = $field['template'] ?? '';
                $value = I18N::withLocale($language, $language, fn (): string => renderObjectTemplate(
                    $template,
                    $siteElement,
                    ElementHelper::objectTemplateDateVariables($siteElement, $template),
                    escaperStrategy: 'html',
                ));
                $value = normalizeValue($value) ?? '';

                if ($value !== ($content[$field['uid']] ?? '')) {
                    $updated = true;
                }
                if ($value !== '') {
                    $content[$field['uid']] = $value;
                    if (($field['handle'] ?? '') !== '') {
                        $generatedFieldValues[$field['handle']] = $value;
                    }
                } else {
                    unset($content[$field['uid']]);
                }
            }

            if ($updated) {
                $record->content = $content;
                $record->save();
            }
            $siteElement->setGeneratedFieldValues($generatedFieldValues);
        }
    }

    public function saveElement(
        ElementInterface $element,
        bool $runValidation = true,
        bool $propagate = true,
        ?bool $updateSearchIndex = null,
        bool $forceTouch = false,
        ?bool $crossSiteValidate = false,
        bool $saveContent = false,
    ): bool {
        $propagate = ! $element->id || $propagate;

        $duplicateOf = $element->duplicateOf;
        $element->duplicateOf = null;

        $isNewForSite = $element->isNewForSite;
        $element->isNewForSite = false;

        try {
            return $this->saveInternal(
                $element,
                $runValidation,
                $propagate,
                $updateSearchIndex,
                forceTouch: $forceTouch,
                crossSiteValidate: $crossSiteValidate ?? false,
                saveContent: $saveContent,
            );
        } finally {
            $element->duplicateOf = $duplicateOf;
            $element->isNewForSite = $isNewForSite;
        }
    }

    /**
     * @param  array<int, array{siteId:int, siteUid:string, propagate:bool, enabledByDefault:bool}>|null  $supportedSites
     */
    public function save(
        ElementInterface $element,
        bool $runValidation = true,
        bool $propagate = true,
        ?bool $updateSearchIndex = null,
        ?array $supportedSites = null,
        bool $forceTouch = false,
        bool $crossSiteValidate = false,
        bool $saveContent = false,
        ?ElementSiteSettings &$siteSettingsRecord = null,
    ): bool {
        return $this->saveInternal(
            $element,
            $runValidation,
            $propagate,
            $updateSearchIndex,
            $supportedSites,
            $forceTouch,
            $crossSiteValidate,
            $saveContent,
            $siteSettingsRecord,
        );
    }

    public function resaveElements(
        ElementQueryInterface $query,
        bool $continueOnError = false,
        bool $skipRevisions = true,
        ?bool $updateSearchIndex = null,
        bool $touch = false,
    ): void {
        event(new ElementsResaving($query));

        BulkOps::ensure(function () use ($query, $skipRevisions, $touch, $updateSearchIndex, $continueOnError): void {
            $position = 0;

            try {
                $query->cursor()->each(function (ElementInterface $element) use ($continueOnError, $query, &$position, $skipRevisions, $touch, $updateSearchIndex): void {
                    $position++;

                    $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
                    $element->resaving = true;

                    $throwable = null;
                    try {
                        event(new ElementResaving($query, $element, $position));

                        if ($skipRevisions) {
                            $label = $element->getUiLabel();
                            $label = $label !== '' ? "$label ($element->id)" : sprintf('%s %s',
                                $element::lowerDisplayName(), $element->id);
                            try {
                                $isRevision = ElementHelper::isRevision($element);
                            } catch (Throwable $rootException) {
                                throw new InvalidElementException($element, "Skipped resaving $label due to an error obtaining its root element: ".$rootException->getMessage(), previous: $rootException);
                            }

                            if ($isRevision) {
                                throw new InvalidElementException($element, "Skipped resaving $label because it's a revision.");
                            }
                        }

                        $this->save(
                            element: $element,
                            updateSearchIndex: $updateSearchIndex,
                            forceTouch: $touch,
                            saveContent: true,
                        );
                    } catch (Throwable $throwable) {
                        if (! $continueOnError) {
                            throw $throwable;
                        }

                        report($throwable);
                    }

                    event(new ElementResaved($query, $element, $position, $throwable));
                });
            } catch (QueryAbortedException) {
                // Fail silently
            }
        });

        event(new ElementsResaved($query));
    }

    /**
     * @param  int[]|int|null  $siteIds
     */
    public function propagateElements(
        ElementQueryInterface $query,
        array|int|null $siteIds = null,
        bool $continueOnError = false,
    ): void {
        event(new ElementsPropagating($query));

        if ($siteIds !== null) {
            $siteIds = array_map(fn ($siteId) => $siteId, (array) $siteIds);
        }

        BulkOps::ensure(function () use ($query, $siteIds, $continueOnError): void {
            $position = 0;

            try {
                // A regular closure, so the inner closure's &$position refers to the shared counter rather than a copy
                $query->cursor()->each(function (ElementInterface $element) use ($continueOnError, $query, &$position, $siteIds): void {
                    $this->cacheInvalidator->deferInvalidations(function () use ($element, $continueOnError, $query, &$position, $siteIds): void {
                        $position++;

                        event(new ElementPropagating($query, $element, $position));

                        $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
                        $supportedSites = Arr::keyBy(ElementHelper::supportedSitesForElement($element), 'siteId');
                        $supportedSiteIds = array_keys($supportedSites);
                        $elementSiteIds = $siteIds !== null ? array_intersect($siteIds,
                            $supportedSiteIds) : $supportedSiteIds;

                        $throwable = null;
                        try {
                            $element->newSiteIds = [];
                            $siteElements = [];

                            foreach ($elementSiteIds as $siteId) {
                                if ($siteId === $element->siteId) {
                                    continue;
                                }

                                $siteElement = $this->siteElement($element, $siteId, $element->archived);
                                if ($this->shouldPropagateToSite($element, $siteElement)) {
                                    $siteElement ??= false;
                                    $this->propagate($element, $supportedSites, $siteId, $siteElement);
                                    $siteElements[$siteId] = $siteElement;
                                }
                            }

                            $element->markAsDirty();
                            $this->afterPropagate($element, false, $siteElements);
                        } catch (Throwable $throwable) {
                            if (! $continueOnError) {
                                throw $throwable;
                            }

                            report($throwable);
                        }

                        event(new ElementPropagated($query, $element, $position, $throwable));

                        BulkOps::trackElement($element);
                        $this->elementCaches->invalidateForElement($element);
                    });
                });
            } catch (QueryAbortedException) {
                // Fail silently
            }
        });

        event(new ElementsPropagated($query));
    }

    /** @param int[]|int|null $siteIds */
    public function propagateToSites(ElementInterface $element, array|int|null $siteIds): void
    {
        $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $element->newSiteIds = [];
        $supportedSiteIds = array_column(ElementHelper::supportedSitesForElement($element), 'siteId');
        $elementSiteIds = $siteIds !== null ? array_intersect((array) $siteIds, $supportedSiteIds) : $supportedSiteIds;
        $siteElements = [];

        foreach ($elementSiteIds as $siteId) {
            if ($siteId === $element->siteId) {
                continue;
            }

            $siteElement = $this->siteElement($element, $siteId, $element->archived);
            if ($this->shouldPropagateToSite($element, $siteElement)) {
                $siteElements[$siteId] = $this->propagateElement($element, $siteId, $siteElement ?? false);
            }
        }

        $element->markAsDirty();
        $this->afterPropagate($element, false, $siteElements);
    }

    private function shouldPropagateToSite(ElementInterface $element, ?ElementInterface $siteElement): bool
    {
        if ($siteElement === null || $siteElement->dateUpdated < $element->dateUpdated) {
            return true;
        }

        $enabled = $element->getEnabledForSite($siteElement->siteId);

        return $siteElement->dateUpdated == $element->dateUpdated && $enabled !== null && $enabled !== $siteElement->getEnabledForSite();
    }

    public function propagateElement(
        ElementInterface $element,
        int $siteId,
        ElementInterface|false|null $siteElement = null,
    ): ElementInterface {
        $supportedSites = Arr::keyBy(ElementHelper::supportedSitesForElement($element), 'siteId');

        BulkOps::ensure(function () use ($element, $supportedSites, $siteId, &$siteElement): void {
            $this->propagate($element, $supportedSites, $siteId, $siteElement);
            BulkOps::trackElement($element);
        });

        $this->elementCaches->invalidateForElement($element);

        return $siteElement;
    }

    /**
     * @param  array<int, array{siteId:int, siteUid:string, propagate:bool, enabledByDefault:bool}>  $supportedSites
     */
    public function propagate(
        ElementInterface $element,
        array $supportedSites,
        int $siteId,
        ElementInterface|false|null &$siteElement = null,
        bool $crossSiteValidate = false,
        bool $saveContent = true,
        ?ElementSiteSettings &$siteSettingsRecord = null,
    ): bool {
        return $this->propagateInternal(
            $element,
            $supportedSites,
            $siteId,
            $siteElement,
            $crossSiteValidate,
            $saveContent,
            $siteSettingsRecord,
        );
    }

    /**
     * @throws ElementNotFoundException
     * @throws UnsupportedSiteException
     * @throws Throwable
     */
    /**
     * @param  array<int, array{siteId:int, siteUid:string, propagate:bool, enabledByDefault:bool}>|null  $supportedSites
     */
    protected function saveInternal(
        ElementInterface $element,
        bool $runValidation = true,
        bool $propagate = true,
        ?bool $updateSearchIndex = null,
        ?array $supportedSites = null,
        bool $forceTouch = false,
        bool $crossSiteValidate = false,
        bool $saveContent = false,
        ?ElementSiteSettings &$siteSettingsRecord = null,
        ?bool $inheritedUpdateSearchIndex = null,
    ): bool {
        return $this->elements->ensureSaveScope(function () use (
            $element,
            $runValidation,
            $propagate,
            $updateSearchIndex,
            $supportedSites,
            $forceTouch,
            $crossSiteValidate,
            $saveContent,
            &$siteSettingsRecord,
            $inheritedUpdateSearchIndex,
        ): bool {
            return $this->saveInScope(
                $element,
                $runValidation,
                $propagate,
                $updateSearchIndex,
                $supportedSites,
                $forceTouch,
                $crossSiteValidate,
                $saveContent,
                $siteSettingsRecord,
                $inheritedUpdateSearchIndex,
            );
        });
    }

    /**
     * Saves an element, within an element save scope.
     *
     * @param  array<int, array{siteId:int, siteUid:string, propagate:bool, enabledByDefault:bool}>|null  $supportedSites
     *
     * @see saveInternal()
     */
    private function saveInScope(
        ElementInterface $element,
        bool $runValidation,
        bool $propagate,
        ?bool $updateSearchIndex,
        ?array $supportedSites,
        bool $forceTouch,
        bool $crossSiteValidate,
        bool $saveContent,
        ?ElementSiteSettings &$siteSettingsRecord,
        ?bool $inheritedUpdateSearchIndex,
    ): bool {
        $originalScenario = $element->ruleset->getScenario();
        $saved = false;
        $outerSaveFailureCallbacks = $this->saveFailureCallbacks[$element] ?? null;
        unset($this->saveFailureCallbacks[$element]);

        try {
            $isNewElement = ! $element->id;
            $trackChanges = ElementHelper::shouldTrackChanges($element);
            $propagate = $propagate && $element::isLocalized() && $this->sites->isMultiSite();
            $originalPropagateAll = $element->propagateAll;
            $originalFirstSave = $element->firstSave;
            $originalIsNewForSite = $element->isNewForSite;
            $originalDateUpdated = $element->dateUpdated;
            $dirtyAttributes = [];

            $element->firstSave = (
                ! $element->getIsDraft() &&
                ! $element->getIsRevision() &&
                ($element->firstSave || $isNewElement)
            );

            if ($isNewElement) {
                $element->uid ??= Str::uuid()->toString();

                if (! $element->getIsDraft() && ! $element->getIsRevision()) {
                    $element->propagateAll = true;
                }
            }

            event($event = new ElementSaving($element, $isNewElement));

            if (! $event->isValid || ! $element->beforeSave($isNewElement)) {
                $this->resetElement($element, $originalFirstSave, $originalIsNewForSite, $originalPropagateAll);

                return false;
            }

            $supportedSites ??= Arr::keyBy(ElementHelper::supportedSitesForElement($element), 'siteId');

            if (! isset($supportedSites[$element->siteId])) {
                $this->resetElement($element, $originalFirstSave, $originalIsNewForSite, $originalPropagateAll);

                throw new UnsupportedSiteException($element, $element->siteId,
                    'Attempting to save an element in an unsupported site.');
            }

            if (count($supportedSites) === 1 && ! $element->getEnabledForSite()) {
                $element->enabled = false;
                $element->setEnabledForSite(true);
            }

            if (! $runValidation && $element::hasTitles()) {
                $element->validate('title');

                if ($element->errors()->has('title')) {
                    $element->title = $isNewElement
                        ? t('New {type}', ['type' => $element::displayName()])
                        : $element::displayName().' '.$element->id;
                }
            }

            $fieldLayout = $element->getFieldLayout();
            $dirtyFields = $element->getDirtyFields();
            $draftIdsToLock = $this->drafts->getDraftIdsForElement($element);

            if (! $isNewElement && ! $element->isNewForSite) {
                $siteSettingsRecord = ElementSiteSettings::query()
                    ->where('elementId', $element->id)
                    ->where('siteId', $element->siteId)
                    ->first();
            }

            $element->isNewForSite = $siteSettingsRecord === null;

            if ($runValidation) {
                if ($element->propagating && ! (
                    $element->getIsDerivative() &&
                    $element->getIsDraft() &&
                    $element->getEnabledForSite() &&
                    ! $element->getCanonical()->getEnabledForSite()
                )) {
                    $names = array_map(
                        fn (string $handle): string => "field:$handle",
                        array_unique(array_merge($dirtyFields, $element->getModifiedFields())),
                    );

                    // Applying the draft saves the canonical element without validation, which would replace an
                    // invalid title with a placeholder.
                    if ($element::hasTitles() && $element->propagatingFrom?->applyingDraft) {
                        $names[] = 'title';
                    }
                } else {
                    $names = null;
                }

                if (($names === null || $names !== []) && ! $element->validate($names)) {
                    Log::info('Element not saved due to validation error: '.print_r($element->errors()->all(), true), [__METHOD__]);
                    $this->resetElement($element, $originalFirstSave, $originalIsNewForSite, $originalPropagateAll);

                    return false;
                }
            }

            $success = BulkOps::ensure(function () use (
                $element,
                $isNewElement,
                $forceTouch,
                $saveContent,
                $updateSearchIndex,
                $fieldLayout,
                $propagate,
                $supportedSites,
                $crossSiteValidate,
                $runValidation,
                $dirtyFields,
                $trackChanges,
                $originalFirstSave,
                $originalIsNewForSite,
                $originalPropagateAll,
                $originalDateUpdated,
                $inheritedUpdateSearchIndex,
                $draftIdsToLock,
                &$dirtyAttributes,
                &$siteSettingsRecord,
            ): bool {
                $resolvedUpdateSearchIndex = $updateSearchIndex ?? $inheritedUpdateSearchIndex ?? true;
                $newSiteIds = $element->newSiteIds;
                $element->newSiteIds = [];

                $levelBeforeCommit = null;
                DB::beginTransaction();

                try {
                    Draft::lockIds(...$draftIdsToLock);
                    $this->updateModel($element, $isNewElement, $forceTouch, $fieldLayout, $trackChanges, $dirtyAttributes);

                    if ($siteSettingsRecord === null) {
                        $siteSettingsRecord = new ElementSiteSettings;
                        $siteSettingsRecord->elementId = $element->id;
                        $siteSettingsRecord->siteId = $element->siteId;
                    }

                    $title = $element::hasTitles() ? $element->title : null;
                    $siteSettingsRecord->title = $title !== null && $title !== '' ? $title : null;
                    $siteSettingsRecord->slug = $element->slug;
                    $siteSettingsRecord->uri = $element->uri;

                    $enabledForSite = $element->getEnabledForSite();
                    if (! $siteSettingsRecord->exists || $siteSettingsRecord->enabled !== $enabledForSite) {
                        $siteSettingsRecord->enabled = $enabledForSite;
                    }

                    if ($trackChanges && ! $element->isNewForSite) {
                        array_push($dirtyAttributes, ...array_keys(Arr::only($siteSettingsRecord->getDirty(), [
                            'slug',
                            'uri',
                        ])));
                        if ($siteSettingsRecord->isDirty('enabled')) {
                            $dirtyAttributes[] = 'enabledForSite';
                        }
                    }

                    $saveContent = $saveContent || $element->isNewForSite;
                    $generatedFields = $fieldLayout?->getGeneratedFields() ?? [];

                    if ($saveContent || $dirtyFields !== [] || $generatedFields !== []) {
                        $oldContent = $siteSettingsRecord->content ?? [];
                        if (is_string($oldContent)) {
                            $oldContent = $oldContent !== '' ? Json::decode($oldContent) : [];
                        }

                        $content = [];
                        $validUids = [];

                        if ($fieldLayout) {
                            foreach ($fieldLayout->getCustomFields() as $field) {
                                $validUids[$field->layoutElement->uid] = true;

                                if (($saveContent || in_array($field->handle, $dirtyFields)) && ($field::dbType() !== null || $field instanceof MissingField)) {
                                    $value = $element->getFieldValue($field->handle);
                                    if ($element->isNewForSite && $field->isValueEmpty($value, $element)) {
                                        continue;
                                    }
                                    $serializedValue = $field->serializeValueForDb($value, $element);
                                    if ($serializedValue !== null) {
                                        $content[$field->layoutElement->uid] = $serializedValue;
                                    } elseif (! $saveContent) {
                                        unset($oldContent[$field->layoutElement->uid]);
                                    }
                                }
                            }

                            if ($oldContent) {
                                foreach ($generatedFields as $field) {
                                    if (isset($oldContent[$field['uid']])) {
                                        $content[$field['uid']] = $oldContent[$field['uid']];
                                    }
                                }
                            }
                        }

                        if (! $saveContent && $oldContent) {
                            foreach ($oldContent as $uid => $value) {
                                if (! isset($content[$uid]) && isset($validUids[$uid])) {
                                    $content[$uid] = $value;
                                }
                            }
                        }

                        $siteSettingsRecord->content = $content ?: null;
                    }

                    if (! $siteSettingsRecord->save()) {
                        $this->resetElement($element, $originalFirstSave, $originalIsNewForSite, $originalPropagateAll);

                        throw new Exception('Couldn’t save elements’ site settings record.');
                    }

                    $element->siteSettingsId = $siteSettingsRecord->id;

                    if ($trackChanges) {
                        array_push($dirtyAttributes, ...$element->getDirtyAttributes());
                        $element->setDirtyAttributes($dirtyAttributes, false);
                    }

                    $element->afterSave($isNewElement);

                    $dirtyAttributes = $element->getDirtyAttributes();

                    $siteElements = [];

                    if ($propagate) {
                        $otherSiteIds = array_keys(Arr::except($supportedSites, $element->siteId));

                        if ($otherSiteIds !== []) {
                            if (! $isNewElement) {
                                $siteElements = $this->otherSiteElements($element)
                                    ->siteId($otherSiteIds)
                                    ->indexBy('siteId')
                                    ->all();
                            }

                            foreach (array_keys($supportedSites) as $siteId) {
                                if ($siteId === $element->siteId) {
                                    continue;
                                }

                                $siteElement = $siteElements[$siteId] ?? false;
                                if (! $this->propagateInternal(
                                    $element,
                                    $supportedSites,
                                    $siteId,
                                    $siteElement,
                                    crossSiteValidate: $runValidation && $crossSiteValidate,
                                    inheritedUpdateSearchIndex: $resolvedUpdateSearchIndex,
                                )) {
                                    DB::rollBack();
                                    $this->resetElement($element, $originalFirstSave, $originalIsNewForSite, $originalPropagateAll);
                                    $element->dateUpdated = $originalDateUpdated;

                                    return false;
                                }

                                $siteElements[$siteId] = $siteElement;
                            }
                        }
                    }

                    if (
                        ! $element->propagating &&
                        ! $element->duplicateOf &&
                        ! $element->mergingCanonicalChanges
                    ) {
                        $siteElements[$element->siteId] = $element;
                        $this->afterPropagate($element, $isNewElement, $siteElements);
                        BulkOps::trackElement($element);
                    }

                    event(new ElementPersisted($element, $isNewElement));

                    $levelBeforeCommit = DB::transactionLevel();
                    DB::commit();

                    // The element is saved now, so nothing done for it may be undone, even if something below throws
                    unset($this->saveFailureCallbacks[$element]);
                } catch (Throwable $throwable) {
                    // An after-commit callback threw once the element was committed, so there's nothing to roll back
                    if ($levelBeforeCommit !== null && DB::transactionLevel() < $levelBeforeCommit) {
                        unset($this->saveFailureCallbacks[$element]);

                        throw $throwable;
                    }

                    $connection = DB::connection();
                    if ($connection->getPdo()->inTransaction()) {
                        $connection->rollBack();
                    } elseif ($connection->transactionLevel() > 0) {
                        $connection->rollBack(0);
                    }

                    $this->resetElement($element, $originalFirstSave, $originalIsNewForSite, $originalPropagateAll);
                    $element->dateUpdated = $originalDateUpdated;

                    throw $throwable;
                } finally {
                    $element->newSiteIds = $newSiteIds;
                }

                if (! $element->propagating) {
                    if (! $isNewElement) {
                        $deleteCondition = fn (Builder $query) => $query
                            ->where('elementId', $element->id)
                            ->whereNotIn('siteId', array_keys($supportedSites));

                        // Only issue each delete if there’s something to delete: a delete that matches nothing can
                        // take a gap lock and deadlock against other transactions inserting rows for new elements.
                        foreach ([Table::ELEMENTS_SITES, Table::SEARCHINDEX, Table::SEARCHINDEXQUEUE] as $table) {
                            $unsupportedSiteRows = DB::table($table)->useWritePdo()->where($deleteCondition);
                            if ($unsupportedSiteRows->exists()) {
                                $unsupportedSiteRows->delete();
                            }
                        }
                    }

                    $this->elementCaches->invalidateForElement($element);
                }

                if ($resolvedUpdateSearchIndex && ! $element->getIsRevision() && ! ElementHelper::isRevision($element)) {
                    $searchableDirtyFields = array_filter(
                        $dirtyFields,
                        fn (string $handle): ?bool => $fieldLayout?->getFieldByHandle($handle)?->searchable,
                    );

                    if (
                        ! $trackChanges ||
                        $searchableDirtyFields !== [] ||
                        ! empty(array_intersect($dirtyAttributes, ElementHelper::searchableAttributes($element)))
                    ) {
                        event($event = new ElementSearchIndexUpdating($element));

                        if ($event->isValid) {
                            $this->updateElementSearchIndex($element, $searchableDirtyFields, $propagate);
                        }
                    }
                }

                // Bump the owner elements' `dateUpdated` timestamps, recursively, so freshness checks based on
                // `dateUpdated` (e.g. whether a new revision needs to be created for an ancestor) notice that
                // something changed, even if this nested element was saved independently of its owner.
                // Unpublished drafts are canonical too, but they aren't part of their owner's content until
                // they're published — which touches the owners then. Resaves that keep the element’s timestamp
                // don’t change anything, so they leave the owners alone too.
                if (
                    ! $element->propagating &&
                    (! $element->resaving || $forceTouch) &&
                    $element instanceof NestedElementInterface &&
                    $element->getIsCanonical() &&
                    ! $element->getIsDraft() &&
                    isset($element->touchOwnersOnSave) &&
                    $element->touchOwnersOnSave
                ) {
                    $this->touchOwners($element);
                }

                if ($trackChanges) {
                    $userId = currentUser()?->getCraftUserId();
                    $timestamp = Query::prepareDateForDb(now());

                    foreach ($dirtyAttributes as $attributeName) {
                        DB::table(Table::CHANGEDATTRIBUTES)
                            ->upsert([
                                'elementId' => $element->id,
                                'siteId' => $element->siteId,
                                'attribute' => $attributeName,
                                'dateUpdated' => $timestamp,
                                'propagated' => $element->propagating,
                                'userId' => $userId,
                            ], ['elementId', 'siteId', 'attribute']);
                    }

                    if ($fieldLayout) {
                        foreach ($dirtyFields as $fieldHandle) {
                            if (($field = $fieldLayout->getFieldByHandle($fieldHandle)) !== null) {
                                DB::table(Table::CHANGEDFIELDS)
                                    ->upsert([
                                        'elementId' => $element->id,
                                        'siteId' => $element->siteId,
                                        'fieldId' => $field->id,
                                        'layoutElementUid' => $field->layoutElement->uid,
                                        'dateUpdated' => $timestamp,
                                        'propagated' => $element->propagating,
                                        'userId' => $userId,
                                    ], ['elementId', 'siteId', 'fieldId', 'layoutElementUid']);
                            }
                        }
                    }
                }

                return true;
            });

            if (! $success) {
                return false;
            }

            $saved = true;
        } finally {
            $element->ruleset->useScenario($originalScenario);
            $saveFailureCallbacks = $this->saveFailureCallbacks[$element] ?? [];

            if ($outerSaveFailureCallbacks !== null) {
                $this->saveFailureCallbacks[$element] = $outerSaveFailureCallbacks;
            } else {
                unset($this->saveFailureCallbacks[$element]);
            }

            if (! $saved) {
                app(ElementStatuses::class)->forgetSave($element);

                foreach ($saveFailureCallbacks as $callback) {
                    try {
                        $callback();
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            }
        }

        $this->cacheInvalidator->flushBeforeFinalEvent();

        event(new ElementSaved($element, $isNewElement));

        $element->markAsClean();
        $this->resetElement($element, $originalFirstSave, $originalIsNewForSite, $originalPropagateAll);

        return true;
    }

    /**
     * Returns a query for the element’s copies in its other sites, whatever their status.
     *
     * Every site shares the `elements` row that stores the archived and trashed states. `archived()` can’t match both
     * states, so it follows this element’s; `trashed(null)` matches either.
     */
    public function otherSiteElements(ElementInterface $element): ElementQueryInterface
    {
        return $element->getLocalizedQuery()
            ->status(null)
            ->archived($element->archived)
            ->trashed(null);
    }

    /**
     * Returns the element’s copy in another site, whatever its status, if it has the given archived state.
     *
     * @see otherSiteElements()
     */
    private function siteElement(ElementInterface $element, int $siteId, bool $archived): ?ElementInterface
    {
        return $this->elements->getElementById($element->id, $element::class, $siteId, [
            'archived' => $archived,
            'trashed' => null,
        ]);
    }

    /**
     * @throws UnsupportedSiteException
     */
    /**
     * @param  array<int, array{siteId:int, siteUid:string, propagate:bool, enabledByDefault:bool}>  $supportedSites
     */
    protected function propagateInternal(
        ElementInterface $element,
        array $supportedSites,
        int $siteId,
        ElementInterface|false|null &$siteElement = null,
        bool $crossSiteValidate = false,
        bool $saveContent = true,
        ?ElementSiteSettings &$siteSettingsRecord = null,
        ?bool $inheritedUpdateSearchIndex = null,
    ): bool {
        if (! isset($supportedSites[$siteId])) {
            throw new UnsupportedSiteException($element, $siteId, 'Attempting to propagate an element to an unsupported site.');
        }

        $siteInfo = $supportedSites[$siteId];

        // Returns the element in another site that has the given translation key for this site, if it exists.
        // (Used to copy translatable values to a new site, see https://github.com/craftcms/cms/issues/6455)
        $otherSiteElements = null;
        $translationSource = function (callable $translationKey) use ($element, $supportedSites, $siteId, &$siteElement, &$otherSiteElements): ?ElementInterface {
            $key = $translationKey($siteElement);
            if ($element->firstSave || $element->propagateAll || $key === $translationKey($element)) {
                return null;
            }
            if ($otherSiteElements === null) {
                $otherSiteIds = array_values(array_diff(array_keys($supportedSites), [$element->siteId, $siteId]));
                if ($otherSiteIds !== []) {
                    // The element’s archived state may not be saved yet, so also check the other one
                    $query = $this->otherSiteElements($element)->siteId($otherSiteIds);
                    $otherSiteElements = $query->all() ?: $query->archived(! $element->archived)->all();
                } else {
                    $otherSiteElements = [];
                }
            }
            foreach ($otherSiteElements as $otherSiteElement) {
                if ($translationKey($otherSiteElement) === $key) {
                    return $otherSiteElement;
                }
            }

            return null;
        };

        if ($siteElement === null && $element->id) {
            // The element’s archived state may not be saved yet, so also check the other one
            $siteElement = $this->siteElement($element, $siteInfo['siteId'], $element->archived)
                ?? $this->siteElement($element, $siteInfo['siteId'], ! $element->archived);
        } elseif (! $siteElement) {
            $siteElement = null;
        }

        if ($siteElement === null) {
            $siteElement = clone $element;
            $siteElement->siteId = $siteInfo['siteId'];
            $siteElement->siteSettingsId = null;
            $siteElement->setEnabledForSite($siteInfo['enabledByDefault']);
            $siteElement->isNewForSite = ! $siteElement->duplicateOf?->getIsRevision();
            $element->newSiteIds[] = $siteInfo['siteId'];
        } elseif ($element->propagateAll) {
            $oldSiteElement = $siteElement;
            $siteElement = clone $element;
            $siteElement->siteId = $oldSiteElement->siteId;
            $siteElement->setEnabledForSite($oldSiteElement->getEnabledForSite());
            $siteElement->uri = $oldSiteElement->uri;
        } else {
            $siteElement->enabled = $element->enabled;
            $siteElement->resaving = $element->resaving;
        }

        $enabledForSite = $element->getEnabledForSite($siteElement->siteId);
        if ($enabledForSite !== null) {
            $siteElement->setEnabledForSite($enabledForSite);
        }

        $siteElement->dateCreated = $element->dateCreated;
        $siteElement->dateUpdated = $element->dateUpdated;

        if (
            $element::hasTitles() &&
            (
                $siteElement->getTitleTranslationKey() === $element->getTitleTranslationKey() ||
                ($element->propagateRequired && empty($siteElement->title))
            )
        ) {
            $siteElement->title = $element->title;
        } elseif (
            $element::hasTitles() &&
            $siteElement->isNewForSite &&
            ($source = $translationSource(fn (ElementInterface $e): string => $e->getTitleTranslationKey()))
        ) {
            $siteElement->title = $source->title;
        }

        if (
            $element->slug !== null &&
            (
                $siteElement->getSlugTranslationKey() === $element->getSlugTranslationKey() ||
                (
                    $element->propagateRequired &&
                    (
                        empty($siteElement->slug) ||
                        (ElementHelper::isTempSlug($siteElement->slug) && $siteElement->title === $element->title)
                    )
                )
            )
        ) {
            $siteElement->slug = $element->slug;
        } elseif (
            $siteElement->isNewForSite &&
            ($source = $translationSource(fn (ElementInterface $e): string => $e->getSlugTranslationKey()))
        ) {
            $siteElement->slug = $source->slug;
        }

        // If the slug is still temporary, base it on the site’s own title
        if ($element->propagateRequired && ElementHelper::isTempSlug($siteElement->slug)) {
            $slug = ElementHelper::generateSlug((string) $siteElement->title, language: $siteElement->getSite()->getLanguage());
            if ($slug !== '') {
                $siteElement->slug = $slug;
            }
        }

        $siteElement->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

        if (
            ($crossSiteValidate || $element->propagateRequired) &&
            $siteElement->enabled &&
            $siteElement->getEnabledForSite()
        ) {
            $siteElement->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        }

        $siteElement->setDirtyAttributes(array_filter($element->getDirtyAttributes(),
            fn (string $attribute): bool => $attribute !== 'title' && $attribute !== 'slug'));

        if ($saveContent) {
            if ($siteElement->isNewForSite) {
                $siteElement->setFieldValues($element->getFieldValues());

                // Translatable fields should get their values from a site that shares the new site’s translation key
                foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    $source = $translationSource(fn (ElementInterface $e) => $field->getTranslationKey($e));
                    if ($source) {
                        $field->propagateValue($source, $siteElement);
                    }
                }
            } else {
                $fieldLayout = $element->getFieldLayout();

                if ($fieldLayout !== null) {
                    foreach ($fieldLayout->getCustomFields() as $field) {
                        if (
                            $element->propagateAll ||
                            (
                                $element->propagateRequired &&
                                $field->layoutElement->required &&
                                $field->isValueEmpty($siteElement->getFieldValue($field->handle), $siteElement)
                            ) ||
                            (
                                $element->isFieldDirty($field->handle) &&
                                $field->getTranslationKey($siteElement) === $field->getTranslationKey($element)
                            )
                        ) {
                            $field->propagateValue($element, $siteElement);
                        }
                    }
                }
            }
        }

        if (
            $element::hasUris() &&
            (
                $siteElement->isNewForSite ||
                in_array('uri', $element->getDirtyAttributes()) ||
                $element->resaving ||
                ElementHelper::containsTempSlug($siteElement->uri)
            )
        ) {
            try {
                $this->elementUris->setElementUri($siteElement);
            } catch (OperationAbortedException) {
                // carry on
            }
        }

        $siteElement->propagating = true;
        $siteElement->propagatingFrom = $element;

        $success = $this->saveInternal(
            $siteElement,
            $crossSiteValidate,
            false,
            null,
            $supportedSites,
            false,
            false,
            $saveContent,
            $siteSettingsRecord,
            $inheritedUpdateSearchIndex,
        );

        if ($success) {
            return true;
        }

        if ($siteElement->errors()->isNotEmpty()) {
            return $this->crossSiteValidationErrors($siteElement, $element);
        }

        $error = 'Couldn’t propagate element to other site due to validation errors:';

        foreach ($siteElement->errors()->all() as $attributeError) {
            $error .= "\n- ".$attributeError;
        }

        Log::error($error);

        throw new Exception('Couldn’t propagate element to other site.');
    }

    private function crossSiteValidationErrors(
        ElementInterface $siteElement,
        ElementInterface $element,
    ): bool {
        $propagateToSite = $this->sites->getSiteById($siteElement->siteId);

        $user = currentUser()?->asElement();
        $message = t('Validation errors for site: “{siteName}”', [
            'siteName' => $propagateToSite?->getName(),
        ]);

        if ($user &&
            $this->sites->isMultiSite() &&
            $user->can("editSite:{$propagateToSite?->uid}") &&
            $siteElement->canSave($user)
        ) {
            $queryParams = Arr::except(request()->query(), 'site');
            $url = Url::url($siteElement->getCpEditUrl(), $queryParams + ['prevalidate' => 1]);
            $message = Html::beginTag('a', [
                'href' => $url,
                'class' => 'cross-site-validate',
                'target' => '_blank',
            ]).
            $message.
            Html::tag('craft-icon', '', [
                'name' => 'external',
                'label' => t('Open in a new tab'),
            ]).
            Html::endTag('a');
        }

        $element->errors()->add('global', $message);

        return false;
    }

    /**
     * @param  array<int, int|string>  $dirtyAttributes
     */
    private function updateModel(
        ElementInterface $element,
        bool $isNewElement,
        bool $forceTouch,
        ?FieldLayout $fieldLayout,
        bool $trackChanges,
        array &$dirtyAttributes,
    ): void {
        if ($element->propagating) {
            return;
        }

        if (! $isNewElement) {
            $elementModel = ElementModel::withTrashed()->find($element->id);

            if (! $elementModel) {
                throw new ElementNotFoundException("No element exists with the ID '$element->id'");
            }
        } else {
            $elementModel = new ElementModel;
            $elementModel->type = $element::class;
        }

        $elementModel->uid = $element->uid;
        $canonicalId = $element->getCanonicalId();
        $elementModel->canonicalId = $canonicalId !== $element->id ? $canonicalId : null;
        $elementModel->draftId = (int) $element->draftId ?: null;
        $elementModel->revisionId = (int) $element->revisionId ?: null;
        $element->fieldLayoutId = $element->fieldLayoutId ?? $fieldLayout->id ?? 0 ?: null;
        $elementModel->fieldLayoutId = $element->fieldLayoutId;
        $elementModel->enabled = (bool) $element->enabled;
        $elementModel->archived = (bool) $element->archived;
        $elementModel->dateLastMerged = Query::prepareDateForDb($element->dateLastMerged);
        $elementModel->dateDeleted = Query::prepareDateForDb($element->dateDeleted);

        $now = Query::prepareDateForDb(now());

        // Element timestamps are stored in UTC (see Query::prepareDateForDb(), and the naked
        // `dateTime` columns the install migration creates), but Eloquent formats and re-parses
        // date attributes in PHP’s default timezone — which Cms::setDefaultTimezone() sets to the
        // system timezone. Letting its automatic timestamps manage these columns would write local
        // time into a UTC column, so set them ourselves.
        $elementModel->timestamps = false;

        if ($isNewElement) {
            $elementModel->dateCreated = isset($element->dateCreated)
                ? Query::prepareDateForDb($element->dateCreated)
                : $now;
            $elementModel->dateUpdated = isset($element->dateUpdated)
                ? Query::prepareDateForDb($element->dateUpdated)
                : $now;
        } elseif (! $element->resaving || $forceTouch) {
            $elementModel->dateUpdated = $now;
        }

        if ($trackChanges) {
            array_push($dirtyAttributes, ...array_keys(Arr::only($elementModel->getDirty(), [
                'fieldLayoutId',
                'enabled',
                'archived',
            ])));
        }

        $elementModel->save();

        // Read the timestamps back as they were stored, so DateTimeHelper::toDateTime() applies its
        // UTC assumption to the raw string. Going through the model’s date attributes would instead
        // hand it a Carbon that Eloquent already re-parsed in the system timezone, which is what
        // made a freshly saved element report a different instant than the same element loaded back
        // out of the database.
        $dateCreated = DateTimeHelper::toDateTime($elementModel->getRawOriginal('dateCreated'));

        if ($dateCreated === false) {
            throw new Exception('There was a problem calculating dateCreated.');
        }

        $dateUpdated = DateTimeHelper::toDateTime($elementModel->getRawOriginal('dateUpdated'));

        if ($dateUpdated === false) {
            throw new Exception('There was a problem calculating dateUpdated.');
        }

        $element->dateCreated = $dateCreated;
        $element->dateUpdated = $dateUpdated;

        // This save could land in the same second as a nested element save that touched this element,
        // so the new timestamp isn’t that user’s change. Forget it before the transaction commits, so
        // activity checks never see the timestamp attributed to them. (Resaves that keep the timestamp
        // leave it alone.)
        if (! $isNewElement && (! $element->resaving || $forceTouch)) {
            Cache::forget($this->ownerTouchKey($element->id, $dateUpdated->getTimestamp()));
        }

        if ($isNewElement) {
            $element->id = $elementModel->id;

            if ($element->tempId && $element->uri) {
                $element->uri = str_replace($element->tempId, (string) $element->id, $element->uri);
                $element->tempId = null;
            }

            $element->afterAssignedId();
        }
    }

    /**
     * Updates the `dateUpdated` timestamp of a nested element’s owner, and its owner’s owner, and so on up
     * the ownership chain, so that anything checking an ancestor’s `dateUpdated` to determine whether it’s
     * changed (e.g. revision creation deciding whether a new revision needs to be created) will notice
     * that it has, even though the ancestor itself wasn’t directly modified.
     *
     * @param  NestedElementInterface  $element  The (canonical) nested element that was just saved
     *
     * @see https://github.com/craftcms/cms/issues/19594
     */
    private function touchOwners(NestedElementInterface $element): void
    {
        $date = $element->dateUpdated ?? now();
        $timestamp = Query::prepareDateForDb($date);
        $userId = currentUser()?->getCraftUserId();
        $owner = $element->getOwner();

        while ($owner !== null) {
            // An owner that hasn't been saved yet (e.g. a new Commerce cart that a nested
            // address was just copied onto) has no `elements` row to touch. Skip it, but
            // keep walking up the chain in case a saved ancestor still needs touching.
            if ($owner->id) {
                // Record who made the change before it becomes visible to activity checks
                $key = $this->ownerTouchKey($owner->id, $date->getTimestamp());
                if ($userId) {
                    // Keep it long enough to outlast an editor left open in a background tab, which stops polling
                    Cache::put($key, $userId, 86400);
                } else {
                    Cache::forget($key);
                }

                DB::table(Table::ELEMENTS)
                    ->where('id', $owner->id)
                    ->update(['dateUpdated' => $timestamp]);
            }

            if (! $owner instanceof NestedElementInterface) {
                return;
            }

            $owner = $owner->getOwner();
        }
    }

    /**
     * Returns the cache key that records which user bumped an owner’s `dateUpdated` timestamp via
     * [[touchOwners()]], so element editors don’t report the user’s own nested element saves as someone
     * else’s changes.
     */
    private function ownerTouchKey(int $ownerId, int $timestamp): string
    {
        return "ownerTouch:$ownerId:$timestamp";
    }

    /**
     * Returns whether an element’s current `dateUpdated` timestamp came from the given user saving one of
     * its nested elements.
     *
     * @internal
     */
    public function isTouchedByUser(ElementInterface $element, int $userId): bool
    {
        if (! $element->id || ! $element->dateUpdated) {
            return false;
        }

        // Some cache stores return integers as strings
        $touchedBy = Cache::get($this->ownerTouchKey($element->id, $element->dateUpdated->getTimestamp()));

        return $touchedBy !== null && (int) $touchedBy === $userId;
    }

    /**
     * @param  string[]  $searchableDirtyFields
     */
    private function updateElementSearchIndex(
        ElementInterface $element,
        array $searchableDirtyFields,
        bool $propagate,
        ?bool $updateForOwner = null,
    ): void {
        if ($element->updateSearchIndexImmediately ?? app()->runningInConsole()) {
            $this->search->indexElementAttributes($element, $searchableDirtyFields);
        } else {
            $this->search->queueIndexElement($element, $searchableDirtyFields);
        }

        $updateForOwner = (
            $element instanceof NestedElementInterface &&
            ($field = $element->getField()) &&
            $field->searchable &&
            ($updateForOwner ??
                $element->getIsCanonical() &&
                isset($element->fieldId) &&
                isset($element->updateSearchIndexForOwner) &&
                $element->updateSearchIndexForOwner
            )
        );

        if ($updateForOwner) {
            /** @var NestedElementInterface $element */
            $owner = $element->getOwner();
            if ($owner) {
                $this->updateElementSearchIndex($owner, [$field->handle], $propagate, true);
                $this->elementCaches->invalidateForElement($owner);
            }
        }
    }

    private function resetElement(
        ElementInterface $element,
        bool $originalFirstSave,
        bool $originalIsNewForSite,
        bool $originalPropagateAll,
    ): void {
        $element->firstSave = $originalFirstSave;
        $element->isNewForSite = $originalIsNewForSite;
        $element->propagateAll = $originalPropagateAll;
    }
}
