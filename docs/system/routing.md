# Routing

Routing is the process by which Craft directs incoming requests to specific content or functionality.

<!-- more -->

::: tip
Craft exists as a tenant within your Laravel application, binding only to routes it actually serves.
:::

Understanding Craft’s high-level approach to routing can help you troubleshoot template loading, plugin action URLs, dynamic routes, and unexpected 404 errors.
While this list is an abstraction, it represents the order of Craft’s internal checks:

0. **Should the application handle this request in the first place?**

    It’s important to keep in mind that Laravel doesn’t get involved for *every* request that touches your server—just those that go through your `index.php`.

    The `.htaccess` file that [comes with Craft](https://github.com/craftcms/craft/blob/6.x/public/.htaccess) will silently send all requests that don’t match a directory or file on your web server to `index.php`. If you point your browser directly at a file that *does* exist (such as an image, CSS, or JavaScript file), your web server will serve that file directly, without initializing Craft or PHP.

0. **Did the request match a route?**

    Every request that _does_ make it to the application will cause Craft to initialize, but middleware that handle many of the following cases is only active during requests that Craft actually serves.

    Craft registers routes for authorization, control panel features, and other actions, as well as a “fallback” route to capture dynamic element URIs and templates (both of which are represented here in later steps).

    Plugins (and your application) can define [custom routes](#custom-routes), as well.

0. **Is it an action request?**

    [Action requests](../reference/http-api.md) either have a path that begins with `/actions/` (or whatever your `actionTrigger` config setting is set to), or include an `action` parameter in the POST body or query string.
    Every request Craft handles is ultimately routed to a controller action, but explicit action requests take precedence and guarantee that essential features are always accessible.
    If you look at your browser’s _Network_ tab while using the control panel, you may see these requests, like `/actions/users/session-info`.

    ::: warning
    Action requests are fully-supported in Craft 6.x for compatibility, but may be deprecated in a future version.
    :::

0. **Is it a control panel request?**

    Any request to a path beginning with the `cpTrigger` setting (`admin`, by default) uses the [control panel](control-panel.md) request context.
    This means that _only_ control panel-specific routes are considered, and authentication is enforced.
    Craft does not look for element URIs, evaluate site routes (whether [defined via the control panel](#dynamic-routes) or [`routes.php`](#advanced-routing-with-url-rules)), or check for path matches in your `resources/views/` directory.

    ::: warning
    Setting `cpTrigger` to `null` or `''` (an empty string) means that _all_ requests that reach this stage will be treated as control panel requests.
    This is usually only appropriate for [headless](#headless) sites, and comes with some drawbacks.
    :::

0. **Is it an element request?**

    If the URI matches an [element](elements.md)’s URI, Craft lets the element decide how to route the request.
    For example, if an [entry](../reference/element-types/entries.md)’s URI is requested, Craft will render the template specified in its section’s settings, automatically injecting an [`entry` variable](../reference/twig/global-variables.md#other-elements).
    Only elements that have URLs, are enabled, and [live](drafts-revisions.md#statuses-visibility) are eligible for matching in this way.

    Whenever an element is saved, its URI is rendered and stored in the `elements_sites` database table.

    ::: tip
    You can configure entries to route to a custom controller with the **Route To** section setting.
    Use a string like `App\Http\Controllers\ClassifiedsController@show`, with a fully-qualified class name and an optional method (following an `@` sign).
    :::

0. **404**

    When no routes match the request (and the fallback route fails to find an element), the application throws an `Illuminate\Http\Exceptions\HttpResponseException` with code `404`.

    This bubbles out through its middleware stack, and—if uncaught—is eventually sent to the client using one of the app’s error views (or a stack trace, when `APP_DEBUG` is enabled).
    Craft still has a couple more checks to do before letting that happen, though.

0. **Does the URI match a template?**

    Craft will check if the URI is a valid [template path](../development/templates.md#template-paths).
    If it is, Craft renders the matched template.

    ::: tip
    If any of the URI segments begin with an underscore (e.g. `blog/_archive/index`), Craft skips this step.
    As a result, [hidden templates](../development/templates.md#hidden-templates) are never matched.
    :::

0. **Redirects**

    When a 404 exception is thrown, Craft does one final check for a matching [redirect](#redirection) rule.
    If one is found, the exception is dropped and a 300-level response is sent.

::: warning
If an exception is thrown at any point during a request, Craft will display an error page instead of the expected content.

If `APP_DEBUG` is enabled, an error report for the exception will be shown.
Otherwise, an error will be returned using either your [custom error template](#error-templates) or Craft’s own default.
:::

## Custom Routes

In addition to Craft’s automatic routing for elements and templates, you can map any number of other URLs to custom functionality.

::: tip
Laravel’s [routing documentation](laravel:routing) covers this in much greater detail—we’re only going to look at Craft-specific features, here.
:::

### Project Config

Craft provides a friendly control panel interface for creating simple routes.
To create a new route, go to <Journey path="Settings, Routes" /> and choose **New route**.
A modal window will appear where you can define the route settings:

- What should the URI look like?
- Where should the request get routed?
- Which site does the route apply to?

In some cases, you may want a URL to load a [template](../development/templates.md), but its location in your `resources/views/` folder doesn’t agree with the URI (therefore missing step #7), or the URI itself is “dynamic” or parameterized.

A good example of this is an “archive” browseable by year, controlled by a path segment in the URL (e.g. `blog/2025`).
Remembering to create an entry, static route, or template each year would be impractical—instead, you can define a single route with placeholders for dynamic segments:

![Creating a New Route](../images/routing-creating-new-route.png)

The first setting can contain [tokens](#available-tokens), which represent a range of possible matches, rather than a specific string.
The `year` token, for example, represents four consecutive digits.
Tokens can be anywhere in a route, and do not need exclusive control over a path segment (i.e. `blog/daily-summary/{year}-{month}-{day}`).
When you click on a token, Craft inserts it into the URI setting wherever the cursor is.

If you want to match URIs that look like `blog/2025`, type `blog/` into the URI field, then insert the `year` token.

::: tip
Route URIs should _not_ begin with a slash (`/`), and cannot contain query strings (`?`) or fragments (`#`).
:::

After defining your URI pattern and entering a target, press **Save**.

When you point your browser to `https://my-project.tld/blog/2025`, it will match your new route, and Craft will render the specified template with a variable named `year`, corresponding to the token:

```twig
{# Fetch posts in the specified `year`: #}
{% set posts = entries()
  .section('posts')
  .postDate([
    'and',
    ">= #{year}",
    "< #{year + 1}",
  ])
  .all() %}

{% for post in posts %}
  <article>
    <h2>{{ post.title }}</h2>
    {{ post.description | md }}
    <a href="{{ post.url }}">{{ 'Read More' | t }}</a>
  </article>
{% endfor %}
```

::: tip
If you wanted to break the archive into smaller logical chunks, you could use additional [tokens](#available-tokens) to collect results by month—or even by day!
:::

The order of your routes is important!
New routes are appended to this list, but can be dragged-and-dropped <Icon kind="move" /> into the desired order.

### Available Tokens

The following tokens are available in the URI setting:

- `*` – Any string of characters, except for a forward slash (`/`)
- `day` – Day of a month (`1`-`31` or `01`-`31`)
- `month` – Numeric representation of a month (1-12 or 01-12)
- `number` – Any positive integer
- `page` – Any positive integer
- `uid` – A v4 compatible UUID (universally unique ID)
- `slug` – Any string of characters, except for a forward slash (`/`)
- `tag` – Any string of characters, except for a forward slash (`/`)
- `year` – Four consecutive digits

::: tip
If you define a route using a wildcard token (`*`) in the control panel, the captured value will automatically be available as a named parameter called `any`.

The template for `my-project.tld/foo/some-slug` could then use `{{ any }}`:

```twig
It seems you’re looking for `{{ any }}`.
{# output: It seems you’re looking for `some-slug`. #}
```
:::

### Native Routes

Every route in your application (including from Craft, plugins, and other Laravel packages) is ultimately registered via PHP.
Craft projects are actually somewhat unusual in the Laravel world, in that the majority of routes are _not_ registered by the host application.

When you do need to define a custom route, you’ll add it to a `routes/web.php` file:

```php
Route::get('chance', function () {
    return random_int(0, 100);
});
```

::: tip
Laravel’s [routing documentation](laravel:routing) contains a wealth of examples for constructing routes and responses.
:::

To wrap a custom route in the same security and convenience features that other Craft routes benefit from, add the `craft` and `craft.web` middleware:

```php
Route::middleware(['craft', 'craft.web'])->group(function () {
    // Render a template:
    Route::view('blog/{year}', 'blog/_archive/year')
        ->whereNumber('year');
});
```

A view route like this will automatically resolve the specified template (`blog/_archive/year.twig` or `blog/_archive/year.blade.php`), and pass in any route params.
When a client requests a URI like `/blog/2022`, the template will receive a `year` variable populated with `2022`—just like the project config example.

_Unlike_ the [project config](#project-config) example, there’s nothing special about this `{year}` param.
In fact, we’d need to be more specific to achieve identical behavior:

```php
Route::view('blog/{year}', 'blog/_archive/year')
    // Enforce four-digit year:
    ->where(['year' => '[0-9]{4}');
```

If you prefer to keep queries and logic out of your templates, you can just as easily route to a controller:

::: code
```php Routes
use App\Blog\Http\ArchiveController;

Route::get('blog/{year}', [ArchiveController::class, 'year'])
    ->whereNumber('year');
```
```php Controller
namespace App\Blog\Http;

use function CraftCms\Cms\pageTemplate;

class ArchiveController {
    public function year(int $year) {
        // Load entries...

        return pageTemplate('blog/_archive/year', [
            'posts' => $posts,
            // ...additional variables
        ]);
    }
}
```
:::

## Error Templates

When an error is encountered, Craft looks in your `resources/views/errors/` directory for a few special templates:

1. A template matching the error’s status code, like `404.twig`;
1. A template named `offline.twig` (for 503 errors);
1. A generic template named `error.twig`;

Anything other than an `HttpException` is converted into a 500-level `HttpException` before resolving and rendering an error template.

Before rendering a 404 template for a site request, Craft applies [redirects](#redirection), then serves [XML sitemaps](sitemaps.md) at their URLs, such as `sitemap.xml`.

Localized error templates are also honored, so `resources/views/siteHandle/errors/*` is scanned before `resources/views/errors/*`.
Unlike earlier versions of Craft, the location of error templates cannot be customized.

If Craft finds a matching error template, it’s rendered with the following variables:

- `message` — The exception’s `message`
- `code` — A low-level error code, not necessarily an HTTP status code.
- `file` — Full path to the file that threw the exception.
- `line` — Line number in the `file` where the exception occurred.
- `statusCode` — error’s HTTP status code
- `exception` — An `HttpException` that represents the error.

Craft also unpacks the original exception’s public properties into template variables.

::: tip
Custom error templates are only used when `APP_DEBUG` is **disabled**.
When it’s enabled, an exception view will be rendered instead.

Logged-in administrators can also enable **Show full exception views when Dev Mode is disabled** in their [preferences](user-management.md).
:::

If Craft _can’t_ find an appropriate template, it renders the built-in front-end error template.
This view can be customized via CSS using the `cp.systemTemplateCss` config setting.
Full reference for the CSS variables used on this page are [available in the source](repo:craftcms/cms/blob/6.x/packages/craftcms-legacy/theme/src/fe.css).

### Redirection

::: tip
This section describes a legacy feature that is mostly supplanted by Laravel’s [`redirect()` response helper](laravel:responses#redirects).
:::

Craft also supports a `config/craft/redirects.php` config file that can contain any number of rules.
Redirects are only evaluated after Craft decides it can’t serve the request and begins handling the HTTP exception.

Each item in the returned array is a “rule,” and rules are evaluated from top to bottom.
The simplest rule is a case-insensitive mapping from one path to another:

```php
return [
    'old/path' => 'new/path',
];
```

This key-value syntax is equivalent to explicitly declaring a `from` and `to` key in the rule:

```php
return [
    [
        'from' => 'old/path',
        'to' => 'new/path',
    ],
];
```

When using an array, you may also include `caseSensitive` and `statusCode` keys for more control over the rule’s behavior:

```php
return [
    [
        'from' => 'old/path',
        'to' => 'new/path',
        'caseSensitive' => true,
        // Defaults to 302 (“Temporary”)
        'statusCode' => 301, // “Permanent”
    ],
];
```

::: tip
To send a user to the homepage, use an empty string (`''`) for the `to` value.
:::

Rules can contain parameters, as well:

```php
return [
  'posts/<year:\d{4}>/<slug:{slug}>' => 'news/<year>-<slug>',
];
```

Named parameters can be used in the `to` value by wrapping them in angle brackets, like `<year>` and `<slug>` in this example.

If you need complete control over the matching _and_ redirection logic, create a rule with a `match` key, set to a closure:

```php
return [
    [
        'match' => function (\Psr\Http\Message\UriInterface $url): ?string {
            // Match a path:
            if ($url->getPath() !== 'customer_order.aspx') {
                return null;
            }

            // Or test for the presence of a query parameter:
            parse_str($url->getQuery(), $params);

            if (! isset($params['orderId'])) {
                return null;
            }

            return sprintf('account/orders/%s', $params['orderId']);
        },
        'statusCode' => 301,
    ],
];
```

You may return `null` from a match callback to skip the rule and continue processing.
Callbacks are only invoked if all previous rules fail to match.

#### Multi-Site Redirection

Unlike routes, redirection rules are processed globally, and matched against full paths.
For example, a rule like `old/page` would _not_ catch a request path beginning with a site’s base path, like `/secondary-site/old/page`.
You may parameterize rules to match multiple sites’ base paths (i.e: `<site:{slug}>/old/page`), or define individual rules for each relevant site.

However, as part of Craft’s normal routing behavior, every front-end request is handled in the context of a site—typically one with the correct hostname and the longest matching base path, or the “default” site when none match.
When a redirect rule is evaluated, its `to` value is treated as site-relative, meaning this rule…

```php
return [
    'corporate/team' => 'about-us',
];
```

…behaves differently depending on whether or not a site exists with the base path `corporate`.
_Without_, it would redirect normally (`/corporate/team` to `/about-us`), but _with_, requests to `/corporate/team` would actually end up at `/corporate/about-us`, because Craft tried to route the request in the “Corporate” site context.

To avoid this ambiguity, prefix the destination with a slash (`/`) to make it an “absolute” path:

```php
return [
    'corporate/team' => '/about-us',
];
```

## Headless

Enabling the `headlessMode` setting skips three routing steps:

- No lookup is done against known element URIs;
- [Project config routes](#project-config) are ignored;
- The `resources/views/` folder is not checked for matching paths;

Craft doesn’t serve [XML sitemaps](sitemaps.md) in headless mode, either. Front ends can get them with the [`sitemap` GraphQL query](sitemaps.md#headless-front-ends).

Even when your Craft instance hosts no valid front-end URLs, you must access the control panel via its path (`/admin`, by default)—or set `cpTrigger` to `null` or `''` (an empty string).
