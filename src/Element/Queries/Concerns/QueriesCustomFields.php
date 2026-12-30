<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries\Concerns;

use CraftCms\Cms\Database\Expressions\JsonExtract;
use CraftCms\Cms\Database\QueryParam;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Queries\Exceptions\QueryAbortedException;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Query;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;

/**
 * @internal
 */
trait QueriesCustomFields
{
    /**
     * @var FieldInterface[]|null The fields that may be involved in this query.
     */
    public ?array $customFields = null {
        get {
            if ($this->customFieldsPending) {
                $this->gatherCustomFields();
            }

            return $this->customFields;
        }
    }

    /**
     * @var array<int, array{handle: string, uid: string}>|null The generated field handles that may be involved in this query.
     */
    public ?array $generatedFields = null {
        get {
            if ($this->customFieldsPending) {
                $this->gatherCustomFields();
            }

            return $this->generatedFields;
        }
    }

    /**
     * Whether the query is prepared but hasn't gathered its field layouts’ custom and generated fields yet.
     *
     * Building every layout costs more than most queries do, and many never reference a field,
     * so they’re gathered when something first needs them.
     */
    private bool $customFieldsPending = false;

    /**
     * @var bool Whether custom fields should be factored into the query.
     *
     * @used-by withCustomFields()
     */
    public bool $withCustomFields = true;

    /**
     * @var array<string,string|string[]> Column alias => cast type
     *
     * @see prepare()
     * @see _applyOrderByParams()
     */
    private array $columnsToCast = [];

    /** @var array<string, mixed> */
    private array $customFieldValues = [];

    protected function initQueriesCustomFields(): void
    {
        $this->beforeQuery(static function (ElementQuery $elementQuery): void {
            $elementQuery->customFields = [];
            $elementQuery->generatedFields = [];
            $elementQuery->customFieldsPending = $elementQuery->withCustomFields;

            if ($elementQuery->customFieldValues === []) {
                return;
            }

            $elementQuery->applyCustomFieldParams($elementQuery);
            $elementQuery->applyGeneratedFieldParams($elementQuery);
        });
    }

    /**
     * Gathers the custom fields and generated field handles from the query’s field layouts,
     * and maps their handles to their content values.
     */
    private function gatherCustomFields(): void
    {
        $this->customFieldsPending = false;
        $customFields = [];
        $generatedFields = [];

        foreach ($this->fieldLayouts() as $fieldLayout) {
            foreach ($fieldLayout->getCustomFields() as $field) {
                $customFields[] = $field;
            }
            foreach ($fieldLayout->getGeneratedFields() as $field) {
                $generatedFields[] = $field;
            }
        }

        $this->customFields = $customFields;
        $this->generatedFields = $generatedFields;

        $this->addCustomFieldsToColumnMap();
        $this->addGeneratedFieldsToColumnMap();
    }

    /**
     * Returns whether a column name is mapped to a column or expression, gathering the custom fields first if it could name one.
     */
    private function hasColumnMapping(string $column): bool
    {
        if ($this->customFieldsPending && $this->isCustomFieldHandle(explode('.', $column, 2)[0])) {
            $this->gatherCustomFields();
        }

        return isset($this->columnMap[$column]);
    }

    /**
     * Sets whether custom fields should be factored into the query.
     */
    public function withCustomFields(bool $value = true): static
    {
        $this->withCustomFields = $value;

        return $this;
    }

    /**
     * Returns the field layouts whose custom fields should be returned by [[customFields()]].
     *
     * @return Collection<int, FieldLayout>
     */
    protected function fieldLayouts(): Collection
    {
        return Fields::getLayoutsByType($this->elementType);
    }

    /**
     * Returns the field layouts that could be associated with the resulting elements.
     *
     * @return FieldLayout[]
     */
    public function getFieldLayouts(): array
    {
        return $this->fieldLayouts()->all();
    }

    /**
     * Include custom fields in the column map
     */
    private function addCustomFieldsToColumnMap(): void
    {
        foreach ($this->customFields ?? [] as $field) {
            $dbTypes = $field::dbType();

            if (is_null($dbTypes)) {
                continue;
            }

            if (is_string($dbTypes)) {
                $dbTypes = ['*' => $dbTypes];
            } else {
                $dbTypes = [
                    '*' => reset($dbTypes),
                    ...$dbTypes,
                ];
            }

            foreach ($dbTypes as $key => $dbType) {
                $alias = $field->handle.($key !== '*' ? ".$key" : '');
                $resolver = fn () => $field->getValueSql($key !== '*' ? $key : null);

                $this->addToColumnMap($alias, $resolver);

                // for mysql, we have to make sure text column type is cast to char, otherwise it won't be sorted correctly
                // see https://github.com/craftcms/cms/issues/15609
                /** @var Connection $connection */
                $connection = $this->query->getConnection();
                if ($connection->isMysql() && Query::parseColumnType($dbType) === Query::TYPE_TEXT) {
                    $this->columnsToCast[$alias] = 'CHAR(255)';
                }
            }
        }
    }

    /**
     * Include custom fields in the column map
     */
    private function addGeneratedFieldsToColumnMap(): void
    {
        foreach ($this->generatedFields ?? [] as $field) {
            if (empty($field['handle'] ?? '')) {
                continue;
            }

            $this->addToColumnMap(
                $field['handle'],
                new JsonExtract(Table::ELEMENTS_SITES.'.content', $field['uid']),
            );
        }
    }

    private function addToColumnMap(string $alias, string|callable|Expression $column): void
    {
        $this->columnMap[$alias] ??= [];

        if (! is_array($this->columnMap[$alias])) {
            $this->columnMap[$alias] = [$this->columnMap[$alias]];
        }

        $this->columnMap[$alias][] = $column;
    }

    /**
     * Allow the custom fields to modify the query.
     *
     * @throws QueryAbortedException
     */
    /** @param ElementQuery<*> $elementQuery */
    private function applyCustomFieldParams(ElementQuery $elementQuery): void
    {
        if (empty($elementQuery->customFields)) {
            return;
        }

        $fieldsByHandle = $this->fieldsByHandle($elementQuery);

        $fieldHandles = Fields::allFieldHandles();

        foreach ($elementQuery->customFieldValues as $handle => $value) {
            // $fieldAttributes->$handle will return true even if it's set to null, so can't use isset() here
            if ($handle === 'owner') {
                continue;
            }
            if (! array_key_exists($handle, $fieldHandles)) {
                continue;
            }
            if ($value === null) {
                continue;
            }
            // Make sure the custom field exists in one of the field layouts
            if (! isset($fieldsByHandle[$handle])) {
                // If it looks like null/:empty: is a valid option, let it slide
                $value = is_array($value) && isset($value['value'])
                    ? $value['value']
                    : $value;

                if (is_array($value) && in_array(null, $value, true)) {
                    $values = [...$value];
                    $operator = QueryParam::extractOperator($values) ?? QueryParam::OR;
                    if ($operator === QueryParam::OR) {
                        continue;
                    }
                }

                throw new QueryAbortedException("No custom field with the handle \"$handle\" exists in the field layouts involved with this element query.");
            }

            $glue = in_array($value, [':empty:', [':empty:']], true)
                ? QueryParam::AND
                : QueryParam::OR;

            $this->where(function (Builder $query) use ($fieldsByHandle, $glue, $handle, $value, $elementQuery): void {
                foreach ($fieldsByHandle[$handle] as $instances) {
                    $query->where(function (Builder $query) use ($instances, $value, $elementQuery): void {
                        static::$activeQuery = $this;
                        try {
                            $instances[0]::modifyQuery($query, $instances, $value, $elementQuery);
                        } finally {
                            static::$activeQuery = null;
                        }
                    }, boolean: $glue);
                }
            });
        }
    }

    /** @param ElementQuery<*> $elementQuery */
    private function applyGeneratedFieldParams(ElementQuery $elementQuery): void
    {
        if (empty($elementQuery->generatedFields)) {
            return;
        }

        $fieldsByHandle = $this->fieldsByHandle($elementQuery);

        $generatedFieldColumns = [];

        foreach ($elementQuery->generatedFields as $field) {
            $handle = $field['handle'] ?? '';
            if ($handle !== '' && isset($elementQuery->customFieldValues[$handle]) && ! isset($fieldsByHandle[$handle])) {
                $generatedFieldColumns[$handle][] = new JsonExtract('elements_sites.content', $field['uid']);
            }
        }

        foreach ($generatedFieldColumns as $handle => $columns) {
            $column = count($columns) === 1
                ? $columns[0]
                : new Coalesce($columns);

            $elementQuery->whereParam($column, $elementQuery->customFieldValues[$handle]);
        }
    }

    /**
     * @return FieldInterface[][][]
     */
    /**
     * @param ElementQuery<*> $elementQuery
     * @return array<string, array<string, FieldInterface[]>>
     */
    private function fieldsByHandle(ElementQuery $elementQuery): array
    {
        /** @var FieldInterface[][][] $fieldsByHandle */
        $fieldsByHandle = [];

        // Group the fields by handle and field UUID
        foreach ($elementQuery->customFields as $field) {
            $fieldsByHandle[$field->handle][$field->uid][] = $field;
        }

        return $fieldsByHandle;
    }

    private function isCustomFieldHandle(string $handle): bool
    {
        if (array_key_exists($handle, $this->customFieldValues)) {
            return true;
        }

        if (array_key_exists($handle, Fields::allFieldHandles())) {
            return true;
        }

        return array_key_exists($handle, Fields::allGeneratedFieldHandles());
    }
}
