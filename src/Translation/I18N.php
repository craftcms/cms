<?php

declare(strict_types=1);

namespace CraftCms\Cms\Translation;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use ResourceBundle;
use Stringable;
use Yiisoft\I18n\Locale as YiisoftLocale;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\Translator;

use function CraftCms\Cms\currentUser;

/**
 * @since 6.0.0
 */
#[Singleton]
class I18N
{
    private const string CONTEXT_LOCALE = 'craft.locale';

    private const string CONTEXT_FORMATTING_LOCALE = 'craft.formattingLocale';

    /**
     * @var Collection<int, string> All of the known locales
     *
     * @see getAllLocaleIds()
     */
    private ?Collection $allLocaleIds = null;

    /**
     * @var array<string, array{aliasOf: string, displayName?: string}>
     *
     * @see getAllLocaleIds()
     */
    private array $localeAliases;

    /**
     * @var Collection<string, bool>
     *
     * @see getAppLocaleIds()
     */
    private ?Collection $appLocaleIds = null;

    /**
     * @var Collection<int, Locale>
     *
     * @see getAppLocales()
     */
    private ?Collection $appLocales = null;

    /**
     * @var array<string, list<CategorySource>>
     */
    private array $registeredCategories = [];

    /**
     * @var array<string, string> Translations of messages without parameters, by category, locale and message
     *
     * @see translate()
     */
    private array $translations = [];

    /**
     * @var array<string, array<string, string>> Laravel's JSON translations, by locale
     *
     * @see mayHaveLaravelTranslation()
     */
    private array $laravelJsonTranslations = [];

    public function __construct(
        private readonly Translator $translator,
    ) {}

    /**
     * Returns a formatter for the formatting locale, which writes words such as “Today” or “2 hours ago” in the
     * user’s language, as the rest of the control panel is.
     */
    public function getFormatter(): Formatter
    {
        $formatter = $this->getFormattingLocale()->getFormatter();
        $formatter->textLocale = $this->getLocale()->id;

        return $formatter;
    }

    public function getLocale(): Locale
    {
        if (Context::hasHidden(self::CONTEXT_LOCALE)) {
            return $this->getLocaleById(Context::getHidden(self::CONTEXT_LOCALE));
        }

        return $this->getLocaleById(app()->getLocale());
    }

    public function getFormattingLocale(): Locale
    {
        if (Context::hasHidden(self::CONTEXT_FORMATTING_LOCALE)) {
            return $this->getLocaleById(Context::getHidden(self::CONTEXT_FORMATTING_LOCALE));
        }

        if (app()->runningInConsole()) {
            return $this->getLocale();
        }

        if (! request()->isCpRequest()) {
            return $this->getLocale();
        }

        if (Cms::isInstalled() && $user = currentUser()) {
            // If they have a preferred locale, use it
            if (($locale = $user->getPreference('locale')) !== null) {
                return $this->getLocaleById($locale);
            }

            if (
                ($language = $user->getPreference('language')) !== null &&
                $this->validateAppLocaleId($language)
            ) {
                return $this->getLocaleById($language);
            }
        }

        if (Cms::config()->cp->defaultLocale) {
            return $this->getLocaleById(Cms::config()->cp->defaultLocale);
        }

        return $this->getLocale();
    }

    public function withLocale(string $language, ?string $formattingLocaleId, callable $callback): mixed
    {
        $previousLanguage = app()->getLocale();
        $previousLocale = Context::hasHidden(self::CONTEXT_LOCALE)
            ? Context::getHidden(self::CONTEXT_LOCALE)
            : null;
        $previousFormattingLocale = Context::hasHidden(self::CONTEXT_FORMATTING_LOCALE)
            ? Context::getHidden(self::CONTEXT_FORMATTING_LOCALE)
            : null;

        Context::addHidden(self::CONTEXT_LOCALE, $language);
        Context::addHidden(self::CONTEXT_FORMATTING_LOCALE, $formattingLocaleId ?? $language);
        app()->setLocale($language);

        try {
            return $callback();
        } finally {
            app()->setLocale($previousLanguage);

            if ($previousLocale === null) {
                Context::forgetHidden(self::CONTEXT_LOCALE);
            } else {
                Context::addHidden(self::CONTEXT_LOCALE, $previousLocale);
            }

            if ($previousFormattingLocale === null) {
                Context::forgetHidden(self::CONTEXT_FORMATTING_LOCALE);
            } else {
                Context::addHidden(self::CONTEXT_FORMATTING_LOCALE, $previousFormattingLocale);
            }
        }
    }

    /**
     * Returns a locale by its ID.
     */
    public function getLocaleById(string $localeId): Locale
    {
        // make sure we've defined $this->_localeAliases
        $this->getAllLocaleIds();

        return new Locale(...array_merge([
            'id' => $localeId,
        ], $this->localeAliases[$localeId] ?? []));
    }

    /**
     * Returns a collection of all known locale IDs, according to the Intl extension.
     *
     * @return Collection<int, string>
     *
     * @link https://php.net/manual/en/resourcebundle.locales.php
     */
    public function getAllLocaleIds(): Collection
    {
        if (isset($this->allLocaleIds)) {
            return $this->allLocaleIds;
        }

        $allLocaleIds = ResourceBundle::getLocales('');
        $this->localeAliases = Cms::config()->localeAliases;

        // Hyphens, not underscores
        foreach ($allLocaleIds as $i => $locale) {
            $allLocaleIds[$i] = str_replace('_', '-', $locale);
        }

        $allLocaleIds = array_flip($allLocaleIds);

        // `no` wasn’t added until ICU 69
        if (! isset($allLocaleIds['no']) && isset($allLocaleIds['nb'])) {
            $this->localeAliases['no'] ??= [
                'aliasOf' => 'nb',
                'displayName' => 'Norwegian',
            ];
        }

        if (! empty($this->localeAliases)) {
            $allLocaleIds = array_merge($allLocaleIds, array_flip(array_keys($this->localeAliases)));
            ksort($allLocaleIds);
        }

        return $this->allLocaleIds = collect(array_keys($allLocaleIds));
    }

    /**
     * Returns a collection of all known locales.
     *
     * @return Collection<int, Locale> A collection of [[Locale]] objects.
     *
     * @see getAllLocaleIds()
     */
    public function getAllLocales(): Collection
    {
        return $this->getAllLocaleIds()->map(fn (string $localeId): Locale => new Locale(...array_merge([
            'id' => $localeId,
        ], $this->localeAliases[$localeId] ?? [])));
    }

    /**
     * Returns a collection of the locale IDs which Craft has been translated into.
     * The list of locales is based on whatever files exist
     * in `vendor/craftcms/cms/resources/translations/`.
     *
     * @return Collection<int, string> A collection of locale IDs.
     */
    public function getAppLocaleIds(): Collection
    {
        $this->defineAppLocales();

        return $this->appLocaleIds->keys();
    }

    /**
     * Returns a collection of locales that Craft is translated into.
     * The list of locales is based on whatever files exist
     * in `vendor/craftcms/cms/resources/translations/`.
     *
     * @return Collection<int, Locale> An array of [[Locale]] objects.
     */
    public function getAppLocales(): Collection
    {
        // make sure we've defined $this->_localeAliases
        $this->getAllLocaleIds();

        return $this->appLocales ??= $this->getAppLocaleIds()->map(fn (string $localeId): Locale => new Locale(...array_merge([
            'id' => $localeId,
        ], $this->localeAliases[$localeId] ?? [])));
    }

    /**
     * Returns whether the given locale ID is a supported app locale ID.
     */
    public function validateAppLocaleId(string $localeId): bool
    {
        $this->defineAppLocales();

        return $this->appLocaleIds->has($localeId);
    }

    /**
     * Normalizes a language into the correct format (e.g. `en-US`).
     */
    public function normalizeLanguage(string $language): string
    {
        $language = strtolower(str_replace('_', '-', $language));

        $allLanguages = $this->getAllLocaleIds()->all();
        $lcLanguages = array_map(strtolower(...), $allLanguages);
        $allLanguages = array_combine($lcLanguages, $allLanguages);

        if (! isset($allLanguages[$language])) {
            throw new InvalidArgumentException('Invalid language: '.$language);
        }

        return $allLanguages[$language];
    }

    /**
     * Normalizes a user-submitted number for use in code and/or to be saved into the database.
     *
     * Group symbols are removed (e.g. 1,000,000 => 1000000), and the locale’s decimal symbol, minus sign, and digits are
     * converted to a period, a hyphen, and ASCII digits, such as `−1 234,50` in `sv-SE` => `-1234.50`. Direction marks
     * are removed.
     *
     * @param  mixed  $number  The number that should be normalized.
     * @param  string|null  $localeId  The locale ID that the number is set in
     */
    public function normalizeNumber(mixed $number, ?string $localeId = null): mixed
    {
        if (! is_string($number)) {
            return $number;
        }

        $locale = match (true) {
            $localeId === null => $this->getFormattingLocale(),
            $localeId === app()->getLocale() => $this->getLocale(),
            default => $this->getLocaleById($localeId),
        };

        $replacements = [
            "\u{061C}" => '',
            "\u{200E}" => '',
            "\u{200F}" => '',
            $locale->getNumberSymbol(Locale::SYMBOL_GROUPING_SEPARATOR) => '',
            $locale->getNumberSymbol(Locale::SYMBOL_DECIMAL_SEPARATOR) => '.',
            $locale->getNumberSymbol(Locale::SYMBOL_MINUS_SIGN) => '-',
        ];

        // Locales such as ar-EG write their own digits, which follow their zero in Unicode.
        $zero = mb_ord($locale->getNumberSymbol(Locale::SYMBOL_ZERO_DIGIT));
        foreach (range(0, 9) as $digit) {
            $replacements[mb_chr($zero + $digit)] = (string) $digit;
        }

        // strtr() replaces the longest matches first, so a minus sign that includes a direction mark wins over the mark.
        return strtr($number, $replacements);
    }

    /**
     * Returns a collection of the site locale IDs.
     *
     * @return Collection<int, string> A collection of locale IDs.
     */
    public function getSiteLocaleIds(): Collection
    {
        return Sites::getAllSites()
            ->map(fn (Site $site): string => $site->getLanguage())
            ->unique()
            ->values();
    }

    /**
     * Returns a collection of the site locales.
     *
     * @return Collection<int, Locale> A collection of [[Locale]] objects.
     */
    public function getSiteLocales(): Collection
    {
        // make sure we've defined $this->_localeAliases
        $this->getAllLocaleIds();

        return $this->getSiteLocaleIds()->map(fn (string $localeId): Locale => new Locale(...array_merge([
            'id' => $localeId,
        ], $this->localeAliases[$localeId] ?? [])));
    }

    /**
     * Returns a list of locales that are editable by the current user.
     *
     * @return Collection<int, Locale>
     */
    public function getEditableLocales(): Collection
    {
        if (! Sites::isMultiSite()) {
            return $this->getSiteLocales();
        }

        return $this->getSiteLocales()->filter(fn (Locale $locale) => Gate::check('editLocale:'.$locale->id));
    }

    /**
     * Returns a collection of the editable locale IDs.
     *
     * @return Collection<int, string>
     */
    public function getEditableLocaleIds(): Collection
    {
        return $this->getEditableLocales()->map(fn (Locale $locale): string => $locale->id);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function translate(string|Stringable|null $message, array $parameters = [], ?string $category = null, ?string $locale = null): string
    {
        if (! $message) {
            return '';
        }

        if (str_starts_with($message, 't9n:')) {
            $args = Json::decode(substr($message, 4));

            return $this->translate(...$args);
        }

        $locale ??= str_replace('_', '-', app()->getLocale());

        // Looking a message up costs more than most callers expect, mostly in walking the locale fallbacks of
        // messages that have no translation, so messages without parameters are looked up once.
        $translation = $parameters === []
            ? $this->translations["$category\0$locale\0$message"] ??= $this->lookUp($message, [], $category, $locale)
            : $this->lookUp($message, $parameters, $category, $locale);

        if (Cms::config()->translationDebugOutput) {
            $char = match ($category) {
                'site' => '$',
                'app' => '@',
                default => '%',
            };

            $translation = $char.$translation.$char;
        }

        return $translation;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function lookUp(string|Stringable $message, array $parameters, ?string $category, string $locale): string
    {
        $translation = $this->translator->translate($message, $parameters, $category, $locale);

        /**
         * If we don't have a translation for the message.
         * Translate it using Laravel's translations.
         */
        if ($translation === (string) $message && $this->mayHaveLaravelTranslation((string) $message, $parameters, $locale)) {
            $result = __($message, $parameters, $locale);

            // We're dealing with a message that's equal to a translation file (for example 'site')
            if (! is_array($result)) {
                $translation = $result;
            }
        }

        return $translation;
    }

    /**
     * Returns whether Laravel's translator can return anything other than the message itself.
     *
     * It can when the message is a key in the locale's JSON translations, or when it names an item in a group file,
     * after a dot. It also fills `:placeholder` parameters in a message it has no translation for. Asking it about
     * any other message would have it look for a group file named after the whole message, once per message, only
     * to return the message itself.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function mayHaveLaravelTranslation(string $message, array $parameters, string $locale): bool
    {
        if (preg_match('/\.(?!$)/', $message) || ($parameters !== [] && str_contains($message, ':'))) {
            return true;
        }

        $this->laravelJsonTranslations[$locale] ??= app(\Illuminate\Contracts\Translation\Translator::class)->getLoader()->load($locale, '*', '*');

        return isset($this->laravelJsonTranslations[$locale][$message]);
    }

    public function addCategorySources(CategorySource ...$categories): void
    {
        $this->translations = [];

        foreach ($categories as $category) {
            $this->registeredCategories[$category->getName()][] = $category;
        }

        $this->translator->addCategorySources(...$categories);
    }

    /**
     * Returns all translations for a given locale, organized by category.
     *
     * Only includes messages where the translation differs from the source key.
     * Handles locale fallback (e.g., `fr-CA` → `fr`).
     *
     * @return array<string, array<string, string>> Nested array of `[category => [sourceMessage => translation]]`
     */
    public function getAllTranslationsForLocale(string $locale): array
    {
        $result = [];

        // Normalize underscores to hyphens (BCP 47 format)
        $locale = str_replace('_', '-', $locale);

        // Build the locale fallback chain (e.g., fr-CA → fr)
        $localesToCheck = [$locale];
        $yiisoftLocale = new YiisoftLocale($locale);
        $fallback = $yiisoftLocale->fallbackLocale();

        if ($fallback->asString() !== $locale) {
            // Prepend the fallback so the exact locale wins when merged on top
            array_unshift($localesToCheck, $fallback->asString());
        }

        foreach ($this->registeredCategories as $categoryName => $sources) {
            $categoryTranslations = [];

            // Use the last source (matching Translator's LIFO resolution order)
            $source = end($sources);

            foreach ($localesToCheck as $localeToCheck) {
                $messages = $source->getMessages($localeToCheck);

                foreach ($messages as $key => $data) {
                    // Later locale (more specific) overwrites earlier (fallback)
                    $categoryTranslations[$key] = $data['message'];
                }
            }

            // Filter out untranslated messages (where translation === source key)
            $categoryTranslations = array_filter(
                $categoryTranslations,
                fn (string $translation, string $key): bool => $translation !== $key,
                ARRAY_FILTER_USE_BOTH,
            );

            if (! empty($categoryTranslations)) {
                $result[$categoryName] = $categoryTranslations;
            }
        }

        return $result;
    }

    /**
     * Prepares a source translation to be lazy-translated with [[translate()]].
     *
     * @param  string  $message  The message to be translated.
     * @param  array<string, mixed>  $params  The parameters that will be used to replace the corresponding placeholders in the message.
     * @param  ?string  $category  The message category.
     * @param  ?string  $locale  The language code (e.g. `en-US`, `en`). If this is `null`, the current
     *                           language will be used by default.
     * @return string The translated message.
     */
    public function prep(string $message, array $params = [], ?string $category = null, ?string $locale = null): string
    {
        return 't9n:'.Json::encode(func_get_args());
    }

    private function defineAppLocales(): void
    {
        if (isset($this->appLocaleIds)) {
            return;
        }

        $this->appLocaleIds = collect([
            'en-US' => true,
            'ar' => true,
            'cs' => true,
            'cy' => true,
            'da' => true,
            'de' => true,
            'de-CH' => true,
            'el' => true,
            'en' => true,
            'en-GB' => true,
            'es' => true,
            'fa' => true,
            'fr' => true,
            'fr-CA' => true,
            'he' => true,
            'hr' => true,
            'hu' => true,
            'id' => true,
            'is' => true,
            'it' => true,
            'ja' => true,
            'ko' => true,
            'ky' => true,
            'nb' => true,
            'nl' => true,
            'nn' => true,
            'pl' => true,
            'pt' => true,
            'ru' => true,
            'sk' => true,
            'sv' => true,
            'th' => true,
            'tr' => true,
            'uk' => true,
            'zh' => true,
        ]);

        // Add in any extra locales defined by the config
        foreach (Cms::config()->extraAppLocales as $localeId) {
            $this->appLocaleIds->put($localeId, true);
        }

        if (Cms::config()->cp->defaultLanguage) {
            $this->appLocaleIds->put(Cms::config()->cp->defaultLanguage, true);
        }
    }
}
