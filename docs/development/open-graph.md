# Open Graph

Craft can add [Open Graph](https://ogp.me/) and X card `<meta>` tags to a page, which social networks and chat apps read to build link previews. Unlike [JSON-LD](json-ld.md), these tags are opt-in: a page gets none until a template sets something.

Twig templates set tags through the `og` global, and Blade templates through the `CraftCms\Cms\Support\Facades\Og` facade. Once the page renders, Craft adds the tags to the `<head>` of every Twig page. Blade layouts get them where they print `@craftHead`.

```twig
{% do og.set({
  title: entry.title,
  description: entry.summary,
  image: entry.heroImage.one(),
  twitter: {site: '@craftcms'},
}) %}
```

```blade
@php
    \CraftCms\Cms\Support\Facades\Og::set([
        'title' => $entry->title,
        'description' => $entry->summary,
        'image' => $entry->heroImage->one(),
    ]);
@endphp
```

Like JSON-LD, the tags only appear on site templates rendered for site requests. Control panel pages, error pages, and installs running in `headlessMode` never get them. Headless front ends can query an entry’s `openGraph` field through the GraphQL API, which returns the tags `og.fromElement()` would set, as `property`, `name`, and `content` attributes. See [Headless Sites](json-ld.md#headless-sites).

## Setting Tags

`og.set()` takes a hash of values. Later calls override earlier ones, so a layout can set site-wide values and the page template the rest. Setting a value to `null` removes it.

| Key | Tags |
| --- | --- |
| `type` | `og:type` |
| `title` | `og:title` |
| `description` | `og:description` |
| `url` | `og:url`. Relative URLs are made absolute with the site’s base URL. |
| `siteName` | `og:site_name` |
| `locale` | `og:locale` |
| `image` | `og:image` and its `type`, `width`, `height`, and `alt` tags. See [Images](#images). |
| `article` | `article:*` tags, from a hash of `publishedTime`, `modifiedTime`, `expirationTime`, `author`, `section`, and `tag`. `author` and `tag` can be lists. |
| `twitter` | `twitter:*` tags, from a hash of `card`, `site`, `creator`, and `title`, `description`, and `image` for X to show instead of the Open Graph ones. |

Any other key throws an exception, so typos don’t go unnoticed.

The `article` and `twitter` hashes merge with what was set before, so a layout can set `twitter.site` and an entry template `twitter.creator`:

```twig
{# _layout.twig #}
{% do og.set({twitter: {site: '@craftcms'}}) %}

{# blog/_entry.twig #}
{% do og.set({
  type: 'article',
  article: {
    publishedTime: entry.postDate,
    section: entry.category.one().title ?? null,
    tag: entry.tags.all()|column('title'),
  },
  twitter: {creator: '@brandonkelly'},
}) %}
```

Dates can be `DateTime` objects, which Craft formats as ISO 8601.

Use `og.tag()` for tags `set()` doesn’t cover. A list adds a tag per item, and `null` removes the tag. Tags that start with `twitter:` use a `name` attribute, and everything else a `property` attribute.

```twig
{% do og.tag('fb:app_id', '1234567890') %}
{% do og.tag('product:price:amount', product.price) %}
```

## Tags From an Element

`og.fromElement()` sets the title, description, image, and URL from an entry, using the fields its entry type maps to schema.org properties on its [**Structured Data** tab](json-ld.md#entry-type-settings):

- The title comes from the field mapped to `headline` or `name`, or else the entry’s title.
- The description comes from the field mapped to `description`.
- The image comes from the field mapped to `image`.
- Entries whose schema type is `Article` or one of its subtypes get `og:type` set to `article`, plus their post and update dates. Other elements get `website`.

```twig
{% do og.fromElement() %}
{% do og.set({twitter: {creator: '@brandonkelly'}}) %}
```

Without an argument, it uses the page’s element (or the element passed to `jsonLd.use()`). Pass an element to describe a different one. Call `set()` after it to override any of its values.

## Images

`image` takes an asset, a URL, a hash, or a list of any of these, which adds an `og:image` for each. A hash has an `asset` or a `url`, and can set a `transform`, `alt`, `width`, and `height`:

```twig
{% do og.set({
  image: {
    asset: entry.heroImage.one(),
    transform: {width: 1200, height: 1200, mode: 'crop'},
    alt: 'The new office from across the river',
  },
}) %}
```

Image assets get their dimensions, MIME type, and alt text from the asset. Assets that aren’t images are left out.

Assets use the `shareTransform` image setting unless they set their own `transform`. It defaults to a 1200×630 crop, the 1.91:1 ratio Facebook, LinkedIn, and X use for large link previews. Set `transform` to `false` to use the original image, or change the default in `config/craft/general.php`:

```php
->images(\CraftCms\Cms\Config\ImagesConfig::create()
    ->shareTransform('social')
)
```

`shareTransform` takes a transform handle, a transform definition, or `null` to use original images.

Craft generates share images while the page renders, rather than pointing tags to a URL that generates them later. Crawlers and page caches keep the first URL they see, so it has to point to the finished file.

## Defaults

Once a template sets anything, Craft fills in the tags it left out:

| Tag | Default |
| --- | --- |
| `og:type` | `website` |
| `og:url` | The page’s URL: its element’s URL, or the site’s base URL plus the request’s path |
| `og:site_name` | The site’s name |
| `og:locale` | The site’s language, like `en_US` |
| `twitter:card` | `summary_large_image` when the page has an image, or `summary` |

X falls back to the Open Graph title, description, and image on its own, so Craft only adds `twitter:title`, `twitter:description`, and `twitter:image` when templates set them.

> [!TIP]
> Craft stores the calls made inside a `{% cache %}` tag with the cached output and replays them whenever it reads the cache, so cached partials set the same tags on every request.

## Extending

Plugins and modules can change the tags on every page by listening for `CraftCms\Cms\OpenGraph\Events\OpenGraphTagsRendering`. Its `$tags` property is a list of each `<meta>` tag’s attributes, in the order they render. Setting it to an empty list leaves the page without tags, for plugins that print their own.

```php
use CraftCms\Cms\OpenGraph\Events\OpenGraphTagsRendering;
use Illuminate\Support\Facades\Event;

Event::listen(function (OpenGraphTagsRendering $event) {
    $event->tags[] = ['property' => 'fb:app_id', 'content' => '1234567890'];
});
```

The event only fires on pages whose templates set tags, and for each entry whose `openGraph` field a GraphQL query asks for.
