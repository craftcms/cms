<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\gql\ArgumentsOnDefinedFields;
use craft\test\TestCase;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\UnionType;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\FieldsOnCorrectType;

/**
 * Tests which arguments the `ArgumentsOnDefinedFields` validation rule refuses.
 */
class ArgumentsOnDefinedFieldsTest extends TestCase
{
    /**
     * @param string[] $refused The names of the fields whose arguments are refused, in the order they’re selected
     */
    #[DataProvider('queryProvider')]
    public function testRefusesArgumentsGraphQlCantValidate(string $query, array $refused): void
    {
        $errors = DocumentValidator::validate(self::_schema(), Parser::parse($query), [new ArgumentsOnDefinedFields()]);

        $fields = [];
        foreach ($errors as $error) {
            $node = $error->getNodes()[0] ?? null;
            self::assertInstanceOf(FieldNode::class, $node);
            self::assertStringContainsString('can’t have arguments', $error->getMessage());
            $fields[] = $node->name->value;
        }

        self::assertSame($refused, $fields);
    }

    public static function queryProvider(): array
    {
        return [
            // Only `Article` defines `related`, and only `Asset` defines `url`
            'a field the interface defines' => [
                '{ entries(section: "a") { _count(field: "related") } }',
                [],
            ],
            'a field the interface doesn’t define' => [
                '{ entries { related(limit: 1) { id } } }',
                ['related'],
            ],
            'a field the interface doesn’t define, without arguments' => [
                '{ entries { related { id } } }',
                [],
            ],
            'each selection of the field' => [
                '{ entries { a: related(limit: 1) { id } b: related(limit: 2) { id } } }',
                ['related', 'related'],
            ],
            'within a fragment on a type that defines the field' => [
                '{ entries { ... on Article { related(limit: 1) { id } } } }',
                [],
            ],
            'a named fragment on an interface' => [
                '{ entries { ...fields } } fragment fields on EntryInterface { related(limit: 1) { id } }',
                ['related'],
            ],
            // GraphQL doesn’t know the type of a field that isn’t defined, so it can’t validate the fields within it
            'fields within a field the interface doesn’t define' => [
                '{ entries { related { prev(a: 1) { id } title(b: 2) } } }',
                ['prev', 'title'],
            ],
            'within a fragment that doesn’t name a type' => [
                '{ entries { related { ... { title(a: 1) } } } }',
                ['title'],
            ],
            'within a fragment in a field the interface doesn’t define' => [
                '{ entries { related { ... on Article { related(limit: 1) { id } } } } }',
                [],
            ],
            'within a field the interface defines' => [
                '{ entries { prev { related(limit: 1) { id } } } }',
                ['related'],
            ],
            'fields on a union' => [
                '{ search { related(limit: 1) { id } url(width: 1) __typename } }',
                ['related', 'url'],
            ],
            'within a fragment on one of a union’s types' => [
                '{ search { ... on Asset { url(width: 1) } } }',
                [],
            ],
            // GraphQL never resolves these, so they’re left for the condition builder to ignore
            'a field an object type doesn’t define, and the fields within it' => [
                '{ entries { ... on Article { nope(a: 1) { deeper(b: 2) ... on Article { nope(c: 3) } } } } }',
                [],
            ],
            'a named fragment on an object type' => [
                '{ entries { ...fields } } fragment fields on Article { related(limit: 1) { id } nope(a: 1) }',
                [],
            ],
            'a query the schema doesn’t define' => [
                '{ assets(limit: 1) { url(width: 1) } }',
                [],
            ],
            'a mutation the schema doesn’t define' => [
                'mutation { save(title: "a") { id } }',
                [],
            ],
            'after a field an object type doesn’t define' => [
                '{ assets(limit: 1) { id } entries { related(limit: 1) { id } } }',
                ['related'],
            ],
            'in a later operation' => [
                'query A { assets(limit: 1) { url(width: 1) } } query B { entries { related(limit: 1) { id } } }',
                ['related'],
            ],
            'introspection fields' => [
                '{ __type(name: "Article") { name } entries { __typename } }',
                [],
            ],
        ];
    }

    /**
     * Tests that the rule is only used when `FieldsOnCorrectType`, which refuses the fields themselves, isn’t.
     */
    public function testRuleIsUsedWithoutFieldsOnCorrectType(): void
    {
        $ruleClasses = fn (bool $debug): array => array_map(
            fn (object $rule): string => $rule::class,
            Craft::$app->getGql()->getValidationRules($debug),
        );

        self::assertContains(ArgumentsOnDefinedFields::class, $ruleClasses(false));
        self::assertNotContains(FieldsOnCorrectType::class, $ruleClasses(false));

        self::assertNotContains(ArgumentsOnDefinedFields::class, $ruleClasses(true));
        self::assertContains(FieldsOnCorrectType::class, $ruleClasses(true));
    }

    private static function _schema(): Schema
    {
        $entryInterface = new InterfaceType([
            'name' => 'EntryInterface',
            'fields' => function () use (&$entryInterface): array {
                return [
                    'id' => Type::int(),
                    'title' => Type::string(),
                    'prev' => $entryInterface,
                    '_count' => ['type' => Type::int(), 'args' => ['field' => Type::string()]],
                ];
            },
        ]);

        $article = new ObjectType([
            'name' => 'Article',
            'interfaces' => [$entryInterface],
            'fields' => function () use (&$entryInterface): array {
                return [
                    'id' => Type::int(),
                    'title' => Type::string(),
                    'prev' => $entryInterface,
                    '_count' => ['type' => Type::int(), 'args' => ['field' => Type::string()]],
                    'related' => ['type' => Type::listOf($entryInterface), 'args' => ['limit' => Type::int()]],
                ];
            },
        ]);

        $asset = new ObjectType([
            'name' => 'Asset',
            'fields' => [
                'id' => Type::int(),
                'url' => ['type' => Type::string(), 'args' => ['width' => Type::int()]],
            ],
        ]);

        return new Schema([
            'query' => new ObjectType([
                'name' => 'Query',
                'fields' => [
                    'entries' => ['type' => Type::listOf($entryInterface), 'args' => ['section' => Type::string()]],
                    'search' => Type::listOf(new UnionType(['name' => 'SearchResult', 'types' => [$article, $asset]])),
                ],
            ]),
            'mutation' => new ObjectType(['name' => 'Mutation', 'fields' => ['ping' => Type::string()]]),
            'types' => [$article, $asset],
        ]);
    }
}
