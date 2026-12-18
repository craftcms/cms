<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use BackedEnum;
use Closure;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Import\Data\FieldMappingSetting;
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
     * @var list<FieldMappingSetting> The settings the column offers, such as `exportAs` for related elements.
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
     * @var bool Whether the column holds personal data, so exports remove or mask it unless told otherwise.
     */
    public private(set) bool $personal = false;

    /**
     * @var bool Whether the column's value holds nested elements, such as a Matrix field's entries, whose own field
     *           layouts mark their personal data. The column's mask then applies to those parts of each nested
     *           element, which its value callback gets as the `personalDataMask` setting, rather than to the whole
     *           value.
     */
    public private(set) bool $masksNested = false;

    /**
     * The column setting a value callback gets the mask for its nested personal data in.
     */
    public const string PERSONAL_DATA_MASK = 'personalDataMask';

    /**
     * @param  Closure(mixed $item, array<string, mixed> $settings): mixed  $value  Returns the column's value for an item.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        private readonly Closure $value,
    ) {}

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
     * @param  list<FieldMappingSetting>  $settings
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
     * Marks the column as holding personal data, for attributes no field layout marks, such as a user's last login IP.
     *
     * ```php
     * ExportColumn::make('lastLoginAttemptIp', t('Last Login IP'))->personal();
     * ```
     */
    public function personal(bool $personal = true): self
    {
        $this->personal = $personal;

        return $this;
    }

    /**
     * Marks the column as holding nested elements that can hold personal data, which its value callback masks with
     * the mask from `ExportColumn::personalDataMask($settings)`.
     */
    public function masksNested(bool $masksNested = true): self
    {
        $this->masksNested = $masksNested;

        return $this->personal($masksNested || $this->personal);
    }

    /**
     * Returns the mask a value callback should apply to nested personal data, or null to leave it as it is.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function personalDataMask(array $settings): ?ExportMask
    {
        $mask = $settings[self::PERSONAL_DATA_MASK] ?? null;
        $mask = $mask instanceof ExportMask ? $mask : ExportMask::tryFrom((string) $mask);

        return $mask === ExportMask::None ? null : $mask;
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
     * Returns the column's value for an item, as a scalar, null, or array of them.
     *
     * @param  array<string, mixed>  $settings  The column's resolved settings.
     */
    public function value(mixed $item, array $settings = []): mixed
    {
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
