<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Sources;

use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Node;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

use function CraftCms\Cms\t;

/**
 * Something that can be exported: it declares its settings and columns, and reads the items to export.
 *
 * Sources are registered with `ExportSourceTypes`. Each is configured with settings, applied through the setter
 * method of the same name, as importers are.
 *
 * @since 6.0.0
 */
abstract class ExportSource
{
    /**
     * @var list<ExportColumn>|null
     */
    private ?array $columns = null;

    /**
     * @param  array<string, mixed>  $settings  The source's settings, keyed by the names `settingNames()` returns.
     */
    public function __construct(array $settings = [])
    {
        $settingNames = static::settingNames();

        foreach ($settings as $setting => $value) {
            if (in_array($setting, $settingNames, true) && method_exists($this, $setting)) {
                $this->{$setting}($value);
            }
        }
    }

    /**
     * Returns the source's name, such as “Entries”.
     */
    abstract public static function displayName(): string;

    /**
     * Returns the source's settings, keyed by the names `settingNames()` returns, as they're stored in an export plan.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $settings = [];

        foreach (static::settingNames() as $setting) {
            $settings[$setting] = property_exists($this, $setting) ? $this->{$setting} : null;
        }

        return $settings;
    }

    /**
     * Returns the fields for the source's settings, shown on an export plan's edit screen.
     *
     * @return list<Node>
     */
    public function settingsUi(): array
    {
        return [];
    }

    /**
     * Returns the IDs of the items to export, in order, so a queued run can export them in batches by ID, or null if
     * the source's items have no IDs. A queued run then exports a source without IDs in one job.
     *
     * @return list<int|string>|null
     */
    public function ids(): ?array
    {
        return null;
    }

    /**
     * Returns the items with the given IDs, in the order given, whatever their status, so a queued run exports the
     * same items however they change while it runs.
     *
     * @param  list<int|string>  $ids  IDs from `ids()`.
     * @param  list<string|array<string, mixed>>  $with  The eager-loading paths the chosen columns and transformer read.
     * @return iterable<mixed>
     */
    public function itemsForIds(array $ids, array $with = []): iterable
    {
        throw new LogicException(static::class.' has no IDs to read items by.');
    }

    /**
     * Queued runs carry their source to each job by its settings.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return $this->settings();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $this->__construct($data);
    }

    /**
     * Returns the names of the settings the source can be configured with, each applied through the setter of the
     * same name.
     *
     * @return list<string>
     */
    protected static function settingNames(): array
    {
        return [];
    }

    /**
     * Returns the validation rules for the source's settings, keyed by setting name.
     *
     * @return array<string, mixed>
     */
    public static function getSettingsRules(): array
    {
        return [];
    }

    /**
     * Validates settings before a source is configured with them.
     *
     * @param  array<string, mixed>  $settings
     *
     * @throws ValidationException
     */
    public static function validateSettings(array $settings): void
    {
        Validator::make($settings, static::getSettingsRules())->validate();
    }

    /**
     * Returns every column the source offers.
     *
     * @return list<ExportColumn>
     */
    abstract protected function defineColumns(): array;

    /**
     * Returns the columns the source offers, or those chosen by key (or alias) in the order given. Keys that match no
     * column are left out.
     *
     * @param  list<string>|null  $keys
     * @return list<ExportColumn>
     */
    public function columns(?array $keys = null): array
    {
        $this->columns ??= $this->uniqueColumns($this->defineColumns());

        if ($keys === null) {
            return $this->columns;
        }

        $columns = [];

        foreach ($keys as $key) {
            foreach ($this->columns as $column) {
                if ($column->matches($key)) {
                    $columns[$column->key] ??= $column;
                    break;
                }
            }
        }

        return array_values($columns);
    }

    /**
     * Returns the items to export.
     *
     * @param  list<string|array<string, mixed>>  $with  The eager-loading paths the chosen columns and transformer
     *                                                   read, for sources that read elements.
     * @return iterable<mixed>
     */
    abstract public function items(array $with = []): iterable;

    /**
     * Returns how many items the source will export, or null if it can't tell without reading them.
     */
    abstract public function count(): ?int;

    /**
     * Returns the name of the exported file, without its extension.
     */
    public function filename(): string
    {
        return Str::kebab(static::displayName());
    }

    /**
     * Returns the name of the root element, for formats that need one.
     */
    public function rootTag(): string
    {
        return Str::camel(static::displayName());
    }

    /**
     * Returns one column per key. A source's own columns win over its field layouts'. The columns that field layouts
     * offer under the same key become one column that keeps each layout's own, so each element's value comes from its
     * own layout's field, settings and masks. Fields whose default labels match another column's get their handle
     * added, such as “Plain Text (summary)”, as a file's header labels must differ.
     *
     * @param  list<ExportColumn>  $columns
     * @return list<ExportColumn>
     */
    private function uniqueColumns(array $columns): array
    {
        $unique = [];

        foreach ($columns as $column) {
            if (! isset($unique[$column->key])) {
                $unique[$column->key] = $column->layout?->uid !== null ? [$column] : $column;
            } elseif (is_array($unique[$column->key]) && $column->layout?->uid !== null) {
                $unique[$column->key][] = $column;
            }
        }

        $columns = array_values(array_map(
            fn (ExportColumn|array $column): ExportColumn => is_array($column) ? ExportColumn::merge($column) : $column,
            $unique,
        ));
        $labels = array_count_values(array_map(fn (ExportColumn $column): string => self::labelKey($column->label), $columns));

        foreach ($columns as $column) {
            if ($column->layouts !== [] && $labels[self::labelKey($column->label)] > 1) {
                $column->label(t('{label} ({handle})', ['label' => $column->label, 'handle' => $column->key]));
            }
        }

        return $columns;
    }

    /**
     * Returns what header labels are compared by, as a file's header labels must differ: without surrounding spaces,
     * ignoring case.
     */
    public static function labelKey(string $label): string
    {
        return mb_strtolower(trim($label));
    }

    /**
     * Finds a model by its ID, UID or handle with the given lookups, or returns null.
     *
     * @template T of object
     *
     * @param  callable(int): (T|null)  $byId
     * @param  callable(string): (T|null)  $byUid
     * @param  callable(string): (T|null)  $byHandle
     * @return T|null
     */
    protected static function findModel(string|int $value, callable $byId, callable $byUid, callable $byHandle): ?object
    {
        return match (true) {
            is_int($value) || ctype_digit($value) => $byId((int) $value),
            Str::isUuid($value) => $byUid($value),
            default => $byHandle($value),
        };
    }
}
