<?php

declare(strict_types=1);

use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Support\Facades\Gql as GqlFacade;
use GraphQL\Language\AST\ArgumentNode;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\Visitor;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Schema;
use GraphQL\Utils\AST;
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
 * Returns a GraphQL object type that defines every field, for traversing queries without building a schema.
 *
 * Its fields define the arguments that the document gives to any field or directive, and take any value for them.
 */
function gqlTypeWithAnyField(string $name, ?DocumentNode $document = null): ObjectType
{
    return gqlTypeWithAnyFieldAndArguments($name, $document ? gqlArgumentsOfAnyValue($document) : []);
}

/**
 * Returns a GraphQL schema whose types define every field, with the arguments that the document gives to any field or
 * directive.
 */
function gqlSchemaWithAnyField(?DocumentNode $document = null): Schema
{
    $arguments = $document ? gqlArgumentsOfAnyValue($document) : [];

    return new Schema(['typeLoader' => fn (string $name): ObjectType => gqlTypeWithAnyFieldAndArguments($name, $arguments)]);
}

/**
 * Returns definitions for the arguments that a document gives to any field or directive, in the order it first gives
 * them, with a type that takes any value.
 *
 * @return array<string, array{type: ScalarType}>
 */
function gqlArgumentsOfAnyValue(DocumentNode $document): array
{
    $type = new CustomScalarType([
        'name' => 'AnyValue',
        'parseLiteral' => fn (Node $valueNode, ?array $variables = null): mixed => AST::valueFromASTUntyped($valueNode, $variables),
    ]);
    $arguments = [];

    Visitor::visit($document, [
        NodeKind::ARGUMENT => function (ArgumentNode $argument) use (&$arguments, $type): void {
            $arguments[$argument->name->value] ??= ['type' => $type];
        },
    ]);

    return $arguments;
}

/**
 * Returns a GraphQL object type that defines every field, each with the given arguments.
 *
 * @param  array<string, array{type: ScalarType}>  $arguments
 */
function gqlTypeWithAnyFieldAndArguments(string $name, array $arguments): ObjectType
{
    return new class(['name' => $name, 'fields' => []], $arguments) extends ObjectType
    {
        /** @param array<string, array{type: ScalarType}> $anyFieldArguments */
        public function __construct(array $config, private array $anyFieldArguments)
        {
            parent::__construct($config);
        }

        #[Override]
        public function findField(string $name): FieldDefinition
        {
            return new FieldDefinition([
                'name' => $name,
                'type' => fn (): ObjectType => gqlTypeWithAnyFieldAndArguments('AnyField', $this->anyFieldArguments),
                'args' => $this->anyFieldArguments,
            ]);
        }
    };
}
