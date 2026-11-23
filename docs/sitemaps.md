# XML sitemaps

Craft serves [XML sitemaps](https://www.sitemaps.org/protocol.html) for every site that has URLs. They list live entries that have URLs, along with when each entry last changed, and can also list the files in volumes with public URLs, so search engines can find pages without crawling links. Sites need no templates or plugins for this.

Each host gets one sitemap index at `sitemap.xml`. The index lists a sitemap for each site and section, split into pages:

```text
https://example.com/sitemap.xml                           index of every sitemap on the host
https://example.com/sitemap-en-entries-blog-1.xml         first page of the Blog section in the English site
https://example.com/sitemap-en-entries-blog-2.xml         second page of the Blog section in the English site
https://example.com/de/sitemap-de-entries-blog-1.xml      first page of the Blog section in the German site
```

Sitemap file names follow `sitemap-{site}-{source}-{page}.xml`, where `{site}` is a site handle, `{source}` is a sitemap source handle, and `{page}` starts at 1. Core registers one source for each section with URLs, using the handle `entries-{section}`, and one for each volume with public URLs on a site's host, using the handle `assets-{volume}`. Each site's sitemaps sit under its base URL.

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
        Sitemaps->>Source: urls($site, 0, 1000)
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

A section's source lists an entry when all of these are true:

- It's live: enabled, past its post date, and not yet expired.
- It has a URI in the site.
- It isn't a draft or revision.
- It matches the section's criteria on Settings → Sitemaps, if there are any. Singles have no criteria.

Nested entries with their own URIs, such as Matrix entries with URLs, appear in the sitemap of their root owner's section.

Each URL's `<lastmod>` is the later of the entry's last save and the last change to its URI in that site. Saving a nested entry also updates its owner's `<lastmod>`. The index gives each sitemap the newest `<lastmod>` among its URLs.

### Asset files

Sitemaps leave volumes out until an administrator includes them on Settings → Sitemaps. Most volumes hold images and other files that search engines find through the pages that use them, so listing them adds noise. Documents such as PDFs are a common reason to include a volume, using criteria such as "File Type is PDF".

A volume's source lists each enabled asset in it that matches the volume's criteria, with the asset's last save as its `<lastmod>`.

A sitemap can only list URLs on its own host, under its own folder, and an asset has the same URL in every site. So on each host, a volume's files go in the sitemap of the site whose base URL most closely contains the volume's URL. With sites at `example.com/` and `example.com/de/`, files at `example.com/uploads/` go in the first site's sitemap, and files at `example.com/de/uploads/` go in the second's. A root-relative volume URL, such as `/uploads`, is on every host that has a site. Settings → Sitemaps doesn't list volumes whose files are on a host without a site, such as a CDN, because no sitemap can list them.

## Settings → Sitemaps

Administrators configure sitemaps on Settings → Sitemaps. Craft stores the settings in project config, so the page is read-only when `allowAdminChanges` is off.

| Setting | Default | Purpose |
| --- | --- | --- |
| Enable sitemaps | On | Whether Craft serves sitemaps at all. |
| URLs per Page | 1,000 | How many URLs each sitemap page lists, from 1 to 50,000. Smaller pages are faster to build and cache. |

Below those, the page lists each sitemap source as a row: one per section with URLs, one per volume with public URLs on a site's host, plus any that plugins register. Each row shows a summary, such as "All entries", "1 filter", or "Not included", and a switch to include or exclude the source. Expand a row to edit its criteria, a condition that limits which elements the source lists.

Singles have only the switch. A single has one entry, so the switch already covers it, and turning the entry off for a site drops it from that site's sitemap.

A section's criteria builder offers the same rules as entry conditions elsewhere, such as Entry Type, URI, and rules for custom fields. It leaves out the Section rule, because each section has its own criteria. A Lightswitch field such as "Hide from sitemap" works well for excluding individual entries.

A volume's criteria builder offers the asset condition rules, such as File Type, Filename, and rules for custom fields. It leaves out the Volume rule, for the same reason.

The criteria builder doesn't offer rules that depend on the logged-in user, such as "Viewable" and "Savable". Craft builds every sitemap as a logged-out visitor, so any such rule, including one from a plugin, gives the answer a crawler would get.

Craft only writes settings that differ from the defaults to project config. It stores each source's settings under the source's handle, such as `entries-blog`, so an included volume stores `enabled: true`. Changing a section's or volume's handle also changes its sitemap URLs, so its sitemap settings reset to the defaults:

```yaml
sitemaps:
  enabled: false
  pageSize: 5000
  sources:
    entries-pages:
      enabled: false
    assets-documents:
      enabled: true
    entries-blog:
      condition:
        class: CraftCms\Cms\Entry\Conditions\EntryCondition
        elementType: CraftCms\Cms\Entry\Elements\Entry
        conditionRules:
          - class: CraftCms\Cms\Element\Conditions\SlugConditionRule
            operator: '!='
            value: privacy
            uid: 7d9e0b4c-0000-0000-0000-000000000000
```

### From an MCP client

The authenticated MCP server has two admin tools for the same settings. `sitemaps_get` returns them, along with each site's index URL and each source's handle, name, and condition class. `sitemaps_update` updates them, keeping any omitted settings unchanged so a client can turn one source off without resending the rest:

```json
{
  "sources": {
    "entries-pages": { "enabled": false },
    "entries-blog": { "condition": null }
  }
}
```

Passing `null` for `condition` clears the condition, so the source lists all its elements. `sitemaps_update` requires `allowAdminChanges`, like the settings page.

## Multi-site

Each site gets its own sitemaps, so Search Console reports how many of each site's pages it indexed. A sitemap can only list URLs below its own directory, so Craft serves each site's sitemaps under the site's base URL. Requests for a site's sitemap at another site's path get a 404.

Sites that share a host share one index. When `example.com/` and `example.com/de/` are both sites, `example.com/sitemap.xml` lists the sitemaps of both. When the sites on a host all sit under a common path, such as `example.com/shop/en/` and `example.com/shop/de/`, the index sits at `example.com/shop/sitemap.xml`. Settings → Sitemaps shows the index URL for the primary site.

Sites on separate hosts, such as `example.com` and `example.de`, each get their own index.

## Caching

Craft caches each sitemap file's XML and keeps it until an element it lists changes. Saving or deleting an entry or asset, saving a section or volume, and changing Settings → Sitemaps all clear the affected sitemaps. A cached sitemap also expires when the next pending entry's post date arrives or a listed entry's expiry date passes, so scheduled entries appear and disappear without a save. The `cacheDuration` config setting caps how long Craft keeps any sitemap.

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

The schema needs the "Query for XML sitemaps" permission, under Sitemaps. The sitemaps list entries and files from every included section and volume, including ones the schema can't otherwise query.

## Adding a sitemap source

A sitemap source supplies the URLs for one sitemap per site. Register sources in a service provider's `boot()` method:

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
        $sitemapSources->register(new RecipesSitemapSource());
    }
}
```

When the set of sitemaps changes at runtime, such as one per product type, register a closure instead. Craft calls it each time it builds a sitemap, the same way core lists one source per section:

```php
$sitemapSources->register(fn () => ProductTypes::all()->map(
    fn (ProductType $type) => new ProductsSitemapSource($type),
));
```

A source implements `CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface`:

| Method | Returns |
| --- | --- |
| `handle()` | The handle used in the source's file names, such as `recipes` or `products-shirts`. Must start with a letter, contain only letters, numbers, underscores, and hyphens, and have a letter after each hyphen. |
| `name()` | The name that labels the source's row on Settings → Sitemaps. |
| `enabledByDefault()` | Whether the sitemaps include the source until an administrator changes its switch. Core's section sources return `true`, and its volume sources return `false`. |
| `count($site)` | How many URLs the sitemap has. The index uses it to list the sitemap's pages, and leaves out sitemaps with none. |
| `lastModified($site)` | When the sitemap's newest URL changed, or `null`. |
| `urls($site, $offset, $limit)` | A page of `SitemapUrl` objects, in a stable order, as an array or a generator. |

Each method receives the site whose sitemap Craft is building, and should scope its results to that site. Search engines remember sitemap URLs, so keep handles stable. Craft also stores each source's settings under its handle. Handles must be unique, and core uses the `entries-` prefix for sections and `assets-` for volumes. Craft throws an exception when two sources share one.

A source that lists elements can implement `CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface` instead. It adds `elementType()`, which returns the element type the source lists. The source's row on Settings → Sitemaps then gets a criteria builder for that type, and the source applies the criteria with `SitemapSources::condition()`.

This source lists recipes in one sitemap per site and applies the recipe criteria from Settings → Sitemaps:

```php
<?php

namespace App\Sitemap;

use App\Elements\Recipe;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\SitemapSources;
use DateTimeInterface;
use Illuminate\Support\Facades\Date;

class RecipesSitemapSource implements ElementSitemapSourceInterface
{
    public function handle(): string
    {
        return 'recipes';
    }

    public function name(): string
    {
        return 'Recipes';
    }

    public function enabledByDefault(): bool
    {
        return true;
    }

    public function elementType(): string
    {
        return Recipe::class;
    }

    public function count(Site $site): int
    {
        return $this->query($site)->count();
    }

    public function lastModified(Site $site): ?DateTimeInterface
    {
        $date = $this->query($site)->max('elements.dateUpdated');

        return $date !== null ? Date::parse($date, 'UTC') : null;
    }

    public function urls(Site $site, int $offset, int $limit): iterable
    {
        $recipes = $this->query($site)
            ->orderBy('elements.id')
            ->offset($offset)
            ->limit($limit)
            ->all();

        $urls = [];

        foreach ($recipes as $recipe) {
            if ($url = $recipe->getUrl()) {
                $urls[] = new SitemapUrl($url, $recipe->dateUpdated, $recipe);
            }
        }

        return $urls;
    }

    private function query(Site $site): ElementQuery
    {
        $query = Recipe::find()
            ->siteId($site->id)
            ->uri(':notempty:');

        app(SitemapSources::class)->condition($this)?->modifyQuery($query);

        return $query;
    }
}
```

`SitemapSources::condition()` returns the criteria an administrator set for the source, or `null` when there are none. Craft leaves a source out of the index, and answers its pages with a 404, while its switch is off, so a source doesn't need to check that itself.

A page can list up to 50,000 URLs. To keep memory down on large pages, `urls()` can be a generator that loads elements a chunk at a time and yields each `SitemapUrl`. Craft keeps only each URL's `loc` and `lastmod`, not its element.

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

The event has the URL as `$url`, a `SitemapUrl` with `loc`, `lastmod`, and `element`, plus the `$source` handle, such as `entries-blog`, and the `$site`. Dropping URLs leaves the page shorter than the page size. `count()` still includes them, so the index doesn't change.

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

`$site`, `$source`, and `$page` are `null` for the index. When a listener sets `$handled` to `true` and leaves `$response` as `null`, Craft responds with a 404. Craft doesn't cache responses from listeners.

Both events run while Craft builds the sitemap as a logged-out visitor, so `currentUser()` returns `null` in listeners.
