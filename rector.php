<?php

declare(strict_types=1);

use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodeQuality\Rector\FuncCall\CompactToVariablesRector;
use Rector\CodeQuality\Rector\If_\ArrayExplicitBoolCompareRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\Property\RemoveDefaultValueFromAssignedPropertyRector;
use Rector\DeadCode\Rector\PropertyProperty\RemoveNullPropertyInitializationRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php74\Rector\Property\RestoreDefaultNullToNullableTypePropertyRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictNewArrayRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureNeverReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayAnyAllClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrowFunctionParamArrayWhereDimFetchRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayReduceRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;
use RectorLaravel\Rector\ArrayDimFetch\EnvVariableToEnvHelperRector;
use RectorLaravel\Rector\Class_\AnonymousMigrationsRector;
use RectorLaravel\Rector\FuncCall\AppToResolveRector;
use RectorLaravel\Rector\MethodCall\ReplaceServiceContainerCallArgRector;
use RectorLaravel\Rector\MethodCall\ResponseHelperCallToJsonResponseRector;
use RectorLaravel\Rector\MethodCall\UseComponentPropertyWithinCommandsRector;
use RectorLaravel\Set\LaravelSetList;

return RectorConfig::configure()
    ->withParallel(maxNumberOfProcess: 4)
    ->withPaths([
        __DIR__.'/database',
        __DIR__.'/routes',
        __DIR__.'/src',
        __DIR__.'/tests',
        __DIR__.'/workbench',
    ])
    ->withCache(
        // ensure file system caching is used instead of in-memory
        cacheDirectory: '/tmp/rector',
        // specify a path that works locally as well as on CI job runners
        cacheClass: FileCacheStorage::class
    )
    ->withSkip([
        RemoveEmptyClassMethodRector::class => [
            // Migrators, queues and MCP discovery call these methods by name, even when they're empty.
            __DIR__.'/src/Database/Migrations',
            __DIR__.'/tests',
        ],
        RestoreDefaultNullToNullableTypePropertyRector::class => [
            // Uninitialized response properties represent omitted fields rather than explicit nulls.
            __DIR__.'/src/Asset/Data/UploadResult.php',
        ],
        AnonymousMigrationsRector::class => [
            __DIR__.'/src/Database/Migrations/BaseContentRefactorMigration.php',
            __DIR__.'/src/Database/Migrations/BaseEntryTypeMergeMigration.php',
            __DIR__.'/src/Database/Migrations/BaseFieldMergeMigration.php',
            __DIR__.'/src/Database/Migrations/Install.php',
        ],
        ReplaceServiceContainerCallArgRector::class => [
            // `db.transactions` isn't aliased to its class, and tests bind their own transactions manager to the key
            __DIR__.'/src/Element/ElementLocks.php',
            __DIR__.'/src/Structure/Structures.php',
        ],
        EnvVariableToEnvHelperRector::class => [
            __DIR__.'/src/Utility/Utilities/PhpInfo.php',
        ],
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class => [
            __DIR__.'/src/Http/Mixins/SessionMixin.php',
            // the arrow function is rebound via ->call($field, ...) below, so $this->searchKeywords()
            // must stay lazily resolved rather than being turned into a first-class callable bound to the test case
            __DIR__.'/tests/Feature/Field/MarkdownFieldTest.php',
        ],
        ArrayToFirstClassCallableRector::class => [
            // the array callable is deliberately not a Closure, to test that non-Closure callables are rejected
            __DIR__.'/tests/Unit/Twig/Extensions/ArrayTwigExtensionTest.php',
        ],
        RemoveExtraParametersRector::class => [
            // forwards route middleware parameters to host StartSession subclasses whose handle() accepts more than Laravel's
            __DIR__.'/src/Http/Middleware/StartLazySession.php',
        ],
        ClosureToArrowFunctionRector::class => [
            // constant expressions allow closures but not arrow functions
            __DIR__.'/src/Gql/Attributes/Gql.php',
        ],
        AddVoidReturnTypeWhereNoReturnRector::class => [
            // the untyped compile() is the deprecation the test expects Craft to log
            __DIR__.'/tests/Unit/Twig/Twig4DeprecationsTest.php',
        ],
        AddArrayAnyAllClosureParamTypeRector::class => [
            // the items are only typed in a docblock, other types are passed too
            __DIR__.'/src/Gql/GqlHelper.php',
        ],
        AddArrayFunctionClosureParamTypeRector::class => [
            // the items are only typed in a docblock, other types are passed too
            __DIR__.'/src/Condition/BaseElementSelectConditionRule.php',
            __DIR__.'/src/Element/Elements.php',
            __DIR__.'/src/Element/Jobs/PropagateElements.php',
            __DIR__.'/src/Element/Jobs/ReplaceRelations.php',
            __DIR__.'/src/Entry/Elements/Entry.php',
            __DIR__.'/src/Http/ViewModels/ContentIndexViewModel.php',
            __DIR__.'/src/Mcp/CapabilityRegistry.php',
            __DIR__.'/src/Section/Data/Section.php',
            __DIR__.'/tests/Feature/Entry/Elements/EntryValidationTest.php',
            __DIR__.'/tests/Feature/Mcp/OAuthTest.php',
        ],
        AddClosureParamTypeForArrayMapRector::class => [
            // the items are only typed in a docblock, other types are passed too
            __DIR__.'/src/Condition/BaseElementSelectConditionRule.php',
            __DIR__.'/src/Mcp/CapabilityRegistry.php',
            __DIR__.'/src/Section/Data/Section.php',
        ],
        // tests follow in a separate pull-request
        AddArrowFunctionReturnTypeRector::class => [__DIR__.'/tests'],
        NarrowObjectReturnTypeRector::class => [__DIR__.'/tests'],
        ReturnTypeFromStrictNewArrayRector::class => [__DIR__.'/tests'],
        AddClosureNeverReturnTypeRector::class => [__DIR__.'/tests'],
        AddClosureVoidReturnTypeWhereNoReturnRector::class => [__DIR__.'/tests'],
        ClosureReturnTypeRector::class => [__DIR__.'/tests'],
        AddArrowFunctionParamArrayWhereDimFetchRector::class => [__DIR__.'/tests'],
        AppToResolveRector::class,
        RemoveDefaultValueFromAssignedPropertyRector::class,
        RemoveNullPropertyInitializationRector::class,
        StringClassNameToClassConstantRector::class => [
            __DIR__.'/src/Console/PromptTask.php',
            // The keys are mcp/sdk 0.9 class names, which only exist as the aliases this file registers
            __DIR__.'/src/Mcp/legacy-sdk-aliases.php',
            // A cancelled experiment's cleanup still runs these after the classes they name are gone
            __DIR__.'/src/Experiment/Migrations',
        ],
    ])
    ->withSkipPath(__DIR__.'/tests/Fixtures/Import/*')
    ->withSets([
        LaravelSetList::LARAVEL_130_WITHOUT_ATTRIBUTES,
        LaravelSetList::LARAVEL_ARRAYACCESS_TO_METHOD_CALL,
        LaravelSetList::LARAVEL_ARRAY_STR_FUNCTION_TO_STATIC_CALL,
        LaravelSetList::LARAVEL_CODE_QUALITY,
        LaravelSetList::LARAVEL_COLLECTION,
        LaravelSetList::LARAVEL_CONTAINER_STRING_TO_FULLY_QUALIFIED_NAME,
        LaravelSetList::LARAVEL_FACADE_ALIASES_TO_FULL_NAMES,
        LaravelSetList::LARAVEL_TESTING,
        LaravelSetList::LARAVEL_TYPE_DECLARATIONS,
    ])
    ->withRules([
        CompactToVariablesRector::class,
        AddArrowFunctionReturnTypeRector::class,
        NarrowObjectReturnTypeRector::class,
        ReturnTypeFromStrictNewArrayRector::class,
        AddClosureNeverReturnTypeRector::class,
        AddClosureVoidReturnTypeWhereNoReturnRector::class,
        ClosureReturnTypeRector::class,
        AddArrowFunctionParamArrayWhereDimFetchRector::class,
        AddVoidReturnTypeWhereNoReturnRector::class,
        SafeDeclareStrictTypesRector::class,
        ResponseHelperCallToJsonResponseRector::class,
        UseComponentPropertyWithinCommandsRector::class,
        ArrayExplicitBoolCompareRector::class,
        SimplifyEmptyCheckOnEmptyArrayRector::class,
        AddArrayAnyAllClosureParamTypeRector::class,
        AddArrayFunctionClosureParamTypeRector::class,
        AddClosureParamTypeForArrayMapRector::class,
        AddClosureParamTypeForArrayReduceRector::class,
    ])
    ->withPreparedSets(
        deadCode: true,
        privatization: true,
        earlyReturn: true,
    )
    ->withPhpSets(php85: true);
