<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Element\Queries\Concerns\Category;

use CraftCms\Yii2Adapter\Database\DeprecatedTable;
use CraftCms\Yii2Adapter\Element\Queries\CategoryQuery;
use Illuminate\Database\Query\Builder;

/**
 * @internal
 */
trait QueriesRef
{
    /**
     * @var mixed The reference code(s) used to identify the element(s).
     *
     * This property is set when accessing elements via their reference tags, e.g. `{category:group/slug}`.
     *
     * @used-by ref()
     */
    public mixed $ref = null;

    protected function initQueriesRef(): void
    {
        $this->beforeQuery(function(CategoryQuery $query): void {
            if ($query->ref === null) {
                return;
            }

            $refs = $query->ref;
            if (!is_array($refs)) {
                $refs = is_string($refs) ? str($refs)->explode(',') : [$refs];
            }

            $joinGroups = false;
            $query->where(function(Builder $query) use (&$joinGroups, $refs): void {
                foreach ($refs as $ref) {
                    $parts = array_filter(explode('/', (string) $ref), static fn(string $part): bool => $part !== '');

                    if ($parts === []) {
                        continue;
                    }

                    if (count($parts) === 1) {
                        $query->orWhereParam('elements_sites.slug', $parts[0]);

                        continue;
                    }

                    $query->orWhere(function(Builder $query) use ($parts): void {
                        $query->whereParam('categorygroups.handle', $parts[0])
                            ->whereParam('elements_sites.slug', $parts[1]);
                    });

                    $joinGroups = true;
                }
            });

            if ($joinGroups) {
                $query->join(DeprecatedTable::CATEGORYGROUPS . ' as categorygroups', 'categorygroups.id', '=', 'categories.groupId');
            }
        });
    }

    /**
     * Narrows the query results based on a reference string.
     */
    public function ref(mixed $value): static
    {
        $this->ref = $value;

        return $this;
    }
}
