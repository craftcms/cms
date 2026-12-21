<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub;

use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
use CraftCms\Cms\Database\Table;
use Override;

/**
 * Deletes AI assistant conversations.
 *
 * @since 6.0.0
 */
class AgentConversationsScrubber implements ScrubberInterface
{
    #[Override]
    public static function displayName(): string
    {
        return 'AI conversations';
    }

    #[Override]
    public function operations(ScrubContext $context): array
    {
        return $context->hasTable(Table::AGENT_CONVERSATIONS) ? ['Delete all conversations and their messages'] : [];
    }

    #[Override]
    public function scrub(ScrubContext $context): void
    {
        $context->emptyTables(Table::AGENT_CONVERSATION_MESSAGES, Table::AGENT_CONVERSATIONS);
    }
}
