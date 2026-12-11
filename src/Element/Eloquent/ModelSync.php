<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Eloquent;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use RuntimeException;
use WeakMap;

/**
 * Keeps {@see EloquentElement}s in step with writes the app makes to their models, without the models opting in.
 *
 * Saving a model creates or saves its element, following a change to its key. Soft-deleting or restoring it
 * trashes or restores the element, and deleting it for good hard-deletes the element. Creating a row whose key
 * is still linked to the element of a row deleted without events hard-deletes that element, so the new row gets its own.
 *
 * @since 6.0.0
 */
#[Singleton]
class ModelSync
{
    /** @var array<class-string<Model>, class-string<EloquentElement<covariant Model>>> */
    private array $observed = [];

    /** @var WeakMap<Model, int> The highest element ID when each model being inserted started its insert */
    private WeakMap $lastElementIds;

    public function __construct()
    {
        $this->lastElementIds = new WeakMap;
    }

    /** @param class-string<EloquentElement<covariant Model>> $elementType */
    public function observe(string $elementType): void
    {
        $modelClass = $elementType::modelClass();

        if (isset($this->observed[$modelClass])) {
            if ($this->observed[$modelClass] !== $elementType) {
                throw new InvalidArgumentException("$modelClass is already represented by {$this->observed[$modelClass]}.");
            }

            return;
        }

        if ($elementType::trashBehavior() === ModelTrashBehavior::SoftDelete && ! $elementType::modelSoftDeletes()) {
            throw new InvalidArgumentException("$elementType soft-deletes its model on trash, but $modelClass doesn’t use SoftDeletes.");
        }

        $this->observed[$modelClass] = $elementType;

        // Elements created from here on, such as by the app's own `created` listeners, belong to the new row
        Event::listen("eloquent.creating: $modelClass", function (Model $model): void {
            // From the write connection, so a lagging replica can't report an older element as created during the insert
            $this->lastElementIds[$model] = (int) DB::table(Table::ELEMENTS)->useWritePdo()->max('id');
        });

        // A row that was just inserted can't have an element from before its insert, so a link to its key was left
        // by a deleted row that fired no events. Its element would otherwise be taken over by this unrelated row.
        // This runs for rows an element inserts too, which link themselves only after this.
        Event::listen("eloquent.created: $modelClass", function (Model $model) use ($elementType): void {
            $lastElementId = $this->lastElementIds[$model] ?? null;
            unset($this->lastElementIds[$model]);

            if (! $staleElement = $this->elementFor($elementType, $model)) {
                return;
            }

            if ($lastElementId !== null && $staleElement->id > $lastElementId) {
                return;
            }

            // Failing the save lets an enclosing transaction roll back the row, rather than it adopting the stale element
            if (! EloquentElement::syncing($model, fn () => Elements::deleteElement($staleElement, hardDelete: true))) {
                throw new RuntimeException(sprintf('The %s linked to %s %s couldn’t be deleted for the new row.', $elementType::lowerDisplayName(), class_basename($model), $model->getKey()));
            }
        });

        // `saved` follows creates, updates, and touches from related models, but not an instance's increment() or decrement()
        Event::listen("eloquent.saved: $modelClass", function (Model $model) use ($elementType): void {
            if (EloquentElement::isSyncing($model)) {
                return;
            }

            // A save from the model's own `created` event has no original key yet
            if ($model->wasChanged($model->getKeyName()) && ($originalKey = $model->getOriginal($model->getKeyName())) !== null) {
                app(ModelLinks::class)->rekey($model, $originalKey);
            }

            EloquentElement::syncing($model, fn () => Elements::saveElement($elementType::fromModel($model), runValidation: false));
        });

        Event::listen("eloquent.deleted: $modelClass", function (Model $model) use ($elementType): void {
            if (EloquentElement::isSyncing($model) || ! $element = $this->elementFor($elementType, $model)) {
                return;
            }

            $softDeleted = method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting();

            if (! $softDeleted || ! $element->trashed) {
                EloquentElement::syncing($model, fn () => Elements::deleteElement($element, hardDelete: ! $softDeleted));
            }
        });

        Event::listen("eloquent.restored: $modelClass", function (Model $model) use ($elementType): void {
            if (EloquentElement::isSyncing($model) || ! $element = $this->elementFor($elementType, $model)) {
                return;
            }

            if ($element->trashed) {
                EloquentElement::syncing($model, fn () => Elements::restoreElement($element));
            }
        });
    }

    /**
     * The model's element, holding the very model instance being synced, so the element's own hooks recognize it.
     *
     * @param  class-string<EloquentElement<covariant Model>>  $elementType
     * @return EloquentElement<covariant Model>|null
     */
    private function elementFor(string $elementType, Model $model): ?EloquentElement
    {
        return app(ModelLinks::class)->elementId($model) === null ? null : $elementType::fromModel($model);
    }
}
