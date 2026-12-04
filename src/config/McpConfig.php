<?php

namespace craft\config;

/** MCP transport configuration. @since 5.12.0 */
class McpConfig extends BaseConfig
{
    /**
     * Site-specific guidance appended to the instructions returned by the `info_get` MCP tool, which requires control
     * panel access. Use it for longer or internal guidance. See [[serverInstructions]] for guidance every client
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
     * [[instructions]].
     *
     * @since 5.13.0
     */
    public string $serverInstructions = '';
    /** Yii action filter definitions applied to authenticated MCP requests. */
    public array $filters = [];

    public function instructions(string $value): self
    {
        $this->instructions = $value;
        return $this;
    }

    /** @since 5.13.0 */
    public function serverInstructions(string $value): self
    {
        $this->serverInstructions = $value;
        return $this;
    }

    public function filters(array $value): self
    {
        $this->filters = $value;
        return $this;
    }
}
