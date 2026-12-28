<?php

declare(strict_types=1);

namespace CraftCms\Cms\Config;

use ArrayAccess;
use BadMethodCallException;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Typecast;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Traits\Conditionable;
use InvalidArgumentException;
use Override;
use ReflectionProperty;

/**
 * @implements Arrayable<string, mixed>
 * @implements ArrayAccess<string, mixed>
 *
 * @since 6.0.0
 */
abstract class BaseConfig implements Arrayable, ArrayAccess
{
    use Conditionable;

    /**
     * @var array<string, string> Old setting names, mapped to their new names. A new name with dots, such as
     *                            `gql.enabled`, names a setting of a config object that a setting holds.
     */
    protected static array $renamedSettings = [];

    public static function create(): static
    {
        /** @phpstan-ignore new.static */
        return new static;
    }

    /**
     * Creates a config object from an array or a JSON object of settings, applying each one through its fluent method.
     *
     * @param  array<string, mixed>|string  $value
     */
    public static function fromConfig(array|string $value): static
    {
        return static::create()->merge($value);
    }

    /**
     * Applies settings on top of this object’s current ones.
     *
     * An array or a JSON object applies the settings it names, through their fluent methods. A config object applies
     * the settings it changes from their defaults. Other settings keep their current values, including ones set with
     * their old names.
     *
     * @param  static|array<string, mixed>|string  $value
     */
    public function merge(self|array|string $value): static
    {
        if ($value instanceof self) {
            if (! $value instanceof static) {
                throw new InvalidArgumentException(sprintf('%s can’t be merged into %s.', $value::class, static::class));
            }

            $defaults = static::create();

            foreach (get_object_vars($value) as $property => $propertyValue) {
                if ($propertyValue !== $defaults->{$property}) {
                    $this->{$property} = $propertyValue;
                }
            }

            return $this;
        }

        $value = is_array($value) ? $value : Json::decode($value);

        if (! is_array($value)) {
            throw new InvalidArgumentException(sprintf('%s must be configured with an array or a JSON object.', class_basename(static::class)));
        }

        Typecast::properties(static::class, $value);

        foreach ($value as $property => $propertyValue) {
            if (isset(static::$renamedSettings[$property])) {
                $this->{$property} = $propertyValue;
            } elseif (property_exists($this, $property) && method_exists($this, $property)) {
                $this->{$property}($propertyValue);
            }
        }

        return $this;
    }

    /**
     * Returns the old setting names, mapped to their new names.
     *
     * @return array<string, string>
     */
    public static function renamedSettings(): array
    {
        return static::$renamedSettings;
    }

    /**
     * Returns a renamed setting by reference, so writes such as `$config->allowedFileExtensions[] = 'mbox'` reach it.
     */
    public function &__get(string $name): mixed
    {
        if (! isset(static::$renamedSettings[$name])) {
            $value = null;

            return $value;
        }

        $this->deprecateRenamedSetting($name);
        [$config, $setting] = $this->renamedSettingTarget($name);

        return $config->{$setting};
    }

    public function __set(string $name, mixed $value): void
    {
        if (! isset(static::$renamedSettings[$name])) {
            return;
        }

        $this->deprecateRenamedSetting($name);
        [$config, $setting] = $this->renamedSettingTarget($name);

        $values = [$setting => $value];
        Typecast::properties($config::class, $values);

        // Fluent methods can normalize values, such as `AssetsConfig::maxUploadFileSize()`
        if (method_exists($config, $setting)) {
            $config->{$setting}($values[$setting]);
        } else {
            $config->{$setting} = $values[$setting];
        }
    }

    public function __isset(string $name): bool
    {
        if (! isset(static::$renamedSettings[$name])) {
            return false;
        }

        [$config, $setting] = $this->renamedSettingTarget($name);

        return isset($config->{$setting});
    }

    /**
     * Forwards the fluent methods of renamed settings to the new ones.
     *
     * If GeneralConfig throws an exception, Laravel won't be able to
     * show the exception as the Framework isn't booted when it
     * happens. This delays the exception until that time.
     *
     * @param  list<mixed>  $arguments
     */
    public function __call(string $name, array $arguments): static
    {
        // Method names are case-insensitive, as the renamed settings' own methods were
        $name = self::renamedSettingName($name) ?? $name;

        if (isset(static::$renamedSettings[$name])) {
            [$config, $setting] = $this->renamedSettingTarget($name);

            if (method_exists($config, $setting)) {
                $this->deprecateRenamedSetting($name);

                // Calls are forwarded from this strictly typed file, so coerce the value as a non-strict caller's would be
                if (array_key_exists(0, $arguments)) {
                    $values = [$setting => $arguments[0]];
                    Typecast::properties($config::class, $values);
                    $arguments[0] = $values[$setting];
                }

                $config->{$setting}(...$arguments);

                return $this;
            }
        }

        app()->booted(function () use ($name): never {
            throw new BadMethodCallException("Method `$name` does not exist on ".static::class);
        });

        return $this;
    }

    #[Override]
    public function offsetGet(mixed $offset): mixed
    {
        return $this->{$offset};
    }

    #[Override]
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->{$offset});
    }

    #[Override]
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->{$offset} = $value;
    }

    #[Override]
    public function offsetUnset(mixed $offset): void
    {
        unset($this->{$offset});
    }

    /**
     * Clones the config objects that settings hold, so a clone can be changed without changing the original.
     */
    public function __clone(): void
    {
        foreach (get_object_vars($this) as $property => $value) {
            if ($value instanceof self) {
                $this->{$property} = clone $value;
            }
        }
    }

    #[Override]
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * Returns a renamed setting's name as it's listed, matching method names case-insensitively.
     */
    private static function renamedSettingName(string $method): ?string
    {
        foreach (array_keys(static::$renamedSettings) as $setting) {
            if (strcasecmp($setting, $method) === 0) {
                return $setting;
            }
        }

        return null;
    }

    /**
     * Returns the config object and setting name that a renamed setting now maps to.
     *
     * @return array{BaseConfig, string}
     */
    private function renamedSettingTarget(string $name): array
    {
        $path = explode('.', static::$renamedSettings[$name]);
        $setting = array_pop($path);
        $config = $this;

        foreach ($path as $segment) {
            $config = $config->{$segment};
        }

        return [$config, $setting];
    }

    private function deprecateRenamedSetting(string $name): void
    {
        $newName = static::$renamedSettings[$name];

        // Capture the caller now, as the log is deferred until the app has booted, when it’s no longer on the stack
        $traces = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);

        app()->booted(function () use ($name, $newName, $traces): void {
            [$file, $line] = Deprecator::findOrigin($traces);

            Deprecator::log(
                sprintf('%s::%s', static::class, $name),
                "The `$name` config setting has been renamed to `$newName`.",
                $file,
                $line,
            );
        });
    }

    /**
     * Restores the state of an object from an array. This
     * is used when the config is cached by Laravel.
     */
    /** @param array<string, mixed> $stateData */
    public static function __set_state(array $stateData): static
    {
        $object = static::create();

        foreach ($stateData as $prop => $state) {
            if (! property_exists($object, $prop)) {
                continue;
            }

            /**
             * We use reflection because some properties are private.
             */
            $reflection = new ReflectionProperty($object, $prop);
            $reflection->setValue($object, $state);
        }

        return $object;
    }
}
