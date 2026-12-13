<?php

declare(strict_types=1);

use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector;
use Rector\DeadCode\Rector\Plus\RemoveDeadZeroAndOneOperationRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php80\Rector\Catch_\RemoveUnusedVariableInCatchRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\FuncCall\ClassOnObjectRector;
use Rector\Php80\Rector\Switch_\ChangeSwitchToMatchRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\YieldDataProviderRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\AddInstanceofAssertForNullableArgumentRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertCompareOnCountableWithMethodToAssertCountRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsToSameRector;
use Rector\PHPUnit\CodeQuality\Rector\StmtsAwareInterface\DeclareStrictTypesTestsRector;
use Rector\Privatization\Rector\Class_\FinalizeTestCaseClassRector;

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

        // handled in separate pull-requests
        AssertEqualsToSameRector::class,
        AssertCompareOnCountableWithMethodToAssertCountRector::class,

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

        // PHPStan needs these @var hints
        RemoveNonExistingVarAnnotationRector::class => [
            __DIR__ . '/src/elements/db/ElementQuery.php',
            __DIR__ . '/src/log/MonologTarget.php',
        ],

        // + 0 turns -0.0 into 0.0
        RemoveDeadZeroAndOneOperationRector::class => [
            __DIR__ . '/src/fields/data/ColorData.php',
        ],

        // handled in a separate pull-request
        ChangeSwitchToMatchRector::class,

        // $e is used after the catch
        RemoveUnusedVariableInCatchRector::class => [
            __DIR__ . '/src/helpers/DateTimeHelper.php',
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
    ])
    // Rector caches in memory on CI by default. A file cache lets the CI workflow restore it between runs.
    ->withCache(cacheClass: FileCacheStorage::class)
    ->withPhpSets(php80: true)
    ->withTypeCoverageLevel(6)
    ->withDeadCodeLevel(30)
    ->withPreparedSets(phpunitCodeQuality: true)
    ->withRules([
        ClassOnObjectRector::class,
    ]);
