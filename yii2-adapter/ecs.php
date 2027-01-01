<?php

use craft\ecs\SetList;
use PhpCsFixer\Fixer\ControlStructure\YodaStyleFixer;
use PhpCsFixer\Fixer\FunctionNotation\FunctionDeclarationFixer;
use PhpCsFixer\Fixer\LanguageConstruct\IsNullFixer;
use PhpCsFixer\Fixer\Phpdoc\NoEmptyPhpdocFixer;
use PhpCsFixer\Fixer\Phpdoc\NoSuperfluousPhpdocTagsFixer;
use PhpCsFixer\Fixer\Phpdoc\PhpdocTrimFixer;
use Symplify\EasyCodingStandard\Config\ECSConfig;

return static function (ECSConfig $ecsConfig): void {
    $ecsConfig->paths([
        __DIR__ . '/bootstrap',
        __DIR__ . '/legacy',
        __DIR__ . '/tests',
        __FILE__,
    ]);
    $ecsConfig->skip([
        __DIR__ . '/tests/unit/helpers/typecast',
        __DIR__ . '/legacy/services/Gc.php',
        __DIR__ . '/legacy/base/ApplicationTrait.php',
        __DIR__ . '/legacy/behaviors/BaseRevisionBehavior.php',
        __DIR__ . '/legacy/behaviors/DraftBehavior.php',
        __DIR__ . '/legacy/behaviors/RevisionBehavior.php',

        // console docblocks are read for the CLI help
        NoSuperfluousPhpdocTagsFixer::class => [
            __DIR__ . '/legacy/console',
        ],
    ]);

    $ecsConfig->parallel();
    $ecsConfig->sets([SetList::CRAFT_CMS_4]);
    $ecsConfig->ruleWithConfiguration(FunctionDeclarationFixer::class, [
        'closure_function_spacing' => FunctionDeclarationFixer::SPACING_ONE,
    ]);
    $ecsConfig->ruleWithConfiguration(YodaStyleFixer::class, [
        'equal' => false,
        'identical' => false,
        'less_and_greater' => false,
    ]);
    $ecsConfig->rules([
        IsNullFixer::class,
        NoEmptyPhpdocFixer::class,
        PhpdocTrimFixer::class,
    ]);
    $ecsConfig->ruleWithConfiguration(NoSuperfluousPhpdocTagsFixer::class, [
        'allow_mixed' => true,
        'remove_inheritdoc' => true,
    ]);
};
