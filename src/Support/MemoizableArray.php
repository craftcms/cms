<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support;

use ArrayIterator;
use Countable;
use Illuminate\Support\Collection;
use IteratorAggregate;

use function CraftCms\Cms\enum_value;

/**
 * MemoizableArray represents an array of values that need to be run through
 * `where()` or `firstWhere()` repeatedly, where it could be beneficial if
 * the results were memoized.
 *
 * Any class properties that are set to an instance of this class should be
 * excluded from class serialization:
 *
 * ```php
 * public function __serialize()
 * {
 *     $vars = get_object_vars($this);
 *     unset($vars['myMemoizedPropertyName']);
 *     return $vars;
 * }
 * ```
 *
 * @template T
 *
 * @implements IteratorAggregate<array-key, T>
 *
 * @since 6.0.0
 */
class MemoizableArray implements Countable, IteratorAggregate
{
    /** @var array<int|string, T> Normalized elements */
    private array $normalized = [];

    /** @var list<T> Normalized elements in their original order, regardless of which were looked up first */
    private array $all;

    /** @var array<string, T|self<T>|null> Memoized array elements */
    private array $memoized = [];

    /** @var array<string, array<array-key, array-key>> First raw key for each value of an indexed column */
    private array $indexes = [];

    /**
     * @param  array<mixed>  $elements  The items to be memoized
     * @param  (callable(mixed, array-key): T)|null  $normalizer  A method that the items should be normalized with when first
     *                                                            returned by `all()` or `firstWhere()`.
     */
    public function __construct(
        private readonly array $elements,
        private readonly mixed $normalizer = null,
    ) {}

    /**
     * @return array<T>
     */
    public function all(): array
    {
        if (! isset($this->normalizer)) {
            return $this->elements;
        }

        return $this->all ??= array_map($this->normalizeByKey(...), array_keys($this->elements));
    }

    /**
     * Returns the items as they were given, before they're normalized.
     *
     * @return array<mixed>
     */
    public function raw(): array
    {
        return $this->elements;
    }

    /**
     * @return Collection<array-key, T>
     */
    public function collect(): Collection
    {
        return collect($this->all());
    }

    /**
     * Filters the array to only the values where a given key (the name of a
     * sub-array key or sub-object property) is set to a given value.
     *
     * Array keys are preserved by default.
     *
     * @param  string  $key  the column name whose result will be used to index the array
     * @param  mixed  $value  the value that `$key` should be compared with
     * @param  bool  $strict  whether a strict type comparison should be used when checking array element values against `$value`
     * @return self<T> the filtered array
     */
    public function where(string $key, mixed $value = true, bool $strict = false): self
    {
        $memKey = $this->memKey('where', $key, $value, $strict);

        if (isset($this->memoized[$memKey])) {
            return $this->memoized[$memKey];
        }

        $filtered = [];
        $compareValue = enum_value($value);
        foreach ($this->elements as $k => $element) {
            $elementValue = enum_value($this->getElementValue($element, $key));
            if ($strict ? $elementValue === $compareValue : $elementValue == $compareValue) {
                $filtered[$k] = $element;
            }
        }

        return $this->memoized[$memKey] = new self(
            $filtered,
            isset($this->normalizer) ? fn ($element, $key): mixed => $this->normalizeByKey($key) : null,
        );
    }

    /**
     * Filters the array to only the values where a given key (the name of a
     * sub-array key or sub-object property) is set to one of a given range
     * of values.
     *
     * Array keys are preserved by default.
     *
     * @param  string  $key  the column name whose result will be used to index the array
     * @param  list<mixed>  $values  the value that `$key` should be compared with
     * @param  bool  $strict  whether a strict type comparison should be used when checking array element values against `$values`
     * @return self<T> the filtered array
     */
    public function whereIn(string $key, array $values, bool $strict = false): self
    {
        $memKey = $this->memKey('whereIn', $key, $values, $strict);

        if (isset($this->memoized[$memKey])) {
            return $this->memoized[$memKey];
        }

        $compareValues = array_map(enum_value(...), $values);
        $filtered = [];
        foreach ($this->elements as $k => $element) {
            $elementValue = enum_value($this->getElementValue($element, $key));
            if (in_array($elementValue, $compareValues, $strict)) {
                $filtered[$k] = $element;
            }
        }

        return $this->memoized[$memKey] = new self(
            $filtered,
            isset($this->normalizer) ? fn ($element, $key): mixed => $this->normalizeByKey($key) : null,
        );
    }

    /**
     * Returns the first value where a given key (the name of a sub-array key
     * or sub-object property) is set to a given value.
     *
     * @param  string  $key  the column name whose result will be used to index the array
     * @param  mixed  $value  the value that `$key` should be compared with
     * @param  bool  $strict  whether a strict type comparison should be used when checking array element values against `$value`
     * @return T|null the first matching value, or `null` if no match is found
     */
    public function firstWhere(string $key, mixed $value = true, bool $strict = false): mixed
    {
        $memKey = $this->memKey('firstWhere', $key, $value, $strict);

        // Use array_key_exists() because the value could be null
        if (array_key_exists($memKey, $this->memoized)) {
            return $this->memoized[$memKey];
        }

        $valueKey = null;
        $compareValue = enum_value($value);
        foreach ($this->elements as $k => $element) {
            $elementValue = enum_value($this->getElementValue($element, $key));
            if ($strict ? $elementValue === $compareValue : $elementValue == $compareValue) {
                $valueKey = $k;
                break;
            }
        }

        return $this->memoized[$memKey] = $this->normalizeByKey($valueKey);
    }

    /**
     * Looks up a row by a stable ID or UID. Unlike firstWhere(), this indexes the whole column on the first
     * lookup, so resolving many different IDs doesn't scan the rows once per ID. Only matches are normalized.
     *
     * @internal
     *
     * @return T|null
     */
    public function findBy(string $column, int|string $value): mixed
    {
        if (! isset($this->indexes[$column])) {
            $index = [];
            foreach ($this->elements as $key => $row) {
                $index[$this->getElementValue($row, $column)] ??= $key;
            }
            $this->indexes[$column] = $index;
        }

        return $this->normalizeByKey($this->indexes[$column][$value] ?? null);
    }

    /** @return ArrayIterator<array-key, T> */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->all());
    }

    public function count(): int
    {
        return count($this->elements);
    }

    private function normalizeByKey(int|string|null $key): mixed
    {
        if ($key === null) {
            return null;
        }

        if (! isset($this->normalizer)) {
            return $this->elements[$key];
        }

        $this->normalized[$key] ??= call_user_func($this->normalizer, $this->elements[$key], $key);

        return $this->normalized[$key];
    }

    private function memKey(string $method, string $key, mixed $value, bool $strict): string
    {
        if (! is_scalar($value)) {
            $value = Json::encode($value);
        }

        return "{$method}:{$key}:{$value}:{$strict}";
    }

    private function getElementValue(mixed $element, string $key): mixed
    {
        if (is_array($element)) {
            return $element[$key] ?? null;
        }

        return $element->{$key} ?? null;
    }
}
