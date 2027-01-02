<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Eloquent\EloquentElement;
use CraftCms\Cms\Element\Eloquent\EloquentElementQuery;
use CraftCms\Cms\Element\Eloquent\EloquentElements;
use CraftCms\Cms\Element\Eloquent\ModelLinks;
use CraftCms\Cms\Element\Eloquent\ModelTrashBehavior;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * Brings elements back in step with their model rows after writes that fired no model events.
 *
 * Creates elements for rows that don't have one — rows written before their element type was
 * registered, or whose element couldn't be saved along with them. Trashes or restores elements
 * whose rows were soft-deleted or restored by a query builder, and deletes elements whose rows are gone.
 *
 * @since 6.0.0
 */
class SyncEloquentElementsCommand extends Command
{
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:eloquent-elements:sync
        {type? : The handle of the element type to sync, such as `customer`. Defaults to every registered type.}
    ';

    #[Override]
    protected $description = 'Creates elements for rows of registered Eloquent models that don’t have one, trashes or restores elements whose rows were soft-deleted or restored, and deletes elements whose rows are gone.';

    public function handle(EloquentElements $eloquentElements, ModelLinks $links, Elements $elements): int
    {
        $handle = $this->argument('type');
        $elementTypes = array_filter(
            $eloquentElements->types(),
            fn (string $elementType): bool => $handle === null || $elementType::refHandle() === $handle,
        );

        if ($elementTypes === []) {
            $this->components->error($handle === null ? 'No Eloquent element types are registered.' : "No Eloquent element type has the handle “{$handle}”.");

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($elementTypes as $elementType) {
            $created = 0;
            $trashed = 0;
            $restored = 0;

            // Read from the write connection, since these reads drive trash and restore writes that a lagging replica would get wrong
            $elementType::newModel()->newQueryWithoutScopes()->useWritePdo()->chunkById(100, function (Collection $models) use ($elementType, $links, $elements, &$created, &$trashed, &$restored, &$failed): void {
                $elementIds = $links->elementIds($models->first(), $models->modelKeys());
                $trashedElementIds = array_flip(DB::table(Table::ELEMENTS)->useWritePdo()->whereIn('id', $elementIds)->whereNotNull('dateDeleted')->pluck('id')->all());

                foreach ($models as $model) {
                    $elementId = $elementIds[(string) $model->getKey()] ?? null;
                    $modelTrashed = method_exists($model, 'trashed') && $model->trashed();

                    if ($elementId === null) {
                        if ($modelTrashed) {
                            continue;
                        }

                        if (EloquentElement::syncing($model, fn (): bool => $elements->saveElement($elementType::fromModel($model), runValidation: false))) {
                            $created++;
                        } else {
                            $failed++;
                            $this->components->warn(sprintf('Couldn’t create an element for %s %s.', class_basename($model), $model->getKey()));
                        }

                        continue;
                    }

                    $elementTrashed = isset($trashedElementIds[$elementId]);

                    // A model soft-deleted or restored without events, by a query builder. Kept models stay live
                    // while their element is in the trash, so only elements that soft-delete their model are restored.
                    if ($modelTrashed && ! $elementTrashed) {
                        if (EloquentElement::syncing($model, fn (): bool => $elements->deleteElement($elementType::fromModel($model)))) {
                            $trashed++;
                        } else {
                            $failed++;
                            $this->components->warn(sprintf('Couldn’t trash %s %d, whose model was soft-deleted.', $elementType::lowerDisplayName(), $elementId));
                        }
                    } elseif (! $modelTrashed && $elementTrashed && $elementType::trashBehavior() === ModelTrashBehavior::SoftDelete) {
                        if (EloquentElement::syncing($model, fn (): bool => $elements->restoreElement($elementType::fromModel($model)))) {
                            $restored++;
                        } else {
                            $failed++;
                            $this->components->warn(sprintf('Couldn’t restore %s %d, whose model was restored.', $elementType::lowerDisplayName(), $elementId));
                        }
                    }
                }
            });

            $this->components->info(sprintf('Created %d %s.', $created, $created === 1 ? $elementType::lowerDisplayName() : $elementType::pluralLowerDisplayName()));

            if ($trashed > 0) {
                $this->components->info(sprintf('Trashed %d %s whose models were soft-deleted.', $trashed, $trashed === 1 ? $elementType::lowerDisplayName() : $elementType::pluralLowerDisplayName()));
            }

            if ($restored > 0) {
                $this->components->info(sprintf('Restored %d %s whose models were restored.', $restored, $restored === 1 ? $elementType::lowerDisplayName() : $elementType::pluralLowerDisplayName()));
            }

            $deleted = 0;

            foreach (array_chunk($links->orphanedElementIds($elementType::newModel()), 100) as $elementIds) {
                $orphans = new EloquentElementQuery($elementType, modelScopes: false)
                    ->id($elementIds)
                    ->status([$elementType::STATUS_ENABLED, $elementType::STATUS_DISABLED, $elementType::STATUS_ARCHIVED])
                    ->trashed(null)
                    ->all();

                foreach ($orphans as $element) {
                    $model = $element->getModel();

                    // The row came back since it was found missing. Checked on the write connection, which a read replica may lag behind.
                    if ($model->exists || $links->linkedRowExists($elementType::newModel(), $element->id)) {
                        continue;
                    }

                    // Without its row, deleting the element must not delete a model that takes its key meanwhile
                    if (EloquentElement::syncing($model, fn (): bool => $elements->deleteElement($element, hardDelete: true))) {
                        $deleted++;
                    } else {
                        $failed++;
                        $this->components->warn(sprintf('Couldn’t delete %s %d, whose model row is gone.', $elementType::lowerDisplayName(), $element->id));
                    }
                }
            }

            if ($deleted > 0) {
                $this->components->info(sprintf('Deleted %d %s whose model rows are gone.', $deleted, $deleted === 1 ? $elementType::lowerDisplayName() : $elementType::pluralLowerDisplayName()));
            }
        }

        if ($failed > 0) {
            $this->components->error(sprintf('%d %s couldn’t be synced.', $failed, $failed === 1 ? 'element' : 'elements'));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
