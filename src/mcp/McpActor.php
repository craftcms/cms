<?php

namespace craft\mcp;

use Craft;
use craft\elements\User;
use craft\services\Mcp as McpService;
use Mcp\Server\Exception\ToolCallException;

class McpActor
{
    public function user(): User
    {
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user instanceof User) {
            throw new ToolCallException('Authentication is required.');
        }

        return $user;
    }

    /**
     * Whether the access token that authenticated the request, if any, grants admin-only actions.
     *
     * Requests without a token, such as over stdio, have full access. An admin who authorized a client without full
     * access doesn’t pass their admin-only abilities on to it, such as setting any user attribute or assigning any
     * permission.
     *
     * @since 5.12.6
     */
    public function hasFullAccess(): bool
    {
        $scopes = Craft::$app->get('mcp')->tokenScopes;

        return $scopes === null || in_array(McpService::SCOPE_ADMIN, $scopes, true);
    }
}
