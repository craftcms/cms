---
description: Set up Craft to work with your team and infrastructure.
sidebarDepth: 2
---

# Configuring Craft

Craft can be configured to work in a way that makes sense for you, your team, and your infrastructure.

<!-- more -->

Broadly, configuration refers to how Craft will behave in a particular environment.
Most applications will only require [database connection information](#database) to work, but as you get familiar with more of Craft’s features, install plugins, or start using additional services, you may need to provide additional config.

We’ll start by looking at how Craft builds its config in a context-aware way, then get into some specific options. Keep in mind that—unlike most aspects of a Craft project—this will require some basic PHP knowledge.

::: tip
[Project config](system/project-config.md) is a discrete concept, but was designed to integrate with the core config system. We’ll look at some examples in just a moment.
:::


## Where Configuration Happens

### Config Files

The most common way to customize your Craft project is by editing files in the [`config/` folder](system/directory-structure.md#config).
This directory is a combination of Laravel config files (at the top level) and Craft- and plugin-specific files (in `config/craft/`).

Config files may contain actual customizations you’ve made to a project, or act as a bridge between specific settings and [environment variables](#setting-and-resolving-options) and [aliases](#aliases).
Paths in the table below are assumed to be in the `config/` directory, unless noted.

| Concern | File(s) | Description
| ------- | -------- | -----------
| [General Configuration](#general) | `craft/general.php` | Global options that can affect the front-end, control panel, debugging, etc.
| [Database Settings](#database) | `database.php` | Connection settings for your database.
| [Custom Options](#custom-settings) | `craft/custom.php` | Arbitrary key-value storage for your own options.
| [Routing](#url-rules) | `routes/web.php` | Custom HTTP routes.
| [Redirection](system/routing.md#redirection) | `craft/redirects.php` | Additional patterns for redirection.
| [MCP](#mcp) | `craft/mcp.php` | Options for Craft’s [MCP servers](system/mcp.md).
| [OAuth](#oauth) | `oauth.php` | Signing keys, token lifetimes, and redirect rules for Craft’s [OAuth server](system/oauth.md).
| [Application Configuration](#application-configuration) | `app.php`, `app.web.php`, `app.console.php` | Overrides for the root application and any of its [Components](https://www.yiiframework.com/doc/guide/2.0/en/concept-components).
| Plugin Settings | `{plugin-handle}.php`, or other custom files | Consult the plugin’s documentation for specifics.
| [Advanced](#advanced) | | Specific library options and/or behaviors that may be exposed in a non-standard way, like [Guzzle](#guzzle) or the Twig [sandbox environment](#twig-sandbox).

::: tip
You may find other files in the `config/` folder and the `craft/` subdirectory, like `license.key` or a `project/` folder.
Craft (and many plugins) will ask you to place config-adjacent files here, even if they don’t work in a consistent way.
:::

Sensitive credentials like your database’s password should be kept out of tracked files—but instead of ignoring config files outright, let’s take a look at some options.

### `.env`

Laravel includes [vlucas/phpdotenv](https://github.com/vlucas/phpdotenv) to load values into the environment from a `.env` file in the root of your project.
A basic `.env` file contains pairs of keys and values:

```env
APP_NAME="My Project"
APP_ENV=local
APP_KEY="base64:..."
APP_DEBUG=true

# ...and comments!
```

These values can be referenced in your config files by calling `CraftCms\Cms\Support\Env::get()` or Laravel’s [env()](laravel:helpers#method-env) helper—or using them directly in a [control panel setting](#control-panel-settings).
Use of PHP’s `getenv()` directly is discouraged, due to [issues with thread-safety](https://github.com/craftcms/cms/issues/3631). 
The [`getenv()` Twig function](reference/twig/functions.md#getenv) is a wrapper around our custom `App::env()` method, and therefore fine to use in templates.

Craft doesn’t require your variables to follow any kind of naming convention, but Laravel’s looks for a variety of specific variables across its default configuration files.

For most installations, the `.env` file is the only place where secrets should be stored.
Avoid checking it in to version control!

::: tip
Some platforms (especially those with ephemeral filesystems, like [Craft Cloud](https://craftcms.com/cloud)) provide a GUI for managing environment variables in lieu of using a `.env` file, and will automatically inject them when the server or process starts. `App::env()` is still the recommended method for retrieving environment variables set in this way.
:::

Once Craft has fully initialized and the current [site](system/sites.md) is known, it adds two additional environment variables:

| Variable Name | Value |
| --- | --- |
| `CRAFT_SITE` | The current site’s handle. |
| `CRAFT_SITE_UPPER` | The current site’s handle, converted to `SCREAMING_SNAKE_CASE`. |

#### Nested Variables

In your `.env` file, one variable can reference another:

```bash
BASE_HOSTNAME="acmelabs.com"
PRIMARY_SITE_URL="https://${BASE_HOSTNAME}"
GLOBAL_SITE_URL="https://global.${BASE_HOSTNAME}"
```

Depending on your infrastructure, this may also be possible at other points in process of loading environment variables.
The example above works [thanks to `vlucas/phpdotenv`](https://github.com/vlucas/phpdotenv?tab=readme-ov-file#nesting-variables), the default `.env` file loader; Docker (and therefore DDEV) share this general syntax, but not all variables are available at each step as the container boots up—so interpolation is best left until this last stage.
Earlier layers may allow interpolation to be escaped so that it is only evaluated by a later one:

```bash
# Here, we escape the beginning interpolation token with a backslash (\):
BASE_API_HOSTNAME="api.\${DDEV_HOSTNAME}"
```

Craft does not know or indicate when substitutions have occurred—it only sees the final, fully-resolved values.

::: warning
Variables with substitutions will only be written back into the environment when using one of the [mutable loaders](https://github.com/vlucas/phpdotenv?tab=readme-ov-file#immutability-and-repository-customization).
:::

[Control panel settings](#control-panel-settings) can also use interpolation.

## Config Repository

Most configuration makes its way into Laravel’s [config repository](laravel:configuration), regardless of where it comes from.
Values are then [accessed](#using-configured-values) using consistent, path-like identifiers:

```php
config('craft.general.loginPath');
```

In this example, `config.general` corresponds to the `config/craft/general.php` file, and `loginPath` is a setting within it.

Not every config file will return an object (and, in this case, Craft is involved in normalizing the `GeneralConfig` object into simple values for the config repository)

::: tip
[Project config](system/project-config.md) values do not make it into the config repository, as its state is primarily read from the database.
Use `ProjectConfig::get('email.fromName')` (after the app has booted) to resolve a project config value.
:::

## Setting and Resolving Options

Each setting accepts specific [types and values](#types-and-values) (like an integer, interval expression string, or boolean), but Craft can resolve them in two ways:

- **Statically:** A value is set explicitly in a config file, and is the same in all environments. Example: Customizing file types that can be uploaded.
- **Dynamically:** Values are only known at runtime, or are set conditionally based on the current environment. Typically, this will involve a call to `Env::get()` using the name of an environment variable that is expected to exist—or whose absence is significant. Example: Dev mode, database connection details, or a storage bucket URL.

### Defaults + Overrides

Craft and Laravel maintain defaults for every setting

0. **Environment Overrides:** For general and database settings, Craft looks for special [environment variables](#environment-overrides) and [PHP constants](#php-constants).
1. **Config Files:** Craft evaluates and merges [multi-environment](#multi-environment-configs) and [application type](#application-types) PHP config files.
2. **Defaults:** Every option has a default value, even if it’s `null`. You can find these defaults in the documentation for each setting.

### Style

At its simplest, a config file returns a key-value map of settings:

```php
return [
    'allowAdminChanges' => env('APP_DEBUG', false),
    'elevatedSessionDuration' => 'PT30M',
];
```

If you are interested in auto-completion and type hints from your IDE, the equivalent “fluent” style declaration would look like this:

```php
use CraftCms\Cms\Config\GeneralConfig;

return GeneralConfig::create()
    ->allowAdminChanges(env('APP_DEBUG', false))
    ->elevatedSessionDuration('PT30M');
```

Each setting becomes a method call, accepting the same [values](#types-and-values) that you would provide in a config map.
Craft returns the modified config object from each method, to allow chaining.

::: warning
Fluent config is currently supported for general settings and plugins, but not [custom](#custom-settings) config files or any of the Laravel-owned files.
When in doubt, use a config map!
:::

You can also return a closure that accepts a single `$config` argument and returns a config object.

```php
use CraftCms\Cms\Config\GeneralConfig;

return function(GeneralConfig $config) {
    return $config
        ->aliases([
            '@webroot' => public_path(),
        ])
        // ...
    ;
};
```

The `GeneralConfig` class has a special `addAlias()` method that allows you to merge additional aliases in different stages:

```php
$config = GeneralConfig::create()
    ->aliases([
        // Define base aliases...
    ]);

if (env('INTRANET')) {
    $config->addAlias('@proxy', env('INTRANET_PROXY_BASE_URL'));
}

return $config;
```

`GeneralConfig` uses Laravel’s “conditionable” trait, so the above can be combined with the fluid syntax:

```php
return GeneralConfig::create()
    ->aliases([
        // Define base aliases...
    ])
    ->when(env('INTRANET', false), fn (GeneralConfig $c) => $c->addAlias('@proxy', env('INTRANET_PROXY_BASE_URL')));
```

### Types and Values

Most config settings expect a [scalar](https://www.php.net/manual/en/function.is-scalar.php) value, and will generate exceptions if they are not (and can not be coerced to) a valid type.

Normalization may occur on some values.
For instance, any setting that expects a “file size” (like `maxUploadFileSize`) will interpret a numeric value in bytes—but passing a string allows you to use other formats like `256M` or `1G`, because Craft normalizes the value with `CraftCms\Cms\Support\PHP::sizeToBytes()`.

A few settings support complex types, like arrays and closures:

```php
use CraftCms\Cms\Config\GeneralConfig;

return GeneralConfig::create()
    // Arrays:
    ->extraFileKinds([
        'fonts' => [
            'extensions' => ['otf', 'ttf', 'woff', 'woff2'],
        ],
    ])
    // Functions or "closures":
    ->postLoginRedirect(function($siteHandle) {
        // Perform tests on the signed-in User:
        $user = Craft::$app->getUser()->getIdentity();

        // Send to their account, if their profile is incomplete...
        if (empty($user->someProfileField)) {
            return 'account/profile';
        }

        // ...or the homepage, by default:
        return '/';
    });
```

In this example, the function passed to `postLoginRedirect` will be called by `CraftCms\Cms\Support\Config::localizedValue()` with the current site’s handle, only *at the time the value needed*.
This distinction is important, because Craft is not fully initialized when configuration files are *evaluated*, but will be by the time the application is ready to redirect a logged-in user.

Keep in mind that while scalar values are automatically normalized during configuration, the return value of a function *is not*.

::: tip
Refer to a config property’s documentation for a full list of its supported types and values!
Your IDE will show you type hints when using the fluent syntax.
:::

### Aliases

Some settings and functions in Craft support [aliases](guide:concept-aliases), a concept borrowed from Yii.
Aliases are most often used as placeholders for file system paths and URLs.

Out of the box, Craft provides these aliases—but you can override them or provide new ones with the `aliases` config setting:

| Alias | Description | Based On
| --- | --- | ---
| `@root` | Project path. | `CRAFT_ROOT_PATH`, or the Laravel app’s `basePath()`.
| `@craftcms` | Craft’s source code. | `AppServiceProvider::$root`
| `@cmsAssets` | `craftcms/cms-assets` package root | Composer installation
| `@package` | `src/` folder of the `craftcms/cms` package | `@craftcms`
| `@resources` | `resources/` folder of the `craftcms/cms` package | `AppServiceProvider::$root`
| `@vendor` | Composer `vendor/` folder | `@root`
| `@storage` | App `storage/` folder | Laravel app’s `storagePath()`
| `@runtime` | Craft’s `runtime/` folder | `@storage`
| `@templates` | `resources/views/` or `templates/` folder | [CRAFT_TEMPLATES_PATH](reference/config/bootstrap.md#craft-templates-path)

You can view all the registered aliases by visiting <Journey path="Utilities, System Report" /> in the control panel.

Aliases can be set to static strings, or to the content of an environment variable.
Keep in mind that **aliases are resolved recursively**, so you can define one based on another (including those whose values came from the environment):

```php
use CraftCms\Cms\Support\Env;

return [
    'aliases' => [
        '@primaryUrl' => Env::get('PRIMARY_SITE_URL'),
        '@shared' => Env::get('SHARED_PATH'),
        '@uploads' => '@shared/public/uploads',
        '@assets' => '@primaryUrl/uploads',
    ],
];
```

Assuming `PRIMARY_SITE_URL` is defined as `https://mydomain.com` and `SHARED_PATH` is `/var/www/releases/123/shared`, these aliases would evaluate to:

- `@primaryUrl`: `https://mydomain.com`
- `@shared`: `/var/www/releases/123/shared`
- `@uploads`: `/var/www/releases/123/shared/public/uploads`
- `@assets`: `https://mydomain.com/uploads`

Recursive aliases are preferred to basic string interpolation, because they are evaluated at the time of _use_ rather than _definition_. Aliases are only resolved at the beginning of a string.

## Using Configured Values

Most configuration is applied automatically on every request, and requires no additional action.
However, Craft provides a powerful way to use config values in other parts of the system.

<!-- Preserve links while craftcms/cms#11886 is in limbo! -->
<a name="environmental-configuration"></a>

### Control Panel Settings

Most values in the **Settings** area of Craft’s control panel are recorded in [project config](system/project-config.md).
While this makes schema changes much easier to move between environments, it presents a challenge when something like a URL needs to change per-environment, or an API key leaks into YAML files.

For this reason, Craft provides a way to bind system settings to dynamic aliases and environment variables.

![Craft’s autosuggest field, displaying a suitable match](./images/site-base-url-setting.png)

Whenever you see this UI, you can provide a valid alias or environment variable name, in addition to plain values.
Craft will always store and display the raw, unparsed value, but uses `Env::parse()` when the value is consumed.
Here are some examples of settings for which dynamic values are useful:

- **General Settings:** System Name, Time Zone;
- **Sites:** Names, Handles, Languages, Base URLs;
- **Email:** System Email Address, Sender Name, HTML Email Template path, Mailer;
- **Sections:** Preview Target URLs;
- **Asset Volumes:** Disks, Subpaths, and Transformers;
- **AI Connections:** Providers, Models;

Focusing one of these fields will immediately suggest some values.
Type `$` followed by an environment variable’s name, or `@` followed by an alias to narrow the suggestions and find your placeholder.

You may combine aliases and environment variables with additional path segments, so `@primaryUrl/uploads` and `$PRIMARY_SITE_URL/de` are both perfectly valid settings.
If a combination of alias and path is used frequently, though, it might make sense to [define a specific alias](#aliases) (like `@uploads`) and use that in the control panel, instead.

::: tip
Plugins can add support for environment variables and aliases in their settings as well.
See [Settings + Config](extend/config.md) to learn how.
:::

#### Interpolation

Environment variables can be used _anywhere_ in a string that is ultimately passed to `Env::get()` or `Env::parse()`.
For example, you could parameterize the subdomain portion of a group of [sites](system/sites.md) **Base URL** as `https://$SUBDOMAIN_CORPORATE.$DOMAIN_BASE/en` or `https://$SUBDOMAIN_B2B.$DOMAIN_BASE/en`.

An additional syntax (similar to platform-dependent [nested variables](#nested-variables)) brings dynamic resolution to settings stored in project config—but instead of concatenating values, Craft evaluates references inside `${...}` as part of building the variable name itself.
Combined with the special [`CRAFT_SITE_UPPER` variables](#env), you can make settings like **System Email Address** more reactive: `$MAILER_FROM_${CRAFT_SITE_UPPER}` would first flatten `${CRAFT_SITE_UPPER}` to something like `ACME_CORPORATE`, then look for the environment variable `MAILER_FROM_ACME_CORPORATE`. A request to a different site might end up trying to resolve the variable `MAILER_FROM_ACME_LABS` or `MAILER_FROM_ACME_B2B`.

### From Code

#### Accessing Config Values

Once the application has booted, you can safely check the resolved value of a setting in your templates or a module with the `config()` helper.
For example, if you wanted to switch some debugging information on or off, you could do the following:

::: code
```twig
{# Output entry ID for debugging: #}
{% if config('app.debug') %}
  ID: <code>{{ entry.id }}</code>
{% endif %}
```
```php
// Add `DevMode` header when active:
if (config('app.debug')) {
  response()->header('DevMode', 'On');
}
```
:::

#### Aliases and Environment Variables

In the event you need to evaluate an alias or environment variable directly in Twig or PHP, Craft provides some helpers:

::: code
```twig
{# Resolve an alias, recursively: #}
{{ alias('@uploadsBaseUrl') }}

{# Access a specific environment variable: #}
{{ getenv('SOME_ENV_VAR') }}

{# Fully resolve a value, as though it came from a control panel setting: #}
{{ parseEnv(config('craft.custom.myDynamicValue')) }}
```
```php
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Support\Env;

// Resolve an alias, recursively:
Aliases::get('@uploadsBaseUrl');

// Access a specific environment variable:
env('SOME_ENV_VAR');

// Fully resolve a value, as though it came from a control panel setting:
Env::parse(config('craft.custom.myDynamicValue'));
```
:::

## Config Categories

To make settings easier to find, they’re organized into a few groups.

### General

[General config settings](reference/config/general.md) are set via the `config/general.php` file.

### Database

Craft uses the database you configure in Laravel’s `config/database.php` file.
If your project doesn’t have this file, it can still connect based on the contents of special environment variables.

When you run `php craft setup`, Craft will test the provided credentials and attempt to write them to your `.env` file.
The `artisan` DDEV project type sets these variables automatically, so there is no configuration to do.

Most projects can do without a `database.php` file

### MCP

Options for Craft’s [MCP servers](system/mcp.md) (like additional instructions for MCP clients) are set via the `config/mcp.php` file, or using environment variables prefixed with `CRAFT_MCP_`. See [MCP configuration](system/mcp.md#configuration) for the available settings.

### OAuth

Craft’s [OAuth authorization server](system/oauth.md) is configured via the `config/craft/oauth.php` file.
See [OAuth configuration](system/oauth.md#configuration) for the available settings.

### Advanced

In rare cases, you may need to customize parts of Craft that don’t follow the normal configuration scheme.

#### Guzzle

Craft uses [Guzzle](http://docs.guzzlephp.org/en/latest/) to make HTTP requests, when…

- …checking for Craft updates;
- …sending a support request from the Craft Support widget;
- …loading RSS feeds from the Feeds widget;
- …working with assets on remote volumes, like Amazon S3;

You can customize the settings passed to Guzzle when initializing these requests by creating a `config/craft/guzzle.php` file:

```php
return [
    'headers' => ['Foo' => 'Bar'],
    'query' => ['testing' => '123'],
    'auth' => ['username', 'password'],
    'proxy' => 'https://myproxy:1234',
];
```

The options defined here will be passed into new `GuzzleHttp\Client` instances.
See [Guzzle’s documentation](http://docs.guzzlephp.org/en/latest/) for a list of available options.

::: tip
To use a proxy for _all_ requests, set an `httpProxy` in [general config](#general).
This will get merged with the Guzzle configuration, and passed to the front-end for use by JavaScript, in the [control panel](system/control-panel.md).
Setting a proxy only in Guzzle’s config will not affect Ajax requests!
:::

#### Twig Sandbox

When `enableTwigSandbox` is _on_, some templates (like [system messages](system/mail.md#system-messages)) are rendered in a Twig environment governed by a strict security policy.

You can customize this policy via a `twig-sandbox.php` config file, which is merged on top of [Craft’s defaults](repo:craftcms/cms/blob/6.x/config/twig-sandbox.php).

```php
<?php

return [
    'allowedTags' => [
        // Additional Twig tags to allow ...
    ],
    'allowedFilters' => [
        // Additional Twig filters to allow ...
    ],
    'allowedFunctions' => [
        // Additional Twig functions to allow ...
    ],
    'allowedMethods' => [
        // Keys are class names;
        // Values are arrays of methods to allow;
        CraftCms\Cms\Asset\Elements\Asset::class => [
            'getUploader',
        ],
    ],
    'allowedProperties' => [
        // Same format as the above.
    ],
    'allowedClasses' => [
        // Each item must be a fully-qualified class name.
        // Beware: *all* methods and properties are implicitly allowed!
        CraftCms\Cms\Twig\Variables\CraftVariable::class,
    ],
];
```

Internally, Craft uses PHP [attributes](https://www.php.net/manual/en/language.attributes.overview.php) to flag classes, methods, and properties as allowed (`CraftCms\Cms\Twig\Attributes\AllowedInSandbox`), so they do not appear in the default config array.

The [`{% render %}`](reference/twig/tags.md#render) tag and `render()` methods (like those on elements, element queries, and collections) are allowed in the sandbox.

::: tip
If you find that sandboxed rendering is too restrictive, try adding features to the security policy one-by-one, _before_ completely disabling it.
:::

#### HTML Sanitizers

Presets for Craft’s HTML sanitization library can be added to `config/craft/sanitiziers/`.
Each file should return an array using the [standard config schema](https://symfony.com/doc/current/html_sanitizer.html#configuration):

```php
<?php

return [
    'allow_elements' => [
        'a' => ['href'],
    ],
];
```

### Custom Settings

Settings defined in a `config/craft/custom.php` file don’t map to or affect any built-in Craft features, but can useful to centralize data, flags, or secrets that otherwise don’t have a place to live.

```php
return [
    'serviceBaseUrl' => 'https://api.service.com/v1',
    'servicePublishableKey' => env('SERVICE_PUBLISHABLE_KEY'),
    'servicePrivateKey' => env('SERVICE_PRIVATE_KEY'),
];
```

You can consume this config anywhere:

::: code
```twig
{% set publishableKey = config('craft.custom.servicePublishableKey') %}

{% js "https://cdn.service.com/client.js?key=#{publishableKey}" %}
```
```php
$privateKey = config('craft.custom.servicePrivateKey');

$client = Http::create([
    'base_uri' => config('craft.custom.serviceBaseUrl'),
]);

$client->post('/donations', [
    'auth' => ['apiuser', $privateKey],
    'json' => [
        'amount' => 1000,
    ],
]);
```
:::

::: tip
If these settings need to be changed frequently, edited by a control panel user, or don’t depend on the environment, they may be a better fit for a [single entry](reference/element-types/entries.md#singles).
:::
