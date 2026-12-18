<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use CraftCms\Cms\Database\Sanitize\Contracts\SanitizerInterface;
use CraftCms\Cms\Database\Table;
use Override;

/**
 * Deletes AI assistant conversations.
 *
 * @since 6.0.0
 */
class AgentConversationsSanitizer implements SanitizerInterface
{
    #[Override]
    public static function displayName(): string
    {
        return 'AI conversations';
    }

    #[Override]
    public function operations(SanitizeContext $context): array
    {
        return $context->hasTable(Table::AGENT_CONVERSATIONS) ? ['Delete all conversations and their messages'] : [];
    }

    #[Override]
    public function sanitize(SanitizeContext $context): void
    {
        $context->emptyTables(Table::AGENT_CONVERSATION_MESSAGES, Table::AGENT_CONVERSATIONS);
    }
}
