<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries\Concerns\Entry;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\EntryQuery;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;

/**
 * @internal
 */
trait QueriesRef
{
    /**
     * @var mixed The reference code(s) used to identify the element(s).
     *
     * This property is set when accessing elements via their reference tags, e.g. `{entry:section/slug}`.
     *
     * @used-by ref()
     */
    public mixed $ref = null;

    protected function initQueriesRef(): void
    {
        $this->beforeQuery(static function (EntryQuery $query): void {
            static::applyRef($query, $query->ref);
        });
    }

    public static function applyRef(BuilderContract $query, mixed $value): void
    {
        if (is_null($value)) {
            return;
        }

        $refs = $value;
        if (! is_array($refs)) {
            $refs = is_string($refs) ? str($refs)->explode(',') : [$refs];
        }

        $joinSections = false;
        $query->where(function (Builder $q) use (&$joinSections, $refs): void {
            foreach ($refs as $ref) {
                $parts = array_filter(explode('/', (string) $ref), static fn (string $part): bool => $part !== '');

                if (empty($parts)) {
                    continue;
                }

                if (count($parts) === 1) {
                    $q->orWhereParam('elements_sites.slug', $parts[0]);

                    continue;
                }

                $q->orWhere(function (Builder $q) use ($parts): void {
                    $q->whereParam('sections.handle', $parts[0])
                        ->whereParam('elements_sites.slug', $parts[1]);
                });

                $joinSections = true;
            }
        });

        if ($joinSections) {
            $query->join(Table::SECTIONS.' as sections', 'sections.id', '=', 'entries.sectionId');
        }
    }

    /**
     * Narrows the query results based on a reference string.
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on a reference string.')]
    public function ref(mixed $value): static
    {
        $this->ref = $value;

        return $this;
    }
}
