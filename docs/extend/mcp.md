---
description: Add MCP capabilities, protect your own APIs with OAuth, and offer personal access token scopes.
includesLlmOutput: true
---

# Extending MCP <Since ver="5.12.0" feature="MCP and OAuth extension points" />

Plugins and modules can add their own tools, resources, and prompts to Craft’s [MCP servers](../system/mcp.md), adjust how Craft describes content to MCP clients, and protect their own APIs with Craft’s [OAuth server](../system/oauth.md).

Craft’s MCP implementation is built on the official [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk) (`mcp/sdk`).

## Capabilities

MCP capabilities are public methods on a class, identified by the SDK’s `McpTool`, `McpResource`, `McpResourceTemplate`, and `McpPrompt` attributes:

```php
<?php

namespace mynamespace\mcp;

use Craft;
use craft\mcp\attributes\RequiresPermission;
use Mcp\Server\Capability\Attribute\McpTool;

class MyCapabilities
{
    #[McpTool(name: 'my_plugin_site_name', description: 'Returns the system name.')]
    #[RequiresPermission('accessCp')]
    public function siteName(): string
    {
        return Craft::$app->getSystemName();
    }
}
```

Register the class from your plugin or module’s `init()` method:

```php
use craft\events\RegisterComponentTypesEvent;
use craft\services\Mcp;
use mynamespace\mcp\MyCapabilities;
use yii\base\Event;

Event::on(
    Mcp::class,
    Mcp::EVENT_REGISTER_CAPABILITY_TYPES,
    function(RegisterComponentTypesEvent $event) {
        $event->types[] = MyCapabilities::class;
    }
);
```

Craft collects registered classes the first time capabilities are discovered—it does not scan your plugin’s directories. Duplicate names are rejected. Name tools in lowercase snake case, prefixed with your plugin’s handle (like `my_plugin_site_name` or `my_plugin_orders_list`), and keep names to 64 characters or fewer. The MCP spec also allows dots and hyphens, but not every client accepts them. Craft’s own tools follow the same convention, like `elements_list` and `info_get`.

### Access Control

Craft provides method attributes (in the `craft\mcp\attributes` namespace) that control who can discover and call a capability:

| Attribute | Effect |
| --- | --- |
| `RequiresPermission('…')` | The user must have the given [permission](user-permissions.md). Repeatable. |
| `RequiresAdmin` | The user must be an admin, and the token must have the `mcp:admin` scope. |
| `RequiresAdminChanges` | The user must be an admin, <config5:allowAdminChanges> must be on, and the token must have the `mcp:admin` scope. |
| `RequiresHttp` | Only available via the HTTP servers (omitted from the stdio server). |
| `PublicMcp` | Makes the capability eligible for approval on the [public server](../system/mcp.md#public-server). |

Set `readOnlyHint: true` in a tool’s annotations when it doesn’t change anything. Tools without it require the `mcp:write` scope.

::: warning
Approving a `PublicMcp` capability doesn’t automatically restrict it to the content approved under <Journey path="Settings, MCP, Public" />. Your public capabilities must enforce their own restrictions.
:::

To hide a capability from the current user on the authenticated and stdio servers, listen to <craft5:craft\services\Mcp::EVENT_DISCOVERING_CAPABILITY> and set `$event->allowed` to `false`. The event (a `craft\mcp\events\DiscoveringCapability`) only fires for capabilities that already passed Craft’s permission and scope checks, and it can’t hide capabilities approved for the public server.

### Upgrading to `mcp/sdk` 0.10 <Since ver="5.13.0" feature="mcp/sdk 0.10" />

Craft 5.13 requires version 0.10 of the MCP PHP SDK, which moved and split some classes:

- **Attributes and exceptions** live under `Mcp\Server\…` (like `Mcp\Server\Capability\Attribute\McpTool`, used in the example above). The names from 0.9 (like `Mcp\Capability\Attribute\McpTool` and `Mcp\Exception\ToolCallException`) still work, but are deprecated.
- **Exceptions** are split into server and client classes. The aliased `Mcp\Exception\Exception`, `RuntimeException`, `LogicException`, and `InvalidArgumentException` now only match server errors—catch `Mcp\Schema\Exception\ExceptionInterface` to handle any SDK error.
- **`Mcp\JsonRpc\MessageFactory`** has no alias, because `Mcp\Schema\MessageFactory` changed its API.

Tool arguments also keep their JSON types. Parameters typed `array` still receive arrays at every level, but untyped parameters—and those typed `mixed`, `object`, or `stdClass`—now receive JSON objects as `stdClass` instead of arrays. Raw arguments (in `CallToolRequest::$arguments`, read via a `RequestContext` parameter, and those passed to a custom `ToolHandlerInterface::execute()`) keep nested JSON objects as `stdClass`, too. Type parameters as `array`, or convert values before indexing into them like arrays.

## Content

### Custom Fields

Field types can describe the values they accept by implementing <craft5:craft\base\InputSchemaFieldInterface>, which requires a `getInputSchema()` method that returns a JSON schema. MCP clients use this to write valid values to your field:

```php
use craft\base\Field;
use craft\base\InputSchemaFieldInterface;

class MyField extends Field implements InputSchemaFieldInterface
{
    public function getInputSchema(): array
    {
        return [
            'type' => 'string',
            'enum' => ['small', 'medium', 'large'],
        ];
    }

    // ...
}
```

### Element Serialization

Listen to `craft\mcp\serializers\ElementSerializer::EVENT_SERIALIZING` to change the data returned for an element. The `craft\mcp\events\ElementSerializing` event has `element`, `serializedData`, and `public` properties:

```php
use craft\mcp\events\ElementSerializing;
use craft\mcp\serializers\ElementSerializer;
use yii\base\Event;

Event::on(
    ElementSerializer::class,
    ElementSerializer::EVENT_SERIALIZING,
    function(ElementSerializing $event) {
        // Don’t add private data to public responses!
        if ($event->public) {
            return;
        }

        $event->serializedData['myPluginScore'] = MyPlugin::getInstance()->scores->get($event->element);
    }
);
```

### Element Adapters

Element types are exposed to the `elements_*` tools by _adapters_ implementing `craft\mcp\elements\ElementAdapter` (you can extend `craft\mcp\elements\BaseElementAdapter`). Register one with the adapter registry:

```php
Craft::$app->get('mcp')->getElementAdapterRegistry()->register(MyElementAdapter::class);
```

`BaseElementAdapter` handles drafts for element types whose `hasDrafts()` method returns `true`: `elements_get` and `elements_update` load and save drafts by their own IDs, and `elements_create` can create unpublished drafts. <Since ver="5.13.0" feature="Draft support in element adapters" />

…or via the registry’s `EVENT_REGISTER_ADAPTERS` event:

```php
use craft\events\RegisterComponentTypesEvent;
use craft\mcp\elements\ElementAdapterRegistry;
use yii\base\Event;

Event::on(
    ElementAdapterRegistry::class,
    ElementAdapterRegistry::EVENT_REGISTER_ADAPTERS,
    function(RegisterComponentTypesEvent $event) {
        $event->types[] = MyElementAdapter::class;
    }
);
```

### Element Deletion Blockers <Since ver="5.13.0" feature="Replacing relations when deleting elements via MCP" />

When a client passes `replaceRelationsWith` to the `elements_delete` tool, Craft moves references to the deleted element over to another one, like the control panel’s **Replace relations** action. Deletion blockers that implement `craft\elements\deletionblockers\ReplaceableDeletionBlockerInterface` take part: Craft calls their `getReplacementJobs()` method before the element is deleted, and queues the jobs it returns once it’s gone.

### Content Model Checks

MCP clients can run checks that audit the content model. Add your own by implementing `craft\mcp\contentmodel\Check` and registering it:

```php
Craft::$app->get('mcp')->getCheckRegistry()->register(MyCheck::class);
```

## Configuration Types <Since ver="5.13.0" feature="Plugin configuration types for MCP" />

The `configuration_*` tools (`configuration_schema`, `configuration_list`, `configuration_get`, `configuration_create`, `configuration_update`, and `configuration_delete`) let clients manage Craft’s own configuration, like sections and volumes. Plugins can add their own types of configuration by registering objects that implement `craft\mcp\configuration\ConfigurationTypeInterface`. A backed enum can implement it for a set of related types, as `craft\mcp\enums\ConfigurationType` does for Craft’s:

```php
use craft\mcp\configuration\ConfigurationTypeRegistry;
use craft\mcp\events\RegisteringConfigurationTypes;
use yii\base\Event;

Event::on(
    ConfigurationTypeRegistry::class,
    ConfigurationTypeRegistry::EVENT_REGISTER_TYPES,
    function(RegisteringConfigurationTypes $event) {
        array_push($event->types, ...MyConfigurationType::cases());
    }
);
```

Prefix each type’s `handle()` with your plugin’s handle, like `my-plugin-widgets`.

### Operations

`capability()` returns a class with `list`, `get`, `create`, `update`, and `delete` methods. Craft calls the method named after the operation, and builds the operation’s input schema from that method’s parameters:

- `lookupParameters()` names the parameters that identify a record. Clients pass exactly one of them in `identifier`. A `currentHandle` parameter is passed as `handle`.
- `scopeParameters()` names parameters that select where records live (like `storeId`). Clients pass them in `scope` for every operation.
- The remaining parameters of `create` and `update` are the record’s `attributes`, and those of `delete` are its `options`. If the only remaining parameter is `array $attributes`, the method receives all the attributes as that array.

`list` returns records under the key from `itemsKey()`, along with their `count`. `get`, `create`, and `update` return a record under the key from `itemKey()`.

### Revisions and Locks

Clients can pass an `expectedRevision` to avoid overwriting someone else’s change. A record’s revision is a hash of `revisionData()`, which returns the record’s complete stored configuration: for project config records, return the record’s project config; for records stored elsewhere (like in their own database table), derive it from the item itself when the item holds the complete record.

Reads don’t hold the type’s lock, so reading the record again from storage could pair the item with a newer revision. When a client passes `expectedRevision`, Craft calls `acquireLock()`, reads the record again, and refuses the change if its revision differs. It calls `releaseLock()` afterward, even when the check or the change fails.

- **Project config records:** acquire the project config lock in `acquireLock()`, and leave it held in `releaseLock()`—project config releases it once it saves the change.
- **Other records:** use a lock that your own services also acquire before saving those records, so the check excludes their writes, too.

### Deletion Blockers

Before `configuration_delete` deletes a record, it returns the deletion blockers the control panel would show, and waits for the client to acknowledge them. Register your record’s subject type via `craft\services\DeletionBlockers::EVENT_REGISTER_SUBJECT_TYPES`, add blockers via `EVENT_DEFINE_BLOCKERS`, and return the subject’s type and ID from `deletionSubject()`. Return `null` when the record has no blockers.

### Field Layouts

If a record has field layouts, return their element types from `fieldLayoutElementTypes()`, indexed by the attributes that hold them (like `['fieldLayout' => Product::class, 'variantFieldLayout' => Variant::class]`). When an update removes fields from one of them, `configuration_update` warns about conditions that still refer to those fields.

The record must include each layout’s ID under its attribute (like `fieldLayout.id`), and `update` must take a parameter for each attribute with the `craft\mcp\schema\FieldLayoutConfig::Schema` schema.

## Instructions

Craft sends MCP clients instructions about how to work with the project. Plugins can add their own guidance by appending strings to the `instructions` array on two events:

- `craft\mcp\AdminInstructions::EVENT_COLLECT_INSTRUCTIONS` (`craft\mcp\events\CollectingAdminInstructions`) adds to the full instructions returned by the `info_get` tool.
- `craft\mcp\AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS` (`craft\mcp\events\CollectingServerInstructions`) adds to the short instructions the authenticated and stdio servers send every client when it connects. Unlike `info_get`, users without control panel access receive these, so keep them brief. Sites can add the same kind of guidance without code, via the [`serverInstructions`](../system/mcp.md#configuration) setting. <Since ver="5.13.0" feature="The `serverInstructions` MCP setting" />

```php
use craft\mcp\AdminInstructions;
use craft\mcp\events\CollectingAdminInstructions;
use yii\base\Event;

Event::on(
    AdminInstructions::class,
    AdminInstructions::EVENT_COLLECT_INSTRUCTIONS,
    function(CollectingAdminInstructions $event) {
        $event->instructions[] = 'Use my_plugin_* tools to manage product reviews.';
    }
);
```

## OAuth Resources

Your plugin can protect its own API with Craft’s [OAuth server](../system/oauth.md) by registering an OAuth _resource_. Craft provides the discovery, registration, authorization, consent, and token endpoints; you provide the API itself.

Register resources from your plugin or module’s `init()` method via <craft5:craft\services\OAuth::EVENT_REGISTER_RESOURCES>:

```php
use craft\events\RegisterOAuthResourcesEvent;
use craft\helpers\UrlHelper;
use craft\services\OAuth;
use yii\base\Event;

Event::on(
    OAuth::class,
    OAuth::EVENT_REGISTER_RESOURCES,
    function(RegisterOAuthResourcesEvent $event) {
        $event->resources['my-plugin-api'] = [
            'scopes' => [
                'my-plugin-api:read' => 'Read content through My Plugin.',
                'my-plugin-api:write' => 'Create and change content through My Plugin.',
            ],
            'defaultScopes' => ['my-plugin-api:read'],
            'permissions' => ['myPlugin:useApi'],
            'resourceUrl' => fn() => UrlHelper::siteUrl('api/my-plugin'),
            'consentDescription' => 'This client would like to access My Plugin’s API as you.',
        ];
    }
);
```

The `resources` map is keyed by resource ID (1–64 letters, numbers, underscores, or hyphens), and accepts configuration arrays or `craft\oauth\Resource` objects. It already contains Craft’s own resources (like `mcp`) and any defined under `resources` in [`config/oauth.php`](../system/oauth.md#configuration)—don’t overwrite resources you didn’t register.

| Property | Description |
| --- | --- |
| `scopes` | Map of scope IDs to descriptions shown on the consent screen. Scope IDs must be unique across all resources, and can’t contain spaces, quotes, backslashes, or non-ASCII characters. Prefix them with your resource ID. |
| `defaultScopes` | Scopes to use when an authorization request doesn’t include any. |
| `scopeLevels` | Scopes that form access levels, from narrowest to broadest. Each level includes the ones before it, and users choose one on the consent screen. |
| `scopeLabels` | Short labels for each access level, shown on the consent screen. |
| `userScopes` | A closure (`function(User $user, array $scopes): array`) that returns which of the given scopes a user may grant. |
| `permissions` | Permissions the user must have to authorize and use the resource. |
| `resourceUrl` | The canonical absolute URL of the API, or a closure that returns it. Each resource needs a distinct URL path. |
| `consentDescription` | An explanation shown above the requested scopes on the consent screen. |

Registering a resource does not create a route or controller for your API. Include `accessCp` in `permissions` if your API requires control panel access. Otherwise, users sign in via the front-end <config5:loginPath> during authorization, which must implement Craft’s normal [login flow](../system/user-management.md#front-end-pro) and return the user to the authorization request.

In a multi-site project, generate `resourceUrl` for a specific site (or use a fixed URL) so it doesn’t vary with the current site.

### Protecting a Controller

Authenticate requests to your API with <craft5:craft\services\OAuth::authenticate()>, passing a PSR-7 request, your resource ID, and the scopes the action requires. It returns the authorized user, or throws a `League\OAuth2\Server\Exception\OAuthServerException`:

```php
namespace mynamespace\controllers;

use Craft;
use craft\web\Controller;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Exception\OAuthServerException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

class ApiController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function actionIndex(): Response
    {
        if (!$this->request->getIsGet()) {
            throw new MethodNotAllowedHttpException('GET request required.');
        }

        $oauth = Craft::$app->getOAuth();

        try {
            $user = $oauth->authenticate(
                ServerRequest::fromGlobals(),
                'my-plugin-api',
                ['my-plugin-api:read'],
            );
        } catch (OAuthServerException $e) {
            $this->response->setStatusCode(401);
            $this->response->getHeaders()->set(
                'WWW-Authenticate',
                sprintf('Bearer resource_metadata="%s"', $oauth->resourceMetadataUrl('my-plugin-api')),
            );

            return $this->asJson(['error' => 'invalid_token']);
        }

        return $this->asJson(['userId' => $user->id]);
    }
}
```

`authenticate()` checks the token’s signature, expiry, revocation, resource, and scopes, as well as the user’s current status and the resource’s `permissions`. Omitting the third argument accepts any valid token for the resource.

The returned user is _not_ logged in. Use it to check permissions for the records and operations involved. Scopes only limit what a client can do—they never grant a user additional permissions, so a write action should both require your write scope _and_ check the user’s permissions.

Actions that authenticate exclusively with bearer tokens can disable CSRF validation (via `$enableCsrfValidation` or `beforeAction()`), but should require the appropriate HTTP method. Keep CSRF validation for actions that accept cookie-based sessions.

Use `$oauth->url('register', 'my-plugin-api')` (or `authorize`, `token`) to generate endpoint URLs. Craft serves [discovery metadata](../system/oauth.md#discovery) for every resource automatically; if your API lives on another origin, serve the URL returned by `$oauth->resourceMetadataUrl()` there, using `$oauth->protectedResourceMetadata()` for the response body.

## Personal Access Token Scopes

To let users grant your resource’s scopes to [personal access tokens](../system/oauth.md#personal-access-tokens), register a scope group with <craft5:craft\services\PersonalAccessTokens::registerScopeGroup()>. The factory returns a `craft\oauth\ScopeGroup`, or `null` if the group isn’t currently available:

```php
use craft\elements\User;
use craft\oauth\ScopeGroup;

Craft::$app->getPersonalAccessTokens()->registerScopeGroup('my-plugin', fn() => new ScopeGroup(
    handle: 'my-plugin',
    label: 'My Plugin',
    scopes: ['my-plugin-api:read' => 'Read My Plugin’s data'],
    userScopes: fn(User $user, array $scopes) => $user->can('myPlugin:useApi') ? $scopes : [],
));
```

The scopes must be defined by a registered OAuth resource. A personal access token can include scopes from multiple resources; `authenticate()` only considers your resource’s scopes.
