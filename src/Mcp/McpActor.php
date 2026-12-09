<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Mcp\Enums\McpScope;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Http\Request;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Mcp\Exception\ToolCallException;

/**
 * @since 6.0.0
 */
readonly class McpActor
{
    public function __construct(private Request $request) {}

    public function user(): CraftUser
    {
        $user = $this->request->craftUser();

        if (! $user) {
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
     */
    public function hasFullAccess(): bool
    {
        $user = $this->request->user('craft-mcp');
        $token = is_object($user) && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        return ! $token instanceof ScopeAuthorizable || McpScope::Admin->isGrantedTo($token);
    }
}
