<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use BackedEnum;
use Closure;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Export\Data\ExportColumnSetting;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\MaskableFieldInterface;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\Support\DateTimeHelper;
use DateTimeInterface;
use JsonSerializable;
use Laravel\SerializableClosure\SerializableClosure;
use Stringable;
use UnitEnum;

/**
 * A column an export source offers: its key, header label, and how to read its value from an item.
 *
 * ```php
 * ExportColumn::make('email', t('Email'), fn (User $user) => $user->email);
 * ```
 *
 * @since 6.0.0
 */
class ExportColumn
{
    /**
     * @var list<ExportColumnSetting> The settings the column offers, such as `exportAs` for related elements.
     */
    public private(set) array $settings = [];

    /**
     * @var list<string|array<string, mixed>> The eager-loading paths the column's value reads.
     */
    public private(set) array $with = [];

    /**
     * @var list<string> Other keys the column can be chosen by, such as the element index's `field:{uid}` keys.
     */
    public private(set) array $aliases = [];

    /**
     * @var bool Whether the column holds sensitive data, so exports remove or mask it unless told otherwise.
     */
    public private(set) bool $sensitive = false;

    /**
     * @var bool Whether the column's value holds nested elements, such as a Matrix field's entries, whose own field
     *           layouts mark their sensitive data. Rather than masking the whole value, the column masks each nested
     *           field as that field's own settings say, unless the export chooses Don’t mask. Its value callback
     *           gets which as the `maskSensitiveData` setting.
     */
    public private(set) bool $masksNested = false;

    /**
     * @var list<array{label: string, value: string}>|null The masks the column can be given, other than Don’t mask, or
     *                                                     null for Remove, Redact and Hash. A custom field’s column
     *                                                     offers its field type’s {@see Field::exportMasks()}, and a
     *                                                     native field’s column its {@see BaseField::exportMasks()}.
     */
    public private(set) ?array $masks = null;

    /**
     * @var string The mask a sensitive column gets unless an export chooses another: an `ExportMask` value, or a mask
     *             from `$masks`. A field’s column uses its layout element’s {@see BaseField::exportMask()}: the
     *             layout’s Export Method, or else the field’s own (Remove for native fields).
     */
    public private(set) string $defaultMask = 'remove';

    /**
     * @var BaseField|null The native field whose attribute the column holds, which redacts and hashes the column's
     *                     values so they still pass its validation. Other columns' values are replaced with
     *                     {@see ExportMask::REDACTED} or a hash.
     */
    public private(set) ?BaseField $nativeField = null;

    /**
     * @var string|null The attribute Import reads the column's value into, such as `authorIds`, which the Craft
     *                  format's header maps the column to. Null for columns Import doesn't read, or custom fields,
     *                  which `$field` names.
     */
    public private(set) ?string $importAs = null;

    /**
     * @var array<string, mixed> The Import mapping settings for `$importAs`, such as `['matchBy' => 'uid']`.
     */
    public private(set) array $importSettings = [];

    /**
     * @var FieldInterface|null The custom field whose values the column holds.
     */
    public private(set) ?FieldInterface $field = null;

    /**
     * @var array<string, array{label: string, layout: FieldLayout}> The field layouts of the nested elements the
     *                                                               column holds, such as a Matrix field's entry
     *                                                               types', keyed by layout UID. A plan can choose
     *                                                               how each one's fields are exported, which the
     *                                                               value callback gets as the `nested` setting.
     */
    public private(set) array $nestedLayouts = [];

    /**
     * @var FieldLayout|null The field layout the column's field is in, for a column a source offers for a field in one
     *                       of its field layouts.
     */
    public private(set) ?FieldLayout $layout = null;

    /**
     * @var array<string, ExportColumn> The column of each field layout that has a field with the column's key, keyed
     *                                  by layout UID, when the source has several field layouts. Each element's value
     *                                  comes from its own layout's column: its own field, settings and masks. An
     *                                  element whose layout isn't among them has no value.
     */
    public private(set) array $layouts = [];

    /**
     * The column setting that holds each field layout's own settings, keyed by layout UID, for a column with
     * `$layouts`. They override the column's settings for the elements with that layout.
     */
    public const string LAYOUTS = 'layouts';

    /**
     * The column setting that's true when a value callback should mask the sensitive fields of nested elements, each
     * as its own settings say.
     */
    public const string MASK_SENSITIVE_DATA = 'maskSensitiveData';

    /**
     * The column setting a value callback gets a mask the field applies in, and the export doesn’t mask the value
     * again: a field type’s own mask, such as Addresses’ `keepRegion`, which it applies in
     * {@see FieldInterface::serializeValueForExport()}, or Redact or Hash for a field that implements
     * {@see MaskableFieldInterface}.
     */
    public const string FIELD_MASK = 'fieldMask';

    /**
     * The column setting that's true when the value is written in the Craft format, which Import reads. Related
     * elements are then references that hold their UID and a readable key, such as
     * `['uid' => '…', 'username' => 'jo']`, and assets also hold their file's URL and folder path.
     */
    public const string CRAFT_FORMAT = 'craftFormat';

    /**
     * The column setting that says how the fields of nested elements are exported, keyed by the UID of their field
     * layout, as the column's `$nestedLayouts`. Each layout's settings are shaped like a plan's columns:
     * `{columnMode: 'all'|'chosen', columns: list<{key, settings?, mask?, nested?}>}`, where a column's key is a
     * custom field's handle or a native field's attribute. Layouts without settings export all their fields.
     */
    public const string NESTED = 'nested';

    /**
     * @param  Closure(mixed $item, array<string, mixed> $settings): mixed  $value  Returns the column's value for an item.
     */
    public function __construct(
        public readonly string $key,
        public private(set) string $label,
        private readonly Closure $value,
    ) {}

    /**
     * Sets the column's header label.
     */
    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * Names the field layout the column's field is in.
     */
    public function layout(FieldLayout $layout): self
    {
        $this->layout = $layout;

        return $this;
    }

    /**
     * Returns one column for the columns that several field layouts offer under the same key, such as the same field
     * in several entry types, or different fields with the same handle. It takes its label, field and settings from
     * the first, holds sensitive data if any of them does, and keeps each one in `$layouts`, so each element's value
     * comes from its own layout's column.
     *
     * @param  non-empty-list<ExportColumn>  $columns  Columns with the same key, each with a `$layout` that has a UID.
     */
    public static function merge(array $columns): self
    {
        $merged = clone $columns[0];

        foreach ($columns as $column) {
            $merged->layouts[(string) $column->layout?->uid] ??= $column;
            $merged->sensitive = $merged->sensitive || $column->sensitive;
            // Expanded may keep this key only if no layout marks the whole field sensitive.
            $merged->masksNested = $merged->masksNested && $column->masksNested;
            $merged->aliases = array_values(array_unique([...$merged->aliases, ...$column->aliases]));
            $merged->nestedLayouts += $column->nestedLayouts;

            foreach ($column->with as $path) {
                if (! in_array($path, $merged->with, true)) {
                    $merged->with[] = $path;
                }
            }
        }

        $merged->layout = null;

        return $merged;
    }

    /**
     * Returns the column an item's value comes from: for a column with `$layouts`, the column of the element's field
     * layout, or null if its layout has none; otherwise this column.
     */
    public function forItem(mixed $item): ?self
    {
        if ($this->layouts === []) {
            return $this;
        }

        $uid = $item instanceof ElementInterface ? $item->getFieldLayout()?->uid : null;

        return $uid !== null ? ($this->layouts[$uid] ?? null) : null;
    }

    /**
     * Returns the settings a column of `$layouts` gets for one of them: the column's own settings, overridden by the
     * layout's in `ExportColumn::LAYOUTS`.
     *
     * @param  array<string, mixed>  $settings  The column's settings.
     * @return array<string, mixed>
     */
    public static function layoutSettings(array $settings, string $layoutUid): array
    {
        $layoutSettings = $settings[self::LAYOUTS][$layoutUid] ?? [];
        unset($settings[self::LAYOUTS]);

        return is_array($layoutSettings) ? [...$settings, ...$layoutSettings] : $settings;
    }

    /**
     * @param  Closure(mixed $item, array<string, mixed> $settings): mixed|null  $value  Returns the column's value for
     *                                                                                   an item. Defaults to reading
     *                                                                                   the item's `$key` attribute.
     */
    public static function make(string $key, ?string $label = null, ?Closure $value = null): self
    {
        return new self($key, $label ?? $key, $value ?? fn (mixed $item): mixed => data_get($item, $key));
    }

    /**
     * @param  list<ExportColumnSetting>  $settings
     */
    public function settings(array $settings): self
    {
        $this->settings = $settings;

        return $this;
    }

    /**
     * @param  list<string|array<string, mixed>>  $with
     */
    public function with(array $with): self
    {
        $this->with = $with;

        return $this;
    }

    /**
     * Marks the column as holding sensitive data, for attributes no field layout marks, such as a user's last login IP.
     *
     * ```php
     * ExportColumn::make('lastLoginAttemptIp', t('Last Login IP'))->sensitive();
     * ```
     */
    public function sensitive(bool $sensitive = true): self
    {
        $this->sensitive = $sensitive;

        return $this;
    }

    /**
     * Marks the column as holding nested elements that can hold sensitive data, which its value callback masks when
     * `ExportColumn::masksSensitiveData($settings)` says to. The column offers Each Field, which is its default, and
     * Don’t mask.
     */
    public function masksNested(bool $masksNested = true): self
    {
        $this->masksNested = $masksNested;

        if ($masksNested) {
            $this->masks([['label' => ExportMask::EachField->label(), 'value' => ExportMask::EachField->value]], ExportMask::EachField->value);
        }

        return $this->sensitive($masksNested || $this->sensitive);
    }

    /**
     * Names the native field whose attribute the column holds. The column offers the field's
     * {@see BaseField::exportMasks()}, defaults to its {@see BaseField::exportMask()}, and the field redacts and
     * hashes its values.
     */
    public function nativeField(BaseField $field): self
    {
        $this->nativeField = $field;

        return $this->masks($field->exportMasks(), $field->exportMask());
    }

    /**
     * Sets the masks the column can be given, other than Don’t mask, and the one a sensitive column gets by default.
     * The default falls back to Remove when it isn’t among them.
     *
     * @param  list<array{label: string, value: string}>  $masks
     */
    public function masks(array $masks, string $default = 'remove'): self
    {
        $this->masks = array_values(array_map(fn (array $mask): array => ['label' => $mask['label'], 'value' => $mask['value']], $masks));
        $this->defaultMask = in_array($default, array_column($this->masks, 'value'), true) ? $default : ExportMask::Remove->value;

        return $this;
    }

    /**
     * Returns whether the column can be given a mask: Don’t mask, or one of its masks.
     */
    public function allowsMask(string $mask): bool
    {
        return $mask === ExportMask::None->value || in_array($mask, $this->masks !== null
            ? array_column($this->masks, 'value')
            : [ExportMask::Remove->value, ExportMask::Redact->value, ExportMask::Hash->value], true);
    }

    /**
     * Returns whether the column's value callback applies a mask itself, as the `fieldMask` setting: a field type’s
     * own mask, or Redact or Hash for a field that implements {@see MaskableFieldInterface}.
     */
    public function appliesMask(ExportMask|string|null $mask): bool
    {
        return is_string($mask)
            || ($this->field instanceof MaskableFieldInterface && in_array($mask, [ExportMask::Redact, ExportMask::Hash], true));
    }

    /**
     * Returns a masked value of the column. A native field redacts and hashes its own values.
     */
    public function mask(mixed $value, ExportMask $mask, mixed $item = null): mixed
    {
        $element = $item instanceof ElementInterface ? $item : null;

        return match (true) {
            $this->nativeField !== null && $mask === ExportMask::Redact => $this->nativeField->redactValue($value, $element),
            $this->nativeField !== null && $mask === ExportMask::Hash => $this->nativeField->hashValue($value, $element),
            default => $mask->apply($value),
        };
    }

    /**
     * Returns the mask a value callback should have the field apply, or null if the export masks the value itself.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function fieldMask(array $settings): ?string
    {
        $mask = $settings[self::FIELD_MASK] ?? null;

        return is_string($mask) ? $mask : null;
    }

    /**
     * Returns whether a value callback should mask the sensitive fields of nested elements, each as its own settings
     * say.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function masksSensitiveData(array $settings): bool
    {
        return ($settings[self::MASK_SENSITIVE_DATA] ?? false) === true;
    }

    /**
     * Returns whether a value callback is building the value for the Craft format.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function isCraftFormat(array $settings): bool
    {
        return ($settings[self::CRAFT_FORMAT] ?? false) === true;
    }

    /**
     * Names the attribute Import reads the column's value into, for the Craft format's header.
     *
     * ```php
     * ExportColumn::make('authors', t('Authors'))->importAs('authorIds', ['matchBy' => 'uid']);
     * ```
     *
     * @param  string|null  $attribute  The attribute, or null if Import doesn't read the column.
     * @param  array<string, mixed>  $settings  Import's mapping settings for the attribute.
     */
    public function importAs(?string $attribute, array $settings = []): self
    {
        $this->importAs = $attribute;
        $this->importSettings = $settings;

        return $this;
    }

    /**
     * Names the custom field whose values the column holds. The Craft format writes them under `fields`.
     */
    public function field(FieldInterface $field): self
    {
        $this->field = $field;

        return $this;
    }

    /**
     * Names the field layouts of the nested elements the column holds, so a plan can choose how their fields are
     * exported. Layouts without a UID are left out, as a plan can't refer to them.
     *
     * @param  list<array{label: string, layout: FieldLayout}>  $layouts
     */
    public function nestedLayouts(array $layouts): self
    {
        $this->nestedLayouts = [];

        foreach ($layouts as $layout) {
            if ($layout['layout']->uid !== null) {
                $this->nestedLayouts[$layout['layout']->uid] = $layout;
            }
        }

        return $this;
    }

    /**
     * Returns how a value callback should export a nested element's fields: the settings its field layout has in the
     * `nested` setting, or null to export them all with their defaults.
     *
     * @param  array<string, mixed>  $settings
     * @return array{columnMode?: string, columns?: list<array<string, mixed>>}|null
     */
    public static function nestedColumns(array $settings, ElementInterface $element): ?array
    {
        $uid = $element->getFieldLayout()?->uid;
        $columns = $uid !== null ? ($settings[self::NESTED][$uid] ?? null) : null;

        return is_array($columns) ? $columns : null;
    }

    /**
     * Returns the settings a nested field is exported with, from what `nestedColumns()` returns, or null if it's left
     * out.
     *
     * @param  array{columnMode?: string, columns?: list<array<string, mixed>>}|null  $columns
     * @return array{settings?: array<string, mixed>, mask?: string, nested?: array<string, mixed>}|null
     */
    public static function nestedColumn(?array $columns, string $key): ?array
    {
        foreach ($columns['columns'] ?? [] as $column) {
            if (is_array($column) && ($column['key'] ?? null) === $key) {
                return $column;
            }
        }

        return ($columns['columnMode'] ?? null) === ExportColumnMode::Chosen->value ? null : [];
    }

    /**
     * Returns nested fields' settings without the masks that leave them unmasked, so they get their default masks,
     * for an export by someone who can't export sensitive data.
     *
     * @param  array<string, mixed>  $nested  The `nested` setting.
     * @return array<string, mixed>
     */
    public static function withoutUnmaskedNested(array $nested): array
    {
        foreach ($nested as $uid => $layout) {
            foreach (is_array($layout['columns'] ?? null) ? $layout['columns'] : [] as $i => $column) {
                if (($column['mask'] ?? null) === ExportMask::None->value) {
                    unset($nested[$uid]['columns'][$i]['mask']);
                }

                if (is_array($column['nested'] ?? null)) {
                    $nested[$uid]['columns'][$i]['nested'] = self::withoutUnmaskedNested($column['nested']);
                }
            }
        }

        return $nested;
    }

    public function aliases(string ...$aliases): self
    {
        $this->aliases = array_values($aliases);

        return $this;
    }

    /**
     * A query source's columns go with queued runs to each job, so the value callback is serialized with Laravel's
     * serializable closures.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [...get_object_vars($this), 'value' => new SerializableClosure($this->value)];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $data['value'] = $data['value']->getClosure();

        foreach ($data as $property => $value) {
            $this->{$property} = $value;
        }
    }

    /**
     * Returns whether the column can be chosen by a key.
     */
    public function matches(string $key): bool
    {
        return $key === $this->key || in_array($key, $this->aliases, true);
    }

    /**
     * Returns the column's settings, with each setting's default filled in for any it isn't given.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function resolveSettings(array $settings): array
    {
        foreach ($this->settings as $setting) {
            $options = array_map(fn (array $option): string => (string) $option['value'], $setting->options);

            if (! in_array((string) ($settings[$setting->name] ?? ''), $options, true)) {
                $settings[$setting->name] = $setting->default;
            }
        }

        return $settings;
    }

    /**
     * Returns the column's value for an item, as a scalar, null, or array of them. A column with `$layouts` returns
     * the value of the item's own layout's column, with that layout's settings from `ExportColumn::LAYOUTS`.
     *
     * @param  array<string, mixed>  $settings  The column's resolved settings.
     */
    public function value(mixed $item, array $settings = []): mixed
    {
        if ($this->layouts !== []) {
            $column = $this->forItem($item);

            return $column?->value($item, $column->resolveSettings(self::layoutSettings($settings, (string) $column->layout?->uid)));
        }

        return self::normalize(($this->value)($item, $settings));
    }

    /**
     * Returns a value as a scalar, null, or array of them: dates as ISO 8601 strings, enums as their values, and other
     * objects as their JSON or string forms.
     */
    public static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            is_array($value) => array_map(self::normalize(...), $value),
            $value instanceof DateTimeInterface => DateTimeHelper::toIso8601($value),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof JsonSerializable => self::normalize($value->jsonSerialize()),
            $value instanceof Stringable => (string) $value,
            is_iterable($value) => self::normalize(iterator_to_array($value)),
            default => null,
        };
    }
}
