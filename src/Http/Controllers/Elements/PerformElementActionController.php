<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Elements;

use CraftCms\Cms\Activity\OperationTypes\ElementActionOperation;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Element\Actions\Duplicate;
use CraftCms\Cms\Element\Contracts\ElementActionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\CurrentElementIndex;
use CraftCms\Cms\Element\ElementActions;
use CraftCms\Cms\Element\ElementIndexes;
use CraftCms\Cms\Element\ElementIndexSourceSettings;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Jobs\PerformElementAction;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Http\EmbeddedNestedElementScope;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\Resources\ElementIndexResource;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\ViewModels\EmbeddedIndexViewModel;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Translation\I18N as TranslationI18N;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class PerformElementActionController
{
    use RespondsWithFlash;

    public function __construct(
        private readonly ElementActions $elementActions,
        private readonly Elements $elements,
        private readonly ElementIndexes $elementIndexes,
        private readonly ElementSources $elementSources,
        private readonly TranslationI18N $i18N,
    ) {}

    public function __invoke(
        ElementIndexRequest $request,
        CurrentElementIndex $currentElementIndex,
        RequestedSite $requestedSite,
    ): SymfonyResponse {
        $validated = $request->validate([
            'elementAction' => ['required', 'string'],
            'elementIds' => ['required_without:selectAll', 'array'],
            'selectAll' => ['boolean'],
            'exceptIds' => ['array'],
        ]);

        /** @var class-string<ElementInterface> $elementType */
        $elementType = $request->elementType();
        $actionClass = $validated['elementAction'];
        $elementIds = $validated['elementIds'] ?? [];
        $context = $request->context();
        $embedded = $context === ElementSources::CONTEXT_EMBEDDED_INDEX;
        $nestedElementScope = $embedded ? $request->embeddedIndexScope() : null;
        $nested = $nestedElementScope instanceof EmbeddedNestedElementScope;
        // Every element the index lists, other than any deselected since
        $selectAll = ! $embedded && $request->boolean('selectAll');

        if ($nested) {
            $nestedSource = $nestedElementScope->indexSource($elementType);
            [$sourceKey, $source] = [$nestedSource::NESTED_KEY, $nestedSource->source];
            $owner = $nestedElementScope->owner();
            // The scope keeps request criteria out, so the status menu's
            // Drafts and Trashed come from its value alone.
            $statusSelection = $this->elementIndexes->statusSelection($elementType, $request->input('criteria.status'));
            $elementQuery = $this->elementIndexes->buildQueryState(
                elementType: $elementType,
                source: $source,
                baseCriteria: $nestedSource->criteria,
                criteria: $this->elementIndexes->statusSelectionCriteria($statusSelection),
            )['query'];
        } elseif ($embedded) {
            $sourceKey = ElementIndexSourceSettings::NESTED_KEY;
            $elementQuery = EmbeddedIndexViewModel::actionQuery($request);
        } else {
            [$sourceKey, $source] = $this->elementIndexes->resolveSource(
                $elementType,
                $request->input('source'),
                $context,
            );
            $queryState = $this->elementIndexes->buildQueryState(
                elementType: $elementType,
                source: $source,
                condition: $request->condition(),
                baseCriteria: [
                    ...$this->elementIndexes->baseCriteria($elementType),
                    ...($source['criteria'] ?? []),
                    ...$request->baseCriteria(),
                ],
                criteria: $request->criteria(),
                filterConditionConfig: $request->filterConditionConfig(),
                collapsedElementIds: $request->collapsedElementIds(),
            );
            $elementQuery = $queryState['query'];
        }

        $currentElementIndex->activate($elementQuery);

        $actions = null;

        if ($request->isAdministrative($context) && isset($sourceKey)) {
            $resolveActions = fn (): array => $this->elementActions->availableActions($elementType, $sourceKey, $elementQuery);
            $listedSite = $embedded && is_numeric($elementQuery->siteId)
                ? Sites::getSiteById((int) $elementQuery->siteId, true)
                : null;
            $actions = $listedSite !== null
                ? $requestedSite->using($listedSite, $resolveActions)
                : $resolveActions();
        }

        $action = $this->elementActions->resolveAction($actions ?? [], $actionClass);
        abort_if($action === null, 400, 'Element action is not supported by the element type');

        foreach ($action->settingsAttributes() as $paramName) {
            $paramValue = $request->input($paramName);

            if ($paramValue !== null) {
                $action->{$paramName} = $paramValue;
            }
        }

        if ($nested) {
            $selectedElements = $nestedElementScope->selectedElements($elementIds, ! $action->isDownload(), $statusSelection['trashed']);
        }

        $actionQuery = (clone $elementQuery)
            ->offset(0)
            ->limit(null)
            ->reorder()
            ->positionedAfter(null)
            ->positionedBefore(null);

        if ($selectAll) {
            if ($exceptIds = $validated['exceptIds'] ?? []) {
                $actionQuery->whereNotIn('elements.id', $exceptIds);
            }
        } elseif ($embedded && ! $nested) {
            // Narrows the index's own criteria, which can include IDs, rather than replacing them.
            // Clearing the status only drops the listing's status filter; the index's own criteria still apply.
            $actionQuery->whereIn('elements.id', $elementIds)->status(null);
        } else {
            $actionQuery->id($elementIds)->status(null);
        }

        $count = $selectAll ? (clone $actionQuery)->count() : count($elementIds);
        $operation = ElementActionOperation::for($action, $elementType, $count);

        if ($count > ElementActions::SYNC_LIMIT) {
            abort_if(! $action->supportsQueue(), 400, t('{action} can only be performed on up to {limit, number} elements at a time.', [
                'action' => $action->getTriggerLabel(),
                'limit' => ElementActions::SYNC_LIMIT,
            ]));

            if (! $embedded) {
                return $operation->scope(fn (): SymfonyResponse => $this->queueAction($request, $action, $elementType, $actionQuery));
            }
        }

        if ($nested && ! $action->isDownload()) {
            DB::beginTransaction();

            try {
                $positionsByElementId = [];

                if ($action instanceof Duplicate) {
                    $action->setNestedOwner($owner);
                    $preparedElements = $selectedElements;

                    // Duplicates go right after their sources, for nested elements that have an order.
                    if ($nestedElementScope->canReorder()) {
                        $orderedElementIds = (clone $elementQuery)
                            ->offset(0)
                            ->limit(null)
                            ->orderBy('sortOrder')
                            ->status(null)
                            ->ids();
                        $positionsByElementId = array_flip(array_map(intval(...), $orderedElementIds));
                    }
                } elseif ($statusSelection['trashed']) {
                    // Trashed elements are restored or deleted as they are,
                    // rather than copied over to the owner first.
                    $preparedElements = $selectedElements;
                } else {
                    $preparedElements = $selectedElements
                        ->map(fn (NestedElementInterface $element): NestedElementInterface => NestedElementManager::prepareElementForOwner($element, $owner));
                }
                $elementIds = $preparedElements->pluck('id')->all();

                $result = $operation->scope(fn (): array => $this->elementActions->invoke(
                    action: $action,
                    query: $actionQuery->id($elementIds),
                ));

                if ($result['success'] && $action instanceof Duplicate) {
                    $duplicateIds = $action->duplicateIdsBySourceId();

                    $preparedElements
                        ->sortByDesc(fn (NestedElementInterface $element): int => $positionsByElementId[$element->id] ?? -1)
                        ->each(function (NestedElementInterface $element) use ($duplicateIds, $owner, $elementQuery, $positionsByElementId): void {
                            $duplicateId = $duplicateIds[$element->id] ?? null;
                            $position = $positionsByElementId[$element->id] ?? null;

                            if ($duplicateId === null || $position === null) {
                                return;
                            }

                            $this->elements->reorderNestedElements(
                                $owner,
                                $elementQuery,
                                [$duplicateId],
                                $position + 1,
                            );
                        });
                }

                if (! $result['valid'] || ! $result['success']) {
                    DB::rollBack();
                } else {
                    DB::commit();
                }
            } catch (\Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        } else {
            $result = $operation->scope(fn (): array => $this->elementActions->invoke($action, $actionQuery));
        }

        abort_if(! $result['valid'], 400, 'Element action params did not validate');

        if ($action->isDownload()) {
            return $action->getResponse() ?? abort(500, 'Download element actions must provide a response');
        }

        if (! $result['success']) {
            return $this->asFailure($result['message']);
        }

        // A JSON request's body carries the action's own settings, which can
        // include a plain `successMessage`, so it skips asSuccess()'s signed
        // message override.
        if ($embedded) {
            return $request->expectsJson()
                ? $this->asJsonSuccess($result['message'])
                : $this->asSuccess($result['message']);
        }

        $data = $this->indexData($request, $elementType, $context);

        return $request->expectsJson()
            ? $this->asJsonSuccess($result['message'], $data, $this->actionRedirect($action))
            : $this->asSuccess($result['message'], $data, $this->actionRedirect($action));
    }

    /**
     * Performs the action from a queue job, for more elements than a request
     * should take on.
     *
     * @param  class-string<ElementInterface>  $elementType
     */
    private function queueAction(
        ElementIndexRequest $request,
        ElementActionInterface $action,
        string $elementType,
        ElementQueryInterface $actionQuery,
    ): SymfonyResponse {
        abort_if(! $action->validate(), 400, 'Element action params did not validate');

        $elementIds = array_map(intval(...), (clone $actionQuery)->ids());
        $label = $action->getTriggerLabel();

        dispatch(new PerformElementAction(
            elementType: $elementType,
            action: ['type' => $action::class, ...$action->getSettings()],
            elementIds: $elementIds,
            criteria: $this->jobCriteria($actionQuery),
            userId: (int) craftAuth()->id(),
            description: $this->i18N->prep('{action} ({count, number} {type})', [
                'action' => $label,
                'count' => count($elementIds),
                'type' => $elementType::pluralLowerDisplayName(),
            ]),
        ));

        $message = t('{action} will run in the background for {count, number} {type}.', [
            'action' => $label,
            'count' => count($elementIds),
            'type' => $elementType::pluralLowerDisplayName(),
        ]);
        $data = [...$this->indexData($request, $elementType, $request->context()), 'queued' => true];

        return $request->expectsJson()
            ? $this->asJsonSuccess($message, $data)
            : $this->asSuccess($message, $data);
    }

    /**
     * The criteria a queue job needs to find the action's elements again by
     * their IDs, such as their site, or whether they're drafts or trashed.
     * Filters and ordering are left behind, since the IDs already reflect them.
     *
     * @return array<string, mixed>
     */
    private function jobCriteria(ElementQueryInterface $query): array
    {
        $isPlain = function (mixed $value) use (&$isPlain): bool {
            return is_array($value)
                ? array_all($value, $isPlain)
                : $value === null || is_scalar($value);
        };

        return array_filter(
            Arr::except($query->getCriteria(), ['id', 'limit', 'offset', 'orderBy', 'search', 'fixedOrder', 'inReverse']),
            $isPlain,
        );
    }

    /**
     * The index data an action's response carries, so the index can refresh
     * its sources' badge counts.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @return array<string, mixed>
     */
    private function indexData(ElementIndexRequest $request, string $elementType, string $context): array
    {
        $responseData = new ElementIndexResource()->toArray($request);
        $formatter = $this->i18N->getFormatter();

        foreach ($this->elementSources->getSources($elementType, $context) as $source) {
            if (! isset($source['key'])) {
                continue;
            }

            $responseData['badgeCounts'][$source['key']] = isset($source['badgeCount'])
                ? $formatter->asDecimal($source['badgeCount'], 0)
                : null;
        }

        return $responseData;
    }

    /**
     * Where an action that sends the user elsewhere set its response to
     * redirect to.
     */
    private function actionRedirect(ElementActionInterface $action): ?string
    {
        $response = $action->getResponse();

        return $response?->isRedirect() ? $response->headers->get('Location') : null;
    }
}
