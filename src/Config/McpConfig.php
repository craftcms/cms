<?php

declare(strict_types=1);

namespace CraftCms\Cms\Config;

/**
 * @since 6.0.0
 */
class McpConfig extends BaseConfig
{
    /** @var list<string> */
    public array $middleware = [];

    /**
     * Additional instructions appended to the full admin MCP guidance returned by info_get, which requires control
     * panel access. Use it for longer or internal guidance. See {@see $serverInstructions} for guidance every client
     * receives when it connects.
     */
    public string $instructions = '';

    /**
     * Short site-specific instructions the authenticated and stdio MCP servers send every client when it connects,
     * such as the content language or that new entries should be saved as drafts. The public server doesn’t send them.
     *
     * Every user who can connect receives them, including users without control panel access, so they mustn’t contain
     * anything internal. Keep them short, since they’re sent with every session; some clients truncate connect-time
     * instructions, such as Claude Code at 2,048 characters, including Craft’s own. Put longer or internal guidance in
     * {@see $instructions}.
     */
    public string $serverInstructions = '';

    /** @param list<string> $value */
    public function middleware(array $value): self
    {
        $this->middleware = array_values($value);

        return $this;
    }

    public function instructions(string $value): self
    {
        $this->instructions = $value;

        return $this;
    }

    public function serverInstructions(string $value): self
    {
        $this->serverInstructions = $value;

        return $this;
    }
}
