<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap;

use CraftCms\Cms\Asset\Conditions\SavableConditionRule as AssetSavableConditionRule;
use CraftCms\Cms\Asset\Conditions\ViewableConditionRule as AssetViewableConditionRule;
use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Entry\Conditions\SavableConditionRule as EntrySavableConditionRule;
use CraftCms\Cms\Entry\Conditions\ViewableConditionRule as EntryViewableConditionRule;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Sources\EntriesSitemapSource;
use CraftCms\Cms\Support\Facades\Conditions;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Registers the sources of sitemap URLs, keyed by their handles, in the order they’re added. Core registers one for
 * entries, with a sitemap per section.
 *
 * Each source that lists elements can have a condition that limits which elements it lists. Administrators set it on
 * Settings → Sitemaps, and Craft stores it in the `sitemaps.conditions` project config.
 *
 * ```php
 * public function boot(SitemapSources $sitemapSources): void
 * {
 *     $sitemapSources->register(ProductsSitemapSource::class);
 * }
 * ```
 *
 * @extends TypeRegistry<SitemapSourceInterface>
 *
 * @since 6.0.0
 */
#[Singleton]
class SitemapSources extends TypeRegistry
{
    protected const string CONTRACT = SitemapSourceInterface::class;

    protected const array DEFAULT_TYPES = [
        EntriesSitemapSource::class,
    ];

    /**
     * Rule types that sitemap conditions don’t offer, because their result depends on the current user. Craft builds
     * sitemaps for crawlers, which aren’t logged in.
     */
    public const array EXCLUDED_RULE_TYPES = [
        EntryViewableConditionRule::class,
        EntrySavableConditionRule::class,
        AssetViewableConditionRule::class,
        AssetSavableConditionRule::class,
    ];

    /**
     * @return Collection<string, class-string<SitemapSourceInterface>>
     */
    public function sourcesByHandle(): Collection
    {
        return $this->typesByIdentity();
    }

    /**
     * Returns the condition that limits the elements a source lists, or `null` if it has none or doesn’t list elements.
     */
    public function condition(string $handle): ?ElementCondition
    {
        $source = $this->sourcesByHandle()->get($handle);
        $config = app(ProjectConfig::class)->get(ProjectConfig::PATH_SITEMAPS.".conditions.$handle");

        if ($source === null || $source::elementType() === null || ! is_array($config)) {
            return null;
        }

        $condition = Conditions::createCondition(self::conditionConfig($config));

        if (! $condition instanceof ElementCondition || $condition->elementType !== $source::elementType()) {
            return null;
        }

        $condition->forQuery = true;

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
            fn (mixed $rule) => is_array($rule) && ! isset($rule['class']) && isset($rule['rules'])
                ? self::withoutExcludedRules($rule)
                : $rule,
            $list,
        ), fn (mixed $rule) => ! in_array(is_array($rule) ? ($rule['class'] ?? null) : $rule, self::EXCLUDED_RULE_TYPES, true)));

        if (! $isGroup) {
            return $list;
        }

        $rules['rules'] = $list;

        return $rules;
    }

    /** @param class-string<SitemapSourceInterface> $type */
    #[\Override]
    protected function identity(string $type): string
    {
        $handle = $type::handle();

        // Sitemap file names put a hyphen after the handle, so it can't contain one
        if (! preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $handle)) {
            throw new InvalidArgumentException("The sitemap source handle [$handle] may only contain letters, numbers and underscores, and must start with a letter.");
        }

        return $handle;
    }
}
