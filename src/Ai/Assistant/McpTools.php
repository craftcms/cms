<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ai\Assistant;

use CraftCms\Cms\Activity\ActivityEventRecorder;
use CraftCms\Cms\Mcp\AdminInstructions;
use CraftCms\Cms\Mcp\CapabilityContainer;
use CraftCms\Cms\Mcp\CapabilityDiscovery;
use Illuminate\Support\Facades\Context;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;

/**
 * Craft’s MCP tools, for the AI assistant to call in-process as the current user.
 *
 * Tools are discovered as the stdio MCP server discovers them: the same edition, admin, and permission requirements
 * apply, with no access token to scope them and none of the tools that only work over HTTP. Each tool still checks the
 * user’s permissions for the records it touches. Tools that can change anything ask the user to approve each call, as
 * {@see McpTool} does. Changes are recorded as the AI assistant’s, in their activity.
 *
 * Providers only allow letters, numbers, underscores, and hyphens in tool names. Craft’s tool names already follow that;
 * dots in plugin tool names that don’t are replaced with underscores.
 *
 * @internal
 *
 * @since 6.0.0
 */
class McpTools
{
    /** @var array<string, ToolReference>|null The tools, indexed by their provider names. */
    private ?array $references = null;

    private ?CallToolHandler $handler = null;

    public function __construct(
        private readonly CapabilityDiscovery $discovery,
        private readonly CapabilityContainer $container,
        private readonly AdminInstructions $instructions,
    ) {}

    /**
     * @return list<McpTool>
     */
    public function tools(): array
    {
        $tools = [];

        foreach ($this->references() as $name => $reference) {
            $tools[] = new McpTool($name, $reference->tool, fn (array $arguments): string => $this->call($name, $arguments));
        }

        return $tools;
    }

    /**
     * Returns the admin MCP server’s instructions, without the line about guidance and skills, which the assistant gets in
     * its own instructions.
     */
    public function instructions(): string
    {
        return $this->instructions->get(withGuidance: false);
    }

    /**
     * Calls a tool by its provider name, and returns its result as text for the model.
     *
     * Errors, including invalid arguments and denied permissions, are returned as text too, so the model can correct
     * itself.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function call(string $name, array $arguments): string
    {
        $reference = $this->references()[$name] ?? null;

        if ($reference === null) {
            return "Error: There’s no tool called {$name}.";
        }

        $response = Context::scope(
            fn (): Response|Error => $this->handler()->handle(
                new CallToolRequest($reference->tool->name, $arguments)->withId(1),
                new Session(new InMemorySessionStore),
            ),
            hidden: [ActivityEventRecorder::ContextOrigin => 'AI assistant'],
        );

        if ($response instanceof Error) {
            return "Error: {$response->message}";
        }

        $result = $response->result;
        assert($result instanceof CallToolResult);

        return $result->isError ? 'Error: '.McpTool::resultText($result) : McpTool::resultText($result);
    }

    /**
     * @return array<string, ToolReference>
     */
    private function references(): array
    {
        if ($this->references !== null) {
            return $this->references;
        }

        $this->references = [];
        $discovered = $this->discovery->discoverWithoutToken(dirname(__DIR__, 2).'/Mcp/Capabilities', ['.']);

        foreach ($discovered->getTools() as $reference) {
            // The assistant loads skills with its own tool, but can still manage them. It can’t transfer files, so it
            // has no use for upload sessions or download URLs, and it only gets the text of tool results, so it can’t
            // see the images assets_view returns.
            if (in_array($reference->tool->name, ['skills_list', 'skills_get', 'assets_upload_prepare', 'assets_download_url', 'assets_view'], true)) {
                continue;
            }

            $this->references[str_replace('.', '_', $reference->tool->name)] = $reference;
        }

        ksort($this->references);

        return $this->references;
    }

    private function handler(): CallToolHandler
    {
        if ($this->handler !== null) {
            return $this->handler;
        }

        $registry = new Registry;

        foreach ($this->references() as $reference) {
            $registry->registerTool($reference->tool, $reference->handler);
        }

        return $this->handler = new CallToolHandler($registry, new ReferenceHandler($this->container));
    }
}
