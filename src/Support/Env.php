<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Support\Attributes\EnvName;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use Override;
use ReflectionProperty;
use RuntimeException;

/**
 * @since 6.0.0
 */
class Env extends \Illuminate\Support\Env
{
    /** @var array<class-string, array<string, string>> */
    private static array $configEnvNames = [];

    /**
     * Returns whether an environment variable is defined within a given environment file.
     */
    public static function variableExists(string $key, string $pathToFile): bool
    {
        $filesystem = new Filesystem;

        if ($filesystem->missing($pathToFile)) {
            return false;
        }

        $qKey = preg_quote($key, '/');

        return (bool) preg_match("/^\s*$qKey=/m", $filesystem->get($pathToFile));
    }

    /**
     * Remove a single key from the environment file.
     *
     *
     * @throws RuntimeException
     * @throws FileNotFoundException
     */
    public static function removeVariable(string $key, string $pathToFile): void
    {
        $filesystem = new Filesystem;

        if ($filesystem->missing($pathToFile)) {
            throw new RuntimeException("The file [{$pathToFile}] does not exist.");
        }

        $envContent = $filesystem->get($pathToFile);

        $lines = explode(PHP_EOL, $envContent);
        $lines = array_filter($lines, fn ($line): bool => ! str_starts_with($line, $key.'='));

        $filesystem->put($pathToFile, implode(PHP_EOL, $lines));
    }

    #[Override]
    public static function get($key, $default = null): mixed
    {
        $value = parent::get($key, $default);

        if (is_string($value)) {
            // parse nested variables
            return self::parseNested($value);
        }

        return $value;
    }

    /**
     * @throws InvalidArgumentException if `$value` contains a newline, which could otherwise be used to inject
     *                                  additional environment variable definitions into the file
     */
    #[Override]
    public static function writeVariable(string $key, mixed $value, string $pathToFile, bool $overwrite = false): void
    {
        if (is_string($value) && Str::containsNewlines($value)) {
            throw new InvalidArgumentException("Invalid environment variable value: $value");
        }

        parent::writeVariable($key, $value, $pathToFile, $overwrite);
    }

    /**
     * Returns a config string value, falling back to environment variables when needed.
     *
     * @param  string  $key  Dot-notated config key (e.g. `mail.from.address`)
     * @param  list<string>  $fallbackEnvs
     */
    public static function configValue(string $key, array $fallbackEnvs = []): ?string
    {
        $value = config($key);

        if (is_string($value) && $value !== '') {
            return $value;
        }

        foreach ($fallbackEnvs as $fallbackEnv) {
            $value = self::get($fallbackEnv);

            if (! is_null($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * Checks if a string references an environment variable (`$VARIABLE_NAME`)
     * and/or an alias (`@aliasName`), and returns the referenced value.
     *
     * If the string references an environment variable with a value of `true`
     * or `false`, a boolean value will be returned.
     *
     * If the string references an environment variable that’s not defined,
     * `null` will be returned.
     *
     * ---
     *
     * ```php
     * $value1 = Env::parse('$SMTP_PASSWORD');
     * $value2 = Env::parse('@webroot');
     * ```
     *
     * @return string|null The parsed value, or the original value if it didn’t
     *                     reference an environment variable and/or alias.
     */
    public static function parse(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        // …${VAR}…
        $value = self::parseNested($value);

        // …/$VAR/…
        $value = preg_replace_callback(
            '/(?<=^|\/)\$(\w+)(?=$|\/)/',
            function ($m): string {
                $result = self::get($m[1]);

                if (is_bool($result)) {
                    return $result ? 'true' : 'false';
                }

                return (string) $result;
            },
            $value
        );

        if ($value === '') {
            return null;
        }

        if (str_starts_with((string) $value, '@') && $alias = Aliases::get($value, false)) {
            return $alias;
        }

        return $value;
    }

    private static function parseNested(string $value): string
    {
        return preg_replace_callback('/\$\{(\w+)}/', fn (array $m): mixed => self::get($m[1]), $value);
    }

    /**
     * Checks if a string references an environment variable (`$VARIABLE_NAME`) and returns the referenced
     * boolean value, or `null` if a boolean value can’t be determined.
     *
     * ---
     *
     * ```php
     * $status = Env::parseBoolean('$SYSTEM_STATUS') ?? false;
     * ```
     */
    public static function parseBoolean(mixed $value): ?bool
    {
        if (is_string($value)) {
            $value = self::parse($value);
        }

        return self::normalizeBooleanValue($value);
    }

    /**
     * Normalizes a boolean environment variable/constant name/CLI command option.
     *
     * Truthy/falsy values include `on`/`off`, `yes`/`no`, `1`/`0`, and `true`/`false` (case-insensitive).
     */
    public static function normalizeBooleanValue(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === 1) {
            return (bool) $value;
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    /**
     * Returns a config array for a given class, based on any environment variables or PHP constants named based on its
     * public properties.
     *
     * Environment variable/PHP constant names must be capitalized, SNAKE_CASED versions of the object’s property names,
     * possibly with a given prefix.
     *
     * For example, if an object has a `fooBar` property, and `X`/`X_` is passed as the prefix, the resulting array
     * may contain a `fooBar` key set to an `X_FOO_BAR` environment variable value, if it exists.
     *
     * @param  class-string  $class  The class name
     * @param  string|null  $prefix  The environment variable name prefix
     *
     * @phpstan-return array<string, mixed>
     */
    public static function config(string $class, ?string $prefix = null): array
    {
        $prefix = when(is_null($prefix), '', Str::finish($prefix, '_'));

        $envNames = self::$configEnvNames[$class] ??= Utils::getPublicReflectionProperties($class)
            ->mapWithKeys(fn (ReflectionProperty $property): array => [$property->name => self::nameForSetting($property)])
            ->all();

        $config = [];

        foreach ($envNames as $property => $envName) {
            $value = self::get($prefix.$envName);

            if ($value !== null) {
                $config[$property] = $value;
            }
        }

        return $config;
    }

    /**
     * Returns the environment variable name without its prefix. Pass the property to honor its `#[EnvName]`.
     *
     * @internal
     */
    public static function nameForSetting(string|ReflectionProperty $property): string
    {
        if ($property instanceof ReflectionProperty) {
            $attribute = $property->getAttributes(EnvName::class)[0] ?? null;
            if ($attribute !== null) {
                return $attribute->newInstance()->name;
            }

            $property = $property->name;
        }

        if (preg_match('/[^a-zA-Z0-9_]/', $property)) {
            return str($property)->snake()->upper()->value();
        }

        return strtoupper(preg_replace('/(.)(?=[A-Z])/', '$1_', $property));
    }
}
