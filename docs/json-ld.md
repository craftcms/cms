# JSON-LD

Craft describes each front-end page with a [JSON-LD](https://json-ld.org/) graph built from the [schema.org](https://schema.org/) vocabulary, which search engines read to understand what a page is about and who published it. The graph comes from site and entry type settings, so most pages get structured data without any template code.

The `<script type="application/ld+json">` tag goes in the `<head>` of every Twig page. Blade layouts get it where they print `@craftHead`:

```blade
<html>
<head>
    <title>{{ $entry->title }}</title>
    @craftHead
</head>
```

Only site templates rendered for site requests get a graph. Control panel pages, error pages, and installs running in `headlessMode` never do. Headless front ends get the graph from the [GraphQL API](#headless-sites) instead.

## The Graph

Each node in the graph has a key, which templates and event listeners use to find it:

| Key | Node |
| --- | --- |
| `identity` | The organization or person the site represents, from the site’s **Structured Data** settings. |
| `website` | The site itself, with `identity` as its publisher. |
| `webpage` | The current page. |
| `breadcrumb` | The page’s [breadcrumb trail](#breadcrumbs), when it has at least two items. |
| `article`, `author:0`, `author:1`, … | The entry and the authors who published it, when the entry type’s schema type is `Article` or one of its subtypes (like `BlogPosting` or `NewsArticle`). |
| `mainEntity` | The entry described as its schema type, for other types once the entry type maps fields to them. |

URLs in the graph come from the page’s element, or from the site’s base URL plus the request’s path. Craft never uses the request’s host, which a client controls.

Nodes point to each other with `@id`s that follow Yoast’s conventions (`#organization`, `#website`, and `#breadcrumb` or `#article` on the page URL), so other tools that use the same conventions can reference them.

## Site Settings

Each site’s edit screen has a **Structured Data** tab for the `identity` node:

| Setting | What it sets |
| --- | --- |
| **Publisher Type** | `Organization`, `Person`, or a schema.org subtype of either, like `LocalBusiness` or `NewsMediaOrganization`. The default is `Organization`. |
| **Publisher Name** | The name to publish. Leave it blank to use the site’s name. |
| **Logo** | An image asset, published as the organization’s `logo` or the person’s `image`. |
| **Profiles** | URLs of the publisher’s profiles elsewhere, like social networks or Wikipedia, published as `sameAs`. |

Craft stores these settings in project config only, under each site’s `schema` key. A site with the default settings stores nothing at all.

## Entry Type Settings

Entry types also have a **Structured Data** tab, which decides how Craft describes their entries.

**Schema Type** is the schema.org type for the entry, and defaults to `Article`. Article types get their own `article` node, with the entry’s title as its `headline` and its post and update dates. Page types like `FAQPage` or `AboutPage` replace the `webpage` node’s type instead. Choose `WebPage` to describe entries only as pages.

Any other type (`Event`, `Product`, `Recipe`, and so on) only gets a `mainEntity` node once the entry type maps at least one field to it. These types have required properties that Craft can’t fill on its own, and search engines flag nodes that leave them out.

The **Properties** table maps fields from the entry type’s field layout to schema.org properties. The **Property** menu lists common properties for the chosen type first, like `description` and `image` for every type, `recipeIngredient` for recipes, and `startDate` for events. Each property can only have one row. An empty table starts with `description` and `image` rows, so you only have to pick the fields.

> [!TIP]
> A field you just added to the field layout won’t show up in the **Field** menu until you save the entry type.

Craft converts field values to plain values before they go into the graph:

- Image assets become `ImageObject` nodes with absolute URLs, dimensions, and their alt text as a `caption`. Other assets become their absolute URLs.
- Related elements (categories, entries, tags, etc.) become their titles.
- Rich text and other HTML become plain text.
- Dates, numbers, and booleans stay as they are.

Fields with several values become a list, or a single value when they only have one. Craft leaves out empty values and values that don’t fit these rules, like table rows.

### Authors

Article entries only publish their authors’ names when **Publish author names** is on. It’s off by default, since a name in structured data is public to anyone who views the page source. Craft only publishes authors who have a full name (or a name given by a `UserNameResolving` listener), and _never_ falls back to usernames, which can be email addresses.

A field mapped to `author` replaces the entry’s authors entirely.

## Breadcrumbs

The breadcrumb trail starts with the site’s homepage and ends with the page’s element. In between are the element’s ancestors in its structure. Elements without ancestors (like entries in a channel) get the elements whose URIs their own URI starts with, so a `blog` single comes before `blog/my-post`.

The trail only includes live or enabled elements with URLs. When it has fewer than two items, it’s empty and the graph has no `breadcrumb` node.

Templates can print the same trail, so the breadcrumbs visitors see match the structured data:

```twig
{% set crumbs = jsonLd.breadcrumbs() %}
{% if crumbs %}
  <nav aria-label="Breadcrumbs">
    <ol>
      {% for crumb in crumbs %}
        <li>
          {% if loop.last %}
            <span aria-current="page">{{ crumb.name }}</span>
          {% else %}
            <a href="{{ crumb.url }}">{{ crumb.name }}</a>
          {% endif %}
        </li>
      {% endfor %}
    </ol>
  </nav>
{% endif %}
```

To change the trail for every page (adding a category before the entry, for example), listen for `CraftCms\Cms\PageMeta\Events\BreadcrumbsResolving`:

```php
use CraftCms\Cms\PageMeta\Events\BreadcrumbsResolving;
use Illuminate\Support\Facades\Event;

Event::listen(function (BreadcrumbsResolving $event) {
    $category = $event->element?->category->one();

    if ($category !== null) {
        array_splice($event->breadcrumbs, -1, 0, [
            ['name' => $category->title, 'url' => $category->getUrl()],
        ]);
    }
});
```

## Templates

Twig templates change the page’s graph through the `jsonLd` global, and Blade templates through the `CraftCms\Cms\Support\Facades\JsonLd` facade. Changes apply in the order they’re made, so a layout and the templates that extend it can each make their own.

```twig
{# Add a node of your own: #}
{% do jsonLd.add({
  '@type': 'Event',
  name: entry.title,
  startDate: entry.eventDate,
  location: entry.venue.one().title,
}) %}

{# Set properties on a node, by its key or its @type: #}
{% do jsonLd.merge('article', {articleSection: entry.category.one().title}) %}

{# Drop a node: #}
{% do jsonLd.remove('breadcrumb') %}
```

Blade templates make the same calls on the facade:

```blade
@php
    \CraftCms\Cms\Support\Facades\JsonLd::merge('article', [
        'articleSection' => $entry->category->one()?->title,
    ]);
@endphp
```

`merge()` and `remove()` take a node’s key, a list key like `author` (which matches `author:0`, `author:1`, and so on), or an `@type`. Setting a property to `null` with `merge()` removes it.

`jsonLd.disable()` removes core’s graph and everything added before it. The page has no JSON-LD at all unless a template adds nodes after that call.

A route that loads its own element (rather than matching an element’s URI) can make it the page’s subject with `jsonLd.use(entry)`. Breadcrumbs, mapped fields, and [Open Graph tags](open-graph.md) all describe that element afterward.

`jsonLd.graph()` returns the graph as it would render at that point, as a `CraftCms\Cms\JsonLd\SchemaGraph` object.

> [!TIP]
> Craft stores the calls made inside a `{% cache %}` tag with the cached output and replays them whenever it reads the cache, so cached partials change the graph the same way on every request.

## Headless Sites

Front ends that query entries through the GraphQL API can ask for the same graph, breadcrumbs, and [Open Graph tags](open-graph.md) a Twig page would get:

```graphql
{
  entry(section: "blog", slug: "my-post") {
    title
    jsonLd
    breadcrumbs { name url }
    openGraph { property name content }
  }
}
```

`jsonLd` is the graph as JSON, ready to print in a `<script type="application/ld+json">` tag. Craft escapes `<` and `>` in it, so a title can’t end the script early. `SchemaGraphResolving` listeners still apply, but template calls don’t, since no template renders.

Each entry is described in its own site, with that site’s settings and URLs. Entries without a URL get `null` for `jsonLd` and empty lists for `breadcrumbs` and `openGraph`.

> [!IMPORTANT]
> URLs in the graph come from each site’s base URL. Set it to the front end’s URL (like `https://example.com/`), not Craft’s, or search engines will see URLs that point to Craft.

## Extending

Plugins and modules can change the graph on every page by listening for `CraftCms\Cms\JsonLd\Events\SchemaGraphResolving`. It fires once core has built the graph and before templates’ changes apply.

```php
use CraftCms\Cms\JsonLd\Events\SchemaGraphResolving;
use Illuminate\Support\Facades\Event;

Event::listen(function (SchemaGraphResolving $event) {
    $event->graph->merge('identity', ['foundingDate' => '2014-04-04']);

    if ($event->context->schemaTypeIs('Recipe')) {
        $event->graph->merge('mainEntity', ['recipeCuisine' => 'Belgian']);
    }
});
```

`$event->graph` has the same `set()`, `add()`, `merge()`, `remove()`, and `clear()` methods templates use, and `$event->context` holds the site, the element, the page URL, the entry type’s settings, and the mapped field values the graph was built from. A graph without any nodes renders no script.

`CraftCms\Cms\JsonLd\Vocabulary` answers questions about schema.org itself: `types()`, `hasType()`, `properties()`, `hasProperty()`, and `isA()`, which checks whether one type is a subtype of another (`LocalBusiness` is an `Organization`). It includes schema.org’s pending and extension types, but not data types like `Text`, or types and properties schema.org has superseded.

> [!NOTE]
> `composer generate-schema-org` builds the vocabulary from a pinned schema.org release, and it ships in the `craftcms/cms-assets` package. In a checkout of the Craft repository, run `composer generate-assets` to create it along with the other generated assets.
