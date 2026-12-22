<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\helpers;

use Closure;
use Craft;
use craft\attributes\EnvName;
use craft\behaviors\SessionBehavior;
use craft\cache\FileCache;
use craft\config\DbConfig;
use craft\db\Command;
use craft\db\Connection;
use craft\db\mysql\Schema as MysqlSchema;
use craft\db\pgsql\Schema as PgsqlSchema;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\enums\LicenseKeyStatus;
use craft\errors\InvalidPluginException;
use craft\errors\MissingComponentException;
use craft\helpers\Session as SessionHelper;
use craft\i18n\Locale;
use craft\mail\Mailer;
use craft\mail\Message;
use craft\mail\transportadapters\Sendmail;
use craft\models\MailSettings;
use craft\services\ProjectConfig as ProjectConfigService;
use craft\web\AssetManager;
use craft\web\Request;
use craft\web\Request as WebRequest;
use craft\web\Response as WebResponse;
use craft\web\Session;
use craft\web\User as WebUser;
use craft\web\View;
use HTMLPurifier_Encoder;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\Process\PhpExecutableFinder;
use yii\base\Event;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\base\InvalidValueException;
use yii\db\Exception as DbException;
use yii\helpers\Inflector;
use yii\mutex\FileMutex;
use yii\mutex\MysqlMutex;
use yii\mutex\PgsqlMutex;
use yii\web\JsonParser;

/**
 * App helper.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class App
{
    /**
     * @internal
     */
    public const CACHE_KEY_LICENSE_INFO = 'licenseInfo';
    /**
     * @internal
     */
    public const CACHE_KEY_LICENSE_INFO_HOST = 'licenseInfoHost';

    private static bool $_iconv;

    /**
     * @var string[]
     * @see isPathAllowed()
     */
    private static array $_basePaths;

    /**
     * @var string[]
     */
    private static array $_secrets;

    /**
     * Returns whether Dev Mode is enabled.
     *
     * @since 4.0.0
     */
    public static function devMode(): bool
    {
        return YII_DEBUG;
    }

    /**
     * Returns an environment-specific value.
     *
     * Values will be looked for in the following places:
     *
     * 1. “Secret” values returned by a PHP file identified by a `CRAFT_SECRETS_PATH` environment variable
     * 2. Environment variables stored in `$_SERVER`
     * 3. Environment variables returned by `getenv()`
     * 4. PHP constants
     *
     * If the value cannot be found, `null` will be returned.
     *
     * @param string $name The name to search for.
     * @return mixed The value, or `null` if not found.
     * @throws Exception
     * @since 3.4.18
     */
    public static function env(string $name): mixed
    {
        if (!isset(self::$_secrets)) {
            // set it to an empty array initially, so the nested env() call doesn’t cause infinite recursion
            self::$_secrets = [];
            $secretsPath = static::env('CRAFT_SECRETS_PATH');
            if ($secretsPath && is_file($secretsPath)) {
                self::$_secrets = require $secretsPath;
            }
        }

        if (isset(self::$_secrets[$name])) {
            return static::normalizeValue(self::$_secrets[$name]);
        }

        if (isset($_SERVER[$name])) {
            return static::normalizeValue($_SERVER[$name]);
        }

        if (($env = getenv($name)) !== false) {
            $value = static::normalizeValue($env);
            if (is_string($value)) {
                // parse nested variables
                return self::parseNestedEnv($value);
            }
            return $value;
        }

        if (defined($name)) {
            return static::normalizeValue(constant($name));
        }

        return null;
    }

    private static function parseNestedEnv(string $value): string
    {
        return preg_replace_callback('/\$\{(\w+)}/', fn (array $m): mixed => static::env($m[1]), $value);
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
     * @param class-string $class The class name
     * @param string|null $envPrefix The environment variable name prefix
     * @return array<string, mixed>
     * @since 4.0.0
     */
    public static function envConfig(string $class, ?string $envPrefix = null): array
    {
        $envPrefix = $envPrefix !== null ? StringHelper::ensureRight($envPrefix, '_') : '';
        $properties = (new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC);
        $envConfig = [];

        foreach ($properties as $prop) {
            if ($prop->isStatic()) {
                continue;
            }

            $envName = null;

            foreach ($prop->getAttributes(EnvName::class) as $attribute) {
                /** @var EnvName $envName */
                $envName = $attribute->newInstance();
                $envName = $envName->name;
                break;
            }

            if (!$envName) {
                $envName = strtoupper(StringHelper::toSnakeCase($prop->getName()));
            }

            $envValue = static::env(sprintf('%s%s', $envPrefix, $envName));

            if ($envValue !== null) {
                $envConfig[$prop->getName()] = $envValue;
            }
        }

        return $envConfig;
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
     * $value1 = App::parseEnv('$SMTP_PASSWORD');
     * $value2 = App::parseEnv('@webroot');
     * ```
     *
     * @return string|bool|null The parsed value, or the original value if it didn’t
     * reference an environment variable and/or alias.
     * @since 3.7.29
     */
    public static function parseEnv(?string $value): bool|string|null
    {
        if ($value === null || $value === '') {
            return $value;
        }

        // …${VAR}…
        $value = self::parseNestedEnv($value);

        // $VAR
        if (preg_match('/^\$(\w+)$/', $value, $m)) {
            $result = self::env($m[1]);

            if (is_bool($result)) {
                return $result;
            }

            $result = (string)$result;

            if ($result === '') {
                return null;
            }

            // the value could itself reference an alias (e.g. `@root/storage/rebrand`)
            if (str_starts_with($result, '@')) {
                return Craft::getAlias($result, false) ?: $result;
            }

            return $result;
        }

        // …/$VAR/…
        $value = preg_replace_callback('/(?<=^|\/)\$(\w+)(?=$|\/)/', function (array $m): string {
            $result = self::env($m[1]);

            if (is_bool($result)) {
                return $result ? 'true' : 'false';
            }

            // todo: remove this in v6
            if ($result === '') {
                $result = '__EMPTY__';
            }

            return (string)$result;
        }, $value);

        if ($value === '') {
            return null;
        }

        // todo: remove this in v6
        $value = str_replace('__EMPTY__', '', $value);

        if (str_starts_with($value, '@')) {
            return Craft::getAlias($value, false) ?: $value;
        }

        return $value;
    }

    /**
     * Checks if a string references an environment variable (`$VARIABLE_NAME`) and returns the referenced
     * boolean value, or `null` if a boolean value can’t be determined.
     *
     * ---
     *
     * ```php
     * $status = App::parseBooleanEnv('$SYSTEM_STATUS') ?? false;
     * ```
     *
     * @since 3.7.29
     */
    public static function parseBooleanEnv(mixed $value): ?bool
    {
        if (is_string($value)) {
            $value = static::parseEnv($value);
        }

        return static::normalizeBooleanValue($value);
    }

    /**
     * Returns a CLI command option from `argv`, or `null` if it wasn’t passed.
     *
     * Supported option syntaxes are:
     *
     * - `name=value`
     * - `name value`
     * - `name` (implies `true`)
     *
     * `name` must begin with `--` or `-`. Other values will be rejected.
     *
     * If the value is numeric, a float or int will be returned.
     *
     * If the value is `true` or `false`, a boolean will be returned.
     *
     * If the option has no value (either because the following item begins with `-` or it’s the last item),
     * `true` will be returned.
     *
     * @param string $name The option name, beginning with `--` or `-`
     * @param bool $unset Whether the option should be removed from `argv` if found
     * @since 4.0.0
     */
    public static function cliOption(string $name, bool $unset = false): string|float|int|bool|null
    {
        if (!preg_match('/^--?[\w-]+$/', $name)) {
            throw new InvalidArgumentException("Invalid CLI option name: $name");
        }

        if (empty($_SERVER['argv'])) {
            return null;
        }

        // We shouldn’t count on array being perfectly indexed
        $keys = array_keys($_SERVER['argv']);
        $nameLen = strlen($name);

        foreach ($keys as $i => $key) {
            $item = $_SERVER['argv'][$key];
            $nextKey = $keys[$i + 1] ?? null;

            if ($item === $name) {
                $nextItem = $nextKey !== null ? ($_SERVER['argv'][$nextKey] ?? null) : null;
                if ($nextItem !== null && $nextItem[0] !== '-') {
                    $value = $nextItem;
                    $unsetNext = true;
                } else {
                    $value = true;
                }
            } elseif (str_starts_with($item, "$name=")) {
                $value = substr($item, $nameLen + 1);
            } else {
                continue;
            }

            if ($unset) {
                unset($_SERVER['argv'][$key]);
                if (isset($unsetNext)) {
                    unset($_SERVER['argv'][$nextKey]);
                }
                $_SERVER['argv'] = array_values($_SERVER['argv']);
            }

            return static::normalizeValue($value);
        }

        return null;
    }

    /**
     * Returns an array of all known Craft editions’ IDs.
     *
     * @return int[] All the known Craft editions’ IDs.
     * @deprecated in 5.0.0. [[CmsEdition::cases()]] should be used instead.
     */
    public static function editions(): array
    {
        return array_map(fn (CmsEdition $edition) => $edition->value, CmsEdition::cases());
    }

    /**
     * Returns the handle of the given Craft edition.
     *
     * @param int $edition An edition’s ID.
     * @return string The edition’s handle.
     * @throws InvalidArgumentException if $edition is invalid
     * @since 3.1.0
     * @deprecated in 5.0.0. [[CmsEdition::handle()]] should be used instead.
     */
    public static function editionHandle(int $edition): string
    {
        $handle = CmsEdition::tryFrom($edition)?->handle();
        if ($handle === null) {
            throw new InvalidArgumentException("Invalid edition ID: $edition");
        }
        return $handle;
    }

    /**
     * Returns the name of the given Craft edition.
     *
     * @param int $edition An edition’s ID.
     * @return string The edition’s name.
     * @throws InvalidArgumentException if $edition is invalid
     * @deprecated in 5.0.0. [[CmsEdition::name]] should be used instead.
     */
    public static function editionName(int $edition): string
    {
        $name = CmsEdition::tryFrom($edition)?->name;
        if ($name === null) {
            throw new InvalidArgumentException("Invalid edition ID: $edition");
        }
        return $name;
    }

    /**
     * Returns the ID of a Craft edition by its handle.
     *
     * @param string $handle An edition’s handle
     * @return int The edition’s ID
     * @throws InvalidArgumentException if $handle is invalid
     * @since 3.1.0
     * @deprecated in 5.0.0. [[CmsEdition::fromHandle()]] should be used instead.
     */
    public static function editionIdByHandle(string $handle): int
    {
        return CmsEdition::fromHandle($handle)->value;
    }

    /**
     * Returns whether an edition is valid.
     *
     * @param mixed $edition An edition’s ID (or is it?)
     * @return bool Whether $edition is a valid edition ID.
     * @deprecated in 5.0.0. [[CmsEdition::tryFrom()]] should be used instead.
     */
    public static function isValidEdition(mixed $edition): bool
    {
        return (
            is_numeric($edition) &&
            CmsEdition::tryFrom((int)$edition) !== null
        );
    }

    /**
     * Returns the PHP version, without the distribution info.
     */
    public static function phpVersion(): string
    {
        return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
    }

    /**
     * Returns a PHP extension version, without the distribution info.
     *
     * @param string $name The extension name
     */
    public static function extensionVersion(string $name): string
    {
        $version = phpversion($name);
        return static::normalizeVersion($version);
    }

    /**
     * Normalizes an environment variable/constant name/CLI command option.
     *
     * It converts the following:
     *
     * - `'true'` → `true`
     * - `'false'` → `false`
     * - Numeric string → integer or float
     *
     * @since 4.0.0
     */
    public static function normalizeValue(mixed $value): mixed
    {
        if (is_string($value)) {
            switch (strtolower($value)) {
                case 'true':
                    return true;
                case 'false':
                    return false;
                case 'null':
                    return null;
            }

            if (Number::isIntOrFloat($value)) {
                $intOrFloat = Number::toIntOrFloat($value);
                // make sure we didn't lose any precision
                if ((string)$intOrFloat === $value) {
                    return $intOrFloat;
                }
            }
        }

        return $value;
    }

    /**
     * Normalizes a boolean environment variable/constant name/CLI command option.
     *
     * Truthy/falsy values include `on`/`off`, `yes`/`no`, `1`/`0`, and `true`/`false` (case-insensitive).
     *
     * @since 5.9.11
     */
    public static function normalizeBooleanValue(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === 1) {
            return (bool)$value;
        }

        if (!is_string($value) || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    /**
     * Removes distribution info from a version string, and returns the highest version number found in the remainder.
     */
    public static function normalizeVersion(string $version): string
    {
        // Strip out the distribution info
        $versionPattern = '\d[\d.]*(-(dev|alpha|beta|rc)(\.?\d[\d.]*)?)?';
        if (!preg_match("/^((v|version\s*)?$versionPattern-?)+/i", $version, $match)) {
            return '';
        }
        $version = $match[0];

        // Return the highest version
        preg_match_all("/$versionPattern/i", $version, $matches, PREG_SET_ORDER);
        $versions = array_map(fn (array $match): string => $match[0], $matches);
        usort($versions, fn ($a, $b): int => match (true) {
            version_compare($a, $b, '<') => 1,
            version_compare($a, $b, '>') => -1,
            default => 0,
        });
        return reset($versions) ?: '';
    }

    /**
     * Retrieves a bool PHP config setting and normalizes it to an actual bool.
     *
     * @param string $var The PHP config setting to retrieve.
     * @return bool Whether it is set to the php.ini equivalent of `true`.
     */
    public static function phpConfigValueAsBool(string $var): bool
    {
        $value = trim(ini_get($var));

        // Supposedly “On” values will always be normalized to '1' but who can trust PHP...
        return ($value === '1' || strtolower($value) === 'on');
    }

    /**
     * Retrieves a disk size PHP config setting and normalizes it into bytes.
     *
     * @param string $var The PHP config setting to retrieve.
     * @return int|float The value normalized into bytes.
     * @since 3.0.38
     */
    public static function phpConfigValueInBytes(string $var): float|int
    {
        $value = trim(ini_get($var));
        return static::phpSizeToBytes($value);
    }

    /**
     * Normalizes a PHP file size into bytes.
     *
     * @param string $value The file size expressed in PHP config value notation
     * @return int|float The value normalized into bytes.
     * @since 3.6.0
     */
    public static function phpSizeToBytes(string $value): float|int
    {
        $unit = strtolower(substr($value, -1, 1));
        $value = (int)$value;

        switch ($unit) {
            case 'g':
                $value *= 1024;
            // no break
            case 'm':
                $value *= 1024;
            // no break
            case 'k':
                $value *= 1024;
        }

        return $value;
    }

    /**
     * Retrieves a file path PHP config setting and normalizes it to an array of paths.
     *
     * @param string $var The PHP config setting to retrieve
     * @return string[] The normalized paths
     * @since 3.7.34
     */
    public static function phpConfigValueAsPaths(string $var): array
    {
        return static::normalizePhpPaths(ini_get($var));
    }

    /**
     * Normalizes a PHP path setting to an array of paths
     *
     * @param string $value The PHP path setting value
     * @return string[] The normalized paths
     * @since 3.7.34
     */
    public static function normalizePhpPaths(string $value): array
    {
        // semicolons are used to separate paths on Windows; everything else uses colons
        $value = str_replace(';', ':', trim($value));

        if ($value === '') {
            return [];
        }

        $paths = [];

        foreach (explode(':', $value) as $path) {
            $path = trim($path);

            // Parse ${ENV_VAR}s
            try {
                $path = preg_replace_callback('/\$\{(.*?)\}/', function (array $match) {
                    $env = App::env($match[1]);
                    if ($env === false) {
                        throw new InvalidValueException();
                    }
                    return $env;
                }, $path);
            } catch (InvalidValueException) {
                // References an env var that doesn’t exist
                continue;
            }

            // '.' => working dir
            if ($path === '.' || str_starts_with($path, './') || str_starts_with($path, '.\\')) {
                $path = getcwd() . substr($path, 1);
            }

            // Normalize
            $paths[] = FileHelper::normalizePath($path);
        }

        return $paths;
    }

    /**
     * Returns whether the given path is within PHP’s `open_basedir` setting.
     *
     * @since 3.7.34
     */
    public static function isPathAllowed(string $path): bool
    {
        if (!isset(self::$_basePaths)) {
            self::$_basePaths = static::phpConfigValueAsPaths('open_basedir');
        }

        if (!self::$_basePaths) {
            return true;
        }

        $path = FileHelper::normalizePath($path);

        foreach (self::$_basePaths as $basePath) {
            if (str_starts_with($path, $basePath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the path to a PHP executable which should be used by sub processes.
     *
     * @return string|null The PHP executable path, or `null` if it can’t be determined.
     * @since 4.5.6
     */
    public static function phpExecutable(): ?string
    {
        // If PHP_BINARY was set to $_SERVER, update the environment variable to match
        if (isset($_SERVER['PHP_BINARY']) && $_SERVER['PHP_BINARY'] !== getenv('PHP_BINARY')) {
            putenv(sprintf('PHP_BINARY=%s', $_SERVER['PHP_BINARY']));
        }

        if (
            getenv('PHP_BINARY') === false &&
            /** @phpstan-ignore-next-line */
            PHP_BINARY &&
            PHP_SAPI === 'cgi-fcgi' &&
            str_ends_with(PHP_BINARY, 'php-cgi')
        ) {
            // See if a `php` file exists alongside `php-cgi`, and if so, use that
            $file = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php';
            if (@is_executable($file) && !@is_dir($file)) {
                return $file;
            }
        }

        return (new PhpExecutableFinder())->find() ?: null;
    }

    /**
     * Tests whether ini_set() works.
     *
     * @since 3.0.40
     */
    public static function testIniSet(): bool
    {
        $oldValue = ini_get('memory_limit');
        $oldBytes = static::phpConfigValueInBytes('memory_limit');

        // When the old value is not equal to '-1', add 1MB to the limit set at the moment
        if ($oldBytes === -1) {
            $testBytes = 1024 * 1024 * 442;
        } else {
            $testBytes = $oldBytes + 1024 * 1024;
        }

        $testValue = sprintf('%sM', ceil($testBytes / (1024 * 1024)));
        /** @phpstan-ignore-next-line */
        set_error_handler(function (): void {
        });
        $result = ini_set('memory_limit', $testValue);
        $newValue = ini_get('memory_limit');
        ini_set('memory_limit', $oldValue);
        restore_error_handler();

        // ini_set can return false or an empty string depending on your php version / FastCGI.
        // If ini_set has been disabled in php.ini, the value will be null because of our muted error handler
        return !in_array($result, [null, false, '', $newValue], true);
    }

    /**
     * Returns whether the server has a valid version of the iconv extension installed.
     */
    public static function checkForValidIconv(): bool
    {
        // Check if iconv is installed. Note we can't just use HTMLPurifier_Encoder::iconvAvailable() because they
        // don't consider iconv "installed" if it's there but "unusable".
        return self::$_iconv ?? (self::$_iconv = (function_exists('iconv') && HTMLPurifier_Encoder::testIconvTruncateBug() === HTMLPurifier_Encoder::ICONV_OK));
    }

    /**
     * Returns whether the server supports IDNA ASCII strings.
     *
     * @since 3.7.9
     */
    public static function supportsIdn(): bool
    {
        return defined('INTL_IDNA_VARIANT_UTS46');
    }

    /**
     * Returns a humanized class name.
     *
     * @param class-string $class
     */
    public static function humanizeClass(string $class): string
    {
        $classParts = explode('\\', $class);

        return strtolower(Inflector::camel2words(array_pop($classParts)));
    }

    /**
     * Sets PHP’s memory limit to the maximum specified by the
     * <config5:phpMaxMemoryLimit> config setting, and gives the script an
     * unlimited amount of time to execute.
     */
    public static function maxPowerCaptain(): void
    {
        // Don't mess with the memory_limit, even at the config's request, if it's already set to -1 or >= 1.5GB
        $memoryLimit = static::phpConfigValueInBytes('memory_limit');
        if ($memoryLimit !== -1 && $memoryLimit < 1024 * 1024 * 1536) {
            $maxMemoryLimit = Craft::$app->getConfig()->getGeneral()->phpMaxMemoryLimit;
            @ini_set('memory_limit', $maxMemoryLimit ?: '1536M');
        }

        // Try to reset time limit
        if (!function_exists('set_time_limit') || !@set_time_limit(0)) {
            Craft::warning('set_time_limit() is not available', __METHOD__);
        }
    }

    /**
     * Calls the given closure with all error reporting silenced, and returns its response.
     *
     * @param int|null $mask Error levels to suppress, default value NULL indicates all warnings and below.
     * @since 5.0.0
     */
    public static function silence(Closure|string $callable, ?int $mask = null): mixed
    {
        // loosely based on Composer\Util\Silencer
        $mask ??= E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED | E_STRICT;

        $old = error_reporting();
        error_reporting($old & ~$mask);

        try {
            $returnType = (new ReflectionFunction($callable))->getReturnType();
            if ($returnType instanceof ReflectionNamedType && $returnType->getName() === 'void') {
                $callable();
                return null;
            }
            return $callable();
        } finally {
            error_reporting($old);
        }
    }

    public static function licenseKey(): ?string
    {
        if (defined('CRAFT_LICENSE_KEY')) {
            $licenseKey = CRAFT_LICENSE_KEY;
        } else {
            $path = Craft::$app->getPath()->getLicenseKeyPath();

            // Check to see if the key exists
            if (!is_file($path)) {
                return null;
            }

            $licenseKey = file_get_contents($path);
        }

        $licenseKey = trim(preg_replace('/[\r\n]+/', '', $licenseKey));

        if (strlen($licenseKey) !== 250) {
            return null;
        }

        return $licenseKey;
    }

    /**
     * Returns the backtrace as a string (omitting the final frame where this method was called).
     *
     * @param int $limit The max number of stack frames to be included (0 means no limit)
     * @since 3.0.13
     */
    public static function backtrace(int $limit = 0): string
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $limit ? $limit + 1 : 0);
        array_shift($frames);
        $trace = '';

        foreach ($frames as $i => $frame) {
            $trace .= ($i !== 0 ? "\n" : '') .
                '#' . $i . ' ' .
                (isset($frame['file']) ? sprintf('%s%s: ', $frame['file'], isset($frame['line']) ? "({$frame['line']})" : '') : '') .
                ($frame['class'] ?? '') .
                ($frame['type'] ?? '') .
                /** @phpstan-ignore-next-line */
                (isset($frame['function']) ? "{$frame['function']}()" : '');
        }

        return $trace;
    }

    /**
     * Returns whether Craft is running on an environment with ephemeral storage.
     *
     * @since 3.4.0
     */
    public static function isEphemeral(): bool
    {
        return static::normalizeBooleanValue(static::env('CRAFT_EPHEMERAL')) ?? false;
    }

    /**
     * Returns whether Craft is running in a [DDEV](https://ddev.com) project.
     *
     * @since 5.13.0
     */
    public static function isDdev(): bool
    {
        return static::normalizeBooleanValue(static::env('IS_DDEV_PROJECT')) ?? false;
    }

    /**
     * Returns a Craft console command, as it should be run from a terminal for the current environment.
     *
     * ```php
     * App::craftCommand('oauth/generate-keys'); // php craft oauth/generate-keys, or ddev craft oauth/generate-keys on DDEV
     * ```
     *
     * @param string $command The command and its arguments, without the `craft` executable
     * @since 5.13.0
     */
    public static function craftCommand(string $command): string
    {
        return (static::isDdev() ? 'ddev craft' : 'php craft') . " $command";
    }

    /**
     * Returns a Composer command, as it should be run from a terminal for the current environment.
     *
     * ```php
     * App::composerCommand('install'); // composer install, or ddev composer install on DDEV
     * ```
     *
     * @param string $command The command and its arguments, without the `composer` executable
     * @since 5.13.0
     */
    public static function composerCommand(string $command): string
    {
        return (static::isDdev() ? 'ddev composer' : 'composer') . " $command";
    }

    /**
     * Returns whether Craft is running on a Windows environment
     *
     * @since 5.0.0
     */
    public static function isWindows(): bool
    {
        return defined('PHP_WINDOWS_VERSION_BUILD');
    }

    /**
     * Returns whether Craft is logging to stdout/stderr.
     *
     * @since 4.0.0
     */
    public static function isStreamLog(): bool
    {
        return static::normalizeBooleanValue(static::env('CRAFT_STREAM_LOG')) ?? false;
    }

    /**
     * Returns whether Craft is being run from a TTY terminal.
     *
     * This is copied verbatim from `Composer\Util\Platform::isTty()`. Full credit to Nils Adermann and Jordi Boggiano.
     *
     * @param resource|null $fd Open file descriptor or `null`. Defaults to `STDOUT`.
     * @since 5.4.8
     */
    public static function isTty($fd = null): bool
    {
        if ($fd === null) {
            $fd = defined('STDOUT') ? STDOUT : fopen('php://stdout', 'w');
            if ($fd === false) {
                return false;
            }
        }

        // detect msysgit/mingw and assume this is a tty because detection
        // does not work correctly, see https://github.com/composer/composer/issues/9690
        if (in_array(strtoupper(self::env('MSYSTEM') ?: ''), ['MINGW32', 'MINGW64'], true)) {
            return true;
        }

        // modern cross-platform function, includes the fstat
        // fallback so if it is present we trust it
        if (function_exists('stream_isatty')) {
            return stream_isatty($fd);
        }

        // only trusting this if it is positive, otherwise prefer fstat fallback
        if (function_exists('posix_isatty') && posix_isatty($fd)) {
            return true;
        }

        $stat = @fstat($fd);
        // Check if formatted mode is S_IFCHR
        return $stat && 0020000 === ($stat['mode'] & 0170000);
    }

    // App component configs
    // -------------------------------------------------------------------------

    /**
     * Returns the `assetManager` component config for web requests.
     *
     * @since 3.0.18
     */
    public static function assetManagerConfig(): array
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();

        return [
            'class' => AssetManager::class,
            'basePath' => $generalConfig->resourceBasePath,
            'baseUrl' => $generalConfig->resourceBaseUrl,
            'fileMode' => $generalConfig->defaultFileMode,
            'dirMode' => $generalConfig->defaultDirMode,
            'appendTimestamp' => true,
        ];
    }

    /**
     * Returns the `cache` component config.
     *
     * @since 3.0.18
     */
    public static function cacheConfig(): array
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();

        return [
            'class' => FileCache::class,
            'keyPrefix' => Craft::$app->id,
            'cachePath' => Craft::$app->getPath()->getCachePath(),
            'fileMode' => $generalConfig->defaultFileMode,
            'dirMode' => $generalConfig->defaultDirMode,
            'defaultDuration' => $generalConfig->cacheDuration,
        ];
    }

    /**
     * Returns the `db` component config.
     *
     * @param DbConfig|null $dbConfig The database config settings
     * @since 3.0.18
     */
    public static function dbConfig(?DbConfig $dbConfig = null): array
    {
        $dbConfig ??= Craft::$app->getConfig()->getDb();

        $driver = $dbConfig->dsn ? Db::parseDsn($dbConfig->dsn, 'driver') : Connection::DRIVER_MYSQL;

        if ($driver === Connection::DRIVER_MYSQL) {
            $schemaConfig = [
                'class' => MysqlSchema::class,
            ];
        } else {
            $schemaConfig = [
                'class' => PgsqlSchema::class,
                'defaultSchema' => $dbConfig->schema,
            ];
        }

        $config = [
            'class' => Connection::class,
            'driverName' => $driver,
            'dsn' => $dbConfig->dsn,
            'username' => $dbConfig->user,
            'password' => $dbConfig->password,
            'charset' => $dbConfig->getCharset(),
            'tablePrefix' => $dbConfig->tablePrefix ?? '',
            'enableLogging' => static::devMode(),
            'enableProfiling' => static::devMode(),
            'schemaMap' => [
                $driver => $schemaConfig,
            ],
            'commandMap' => [
                $driver => Command::class,
            ],
            'attributes' => $dbConfig->attributes,
            'enableSchemaCache' => !static::devMode(),
        ];

        if ($driver === Connection::DRIVER_PGSQL && $dbConfig->setSchemaOnConnect && $dbConfig->schema) {
            $config['on afterOpen'] = function (Event $event) use ($dbConfig): void {
                /** @var Connection $db */
                $db = $event->sender;
                $db->createCommand("SET search_path TO $dbConfig->schema;")->execute();
            };
        }

        return $config;
    }

    /**
     * Returns the system email settings.
     *
     * @since 3.1.0
     */
    public static function mailSettings(): MailSettings
    {
        $settings = Craft::$app->getProjectConfig()->get('email') ?? [];
        return new MailSettings($settings);
    }

    /**
     * Returns the `mailer` component config.
     *
     * @param MailSettings|null $settings The system mail settings
     * @return array{class:class-string<Mailer>}
     * @since 3.0.18
     */
    public static function mailerConfig(?MailSettings $settings = null): array
    {
        $settings ??= static::mailSettings();

        try {
            $adapter = MailerHelper::createTransportAdapter($settings->transportType, $settings->transportSettings);
        } catch (MissingComponentException) {
            // Fallback to the PHP mailer
            $adapter = new Sendmail();
        }

        return [
            'class' => Mailer::class,
            'messageClass' => Message::class,
            'from' => [
                App::parseEnv($settings->fromEmail) => App::parseEnv($settings->fromName),
            ],
            'replyTo' => App::parseEnv($settings->replyToEmail),
            'template' => App::parseEnv($settings->template),
            'siteOverrides' => $settings->siteOverrides,
            'transport' => $adapter->defineTransport(),
        ];
    }

    /**
     * Returns a database-based mutex driver config.
     *
     * @since 4.6.0
     */
    public static function dbMutexConfig(): array
    {
        if (Craft::$app->getDb()->getIsMysql()) {
            return [
                'class' => MysqlMutex::class,
                'db' => 'db2',
                'keyPrefix' => Craft::$app->getEnvId(),
            ];
        }

        return [
            'class' => PgsqlMutex::class,
            'db' => 'db2',
        ];
    }

    /**
     * Returns a file-based mutex driver config.
     *
     * ::: tip
     * If you were calling this to override the [[\yii\mutex\FileMutex::$isWindows]] property, note that
     * overriding the `mutex` component may no longer be necessary, as Craft no longer uses a mutex
     * when Dev Mode is enabled.
     * :::
     *
     * @since 3.0.18
     * @deprecated in 4.6.0
     */
    public static function mutexConfig(): array
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();

        return [
            'class' => FileMutex::class,
            'fileMode' => $generalConfig->defaultFileMode,
            'dirMode' => $generalConfig->defaultDirMode,
        ];
    }

    /**
     * Returns the `projectConfig` component config.
     */
    public static function projectConfigConfig(): array
    {
        return [
            'class' => ProjectConfigService::class,
            'readOnly' => Craft::$app->getIsInstalled() && !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'writeYamlAutomatically' => !self::isEphemeral(),
        ];
    }

    /**
     * Returns the `session` component config for web requests.
     *
     * @since 3.0.18
     */
    public static function sessionConfig(): array
    {
        $stateKeyPrefix = md5('Craft.' . Session::class . '.' . Craft::$app->getEnvId());

        return [
            'class' => Session::class,
            'as session' => SessionBehavior::class,
            'flashParam' => $stateKeyPrefix . '__flash',
            'authAccessParam' => $stateKeyPrefix . '__auth_access',
            'name' => Craft::$app->getConfig()->getGeneral()->phpSessionName,
            'cookieParams' => Craft::cookieConfig(),
        ];
    }

    /**
     * Returns the `user` component config for web requests.
     *
     * @since 3.0.18
     */
    public static function userConfig(): array
    {
        $configService = Craft::$app->getConfig();
        $generalConfig = $configService->getGeneral();
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest() || $request->getIsSiteRequest()) {
            $loginUrl = UrlHelper::siteUrl($generalConfig->getLoginPath());
        } else {
            $loginUrl = UrlHelper::cpUrl(Request::CP_PATH_LOGIN);
        }

        $stateKeyPrefix = md5('Craft.' . WebUser::class . '.' . Craft::$app->getEnvId());

        return [
            'class' => WebUser::class,
            'identityClass' => User::class,
            'enableAutoLogin' => true,
            'autoRenewCookie' => true,
            'loginUrl' => $loginUrl,
            'authTimeout' => $generalConfig->userSessionDuration ?: null,
            'identityCookie' => Craft::cookieConfig(['name' => $stateKeyPrefix . '_identity']),
            'usernameCookie' => Craft::cookieConfig(['name' => $stateKeyPrefix . '_username']),
            'absoluteAuthTimeoutParam' => $stateKeyPrefix . '__absoluteExpire',
            'authTimeoutParam' => $stateKeyPrefix . '__expire',
            'idParam' => $stateKeyPrefix . '__id',
            'impersonatorIdParam' => $stateKeyPrefix . '__impersonator_id',
            'returnUrlParam' => $stateKeyPrefix . '__returnUrl',
            'tokenParam' => $stateKeyPrefix . '__token',
        ];
    }

    /**
     * Returns the `view` component config.
     *
     * @since 3.0.18
     */
    public static function viewConfig(): array
    {
        $config = [
            'class' => View::class,
        ];

        $request = Craft::$app->getRequest();
        if (!$request->getIsConsoleRequest()) {
            // Check these headers for site requests too, in case we're rendering a system fallback template
            $headers = $request->getHeaders();
            $config['registeredAssetBundles'] = array_filter(explode(',', $headers->get('X-Registered-Asset-Bundles', '')));
            $config['registeredJsFiles'] = array_filter(explode(',', $headers->get('X-Registered-Js-Files', '')));
        }

        return $config;
    }

    /**
     * Returns the `request` component config for web requests.
     *
     * @since 3.0.18
     */
    public static function webRequestConfig(): array
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();

        $config = [
            'class' => WebRequest::class,
            'enableCookieValidation' => true,
            'cookieValidationKey' => $generalConfig->securityKey,
            'enableCsrfValidation' => $generalConfig->enableCsrfProtection,
            'enableCsrfCookie' => $generalConfig->enableCsrfCookie,
            'csrfParam' => $generalConfig->csrfTokenName,
            'trustedHosts' => $generalConfig->trustedHosts,
            'parsers' => [
                'application/json' => JsonParser::class,
            ],
            'isCpRequest' => static::normalizeBooleanValue(static::env('CRAFT_CP')),
        ];

        if ($generalConfig->secureHeaders !== null) {
            $config['secureHeaders'] = $generalConfig->secureHeaders;
        }

        if ($generalConfig->ipHeaders !== null) {
            $config['ipHeaders'] = $generalConfig->ipHeaders;
        }

        if ($generalConfig->secureProtocolHeaders !== null) {
            $config['secureProtocolHeaders'] = $generalConfig->secureProtocolHeaders;
        }

        return $config;
    }

    /**
     * Returns the `response` component config for web requests.
     *
     * @since 3.3.0
     */
    public static function webResponseConfig(): array
    {
        $config = [
            'class' => WebResponse::class,
        ];

        // Default to JSON responses if running in headless mode
        if (
            Craft::$app->has('request', true) &&
            Craft::$app->getRequest()->getIsSiteRequest() &&
            Craft::$app->getConfig()->getGeneral()->headlessMode
        ) {
            $config['format'] = WebResponse::FORMAT_JSON;
        }

        return $config;
    }

    /**
     * Creates a locale object that should be used for date and number formatting.
     *
     * @since 3.6.0
     */
    public static function createFormattingLocale(): Locale
    {
        $i18n = Craft::$app->getI18n();

        if (Craft::$app->getRequest()->getIsCpRequest() && !Craft::$app->getResponse()->isSent) {
            // Is someone logged in?
            if (
                Craft::$app->getIsInstalled() &&
                ($id = SessionHelper::get(Craft::$app->getUser()->idParam))
            ) {
                // If they have a preferred locale, use it
                $usersService = Craft::$app->getUsers();
                if (($locale = $usersService->getUserPreference($id, 'locale')) !== null) {
                    return $i18n->getLocaleById($locale);
                }

                // Otherwise see if they have a preferred language
                if (
                    ($language = $usersService->getUserPreference($id, 'language')) !== null &&
                    $i18n->validateAppLocaleId($language)
                ) {
                    return $i18n->getLocaleById($language);
                }
            }

            // If the defaultCpLocale setting is set, go with that
            $generalConfig = Craft::$app->getConfig()->getGeneral();
            if ($generalConfig->defaultCpLocale) {
                return $i18n->getLocaleById($generalConfig->defaultCpLocale);
            }
        }

        // Default to the application locale
        return Craft::$app->getLocale();
    }

    /**
     * Returns all known licensing issues.
     *
     * @param string[]|bool|null $only The issue types to return
     * @return array{0:string,1:string,2:array|null}[]
     * @internal
     */
    public static function licensingIssues(array|bool|null $only = null, bool $fetch = false): array
    {
        // maintain BC support for $withUnresolvables
        // todo: remove support for true/false
        if (is_bool($only)) {
            if ($only) {
                $only = null;
            } else {
                $only = [
                    LicenseKeyStatus::Trial->value,
                    LicenseKeyStatus::Astray->value,
                    'wrong_edition',
                ];
            }
        }

        $only ??= [
            LicenseKeyStatus::Invalid->value,
            LicenseKeyStatus::Trial->value,
            LicenseKeyStatus::Mismatched->value,
            LicenseKeyStatus::Astray->value,
            'wrong_edition',
        ];

        $updatesService = Craft::$app->getUpdates();
        $cache = Craft::$app->getCache();
        $isInfoCached = $cache->exists(App::CACHE_KEY_LICENSE_INFO) && $updatesService->getIsUpdateInfoCached();

        if (!$isInfoCached) {
            if (!$fetch) {
                return [];
            }

            $updatesService->getUpdates(true);
        }

        $issues = [];

        $allLicenseInfo = $cache->get(App::CACHE_KEY_LICENSE_INFO) ?: [];
        $licenseInfoHost = $cache->get(App::CACHE_KEY_LICENSE_INFO_HOST);
        $pluginsService = Craft::$app->getPlugins();
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $consoleUrl = rtrim(Craft::$app->getPluginStore()->craftIdEndpoint, '/');

        foreach ($allLicenseInfo as $handle => $licenseInfo) {
            $isCraft = $handle === 'craft';
            if ($isCraft) {
                $name = 'Craft';
                $editions = array_map(fn (CmsEdition $edition): string => $edition->handle(), CmsEdition::cases());
                $currentEdition = Craft::$app->edition->handle();
                $currentEditionName = Craft::$app->edition->name;
                $licensedEdition = isset($licenseInfo['edition']) ? CmsEdition::fromHandle($licenseInfo['edition']) : CmsEdition::Solo;
                $licenseEditionName = $licensedEdition->name;
                $version = Craft::$app->getVersion();
            } else {
                if (!str_starts_with($handle, 'plugin-')) {
                    continue;
                }
                $handle = StringHelper::removeLeft($handle, 'plugin-');

                try {
                    $pluginInfo = $pluginsService->getPluginInfo($handle);
                } catch (InvalidPluginException) {
                    continue;
                }

                $plugin = $pluginsService->getPlugin($handle);
                if (!$plugin) {
                    continue;
                }

                $name = $plugin->name;
                $editions = $plugin::editions();
                $currentEdition = $pluginInfo['edition'];
                $currentEditionName = ucfirst($currentEdition);
                $licenseEditionName = Html::encode(ucfirst($licenseInfo['edition'] ?? 'standard'));
                $version = $pluginInfo['version'];
            }

            $isMultiEdition = count($editions) > 1;

            if (
                $licenseInfo['status'] === LicenseKeyStatus::Invalid->value &&
                in_array(LicenseKeyStatus::Invalid->value, $only)
            ) {
                // invalid license
                $issues[] = [
                    $name,
                    Craft::t('app', 'The {name} license is invalid.', ['name' => $name]),
                    null,
                ];
            } elseif (
                $licenseInfo['status'] === LicenseKeyStatus::Trial->value &&
                in_array(LicenseKeyStatus::Trial->value, $only)
            ) {
                // trial license
                $issues[] = [
                    $isMultiEdition ? sprintf('%s %s', $name, $currentEditionName) : $name,
                    Craft::t('app', '{name} requires purchase.', ['name' => $name]),
                    array_filter([
                        'type' => $isCraft ? 'cms-edition' : 'plugin-edition',
                        'plugin' => !$isCraft ? $handle : null,
                        'licenseId' => $licenseInfo['id'],
                        'edition' => $currentEdition,
                    ]),
                ];
            } elseif (
                $licenseInfo['status'] === LicenseKeyStatus::Mismatched->value &&
                in_array(LicenseKeyStatus::Mismatched->value, $only)
            ) {
                if ($isCraft) {
                    // wrong domain. ignore if the cache wasn't saved from the same host name we're currently on
                    $request = Craft::$app->getRequest();
                    if ($licenseInfoHost && $request->getIsWebRequest() && $request->getHostName() === $licenseInfoHost) {
                        $licensedDomain = $cache->get('licensedDomain');
                        $domainLink = Html::a(Html::encode($licensedDomain), "http://$licensedDomain", [
                            'rel' => 'noopener',
                            'target' => '_blank',
                        ]);

                        if (defined('CRAFT_LICENSE_KEY')) {
                            $message = Craft::t('app', 'The Craft CMS license key in use belongs to {domain}', [
                                'domain' => $domainLink,
                            ]);
                        } else {
                            $keyPath = Craft::$app->getPath()->getLicenseKeyPath();

                            // If the license key path starts with the root project path, trim the project path off
                            $rootPath = Craft::getAlias('@root');
                            if (str_starts_with($keyPath, $rootPath . '/')) {
                                $keyPath = substr($keyPath, strlen($rootPath) + 1);
                            }

                            $message = Craft::t('app', 'The Craft CMS license located at {file} belongs to {domain}.', [
                                'file' => $keyPath,
                                'domain' => $domainLink,
                            ]);
                        }

                        $learnMoreLink = Html::a(Craft::t('app', 'Learn more'), 'https://craftcms.com/support/resolving-mismatched-licenses', [
                            'class' => 'go',
                        ]);
                        $issues[] = [$name, "$message $learnMoreLink", null];
                    }
                } else {
                    // wrong Craft install
                    $issues[] = [
                        $name,
                        Craft::t('app', 'The {name} license is attached to a different Craft CMS license. You can <a class="go" href="{detachUrl}">detach it in Craft Console</a> or <a class="go" href="{buyUrl}">buy a new license</a>.', [
                            'name' => $name,
                            'detachUrl' => "$consoleUrl/licenses/plugins/" . (int)$licenseInfo['id'],
                            'buyUrl' => Craft::$app->getUser()->getIsAdmin() && $generalConfig->allowAdminChanges
                                ? UrlHelper::cpUrl("plugin-store/buy/$handle/$currentEdition")
                                : "https://plugins.craftcms.com/$handle",
                        ]),
                        null,
                    ];
                }
            } elseif (
                $licenseInfo['edition'] !== $currentEdition &&
                in_array('wrong_edition', $only)
            ) {
                // wrong edition
                $message = Craft::t('app', '{name} is licensed for the {licenseEdition} edition, but the {currentEdition} edition is installed.', [
                    'name' => $name,
                    'licenseEdition' => $licenseEditionName,
                    'currentEdition' => $currentEditionName,
                ]);
                $currentEditionIdx = array_search($currentEdition, $editions, true);
                $licenseEditionIdx = array_search($licenseInfo['edition'], $editions, true);
                if ($currentEditionIdx !== false && $licenseEditionIdx !== false && $currentEditionIdx > $licenseEditionIdx) {
                    $issues[] = [
                        $isMultiEdition ? sprintf('%s %s', $name, $currentEditionName) : $name,
                        $message,
                        [
                            'type' => $isCraft ? 'cms-edition' : 'plugin-edition',
                            'edition' => $currentEdition,
                            'licenseId' => $licenseInfo['id'],
                        ],
                    ];
                }
            } elseif (
                $licenseInfo['status'] === LicenseKeyStatus::Astray->value &&
                in_array(LicenseKeyStatus::Astray->value, $only)
            ) {
                // updated too far
                $issues[] = [
                    sprintf('%s %s', $name, $version),
                    Craft::t('app', '{name} isn’t licensed to run version {version}.', [
                        'name' => $name,
                        'version' => $version,
                    ]),
                    array_filter([
                        'type' => $isCraft ? 'cms-renewal' : 'plugin-renewal',
                        'plugin' => !$isCraft ? $handle : null,
                        'licenseId' => $licenseInfo['id'],
                    ]),
                ];
            }
        }

        return $issues;
    }

    /**
     * Returns the license_shun cookie name.
     *
     * @internal
     */
    public static function licenseShunCookieName(): string
    {
        return sprintf('%s_license_shun', md5('Craft.' . WebUser::class . '.' . Craft::$app->id));
    }

    /**
     * Returns a hash of the given licensing issues.
     *
     * @internal
     * @param mixed[][] $issues
     */
    public static function licensingIssuesHash(array $issues): string
    {
        $resolveItems = array_map(fn (array $issue) => Json::encode($issue[2]), $issues);
        sort($resolveItems);
        return md5(implode('', $resolveItems));
    }

    /**
     * Configures an object with property values.
     *
     * This is identical to [[\BaseYii::configure()]], except this class is safe to be called during application
     * bootstrap, whereas `\BaseYii` is not.
     *
     * @param object $object the object to be configured
     * @param array $properties the property initial values given in terms of name-value pairs.
     * @since 5.3.0
     */
    public static function configure(object $object, array $properties): void
    {
        foreach ($properties as $name => $value) {
            $object->$name = $value;
        }
    }

    /**
     * Returns the path for a CP resource by its URI.
     *
     * @throws InvalidArgumentException
     * @since 5.9.15
     */
    public static function resourcePathByUri(string $uri): string
    {
        if (!Path::ensurePathIsContained($uri)) {
            throw new InvalidArgumentException("Invalid resource: $uri");
        }

        $assetManager = Craft::$app->getAssetManager();

        // If the file already exists, return that
        $path = "$assetManager->basePath/$uri";
        if (file_exists($path)) {
            return $path;
        }

        // Otherwise, publish it
        $slash = strpos($uri, '/');
        $hash = substr($uri, 0, $slash);
        $sourcePath = self::resourceSourcePathByHash($hash, $assetManager);

        if (!$sourcePath) {
            throw new InvalidArgumentException("Invalid resource: $uri");
        }

        $filePath = substr($uri, strlen($hash) + 1);

        // Publish the directory
        [$publishedDir] = $assetManager->publish(Craft::getAlias($sourcePath));

        $publishedPath = $publishedDir . DIRECTORY_SEPARATOR . $filePath;
        if (!file_exists($publishedPath)) {
            throw new InvalidArgumentException("$filePath does not exist.");
        }

        return $publishedPath;
    }

    /**
     * Returns the source path for a CP resource by its hash.
     *
     * @since 4.17.9
     */
    private static function resourceSourcePathByHash(string $hash, AssetManager $assetManager): string|false
    {
        try {
            return (new Query())
                ->select(['path'])
                ->from(Table::RESOURCEPATHS)
                ->where(['hash' => $hash])
                ->scalar();
        } catch (DbException) {
            // Craft isn't installed yet. See if it's cached as a fallback.
            return Craft::$app->getCache()->get($assetManager->getCacheKeyForPathHash($hash));
        }
    }

    /**
     * Normalizes an action or controller ID that Yii 2.0.55 and earlier accepted with a hyphen before a digit or
     * underscore, such as `step-2`, to the ID Yii accepts now, such as `step2`. IDs that Yii never accepted, such as
     * `-2fa`, are returned unchanged.
     *
     * @internal
     */
    public static function normalizeActionId(string $id): string
    {
        if (!preg_match('/^(?:[a-z0-9_]+-)*[a-z0-9_]+$/', $id)) {
            return $id;
        }

        return preg_replace('/-(?=[0-9_])/', '', $id);
    }

    /**
     * Creates a controller action, resolving IDs that Yii 2.0.55 and earlier accepted with a hyphen before a digit or
     * underscore. The action gets the normalized ID, so access checks see the same ID for either form, and the old
     * form is logged as deprecated.
     *
     * @param callable(string):(\yii\base\Action|null) $create The controller’s parent `createAction()` method
     * @internal
     */
    public static function createAction(\yii\base\Controller $controller, string $id, callable $create): ?\yii\base\Action
    {
        if ($id === '') {
            $id = $controller->defaultAction;
        }

        $action = $create($id);
        if ($action !== null) {
            return $action;
        }

        $normalizedId = static::normalizeActionId($id);
        if ($normalizedId === $id) {
            return null;
        }

        // Only restore inline actions, so the alias never runs an action from actions() that it didn't run before
        if (isset($controller->actions()[$normalizedId])) {
            return null;
        }

        $action = $create($normalizedId);
        if ($action === null) {
            return null;
        }

        // Yii's action filters match the action ID, so resolving the alias must not change which of them apply.
        // runAction() sets the requested and current actions before it attaches behaviors, so behaviors() sees them here too.
        $previousRequestedAction = Craft::$app->requestedAction;
        $previousAction = $controller->action;
        Craft::$app->requestedAction ??= $action;
        $controller->action = $action;
        try {
            $filtersMatch = self::actionFiltersMatchAlike($controller, $id, $normalizedId);
        } finally {
            Craft::$app->requestedAction = $previousRequestedAction;
            $controller->action = $previousAction;
        }
        if (!$filtersMatch) {
            return null;
        }

        $route = $controller->getUniqueId() . "/$id";
        Craft::$app->getDeprecator()->log("action:$route", "The `$route` route is deprecated. Use `{$action->getUniqueId()}` instead.");

        return $action;
    }

    /**
     * Returns whether the action filters attached to a controller and its modules treat two of its action IDs alike. Filters
     * with their own action ID or activation logic count as different, unless they're Craft's conditional filters and
     * neither ID activates them.
     */
    private static function actionFiltersMatchAlike(\yii\base\Controller $controller, string $id1, string $id2): bool
    {
        $owners = [$controller];
        for ($module = $controller->module; $module !== null; $module = $module->module) {
            $owners[] = $module;
        }

        // Getting behaviors attaches them, which a request normally does later, after beforeAction() setup. When they
        // aren't attached yet, inspect a clone's, so the owner still attaches its own at the usual point.
        $behaviorsProperty = new \ReflectionProperty(\yii\base\Component::class, '_behaviors');

        foreach ($owners as $owner) {
            if ($behaviorsProperty->getValue($owner) !== null) {
                $behaviors = $owner->getBehaviors();
            } elseif ($owner === $controller && $controller->action !== null) {
                // Give the clone its own copy of the action, as the current and requested action, so behaviors() sees
                // the same action-controller relationship it does during the request
                $inspected = clone $controller;
                $inspected->action = clone $controller->action;
                $inspected->action->controller = $inspected; // @phpstan-ignore assign.propertyType (Action's controller template is covariant)
                $requestedAction = Craft::$app->requestedAction;
                if ($requestedAction === $controller->action) {
                    Craft::$app->requestedAction = $inspected->action;
                }
                try {
                    $behaviors = $inspected->getBehaviors();
                } finally {
                    Craft::$app->requestedAction = $requestedAction;
                }
            } else {
                $behaviors = (clone $owner)->getBehaviors();
            }
            foreach ($behaviors as $behavior) {
                // VerbFilter isn't an ActionFilter, but it looks up the action ID too
                if ($behavior instanceof \yii\filters\VerbFilter) {
                    // Compare the verbs the way VerbFilter checks them: uppercased, in any order
                    $verbs = function (string $id) use ($behavior): ?array {
                        $verbs = $behavior->actions[$id] ?? $behavior->actions['*'] ?? null;
                        if ($verbs === null) {
                            return null;
                        }
                        $verbs = array_unique(array_map(strtoupper(...), $verbs));
                        sort($verbs);
                        return $verbs;
                    };
                    if ($verbs($id1) !== $verbs($id2)) {
                        return false;
                    }
                    continue;
                }

                if (!$behavior instanceof \yii\base\ActionFilter) {
                    continue;
                }

                // A custom getActionId() changes the IDs that only/except see
                if ((new \ReflectionMethod($behavior, 'getActionId'))->getDeclaringClass()->name !== \yii\base\ActionFilter::class) {
                    return false;
                }

                // A custom isActive() may ignore only/except. Craft's conditional filters check them first, through
                // the parent's isActive(), so they're only safe when the parent is ActionFilter's.
                $isActive = new \ReflectionMethod($behavior, 'isActive');
                $customIsActive = $isActive->getDeclaringClass()->name !== \yii\base\ActionFilter::class;
                if ($customIsActive && (
                    !in_array($isActive->getFileName(), [
                        (new \ReflectionClass(\craft\filters\ConditionalFilterTrait::class))->getFileName(),
                        (new \ReflectionClass(\craft\filters\SiteFilterTrait::class))->getFileName(),
                    ], true) ||
                    (new \ReflectionMethod(get_parent_class($isActive->class), 'isActive'))->getDeclaringClass()->name !== \yii\base\ActionFilter::class
                )) {
                    return false;
                }

                // Mirror ActionFilter::getActionId() and its wildcard matching
                $matchesAny = function (array $patterns, string $id) use ($controller, $owner): bool {
                    if ($owner instanceof \yii\base\Module) {
                        $mid = $owner->getUniqueId();
                        $id = $controller->getUniqueId() . "/$id";
                        if ($mid !== '') {
                            $id = substr($id, strlen($mid) + 1);
                        }
                    }
                    foreach ($patterns as $pattern) {
                        if (\yii\helpers\StringHelper::matchWildcard($pattern, $id)) {
                            return true;
                        }
                    }
                    return false;
                };
                $applies = fn (string $id): bool => (empty($behavior->only) || $matchesAny($behavior->only, $id)) && !$matchesAny($behavior->except, $id);

                $active = $applies($id1);
                if ($active !== $applies($id2)) {
                    return false;
                }
                if (!$active) {
                    continue;
                }

                // Conditional filters' `when` callbacks may check the action ID
                if ($customIsActive) {
                    return false;
                }

                // Auth methods skip authentication for the actions in `optional`, and composite ones check each of
                // their auth methods' own selectors
                if ($behavior instanceof \yii\filters\auth\AuthMethod && (
                    ($behavior instanceof \yii\filters\auth\CompositeAuth && !empty($behavior->authMethods)) ||
                    (new \ReflectionMethod($behavior, 'isOptional'))->getDeclaringClass()->name !== \yii\filters\auth\AuthMethod::class ||
                    $matchesAny($behavior->optional, $id1) !== $matchesAny($behavior->optional, $id2)
                )) {
                    return false;
                }

                // Access rules match the action ID too
                if ($behavior instanceof \yii\filters\AccessControl) {
                    foreach ($behavior->rules as $rule) {
                        // Custom rule objects, custom rule classes, and match callbacks may check the action ID
                        if (!$rule instanceof \yii\filters\AccessRule || $rule::class !== \yii\filters\AccessRule::class || isset($rule->matchCallback)) {
                            return false;
                        }
                        if (in_array($id1, $rule->actions ?? [], true) !== in_array($id2, $rule->actions ?? [], true)) {
                            return false;
                        }
                    }
                }
            }
        }

        return true;
    }
}
