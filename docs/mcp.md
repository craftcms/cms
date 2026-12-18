# MCP in Craft 5

Craft exposes content and configuration through the Model Context Protocol. It uses the official `mcp/sdk` package and Craft’s shared [OAuth service](oauth.md).

## Servers

- **Authenticated HTTP:** a configurable endpoint, plus an authorization endpoint. They default to `/{cpTrigger}/mcp` and `/{cpTrigger}/mcp/auth`, such as `/admin/mcp`, or to `/mcp` and `/mcp/auth` when public registration is enabled or `cpTrigger` is empty. Users sign in through Craft and authorize the client through OAuth. Admins and users with the “Access the authenticated MCP server” (`accessMcp`) permission can use it. Craft checks the user's current account state and permissions for each request. It is disabled until an administrator enables it under **Settings → MCP**.
- **Public HTTP:** a configurable endpoint, `/mcp` by default. It is disabled until an administrator enables it and approves capabilities and content sources under **Settings → MCP**.
- **Stdio:** `php craft mcp/serve --user=…`. The argument accepts a user ID, username, or email. That user must be active. The process acts as that user.

Endpoints are paths relative to the site's base URL. The authenticated endpoints can begin with the control panel trigger, such as `/admin/mcp`. Requests to them are then control panel requests, so only users with **Access the control panel** can use them. The same applies to any authenticated endpoint requested on a separate `baseCpUrl` domain.

Both servers can share an endpoint. Requests to it with an `Authorization` header go to the authenticated server, and requests without one go to the public server. Clients then can't discover how to sign in at that endpoint, so give OAuth clients the authorization endpoint. It always requires an access token, and Craft's OAuth discovery metadata describes it. It can also be the same as the authenticated endpoint, when the public server doesn't share that endpoint.

HTTP endpoints support both the `initialize` handshake used by protocol versions through `2025-11-25` and the per-request metadata used by `2026-07-28`. Send JSON-RPC messages with POST, one message per request. JSON-RPC batches are rejected with a `400` response, including on protocol version `2025-03-26`. Handshake clients must return the `Mcp-Session-Id` response header on subsequent requests and can end their session with DELETE. Opening an HTTP endpoint in a browser shows its URL and setup instructions for common AI assistants; other GET requests receive a `405` response. Stdio uses the SDK's session-based transport. It omits capabilities marked `RequiresHttp`; restart the process after changing permissions, instruction configuration, or the content model externally.

HTTP handshake sessions use Craft's configured cache and expire after an hour without a write. Sessions are isolated between the public and authenticated endpoints, users, and token scopes. Multi-instance deployments must use a shared cache backend or route each session to the same instance. Clearing the cache requires handshake clients to initialize again. MCP sessions do not replace OAuth authentication or current permission checks.

## Authenticated HTTP setup

Update Craft and run its database migrations, then generate signing keys:

```sh
php craft oauth/generate-keys
```

Enable the authenticated server under **Settings → MCP**. Configure an MCP client with the authorization endpoint URL, such as `https://example.com/admin/mcp/auth`. Opening the authenticated endpoint in a browser shows that URL with setup instructions. Use the normal Craft login process, including two-factor authentication, then approve or deny the client's consent request.

MCP uses the OAuth resource ID `mcp`. Clients discover registration, authorization, and token endpoints through OAuth metadata. See the [OAuth guide](oauth.md) for signing keys, shared configuration, discovery URLs, token lifetimes, and consent behavior.

Each token carries one of three access levels. A broader scope includes the narrower ones:

| Scope | Grants |
| --- | --- |
| `mcp:read` | Resources, prompts, and tools with `readOnlyHint: true`. |
| `mcp:write` | Also tools without `readOnlyHint: true`. |
| `mcp:admin` | Also capabilities marked `RequiresAdmin` or `RequiresAdminChanges`, including reads. |

The user chooses the access level on the consent screen. It defaults to read only, and administrators are the only users offered full access. When a client authorizes again while the user still has an active token for it, Craft skips the consent screen and keeps the level the user chose before. Clients can send `prompt=consent` to show the screen anyway. An unauthenticated request receives a `401` response whose `WWW-Authenticate` header requests every MCP scope. Scopes only narrow access: the user's Craft permissions still apply. The stdio server is not scoped.

## Configuration

Create `config/mcp.php` to configure the transport:

```php
<?php

return [
    'instructions' => 'Use the editorial style guide when changing article content.',
    'serverInstructions' => 'Content is in Norwegian. Save new entries as drafts.',
    'filters' => [],
];
```

`filters` contains Yii action-filter definitions applied to authenticated MCP requests. `instructions` adds site-specific guidance to the instructions returned by `info_get`, which requires control panel access. Use it for longer or internal guidance.

`serverInstructions` adds short site-specific guidance to the instructions the authenticated and stdio servers send every client when it connects. The public server doesn't send it. Every user who can connect receives it, including users without control panel access, so it mustn't contain anything internal. Keep it short, since it's sent with every session. Some clients truncate these instructions: Claude Code reads only the first 2,048 characters, and Craft's own connect-time instructions and those added through `EVENT_COLLECT_SERVER_INSTRUCTIONS` count toward that limit.

Signing keys, token lifetimes, and client redirect restrictions are configured separately in [`config/oauth.php`](oauth.md#configuration).

### HTTP basic auth

Sites behind HTTP basic auth can't receive an access token, because the `Authorization` header holds the basic auth credentials. When a `craft\filters\BasicHttpAuthLogin` filter applies to the authenticated endpoint, Craft signs in the user whose username and password are in those credentials instead of checking for an access token. The filter only applies to site requests, so the authenticated endpoint must be a site route without the control panel trigger, such as `/mcp`, requested on a site's host rather than a separate `baseCpUrl` host. The filter can be attached to the whole site in `config/app.web.php`, or only to the MCP server in `config/mcp.php`:

```php
<?php

return [
    'filters' => [
        craft\filters\BasicHttpAuthLogin::class,
    ],
];
```

Basic auth requests don't have OAuth scopes, so the user's Craft permissions alone determine what they can do. Clients send the credentials with each request, such as `claude mcp add --transport http --header "Authorization: Basic <base64 username:password>" craft https://example.com/mcp`. Requests without valid credentials receive a `401` response that asks for basic auth. When `requireUserAgentAndIpForSession` is enabled, as it is by default, requests also need a `User-Agent` header, or Craft won't sign the user in.

## Public content

Under **Settings → MCP**, choose a public route, enable the server, and approve each tool, resource, resource template, or prompt to expose. A capability must be marked `PublicMcp` before it is eligible for approval.

On the Public tab, approve the sites, entries, nested-entry fields, assets, addresses, and users the public content tools may read. Categories, tags, and global sets aren't available through MCP. These approvals are stored in project config under `mcp`. Drafts, revisions, and inactive content each require a separate approval. An empty source list exposes none of that source's content.

Public callers have no Craft user identity. They receive only approved capabilities. The core public tools `craft_context_get` and `craft_query` describe and query approved content. Public queries default to 25 results and are capped at 100.

## Capabilities and permissions

Authenticated and stdio clients can inspect and manage sites, sections, entry types, fields, field layouts, entries, drafts, revisions, structures, assets, volumes, users, addresses, user groups, permissions, routes, image transforms, plugins, and project config. They can also search content and run content-model checks.

Clients can also perform these maintenance tasks:

- **Caches and queue:** `caches_list`, `caches_clear`, `queue_status`, `queue_run`, `queue_retry_all`, and `queue_release_all` do what the Caches and Queue Manager utilities do. They require access to the utility, and are unavailable when it is listed in `disabledUtilities`. `queue_run` runs waiting jobs for up to `maxSeconds` (30 by default, 120 at most) and requires `craft\queue\Queue`. The other queue tools require a queue that implements `craft\queue\QueueInterface`.
- **System status:** `system_status_get` reads whether the system is live. `system_status_enable` and `system_status_disable` change it for administrators when `allowAdminChanges` is enabled. They refuse when `isSystemLive` is set in the general config, when the project config stores an environment variable reference for the status, or when the project config is read-only.
- **Project config:** `project_config_rebuild` rebuilds the project config from the database, as the Project Config utility does. It requires an administrator and refuses while the project config is read-only.
- **Preferences:** `preferences_get` and `preferences_update` read and change the authenticated user's preferred language and formatting locale.

Field settings and project config values whose keys look sensitive, as defined by the `security` component's `sensitiveKeywords`, are returned redacted as `•` characters. This includes environment variable references. Project config diffs are redacted the same way. To keep a saved value when updating field settings, send its redacted value back.

Asset creation and replacement accept HTTPS file references. Craft rejects local paths, private network addresses, redirects, and files that exceed the configured upload limits.

Capability discovery applies user permissions, `allowAdminChanges`, and the access token's scope. `info_get`, `elements_schema`, the `craft://element-types` resources, and `preferences_*` require control panel access. Record operations also enforce the corresponding element permissions. Unavailable capabilities are omitted from discovery and cannot be called directly.

Start with `info_get`, if it's available. Read `elements_schema` or `craft://element-types/{type}` before changing elements, and `elements_field_schema` before writing custom fields. `configuration_schema` describes each configuration operation. List results supply pagination information; retain the query criteria and use the returned offsets to continue.

## Plugin extensions

Register SDK-attributed capability classes with an event handler during plugin initialization:

```php
use craft\events\RegisterComponentTypesEvent;
use craft\services\Mcp;
use yii\base\Event;

Event::on(Mcp::class, Mcp::EVENT_REGISTER_CAPABILITY_TYPES, function(RegisterComponentTypesEvent $event) {
    $event->types[] = MyCapabilities::class;
});
```

For example:

```php
<?php

use craft\mcp\attributes\RequiresPermission;
use Mcp\Server\Capability\Attribute\McpTool;

class MyCapabilities
{
    #[McpTool(name: 'my_plugin_site_name', description: 'Returns the site system name.')]
    #[RequiresPermission('accessCp')]
    public function siteName(): string
    {
        return Craft::$app->getSystemName();
    }
}
```

Import the SDK’s attributes and exceptions from `Mcp\Server\…`, as this example does. The names that `mcp/sdk` 0.9 used, such as `Mcp\Capability\Attribute\McpTool` and `Mcp\Exception\ToolCallException`, still work but are deprecated.

0.10 also splits the SDK’s exceptions into server and client classes. The aliased `Mcp\Exception\Exception`, `RuntimeException`, `LogicException`, and `InvalidArgumentException` now only match server errors, so catch `Mcp\Schema\Exception\ExceptionInterface` to handle any SDK error. `Mcp\JsonRpc\MessageFactory` has no alias, because `Mcp\Schema\MessageFactory` changed its API.

Tool arguments keep their JSON types in 0.10. Parameters typed `array` still receive arrays at every level, but untyped parameters, and those typed `mixed`, `object`, or `stdClass`, now receive JSON objects as `stdClass` instead of arrays. Raw arguments keep nested JSON objects as `stdClass` too, both in `CallToolRequest::$arguments`, read through a `RequestContext` parameter, and in the arguments passed to a custom `ToolHandlerInterface::execute()`. Read nested values from parameters typed `array`, or convert them before indexing them as arrays.

Name tools in lowercase snake_case, prefixed with your plugin handle, such as `my_plugin_site_name` or `my_plugin_orders_list`. Use only lowercase letters, digits, and underscores, and keep names to 64 characters or fewer. The MCP spec also allows dots and hyphens, but not every client accepts them. VS Code and Cursor warn about dots, and claude.ai and the Claude and OpenAI APIs reject them. Craft's own tools follow the same convention, such as `elements_list` and `info_get`.

The SDK attributes `McpTool`, `McpResource`, `McpResourceTemplate`, and `McpPrompt` identify capabilities. Craft collects plugin classes on first capability discovery; it does not scan plugin directories. Duplicate capability identities are rejected.

Craft provides method attributes `RequiresPermission`, `RequiresAdmin`, `RequiresAdminChanges`, `RequiresHttp`, and `PublicMcp`. `RequiresAdmin` and `RequiresAdminChanges` also require the `mcp:admin` scope. Set `readOnlyHint` on reads; tools without `readOnlyHint: true` require the `mcp:write` scope. `PublicMcp` makes a method eligible for public approval. Plugin public methods must enforce their own content restrictions; approvals for Craft's core public content tools do not automatically filter arbitrary plugin code.

Additional extension points are:

- `Craft::$app->get('mcp')->getElementAdapterRegistry()->register(MyAdapter::class)` for adapters implementing `craft\mcp\elements\ElementAdapter`.
- `craft\mcp\elements\BaseElementAdapter` handles drafts for element types whose `hasDrafts()` returns `true`. `elements_get` and `elements_update` load and save drafts by their own IDs, and `elements_create` with `asUnpublishedDraft` creates unpublished drafts.
- `craft\mcp\configuration\ConfigurationTypeRegistry::EVENT_REGISTER_TYPES`, with `craft\mcp\events\RegisteringConfigurationTypes`, to add configuration types to the `configuration_*` tools. See [Configuration types](#configuration-types).
- `Craft::$app->get('mcp')->getCheckRegistry()->register(MyCheck::class)` for content-model checks implementing `craft\mcp\contentmodel\Check`.
- `craft\mcp\serializers\ElementSerializer::EVENT_SERIALIZING`, with `craft\mcp\events\ElementSerializing`, to change serialized data. Check the event's `public` flag before adding fields.
- `craft\base\InputSchemaFieldInterface` on custom field types to describe the values they accept with `getInputSchema()`.
- `craft\mcp\AdminInstructions::EVENT_COLLECT_INSTRUCTIONS`, with `craft\mcp\events\CollectingAdminInstructions`, to append plugin guidance to `info_get`.
- `craft\mcp\AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS`, with `craft\mcp\events\CollectingServerInstructions`, to append short guidance to the instructions the authenticated and stdio servers send every client when it connects. Unlike `info_get`, users without control panel access receive these. Sites can add the same kind of guidance without code through the [`serverInstructions`](#configuration) config setting.
- `craft\services\Mcp::EVENT_DISCOVERING_CAPABILITY`, with `craft\mcp\events\DiscoveringCapability`, to hide a tool, resource, or prompt from the current user on the authenticated and stdio servers. It fires only for capabilities that already passed Craft's permission and token scope checks; set `allowed` to `false` to hide one. It can't hide capabilities approved for the public server.

### Configuration types

Plugins add configuration types to `configuration_schema`, `configuration_list`, `configuration_get`, `configuration_create`, `configuration_update`, and `configuration_delete` by registering objects that implement `craft\mcp\configuration\ConfigurationTypeInterface`. A backed enum can implement it for a set of related types, as `craft\mcp\enums\ConfigurationType` does for Craft's own.

```php
use craft\mcp\configuration\ConfigurationTypeRegistry;
use craft\mcp\events\RegisteringConfigurationTypes;
use yii\base\Event;

Event::on(ConfigurationTypeRegistry::class, ConfigurationTypeRegistry::EVENT_REGISTER_TYPES, function(RegisteringConfigurationTypes $event) {
    array_push($event->types, ...MyConfigurationType::cases());
});
```

Prefix each type's `handle()` with your plugin handle, such as `my-plugin-widgets`.

`capability()` returns a class with `list`, `get`, `create`, `update`, and `delete` methods. Craft calls the method named after the operation and builds the operation's input schema from its parameters:

- `lookupParameters()` names the parameters that identify a record. Clients pass exactly one of them in `identifier`. A `currentHandle` parameter is passed as `handle`.
- `scopeParameters()` names parameters that select where records live, such as `storeId`. Clients pass them in `scope` for every operation.
- The remaining parameters of `create` and `update` are the `attributes`, and those of `delete` are the `options`. If the only remaining parameter is `array $attributes`, the method receives the attributes as that array.

`list` returns the records under `itemsKey()` along with their `count`. `get`, `create`, and `update` return the record under `itemKey()`.

Each record's revision is a hash of `revisionData()`, which returns the record's complete stored configuration. For project config records, return the record's project config. For records stored elsewhere, such as in their own database table, derive it from the item itself when the item holds the complete record. Reads don't hold the type's lock, so reading the record again from storage could pair the item with a newer revision. When a client passes `expectedRevision`, Craft calls `acquireLock()`, reads the record again, and refuses the change if its revision differs. It calls `releaseLock()` afterward, even when the check or the change fails. For project config records, acquire the project config lock in `acquireLock()` and leave it held in `releaseLock()`, as the project config releases it once it saves the change. Records stored elsewhere need a lock that your own services also acquire before saving them, so that the check excludes their writes too.

Before `configuration_delete` deletes a record, it returns the deletion blockers the control panel would show and waits for the client to acknowledge them. Register your record's subject type with `craft\services\DeletionBlockers::EVENT_REGISTER_SUBJECT_TYPES`, add blockers with `EVENT_DEFINE_BLOCKERS`, and return the subject's type and ID from `deletionSubject()`. Return `null` when the record has no blockers.

If a record has field layouts, return their element types from `fieldLayoutElementTypes()`, indexed by the attributes that hold them, such as `['fieldLayout' => Product::class, 'variantFieldLayout' => Variant::class]`. When an update removes fields from one of them, `configuration_update` then warns about conditions that still refer to those fields. The record must include each layout's ID under its attribute, such as `fieldLayout.id`, and `update` must take a parameter for each attribute with the `craft\mcp\schema\FieldLayoutConfig::Schema` schema.

Element deletion blockers that implement `craft\elements\deletionblockers\ReplaceableDeletionBlockerInterface` can move their references to another element, as the control panel's "Replace relations" action does. When a client passes `replaceRelationsWith` to `elements_delete`, Craft calls `getReplacementJobs()` before the element is deleted, and queues the jobs it returns once it's gone.
