<?php

declare(strict_types=1);

use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\FuncCall\CompactToVariablesRector;
use Rector\CodingStyle\Rector\Assign\SplitDoubleAssignRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;
use Rector\Php74\Rector\If_\IfToNullCoalescingAssignRector;
use Rector\Php85\Rector\Property\AddOverrideAttributeToOverriddenPropertiesRector;
use Rector\Php84\Rector\Param\ExplicitNullableParamTypeRector;
use Rector\Php80\Rector\FuncCall\ClassOnObjectRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEmptyNullableObjectToAssertInstanceofRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsToSameRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureNeverReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/bootstrap',
        __DIR__ . '/legacy',
        __DIR__ . '/routes',
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/tests-laravel',
    ])
    ->withSkip([
        __DIR__ . '/legacy/config/mimeTypes.php',
        __DIR__ . '/legacy/icons/index.php',
        __DIR__ . '/legacy/views',
        __DIR__ . '/tests/_craft',
        __DIR__ . '/tests/_data',
        __DIR__ . '/tests/_output',
        __DIR__ . '/tests/_support/_generated',

        // console docblocks are read for the CLI help
        RemoveUselessParamTagRector::class => [
            __DIR__ . '/legacy/console',
        ],
        RemoveUselessReturnTagRector::class => [
            __DIR__ . '/legacy/console',
        ],
        RemoveUselessVarTagRector::class => [
            __DIR__ . '/legacy/console',
        ],

        // the action items are only typed in a docblock, a native type would reject the others
        AddArrowFunctionReturnTypeRector::class => [
            __DIR__ . '/legacy/console/Controller.php',
        ],

        // the macros are bound to the element query, not to the mixin that $this refers to here
        ClosureReturnTypeRector::class => [
            __DIR__ . '/src/Mixins/ElementQueryMixin.php',
        ],

        // checks that App::silence() handles a callback without a return type
        AddClosureVoidReturnTypeWhereNoReturnRector::class => [
            __DIR__ . '/tests-laravel/Legacy/helpers/AppHelperTest.php',
        ],
    ])
    // Rector caches in memory on CI by default. A file cache lets the CI workflow restore it between runs.
    ->withCache(cacheClass: FileCacheStorage::class)
    ->withRules([
        AddArrowFunctionReturnTypeRector::class,
        AddClosureNeverReturnTypeRector::class,
        AddClosureParamTypeForArrayMapRector::class,
        AddClosureVoidReturnTypeWhereNoReturnRector::class,
        AddOverrideAttributeToOverriddenPropertiesRector::class,
        AddVoidReturnTypeWhereNoReturnRector::class,
        AssertEmptyNullableObjectToAssertInstanceofRector::class,
        AssertEqualsToSameRector::class,
        ClassOnObjectRector::class,
        ClosureReturnTypeRector::class,
        CompactToVariablesRector::class,
        ExplicitNullableParamTypeRector::class,
        IfToNullCoalescingAssignRector::class,
        PreferPHPUnitThisCallRector::class,
        RemoveUselessParamTagRector::class,
        RemoveUselessReturnTagRector::class,
        RemoveUselessVarTagRector::class,
        SplitDoubleAssignRector::class,
    ]);
