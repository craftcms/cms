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
        'description' => 'Source overrides keyed by handle from sitemaps_get. Omitted sources and keys keep their current values.',
        'additionalProperties' => [
            'type' => 'object',
            'properties' => [
                'enabled' => [
                    'type' => 'boolean',
                    'description' => 'Whether sitemaps include this source.',
                ],
                'condition' => [
                    'type' => ['object', 'null'],
                    'description' => 'For sources with a conditionClass: a condition config with class, elementType, and conditionRules. Pass null to clear the condition and include all elements.',
                ],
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
        description: 'Returns the XML sitemap settings: whether sitemaps are enabled, whether Craft currently serves them (served is false when sitemaps are disabled or when disallowRobots or headlessMode is on), URLs per page, each site’s index URL, and each sitemap source with its status and element condition.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function get(): array
    {
        return $this->serialize();
    }

    /**
     * @param  bool|null  $enabled  Whether sitemaps are enabled.
     * @param  int|null  $pageSize  Number of URLs per sitemap page (1 to 50,000).
     * @param  array<string, array{enabled?: bool, condition?: array<string, mixed>|null}>|null  $sources
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'sitemaps_update',
        description: 'Updates the XML sitemap settings and returns the saved settings. Call sitemaps_get first; omitted parameters keep their current values. For a source condition, call component_types_list with kind: condition-rule and scope set to the source’s conditionClass to list available rule types. Sitemaps ignore the Section and Volume rules and rules that depend on the current user.',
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
                    throw new ToolCallException("Sitemap source [$handle] doesn’t support conditions.");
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
