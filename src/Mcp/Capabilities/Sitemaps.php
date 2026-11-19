<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Capabilities;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Mcp\Attributes\RequiresAdmin;
use CraftCms\Cms\Mcp\Attributes\RequiresAdminChanges;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Sitemaps as SitemapService;
use CraftCms\Cms\Sitemap\SitemapSources;
use InvalidArgumentException;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Reads and changes the Settings → Sitemaps settings.
 *
 * @since 6.0.0
 */
readonly class Sitemaps
{
    private const array SourcesSchema = [
        'type' => 'object',
        'description' => 'Settings to change, keyed by source handle from sitemaps_get. Each value can set `enabled` (whether the sitemaps include the source) and, for sources with a conditionClass, `condition` (a condition config with that class and its `conditionRules`; null removes the condition, so the source lists all its elements). Omitted sources and keys keep their current settings.',
        'additionalProperties' => [
            'type' => 'object',
            'properties' => [
                'enabled' => ['type' => 'boolean'],
                'condition' => ['type' => ['object', 'null']],
            ],
            'additionalProperties' => false,
        ],
    ];

    public function __construct(
        private GeneralConfig $config,
        private SitemapService $sitemaps,
        private SitemapSources $sources,
        private Sites $sites,
    ) {}

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'sitemaps_get',
        description: 'Returns the XML sitemap settings from Settings → Sitemaps: whether sitemaps are on, how many URLs each page lists, the index URL of each site, and each source (one per section with URLs, plus those plugins register) with whether the sitemaps include it and the condition that limits which elements it lists. `served` is false while disallowRobots or headlessMode keeps Craft from serving sitemaps.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function get(): array
    {
        return $this->serialize();
    }

    /**
     * @param  bool|null  $enabled  Whether Craft serves sitemaps.
     * @param  int|null  $pageSize  How many URLs each sitemap page lists.
     * @param  array<string, array{enabled?: bool, condition?: array<string, mixed>|null}>|null  $sources
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'sitemaps_update',
        description: 'Changes the XML sitemap settings, as Settings → Sitemaps does. Omitted values keep their current settings. Read sitemaps_get first. For a source condition, component_types_list with kind: condition-rule and scope set to the source’s conditionClass lists the rule types; sitemaps ignore the Section rule and rules that depend on the current user. Returns the saved settings.',
        annotations: new ToolAnnotations(destructiveHint: false, idempotentHint: true),
    )]
    #[RequiresAdminChanges]
    public function update(
        ?bool $enabled = null,
        #[Schema(minimum: 1, maximum: SitemapService::MAX_PAGE_SIZE)]
        ?int $pageSize = null,
        #[Schema(definition: self::SourcesSchema)]
        ?array $sources = null,
    ): array {
        $all = $this->sources->sources();
        $unknown = array_diff(array_keys($sources ?? []), $all->keys()->all());

        if ($unknown !== []) {
            throw new ToolCallException('Unknown sitemap sources: '.implode(', ', $unknown).'. Call sitemaps_get for the available handles.');
        }

        if ($pageSize !== null && ($pageSize < 1 || $pageSize > SitemapService::MAX_PAGE_SIZE)) {
            throw new ToolCallException('pageSize must be between 1 and '.SitemapService::MAX_PAGE_SIZE.'.');
        }

        $settings = $all->map(function (SitemapSourceInterface $source, string $handle) use ($sources): array {
            $changes = $sources[$handle] ?? [];
            $condition = $source instanceof ElementSitemapSourceInterface ? $this->sources->condition($source)?->getConfig() : null;

            if (array_key_exists('condition', $changes)) {
                if (! $source instanceof ElementSitemapSourceInterface) {
                    throw new ToolCallException("The sitemap source [$handle] doesn’t take a condition.");
                }

                $condition = $changes['condition'];
            }

            return [
                'enabled' => $changes['enabled'] ?? $this->sources->enabled($source),
                'condition' => $condition,
            ];
        });

        try {
            $this->sitemaps->saveSettings(
                enabled: $enabled ?? $this->sitemaps->enabled(),
                pageSize: $pageSize ?? SitemapService::pageSize(),
                sources: $settings->all(),
            );
        } catch (InvalidArgumentException $exception) {
            throw new ToolCallException($exception->getMessage(), previous: $exception);
        }

        return $this->serialize();
    }

    /** @return array<string, mixed> */
    private function serialize(): array
    {
        $indexUrls = [];

        foreach ($this->sites->getAllSites() as $site) {
            $indexUrls[$site->handle] = $this->sitemaps->indexUrl($site);
        }

        return [
            'enabled' => $this->sitemaps->enabled(),
            'served' => $this->sitemaps->served() && ! $this->config->headlessMode,
            'pageSize' => SitemapService::pageSize(),
            'indexUrls' => $indexUrls,
            'sources' => $this->sources->sources()->map(fn (SitemapSourceInterface $source, string $handle): array => [
                'handle' => $handle,
                'name' => $source->name(),
                'enabled' => $this->sources->enabled($source),
                ...$source instanceof ElementSitemapSourceInterface ? [
                    'elementType' => $source->elementType(),
                    'conditionClass' => $source->elementType()::createCondition()::class,
                    'condition' => $this->sources->condition($source)?->getConfig(),
                ] : [],
            ])->values()->all(),
        ];
    }
}
