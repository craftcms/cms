# MCP server

Craft exposes its content and configuration to AI agents and other clients over the [Model Context Protocol](https://modelcontextprotocol.io). The server is built on the official `mcp/sdk` PHP package. Each HTTP endpoint supports both handshake-based clients and the stateless protocol version `2026-07-28`, with per-request metadata. Over stdio, it speaks the session-based protocol that local MCP clients use.

Craft runs three MCP servers:

| Server        | URL                             | Who can use it                                                     |
| ------------- | ------------------------------- | ------------------------------------------------------------------ |
| Authenticated | Configurable, `/{cpTrigger}/mcp` by default, or `/mcp` with public registration | Admins and users with the **Access the authenticated MCP server** permission, through OAuth |
| Public        | Configurable, `/mcp` by default | Anyone, but only for capabilities and content an administrator has approved |
| Stdio         | `php craft mcp:serve --user=…`  | Whoever can run Craft's CLI, acting as the named user              |

The stdio server is always available. The authenticated and public servers are disabled until an administrator enables them under **Settings → MCP**.

The two HTTP servers can share an endpoint. Requests with a bearer token go to the authenticated server, and the rest go to the public server. Clients discover OAuth from a `401` response, which a shared endpoint can't send, so authenticated clients should connect to the separate **Authorization Endpoint** (`/{cpTrigger}/mcp/auth` by default, or `/mcp/auth` with public registration) instead. It always requires a token and serves the authenticated server.

When an endpoint is under the control panel, such as `/admin/mcp`, Craft treats its requests as control panel requests, so users also need the **Access the control panel** permission.

## How a request is handled

Every HTTP request builds a new server instance, discovers the capabilities the current request may use, and then handles the JSON-RPC message. Send one message per request: JSON-RPC batches are rejected with a `400` response, including on protocol version `2025-03-26`. Handshake clients start with `initialize`, then send the returned `Mcp-Session-Id` and negotiated `MCP-Protocol-Version` headers on subsequent requests. A `DELETE` request with those headers ends the session. Clients using the stateless protocol send protocol metadata with each request instead of opening a session.

Handshake sessions use Laravel's default cache store, with a one-hour sliding expiration. Configure a persistent store such as Redis or the database, not `array` or `null`. Deployments with more than one instance must share that store, or use session affinity with persistent local storage. Public sessions are separate from authenticated sessions, which are bound to the user's ID and granted MCP scopes. Sessions never replace authentication or preserve capability approvals: permissions, scopes, and public approvals are checked on every request.

```mermaid
sequenceDiagram
    participant Client as MCP client
    participant Route as Laravel route
    participant Controller as McpController
    participant Factory as ServerFactory
    participant Discovery as CapabilityDiscovery
    participant Capability as Capability class

    Client->>Route: POST JSON-RPC message
    Route->>Route: Authenticate, authorize, set activity origin
    Route->>Controller: admin() or public()
    Controller->>Factory: Build dual-protocol server
    Factory->>Discovery: Discover capabilities
    Discovery->>Discovery: Merge core and registered classes
    Discovery->>Discovery: Remove capabilities the request may not use
    Controller->>Capability: Call the matching tool, resource, or prompt
    Capability-->>Client: JSON-RPC result
```

Discovery combines two sources:

1. Core capabilities, scanned from `src/Mcp/Capabilities`.
2. Classes registered with `CapabilityRegistry`. Plugin classes are never scanned from disk.

Discovery then filters the result for the current request. A capability the user may not use is absent from `tools/list`, `resources/list`, and `prompts/list`, and calling it directly returns the same `-32602` error as an unknown capability.

Every MCP request and stdio message runs inside an `MCP` activity origin. Activity events recorded during the request, including events recorded by queued jobs it dispatches, are labeled with that origin. See [Activity logging](activity-logging.md).

### Capabilities

An MCP capability is a public method on a class, marked with one of the SDK's attributes:

| Attribute              | MCP concept        | Identity       |
| ---------------------- | ------------------ | -------------- |
| `#[McpTool]`           | Tool               | `name`         |
| `#[McpResource]`       | Resource           | `uri`          |
| `#[McpResourceTemplate]` | Resource template | `uriTemplate`  |
| `#[McpPrompt]`         | Prompt             | `name`         |

Identities must be unique across core and every plugin. Craft throws a `LogicException` when two capabilities share an identity, so a plugin cannot replace a core capability.

Core tools use snake_case, resource-oriented names, such as `elements_list`, `configuration_create`, and `drafts_apply`. Name plugin tools the same way, prefixed with the plugin handle, such as `reviews_list`. Use only lowercase letters, digits, and underscores, and keep names to 64 characters or fewer. The MCP spec also allows dots and hyphens, but not every client accepts them. VS Code and Cursor warn about dots, and claude.ai and the Claude and OpenAI APIs reject them. Core resources use the `craft://` scheme, such as `craft://sections` and `craft://sections/{section}`.

### Element tools

One set of tools works with every element type. Each takes a `type`, such as `entries`, `assets`, `users`, or `addresses`:

| Tool                    | Purpose                                                                     |
| ----------------------- | --------------------------------------------------------------------------- |
| `elements_schema`       | Describes what the other tools accept for a type                            |
| `elements_list`         | Queries elements with element query criteria                                |
| `elements_get`          | Gets an element by ID or UID                                                |
| `elements_field_schema` | Gets the custom-field JSON Schema for an existing or new element            |
| `elements_create`       | Creates an element                                                          |
| `elements_update`       | Updates an element                                                          |
| `elements_delete`       | Soft-deletes or hard-deletes an element                                     |
| `elements_restore`      | Restores a soft-deleted element                                             |
| `elements_validate`     | Validates an element, optionally with proposed changes, without saving it   |
| `elements_duplicate`    | Duplicates an element, for types that support it                            |

Craft keeps the tools' own input schemas small, because clients load every tool definition into the agent's context. Each type's full schemas live in its description instead, which `elements_schema` returns. The same description is available as the `craft://element-types/{type}` resource, and `craft://element-types` lists the supported types. A description includes:

- `criteria`, the element query criteria `elements_list` accepts;
- `createAttributes` and `updateAttributes`, the built-in attributes `elements_create`, `elements_update`, and `elements_validate` accept;
- `fieldSchemaContext`, the `context` that selects a new element's field layout in `elements_field_schema`, such as `{"sectionId": 1}` for entries;
- `duplicateModes` and `notes`.

Craft validates `criteria`, `attributes`, and `context` against these schemas and returns a tool error naming each invalid property. Attributes a schema doesn't declare are rejected.

Operations that only make sense for one type keep their own tools, such as `assets_create`, which takes the file to upload, and `users_field_layout_update`.

When the control panel would show deletion blockers before deleting an element, such as entries that relate to it or that a user authors, `elements_delete` deletes nothing. It returns `{deleted: false, blockers, acknowledgement}` instead. Calling it again with that `acknowledgement` deletes the element. The acknowledgement is a hash of the blockers, so it stops matching when what the delete affects changes, and the current blockers come back. `transferContentTo` moves a user's entries to another user, and `replaceRelationsWith` queues the control panel's “Replace relations” job for another element the user can edit. Each option resolves its own blocker. `replaceRelationsWith` can't be combined with `hardDelete`.

#### Nested entries

Matrix field values written through MCP add, change, and delete only the entries they name, including within nested Matrix fields. Unlike the GraphQL API, entries left out of `sortOrder` aren't deleted: Craft rejects a `sortOrder` that leaves out existing entries, and deletes entries only when they're listed in the field's `delete` value. Without `sortOrder`, existing entries keep their order and new entries are added after them. `elements_create` and `elements_update` return summaries of the nested entries in the Matrix fields they saved, including the IDs of new entries and of the copies a draft makes of the entries it changes. Summaries include each nested entry's title and entry type handle.

`elements_list` lists an owner's nested entries, such as those with an `ownerId` criterion, in their field order unless `orderBy` is given.

`nested_entries_move` moves one nested entry to a position in its field, given as `{"index": 0}`, `{"before": <entry ID>}`, or `{"after": <entry ID>}`, or into another owner's Matrix field that accepts its entry type with `toOwnerId` and `toField`. Moving it to another owner or field copies it with its nested entries and deletes the original, so it gets a new ID. A draft shares the nested entries it hasn't changed with its canonical entry, so to change only the draft, pass the draft's ID, or the IDs of nested entries the draft has its own copies of, as `ownerId` and `toOwnerId`. Moves between owners that require approval need to happen within a draft.

### Configuration tools

Six tools manage sections, entry types, fields, volumes, sites, site groups, user groups, image transforms, and routes:

| Tool | Purpose |
| --- | --- |
| `configuration_schema` | Lists types and available operations, or returns a selected operation's input schema and deletion effects |
| `configuration_list` | Returns `{type, count, items}` for one type, with each item's `revision` |
| `configuration_get` | Returns `{type, item, revision}` for a supported identifier |
| `configuration_create` | Creates a record from `attributes` and returns `{type, item, revision}` |
| `configuration_update` | Updates supplied `attributes` and returns `{type, item, revision}` |
| `configuration_delete` | Deletes a record with optional type-specific `options` and returns `{type, deleted: true}`, or its deletion blockers |

Call `configuration_schema` without arguments to discover type values. Supply `type` and `operation` to fetch the full input schema before calling that operation. Craft validates the input against this schema before dispatching to the type's configuration service. These schemas are loaded on demand rather than repeated in the tool catalog.

Put exactly one supported lookup key in `identifier`. Keep replacement values in `attributes`, so an update can use `{"identifier": {"handle": "news"}, "attributes": {"handle": "articles"}}`. Omitted attributes retain their values; explicit nulls are accepted only where the selected schema permits them. The outer `type` selects the configuration type; `attributes.type` can select a section kind or field class.

`revision` is an opaque hash of the record's complete project config, including nested settings and field layouts. Pass the revision a change is based on as `expectedRevision` to `configuration_update` or `configuration_delete`. Craft compares it with the current config while holding the project config lock, and refuses the call without changing anything if the record has changed since. `expectedRevision` is optional for compatibility, but without it an update based on an old read can overwrite newer changes, such as replacing a field layout that another client has since changed. A user group's revision includes its permissions, and a user group CP navigation's revision includes the default navigation it builds on.

All configuration tools require administrator access. Writes also require `allowAdminChanges`. Read the effects in the selected delete schema before deleting, because what a delete does depends on the type and can affect related content. For sites, `options.transferContentTo` selects the destination site ID. When the control panel would show deletion blockers, such as entries moved to the trash or relation fields that use the source, `configuration_delete` deletes nothing and returns `{type, deleted: false, blockers, acknowledgement}`. Pass the `acknowledgement` to delete, as with `elements_delete`. Existing `craft://` resources remain available. Permission assignment and project-config operations keep their dedicated tools.

### Element source and condition tools

Three tools manage element index sidebars and the conditions used in sidebars, field layouts, and relation fields:

| Tool | Purpose |
| --- | --- |
| `element_sources_get` | Returns an element type's index sidebar as one document, with its `revision` and the columns, sort options, view modes, sites, and user groups that `element_sources_save` accepts |
| `element_sources_save` | Replaces an element type's whole index sidebar, or restores Craft's default sidebar with `reset: true` |
| `condition_schema` | Lists the rules a condition accepts in one place, with each rule's operators and options |

The sidebar document matches what Customize Sources shows in the control panel. Entries have pages, each with its own sources, so `element_sources_get` returns `multiPage: true` for them and `element_sources_save` takes `pages`. Other element types take `sources`. Headings and sources are listed in display order, and each source belongs to the heading above it.

To change a sidebar, read it, edit the document, and send it back with its revision as `expectedRevision`. Craft refuses the save if the sidebar has changed since the read. Headings and custom sources without a `key` are created, and ones left out are deleted. An existing source needs only its `type` and `key`. Settings it leaves out keep their saved values, and `null` restores the default. Native sources can't be removed or renamed, so set `enabled: false` to hide one. As in the control panel, native sources left out are added back at the end of the first page, and the result lists them in `addedNativeSources`.

`condition_schema` takes a `context`:

- `element-sources`: custom source conditions in `element_sources_save`. Pass `elementType`.
- `field-layout`: the `userCondition` and `elementCondition` of field layout tabs and elements, in the `fieldLayout` attribute of the configuration tools. Pass `fieldLayout` with an existing layout's UID, or `elementType` for a new layout, and `condition` set to `element` or `user`. These conditions only hide tabs and fields in the edit form. They don't restrict permissions.
- `relation-selection`: the `selectionCondition` setting of relation fields, such as Entries, Assets, and Users fields. Pass `field` with an existing field's handle or UID, or `fieldType` for a new field.

Saves in all three places reject rules, operators, and values that the schema doesn't list, rather than letting Craft drop them. A relation field's `selectionCondition` replaces the saved condition as a whole.

All three tools require administrator access. `element_sources_save` also requires `allowAdminChanges`.

## Authentication

The authenticated server uses OAuth 2.1 through Laravel Passport. Craft publishes the discovery documents that MCP clients expect, so a client only needs the endpoint URL:

- **Protected resource metadata** at `/.well-known/oauth-protected-resource/{path}`.
- **Authorization server metadata** at `/.well-known/oauth-authorization-server/{path}`.
- **Dynamic client registration** at `{authorizationEndpoint}/oauth/register`.
- **Authorization** at `{authorizationEndpoint}/oauth/authorize`, using the authorization code grant with PKCE (`S256`).

Tokens are checked by the `craft-mcp` auth guard. An unauthenticated request receives a `401` response with a `WWW-Authenticate` header pointing at the protected resource metadata and requesting every MCP scope.

Each token carries one of three access levels. A broader scope includes the narrower ones:

| Scope       | Grants                                                                                     |
| ----------- | ------------------------------------------------------------------------------------------ |
| `mcp:read`  | Resources, prompts, and tools with `readOnlyHint: true`.                                    |
| `mcp:write` | Also tools without `readOnlyHint: true`.                                                   |
| `mcp:admin` | Also capabilities marked `#[RequiresAdmin]` or `#[RequiresAdminChanges]`, including reads. |

The user chooses the access level on the consent screen. It defaults to read only, and administrators are the only users offered full access. When a client authorizes again while the user still has an active token for it, Craft skips the consent screen and keeps the level the user chose before. Clients can send `prompt=consent` to show the screen anyway. Scopes only narrow access: the user's Craft permissions still apply. Upload sessions require `mcp:write`. The stdio server is not scoped.

Each upload session from `assets_upload_prepare` comes with its own token in `upload.authorization.token`, so a client can transfer the file without the MCP access token. Hosted connectors need this, because the host keeps the access token and the agent transfers the file from its own shell. The token only lets its holder transfer the file for that session, check its status, and cancel it, as the user who prepared it, and only while that user is active. Transfers also recheck that the user can still upload to the destination. Creating or replacing the asset still needs the access token. The token is an HMAC of the session ID under the application key, so it works for as long as the session does: until it's used, canceled, or left inactive for `uploadSessionDuration`, or the application key changes. Revoking the access token doesn't end it. The upload URLs are on the host of the MCP request, so a site behind a reverse proxy must trust the proxy's forwarded headers to return public URLs.

Craft adds its scopes and guard alongside the host application's Passport configuration. It does not replace existing scopes, the default scope, or the authorization guard.

Users need the **Access the authenticated MCP server** (`accessMcp`) permission to authorize clients and to use the server. Admins don't need it. Craft checks it on every request, so a user's tokens stop working when they lose it. Endpoints under the control panel also require `accessCp`. Individual capabilities can require more. Capabilities that expose control panel details, such as `info_get`, `elements_schema`, and `preferences_*`, require `accessCp`.

### Configuration

Enable the authenticated server and choose its endpoints under **Settings → MCP**. Those settings are stored in project config under `mcp`. Configure the rest with the `mcp` general config setting:

```php
use CraftCms\Cms\Config\GeneralConfig;

return GeneralConfig::create()
    ->mcp([
        'middleware' => [MyMcpMiddleware::class],
        'instructions' => 'Preserve legal notices when editing content.',
        'serverInstructions' => 'Content is in Norwegian. Save new entries as drafts.',
    ]);
```

| Setting       | Description                                                                                       |
| ------------- | ------------------------------------------------------------------------------------------------- |
| `middleware`  | Extra route middleware appended to the authenticated server and its upload routes.                |
| `instructions` | Additional guidance returned by `info_get` for authenticated HTTP and stdio clients. Defaults to an empty string. |
| `serverInstructions` | Short guidance the authenticated HTTP and stdio servers send every client when it connects. Defaults to an empty string. |

To try capabilities locally without completing an OAuth flow, [run the server over stdio](#running-the-server-over-stdio) instead.

The public server is configured in the control panel. Its settings are stored in project config under `mcp`.

### Server instructions

The admin server is the authenticated HTTP or stdio server acting as a Craft user, who may be an editor rather than an administrator. Its available capabilities depend on that user's permissions and `allowAdminChanges`. HTTP clients receive brief startup instructions through `server/discover`; stdio clients receive them during `initialize`. For users with control panel access, these direct clients to call `info_get` before using other Craft capabilities. For other users, who can't call `info_get`, they direct clients to read `guidance_get` and any matching skill before writing or editing content.

The `instructions` field in the `info_get` result contains the full guidance for discovery, identifiers, reading and editing content, pagination, and destructive operations, followed by site and plugin additions. Startup instructions stay below Claude Code's default 2,048-character limit. Task-specific guidance remains in element schemas and tool descriptions.

The `mcp.instructions` general config setting appends site guidance to the core instructions. It accepts a string through the array or JSON configuration above, or through `McpConfig::create()->instructions('…')`.

The `mcp.serverInstructions` general config setting adds short site-specific guidance, such as the content language or that new entries should be saved as drafts, to the startup instructions. It comes after Craft's own startup text and before text added through `CollectingServerInstructions`, and also accepts `McpConfig::create()->serverInstructions('…')`. The public server doesn't send it. Every user who can connect receives it, including users without control panel access, so it mustn't contain anything internal. Put longer or internal guidance in `mcp.instructions`. Keep it short, since it's sent with every session. Some clients truncate startup instructions: Claude Code reads only the first 2,048 characters, including Craft's own.

Plugins can append instructions with a Laravel event listener registered in their service provider:

```php
use CraftCms\Cms\Mcp\Events\CollectingAdminInstructions;
use Illuminate\Support\Facades\Event;

public function boot(): void
{
    Event::listen(CollectingAdminInstructions::class, function (CollectingAdminInstructions $event): void {
        $event->instructions[] = 'Use reviews_list before changing a product.';
    });
}
```

Craft combines core instructions, site instructions, and plugin contributions in that order, separated by blank lines. Empty contributions are omitted. The event exposes only plugin contributions, so listeners cannot remove core or site instructions. Instructions only guide clients. The server still enforces permissions on its own. Avoid secrets in instructions because every user who can connect to the admin server receives them.

The `mcp.instructions` setting is for developers. The site’s team writes guidance for content in the control panel’s **AI Guidance & Skills** utility, and each user can add their own. Clients get it with the `guidance_get` tool, and the site’s skills with `skills_list` and `skills_get`. Users who can use the utility can save guidance with `guidance_update` and manage skills with `skills_create`, `skills_update`, and `skills_delete`, and any user can save their own guidance with `guidance_update_personal`. The core instructions tell clients to read guidance before writing content. See [Ask AI](ask-ai.md#guidance-and-skills).

Keep site and plugin contributions short. State when they apply and which capability or resource provides the details. Put task-specific procedures beside their tool schemas or in resources so unrelated tasks do not need to load them.

To add short guidance to the startup instructions instead, listen for `CraftCms\Cms\Mcp\Events\CollectingServerInstructions` the same way. Unlike `info_get`, every user who connects receives these, including users without control panel access.

The `CollectingAdminInstructions` event runs each time `info_get` is called. Server discovery, stdio initialization, and unauthenticated CORS preflight requests do not collect instructions. Restart stdio clients after changing instruction configuration. The public server keeps separate instructions and receives neither `mcp.instructions` nor these plugin contributions.

### Element pagination and permission replacement

`elements_list`, `drafts_list`, and `revisions_list` return normalized `limit`, `offset`, and `nextOffset`. `search_query` returns those values for each element type in `pagination`, keyed by its reference handle or class name. Pass a non-null `nextOffset` as `criteria.offset` with the same filters and a stable ordering, including an ID tie-breaker. For searches, continue each type separately through `types`. A null `nextOffset` marks the end of that query. Permission checks can leave a page empty even when later pages contain visible records; `count` only counts the visible records on the current page.

`user_permissions_user_get` and `user_permissions_user_set` return effective `permissions`, including group grants, and a separate `directPermissions` list. To change direct assignments, read and modify `directPermissions`, then pass the complete new list to `user_permissions_user_set`. An empty list clears direct assignments while retaining group grants. Group permission tools return `permissions`; `user_permissions_group_set` replaces that complete list. To add or remove specific permissions without resending the complete list, use `user_permissions_user_update` or `user_permissions_group_update`. Stored permissions that aren't registered in the current request, such as those of plugins that only register permissions for control panel requests, are kept when included; other unregistered permissions are rejected.

## Running the server over stdio

MCP clients that launch servers as local processes, such as desktop agents and coding assistants, can run Craft's MCP server through the CLI:

```json
{
  "mcpServers": {
    "craft": {
      "command": "php",
      "args": ["craft", "mcp:serve", "--user=editor@example.com"],
      "cwd": "/path/to/project"
    }
  }
}
```

The command is also available as `php artisan craft:mcp:serve`. `--user` accepts a user ID, username, or email address. The user must be active.

### Authentication

The stdio server does not use OAuth. Following the MCP specification, a stdio server takes its credentials from its environment. Anyone who can run Craft's CLI can already read its environment, database credentials, and application key, so a password or token would not add a security boundary.

The `--user` option identifies whom the server acts as, rather than authenticating them. That identity matters because it drives the same checks as the authenticated HTTP server:

- capability authorization attributes, such as `#[RequiresAdmin]` and `#[RequiresPermission]`;
- per-record gate checks inside capabilities;
- authorship of new content, and the actor on activity events.

Stdio activity events are labeled with the `MCP` origin, as HTTP ones are.

### Differences from the HTTP server

- Capabilities are discovered once, when the session starts. Restart the client's server after changing the user's permissions or admin status.
- Each message is handled in a fresh request scope, as each job in a queue worker is. Singleton services, such as those for fields, entry types, volumes, and project config, keep what they loaded for the life of the process. Restart the client's server after changing the content model elsewhere, such as in the control panel.
- Capabilities marked with `#[RequiresHttp]` are not offered.
- `assets_upload_prepare` returns upload URLs under the action trigger on `APP_URL`, which must be the site's absolute URL. Over HTTP, they use the MCP server's own URL. Clients can then upload files the server can't read, such as files on the host of a container it runs in. Each upload comes with its own token in `upload.authorization.token`. Clients send it as a bearer token, and it only authorizes that upload.
- `assets_download_url` returns download URLs under the action trigger on `APP_URL`, which must be the site's absolute URL. Over HTTP, they use the MCP server's own URL. Each URL carries a single-use token that expires after 10 minutes, and only works while the user who requested it can still view the asset.
- The server writes only protocol messages to stdout. PHP errors go to stderr. Keep log channels that write to stdout disabled when running it.

## The public server

The public server serves unauthenticated clients, so each piece of access is opt-in:

1. An administrator enables the public server and chooses its route. Craft refuses a route that would conflict with an existing one.
2. A capability must be marked with `#[PublicMcp]`.
3. An administrator must approve that capability by identity under **Public Capabilities**.
4. Content-reading capabilities read only from the approved sites, sections, nested entry fields, volumes, user groups, and element types. Drafts, revisions, and inactive elements are excluded unless allowed.

The public server is rate-limited to 60 requests per minute per IP address.

Core's public tools are `craft_context_get`, which describes the approved content, and `craft_query`, which runs element queries against it. `craft_query` accepts a restricted set of criteria and constrains every query, relation, and eager-loading path to public content.

> [!IMPORTANT]
> `#[PublicMcp]` moves a capability to the public server. It is not also available on the authenticated server. Expose a separate method if both audiences need the same behavior.

## Adding capabilities from a plugin

Write a class with attributed methods, then register it from the plugin's service provider:

```php
use Acme\Reviews\Mcp\ReviewCapabilities;
use CraftCms\Cms\Mcp\CapabilityRegistry;

public function boot(CapabilityRegistry $capabilities): void
{
    $capabilities->register(ReviewCapabilities::class);
}
```

Craft resolves the class from the Laravel container for each call, so constructor injection works. Capability classes should be stateless; `readonly` classes are a good fit.

Import the SDK's attributes and exceptions from `Mcp\Server\…`, as the examples below do. The names that `mcp/sdk` 0.9 used, such as `Mcp\Capability\Attribute\McpTool` and `Mcp\Exception\ToolCallException`, still work but are deprecated.

0.10 also splits the SDK's exceptions into server and client classes. The aliased `Mcp\Exception\Exception`, `RuntimeException`, `LogicException`, and `InvalidArgumentException` now only match server errors, so catch `Mcp\Schema\Exception\ExceptionInterface` to handle any SDK error. `Mcp\JsonRpc\MessageFactory` has no alias, because `Mcp\Schema\MessageFactory` changed its API.

### Tools

This tool lists reviews for an entry:

```php
<?php

declare(strict_types=1);

namespace Acme\Reviews\Mcp;

use Acme\Reviews\Reviews;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Mcp\Attributes\RequiresPermission;
use CraftCms\Cms\Mcp\McpActor;
use Illuminate\Support\Facades\Gate;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

readonly class ReviewCapabilities
{
    public function __construct(
        private McpActor $actor,
        private Reviews $reviews,
    ) {}

    /**
     * @param  int  $entryId  ID of the reviewed entry.
     * @param  int  $limit  Maximum number of reviews to return.
     * @return array{count: int, reviews: list<array{id: int, rating: int, body: string}>}
     */
    #[McpTool(
        name: 'reviews_list',
        description: 'Lists reviews for an entry, newest first.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessReviews')]
    public function list(
        int $entryId,
        #[Schema(minimum: 1, maximum: 100)]
        int $limit = 25,
    ): array {
        $entry = Entry::find()->id($entryId)->status(null)->one();

        if (! $entry || ! Gate::forUser($this->actor->user())->allows('view', $entry)) {
            throw new ToolCallException('Entry not found.');
        }

        $reviews = $this->reviews->forEntry($entry, $limit);

        return [
            'count' => $reviews->count(),
            'reviews' => $reviews->all(),
        ];
    }
}
```

The SDK builds the tool's schemas from the method:

- The **input schema** comes from parameter types, defaults, and `@param` descriptions. Use `#[Schema]` to add constraints such as `minimum`, `format`, `items`, or a full `definition`. Backed enums become `enum` schemas.
- Arguments keep their JSON types. Parameters typed `array` receive arrays at every level, but untyped parameters, and those typed `mixed`, `object`, or `stdClass`, receive JSON objects as `stdClass`. Raw arguments keep nested JSON objects as `stdClass` too, both in `CallToolRequest::$arguments`, read through a `RequestContext` parameter, and in the arguments passed to a custom `ToolHandlerInterface::execute()`. Read nested values from parameters typed `array`, or convert them before indexing them as arrays.
- The **output schema** comes from the `@return` type. Returning an array produces structured content.

To read raw request details, such as which arguments the client actually sent, add a `Mcp\Server\RequestContext $context` parameter. It is injected and does not appear in the input schema.

Throw `Mcp\Server\Exception\ToolCallException` for errors the client should see. The message is returned as a tool error result. Use `Mcp\Server\Exception\ResourceReadException` in resource handlers.

Follow core's conventions where they apply:

- Name tools in snake_case, prefixed with the plugin handle, such as `reviews_list` (see [Capabilities](#capabilities)), and choose names that will not collide with core.
- Accept exactly one of `id`, `uid`, or `handle` when looking up a record, and reject ambiguous input.
- Return list results as `['count' => ..., '{items}' => [...]]`.
- Set `readOnlyHint` on reads and `destructiveHint` on deletes and replacements. Tools without `readOnlyHint: true` require the `mcp:write` scope.
- Report missing and unauthorized records with the same message, so a tool does not reveal records the user cannot view.

### Resources, resource templates, and prompts

The same registration covers every capability type:

```php
use Mcp\Schema\Content\PromptMessage;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\Role;
use Mcp\Server\Capability\Attribute\McpPrompt;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;

/** @return array{count: int, reviews: list<array<string, mixed>>} */
#[McpResource(
    uri: 'acme-reviews://recent',
    name: 'acme-reviews-recent',
    title: 'Recent reviews',
    mimeType: 'application/json',
)]
public function recent(): array
{
    // ...
}

/** @return array{review: array<string, mixed>} */
#[McpResourceTemplate(
    uriTemplate: 'acme-reviews://reviews/{review}',
    name: 'acme-reviews-get',
    title: 'Review',
    mimeType: 'application/json',
)]
public function review(string $review): array
{
    // ...
}

/** @return list<PromptMessage> */
#[McpPrompt(name: 'acme-summarize-reviews', title: 'Summarize reviews')]
public function summarize(int $entryId): array
{
    return [new PromptMessage(Role::User, new TextContent("Summarize the reviews for entry $entryId using reviews_list."))];
}
```

Use a plugin-specific URI scheme. `craft://` is reserved for core.

### Authorization

Capabilities on the authenticated server are available to every user who can connect to it by default. Add these attributes to require more:

| Attribute                         | Requirement                                                                         |
| --------------------------------- | ----------------------------------------------------------------------------------- |
| `#[RequiresPermission('handle')]` | The user has the permission. Repeat the attribute to require several permissions.   |
| `#[RequiresAdmin]`                | The user is an administrator.                                                       |
| `#[RequiresAdminChanges]`         | The user is an administrator and `allowAdminChanges` is enabled. Use it for tools that write project config. |
| `#[RequiresHttp]`                 | The request arrived over HTTP. Use it for capabilities that return URLs authenticated by the MCP access token, which a stdio client does not have. |

These attributes decide whether a capability is listed at all. `#[RequiresAdmin]` and `#[RequiresAdminChanges]` also require the `mcp:admin` scope. They do not check access to individual records. Inside the method, authorize each element with Laravel's gate, as the `reviews_list` example does. `McpActor::user()` returns the authenticated user and throws a `ToolCallException` when there is none.

Register plugin permissions with `UserPermissions` as usual. The permission handle in `#[RequiresPermission]` is the same handle `$user->can()` checks.

### Public capabilities

Mark a capability with `#[PublicMcp]` to offer it on the public server:

```php
use CraftCms\Cms\Mcp\Attributes\PublicMcp;

/** @return array{averageRating: float|null} */
#[McpTool(
    name: 'reviews_public_rating',
    title: 'Get an entry’s public rating',
    description: 'Returns the average rating for a public entry.',
    annotations: new ToolAnnotations(readOnlyHint: true),
)]
#[PublicMcp]
public function publicRating(int $entryId): array
{
    // ...
}
```

The capability then appears under **Settings → MCP → Public Capabilities**, labeled with its `title`, or with its `name` when it has no title. It stays unavailable until an administrator approves it.

A public capability runs without a user, so `McpActor::user()` throws. It must enforce the public content scopes itself. Inject `CraftCms\Cms\Mcp\Public\Access` to read them:

| Method                         | Returns                                                                      |
| ------------------------------ | ---------------------------------------------------------------------------- |
| `ids($scope)`, `models($scope)` | Approved `sites`, `sections`, `nestedEntryFields`, `volumes`, or `userGroups` |
| `elementTypes()`               | Approved element type names, other than entries and assets                   |
| `elementFlags()`               | Whether drafts, revisions, and inactive elements are allowed                 |

Prefer composing `CraftCms\Cms\Mcp\Public\ElementQuery`, which backs `craft_query`, over writing new public queries. It already applies every scope.

## Extending core capabilities

### Adding an element type to the element tools

To make a plugin's element type available through the `elements_*` tools, extend `BaseElementAdapter` and register the adapter with `ElementAdapterRegistry`:

```php
<?php

declare(strict_types=1);

namespace Acme\Shop\Mcp;

use Acme\Shop\Elements\Product;
use CraftCms\Cms\Mcp\Elements\BaseElementAdapter;

class ProductAdapter extends BaseElementAdapter
{
    public static function handle(): string
    {
        return 'products';
    }

    public static function elementType(): string
    {
        return Product::class;
    }

    protected function createAttributesSchema(): array
    {
        return [
            ...$this->updateAttributesSchema(),
            'required' => ['sku'],
        ];
    }

    protected function updateAttributesSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'description' => 'Product name.'],
                'sku' => ['type' => 'string', 'description' => 'Stock keeping unit.'],
                'price' => ['type' => 'number', 'minimum' => 0, 'description' => 'Price in the store currency.'],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function criteriaProperties(): array
    {
        return [
            'sku' => ['type' => ['string', 'array'], 'description' => 'SKU or SKUs.'],
        ];
    }
}
```

```php
use Acme\Shop\Mcp\ProductAdapter;
use CraftCms\Cms\Mcp\Elements\ElementAdapterRegistry;

public function boot(ElementAdapterRegistry $adapters): void
{
    $adapters->register(ProductAdapter::class);
}
```

The handle is the `type` clients pass, and it must be unique. `BaseElementAdapter` supplies the rest:

- lookup by ID or UID, and list queries ordered by ID;
- `view`, `save`, and `delete` checks through Laravel's gate, using the element's own authorization;
- populating declared attributes and custom field values, then saving the element the same way the control panel does;
- restoring, validating, and serializing.

If the element type's `hasDrafts()` returns `true`, `BaseElementAdapter` also handles drafts: `elements_get` and `elements_update` load and save saved drafts by their own IDs, updating a draft saves only that draft, and `elements_create` with `asUnpublishedDraft` creates unpublished drafts.

Without `createAttributesSchema()`, `elements_create` reports that the type can't be created. Override other methods for type-specific behavior. For example, `fieldSchemaContextSchema()` and `fieldSchemaElement()` select the field layout of a new element, `duplicateModes()` and `duplicate()` add duplication, and `notes()` adds guidance to the type's description. Implement `ElementAdapter` directly only if the base class doesn't fit.

### Adding configuration types

Plugins add configuration types to `configuration_schema`, `configuration_list`, `configuration_get`, `configuration_create`, `configuration_update`, and `configuration_delete` by registering objects that implement `CraftCms\Cms\Mcp\Configuration\ConfigurationTypeInterface`. A backed enum can implement it for a set of related types, as `CraftCms\Cms\Mcp\Enums\ConfigurationType` does for Craft's own. Register them from the service provider:

```php
use CraftCms\Cms\Mcp\Configuration\ConfigurationTypeRegistry;

public function boot(ConfigurationTypeRegistry $types): void
{
    $types->register(...WidgetConfigurationType::cases());
}
```

Prefix each type's `handle()` with your plugin handle, such as `acme-widgets`.

`capability()` returns a class with `list`, `get`, `create`, `update`, and `delete` methods. Craft calls the method named after the operation and builds the operation's input schema from its parameters:

- `lookupParameters()` names the parameters that identify a record. Clients pass exactly one of them in `identifier`. A `currentHandle` parameter is passed as `handle`.
- `scopeParameters()` names parameters that select where records live, such as `storeId`. Clients pass them in `scope` for every operation.
- The remaining parameters of `create` and `update` are the `attributes`, and those of `delete` are the `options`. If the only remaining parameter is `array $attributes`, the method receives the attributes as that array.

`list` returns the records under `itemsKey()` along with their `count`. `get`, `create`, and `update` return the record under `itemKey()`.

Each record's revision is a hash of `revisionData()`, which returns the record's complete stored configuration. For project config records, return the record's project config. For records stored elsewhere, such as in their own database table, derive it from the item itself when the item holds the complete record. Reads don't hold the type's lock, so reading the record again from storage could pair the item with a newer revision. When a client passes `expectedRevision`, Craft calls `acquireLock()`, reads the record again, and refuses the change if its revision differs. It calls `releaseLock()` afterward, even when the check or the change fails. For project config records, acquire the project config lock in `acquireLock()` and leave it held in `releaseLock()`, as the project config releases it once it saves the change. Records stored elsewhere need a lock that your own services also acquire before saving them, so that the check excludes their writes too.

Before `configuration_delete` deletes a record, it returns the deletion blockers the control panel would show and waits for the client to acknowledge them. Register your record's subject type with `CraftCms\Cms\DeletionBlocker\SubjectTypeRegistry`, add blockers with `CraftCms\Cms\DeletionBlocker\BlockerRegistry`, and return the subject's type and ID from `deletionSubject()`. Return `null` when the record has no blockers.

If a record has field layouts, return their element types from `fieldLayoutElementTypes()`, indexed by the attributes that hold them, such as `['fieldLayout' => Product::class, 'variantFieldLayout' => Variant::class]`. When an update removes fields from one of them, `configuration_update` then warns about conditions that still refer to those fields. The record must include each layout's ID under its attribute, such as `fieldLayout.id`, and `update` must take a parameter for each attribute with the `CraftCms\Cms\Mcp\Schema\FieldLayoutConfig::Schema` schema.

Element deletion blockers that implement `CraftCms\Cms\Element\DeletionBlockers\Contracts\ReplaceableDeletionBlockerInterface` can move their references to another element, as the control panel's "Replace relations" action does. When a client passes `replaceRelationsWith` to `elements_delete`, Craft calls `getReplacementJobs()` before the element is deleted, and dispatches the jobs it returns once it's gone.

### Exposing a custom element type publicly

Registered element types appear under **Public Content → Element Types**. When an administrator approves one, `craft_query` can query it by its `refHandle()`, using the common criteria (`id`, `uid`, `site`, `siteId`, `search`, `status`, `limit`, `offset`, and `orderBy`) plus its custom fields. Entries, assets, and users are controlled by sections, volumes, and user groups instead.

### Hiding capabilities from users

Craft dispatches `CraftCms\Cms\Mcp\Events\DiscoveringCapability` for each tool, resource, and prompt the authenticated or stdio server would expose to the current user, after its own permission and token scope checks. Set `allowed` to `false` to hide one:

```php
use CraftCms\Cms\Mcp\Events\DiscoveringCapability;
use Illuminate\Support\Facades\Event;
use Mcp\Server\Capability\Registry\ToolReference;

Event::listen(DiscoveringCapability::class, function (DiscoveringCapability $event): void {
    if ($event->reference instanceof ToolReference && $event->reference->tool->name === 'reviews_delete' && ! $event->user?->can('deleteReviews')) {
        $event->allowed = false;
    }
});
```

The event can't hide capabilities approved for the public server.

### Changing serialized elements

Tools that return elements serialize them with `ElementSerializer`, which dispatches `CraftCms\Cms\Mcp\Events\ElementSerializing` before returning. Listen for it to add, change, or remove data:

```php
use CraftCms\Cms\Mcp\Events\ElementSerializing;
use Illuminate\Support\Facades\Event;

Event::listen(ElementSerializing::class, function (ElementSerializing $event): void {
    if (! $event->element instanceof Product) {
        return;
    }

    if ($event->public) {
        unset($event->data['costPrice']);

        return;
    }

    $event->data['stock'] = $event->element->getStock();
});
```

`$event->public` is `true` when the public server is serializing. Never add data to public output that unauthenticated clients should not see.

### Describing a custom field's input

Tools such as `elements_create` and `elements_field_schema` describe custom fields with JSON Schema. Craft infers a schema for most field types. Implement `InputSchemaFieldInterface` on a field type to supply its own:

```php
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;

class Rating extends Field implements InputSchemaFieldInterface
{
    public function getInputSchema(): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'maximum' => 5];
    }
}
```

Return the schema for a non-null value. Craft adds `null` for optional fields, and sets `title` and `description` from the field's name and instructions.

### Adding a content model check

The `content_model_audit` tool runs checks registered with `CheckRegistry`. A check implements `CraftCms\Cms\Mcp\ContentModel\Check`:

```php
<?php

declare(strict_types=1);

namespace Acme\Reviews\Mcp;

use Acme\Reviews\Reviews;
use CraftCms\Cms\Mcp\ContentModel\Check;

readonly class EntriesWithoutReviews implements Check
{
    public function __construct(private Reviews $reviews) {}

    public static function id(): string
    {
        return 'acme-entries-without-reviews';
    }

    public function run(int $limit): array
    {
        $findings = $this->reviews->unreviewedEntries();

        return [
            'count' => $findings->count(),
            'findings' => $findings->take($limit)->values()->all(),
        ];
    }
}
```

Register it from the service provider:

```php
use CraftCms\Cms\Mcp\ContentModel\CheckRegistry;

public function boot(CheckRegistry $checks): void
{
    $checks->register(EntriesWithoutReviews::class);
}
```

`count` is the total number of findings. `findings` holds at most `$limit` of them. The check ID must be unique, and clients can pass it to `content_model_audit` to run only that check.

## Testing plugin capabilities

Enable the authenticated server in the test's project config so its routes are registered. Then register the capability class, act as a user with an MCP scope on the `craft-mcp` guard, and post a JSON-RPC message to the authenticated server:

```php
use CraftCms\Cms\Mcp\CapabilityRegistry;
use Laravel\Passport\Passport;

it('lists reviews for an entry', function (): void {
    app(CapabilityRegistry::class)->register(ReviewCapabilities::class);
    Passport::actingAs($user, ['mcp:read'], 'craft-mcp');

    postJson(route('craft.mcp.server'), [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'reviews_list',
            'arguments' => ['entryId' => $entry->id],
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ],
        ],
    ], [
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => 'tools/call',
        'Mcp-Name' => 'reviews_list',
    ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.count', 1);
});
```

Laravel caches a route's controller instance. When a test sends several MCP requests whose available capabilities differ, call `Route::getRoutes()->getByName('craft.mcp.server')->flushController()` between them.

Test the authorization boundary as well as successful calls: a user without the required permission should get error `-32602`, and a user who cannot view a record should get the same error message as for a missing record.
