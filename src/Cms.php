<?php

declare(strict_types=1);

namespace CraftCms\Cms;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Site\Exceptions\SiteNotFoundException;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Updates;
use CraftCms\Cms\Support\Facades\Users;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use IntlDateFormatter;
use IntlException;
use PDOException;
use Throwable;

/**
 * @since 6.0.0
 */
readonly class Cms
{
    public const string NAME = 'Craft CMS';

    public const string VERSION = '6.0.0-beta.4';

    /**
     * The Craft CMS Canary build, such as `6.0.0-beta.4+20261219.a1b2c3d`. Each build sets it; the source branch
     * reports its base release as a dev build.
     *
     * @internal
     */
    public const string CANARY_VERSION = '6.0.0-beta.4+20261221.3207537';

    public const string MIN_VERSION_REQUIRED = '5.9.0';

    private const string TIMEZONE_ATTRIBUTE = 'craft.timezone';

    public static function name(): string
    {
        return self::NAME;
    }

    public static function config(): GeneralConfig
    {
        return app(GeneralConfig::class) ?? GeneralConfig::create();
    }

    public static function version(): string
    {
        return self::VERSION;
    }

    public static function minVersionRequired(): string
    {
        return self::MIN_VERSION_REQUIRED;
    }

    /**
     * Returns the time zone dates are shown in: the logged-in user’s preferred time zone, or the system time zone.
     *
     * It’s resolved once per request, and again after the user logs in or out, saves their preferences,
     * or the `timezone` config setting changes.
     */
    public static function timezone(): string
    {
        $attributes = request()->attributes;
        $configTimezone = self::config()->timezone;
        $resolved = $attributes->get(self::TIMEZONE_ATTRIBUTE);

        if ($resolved === null || $resolved['config'] !== $configTimezone) {
            $resolved = ['config' => $configTimezone, 'timezone' => self::resolveTimezone()];
            $attributes->set(self::TIMEZONE_ATTRIBUTE, $resolved);
        }

        return $resolved['timezone'];
    }

    /**
     * Runs the callback with {@see timezone()} returning the given time zone.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function withTimezone(string $timezone, callable $callback): mixed
    {
        $attributes = request()->attributes;
        $previous = $attributes->get(self::TIMEZONE_ATTRIBUTE);
        $attributes->set(self::TIMEZONE_ATTRIBUTE, ['config' => self::config()->timezone, 'timezone' => $timezone]);

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                $attributes->remove(self::TIMEZONE_ATTRIBUTE);
            } else {
                $attributes->set(self::TIMEZONE_ATTRIBUTE, $previous);
            }
        }
    }

    /**
     * Makes the next {@see timezone()} call resolve the time zone again.
     */
    public static function forgetTimezone(): void
    {
        request()->attributes->remove(self::TIMEZONE_ATTRIBUTE);
    }

    private static function resolveTimezone(): string
    {
        $timezone = null;

        // If the user is logged in *and* has a preferred time zone, use that
        // (don't actually try to fetch the user, as plugins haven't been loaded yet)
        if (request()->isCpRequest() && craftAuth()->hasUser() && ($id = craftAuth()->id())) {
            $timezone = Users::getUserPreference($id, 'timeZone');
        }

        if (! $timezone) {
            return self::systemTimezone();
        }

        return self::validatedTimezone($timezone);
    }

    public static function systemTimezone(): string
    {
        $timezone = Cms::config()->timezone ?? ProjectConfig::get('system.timeZone') ?? config('app.timezone', 'UTC');

        return self::validatedTimezone($timezone);
    }

    public static function setDefaultTimezone(?string $timezone = null): void
    {
        $timezone = Cms::config()->timezone ?? $timezone ?? ProjectConfig::get('system.timeZone') ?? config('app.timezone', 'UTC');

        date_default_timezone_set(self::validatedTimezone($timezone));
        self::forgetTimezone();
    }

    private static function validatedTimezone(?string $timezone): string
    {
        static $validatedTimezone = null;
        static $validatedLocale = null;

        $timezone = Env::parse($timezone);

        if (! $timezone) {
            return 'UTC';
        }

        if ($timezone !== 'UTC') {
            $locale = app()->getLocale();

            if ($timezone === $validatedTimezone && $locale === $validatedLocale) {
                return $timezone;
            }

            // Make sure that ICU supports this timezone
            try {
                $formatter = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE);
                if (! $formatter->setTimeZone($timezone)) {
                    $timezone = 'UTC';
                } else {
                    $validatedTimezone = $timezone;
                    $validatedLocale = $locale;
                }
            } catch (IntlException) {
                Log::warning("Time zone “{$timezone}” does not appear to be supported by ICU: ".intl_get_error_message());
                $timezone = 'UTC';
            }
        }

        return $timezone;
    }

    public static function targetLanguage(?Request $request = null): string
    {
        $request ??= request();

        if (! self::isInstalled()) {
            return self::fallbackLanguage($request);
        }

        if (Updates::isCraftUpdatePending()) {
            return self::fallbackLanguage($request);
        }

        if (! $request->isCpRequest()) {
            return Sites::getCurrentSite()->getLanguage();
        }

        $user = currentUser();

        if (
            ($id = $user?->getAuthIdentifier()) &&
            ($language = Users::getUserPreference($id, 'language')) !== null &&
            I18N::validateAppLocaleId($language)
        ) {
            return $language;
        }

        return self::config()->cp->defaultLanguage ?? self::fallbackLanguage($request);
    }

    private static function fallbackLanguage(Request $request): string
    {
        return I18N::normalizeLanguage($request->getPreferredLanguage(I18N::getAppLocaleIds()->all()));
    }

    public static function systemName(): string
    {
        $name = Env::parse(ProjectConfig::get('system.name'));

        if ($name !== null) {
            return $name;
        }

        try {
            $name = Sites::getPrimarySite()->getName();
        } catch (SiteNotFoundException) {
            $name = null;
        }

        return $name ?: config('app.name', 'Craft');
    }

    public static function systemUid(): ?string
    {
        return Info::fetch()->uid;
    }

    public static function isInstalled(bool $strict = false): bool
    {
        if ($strict) {
            Context::forgetHidden('craft.isInstalled');
            Context::forgetHidden('craft.info');
        } elseif (Context::hasHidden('craft.isInstalled')) {
            return Context::getHidden('craft.isInstalled');
        }

        try {
            DB::connection()->getReadPdo();
        } catch (PDOException|SQLiteDatabaseDoesNotExistException $e) {
            if (! app()->runningInConsole()) {
                Log::error('There was a problem connecting to the database: '.$e->getMessage(), [__METHOD__]);
                report($e);
            }

            Context::addHidden('craft.isInstalled', false);

            return false;
        }

        try {
            if ($strict) {
                $isInstalled = Info::query()
                    ->where('id', 1)
                    ->exists();

                Context::addHidden('craft.isInstalled', $isInstalled);

                return $isInstalled;
            }

            $isInstalled = ! empty(Info::fetch(true)->id);

            Context::addHidden('craft.isInstalled', $isInstalled);

            return $isInstalled;
        } catch (Throwable $e) {
            Log::error('There was a problem fetching the info row: '.$e->getMessage(), [__METHOD__]);
            Context::addHidden('craft.isInstalled', false);

            report($e);

            return false;
        }
    }

    public static function setIsInstalled(bool $isInstalled = true): void
    {
        Context::addHidden('craft.isInstalled', $isInstalled);
    }
}
