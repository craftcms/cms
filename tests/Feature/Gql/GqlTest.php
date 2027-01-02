<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Data\GqlToken;
use CraftCms\Cms\Gql\Events\ExecutedGqlQuery;
use CraftCms\Cms\Gql\Events\GqlQueryExecuting;
use CraftCms\Cms\Gql\Events\GqlSchemaComponentsResolving;
use CraftCms\Cms\Gql\Events\GqlValidationRulesResolving;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlDirectives;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\GqlMutations;
use CraftCms\Cms\Gql\GqlQueries;
use CraftCms\Cms\Gql\GqlTypes;
use CraftCms\Cms\Gql\Interfaces\Elements\User as UserInterface;
use CraftCms\Cms\Gql\Mutations\Mutation as BaseMutation;
use CraftCms\Cms\Gql\Queries\Query as BaseQuery;
use CraftCms\Cms\Gql\TypeLoader;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Tests\TestClasses\Gql\MockDirective;
use CraftCms\Cms\Tests\TestClasses\Gql\MockType;
use CraftCms\Cms\User\Elements\User;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\travelTo;

beforeEach(function (): void {
    app(Gql::class)->flushCaches();
    app(Gql::class)->setActiveSchema(new GqlSchema);
    Cms::config()->gql->enableCaching = false;
});

it('creates a schema definition', function (): void {
    expect(app(Gql::class)->getSchemaDef())->toBeInstanceOf(Schema::class);
});

it('throws when no active schema is set', function (): void {
    app(Gql::class)->setActiveSchema();

    app(Gql::class)->getActiveSchema();
})->throws(GqlException::class, 'No schema is active.');

it('uses registered query providers', function (): void {
    app(GqlQueries::class)->register(MockQuery::class);

    $queries = app(Gql::class)->getSchemaDef()->getQueryType()->getFields();

    expect($queries)->toHaveKey('mockQuery');
});

it('uses registered mutation providers', function (): void {
    app(GqlMutations::class)->register(MockMutation::class);

    $mutations = app(Gql::class)->getSchemaDef()->getMutationType()->getFields();

    expect($mutations)->toHaveKey('mockMutation');
});

it('uses currently registered directives', function (): void {
    $registry = app(GqlDirectives::class);
    $registry->register(MockDirective::class);

    $gql = app(Gql::class);
    $schema = $gql->getSchemaDef(new GqlSchema);

    expect($schema->getDirective(MockDirective::name()))->not()->toBeNull();

    $registry->remove(MockDirective::class);
    $gql->flushCaches();

    $schema = $gql->getSchemaDef(new GqlSchema([
        'scope' => ['directive:parseRefs', 'directive:transform'],
    ]));

    expect($schema->getDirective(MockDirective::name()))->toBeNull()
        ->and($schema->getDirective('parseRefs'))->not->toBeNull()
        ->and($schema->getDirective('transform'))->not->toBeNull();
});

it('coerces custom scalar directive arguments', function (): void {
    $registry = app(GqlDirectives::class);
    $registry->register(MockDirective::class);
    app(GqlQueries::class)->register(MockQuery::class);

    $gql = app(Gql::class);
    $result = $gql->executeQuery(new GqlSchema, '{ mockQuery @mockDirective(prefix: "custom") }');

    $registry->remove(MockDirective::class);

    expect($result)->toBe(['data' => ['mockQuery' => 'mockmocked']]);
});

it('uses registered types', function (): void {
    app(GqlTypes::class)->register(MockType::class);

    MockType::getType();

    $schema = app(Gql::class)->getSchemaDef();

    expect($schema->getType(MockType::getName()))->not->toBeNull();
});

it('dispatches schema component registration events', function (): void {
    Event::listen(GqlSchemaComponentsResolving::class, function (GqlSchemaComponentsResolving $event): void {
        $event->queries['Custom'] = [
            'custom.permission:read' => ['label' => 'Query custom data'],
        ];
    });

    $components = app(Gql::class)->getAllSchemaComponents();

    expect($components['queries'])->toHaveKey('Custom');
});

it('dispatches validation rule events', function (): void {
    Event::listen(GqlValidationRulesResolving::class, function (GqlValidationRulesResolving $event): void {
        $event->validationRules = [];
    });

    expect(app(Gql::class)->getValidationRules())->toBe([]);
});

it('validates schemas when a registered field definition is invalid', function (): void {
    app(GqlQueries::class)->register(InvalidMockQuery::class);

    app(Gql::class)->getSchemaDef(null, true);
})->throws(GqlException::class);

it('executes a query through the new service', function (): void {
    $schema = app(Gql::class)->getPublicSchema();

    expect(app(Gql::class)->executeQuery($schema, '{ping}'))
        ->toBe(['data' => ['ping' => 'pong']]);
});

it('stops collecting dependencies when GraphQL validation setup throws', function (): void {
    $gql = app(Gql::class);
    $schema = $gql->getPublicSchema();
    Event::listen(GqlValidationRulesResolving::class, fn () => throw new RuntimeException('Invalid rules'));

    expect(fn () => $gql->executeQuery($schema, '{ping}'))->toThrow(RuntimeException::class, 'Invalid rules')
        ->and(app(CacheDependencyCollector::class)->isCollecting())->toBeFalse();
});

it('shows resolver error details only when debug mode is enabled', function (): void {
    Cms::config()->devMode = false;
    app(GqlQueries::class)->register(ThrowingMockQuery::class);
    $firstError = fn (bool $debug) => app(Gql::class)->executeQuery(
        app(Gql::class)->getPublicSchema(),
        '{throwingQuery}',
        debugMode: $debug,
    )['errors'][0];

    config()->set('app.debug', true);
    expect($firstError(true))->toHaveKey('extensions.debugMessage', 'Internal resolver failure');

    config()->set('app.debug', false);
    expect($firstError(false))
        ->toHaveKey('message', 'Something went wrong when processing the GraphQL query.')
        ->not->toHaveKey('extensions.debugMessage');
});

it('allows pre-execution listeners to short-circuit query execution', function (): void {
    $schema = app(Gql::class)->getPublicSchema();

    Event::listen(GqlQueryExecuting::class, function (GqlQueryExecuting $event): void {
        $event->result = ['data' => 'override'];
    });

    expect(app(Gql::class)->executeQuery($schema, '{ping}'))->toBe(['data' => 'override']);
});

it('allows post-execution listeners to replace the result', function (): void {
    $schema = app(Gql::class)->getPublicSchema();

    Event::listen(ExecutedGqlQuery::class, function (ExecutedGqlQuery $event): void {
        $event->result = ['data' => 'different override'];
    });

    expect(app(Gql::class)->executeQuery($schema, '{ping}'))->toBe(['data' => 'different override']);
});

it('rejects cached introspection queries after introspection is disabled', function (): void {
    Cms::config()->gql->enableCaching = true;
    $gql = app(Gql::class);
    $schema = $gql->getPublicSchema();
    $query = '{ __schema { queryType { name } } }';

    $result = $gql->executeQuery($schema, $query);
    expect($result['data']['__schema']['queryType']['name'])->toBe('Query');

    Cms::config()->gql->enableIntrospection = false;
    $result = $gql->executeQuery($schema, $query);
    expect($result)->not->toHaveKey('data')
        ->and($result['errors'][0]['message'])->toContain('introspection is not allowed');
});

it('fills the cache when querying through the new service', function (): void {
    Cms::config()->gql->enableCaching = true;

    $gql = app(Gql::class);
    $schema = $gql->getPublicSchema();

    $cacheKeyMethod = new ReflectionMethod(Gql::class, '_getCacheKey');
    $cacheKey = $cacheKeyMethod->invoke($gql, $schema, '{ping}', null, null, null);

    expect($cacheKey)->not->toBeNull()
        ->and($gql->getCachedResult($cacheKey))->toBeNull();

    startCacheCollection();
    $result = $gql->executeQuery($schema, '{ping}');
    [$dependency] = stopCacheCollection();
    expect($dependency?->tags)->toContain(Gql::CACHE_TAG);

    $gql->setActiveSchema(new GqlSchema);
    expect($gql->getCachedResult($cacheKey))->toBe($result);

    $gql->flushCaches();
    expect($gql->getCachedResult($cacheKey))->toBeNull();
});

it('invalidates cached queries by tags added through the legacy collection guard', function (): void {
    Cms::config()->gql->enableCaching = true;
    $gql = app(Gql::class);
    $schema = $gql->getPublicSchema();
    $executions = 0;
    Event::listen(GqlValidationRulesResolving::class, function () use (&$executions): void {
        $executions++;
        if (ElementCaches::isCollectingCacheInfo()) {
            ElementCaches::collectCacheTags(['plugin:ping']);
        }
    });

    $gql->executeQuery($schema, '{ping}');
    $gql->executeQuery($schema, '{ping}');
    expect($executions)->toBe(1);

    app(CacheInvalidator::class)->invalidateTags('plugin:ping');
    $gql->executeQuery($schema, '{ping}');
    expect($executions)->toBe(2);
});

it('does not create cache keys for mutations', function (string $query, ?string $operationName): void {
    Cms::config()->gql->enableCaching = true;

    $gql = app(Gql::class);
    $schema = $gql->getPublicSchema();

    $cacheKeyMethod = new ReflectionMethod(Gql::class, '_getCacheKey');

    expect($cacheKeyMethod->invoke($gql, $schema, $query, null, null, $operationName))->toBeNull();
})->with([
    'comment-prefixed mutation' => ["# comment\nmutation { bogus }", null],
    'fragment-prefixed mutation' => ['fragment PingFields on Query { ping } mutation { bogus }', null],
    'named mutation after a query' => ['query Read { ping } mutation Write { bogus }', 'Write'],
]);

it('does not cache results for session schemas', function (): void {
    Cms::config()->gql->enableCaching = true;
    $gql = app(Gql::class);
    $schema = clone $gql->getPublicSchema();
    $schema->session = true;
    $executions = 0;
    Event::listen(GqlValidationRulesResolving::class, function () use (&$executions): void {
        $executions++;
    });

    $gql->executeQuery($schema, '{ping}');
    $gql->executeQuery($schema, '{ping}');
    expect($executions)->toBe(2);

    $schema->session = false;
    $gql->executeQuery($schema, '{ping}');
    $gql->executeQuery($schema, '{ping}');
    expect($executions)->toBe(3);
});

it('flushes graphql registries and loaders', function (): void {
    UserInterface::getType();
    $typeName = User::GQL_TYPE_NAME;

    expect(GqlEntityRegistry::getEntity($typeName))->not->toBeFalse()
        ->and(TypeLoader::loadType($typeName))->toBeInstanceOf(ObjectType::class);

    app(Gql::class)->flushCaches();

    expect(GqlEntityRegistry::getEntity($typeName))->toBeFalse()
        ->and(fn () => TypeLoader::loadType($typeName))->toThrow(GqlException::class);
});

it('changes schema definitions when token scope changes', function (bool $newScope): void {
    $gql = app(Gql::class);
    $schema = new GqlSchema;
    app(GqlQueries::class)->register(MockQuery::class);

    foreach ([true, false, true] as $allowUsers) {
        if ($newScope) {
            app()->forgetInstance(Gql::class);
            $gql = app(Gql::class);
        }
        $schema->scope = $allowUsers ? ['usergroups.everyone:read'] : [];
        $query = $gql->getSchemaDef($schema)->getQueryType();

        expect($query->hasField('users'))->toBe($allowUsers)
            ->and($query->hasField('mockQuery'))->toBeTrue();
    }
})->with(['same service' => false, 'new scoped service' => true]);

it('resets cached field arguments when the active schema changes', function (): void {
    $gql = app(Gql::class);
    $layout = new FieldLayout(['type' => User::class]);
    $layout->setGeneratedFields([['handle' => 'oldField']]);
    expect($gql->getFieldLayoutArguments($layout))->toHaveKey('oldField');

    $layout->setGeneratedFields([['handle' => 'newField']]);
    $gql->setActiveSchema(new GqlSchema);

    expect($gql->getFieldLayoutArguments($layout))->toHaveKey('newField')->not->toHaveKey('oldField');
});

it('generates the expected permission list through the new service', function (): void {
    $typeA = new EntryType([
        'id' => 1,
        'uid' => 'entryTypeUid',
        'name' => 'Test entry type',
    ]);
    $typeB = new EntryType([
        'id' => 2,
        'uid' => 'otherEntryTypeUid',
        'name' => 'Other test entry type',
    ]);

    $sectionA = new Section([
        'id' => 1,
        'uid' => 'sectionUid',
        'name' => 'Test section',
        'type' => SectionType::Channel,
        'entryTypes' => [$typeA],
    ]);
    $sectionB = new Section([
        'id' => 2,
        'uid' => 'otherSectionUid',
        'name' => 'Other test section',
        'type' => SectionType::Single,
        'entryTypes' => [$typeB],
    ]);

    Sections::partialMock()
        ->shouldReceive('getAllSections')
        ->andReturn(collect([$sectionA, $sectionB]));

    Volumes::partialMock()
        ->shouldReceive('getAllVolumes')
        ->andReturn(collect([
            new Volume([
                'id' => 1,
                'name' => 'Test volume',
                'uid' => 'volumeUid',
            ]),
        ]));

    $edition = Edition::get();
    Edition::set(Edition::Pro);

    try {
        $components = app(Gql::class)->getAllSchemaComponents();

        expect($components)
            ->toHaveKeys(['queries', 'mutations'])
            ->and($components['queries']['Entries'] ?? [])->not->toBeEmpty()
            ->and($components['queries']['Assets'] ?? [])->not->toBeEmpty()
            ->and($components['queries']['Users'] ?? [])->not->toBeEmpty()
            ->and($components['mutations']['Entries'] ?? [])->not->toBeEmpty()
            ->and($components['mutations']['Assets'] ?? [])->not->toBeEmpty();
    } finally {
        Edition::set($edition);
    }
});

it('invalidates cached results when schemas change', function (): void {
    $gql = app(Gql::class);
    $gql->invalidateCaches();

    $cacheKey = 'testKey';
    $cacheValue = ['testValue'];
    $gql->setCachedResult($cacheKey, $cacheValue);

    $schema = new GqlSchema([
        'name' => Str::random(15),
        'scope' => [],
    ]);

    expect($gql->getCachedResult($cacheKey))->toBe($cacheValue);

    $gql->saveSchema($schema);

    expect($gql->getCachedResult($cacheKey))->toBeNull();

    $gql->deleteSchemaById($schema->id);
});

it('preserves cache dependencies when a result is served from cache', function (): void {
    $this->freezeSecond();
    $gql = app(Gql::class);
    $cacheKey = 'testCachedResultCollectsTags';
    $cacheValue = ['testValue'];

    $gql->setCachedResult($cacheKey, $cacheValue, new TagDependency(['testTag']), 60);

    $this->travel(17)->seconds();
    startCacheCollection();
    $cachedResult = $gql->getCachedResult($cacheKey);
    /** @var TagDependency $dependency */
    [$dependency, $duration] = stopCacheCollection();

    expect($cachedResult)->toBe($cacheValue)
        ->and($dependency)->toBeInstanceOf(TagDependency::class)
        ->and($dependency->tags)->toContain('testTag')
        ->and($dependency->tags)->toContain(Gql::CACHE_TAG)
        ->and($duration)->toBe(43);
});

it('keeps an expired GraphQL dependency from extending the enclosing cache lifetime', function (): void {
    $this->freezeSecond();
    $expiry = now()->subSecond();
    DependencyCache::put('expired-dependency', [
        'result' => ['data' => 'cached'],
        'tags' => ['article'],
        'expiryTimestamp' => $expiry->getTimestamp(),
    ], null, new TagDependency(['article']));

    $dependencies = app(CacheDependencyCollector::class)->start();
    app(Gql::class)->getCachedResult('expired-dependency');
    app(CacheDependencyCollector::class)->stop($dependencies);

    expect($dependencies->getTags())->toBe(['article'])
        ->and($dependencies->getExpiryDate()?->getTimestamp())->toBe($expiry->getTimestamp());
});

it('supports token operations through the new service', function (): void {
    $gql = app(Gql::class);

    DB::table(Table::GQLTOKENS)->truncate();

    $token = new GqlToken([
        'name' => Str::random(15),
        'accessToken' => Str::random(),
        'enabled' => true,
    ]);

    expect($gql->saveToken($token))->toBeTrue()
        ->and($gql->getTokenById($token->id)?->uid)->toBe($token->uid)
        ->and($gql->getTokenByUid($token->uid)->id)->toBe($token->id)
        ->and($gql->getTokenByAccessToken($token->accessToken)->id)->toBe($token->id)
        ->and($gql->getTokenByName($token->name)?->id)->toBe($token->id)
        ->and($gql->getTokens())->not->toBeEmpty()
        ->and($gql->getPublicToken()?->accessToken)->toBe(GqlToken::PUBLIC_TOKEN);

    $gql->deleteTokenById($token->id);

    expect($gql->getTokenById($token->id))->toBeNull();
});

it('saves, queries, and deletes schemas through the new service', function (): void {
    $gql = app(Gql::class);
    $gql->invalidateCaches();

    $schemaUid = Str::uuid()->toString();
    $schema = new GqlSchema([
        'name' => Str::random(15),
        'scope' => [],
        'uid' => $schemaUid,
    ]);

    expect($gql->saveSchema($schema))->toBeTrue();

    $schemaId = DB::table(Table::GQLSCHEMAS)->idByUid($schemaUid);

    expect($gql->getSchemaById($schemaId)?->uid)->toBe($schemaUid)
        ->and($gql->getSchemaByUid($schemaUid)?->id)->toBe($schemaId)
        ->and($gql->getSchemas())->not->toBeEmpty()
        ->and($gql->deleteSchemaById($schemaId))->toBeTrue()
        ->and($gql->getSchemaById($schemaId))->toBeNull();
});

class MockQuery extends BaseQuery
{
    public static function getQueries(bool $checkToken = true): array
    {
        return [
            'mockQuery' => [
                'type' => Type::string(),
                'args' => [],
                'resolve' => static fn ($source, $arguments, $context, $resolveInfo) => GqlHelper::applyDirectives($source, $resolveInfo, 'mocked'),
            ],
        ];
    }
}

class InvalidMockQuery extends BaseQuery
{
    public static function getQueries(bool $checkToken = true): array
    {
        return [
            'mockQuery' => [
                'type' => 'no bueno',
            ],
        ];
    }
}

class MockMutation extends BaseMutation
{
    public static function getMutations(): array
    {
        return [
            'mockMutation' => [
                'type' => Type::string(),
                'args' => [],
                'resolve' => static fn () => 'mocked',
            ],
        ];
    }
}

it('exposes the expected element arguments and fields', function (): void {
    CraftCms\Cms\Section\Models\Section::factory()
        ->withEntryTypes(CraftCms\Cms\Entry\Models\EntryType::factory()->create(['handle' => 'article']))
        ->create(['handle' => 'news', 'type' => SectionType::Channel->value]);
    CraftCms\Cms\Section\Models\Section::factory()
        ->withEntryTypes(CraftCms\Cms\Entry\Models\EntryType::factory()->create(['handle' => 'page']))
        ->create(['handle' => 'pages', 'type' => SectionType::Structure->value]);
    Volume::factory()->create(['handle' => 'images']);
    app(Gql::class)->flushCaches();

    $schema = app(Gql::class)->getSchemaDef(GqlHelper::createFullAccessSchema(), true);
    $names = fn (array $items): array => collect($items)->map(fn ($item) => $item->name)->sort()->values()->all();
    $args = fn (ObjectType $type, string $field): array => $names($type->getField($field)->args);

    $snapshot = [];

    foreach (['ElementInterface', 'EntryInterface', 'AssetInterface', 'UserInterface', 'AddressInterface'] as $interface) {
        $snapshot["fields: $interface"] = $names($schema->getType($interface)->getFields());
    }

    foreach (['entries', 'assets', 'users', 'addresses'] as $query) {
        $snapshot["query: $query"] = $args($schema->getQueryType(), $query);
    }

    foreach (['save_news_article_Entry', 'save_news_article_Draft', 'save_pages_page_Entry', 'save_images_Asset'] as $mutation) {
        $snapshot["mutation: $mutation"] = $args($schema->getMutationType(), $mutation);
    }

    expect(json_encode($snapshot, JSON_PRETTY_PRINT))->toMatchSnapshot();
});

it('only offers the ref argument to element queries that can narrow by it', function (): void {
    $entryType = CraftCms\Cms\Entry\Models\EntryType::factory()->create(['handle' => 'article']);
    $section = CraftCms\Cms\Section\Models\Section::factory()
        ->withEntryTypes($entryType)
        ->create(['handle' => 'news', 'type' => SectionType::Channel->value]);
    Entry::factory()->forSection($section)->forEntryType($entryType)->slug('hello')->create();
    Entry::factory()->forSection($section)->forEntryType($entryType)->slug('other')->create();
    Volume::factory()->create();
    gqlActivateFullAccessSchema();

    graphQL('{ entries(ref: ["news/hello"]) { slug } }')
        ->assertOk()
        ->assertExactJson(['data' => ['entries' => [['slug' => 'hello']]]]);

    foreach (['assets', 'users', 'addresses'] as $query) {
        graphQL("{ $query(ref: [\"news/hello\"]) { id } }")
            ->assertJsonPath('errors.0.message', "Unknown argument \"ref\" on field \"$query\" of type \"Query\".");
    }
});

it('reverses each order column with inReverse', function (): void {
    $structure = Structure::factory()->create();
    $entryType = CraftCms\Cms\Entry\Models\EntryType::factory()->create(['handle' => 'page']);
    $section = CraftCms\Cms\Section\Models\Section::factory()
        ->withEntryTypes($entryType)
        ->create(['handle' => 'pages', 'type' => SectionType::Structure->value, 'structureId' => $structure->id]);
    [$a1, $b, $a2] = collect(['A', 'B', 'A'])
        ->map(fn (string $title) => Entry::factory()->forSection($section)->forEntryType($entryType)->title($title)->createElement())
        ->all();
    Structures::appendToRoot($structure->id, $a2);
    Structures::appendToRoot($structure->id, $a1);
    Structures::appendToRoot($structure->id, $b);
    gqlActivateFullAccessSchema();

    $ids = fn (string $args) => collect(graphQL("{ entries($args) { id } }")->assertOk()->json('data.entries'))
        ->map(fn (array $entry) => (int) $entry['id'])
        ->all();

    expect($ids('section: "pages", inReverse: true'))->toBe([$b->id, $a1->id, $a2->id])
        ->and($ids('section: "pages", orderBy: "title asc, id desc", inReverse: true'))->toBe([$b->id, $a1->id, $a2->id]);
});

class ThrowingMockQuery extends BaseQuery
{
    public static function getQueries(bool $checkToken = true): array
    {
        return [
            'throwingQuery' => [
                'type' => Type::string(),
                'args' => [],
                'resolve' => static fn () => throw new RuntimeException('Internal resolver failure'),
            ],
        ];
    }
}

it('does not read or write cached results with pending invalidations', function (): void {
    $gql = app(Gql::class);
    $tag = 'element::'.EntryElement::class;
    $gql->setCachedResult('pendingInvalidationResult', ['data' => 'cached'], new TagDependency([$tag]));

    expect($gql->getCachedResult('pendingInvalidationResult'))->toBe(['data' => 'cached']);

    app(CacheInvalidator::class)->deferInvalidations(function () use ($gql, $tag): void {
        ElementCaches::invalidateForElementType(EntryElement::class);

        expect($gql->getCachedResult('pendingInvalidationResult'))->toBeNull();

        $gql->setCachedResult('newPendingInvalidationResult', ['data' => 'new'], new TagDependency([$tag]));

        expect(DependencyCache::get('newPendingInvalidationResult'))->toBeNull();
    });
});

it('refreshes cached results when a pending entry goes live', function (): void {
    Cms::config()->gql->enableCaching = true;
    travelTo(Date::parse('2026-01-01 09:30:00'));

    $entryType = CraftCms\Cms\Entry\Models\EntryType::factory()->create(['handle' => 'article']);
    $section = CraftCms\Cms\Section\Models\Section::factory()
        ->withEntryTypes($entryType)
        ->create(['handle' => 'news', 'type' => SectionType::Channel->value]);
    Entry::factory()->forSection($section)->forEntryType($entryType)->create([
        'postDate' => Date::parse('2026-01-01 10:00:30'),
    ]);
    $gql = app(Gql::class);
    $gql->flushCaches();
    $schema = GqlHelper::createFullAccessSchema();
    $query = '{ entries(section: "news") { id } entryCount(section: "news") }';

    expect($gql->executeQuery($schema, $query)['data'])->toBe(['entries' => [], 'entryCount' => 0]);

    // Publish the entry without invalidating caches, so only a cached result still leaves it out
    travelTo(Date::parse('2026-01-01 09:59:59'));
    DB::table(Table::ENTRIES)->update(['postDate' => Query::prepareDateForDb(Date::parse('2026-01-01 09:00:00'))]);
    expect($gql->executeQuery($schema, $query)['data']['entryCount'])->toBe(0);

    travelTo(Date::parse('2026-01-01 10:00:00'));
    expect($gql->executeQuery($schema, $query)['data']['entryCount'])->toBe(1);
});

it('only looks up when entries go live when results are cached', function (bool $caching, ?int $cacheDuration): void {
    Cms::config()->gql->enableCaching = $caching;
    travelTo(Date::parse('2026-01-01 09:30:00'));

    $entryType = CraftCms\Cms\Entry\Models\EntryType::factory()->create(['handle' => 'article']);
    $section = CraftCms\Cms\Section\Models\Section::factory()
        ->withEntryTypes($entryType)
        ->create(['handle' => 'news', 'type' => SectionType::Channel->value]);
    Entry::factory()->forSection($section)->forEntryType($entryType)->create([
        'postDate' => Date::parse('2026-01-01 10:00:30'),
    ]);
    $gql = app(Gql::class);
    $gql->flushCaches();
    Event::listen(ExecutedGqlQuery::class, function (ExecutedGqlQuery $event): void {
        $this->executed = $event;
    });

    $gql->executeQuery(GqlHelper::createFullAccessSchema(), '{ entryCount(section: "news") }');

    expect($this->executed->cacheTags)->toContain('element::'.EntryElement::class)
        ->and($this->executed->cacheDuration)->toBe($cacheDuration);
})->with([
    'caching enabled' => [true, 1800],
    'caching disabled' => [false, null],
]);

it('looks up when entries go live for an enclosing cache when results are not cached', function (): void {
    Cms::config()->gql->enableCaching = false;
    travelTo(Date::parse('2026-01-01 09:30:00'));

    $entryType = CraftCms\Cms\Entry\Models\EntryType::factory()->create(['handle' => 'article']);
    $section = CraftCms\Cms\Section\Models\Section::factory()
        ->withEntryTypes($entryType)
        ->create(['handle' => 'news', 'type' => SectionType::Channel->value]);
    Entry::factory()->forSection($section)->forEntryType($entryType)->create([
        'postDate' => Date::parse('2026-01-01 10:00:30'),
    ]);
    $gql = app(Gql::class);
    $gql->flushCaches();

    startCacheCollection();
    $gql->executeQuery(GqlHelper::createFullAccessSchema(), '{ entryCount(section: "news") }');
    [, $cacheDuration] = stopCacheCollection();

    expect($cacheDuration)->toBe(1800);
});
