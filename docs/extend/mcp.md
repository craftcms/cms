---
description: Add MCP capabilities, protect your own APIs with OAuth, and offer personal access token scopes.
includesLlmOutput: true
---

# Extending MCP

Plugins and modules can add their own tools, resources, and prompts to Craft’s [MCP servers](../system/mcp.md), adjust how Craft describes content to MCP clients, and protect their own APIs with Craft’s [OAuth server](../system/oauth.md).

Craft’s MCP implementation is built on the official [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk) (`mcp/sdk`).

## Capabilities

MCP capabilities are public methods on a class, identified by the SDK’s `McpTool`, `McpResource`, `McpResourceTemplate`, and `McpPrompt` attributes:

```php
<?php

namespace App\Mcp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Mcp\Attributes\RequiresPermission;
use Mcp\Capability\Attribute\McpTool;

class MyCapabilities
{
    #[McpTool(name: 'my-project.site-name', description: 'Returns the system name.')]
    #[RequiresPermission('accessCp')]
    public function siteName(): string
    {
        return Cms::systemName();
    }
}
```

[Register](registries.md) the capability as your service provider boots:

```php
use CraftCms\Cms\Mcp\CapabilityRegistry;
use App\Mcp\MyCapabilities;

public function boot(CapabilityRegistry $capabilities)
{
    $capabilities->register(MyCapabilities::class);
}
```

Capability names must be globally unique, so plugins should prefix them with their [handle](provider.md) to avoid collisions.

### Access Control

Craft provides method attributes (in the `CraftCms\Cms\Mcp\Attributes` namespace) that control who can discover and call a capability:

| Attribute | Effect |
| --- | --- |
| `RequiresPermission('…')` | The user must have the given [permission](registries.md#permissions). Repeatable. |
| `RequiresAdmin` | The user must be an admin, and the token must have the `mcp:admin` scope. |
| `RequiresAdminChanges` | The user must be an admin, `allowAdminChanges` must be on, and the token must have the `mcp:admin` scope. |
| `RequiresHttp` | Only available via the HTTP servers (omitted from the stdio server). |
| `PublicMcp` | Makes the capability eligible for approval on the [public server](../system/mcp.md#public-server). |

Set `readOnlyHint: true` in a tool’s annotations when it doesn’t change anything.
Tools without it require the `mcp:write` scope.

```php
#[McpTool(
    name: 'my-plugin:works-in-progress',
    description: 'Lists the authorized user’s current drafts, ordered by the date they were last edited (newest first).',
    annotations: new ToolAnnotations(readOnlyHint: true),
)]
public function listDrafts(
    #[Schema(description: 'Optionally scope the request by a section.')]
    ?string $section = null,
): array {
    // ...
}
```

::: warning
Approving a `PublicMcp` capability doesn’t automatically restrict it to the content approved under <Journey path="Settings, MCP, Public" />.
Your public capabilities must enforce their own restrictions.
:::

To hide a capability from the current user on the authenticated and `stdio` servers, listen to `CraftCms\Cms\Mcp\Events\DiscoveringCapability` and set `$event->allowed` to `false`.
The event only fires for capabilities that have passed Craft’s permission and scope checks.
Public capabilities cannot be hidden in this way.

## Content

### Custom Fields

Field types can describe the values they accept by implementing `CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface`, which requires a `getInputSchema()` method that returns a JSON schema.
MCP clients use this to write valid values to your field:

```php
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;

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

Listen to `CraftCms\Cms\Mcp\Events\ElementSerializing` to change the data returned for an element:

```php
use CraftCms\Cms\Mcp\Events\ElementSerializing;
use CraftCms\Cms\Mcp\Serializers\ElementSerializer;
use MyOrg\MyPlugin\Ranking\Scorer;

Event::listen(function (ElementSerializing $event, Scorer $scorer) {
    // Don’t reveal scores to the public servers:
    if ($event->public) {
        return;
    }

    // Add a key to the returned data:
    $event->data['myPluginScore'] = $scorer->score($event->element);
});
```

### Element Adapters

Element types are exposed to the `elements.*` tools by _adapters_ implementing `CraftCms\Cms\Mcp\Elements\ElementAdapter` or extending `CraftCms\Cms\Mcp\Elements\BaseElementAdapter`.
Register one with the adapter registry:

```php
use CraftCms\Cms\Mcp\Elements\ElementAdapterRegistry;

public function boot(ElementAdapterRegistry $adapters): void {
    $adapters->register(MyElementAdapter::class);
}
```

### Content Model Checks

MCP clients can run checks that audit the content model.
Add your own by implementing `CraftCms\Cms\Mcp\ContentModel\Check` or extending `CraftCms\Cms\Mcp\ContentModel\Checks\BaseCheck`, then registering it:

```php
use App\Mcp\Checks\EmptyFieldLayouts;
use CraftCms\Cms\Mcp\ContentModel\CheckRegistry;

public function boot(CheckRegistry $checks): void {
    $checks->register(EmptyFieldLayouts::class);
}
```

Checks require an `id()` and a `findings()` method.

```php
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Mcp\ContentModel\Checks\BaseCheck;
use Illuminate\Support\Collection;

class EmptyFieldLayouts extends BaseCheck
{
    public function __construct(
        Fields $fields,
    ) {}

    public function id(): string
    {
        return 'empty-field-layouts';
    }

    public function findings(): Collection
    {
        // Iterate over field layouts, check for non-mandatory fields, ...
        return $this->fields->getAllLayouts()
            ->filter(/* ... */)
            ->select(['type', 'id']);
    }
}
```

You may instead define a `run()` method directly if the “findings” require additional instructions for the agent to act on:

```php
public function run(int $limit): array
{
    // Call ->findings(), or generate them in-line...

    return [
        'count' => $findings->count(),
        // Pack into a plain array:
        'findings' => $findings->take($limit)->values()->all(),
        'note' => 'An empty field layout is not necessarily a sign of misuse! Inspect a single field layout with the `layout:get` capability.',
    ]
}
```

## Instructions

Craft sends MCP clients instructions about how to work with the project.
Plugins can add their own guidance by appending strings to the `instructions` array on two events:

- `CraftCms\Cms\Mcp\Events\CollectingAdminInstructions` adds to the full instructions returned by the `info_get` tool.
- `CraftCms\Cms\Mcp\Events\CollectingServerInstructions` adds to the short instructions the authenticated and stdio servers send _every_ client when it connects. Authenticated sessions shouldn’t assume that the user has control panel access.

```php
use CraftCms\Cms\Mcp\Events\CollectingAdminInstructions;

Event::listen(function (CollectingAdminInstructions $event): void {
    $event->instructions[] = 'Use reviews_list before changing a product.';
});
```
