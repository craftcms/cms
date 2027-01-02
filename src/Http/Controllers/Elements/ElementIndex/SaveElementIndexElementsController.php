<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Elements\ElementIndex;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Http\EmbeddedNestedElementScope;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\ViewModels\EmbeddedIndexViewModel;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\currentUserElement;

/**
 * @since 6.0.0
 */
class SaveElementIndexElementsController
{
    private ElementIndexRequest $request;

    use RespondsWithFlash;

    public function __construct(
        private Elements $elements,
    ) {}

    public function __invoke(ElementIndexRequest $request): Response
    {
        $this->request = $request;

        $elementType = $this->request->elementType();

        $this->request->validate([
            'siteId' => ['required', 'integer', 'min:1'],
            'namespace' => ['required', 'string'],
            $namespace = $this->request->input('namespace') => ['required', 'array'],
        ]);

        $data = $this->request->array($namespace);

        // Elements are identified by their data keys, so their IDs can't be posted too
        foreach ($data as $elementData) {
            if (is_array($elementData) && Arr::hasAny($elementData, ['id', 'uid', 'canonicalId'])) {
                abort(400, 'Changing an element’s ID is not allowed.');
            }
        }

        $originalIds = $this->elementIds($data);
        $embeddedScope = $request->context() === ElementSources::CONTEXT_EMBEDDED_INDEX ? $request->embeddedIndexScope() : null;
        $embedded = $embeddedScope instanceof EmbeddedNestedElementScope;

        if ($embedded) {
            DB::beginTransaction();
        }

        try {
            if ($embedded) {
                $nestedElementScope = $embeddedScope;
                $owner = $nestedElementScope->owner();
                $preparedByOriginalId = $nestedElementScope->selectedElements($originalIds)
                    ->mapWithKeys(fn ($element): array => [
                        $element->id => $element->getIsDraft() && $element->getIsDerivative()
                            ? $element
                            : NestedElementManager::prepareElementForOwner($element, $owner),
                    ]);
                $elements = collect($originalIds)->map(fn (int $id): NestedElementInterface => $preparedByOriginalId[$id]);
            } elseif ($embeddedScope !== null) {
                // Clearing the status and drafts params only drops the listing's filters; the index's own criteria still apply
                $scopedElements = fn (array $ids): Collection => EmbeddedIndexViewModel::editableQuery($request)
                    ->whereIn('elements.id', $ids)
                    ->status(null)
                    ->drafts(null)
                    ->provisionalDrafts(null)
                    ->offset(0)
                    ->limit(null)
                    ->get();
                $elements = $scopedElements($originalIds);

                // A row with the current user's provisional draft posts the draft's ID, so a draft outside the scope
                // is saved if its canonical element is within it
                $draftIds = array_diff($this->provisionalDraftIds($elementType, $originalIds), $elements->pluck('id')->all());
                if ($draftIds !== []) {
                    $canonicalElements = $scopedElements(array_keys($draftIds))->all();
                    $elements = $elements->concat(app(Drafts::class)->withProvisionalDrafts($canonicalElements))->values();
                }
            } else {
                $elements = $this->getElements(
                    elementType: $elementType,
                    siteId: $this->request->integer('siteId'),
                    data: $data,
                );
            }

            if ($elements->isEmpty()) {
                throw ValidationException::withMessages([
                    $namespace => 'No valid element IDs provided.',
                ]);
            }

            // (A draft that shares a nested element can't authorize adding it to, or changing it in, a live owner.)
            foreach ($elements as $element) {
                Gate::authorize('saveWithOwners', $element);
            }

            // An ownerless embedded index loads its elements in the index's order, by the IDs they were posted under
            $guardedIds = match (true) {
                $embedded => $originalIds,
                $embeddedScope !== null => $elements->pluck('id')->all(),
                default => null,
            };
            $errors = $this->validateElements($elements, $namespace, $data, $guardedIds);

            if ($errors !== []) {
                if ($embedded) {
                    DB::rollBack();
                }

                return new JsonResponse([
                    'errors' => $errors,
                ]);
            }

            $saveElements = function () use ($elements, $guardedIds): void {
                foreach ($elements as $index => $element) {
                    if (! $this->elements->saveElement($element)) {
                        // Saving validates attributes that weren't posted, such as stored dates
                        if ($element->errors()->isNotEmpty()) {
                            throw new HttpResponseException(new JsonResponse([
                                'errors' => [$this->errorKey($element, $index, $guardedIds) => $element->errors()->getMessages()],
                            ]));
                        }

                        Log::error("Couldn’t save element {$element->id}: ".implode(', ', $element->getFirstErrors()));
                        abort(500, "Couldn’t save element {$element->id}");
                    }
                }
            };

            if ($embedded) {
                $saveElements();
                DB::commit();
            } else {
                DB::transaction($saveElements);
            }
        } catch (\Throwable $exception) {
            if ($embedded && DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }

        return $this->asSuccess();
    }

    /**
     * @param  array<string, array<string, mixed>>  $data
     * @return list<int>
     */
    private function elementIds(array $data): array
    {
        return array_map(
            fn (string $key): int => (int) Str::chopStart($key, 'element-'),
            array_keys($data),
        );
    }

    /**
     * Returns the IDs of the current user's provisional drafts among the given element IDs, indexed by their canonical IDs.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  list<int>  $elementIds
     * @return array<int, int>
     */
    private function provisionalDraftIds(string $elementType, array $elementIds): array
    {
        $user = currentUserElement();

        if (! $user) {
            return [];
        }

        return $elementType::find()
            ->id($elementIds)
            ->provisionalDrafts()
            ->draftCreator($user)
            ->siteId('*')
            ->unique()
            ->status(null)
            ->get()
            ->mapWithKeys(fn (ElementInterface $draft): array => [$draft->getCanonicalId() => $draft->id])
            ->all();
    }

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @param  array<string, array<string, mixed>>  $data
     * @return Collection<int, ElementInterface>
     */
    private function getElements(string $elementType, int $siteId, array $data): Collection
    {
        $elementIds = $this->elementIds($data);

        return $elementType::find()
            ->id($elementIds)
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->siteId($siteId)
            ->get();
    }

    /**
     * @param  Collection<int, ElementInterface>  $elements
     * @param  array<string, array<string, mixed>>  $data
     * @param  list<int>|null  $originalIds
     * @return array<int, array<string, array<int, string>>>
     */
    private function validateElements(Collection $elements, string $namespace, array $data, ?array $originalIds): array
    {
        $errors = [];

        foreach ($elements as $index => $element) {
            $postedElementKey = 'element-'.($originalIds[$index] ?? $element->id);
            $attributes = Arr::except($data[$postedElementKey] ?? [], 'fields');

            if ($originalIds !== null) {
                $attributes = Arr::only($attributes, $element->safeAttributes());
                $attributes = Arr::except($attributes, [
                    'fieldId',
                    'ownerId',
                    'primaryOwnerId',
                ]);
            }

            if ($element instanceof User) {
                $attributes = Arr::except($attributes, User::SENSITIVE_ATTRIBUTES);
            }

            if (! empty($attributes)) {
                $element->ruleset->withScenario(
                    ElementRules::SCENARIO_LIVE,
                    fn () => $element->setAttributesFromRequest($attributes),
                );
            }

            $element->setFieldValuesFromRequest("$namespace.$postedElementKey.fields");

            // Check again in case the request changed something authorization depends on, such as the owner
            Gate::authorize('saveWithOwners', $element);

            if ($element->getIsUnpublishedDraft()) {
                $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
            } elseif ($element->enabled && $element->getEnabledForSite()) {
                $element->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
            }

            $names = array_merge(
                array_keys($attributes),
                array_map(
                    fn (string $handle): string => "field:$handle",
                    array_keys($data[$postedElementKey]['fields'] ?? []),
                ),
            );

            if (! $element->validate($names)) {
                $errors[$this->errorKey($element, $index, $originalIds)] = $element->errors()->getMessages();
            }
        }

        return $errors;
    }

    /**
     * Returns the ID of the index row that shows an element. A provisional draft's row is its canonical element's,
     * as in the table view's `data-id`; other drafts have their own rows.
     *
     * @param  list<int>|null  $originalIds
     */
    private function errorKey(ElementInterface $element, int $index, ?array $originalIds): int
    {
        return $element->isProvisionalDraft ? $element->getCanonicalId() : ($originalIds[$index] ?? $element->id);
    }
}
