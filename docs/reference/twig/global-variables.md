---
description: Discover objects and data available to you in any Twig context.
---

# Global Variables

A number of [global variables](https://twig.symfony.com/doc/3.x/templates.html#global-variables) are available to Twig (and [Blade](../../development/blade.md)) templates.
Some come from Twig itself, and some are Craft-specific.

<!-- more -->

Global variables are accessible in _every_ template, including [system messages](../../system/mail.md#system-messages) and [object templates](../../system/object-templates.md) used for element URIs.

This page is split into five sections:

1. [**Twig defaults**](#twig-defaults): Variables provided by Twig itself.
1. [**Craft**](#craft): Variables injected by Craft.
1. [**Constants**](#php-constants--equivalents): Equivalents of PHP constants.
1. [**Elements**](#automatically-loaded-elements): Auto-loaded elements.
1. [**Facades**](#facades): Proxies for many core APIs.

::: tip
These lists may be supplemented by plugins, so refer to their documentation to see what kind of functionality is exposed to your templates!
:::

## Twig Defaults

Global variables [provided directly by Twig](https://twig.symfony.com/doc/3.x/templates.html#global-variables).

Variable | Description
--- | ---
`_self` | The current template name.
`_context` | The currently-defined variables.
`_charset` | The current charset.

## Craft

Additional variables provided by Craft. 

Variable | Description
--- | ---
[_globals](#globals) | Get and set values on a globally-available store.
[craft](#craft-2) | A `CraftCms\Cms\Twig\Variables\CraftVariable` object.
[currentSite](#currentsite) | The requested site.
[currentUser](#currentuser) | The currently logged-in user.
[isInstalled](#isinstalled) | Whether Craft is installed.
[jsonLd](#jsonld) | The page’s [JSON-LD](../../development/json-ld.md) graph.
[loginUrl](#loginurl) | The URL to the front-end Login page.
[logoutUrl](#logouturl) | The URL to the front-end Logout page.
[now](#now) | The current date/time.
[og](#og) | The page’s [Open Graph and X card tags](../../development/open-graph.md).
[setPasswordUrl](#setpasswordurl) | The URL to the front-end [Reset Password](kb:front-end-user-accounts#reset-password-form) page.
[siteName](#sitename) | The name of the current site.
[siteUrl](#siteurl) | The base URL of the current site.
[systemName](#systemname) | The system name.
[today](#today) | Midnight of the current day.
[tomorrow](#tomorrow) | Midnight, tomorrow.
[yesterday](#yesterday) | Midnight, yesterday.
[Global set variables](#global-set-variables) | Variables for each of the global sets.
[Single variables](#singles) | Variables for each [single section](../element-types/entries.md#singles) entry.

### `_globals`

An empty [Collection](../../development/collections.md) object. You may set and get values with the corresponding methods:

```twig
{% do _globals.set('theme', 'dark') %}
{% do _globals.set({
  red: '#F00',
  green: '#0F0',
  blue: '#00F',
}) %}

{{ _globals.get('theme') }}
{# -> 'dark' #}

{{ _globals.get('red') }}
{# -> '#F00' #}
```

The `_globals` variable has all the native [collection methods](../../development/collections.md#methods), as well as a few that Craft provides (via [macros](https://laravel.com/docs/10.x/collections#method-macro))—including the `set()` method used in the example above, which adds support for setting multiple Collection keys at once.

::: tip
Note that we’re using Twig’s `do` tag to _set_ values. You can _get_ values in any kind of Twig expression—like an output statement or a `set` tag.
:::

If you need to set or manipulated _nested_ values, consider creating a top-level Collection object:

```twig
{% do _globals.set('events', collect()) %}

{# ... #}

{% do _globals.get('events').push("show:element:#{entry.id}") %}
```

View the current contents of the `_globals` variable by passing it to the [`dump` tag](tags.md#dump):

```twig
{# .all() turns the Collection into a plain array: #}
{% dump _globals.all() %}
```

### `craft`

A `CraftCms\Cms\Twig\Variables\CraftVariable` object, which provides access points to various helper functions and objects for templates. Many plugins will attach functionality here.

### `currentSite`

The requested site, represented by a `CraftCms\Cms\Site\Data\Site` object.

```twig
{{ currentSite.name }}
```

You can access all of the sites in the same group as the current site via `currentSite.group.sites`:

```twig
<nav>
  <ul>
    {% for site in currentSite.group.sites %}
      <li><a href="{{ alias(site.baseUrl) }}">{{ site.name }}</a></li>
    {% endfor %}
  </ul>
</nav>
```

### `currentUser`

The currently-logged-in user, represented by a `CraftCms\Cms\User\Elements\User` object, or `null` if no one is logged in.

```twig
{% if currentUser %}
  Welcome, {{ currentUser.friendlyName }}!
{% endif %}
```

::: warning
Some templates are rendered in contexts that don’t use sessions or have any concept of a “current user,” like the command line. [System messages](../../system/mail.md#system-messages) are also somewhat unintuitive in this regard, because the current user may not be the recipient!
:::

### `jsonLd`

A `CraftCms\Cms\JsonLd\JsonLd` object, for changing the JSON-LD graph Craft adds to the page’s `<head>`. See [JSON-LD](../../development/json-ld.md#templates).

```twig
{% do jsonLd.merge('webpage', { description: entry.summary }) %}
```

### `loginUrl`

The URL to your site’s login page, based on the <config5:loginPath> config setting.

```twig
{% if not currentUser %}
  <a href="{{ loginUrl }}">Login</a>
{% endif %}
```

If `loginPath` is set to `null` (as it is, in the starter project), this variable will also be `null`.

### `logoutUrl`

The URL Craft uses to log users out, based on the <config5:logoutPath> config setting. Note that Craft will automatically redirect users to your homepage after going here; there’s no such thing as a “logout _page_”.

```twig
{% if currentUser %}
  <a href="{{ logoutUrl }}">Logout</a>
{% endif %}
```

As with [`loginUrl`](#loginurl), if the `logoutPath` is set to `null`, this variable will also be `null`.

### `now`

A [DateTime](http://php.net/manual/en/class.datetime.php) object set to the current date and time.

```twig
Today is {{ now|date('M j, Y') }}.
```

### `og`

A `CraftCms\Cms\OpenGraph\OpenGraph` object, for the page’s Open Graph and X card tags. Craft adds no tags until a template sets one. See [Open Graph](../../development/open-graph.md).

```twig
{% do og.fromElement(entry) %}
```

### `setPasswordUrl`

The URL to [`setPasswordRequestPath`](config5:setPasswordRequestPath) if it’s set.
Craft wraps the path in [`siteUrl`](#siteurl).

```twig
{% if setPasswordUrl %}
  <a href="{{ setPasswordUrl }}">Reset password</a>
{% endif %}
```

### `siteName`

The name of the current site, as defined in <Journey path="Settings, Sites" />.

```twig
<h1>{{ siteName }}</h1>
```

### `siteUrl`

The base URL of the current site.

```twig
<link rel="home" href="{{ siteUrl }}">
```

::: tip
To generate a URL relative to the current site, use the [`siteUrl()` function](functions.md#siteurl).
:::

### `systemName`

The **System Name**, as defined in **Settings** → **General**.

### `today`

A [DateTime](http://php.net/manual/en/class.datetime.php) object in the system’s timezone, set to midnight (00:00 in 24-hour time, or 12:00AM in 12-hour) of the _current_ day.

### `tomorrow`

A [DateTime](http://php.net/manual/en/class.datetime.php) object in the system’s timezone, set to midnight (00:00 in 24-hour time, or 12:00AM in 12-hour) of the _next_ day.

### `yesterday`

A [DateTime](http://php.net/manual/en/class.datetime.php) object in the system’s timezone, set to midnight (00:00 in 24-hour time, or 12:00AM in 12-hour) of the _previous_ day.

## PHP Constants + Equivalents

Twig doesn’t distinguish between variables and constants, nor does it expose PHP’s global constants for use in templates (except via the `constant()` function, discussed below).
However, Craft exposes a few that make it easier to work with built-in features.

Variable | Description
-------- | -----------
[POS_BEGIN](#pos-begin) | The `CraftCms\Cms\View\Enums\Position::BodyBegin` value.
[POS_END](#pos-end) | The `CraftCms\Cms\View\Enums\Position::BodyEnd` value.
[POS_HEAD](#pos-head) | The `CraftCms\Cms\View\Enums\Position::Head` value.
[POS_LOAD](#pos-load) | The `CraftCms\Cms\View\Enums\Position::Load` value.
[POS_READY](#pos-ready) | The `CraftCms\Cms\View\Enums\Position::Ready` value.
[SORT_ASC](#sort-asc) | The `SORT_ASC` PHP constant.
[SORT_DESC](#sort-desc) | The `SORT_DESC` PHP constant.
[SORT_FLAG_CASE](#sort-flag-case) | The `SORT_FLAG_CASE` PHP constant.
[SORT_LOCALE_STRING](#sort-locale-string) | The `SORT_LOCALE_STRING` PHP constant.
[SORT_NATURAL](#sort-natural) | The `SORT_NATURAL` PHP constant.
[SORT_NUMERIC](#sort-numeric) | The `SORT_NUMERIC` PHP constant.
[SORT_REGULAR](#sort-regular) | The `SORT_REGULAR` PHP constant.
[SORT_STRING](#sort-string) | The `SORT_STRING` PHP constant.

Other constants are accessible with Twig’s [`constant()` function](https://twig.symfony.com/doc/3.x/functions/constant.html).
Pass a string representing the way you would access it in PHP, including (when applicable) the fully-qualified, properly-escaped class name:

```twig
{# You can fetch native PHP constants... #}
{{ constant('PHP_VERSION') }}

{# ...constants defined by Laravel or Craft... #}
{{ constant('LARAVEL_START') }}

{# ...and even class constants: #}
{{ constant('CraftCms\\Cms\\Entry\\Elements\\Entry::STATUS_LIVE') }}
```

### `POS_BEGIN`

Twig-facing copy of the `CraftCms\Cms\View\Enums\Position::BodyBegin` enum value. Used in conjunction with the registration of JS and HTML fragments to place them at the _beginning_ of the `<body>` element in the rendered page:

```twig
{% js at POS_BEGIN %}
  console.log('Hello, Craft!');
{% endjs %}
```

### `POS_END`

Twig-facing copy of the `CraftCms\Cms\View\Enums\Position::BodyEnd` enum value. Used in conjunction with the registration of JS and HTML fragments to place them at the _end_ of the `<body>` element in the rendered page:

```twig
{% js at POS_END %}
  console.log('Goodbye, Craft!');
{% endjs %}
```

### `POS_HEAD`

Twig-facing copy of the `CraftCms\Cms\View\Enums\Position::Head` enum value. Used in conjunction with the registration of JS and HTML fragments to place them at the end of the `<head>` element in the rendered page:

```twig
{% js at POS_HEAD %}
  console.log('♬ Where is my mind?');
{% endjs %}
```

### `POS_LOAD`

Twig-facing copy of the `CraftCms\Cms\View\Enums\Position::Load` enum value. Used only for registering JS fragments, wrapping the code in a generic [IIFE](https://developer.mozilla.org/en-US/docs/Glossary/IIFE) “load” handler:

::: code
```twig Template
{% js at POS_LOAD %}
  console.log('Page has finished loading.');
{% endset %}
```
```js{3} Output
(() => {
  const run = function (event) {
    console.log('Page has finished loading.');
  };

  if (document.readyState === 'complete') {
    run.call(window);
  } else {
    window.addEventListener('load', (event) => run.call(window, event), {once: true});
  }
})();
```
:::

### `POS_READY`

Twig-facing copy of the `CraftCms\Cms\View\Enums\Position::Ready` enum value. Used in the same way as `POS_LOAD`, but uses control-panel specific readiness logic.

This is generally not recommended for use in the front-end.

### `SORT_ASC`

Twig-facing copy of the `SORT_ASC` PHP constant.

### `SORT_DESC`

Twig-facing copy of the `SORT_DESC` PHP constant.

### `SORT_FLAG_CASE`

Twig-facing copy of the `SORT_FLAG_CASE` PHP constant.

### `SORT_LOCALE_STRING`

Twig-facing copy of the `SORT_LOCALE_STRING` PHP constant.

### `SORT_NATURAL`

Twig-facing copy of the `SORT_NATURAL` PHP constant.

### `SORT_NUMERIC`

Twig-facing copy of the `SORT_NUMERIC` PHP constant.

### `SORT_REGULAR`

Twig-facing copy of the `SORT_REGULAR` PHP constant.

### `SORT_STRING`

Twig-facing copy of the `SORT_STRING` PHP constant.

## Automatically Loaded Elements

Craft makes some elements available to all templates.

### Singles

Your [single section](../element-types/entries.md#singles) entries can also be loaded automatically by setting <config5:preloadSingles> to `true`. This makes them available by handle in all Twig contexts, just as global sets are. For example, if you had an “About Us” single with the handle `about`, you could access content from that entry in your footer, without setting up a query:

```twig{3}
<footer>
  &copy;{{ now|date('Y') }}
  {{ about.phoneNumber }}
</footer>
```

::: tip
When you convert a global set to a single using the [`entrify/global-set` command](../cli-api.md#entrify-global-set), template references should remain compatible, so long as <config5:preloadSingles> is enabled.
:::

### Other Elements

When an element’s URI is requested, Craft automatically loads that element into the Twig environment before rendering the template defined in the [element type](../../system/elements.md)’s settings.

For [entries](../element-types/entries.md), the variable is always named `entry`; for [categories](../element-types/categories.md), `category`. Element types provided by plugins may obey other conventions!

## Facades

Craft injects special variables for each known [facade](laravel:facades).
Facades provide a tidy way to interact with Craft’s APIs:

```twig
Search results for “{{ Request.input('searchParam') }}”

{# ... #}
```

Laravel’s facades are listed [here](laravel:facades#facade-class-reference); this is supplemented by Craft’s, found in the package’s `composer.json` file, under `extra.laravel.aliases`, or in the `CraftCms\Cms\Support\Facades` namespace.
