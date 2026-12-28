<?php

declare(strict_types=1);

use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Support\Facades\Gql as GqlFacade;
use GraphQL\Type\Definition\Argument;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\postJson;

function graphQL(string $query, array $headers = []): TestResponse
{
    return postJson(route('craft.graphql.api'), [
        'query' => $query,
    ], headers: array_merge([
        'Content-Type' => 'application/json',
        'Accept' => 'application/graphql-response+json',
    ], $headers));
}

function gqlDisablePublicToken(): void
{
    $token = GqlFacade::getPublicToken();
    $token->enabled = false;

    GqlFacade::saveToken($token);
}

function gqlActivateFullAccessSchema(?string $name = null): void
{
    app(Gql::class)->flushCaches();

    GqlFacade::setActiveSchema(new GqlSchema([
        'name' => $name ?? 'GraphQL '.bin2hex(random_bytes(4)),
        'scope' => GqlHelper::createFullAccessSchema()->scope,
    ]));
}

/**
 * Returns a GraphQL object type that defines every field with every argument, for traversing queries without
 * building a schema.
 */
function gqlTypeWithAnyField(string $name): ObjectType
{
    return new class(['name' => $name, 'fields' => []]) extends ObjectType
    {
        #[Override]
        public function findField(string $name): FieldDefinition
        {
            return new class(['name' => $name, 'type' => fn (): ObjectType => gqlTypeWithAnyField('AnyField')]) extends FieldDefinition
            {
                #[Override]
                public function getArg(string $name): Argument
                {
                    return new Argument(['name' => $name, 'type' => Type::string()]);
                }
            };
        }
    };
}

/**
 * Returns a GraphQL schema whose types define every field.
 */
function gqlSchemaWithAnyField(): Schema
{
    return new Schema(['typeLoader' => gqlTypeWithAnyField(...)]);
}
