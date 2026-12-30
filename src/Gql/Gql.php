<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use BadMethodCallException;
use Closure;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Contracts\ElementInterface as BaseElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Eloquent\EloquentElements;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\FieldLayout\Contracts\FieldLayoutProviderInterface;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Gql\Contracts\GeneratorInterface;
use CraftCms\Cms\Gql\Contracts\GqlInlineFragmentFieldInterface;
use CraftCms\Cms\Gql\Contracts\SingularTypeInterface;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Data\GqlToken;
use CraftCms\Cms\Gql\Directives\Directive;
use CraftCms\Cms\Gql\Events\ExecutedGqlQuery;
use CraftCms\Cms\Gql\Events\GqlQueryExecuting;
use CraftCms\Cms\Gql\Events\GqlSchemaComponentsResolving;
use CraftCms\Cms\Gql\Events\GqlValidationRulesResolving;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\Models\GqlSchema as GqlSchemaModel;
use CraftCms\Cms\Gql\Models\GqlToken as GqlTokenModel;
use CraftCms\Cms\Gql\Types\Mutation;
use CraftCms\Cms\Gql\Types\ObjectType;
use CraftCms\Cms\Gql\Types\Query;
use CraftCms\Cms\Gql\Types\QueryArgument;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Sitemap\Gql\SitemapQuery;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\User\Data\PermissionGroup;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\UserPermissions;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use DateTimeInterface;
use Exception;
use GraphQL\Error\ClientAware;
use GraphQL\Error\DebugFlag;
use GraphQL\Error\Error;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\Argument;
use GraphQL\Type\Definition\Directive as GqlDirective;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Utils\TypeInfo;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\DisableIntrospection;
use GraphQL\Validator\Rules\FieldsOnCorrectType;
use GraphQL\Validator\Rules\KnownTypeNames;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\Rules\QueryDepth;
use GraphQL\Validator\Rules\ValidationRule;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * @phpstan-import-type ArgumentConfig from Argument
 * @phpstan-import-type FieldDefinitionConfig from FieldDefinition
 *
 * @phpstan-type SchemaComponents array<string, array{label: string, info?: string, authenticated?: bool|(Closure(User): bool), nested?: array<string, array{label: string, info?: string, authenticated?: bool|(Closure(User): bool)}>}>
 *
 * @since 6.0.0
 */
#[Scoped]
class Gql
{
    public const string CACHE_TAG = 'graphql';

    /** The field name to use when fetching count of related elements. */
    public const string GRAPHQL_COUNT_FIELD = '_count';

    /** Complexity value for accessing a simple field. */
    public const int GRAPHQL_COMPLEXITY_SIMPLE_FIELD = 1;

    /** Complexity value for accessing a field that will trigger a single query for the request. */
    public const int GRAPHQL_COMPLEXITY_QUERY = 10;

    /** Complexity value for accessing a field that will add an instance of eager-loading for the request. */
    public const int GRAPHQL_COMPLEXITY_EAGER_LOAD = 25;

    /** Complexity value for accessing a field that will likely trigger a CPU heavy operation. */
    public const int GRAPHQL_COMPLEXITY_CPU_HEAVY = 200;

    /** Complexity value for accessing a field that will trigger a query for every parent returned. */
    public const int GRAPHQL_COMPLEXITY_NPLUS1 = 500;

    /** The Passport auth guard that authenticates OAuth access tokens sent to the GraphQL API. */
    public const string AUTH_GUARD = 'craft-graphql';

    /** The Passport scope that grants queries against the authenticated schema. */
    public const string SCOPE_READ = 'graphql:read';

    /** The Passport scope that grants queries and mutations against the authenticated schema. */
    public const string SCOPE_WRITE = 'graphql:write';

    /**
     * @var Schema|null Currently loaded schema definition
     */
    private ?Schema $_schemaDef = null;

    /**
     * @var GqlSchema|null The active GraphQL schema
     *
     * @see setActiveSchema()
     */
    private ?GqlSchema $_schema = null;

    /**
     * @var array<class-string<BaseElementInterface>, array<string, ArgumentConfig>> Content arguments by element class
     *
     * @see getOrSetContentArguments()
     */
    private array $_contentArguments = [];

    /**
     * @var array<string, array<string, ArgumentConfig>> Custom field arguments by field layout UUID
     *
     * @see getFieldLayoutArguments()
     */
    private array $_fieldArguments = [];

    /**
     * @var TypeManager|null GQL type manager
     */
    private ?TypeManager $_typeManager = null;

    /** @var array<string, array<string, FieldDefinitionConfig>> */
    private array $_typeDefinitions = [];

    /**
     * @see getPublicToken()
     */
    private ?GqlToken $_publicToken = null;

    public function __construct(
        private readonly ProjectConfig $projectConfig,
        private readonly GqlDirectives $gqlDirectives,
        private readonly GqlTypes $gqlTypes,
        private readonly GqlQueries $gqlQueries,
        private readonly GqlMutations $gqlMutations,
    ) {}

    /**
     * @param  bool  $prebuildSchema  should the schema be deep-scanned and pre-built instead of lazy-loaded
     *
     * @throws GqlException in case of invalid schema
     */
    public function getSchemaDef(?GqlSchema $schema = null, bool $prebuildSchema = false): Schema
    {
        if ($schema) {
            $this->setActiveSchema($schema);
        }
        if (! $this->_schemaDef || $prebuildSchema) {
            $this->resetGeneratedState();

            $registeredTypes = $this->_registerGqlTypes();
            $this->_registerGqlQueries();
            $this->_registerGqlMutations();

            $schemaConfig = [
                'typeLoader' => TypeLoader::loadType(...),
                'query' => TypeLoader::loadType('Query'),
                'mutation' => TypeLoader::loadType('Mutation'),
                'directives' => $this->_loadGqlDirectives($schema),
            ];

            // If we're not required to pre-build the schema the relevant GraphQL types will be added to the Schema
            // as the query is being resolved thanks to the magic of lazy-loading, so we needn't worry.
            if (! $prebuildSchema) {
                $this->_schemaDef = new Schema($schemaConfig);
                // add default description (use schema name), or DumpSchemaCommandTest and SchemaPrinter::printSchemaDefinition() will error
                // because of SchemaPrinter::hasDefaultRootOperationTypes($schema) and "Subscription"
                $this->_schemaDef->description ??= $schema?->name;

                // but we always have to add the InputObjectType mutation args
                /** @var ObjectType $mutation */
                $mutation = $schemaConfig['mutation'];
                foreach ($mutation->config['fields'] as $item) {
                    if (isset($item['args'])) {
                        foreach ($item['args'] as $arg) {
                            $argType = Type::getNamedType($arg->getType());
                            if ($argType instanceof InputObjectType) {
                                TypeInfo::extractTypes($argType, $arg);
                            }
                        }
                    }
                }

                return $this->_schemaDef;
            }

            foreach ($registeredTypes as $registeredType) {
                if (method_exists($registeredType, 'getTypeGenerator')) {
                    $typeGeneratorClass = $registeredType::getTypeGenerator();
                    if (is_subclass_of($typeGeneratorClass, GeneratorInterface::class)) {
                        foreach ($typeGeneratorClass::generateTypes() as $type) {
                            $schemaConfig['types'][] = $type;
                        }
                    }
                }
            }

            try {
                $this->_schemaDef = new Schema($schemaConfig);
                $this->_schemaDef->getTypeMap();
                // add default description (use schema name), or DumpSchemaCommandTest and SchemaPrinter::printSchemaDefinition() will error
                // because of SchemaPrinter::hasDefaultRootOperationTypes($schema) and "Subscription"
                $this->_schemaDef->description ??= $schema?->name;
            } catch (Throwable $exception) {
                throw new GqlException('Failed to validate the GQL Schema - '.$exception->getMessage(),
                    previous: $exception);
            }
        }

        return $this->_schemaDef;
    }

    /**
     * @param  bool  $debug  Whether the query is being executed in debug mode
     * @param  bool  $isIntrospectionQuery  Whether this is an introspection query
     */
    /** @return list<ValidationRule> */
    public function getValidationRules(bool $debug = false, bool $isIntrospectionQuery = false): array
    {
        $validationRules = DocumentValidator::defaultRules();

        // Remove the rules which would generate a full schema, and would reject fields selected on an interface
        // that only its implementing types define
        unset(
            $validationRules[KnownTypeNames::class],
            $validationRules[FieldsOnCorrectType::class],
        );

        // Without `FieldsOnCorrectType`, GraphQL can’t validate the arguments of every field
        $validationRules[ArgumentsOnDefinedFields::class] = new ArgumentsOnDefinedFields;

        $generalConfig = Cms::config();

        if (! $isIntrospectionQuery) {
            // Set complexity rule, if defined,
            if (! empty($generalConfig->gql->maxComplexity)) {
                $validationRules[QueryComplexity::class] = new QueryComplexity($generalConfig->gql->maxComplexity);
            }

            // Set depth rule, if defined,
            if (! empty($generalConfig->gql->maxDepth)) {
                $validationRules[QueryDepth::class] = new QueryDepth($generalConfig->gql->maxDepth);
            }
        }

        if (! $this->allowsIntrospection()) {
            $validationRules[DisableIntrospection::class] = new DisableIntrospection(DisableIntrospection::ENABLED);
        }

        event($event = new GqlValidationRulesResolving(
            validationRules: $validationRules,
            debug: $debug,
        ));
        $validationRules = $event->validationRules;

        return array_values($validationRules);
    }

    /**
     * @param  GqlSchema  $schema  The schema definition to use.
     * @param  string  $query  The query string to execute.
     * @param  array<string, mixed>|null  $variables  The variables to use.
     * @param  string|null  $operationName  The operation name.
     * @param  bool  $debugMode  Whether to include debug messages and traces in errors.
     * @return array<string, mixed>
     */
    public function executeQuery(
        GqlSchema $schema,
        string $query,
        ?array $variables = null,
        ?string $operationName = null,
        bool $debugMode = false,
    ): array {
        $context = [
            'conditionBuilder' => new ElementQueryConditionBuilder,
            'argumentManager' => new ArgumentManager,
        ];
        $result = $rootValue = null;
        $dep = null;
        $duration = null;

        event($event = new GqlQueryExecuting(
            schema: $schema,
            query: $query,
            variables: $variables,
            operationName: $operationName,
            context: $context,
            debugMode: $debugMode,
        ));
        $query = $event->query;
        $rootValue = $event->rootValue;
        $variables = $event->variables;
        $operationName = $event->operationName;
        $context = $event->context;
        $result = $event->result;

        if ($result === null) {
            $cacheKey = $this->_getCacheKey(
                $schema,
                $query,
                $rootValue,
                $variables,
                $operationName,
            );

            if ($cacheKey && ($cachedResult = $this->getCachedResult($cacheKey)) !== null) {
                $result = $cachedResult;
            } else {
                $isIntrospectionQuery = GqlHelper::isIntrospectionQuery($query);
                $prebuildSchema = $isIntrospectionQuery || ! Cms::config()->gql->lazyTypes;
                $schemaDef = $this->getSchemaDef($schema, $prebuildSchema);
                $dependencyCollector = app(CacheDependencyCollector::class);
                $dependencies = $dependencyCollector->start(withNextStatusChange: $cacheKey !== null);

                try {
                    // Field layout conditions can depend on the schema user's content.
                    if ($schema->user) {
                        $dependencyCollector->addTags("element::{$schema->user->id}");
                    }

                    $result = GraphQL::executeQuery(
                        $schemaDef,
                        $query,
                        $rootValue,
                        $context,
                        $variables,
                        $operationName,
                        null,
                        $this->getValidationRules($debugMode, $isIntrospectionQuery),
                    )
                        ->setErrorsHandler($this->handleQueryErrors(...))
                        ->toArray($debugMode ? DebugFlag::INCLUDE_DEBUG_MESSAGE | DebugFlag::INCLUDE_TRACE : DebugFlag::NONE);

                    // Cache hits replay the GraphQL tag. Add it to enclosing collections on misses too.
                    if ($cacheKey) {
                        $dependencyCollector->addTags(self::CACHE_TAG);
                    }
                } finally {
                    $dependencyCollector->stop($dependencies);
                }

                $dep = $dependencies->getTagDependency();
                $duration = $dependencies->getDuration();

                // A temporary transform URL can expire the result during the query.
                if (empty($result['errors']) && $cacheKey && $duration !== 0) {
                    $this->storeResult($cacheKey, $result, $dependencies->getTags(), $dependencies->getExpiryDate());
                }
            }
        }

        event($event = new ExecutedGqlQuery(
            schema: $schema,
            query: $query,
            variables: $variables,
            operationName: $operationName,
            context: $context,
            rootValue: $rootValue,
            result: $result,
            cacheTags: $dep?->tags,
            cacheDuration: $duration,
            debugMode: $debugMode,
        ));

        return $event->result ?? [];
    }

    public function invalidateCaches(): void
    {
        app(CacheInvalidator::class)->invalidateTags(self::CACHE_TAG);
    }

    /** @return array<string, mixed>|null */
    public function getCachedResult(string $cacheKey): ?array
    {
        $data = DependencyCache::get($cacheKey);

        if (! is_array($data) || app(CacheInvalidator::class)->hasPending($data['tags'])) {
            return null;
        }

        app(CacheDependencyCollector::class)->apply($data['tags'], $data['expiryTimestamp']);

        return $data['result'];
    }

    /** @param array<string, mixed> $result */
    public function setCachedResult(
        string $cacheKey,
        array $result,
        ?TagDependency $dependency = null,
        ?int $duration = null,
    ): void {
        $this->storeResult(
            $cacheKey,
            $result,
            array_values(array_unique([...($dependency->tags ?? []), self::CACHE_TAG])),
            $duration === null ? null : now()->addSeconds($duration),
        );
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  list<string>  $tags  The result's tags, including {@see CACHE_TAG}
     */
    private function storeResult(string $cacheKey, array $result, array $tags, ?DateTimeInterface $expiry): void
    {
        if (app(CacheInvalidator::class)->hasPending($tags)) {
            return;
        }

        DependencyCache::put($cacheKey, [
            'result' => $result,
            'tags' => $tags,
            'expiryTimestamp' => $expiry?->getTimestamp(),
        ], $expiry, new TagDependency($tags));
    }

    /**
     * @throws GqlException if no schema is currently active.
     */
    public function getActiveSchema(): GqlSchema
    {
        if (! $this->_schema) {
            throw new GqlException('No schema is active.');
        }

        return $this->_schema;
    }

    /**
     * @param  GqlSchema|null  $schema  The schema, or `null` to unset the active schema
     */
    public function setActiveSchema(?GqlSchema $schema = null): void
    {
        $this->resetGeneratedState();
        $this->_schema = $schema;
    }

    /** @return GqlToken[] */
    public function getTokens(): array
    {
        $rows = $this->_createTokenQuery()->get();

        $schemas = [];
        $names = [];

        foreach ($rows as $row) {
            $token = new GqlToken((array) $row);

            if (! $token->getIsPublic()) {
                $schemas[] = $token;
                $names[] = $token->name;
            }
        }

        // Sort them by name
        array_multisort($names, SORT_ASC, SORT_STRING, $schemas);

        return $schemas;
    }

    /**
     * Returns the public schema. If it does not exist and admin changes are allowed, it will be created.
     *
     * @throws Exception
     */
    public function getPublicSchema(): ?GqlSchema
    {
        return $this->getPublicToken()?->getSchema();
    }

    /**
     * Returns the schema components as permission groups, for choosing a schema’s scope.
     *
     * @return Collection<int, PermissionGroup>
     */
    public function getSchemaPermissionGroups(): Collection
    {
        $schemaComponents = $this->getAllSchemaComponents();
        $optionalPermissions = [
            'directive:parseRefs' => [
                'label' => t('{name} directive', [
                    'name' => '@parseRefs',
                ]),
                'warning' => t('Can be exploited to reveal sensitive content by information disclosure attacks.'),
            ],
            'directive:transform' => [
                'label' => t('{name} directive', [
                    'name' => '@transform',
                ]),
                'warning' => t('Can be exploited by DoS attacks.'),
            ],
        ];

        return $this->_schemaPermissionGroups($schemaComponents['queries'])
            ->merge($this->_schemaPermissionGroups($schemaComponents['mutations']))
            ->push(new PermissionGroup(
                handle: 'optionalFeatures',
                heading: t('Optional Features'),
                permissions: $this->_schemaPermissionList($optionalPermissions),
            ));
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $categories
     * @return Collection<int, PermissionGroup>
     */
    private function _schemaPermissionGroups(array $categories): Collection
    {
        return collect($categories)
            ->filter()
            ->map(fn (array $permissions, string $heading): PermissionGroup => new PermissionGroup(
                handle: Str::toHandle($heading),
                heading: $heading,
                permissions: $this->_schemaPermissionList($permissions),
            ))
            ->values();
    }

    /**
     * @param  array<string, array<string, mixed>>  $permissions
     * @return Collection<int, Permission>
     */
    private function _schemaPermissionList(array $permissions): Collection
    {
        return collect($permissions)
            ->map(fn (array $props, string $key): Permission => new Permission(
                key: $key,
                label: $props['label'] ?? $key,
                info: $props['info'] ?? null,
                warning: $props['warning'] ?? null,
                nested: isset($props['nested'])
                    ? $this->_schemaPermissionList($props['nested'])
                    : new Collection,
            ))
            ->values();
    }

    /** @return array{queries: array<string, SchemaComponents>, mutations: array<string, SchemaComponents>} */
    public function getAllSchemaComponents(): array
    {
        $queries = [];
        $mutations = [];

        // Sites
        $label = t('Sites');
        [$queries[$label], $mutations[$label]] = $this->siteSchemaComponents();

        // Elements
        $label = t('All elements');
        [$queries[$label], $mutations[$label]] = $this->elementSchemaComponents();

        // Entries
        $label = t('Entries');
        [$queries[$label], $mutations[$label]] = $this->entrySchemaComponents();

        // Assets
        $label = t('Assets');
        [$queries[$label], $mutations[$label]] = $this->assetSchemaComponents();

        // Users
        $label = t('Users');
        [$queries[$label], $mutations[$label]] = $this->userSchemaComponents();

        // Sitemaps
        $label = t('Sitemaps');
        $queries[$label] = [
            SitemapQuery::COMPONENT.':read' => [
                'label' => t('Query for XML sitemaps'),
                'authenticated' => true,
                'info' => t('Adds a “{query}” query that returns XML sitemaps. Sitemaps list entries and files from every included section and volume, including ones the schema can’t access.', [
                    'query' => 'sitemap',
                ]),
            ],
        ];
        $mutations[$label] = [];
        if (! app(Experiments::class)->isInstalled('sitemaps')) {
            unset($queries[$label], $mutations[$label]);
        }

        // Eloquent elements
        foreach (app(EloquentElements::class)->types() as $elementType) {
            $label = $elementType::pluralDisplayName();
            $queries[$label]["{$elementType::gqlScope()}:read"] = [
                'label' => t('Query for {type}', ['type' => $elementType::pluralLowerDisplayName()]),
                'authenticated' => fn (User $user): bool => $elementType::canViewIndex($user),
            ];
            $mutations[$label] ??= [];
        }

        event($event = new GqlSchemaComponentsResolving(
            queries: $queries,
            mutations: $mutations,
        ));
        $queries = $event->queries;
        $mutations = $event->mutations;

        return [
            'queries' => $queries,
            'mutations' => $mutations,
        ];
    }

    /**
     * Returns a schema for authenticated requests made on behalf of a user, made up of the schema components that
     * support authenticated requests and are available to that user.
     *
     * Components support authenticated requests with an `authenticated` key on their config: `true` if they’re
     * available to every authenticated user, or a closure that’s passed a [[User]] and returns whether they’re
     * available to them. Components that support authenticated requests are responsible for limiting their results
     * to what [[GqlSchema::$user]] may access.
     *
     * The schema’s scope is cached per user, and varies by the edition, the project config version, and the user’s
     * permissions. Components whose `authenticated` callbacks depend on anything else should be available whenever
     * the user might need them, and limit their results instead.
     *
     * @param  User  $user  The user the request is authenticated as
     * @param  bool  $includeMutations  Whether mutation components should be included
     */
    public function getSchemaForUser(User $user, bool $includeMutations = true): GqlSchema
    {
        $cacheKey = sprintf(
            'gql-user-scope::%s::%s::%s::%s::%s',
            $user->id,
            (int) $includeMutations,
            Edition::get()->value,
            Info::fetch()->configVersion,
            $this->userPermissionsHash($user),
        );

        return new GqlSchema([
            'name' => 'Authenticated Schema',
            'uid' => "user:$user->uid",
            'scope' => Cache::remember($cacheKey, Cms::config()->cacheDuration ?: null, fn (): array => $this->userScope($user, $includeMutations)),
            'user' => $user,
        ]);
    }

    /**
     * Returns the schema components that are available to a user.
     *
     * @return list<string>
     */
    private function userScope(User $user, bool $includeMutations): array
    {
        $components = $this->getAllSchemaComponents();
        $scope = [];

        $collect = function (array $group) use (&$collect, &$scope, $user): void {
            foreach ($group as $component => $config) {
                $authenticated = $config['authenticated'] ?? false;

                if ($authenticated === true || ($authenticated instanceof Closure && $authenticated($user))) {
                    $scope[] = $component;
                }

                if (isset($config['nested'])) {
                    $collect($config['nested']);
                }
            }
        };

        array_map($collect, $components['queries']);

        if ($includeMutations) {
            array_map($collect, $components['mutations']);

            // Users can change their own addresses, and those of users they can edit
            $scope[] = 'addresses.all:save';
            $scope[] = 'addresses.all:delete';
        }

        $scope[] = 'directive:parseRefs';
        $scope[] = 'directive:transform';

        return $scope;
    }

    /**
     * Returns a hash of a user’s current permissions, including whether the model policies of Eloquent element types
     * let them view the type’s index, as a policy can base that on anything.
     */
    private function userPermissionsHash(User $user): string
    {
        $permissions = $user->admin ? ['*'] : app(UserPermissions::class)->getPermissionsByUserId($user->id)->all();

        foreach (app(EloquentElements::class)->types() as $elementType) {
            if (Gate::getPolicyFor($elementType::modelClass()) !== null) {
                $permissions[] = "policy:{$elementType::gqlScope()}:".($elementType::canViewIndex($user) ? 'allow' : 'deny');
            }
        }

        sort($permissions);

        return md5(implode(',', $permissions));
    }

    public function flushCaches(): void
    {
        $this->setActiveSchema();
        $this->invalidateCaches();
    }

    private function resetGeneratedState(): void
    {
        $this->_schemaDef = null;
        $this->_contentArguments = [];
        $this->_fieldArguments = [];
        $this->_typeDefinitions = [];
        TypeLoader::flush();
        GqlEntityRegistry::flush();
    }

    public function getTokenById(int $id): ?GqlToken
    {
        $result = $this->_createTokenQuery()->find($id);

        return $result ? new GqlToken((array) $result) : null;
    }

    public function getTokenByName(string $tokenName): ?GqlToken
    {
        $result = $this->_createTokenQuery()
            ->where('name', $tokenName)
            ->first();

        return $result ? new GqlToken((array) $result) : null;
    }

    /** @throws InvalidArgumentException if $uid is invalid */
    public function getTokenByUid(string $uid): GqlToken
    {
        $result = $this->_createTokenQuery()->where('uid', $uid)->first();

        if (! $result) {
            throw new InvalidArgumentException('Invalid UID');
        }

        return new GqlToken((array) $result);
    }

    /** @throws InvalidArgumentException if $token is invalid */
    public function getTokenByAccessToken(string $token): GqlToken
    {
        if ($token === GqlToken::PUBLIC_TOKEN) {
            $publicToken = $this->getPublicToken();

            if (! $publicToken) {
                throw new InvalidArgumentException('Invalid access token');
            }

            return $publicToken;
        }

        $result = $this->_createTokenQuery()->where('accessToken', $token)->first();

        if (! $result) {
            throw new InvalidArgumentException('Invalid access token');
        }

        return new GqlToken((array) $result);
    }

    public function getPublicToken(): ?GqlToken
    {
        if (! isset($this->_publicToken)) {
            $config = $this->projectConfig->get(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN) ?? [];
            $this->_publicToken = $this->_createPublicToken($config);

            if ($this->_publicToken) {
                $this->_publicToken->id = $this->_createTokenQuery()
                    ->where('accessToken', GqlToken::PUBLIC_TOKEN)
                    ->value('id');
            }
        }

        return $this->_publicToken;
    }

    /** @param array{enabled?: bool, expiryDate?: mixed} $config */
    private function _createPublicToken(array $config): ?GqlToken
    {
        $schema = $this->_getPublicSchema();

        if (! $schema) {
            if (! Cms::config()->allowAdminChanges) {
                return null;
            }

            $schema = $this->_createPublicSchema();
        }

        return new GqlToken([
            'name' => 'Public Token',
            'accessToken' => GqlToken::PUBLIC_TOKEN,
            'schema' => $schema,
            'enabled' => $config['enabled'] ?? false,
            'expiryDate' => DateTimeHelper::toDateTime($config['expiryDate'] ?? false) ?: null,
        ]);
    }

    public function generateToken(): string
    {
        return Str::random(32);
    }

    /**
     * @param  GqlToken  $token  the schema to save
     * @param  bool  $runValidation  Whether the schema should be validated
     *
     * @throws Exception
     */
    public function saveToken(GqlToken $token, bool $runValidation = true): bool
    {
        if ($token->isTemporary) {
            return false;
        }

        if ($runValidation && ! $token->validate()) {
            Log::info('Token not saved due to validation error.', [__METHOD__]);

            return false;
        }

        // Public token information is stored in the project config
        if ($token->accessToken === GqlToken::PUBLIC_TOKEN) {
            $data = [
                'enabled' => $token->enabled,
                'expiryDate' => $token->expiryDate?->getTimestamp(),
            ];

            $muteEvents = $this->projectConfig->muteEvents;
            $this->projectConfig->muteEvents = false;

            try {
                $this->projectConfig->set(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN, $data);
            } finally {
                $this->projectConfig->muteEvents = $muteEvents;
            }
        }

        $this->_saveTokenInternal($token);

        // The project config change rebuilt the public token before its row existed, so cache the saved one, with its ID
        if ($token->accessToken === GqlToken::PUBLIC_TOKEN) {
            $this->_publicToken = $token;
        }

        return true;
    }

    public function handleChangedPublicToken(ConfigEvent $event): void
    {
        // If we're just adding a public schema, ensure it makes it in.
        ProjectConfigHelper::ensureAllGqlSchemasProcessed();

        $this->_publicToken = $this->_createPublicToken($event->newValue);

        // Keep its ID, so saving it again updates its row rather than failing validation as a duplicate
        if ($this->_publicToken) {
            $this->_publicToken->id = $this->_createTokenQuery()
                ->where('accessToken', GqlToken::PUBLIC_TOKEN)
                ->value('id');
        }
    }

    public function deleteTokenById(int $id): bool
    {
        $model = GqlTokenModel::find($id);

        if (! $model) {
            return true;
        }

        return $model->delete();
    }

    /**
     * @param  GqlSchema  $schema  the schema to save
     * @param  bool  $runValidation  Whether the schema should be validated
     *
     * @throws Exception
     */
    public function saveSchema(GqlSchema $schema, bool $runValidation = true): bool
    {
        $isNewSchema = ! $schema->id;

        if ($runValidation && ! $schema->validate()) {
            Log::info('Schema not saved due to validation error.', [__METHOD__]);

            return false;
        }

        if ($isNewSchema && empty($schema->uid)) {
            $schema->uid = Str::uuid()->toString();
        } elseif (empty($schema->uid)) {
            $schema->uid = DB::table(Table::GQLSCHEMAS)->uidById($schema->id);
        }

        $configPath = ProjectConfig::PATH_GRAPHQL_SCHEMAS.'.'.$schema->uid;
        $configData = $schema->getConfig();
        $this->projectConfig->set($configPath, $configData, "Save GraphQL schema “{$schema->name}”");

        if ($isNewSchema) {
            $schema->id = DB::table(Table::GQLSCHEMAS)->idByUid($schema->uid);
        }

        return true;
    }

    public function handleChangedSchema(ConfigEvent $event): void
    {
        $schemaUid = $event->tokenMatches[0];
        $data = $event->newValue;

        DB::beginTransaction();

        try {
            $schemaModel = $this->getSchemaModel($schemaUid);
            $isNew = ! $schemaModel->exists;

            $schemaModel->uid = $schemaUid;
            $schemaModel->name = $data['name'];
            $schemaModel->isPublic = (bool) ($data['isPublic'] ?? false);
            $schemaModel->scope = ($data['scope'] ?? false) ?: [];

            // Save the schema record
            $schemaModel->save();

            // If we're updating to 3.4+, check if the old token info for this schema was cached
            if (
                $isNew &&
                ($allSchemas = Cache::get('migration:add_gql_project_config_support:schemas')) &&
                ! empty($allSchemas[$schemaUid])
            ) {
                $migratedSchema = $allSchemas[$schemaUid];
                $token = new GqlToken([
                    'name' => $migratedSchema['name'],
                    'accessToken' => $migratedSchema['accessToken'],
                    'enabled' => $migratedSchema['enabled'],
                    'expiryDate' => $migratedSchema['expiryDate'],
                    'lastUsed' => $migratedSchema['lastUsed'],
                    'schemaId' => $schemaModel->id,
                ]);
                $this->saveToken($token);
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->invalidateCaches();
    }

    public function deleteSchemaById(int $id): bool
    {
        $schema = $this->getSchemaById($id);

        if (! $schema) {
            return false;
        }

        return $this->deleteSchema($schema);
    }

    public function deleteSchema(GqlSchema $schema): bool
    {
        $this->projectConfig->remove(ProjectConfig::PATH_GRAPHQL_SCHEMAS.'.'.$schema->uid,
            "Delete the “{$schema->name}” GraphQL schema");

        return true;
    }

    public function handleDeletedSchema(ConfigEvent $event): void
    {
        $uid = $event->tokenMatches[0];
        $schemaModel = $this->getSchemaModel($uid);

        if (! $schemaModel->exists) {
            return;
        }

        DB::beginTransaction();

        try {
            // Delete the schema
            DB::table(Table::GQLSCHEMAS)->delete($schemaModel->id);

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->invalidateCaches();
    }

    /**
     * @param  int  $id  The schema's ID
     */
    public function getSchemaById(int $id): ?GqlSchema
    {
        $result = $this->_createSchemaQuery()->find($id);

        return $result ? new GqlSchema((array) $result) : null;
    }

    /**
     * @param  string  $uid  The schema's UID
     */
    public function getSchemaByUid(string $uid): ?GqlSchema
    {
        $result = $this->_createSchemaQuery()
            ->where('uid', $uid)
            ->first();

        return $result ? new GqlSchema((array) $result) : null;
    }

    /** @return GqlSchema[] */
    public function getSchemas(): array
    {
        return $this->_createSchemaQuery()
            ->get()
            ->map(fn (object $result): GqlSchema => new GqlSchema((array) $result))
            ->all();
    }

    /**
     * @param  class-string<BaseElementInterface>  $elementType
     *
     * @phpstan-param callable(): array<string, ArgumentConfig> $setter
     *
     * @return array<string, ArgumentConfig>
     */
    public function getOrSetContentArguments(string $elementType, callable $setter): array
    {
        $this->_contentArguments[$elementType] ??= $setter();

        return $this->_contentArguments[$elementType];
    }

    /** @return array<string, ArgumentConfig> */
    public function getFieldLayoutArguments(FieldLayout $fieldLayout): array
    {
        if (! isset($fieldLayout->type)) {
            throw new InvalidArgumentException('Field layout is missing its element type.');
        }

        $this->_fieldArguments[$fieldLayout->uid] ??= $this->defineContentArgumentsForFields($fieldLayout->type, $fieldLayout->getCustomFields()) +
        $this->defineContentArgumentsForGeneratedFields($fieldLayout->type, $fieldLayout->getGeneratedFields());

        return $this->_fieldArguments[$fieldLayout->uid];
    }

    /**
     * @param  class-string<BaseElementInterface>  $elementType
     * @param  FieldLayout[]  $fieldLayouts
     * @return array<string, ArgumentConfig>
     */
    public function defineContentArgumentsForFieldLayouts(string $elementType, array $fieldLayouts): array
    {
        $fields = [];
        $generatedFields = [];
        $handledFieldLayouts = [];

        foreach ($fieldLayouts as $fieldLayout) {
            // avoid checking the same field layout more than once
            if (isset($fieldLayout->uid)) {
                if (isset($handledFieldLayouts[$fieldLayout->uid])) {
                    continue;
                }
                $handledFieldLayouts[$fieldLayout->uid] = true;
            }

            array_push($fields, ...$fieldLayout->getCustomFields());
            array_push($generatedFields, ...$fieldLayout->getGeneratedFields());
        }

        return $this->defineContentArgumentsForFields($elementType, $fields) +
            $this->defineContentArgumentsForGeneratedFields($elementType, $generatedFields);
    }

    /**
     * @param  class-string<BaseElementInterface>  $elementType
     * @param  FieldInterface[]  $fields
     * @return array<string, ArgumentConfig>
     */
    public function defineContentArgumentsForFields(string $elementType, array $fields): array
    {
        $arguments = [];
        $elementQuery = Elements::createElementQuery($elementType);

        foreach ($fields as $field) {
            if (
                ! isset($arguments[$field->handle]) &&
                ! $field instanceof GqlInlineFragmentFieldInterface &&
                ! method_exists($elementQuery, $field->handle)
            ) {
                $arguments[$field->handle] = $field->getContentGqlQueryArgumentType();
            }
        }

        return $arguments;
    }

    /**
     * @param  class-string<BaseElementInterface>  $elementType
     * @param  array<array-key, array{handle?: string}>  $fields
     * @return array<string, ArgumentConfig>
     */
    public function defineContentArgumentsForGeneratedFields(string $elementType, array $fields): array
    {
        $arguments = [];
        $elementQuery = Elements::createElementQuery($elementType);

        foreach ($fields as $field) {
            $handle = $field['handle'] ?? '';
            if (
                $handle !== '' &&
                ! isset($arguments[$handle]) &&
                ! method_exists($elementQuery, $handle)
            ) {
                $arguments[$handle] = [
                    'name' => $handle,
                    'type' => Type::listOf(QueryArgument::getType()),
                ];
            }
        }

        return $arguments;
    }

    /**
     * @param  class-string<BaseElementInterface>  $elementType
     * @param  array<array-key, FieldLayoutProviderInterface>  $contexts
     * @return array<string, ArgumentConfig>
     */
    public function getContentArguments(array $contexts, string $elementType): array
    {
        return $this->getOrSetContentArguments($elementType, function () use ($contexts, $elementType): array {
            $fields = [];
            $generatedFields = [];

            foreach ($contexts as $context) {
                if (GqlHelper::isSchemaAwareOf($elementType::gqlScopesByContext($context))) {
                    $layout = $context->getFieldLayout();
                    try {
                        array_push($fields, ...$layout->getCustomFields());
                        array_push($generatedFields, ...$layout->getGeneratedFields());
                    } catch (BadMethodCallException) {
                    }
                }
            }

            return $this->defineContentArgumentsForFields($elementType, $fields) +
                $this->defineContentArgumentsForGeneratedFields($elementType, $generatedFields);
        });
    }

    /**
     * @param  list<Error>  $errors
     * @param  callable(Throwable): array{message: string, locations?: array<int, array{line: int, column: int}>, path?: array<int, int|string>, extensions?: array<string, mixed>}  $formatter
     * @return list<array{message: string, locations?: array<int, array{line: int, column: int}>, path?: array<int, int|string>, extensions?: array<string, mixed>}>
     */
    public function handleQueryErrors(array $errors, callable $formatter): array
    {
        $devMode = app()->hasDebugModeEnabled();

        foreach ($errors as &$error) {
            $originException = $nextException = $error;

            // Get the origin exception.
            while ($nextException = $nextException->getPrevious()) {
                $originException = $nextException;
            }

            // If devMode enabled or exception is safe to show, substitute the original exception here.
            if (
                ($devMode || ($originException instanceof ClientAware && $originException->isClientSafe())) &&
                ! empty($originException->getMessage())
            ) {
                $error = $originException;
            } elseif (! $originException instanceof Error) {
                // If devMode not enabled and the error seems to be originating from Craft, display a generic message
                $error = new Error(
                    t('Something went wrong when processing the GraphQL query.'),
                );
            }

            // Log it.
            report($originException);
        }

        return array_map($formatter, $errors);
    }

    /**
     * @param  array<string, FieldDefinitionConfig>  $fields
     * @return array<string, FieldDefinitionConfig>
     */
    public function prepareFieldDefinitions(array $fields, string $typeName): array
    {
        if (! array_key_exists($typeName, $this->_typeDefinitions)) {
            $this->_typeManager ??= new TypeManager;

            $this->_typeDefinitions[$typeName] = $this->_typeManager->registerFieldDefinitions($fields, $typeName);
        }

        return $this->_typeDefinitions[$typeName];
    }

    private function allowsIntrospection(): bool
    {
        return Cms::config()->gql->enableIntrospection || ! craftAuth()->guest();
    }

    /** @param array<string, mixed>|null $variables */
    private function _getCacheKey(
        GqlSchema $schema,
        string $query,
        mixed $rootValue,
        ?array $variables = null,
        ?string $operationName = null,
    ): ?string {
        // No cache key, if explicitly disabled
        $generalConfig = Cms::config();

        if (! $generalConfig->gql->enableCaching) {
            return null;
        }

        // Results for session requests can depend on the session
        if ($schema->session) {
            return null;
        }

        // Do not cache mutations
        if (GqlHelper::isMutation($query, $operationName)) {
            return null;
        }

        // No cache key if we have placeholder elements
        if (! empty(Elements::getPlaceholderElements())) {
            return null;
        }

        try {
            $cacheKey = self::CACHE_TAG.
                '::'.Sites::getCurrentSite()->id.
                '::'.$schema->uid.
                ($this->allowsIntrospection() ? '' : '::no-introspection').
                '::'.md5($query).
                '::'.serialize($rootValue).
                '::'.Info::fetch()->configVersion.
                '::'.serialize($variables).
                ($operationName ? "::$operationName" : '');

            // Results for logged-in users can include their provisional drafts and depend on their permissions (such as
            // with `editable: true`, or authenticated schemas), so vary them by the user and their current permissions
            $user = $schema->user ?? currentUserElement();

            if ($user) {
                $cacheKey .= "::$user->id::".$this->userPermissionsHash($user);

                // Field layout user conditions are commonly based on the user’s groups as well
                $groupIds = array_map(fn (UserGroup $group): ?int => $group->id, $user->getGroups());
                sort($groupIds);
                $cacheKey .= '::'.implode(',', $groupIds);
            }

            // Preview tokens can swap in another user’s provisional drafts
            $previewUserId = Context::getHidden(Drafts::CONTEXT_PREVIEW_USER_ID);

            if ($previewUserId !== null && $previewUserId !== $user?->id) {
                $cacheKey .= "::provisional:$previewUserId";
            }
        } catch (Throwable $e) {
            report($e);
            $cacheKey = null;
        }

        return $cacheKey;
    }

    /** @return array<string, FieldDefinitionConfig> */
    protected function queryDefinitions(): array
    {
        return $this->operationDefinitions($this->gqlQueries->types(), 'getQueries');
    }

    /** @return array<string, FieldDefinitionConfig> */
    protected function mutationDefinitions(): array
    {
        return $this->operationDefinitions($this->gqlMutations->types(), 'getMutations');
    }

    /**
     * @return array<class-string<SingularTypeInterface>> the list of registered types.
     */
    private function _registerGqlTypes(): array
    {
        $types = $this->gqlTypes->types()->all();

        foreach ($types as $type) {
            /** @var class-string<SingularTypeInterface> $type */
            TypeLoader::registerType($type::getName(), "$type::getType");
        }

        return $types;
    }

    private function _registerGqlQueries(): void
    {
        $queries = $this->queryDefinitions();

        TypeLoader::registerType('Query', fn (): \GraphQL\Type\Definition\ObjectType => call_user_func(Query::class.'::getType', $queries));
    }

    private function _registerGqlMutations(): void
    {
        $mutations = $this->mutationDefinitions();

        TypeLoader::registerType('Mutation', fn (): \GraphQL\Type\Definition\ObjectType => call_user_func(Mutation::class.'::getType', $mutations));
    }

    /**
     * @param  iterable<class-string>  $providers
     * @return array<string, FieldDefinitionConfig>
     */
    private function operationDefinitions(iterable $providers, string $method): array
    {
        $definitions = [];

        foreach ($providers as $provider) {
            $definitions = array_merge($definitions, $provider::$method());
        }

        return $definitions;
    }

    /**
     * @return GqlDirective[]
     */
    private function _loadGqlDirectives(?GqlSchema $schema): array
    {
        /** @var class-string<Directive>[] $directiveClasses */
        $directiveClasses = $this->gqlDirectives
            ->forSchema($schema)
            ->all();

        $directives = GqlDirective::builtInDirectives();

        foreach ($directiveClasses as $class) {
            /** @var class-string<Directive> $class */
            $directives[] = $class::create();
        }

        return $directives;
    }

    /** @return array{SchemaComponents, SchemaComponents} */
    private function siteSchemaComponents(): array
    {
        $sites = Sites::getAllSites(true);
        $isMultiSite = Sites::isMultiSite();
        $queryComponents = [
            'settings.sites:read' => [
                'label' => t('Query for sites'),
                'authenticated' => true,
                'info' => t('Adds “{plural}” and “{singular}” queries, and a “{field}” field to elements.', [
                    'plural' => 'sites',
                    'singular' => 'site',
                    'field' => 'site',
                ]),
            ],
        ];

        foreach ($sites as $site) {
            $queryComponents["sites.{$site->uid}:read"] = [
                'label' => t('Query for elements in the “{site}” site', [
                    'site' => $site->getName(),
                ]),
                'authenticated' => fn (User $user): bool => ! $isMultiSite || $user->can("editSite:$site->uid"),
            ];
        }

        return [$queryComponents, []];
    }

    /** @return array{SchemaComponents, SchemaComponents} */
    private function elementSchemaComponents(): array
    {
        $queryComponents = [
            'elements.drafts:read' => [
                'label' => t('Query for element drafts'),
                'authenticated' => fn (User $user): bool => $user->can('accessCp'),
                ...Edition::get()->supportsReleases() ? [
                    'nested' => [
                        'elements.releases:read' => [
                            'label' => t('Query for releases'),
                            'authenticated' => fn (User $user): bool => $user->can('accessCp'),
                            'info' => t('Adds “{plural}” and “{singular}” queries, and a “{field}” field to drafts.', [
                                'plural' => 'releases',
                                'singular' => 'release',
                                'field' => 'release',
                            ]),
                        ],
                    ],
                ] : [],
            ],
            'elements.revisions:read' => [
                'label' => t('Query for element revisions'),
                'authenticated' => fn (User $user): bool => $user->can('accessCp'),
            ],
            'elements.inactive:read' => [
                'label' => t('Query for non-enabled elements'),
                'authenticated' => fn (User $user): bool => $user->can('accessCp'),
            ],
        ];

        return [$queryComponents, []];
    }

    /** @return array{SchemaComponents, SchemaComponents} */
    private function entrySchemaComponents(): array
    {
        $queryComponents = [];
        $mutationComponents = [];

        if (Sections::getAllSections()->isNotEmpty()) {
            $queryComponents['settings.sections:read'] = [
                'label' => t('Query for sections'),
                'authenticated' => fn (User $user): bool => $user->can('accessCp'),
                'info' => t('Adds “{plural}” and “{singular}” queries, and a “{field}” field to entries.', [
                    'plural' => 'sections',
                    'singular' => 'section',
                    'field' => 'section',
                ]),
            ];
        }

        if (EntryTypes::getAllEntryTypes()->isNotEmpty()) {
            $queryComponents['settings.entrytypes:read'] = [
                'label' => t('Query for entry types'),
                'authenticated' => fn (User $user): bool => $user->can('accessCp'),
                'info' => t('Adds “{plural}” and “{singular}” queries, and a “{field}” field to entries.', [
                    'plural' => 'entryTypes',
                    'singular' => 'entryType',
                    'field' => 'type',
                ]),
            ];
        }

        $singles = Sections::getSectionsByType(SectionType::Single);

        foreach ($singles as $section) {
            $name = t($section->name, category: 'site');
            $prefix = "sections.$section->uid";
            $queryComponents["$prefix:read"] = [
                'label' => t('Query for the “{name}” entry', ['name' => $name]),
                'authenticated' => fn (User $user): bool => $user->can("viewEntries:$section->uid"),
            ];
            $mutationComponents["$prefix:save"] = [
                'label' => t('Save the “{section}” entry', ['section' => $name]),
                'authenticated' => fn (User $user): bool => $user->can("saveEntries:$section->uid"),
            ];
        }

        foreach (Sections::getAllSections() as $section) {
            if ($section->type === SectionType::Single) {
                continue;
            }

            $name = t($section->name, category: 'site');
            $prefix = "sections.$section->uid";

            $queryComponents["$prefix:read"] = [
                'label' => t('Query for entries in the “{name}” section', ['name' => $name]),
                'authenticated' => fn (User $user): bool => $user->can("viewEntries:$section->uid"),
            ];

            $mutationComponents["$prefix:edit"] = [
                'label' => t('Edit entries in the “{name}” section', ['name' => $name]),
                'authenticated' => fn (User $user): bool => (
                    $user->can("createEntries:$section->uid") ||
                    $user->can("saveEntries:$section->uid") ||
                    $user->can("deleteEntries:$section->uid")
                ),
                'nested' => [
                    "$prefix:create" => [
                        'label' => t('Create entries in the “{section}” section', ['section' => $name]),
                        'authenticated' => fn (User $user): bool => $user->can("createEntries:$section->uid"),
                    ],
                    "$prefix:save" => [
                        'label' => t('Save entries in the “{section}” section', ['section' => $name]),
                        'authenticated' => fn (User $user): bool => $user->can("saveEntries:$section->uid"),
                    ],
                    "$prefix:delete" => [
                        'label' => t('Delete entries in the “{section}” section', ['section' => $name]),
                        'authenticated' => fn (User $user): bool => $user->can("deleteEntries:$section->uid"),
                    ],
                ],
            ];
        }

        // Add components for fields that manage nested entries
        $fieldsService = app(Fields::class);
        /** @var ElementContainerFieldInterface[] $fields */
        $fields = array_merge(...array_map(
            fn (string $type) => $fieldsService->getFieldsByType($type)->all(),
            $fieldsService->getNestedEntryFieldTypes()->all(),
        ));
        usort($fields, fn (
            ElementContainerFieldInterface $a,
            ElementContainerFieldInterface $b,
        ): int => $a::displayName() <=> $b::displayName());

        foreach ($fields as $field) {
            $name = t($field->name, category: 'site');
            $type = $field::displayName();
            $prefix = "nestedentryfields.$field->uid";

            $queryComponents["$prefix:read"] = [
                'label' => t('Query for entries in the “{name}” {type} field', [
                    'name' => $name,
                    'type' => $type,
                ]),
                'authenticated' => true,
            ];

            $mutationComponents["$prefix:edit"] = [
                'label' => t('Edit entries in the “{name}” {type} field', [
                    'name' => $name,
                    'type' => $type,
                ]),
                'authenticated' => true,
                'nested' => [
                    "$prefix:create" => [
                        'label' => t('Create entries in the “{section}” {type} field', [
                            'section' => $name, // todo: change to 'name'
                            'type' => $type,
                        ]),
                        'authenticated' => true,
                    ],
                    "$prefix:save" => [
                        'label' => t('Save entries in the “{section}” {type} field', [
                            'section' => $name, // todo: change to 'name'
                            'type' => $type,
                        ]),
                        'authenticated' => true,
                    ],
                    "$prefix:delete" => [
                        'label' => t('Delete entries in the “{section}” {type} field', [
                            'section' => $name, // todo: change to 'name'
                            'type' => $type,
                        ]),
                        'authenticated' => true,
                    ],
                ],
            ];
        }

        return [$queryComponents, $mutationComponents];
    }

    /** @return array{SchemaComponents, SchemaComponents} */
    private function assetSchemaComponents(): array
    {
        $queryComponents = [];
        $mutationComponents = [];

        $volumes = app(Volumes::class)->getAllVolumes();

        if ($volumes->isNotEmpty()) {
            $queryComponents['settings.volumes:read'] = [
                'label' => t('Query for volumes'),
                'authenticated' => fn (User $user): bool => $user->can('accessCp'),
                'info' => t('Adds “{plural}” and “{singular}” queries, and a “{field}” field to assets.', [
                    'plural' => 'volumes',
                    'singular' => 'volume',
                    'field' => 'volume',
                ]),
            ];

            foreach ($volumes as $volume) {
                $name = t($volume->name, category: 'site');
                $prefix = "volumes.$volume->uid";
                $queryComponents["$prefix:read"] = [
                    'label' => t('Query for assets in the “{name}” volume', ['name' => $name]),
                    'authenticated' => fn (User $user): bool => $user->can("viewAssets:$volume->uid"),
                ];
                $mutationComponents["$prefix:edit"] = [
                    'label' => t('Edit assets in the “{volume}” volume', ['volume' => $name]),
                    'authenticated' => fn (User $user): bool => (
                        $user->can("saveAssets:$volume->uid") ||
                        $user->can("deleteAssets:$volume->uid")
                    ),
                    'nested' => [
                        "$prefix:create" => [
                            'label' => t('Create assets in the “{volume}” volume', ['volume' => $name]),
                            'authenticated' => fn (User $user): bool => $user->can("saveAssets:$volume->uid"),
                        ],
                        "$prefix:save" => [
                            'label' => t('Modify assets in the “{volume}” volume', ['volume' => $name]),
                            'authenticated' => fn (User $user): bool => $user->can("saveAssets:$volume->uid"),
                        ],
                        "$prefix:delete" => [
                            'label' => t('Delete assets from the “{volume}” volume', ['volume' => $name]),
                            'authenticated' => fn (User $user): bool => $user->can("deleteAssets:$volume->uid"),
                        ],
                    ],
                ];
            }
        }

        return [$queryComponents, $mutationComponents];
    }

    /** @return array{SchemaComponents, SchemaComponents} */
    private function userSchemaComponents(): array
    {
        $queryComponents = [];

        if (Edition::get() === Edition::Solo) {
            $queryComponents['usergroups.solo:read'] = [
                'label' => t('View {type}', ['type' => User::lowerDisplayName()]),
                'authenticated' => fn (User $user): bool => $user->can('viewUsers'),
            ];
        } else {
            $userGroups = UserGroups::getAllGroups();

            if ($userGroups->isNotEmpty()) {
                $queryComponents['settings.usergroups:read'] = [
                    'label' => t('Query for user groups'),
                    'authenticated' => fn (User $user): bool => $user->can('viewUsers'),
                    'info' => t('Adds “{plural}” and “{singular}” queries, and a “{field}” field to users.', [
                        'plural' => 'userGroups',
                        'singular' => 'userGroup',
                        'field' => 'groups',
                    ]),
                ];
            }

            $queryComponents['usergroups.everyone:read'] = [
                'label' => t('Query for users'),
                'authenticated' => fn (User $user): bool => $user->can('viewUsers'),
            ];

            foreach ($userGroups as $userGroup) {
                $name = t($userGroup->name, category: 'site');
                $prefix = "usergroups.$userGroup->uid";
                $queryComponents["$prefix:read"] = [
                    'label' => t('Query for users in the “{name}” user group', ['name' => $name]),
                    'authenticated' => fn (User $user): bool => $user->can('viewUsers'),
                ];
            }
        }

        return [$queryComponents, []];
    }

    private function _createTokenQuery(): Builder
    {
        return DB::table(Table::GQLTOKENS)
            ->select([
                'id',
                'schemaId',
                'name',
                'accessToken',
                'enabled',
                'expiryDate',
                'lastUsed',
                'dateCreated',
                'uid',
            ]);
    }

    private function _createSchemaQuery(): Builder
    {
        return DB::table(Table::GQLSCHEMAS)
            ->select([
                'id',
                'name',
                'scope',
                'isPublic',
                'uid',
            ]);
    }

    private function _getPublicSchema(): ?GqlSchema
    {
        $result = $this->_createSchemaQuery()->where('isPublic', true)->first();

        return $result ? new GqlSchema((array) $result) : null;
    }

    private function _createPublicSchema(): GqlSchema
    {
        $schemaUid = Str::uuid()->toString();
        $publicSchema = new GqlSchema([
            'name' => 'Public Schema',
            'uid' => $schemaUid,
            'isPublic' => true,
        ]);

        $this->saveSchema($publicSchema, false);

        return $publicSchema;
    }

    private function getSchemaModel(string $uid): GqlSchemaModel
    {
        return GqlSchemaModel::findByUid($uid) ?? new GqlSchemaModel;
    }

    private function _saveTokenInternal(GqlToken $token): void
    {
        $isNewToken = ! $token->id;

        if ($isNewToken) {
            $tokenModel = new GqlTokenModel;
        } else {
            $tokenModel = GqlTokenModel::find($token->id) ?? new GqlTokenModel;
        }

        $tokenModel->name = $token->name;
        $tokenModel->enabled = $token->enabled;
        $tokenModel->expiryDate = \CraftCms\Cms\Support\Query::prepareDateForDb($token->expiryDate);
        $tokenModel->lastUsed = \CraftCms\Cms\Support\Query::prepareDateForDb($token->lastUsed);
        $tokenModel->schemaId = $token->schemaId;

        if ($token->accessToken) {
            $tokenModel->accessToken = $token->accessToken;
        }

        $tokenModel->save();
        $token->id = $tokenModel->id;
        $token->uid = $tokenModel->uid;
    }
}
