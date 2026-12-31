<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap;

use ArrayObject;
use Closure;
use CraftCms\Cms\Asset\Conditions\SavableConditionRule as AssetSavableConditionRule;
use CraftCms\Cms\Asset\Conditions\ViewableConditionRule as AssetViewableConditionRule;
use CraftCms\Cms\Asset\Conditions\VolumeConditionRule;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Entry\Conditions\SavableConditionRule as EntrySavableConditionRule;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Conditions\ViewableConditionRule as EntryViewableConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Sources\EntriesSitemapSource;
use CraftCms\Cms\Sitemap\Sources\SingleSitemapSource;
use CraftCms\Cms\Sitemap\Sources\VolumeSitemapSource;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Volumes;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Registers the sources of sitemap URLs. Each source is one sitemap per site, split into pages. Core registers a source
 * for each section with URLs, with the handle `entries-{section}`: an {@see EntriesSitemapSource} for each channel and
 * structure, and a {@see SingleSitemapSource}, which has no condition, for each single. It also registers a
 * {@see VolumeSitemapSource} for each volume with public URLs on a site’s host, with the handle `assets-{volume}`,
 * which the sitemaps leave out until an administrator includes it.
 *
 * Register a source, or a closure that returns sources when Craft builds sitemaps, for sets that change at runtime,
 * such as one source per product type:
 *
 * ```php
 * public function boot(SitemapSources $sitemapSources): void
 * {
 *     $sitemapSources->register(new RecipesSitemapSource());
 *     $sitemapSources->register(fn () => ProductTypes::all()->map(fn ($type) => new ProductsSitemapSource($type)));
 * }
 * ```
 *
 * Administrators can leave each source out of the sitemaps on Settings → Sitemaps, and give a source that lists
 * elements a condition that limits which elements it lists. Craft stores these settings in the `sitemaps.sources`
 * project config, under each source’s handle.
 *
 * @since 6.0.0
 */
#[Singleton]
class SitemapSources
{
    /**
     * Rule types that sitemap conditions don’t offer. Most depend on the current user, and Craft builds sitemaps for
     * crawlers, which aren’t logged in. Each section and volume has its own source and condition, so the Section and
     * Volume rules have nothing to choose between.
     */
    public const array EXCLUDED_RULE_TYPES = [
        SectionConditionRule::class,
        EntryViewableConditionRule::class,
        EntrySavableConditionRule::class,
        AssetViewableConditionRule::class,
        AssetSavableConditionRule::class,
        VolumeConditionRule::class,
    ];

    /** @var list<SitemapSourceInterface|Closure(): iterable<SitemapSourceInterface>> */
    private array $registered = [];

    public function __construct()
    {
        $this->register(function () {
            // Saving a section invalidates the entry type's caches, which changes the list of sources
            if (ElementCaches::isCollectingCacheInfo()) {
                ElementCaches::collectCacheTags(['element::'.Entry::class]);
            }

            $nestedEntryIds = new ArrayObject;

            // Sections without URLs in any site have nothing to list
            return Sections::getAllSections()
                ->filter(fn (Section $section): bool => array_any($section->getSiteSettings(), fn (SectionSiteSettings $siteSettings): bool => $siteSettings->hasUrls))
                ->map(fn (Section $section): SingleSitemapSource|EntriesSitemapSource => $section->type === SectionType::Single
                    ? new SingleSitemapSource($section, $nestedEntryIds)
                    : new EntriesSitemapSource($section, $nestedEntryIds));
        });

        $this->register(function () {
            // Saving a volume invalidates the asset type's caches, which changes the list of sources
            if (ElementCaches::isCollectingCacheInfo()) {
                ElementCaches::collectCacheTags(['element::'.Asset::class]);
            }

            return Volumes::getAllVolumes()
                ->filter(fn (Volume $volume): bool => $volume->hasUrls && ! $volume->isTemporary())
                ->map(fn (Volume $volume): VolumeSitemapSource => new VolumeSitemapSource($volume))
                ->filter(fn (VolumeSitemapSource $source): bool => $source->hasSitemaps());
        });
    }

    /**
     * Registers sources, or closures that return sources when Craft builds sitemaps.
     *
     * @param  SitemapSourceInterface|Closure(): iterable<SitemapSourceInterface>  ...$sources
     */
    public function register(SitemapSourceInterface|Closure ...$sources): void
    {
        array_push($this->registered, ...$sources);
    }

    /**
     * Returns the registered sources, keyed by their handles, in the order they were registered.
     *
     * @return Collection<string, SitemapSourceInterface>
     *
     * @throws InvalidArgumentException if a handle isn’t valid, or two sources share one
     */
    public function sources(): Collection
    {
        $sources = [];

        foreach ($this->registered as $registered) {
            foreach ($registered instanceof Closure ? $registered() : [$registered] as $source) {
                $handle = $source->handle();

                // Sitemap file names put the handle between the site handle and the page number
                if (! preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(-[a-zA-Z][a-zA-Z0-9_]*)*$/', $handle)) {
                    throw new InvalidArgumentException("Invalid sitemap source handle [$handle]. It must start with a letter, contain only letters, numbers, underscores, and hyphens, and have a letter after each hyphen.");
                }

                if (isset($sources[$handle])) {
                    throw new InvalidArgumentException("Two sitemap sources share the handle [$handle].");
                }

                $sources[$handle] = $source;
            }
        }

        return collect($sources);
    }

    /**
     * Returns whether Settings → Sitemaps includes a source in the sitemaps, or the source’s default if it hasn’t been
     * changed.
     */
    public function enabled(SitemapSourceInterface $source): bool
    {
        return (bool) (app(ProjectConfig::class)->get(ProjectConfig::PATH_SITEMAPS.".sources.{$source->handle()}.enabled") ?? $source->enabledByDefault());
    }

    /**
     * Returns the condition that limits which elements a source lists, or `null` if it has none.
     */
    public function condition(ElementSitemapSourceInterface $source): ?ElementCondition
    {
        $config = app(ProjectConfig::class)->get(ProjectConfig::PATH_SITEMAPS.".sources.{$source->handle()}.condition");

        if (! is_array($config)) {
            return null;
        }

        try {
            $condition = $this->createCondition($source, $config);
        } catch (InvalidArgumentException) {
            return null;
        }

        $condition->forQuery = true;

        return $condition;
    }

    /**
     * Creates a condition for a source from a condition config, leaving out the {@see EXCLUDED_RULE_TYPES}.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws InvalidArgumentException if the config isn’t a condition for the source’s element type
     */
    public function createCondition(ElementSitemapSourceInterface $source, array $config): ElementCondition
    {
        $condition = Conditions::createCondition(self::conditionConfig($config));

        if (! $condition instanceof ElementCondition || $condition->elementType !== $source->elementType()) {
            throw new InvalidArgumentException("The condition must be an element condition for {$source->elementType()}.");
        }

        return $condition;
    }

    /**
     * Prepares a source condition config, so the condition doesn’t offer the {@see EXCLUDED_RULE_TYPES}. Drops any of
     * those rules already in the config.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function conditionConfig(array $config): array
    {
        $rules = $config['conditionRules'] ?? [];
        unset($config['conditionRules']);

        // The flag has to come before the rules, which the condition checks as they're set
        return [
            ...$config,
            'excludedRuleTypes' => self::EXCLUDED_RULE_TYPES,
            'conditionRules' => is_array($rules) ? self::withoutExcludedRules($rules) : [],
        ];
    }

    /**
     * @param  array<mixed>  $rules
     * @return array<mixed>
     */
    private static function withoutExcludedRules(array $rules): array
    {
        $isGroup = isset($rules['operator']) || isset($rules['rules']);
        $list = $isGroup ? ($rules['rules'] ?? []) : $rules;

        $list = array_values(array_filter(array_map(
            fn (mixed $rule): mixed => is_array($rule) && ! isset($rule['class']) && isset($rule['rules'])
                ? self::withoutExcludedRules($rule)
                : $rule,
            $list,
        ), fn (mixed $rule): bool => ! in_array(is_array($rule) ? ($rule['class'] ?? null) : $rule, self::EXCLUDED_RULE_TYPES, true)));

        if (! $isGroup) {
            return $list;
        }

        $rules['rules'] = $list;

        return $rules;
    }
}
