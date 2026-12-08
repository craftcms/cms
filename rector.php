<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector;
use Rector\DeadCode\Rector\Plus\RemoveDeadZeroAndOneOperationRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php80\Rector\FuncCall\ClassOnObjectRector;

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
    ])
    ->withPhpSets(php74: true)
    ->withTypeCoverageLevel(6)
    ->withDeadCodeLevel(30)
    ->withRules([
        ClassOnObjectRector::class,
    ]);
