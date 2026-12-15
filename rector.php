<?php

declare(strict_types=1);

use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\CodeQuality\Rector\Identical\FlipTypeControlToUseExclusiveTypeRector;
use Rector\CodeQuality\Rector\If_\ObjectExplicitBoolCompareRector;
use Rector\CodeQuality\Rector\If_\SimplifyIfReturnBoolRector;
use Rector\CodeQuality\Rector\Isset_\IssetOnPropertyObjectToPropertyExistsRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\If_\RemoveDeadIfBlockRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullNamedArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector;
use Rector\DeadCode\Rector\Plus\RemoveDeadZeroAndOneOperationRector;
use Rector\DeadCode\Rector\Return_\RemoveDeadConditionAboveReturnRector;
use Rector\EarlyReturn\Rector\If_\ChangeIfElseValueAssignToEarlyReturnRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php80\Rector\Catch_\RemoveUnusedVariableInCatchRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\FuncCall\ClassOnObjectRector;
use Rector\Php80\Rector\Switch_\ChangeSwitchToMatchRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Php81\Rector\MethodCall\RemoveReflectionSetAccessibleCallsRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\Php84\Rector\Param\ExplicitNullableParamTypeRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\YieldDataProviderRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\AddInstanceofAssertForNullableArgumentRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsToSameRector;
use Rector\PHPUnit\CodeQuality\Rector\StmtsAwareInterface\DeclareStrictTypesTestsRector;
use Rector\PHPUnit\PHPUnit100\Rector\Class_\StaticDataProviderClassMethodRector;
use Rector\Privatization\Rector\Class_\FinalizeTestCaseClassRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddParamArrayDocblockBasedOnCallableNativeFuncCallRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\AddParamArrayDocblockFromDimFetchAccessRector;
use Rector\TypeDeclarationDocblocks\Rector\Property\MergePhpstanDocTagIntoNativeRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/lib',
        __DIR__ . '/src',
        __DIR__ . '/tests/functional',
        __DIR__ . '/tests/unit',
    ])
    ->withSkip([
        __DIR__ . '/src/icons/index.php',

        // somehow craft\web AssetManager refer with Yii parent AssetManager class
        // autoload may need to be bootstrapped to early load some child classes
        RemoveExtraParametersRector::class,

        // macro usage, make phpstan notice
        ClosureToArrowFunctionRector::class => [
            __DIR__ . '/src/base/ApplicationTrait.php',
        ],

        // the original identity is null on purpose
        AddInstanceofAssertForNullableArgumentRector::class => [
            __DIR__ . '/tests/unit/services/SitesTest.php',
        ],

        // keep the current test style
        DeclareStrictTypesTestsRector::class,
        FinalizeTestCaseClassRector::class,
        PreferPHPUnitThisCallRector::class,
        YieldDataProviderRector::class,

        // keeps the $html .= ...; return $html; style and its trailing comments
        SimplifyUselessVariableRector::class,

        // implementers inherit this @param type
        RemoveUselessParamTagRector::class => [
            __DIR__ . '/src/elements/conditions/ElementConditionRuleInterface.php',
        ],

        // + 0 turns -0.0 into 0.0
        RemoveDeadZeroAndOneOperationRector::class => [
            __DIR__ . '/src/fields/data/ColorData.php',
        ],

        // $e is used after the catch
        RemoveUnusedVariableInCatchRector::class => [
            __DIR__ . '/src/helpers/DateTimeHelper.php',
        ],

        // query count() returns a string on MySQL, getElevatedSessionTimeout() returns false
        AssertEqualsToSameRector::class => [
            __DIR__ . '/tests/unit/services/GcTest.php',
            __DIR__ . '/tests/unit/web/UserTest.php',
        ],

        // keeps explicit null args
        RemoveNullArgOnNullDefaultParamRector::class,
        RemoveNullNamedArgOnNullDefaultParamRector::class,

        // PHPStan needs the @var hint above the return
        RemoveNonExistingVarAnnotationRector::class => [
            __DIR__ . '/src/elements/db/ElementQuery.php',
            __DIR__ . '/src/log/MonologTarget.php',
        ],

        // PHPStan needs the @var hint inside the case
        ChangeSwitchToMatchRector::class => [
            __DIR__ . '/src/elements/Entry.php',
        ],

        // event handlers - off() finds a handler by ===, each first-class callable is a new Closure
        ArrayToFirstClassCallableRector::class => [
            __DIR__ . '/src/behaviors/DraftBehavior.php',
            __DIR__ . '/src/behaviors/RevisionBehavior.php',
            __DIR__ . '/src/console/controllers/ProjectConfigController.php',
            __DIR__ . '/src/fields/Matrix.php',
            __DIR__ . '/src/queue/Queue.php',
            __DIR__ . '/src/records/Field.php',
            __DIR__ . '/src/services/Deprecator.php',
            __DIR__ . '/src/services/ProjectConfig.php',
            __DIR__ . '/tests/unit/controllers/DashboardControllerTest.php',
            __DIR__ . '/tests/unit/services/NestedEntryDraftNewSiteTest.php',
            // tests array callables on purpose
            __DIR__ . '/tests/unit/web/twig/ExtensionTest.php',
        ],

        // the key access does not cover every caller, e.g. list options or by-ref params
        AddParamArrayDocblockFromDimFetchAccessRector::class => [
            __DIR__ . '/src/db/mysql/QueryBuilder.php',
            __DIR__ . '/src/db/pgsql/QueryBuilder.php',
            __DIR__ . '/src/elements/db/ElementQuery.php',
            __DIR__ . '/src/helpers/ArrayHelper.php',
            __DIR__ . '/src/helpers/FileHelper.php',
        ],

        // Entry passes any elements to the trait method
        AddParamArrayDocblockBasedOnCallableNativeFuncCallRector::class => [
            __DIR__ . '/src/base/NestedElementTrait.php',
        ],

        // promotion would rename constructor params, drop @since tags or section comments
        ClassPropertyAssignToConstructorPromotionRector::class => [
            __DIR__ . '/src/base/MemoizableArray.php',
            __DIR__ . '/src/elements/db/ElementQuery.php',
            __DIR__ . '/src/errors/FieldNotFoundException.php',
            __DIR__ . '/src/fields/data/ColorData.php',
            __DIR__ . '/src/fields/data/OptionData.php',
            __DIR__ . '/src/gql/base/MutationResolver.php',
            __DIR__ . '/src/search/SearchQuery.php',
            __DIR__ . '/src/test/console/CommandTest.php',
            __DIR__ . '/src/test/mockclasses/ToString.php',
        ],

        // adds strict types to hundreds of files, better handled separately
        SafeDeclareStrictTypesRector::class,

        // keep private static methods static
        LocallyCalledStaticMethodToNonStaticRector::class,

        // turn null checks into instanceof in hundreds of places, better handled separately
        FlipTypeControlToUseExclusiveTypeRector::class,
        ObjectExplicitBoolCompareRector::class,

        // passes the exception code along, it can be a string, e.g. in PDOException
        ThrowWithPreviousExceptionRector::class,

        // isset() also covers uninitialized typed properties and magic properties
        IssetOnPropertyObjectToPropertyExistsRector::class,

        // keep the order of named arguments
        SortCallLikeNamedArgsRector::class,

        // the typed properties can be uninitialized, empty() covers that
        SimplifyEmptyCheckOnEmptyArrayRector::class => [
            __DIR__ . '/src/elements/Entry.php',
            __DIR__ . '/src/services/Search.php',
            __DIR__ . '/src/web/BaseSpreadsheetResponseFormatter.php',
            __DIR__ . '/src/web/CsvResponseFormatter.php',
        ],

        // PHPStan needs the $result variable for the static return type
        ChangeIfElseValueAssignToEarlyReturnRector::class => [
            __DIR__ . '/src/base/Element.php',
        ],

        // the parent method has no return type
        SimplifyIfReturnBoolRector::class => [
            __DIR__ . '/src/controllers/GraphqlController.php',
        ],
    ])
    // Rector caches in memory on CI by default. A file cache lets the CI workflow restore it between runs.
    ->withCache(cacheClass: FileCacheStorage::class)
    ->withPhpSets(php80: true)
    ->withTypeCoverageLevel(6)
    ->withPreparedSets(deadCode: true, codeQuality: true, phpunitCodeQuality: true)
    ->withRules([
        AddParamArrayDocblockBasedOnCallableNativeFuncCallRector::class,
        AddParamArrayDocblockFromDimFetchAccessRector::class,
        ClassOnObjectRector::class,
        ArrayToFirstClassCallableRector::class,
        ClosureReturnTypeRector::class,
        ExplicitNullableParamTypeRector::class,
        MergePhpstanDocTagIntoNativeRector::class,
        ReadOnlyClassRector::class,
        ReadOnlyPropertyRector::class,
        RemoveDeadConditionAboveReturnRector::class,
        RemoveDeadIfBlockRector::class,
        RemoveReflectionSetAccessibleCallsRector::class,
        RemoveUnusedPrivateMethodParameterRector::class,
        RemoveUnusedPromotedPropertyRector::class,
        RemoveUnusedVariableAssignRector::class,
        StaticDataProviderClassMethodRector::class,
    ]);
