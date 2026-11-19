# XML sitemaps

Craft serves [XML sitemaps](https://www.sitemaps.org/protocol.html) for every site that has URLs. They list the live entries with URLs, with the date each entry last changed, so search engines can find pages without crawling links. Sites need no templates or plugins for this.

Each host gets one sitemap index at `sitemap.xml`. The index lists a sitemap for each site and section, split into pages:

```text
https://example.com/sitemap.xml                           index of every sitemap on the host
https://example.com/sitemap-en-entries-blog-1.xml         first page of the Blog section in the English site
https://example.com/sitemap-en-entries-blog-2.xml         second page of the Blog section in the English site
https://example.com/de/sitemap-de-entries-blog-1.xml      first page of the Blog section in the German site
```

Sitemap file names follow `sitemap-{site}-{source}-{key}-{page}.xml`. The site is a site handle, `entries` is the core source, the key is a section handle, and page numbers start at 1. Each site's sitemaps sit under the site's base URL.

## How Craft serves a sitemap

Craft has no route for sitemaps. It serves one only after routing finds nothing at the URL and the request is about to 404. A static `sitemap.xml` file in the web root, an entry with the URI `sitemap.xml`, a template, or a plugin route at the same path all take precedence.

```mermaid
sequenceDiagram
    participant Crawler
    participant Routing
    participant ErrorPages
    participant Sitemaps
    participant Cache
    participant Source as Sitemap source

    Crawler->>Routing: GET /sitemap-en-entries-blog-1.xml
    Routing-->>ErrorPages: 404, nothing matched
    ErrorPages->>ErrorPages: Apply config/redirects.php
    ErrorPages->>Sitemaps: respond($request)
    Sitemaps->>Sitemaps: Dispatch SitemapRendering
    Sitemaps->>Cache: Look up the cached XML
    alt Not cached
        Sitemaps->>Source: urls('blog', $site, 0, 1000)
        Source-->>Sitemaps: SitemapUrl objects
        Sitemaps->>Sitemaps: Dispatch SitemapUrlResolving per URL
        Sitemaps->>Cache: Store with element cache tags
    end
    Sitemaps-->>Crawler: 200 application/xml
```

Craft serves no sitemaps when any of these is true:

- Sitemaps are turned off on Settings → Sitemaps.
- The `disallowRobots` config setting is on.
- The `headlessMode` config setting is on. Front ends can use the [GraphQL query](#headless-front-ends) instead.

Craft doesn't add a stylesheet to sitemaps. Browsers show the raw XML.

## What sitemaps list

The entries source lists an entry when all of these are true:

- It's live. It's enabled, its post date has passed, and its expiry date, if any, hasn't.
- It has a URI in the site.
- It isn't a draft or revision.
- It matches the entries condition on Settings → Sitemaps, if there is one.

Nested entries with their own URIs, such as Matrix entries with URLs, appear in the sitemap of their root owner's section.

Each URL's `<lastmod>` is the later of the entry's last save and the last change to its URI in that site. Saving a nested entry also moves its owner's `<lastmod>`. The index gives each sitemap the newest `<lastmod>` among its URLs.

## Settings → Sitemaps

Administrators configure sitemaps on Settings → Sitemaps. Craft stores the settings in project config, so the page is read-only when `allowAdminChanges` is off.

| Setting | Default | Purpose |
| --- | --- | --- |
| Enable sitemaps | On | Whether Craft serves sitemaps at all. |
| URLs per Page | 1,000 | How many URLs each sitemap page lists, from 1 to 50,000. Smaller pages are faster to build and cache. |
| Entries Criteria | No rules | An entry condition that limits which entries the sitemaps list. |

The criteria builder offers the same rules as entry conditions elsewhere, such as Section, Entry Type, URI, and rules for custom fields. A Lightswitch field such as "Hide from sitemap" works well for excluding single entries. Sources from plugins that list elements get their own criteria builder on the same page.

The criteria builder doesn't offer rules that depend on the logged-in user, such as "Viewable" and "Savable". Craft builds every sitemap as a logged-out visitor, so any such rule, including one from a plugin, gives the answer a crawler would get.

Craft only writes settings that differ from the defaults to project config:

```yaml
sitemaps:
  enabled: false
  pageSize: 5000
  conditions:
    entries:
      class: CraftCms\Cms\Entry\Conditions\EntryCondition
      elementType: CraftCms\Cms\Entry\Elements\Entry
      conditionRules:
        - class: CraftCms\Cms\Entry\Conditions\SectionConditionRule
          operator: ni
          values:
            - 1c3a2f2e-0000-0000-0000-000000000000
          uid: 7d9e0b4c-0000-0000-0000-000000000000
```

## Multi-site

Each site gets its own sitemaps, so Search Console reports how many of each site's pages it indexed. A sitemap can only list URLs below its own directory, so Craft serves each site's sitemaps under the site's base URL. Requests for a site's sitemap at another site's path get a 404.

Sites that share a host share one index. When `example.com/` and `example.com/de/` are both sites, `example.com/sitemap.xml` lists the sitemaps of both. When the sites on a host all sit under a common path, such as `example.com/en/` and `example.com/de/` with nothing at the root, the index sits under that path. Settings → Sitemaps shows the index URL for the primary site.

Sites on separate hosts, such as `example.com` and `example.de`, each get their own index.

## Caching

Craft caches each sitemap file's XML and keeps it until an element it lists changes. Saving or deleting an entry, saving a section, and changing Settings → Sitemaps all clear the affected sitemaps. A cached sitemap also expires when the next pending entry's post date arrives or a listed entry's expiry date passes, so scheduled entries appear and disappear without a save. The `cacheDuration` config setting caps how long Craft keeps any sitemap.

Responses include headers that let CDNs and crawlers cache them:

```http
Content-Type: application/xml; charset=UTF-8
Cache-Control: max-age=3600, public
ETag: "4412712c5804cf8bff8ee0b32b67d2104756d745"
Last-Modified: Tue, 17 Nov 2026 14:02:57 GMT
```

Craft answers `If-None-Match` and `If-Modified-Since` requests with `304 Not Modified` when the sitemap hasn't changed.

## Headless front ends

In headless mode, Craft doesn't serve sitemaps itself, because the site's URLs belong to the front end. The front end can fetch them with the `sitemap` GraphQL query and serve them at its own URLs:

```graphql
query {
  index: sitemap
  blog: sitemap(file: "sitemap-default-entries-blog-1.xml", site: "default")
}
```

| Argument | Default | Purpose |
| --- | --- | --- |
| `file` | `sitemap.xml` | The index, or a sitemap file the index lists. |
| `site` | Current site | The handle of a site. The query returns the sitemaps of that site's host. |

The query returns the same XML Craft would serve outside headless mode, with URLs based on each site's base URL. It returns `null` when the file doesn't exist, sitemaps are turned off, `disallowRobots` is on, or the schema can't query the site.

The schema needs the "Query for XML sitemaps" permission, under Sitemaps. The sitemaps list entries from every section, including sections the schema can't otherwise query.

## Adding a sitemap source

A sitemap source supplies the URLs for one group of sitemaps. Register sources in a service provider's `boot()` method:

```php
<?php

namespace App\Providers;

use App\Sitemap\RecipesSitemapSource;
use CraftCms\Cms\Sitemap\SitemapSources;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(SitemapSources $sitemapSources): void
    {
        $sitemapSources->register(RecipesSitemapSource::class);
    }
}
```

A source implements `CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface`:

| Method | Returns |
| --- | --- |
| `handle()` | The handle that starts the source's file names, such as `recipes`. Letters, numbers and underscores only. |
| `elementType()` | The element type the source lists, or `null`. When set, Settings → Sitemaps shows a criteria builder for the source. |
| `keys($site)` | One key per sitemap, such as a category handle. Return a single key, such as `['all']`, for one sitemap. |
| `count($key, $site)` | How many URLs the key's sitemap has. The index uses it to list the sitemap's pages, and leaves out sitemaps with none. |
| `lastModified($key, $site)` | When the sitemap's newest URL changed, or `null`. |
| `urls($key, $site, $offset, $limit)` | A page of `SitemapUrl` objects, in a stable order. |

Each method receives the site whose sitemap Craft is building, and lists only that site's URLs. Requests can name any key in the URL, so `urls()` must return an empty list for a key the source doesn't know. Craft then responds with a 404.

This source lists recipes in one sitemap and applies the criteria from Settings → Sitemaps:

```php
<?php

namespace App\Sitemap;

use App\Elements\Recipe;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\SitemapSources;
use DateTimeInterface;
use Illuminate\Support\Facades\Date;

class RecipesSitemapSource implements SitemapSourceInterface
{
    public static function handle(): string
    {
        return 'recipes';
    }

    public static function elementType(): string
    {
        return Recipe::class;
    }

    public function keys(Site $site): array
    {
        return ['all'];
    }

    public function count(string $key, Site $site): int
    {
        return $this->query($key, $site)?->count() ?? 0;
    }

    public function lastModified(string $key, Site $site): ?DateTimeInterface
    {
        $date = $this->query($key, $site)?->max('elements.dateUpdated');

        return $date !== null ? Date::parse($date, 'UTC') : null;
    }

    public function urls(string $key, Site $site, int $offset, int $limit): array
    {
        $recipes = $this->query($key, $site)
            ?->orderBy('elements.id')
            ->offset($offset)
            ->limit($limit)
            ->all() ?? [];

        $urls = [];

        foreach ($recipes as $recipe) {
            if ($url = $recipe->getUrl()) {
                $urls[] = new SitemapUrl($url, $recipe->dateUpdated, $recipe);
            }
        }

        return $urls;
    }

    private function query(string $key, Site $site): ?ElementQuery
    {
        if ($key !== 'all') {
            return null;
        }

        $query = Recipe::find()
            ->siteId($site->id)
            ->uri(':notempty:');

        app(SitemapSources::class)->condition(self::handle())?->modifyQuery($query);

        return $query;
    }
}
```

`SitemapSources::condition()` returns the criteria an administrator set for the source, or `null` when there are none.

Element queries record their own cache dependencies, so Craft clears this source's cached sitemaps when a recipe changes. A source that reads anything other than element queries should call `ElementCaches::collectCacheTags()` or `ElementCaches::setCacheExpiryDate()` while it builds, or its sitemaps stay cached until `cacheDuration` passes.

## Changing sitemaps with events

Craft dispatches `CraftCms\Cms\Sitemap\Events\SitemapUrlResolving` for each URL as it builds a sitemap page. Listeners can change the URL or drop it:

```php
use CraftCms\Cms\Sitemap\Events\SitemapUrlResolving;
use Illuminate\Support\Facades\Event;

Event::listen(function (SitemapUrlResolving $event) {
    if ($event->url->element?->getFieldValue('noIndex')) {
        $event->include = false;
    }
});
```

The event has the URL as `$url`, a `SitemapUrl` with `loc`, `lastmod` and `element`, plus the `$source` handle, the sitemap `$key` and the `$site`. Dropping URLs leaves the page shorter than the page size. `count()` still includes them, so the index doesn't change.

Craft dispatches `CraftCms\Cms\Sitemap\Events\SitemapRendering` before it serves the index or a page. A listener can serve its own response instead:

```php
use CraftCms\Cms\Sitemap\Events\SitemapRendering;
use Illuminate\Support\Facades\Event;

Event::listen(function (SitemapRendering $event) {
    if ($event->source === null) {
        $event->handled = true;
        $event->response = response($this->buildIndex($event->sites), 200, [
            'Content-Type' => 'application/xml',
        ]);
    }
});
```

`$site`, `$source`, `$key` and `$page` are `null` for the index. When a listener sets `$handled` to `true` and leaves `$response` empty, Craft responds with a 404. Craft doesn't cache responses from listeners.

Both events run while Craft builds the sitemap as a logged-out visitor, so `currentUser()` returns `null` in listeners.
