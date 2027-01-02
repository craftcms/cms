# Markdown Responses

Craft can serve a Markdown version of any front-end page, for AI agents and other clients that read text more easily than HTML. It renders the page as usual, then converts its HTML to Markdown, so templates need no changes.

<!-- more -->

Markdown responses are off by default. Turn them on with the `markdownResponses` config setting, which takes the [settings](#settings) below:

::: code
```php Static Config
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Config\MarkdownResponsesConfig;

return GeneralConfig::create()
    ->markdownResponses(MarkdownResponsesConfig::create()
        ->enabled()
        ->addExcludedUriPatterns('account/*')
    )
;
```
```shell Environment Override
CRAFT_MARKDOWN_RESPONSES_ENABLED=true
CRAFT_MARKDOWN_RESPONSES_EXCLUDED_URI_PATTERNS='account/*'
```
:::

## Requesting Markdown

Once they’re on, a client can get a page’s Markdown in three ways:

| Request | Response |
| --- | --- |
| The page’s URL with `.md` appended, like `/about.md`. A site’s home page is `index.md` under its base URL, like `/de/index.md`. | The Markdown. |
| The page’s own URL, with an `Accept: text/markdown` header. | The Markdown at the page’s URL, marked `private` and varying on `Accept`, so shared caches don’t serve it in place of the HTML. |
| The page’s own URL, from a user agent that matches `detectViaUserAgents`, such as `ClaudeBot` or `GPTBot`. | A 302 redirect to the `.md` URL. |

Markdown responses carry an `X-Robots-Tag: noindex` header, so search engines keep indexing the HTML page.

Every other request for an HTML page gets the page as usual, with a `Link` header that points clients to its `.md` URL:

```text
Link: <https://example.com/about.md>; rel="alternate"; type="text/markdown"
```

Craft only converts successful HTML responses from site templates and element routes. A `.md` URL returns a 404 for a page that doesn’t exist, a URI that matches `excludedUriPatterns`, a response that isn’t HTML, and any route outside Craft’s own front-end routing. Craft never converts control panel, action, preview, or token requests, requests other than `GET` and `HEAD`, or anything while `headlessMode` is on.

The [`|markdownUrl`](../reference/twig/filters.md#markdownurl) filter returns the `.md` URL for a page, for links in an `llms.txt` template and other output. It returns `null` when Markdown responses or their `.md` URLs are turned off.

```twig
{% for entry in craft.entries().section('docs').all() %}
- [{{ entry.title }}]({{ entry.url|markdownUrl }})
{% endfor %}
```

## Settings

| Setting | Default | Purpose |
| --- | --- | --- |
| `enabled` | `false` | Whether Craft serves front-end pages as Markdown. |
| `detectViaMdSuffix` | `true` | Whether `.md` URLs return Markdown. |
| `detectViaAcceptHeader` | `true` | Whether `Accept: text/markdown` requests get Markdown at the page’s URL. |
| `detectViaUserAgents` | Common AI agents | Case-insensitive user-agent substrings to redirect to the `.md` URL. `addUserAgents()` adds to the list. |
| `excludedUriPatterns` | `[]` | Site-relative URI patterns, like `account/*`, that Craft never serves as Markdown. |
| `cache` | `true` | Whether Craft caches converted Markdown for guests. |
| `cacheDuration` | `86400` | The longest time, in seconds, to cache converted Markdown. |
| `ignoredQueryParams` | Common tracking parameters | Query parameters that cached Markdown ignores, like `utm_source`. |
| `contentSignals` | `[]` | Values for a `Content-Signal` header, like `['ai-train' => 'no', 'search' => 'yes']`. |
| `driver` | `'league'` | The HTML-to-Markdown converter. See [Converters](#converters). |
| `preprocessors` | Removes non-content elements | Classes that change the HTML before conversion. |
| `postprocessors` | Decodes entities, collapses blank lines | Classes that change the Markdown after conversion. |

Each list setting has an `add*()` method that adds to the defaults rather than replacing them, like `addPreprocessors()` and `addIgnoredQueryParams()`. Environment variables can override any setting with `CRAFT_MARKDOWN_RESPONSES_{SETTING}`, and take comma-separated values for lists.

## Caching

Craft caches each page’s converted Markdown for guests, until `cacheDuration` passes or an element on the page changes, the same way it tracks [`{% cache %}` tags](../reference/twig/tags.md#cache). Logged-in users and requests in `devMode` always get a fresh conversion, since their pages can differ.

To clear every cached page, choose **Markdown responses** in **Utilities** → **Clear Caches**, which only lists it while Markdown responses are on.

## Templates That Return Markdown

A template can return its own Markdown by setting a `text/markdown` content type. Craft sends it as it is, without converting it:

```twig
{% header "Content-Type: text/markdown; charset=UTF-8" %}
# {{ entry.title }}

{{ entry.summary }}
```

## Converters

Craft converts HTML with [league/html-to-markdown](https://github.com/thephpleague/html-to-markdown), registered as the `league` driver on the `CraftCms\Cms\MarkdownResponses\MarkdownConverters` manager. Before conversion, the default preprocessor removes the `<head>`, scripts, styles, `<noscript>`, `<template>`, `<iframe>`, and `<svg>` elements, so the Markdown holds only the page’s content.

A plugin or module can add its own converter, implementing `CraftCms\Cms\MarkdownResponses\Contracts\HtmlToMarkdownConverter`, and select it with the `driver` setting:

```php
use CraftCms\Cms\MarkdownResponses\MarkdownConverters;

app(MarkdownConverters::class)->extend('custom', fn () => new MyConverter());
```

Preprocessors and postprocessors are invokable classes that take a string and return one:

```php
class RemoveSiteNavigation
{
    public function __invoke(string $html): string
    {
        return preg_replace('/<nav\b.*?<\/nav>/s', '', $html);
    }
}
```

## Events

`CraftCms\Cms\MarkdownResponses\Events\MarkdownConverting` fires before Craft converts a page. Listeners can change its `$html`, set `$cache` to `false` to keep its Markdown out of the cache, or set `$isValid` to `false` to cancel the conversion. A canceled `.md` request returns a 404, and a canceled `Accept: text/markdown` request gets the HTML page.

`CraftCms\Cms\MarkdownResponses\Events\MarkdownConverted` fires after conversion, and listeners can change its `$markdown` before Craft sends and caches it.

```php
use CraftCms\Cms\MarkdownResponses\Events\MarkdownConverting;
use Illuminate\Support\Facades\Event;

Event::listen(function (MarkdownConverting $event) {
    if ($event->request->is('members/*')) {
        $event->isValid = false;
    }
});
```
