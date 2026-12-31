<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Gql;

use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Queries\Query;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Sitemaps;
use CraftCms\Cms\Support\Facades\Sites;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\Type;

/**
 * Defines the `sitemap` query, which returns the XML of a sitemap file, so headless front ends can serve Craft’s
 * sitemaps at their own URLs.
 *
 * @phpstan-import-type UnnamedFieldDefinitionConfig from FieldDefinition
 *
 * @since 6.0.0
 */
class SitemapQuery extends Query
{
    /** The schema component that allows the `sitemap` query. */
    public const string COMPONENT = 'sitemaps';

    /** @return array<string, UnnamedFieldDefinitionConfig> */
    public static function getQueries(bool $checkToken = true): array
    {
        if (($checkToken && ! GqlHelper::canSchema(self::COMPONENT)) || ! app(Experiments::class)->isInstalled('sitemaps')) {
            return [];
        }

        return [
            'sitemap' => [
                'type' => Type::string(),
                'args' => [
                    'file' => [
                        'name' => 'file',
                        'type' => Type::string(),
                        'defaultValue' => 'sitemap.xml',
                        'description' => 'The sitemap file name: `sitemap.xml` for the host’s index, or a file listed in the index.',
                    ],
                    'site' => [
                        'name' => 'site',
                        'type' => Type::string(),
                        'description' => 'The handle of the site. Defaults to the current site.',
                    ],
                ],
                'resolve' => fn ($source, array $arguments): ?string => self::xml($arguments['file'] ?? 'sitemap.xml', $arguments['site'] ?? null),
                'description' => 'Returns the XML of a sitemap file for the site’s host, using each site’s base URL. Returns `null` when the file doesn’t exist, sitemaps are disabled, `disallowRobots` is enabled, or the schema can’t query the site.',
                'complexity' => GqlHelper::singleQueryComplexity(),
            ],
        ];
    }

    private static function xml(string $file, ?string $siteHandle): ?string
    {
        $site = $siteHandle !== null ? Sites::getSiteByHandle($siteHandle) : Sites::getCurrentSite();
        $allowed = array_map(fn (Site $site): int => (int) $site->id, GqlHelper::getAllowedSites());

        if ($site === null || ! in_array($site->id, $allowed, true)) {
            return null;
        }

        // Limit the index and its files to the schema's sites, so `file` can't name another site on the same host
        return app(Sitemaps::class)->xml($site, $file, request(), $allowed);
    }
}
