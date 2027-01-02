# OAuth Resources

Your plugin can protect its own API with Craft’s [OAuth server](../system/oauth.md) by registering an OAuth _resource_.
Craft provides the discovery, registration, authorization, consent, and token endpoints.

<!-- more -->

An OAuth resource determines how users (or automated systems like an MCP client) encounter and connect, in a standardized way.
Once a token is issued, the client can pass it in subsequent requests to authorize and act as its owner.

A complete implementation includes the base [resource](#resource), declaration of [scopes](#scopes), a [guard](#guard), and [routing](#routes).
You will interact with a combination of Craft and Laravel [Passport](laravel:passport) APIs.

???
https://craft-6.ddev.site/my-plugin-api/oauth/authorize?response_type=code&client_id=1




## Resource

Register resources from your service provider, using a unique `handle`:

```php
use CraftCms\Cms\Auth\OAuthServer\OAuthResource;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Support\Url;

public function boot(OAuthResources $oauthResources): void
{
    $oauthResources->register('dealership-api', function() {
        return new OAuthResource(
            // This must match the domain identifier, above:
            handle: 'dealership-api',
            levels: [
                'dealership-api:inventory:read' => ['label' => t('Read lot inventory.', category: 'my-plugin')],
                'dealership-api:inventory:add' => ['label' => t('Add inventory to the lot.', category: 'my-plugin')],
                'dealership-api:inventory:set' => [
                    'label' => t('Directly set current inventory levels.', category: 'my-plugin'),
                    'description' => t('Bypasses the standard deduction/addition process.', category: 'my-plugin'),
                ],
            ],
            resourceUrl: url('api/my-plugin'),
            authorizationRoute: 'my-plugin-api',
            baseUrl: url('/'),
            permissions: ['dealershipSync:useApi'],
        );
    });
}
```

| Property | Description |
| --- | --- |
| `handle` | Your resource’s unique identifier. |
| `levels` | Scopes, from narrowest to broadest. Users choose a single level on the consent screen, and narrower scopes are granted implicitly. |
| `resourceUrl` | The canonical absolute URL of the API. Each resource needs a distinct URL path. Authorization requests with a `resource` parameter must name this URL. |
| `authorizationRoute` | The base path for authorization routes. Craft appends `/oauth/register` and `/oauth/authorize` to this. |
| `baseUrl` | Where your resource lives; determines how the discovery URLs are generated. |
| `userLevels` | A closure (`function(User $user, array $scopes): array`) that returns which of the given scopes a user may grant. You can still check an authorized user’s permissions in middleware or a controller; this just narrows what a user is shown on the consent screen, and helps prevent pre-granting unnecessary scopes. |
| `routeName` | An optional identifier for the bundle of discovery and authorization routes Craft registers. |
| `permissions` | Permissions the user must have to authorize and use the resource. Use `userLevels` to set specific scope policies. |

::: tip
If your resource is only useful to users with control panel access, add `accessCp` to the `permissions` array, as a baseline.
:::

## Scopes

Craft does not automatically register the `levels` from your `OAuthResource` as scopes in Passport; you must do this directly, or via Craft’s [personal access token](#personal-access-token-scopes) system.

```php
use Laravel\Passport\Passport;

Passport::tokensCan([
    'dealership-api:inventory:read' => t('Read lot inventory.', category: 'my-plugin'),
    'dealership-api:inventory:add' => t('Add inventory to the lot.', category: 'my-plugin'),

    // Make sure that existing scopes are preserved:
    ...Passport::scopes()->mapWithKeys(fn (Scope $scope): array => [$scope->id => $scope->description])->all(),
]);
```

### Personal Access Tokens

To let users grant your resource’s scopes with [personal access tokens](../system/oauth.md#personal-access-tokens), register a scope group:

```php
use CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens;
use CraftCms\Cms\Auth\PersonalAccessTokens\ScopeGroup;

public function boot(PersonalAccessTokens $personalAccessTokens): void
{
    $personalAccessTokens->registerScopeGroup('dealership-api', fn (): ScopeGroup => new ScopeGroup(
        handle: 'dealership-api',
        label: t('Dealership Tools', category: 'my-plugin'),
        scopes: [
            'dealership-api:inventory:read' => t('Read lot inventory.', category: 'my-plugin'),
            'dealership-api:inventory:add' => t('Add inventory to the lot.', category: 'my-plugin'),
        ],
        userScopes: fn (User $user, array $scopes): array => $oauthResources->get('dealership-api')?->allows($user) ? $scopes : [],
    ));
}
```

Scopes must match those defined by a registered OAuth resource (as `levels`).
A personal access token can include scopes from multiple resources, but by [guarding](#guard) your routes, Passport ensures the appropriate scopes are checked.

## Guard

It is your responsibility to create an accompanying [guard](laravel:authentication#adding-custom-guards) and apply it to your endpoints.
Craft registers guards for the GraphQL and MCP resources like this:

```php
public function boot(): void
{
    $config = $this->app->make(Repository::class);

    // Read and replace any static configuration:
    $config->set('auth.guards.dealership-api', array_replace([
        'driver' => 'passport',
        'provider' => 'craft',
    ], $config->get('auth.guards.dealership-api', [])));
}
```

Your guard is applied to relevant [routes](#routing) as [middleware](laravel:passport#protecting-routes), using the `auth:dealership-api` shorthand.
The guard handle does not need to match your resource handle, but should be reasonably unique, so as not to conflict with the host application’s configuration.

## Routing

Resource routing is a combination of two spaces: the OAuth flow itself, and your actual APIs.

### Discovery and Authorization

Craft can register all the routes required for discovery and token issuing, for you:

```php
if (! $this->app->routesAreCached()) {
    $oauthResources->routes('dealership-api');
}
```

This will result a map of routes like this being added to your application:

| Route | Purpose |
| `POST /dealership-api/oauth/register` | Creates a “client” to authorize against. |
| `GET /dealership-api/oauth/authorize` | Displays the OAuth consent form. |
| `POST /dealership-api/oauth/authorize` | Accept/confirm an OAuth token request, and redirect to the callback URL. |
| `DELETE /dealership-api/oauth/authorize` | Deny/abandon/cancel an OAuth token request. |
| `GET /.well-known/oauth-protected-resource/dealership-api` | Hints for automated clients about how to authorize with an API. The `AddOAuthChallenge` middleware redirects unauthorized requests to this endpoint. |
| `GET /.well-known/oauth-authorization-server/dealership-api` | Hints about specific OAuth flow URLs, supported request types, challenges, etc. |

See [RFC 8414](https://www.rfc-editor.org/info/rfc8414/) for more information about the structure of `.well-known` responses.

::: tip
If you provide a global toggle for your resource, this is the moment to check it—the [resource](#resource) itself is harmless to register for all requests, and ensures that existing tokens remain auditable in the control panel.
:::

### Resource Routes

Individual routes (or groups of routes) can be [protected](laravel:passport#protecting-routes) using the [guard](#guard) and `AddOAuthChallenge`, `CheckToken`, or `CheckTokenForAnyScope` middleware:

```php
use CraftCms\Cms\Auth\OAuthServer\Http\Middleware\AddOAuthChallenge;

Route::middleware([
    'web',
    'craft',
    // Tell clients how to authorize, if they aren’t already:
    AddOAuthChallenge::class.':dealership-api',
    // Passport guard:
    'auth:dealership-api'
])
    ->prefix('dealership')
    ->group(function () {
        Route::put('inventory', AddInventoryController::class);
    });
```

By default, the Passport guard only checks a token’s validity and loads the corresponding User; middleware is responsible for checking scopes.
Your resource’s authorization endpoint only grants your resource’s scopes, and Passport’s own `oauth/authorize` route doesn’t grant them at all, so requiring them confirms the token was issued for your API.
Prefix your scopes with your resource’s handle, such as `dealership-api:`, so Passport’s route refuses them even while your resource’s factory returns `null`.
The prefix also keeps your scopes apart from other resources’ scopes when an app enables Passport’s inherited scopes, where a scope such as `catalog:read` satisfies `catalog:read:widgets`.

`Laravel\Passport\Http\Middleware\CheckToken`
:   Require the provided token to have _all_ the listed scopes:

    ```php
    ->middleware([
        // ...
        CheckToken::using(['dealership:inventory:deduct']),
    ])
    ```

`Laravel\Passport\Http\Middleware\CheckTokenForAnyScope`
:   Allow the route when the provided token has _any_ of the listed scopes:

    ```php
    ->middleware([
        // ...
        CheckTokenForAnyScope::using(['dealership:inventory:read', 'dealership:inventory:deduct'])
    ])
    ```

Additionally, you can protect controller classes and methods with Passport’s `Laravel\Passport\Attributes\AuthorizeToken` [middleware attribute](laravel:controllers#middleware-attributes):

```php
#[AuthorizeToken('dealership-api:inventory:write')]
class AddInventoryController {
    public function __invoke(InventoryAdjustmentRequest $request)
    {
        // ...
    }
}
```

When authorized, all the ways you would normally interact with the “current user” (like `$request->user()`, `request()->user()`, `craftUser()`, and so on) will resolve to the authorized token’s owner, so you can check capabilities however you normally would.
This also means that subsequent middleware like `can:*` works as you’d expect, [checking Craft’s permissions](http.md#permissions)—and potentially reducing the number of scopes you need to offer.
