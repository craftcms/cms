<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\Support\McpCapabilities;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;

/**
 * A plugin capability that still imports the mcp/sdk 0.9 class names.
 */
class LegacyExample
{
    #[McpTool(name: 'legacy_greet')]
    public function greet(string $name): string
    {
        return "Hello, $name!";
    }

    #[McpTool(name: 'legacy_fail')]
    public function fail(): string
    {
        throw new ToolCallException('Legacy tool failed.');
    }
}
