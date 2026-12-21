<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Gql\Data\GqlToken;
use Illuminate\Database\Query\Builder;
use Override;

/**
 * Removes sessions, sign-in methods, and tokens, and replaces API and OAuth client secrets.
 *
 * @since 6.0.0
 */
class AuthDataScrubber implements ScrubberInterface
{
    private const array TABLES = [
        Table::SESSIONS,
        Table::PASSWORD_RESET_TOKENS,
        Table::AUTHENTICATOR,
        Table::RECOVERYCODES,
        Table::WEBAUTHN,
        Table::SSO_IDENTITIES,
        Table::ROUTETOKENS,
        Table::OAUTH_REFRESH_TOKENS,
        Table::OAUTH_ACCESS_TOKENS,
        Table::OAUTH_AUTH_CODES,
        Table::OAUTH_DEVICE_CODES,
    ];

    #[Override]
    public static function displayName(): string
    {
        return 'Sign-in data';
    }

    #[Override]
    public function operations(ScrubContext $context): array
    {
        $operations = [];

        if ($tables = $context->existingTables(...$this->tables())) {
            $operations[] = 'Empty '.implode(', ', $tables);
        }

        if ($context->hasTable(Table::GQLTOKENS)) {
            $operations[] = 'Replace GraphQL access tokens, except the public token';
        }

        if ($context->hasTable(Table::OAUTH_CLIENTS)) {
            $operations[] = 'Replace OAuth client secrets';
        }

        return $operations;
    }

    /**
     * Returns the tables to empty, including the password broker's reset token table when it's a custom one.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        $broker = Cms::config()->security->getAuthPasswordBroker();
        $resetTable = config("auth.passwords.$broker.table");

        return array_values(array_unique([
            ...self::TABLES,
            ...(is_string($resetTable) ? [$resetTable] : []),
        ]));
    }

    #[Override]
    public function scrub(ScrubContext $context): void
    {
        $context->emptyTables(...$this->tables());
        // The public token isn’t a secret, and Craft finds it by its access token.
        $context->replaceValues(Table::GQLTOKENS, [
            'accessToken' => $context->withId($context->randomToken),
        ], fn (Builder $query) => $query->where('accessToken', '!=', GqlToken::PUBLIC_TOKEN));
        $context->replaceValues(Table::OAUTH_CLIENTS, [
            'secret' => $context->unknownPasswordHash,
        ]);
    }
}
