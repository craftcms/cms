<?php

declare(strict_types=1);

use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\Catch_\CatchExceptionNameMatchingTypeRector;
use Rector\CodingStyle\Rector\ClassMethod\MakeInheritedMethodVisibilitySameAsParentRector;
use Rector\CodingStyle\Rector\FuncCall\StrictArraySearchRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\Class_\RemoveParentDelegatingClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\If_\RemoveDeadIfBlockRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullNamedArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector;
use Rector\DeadCode\Rector\Plus\RemoveDeadZeroAndOneOperationRector;
use Rector\DeadCode\Rector\Return_\RemoveDeadConditionAboveReturnRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php80\Rector\Catch_\RemoveUnusedVariableInCatchRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\Switch_\ChangeSwitchToMatchRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\YieldDataProviderRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\AddInstanceofAssertForNullableArgumentRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsToSameRector;
use Rector\PHPUnit\CodeQuality\Rector\StmtsAwareInterface\DeclareStrictTypesTestsRector;
use Rector\PHPUnit\PHPUnit100\Rector\Class_\StaticDataProviderClassMethodRector;
use Rector\Privatization\Rector\Class_\FinalizeTestCaseClassRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddParamArrayDocblockBasedOnCallableNativeFuncCallRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstReturnsRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNeverTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNullableTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictConstantReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictFluentReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictNativeCallRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictNewArrayRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictParamRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedCallRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnUnionTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StringReturnTypeFromStrictStringReturnsRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrowFunctionParamArrayWhereDimFetchRector;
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

        // PHPStan needs the $result variable for the static return type
        \Rector\EarlyReturn\Rector\If_\ChangeIfElseValueAssignToEarlyReturnRector::class => [
            __DIR__ . '/src/base/Element.php',
        ],

        // query count() returns a string on MySQL, getElevatedSessionTimeout() returns false
        AssertEqualsToSameRector::class => [
            __DIR__ . '/tests/unit/services/GcTest.php',
            __DIR__ . '/tests/unit/web/UserTest.php',
        ],

        // the anonymous adapter mirrors the private helpers that adapters written before 5.13 copied from EntryAdapter
        RemoveUnusedPrivateMethodParameterRector::class => [
            __DIR__ . '/tests/unit/mcp/EntryAdapterTest.php',
        ],

        // the keys are mcp/sdk 0.9 class names, which only exist as the aliases this file registers
        \Rector\Php55\Rector\String_\StringClassNameToClassConstantRector::class => [
            __DIR__ . '/src/mcp/legacy-sdk-aliases.php',
        ],

        // the parent method has no return type
        \Rector\CodeQuality\Rector\If_\SimplifyIfReturnBoolRector::class => [
            __DIR__ . '/src/controllers/GraphqlController.php',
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

        // the typed properties can be uninitialized, empty() covers that
        \Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector::class => [
            __DIR__ . '/src/elements/Entry.php',
            __DIR__ . '/src/services/Search.php',
            __DIR__ . '/src/web/BaseSpreadsheetResponseFormatter.php',
            __DIR__ . '/src/web/CsvResponseFormatter.php',
        ],

        // the overrides document the supported statuses
        RemoveParentDelegatingClassMethodRector::class => [
            __DIR__ . '/src/elements/db/EntryQuery.php',
            __DIR__ . '/src/elements/db/UserQuery.php',
        ],

        // return types on public and protected methods would break plugin classes that override them without one
        AddVoidReturnTypeWhereNoReturnRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        ReturnTypeFromStrictNewArrayRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        StringReturnTypeFromStrictStringReturnsRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        ReturnTypeFromStrictFluentReturnRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        ReturnNullableTypeRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        ReturnUnionTypeRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        ReturnTypeFromStrictNativeCallRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        ReturnTypeFromStrictParamRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        ReturnTypeFromStrictTypedCallRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
        BoolReturnTypeFromBooleanConstReturnsRector::class => [
            __DIR__ . '/src/fieldlayoutelements/Heading.php',
            __DIR__ . '/src/fieldlayoutelements/Markdown.php',
            __DIR__ . '/src/fieldlayoutelements/Template.php',
            __DIR__ . '/src/fieldlayoutelements/Tip.php',
            __DIR__ . '/src/models/FieldLayoutTab.php',
        ],
        ReturnTypeFromStrictConstantReturnRector::class => [
            __DIR__ . '/src/fieldlayoutelements/Heading.php',
            __DIR__ . '/src/fieldlayoutelements/Markdown.php',
            __DIR__ . '/src/fieldlayoutelements/Template.php',
            __DIR__ . '/src/fieldlayoutelements/Tip.php',
            __DIR__ . '/src/models/FieldLayoutTab.php',
        ],

        // protected methods that plugin classes can override, and values that come from plugins and saved settings
        StrictArrayParamDimFetchRector::class => [
            __DIR__ . '/lib/ar-softdelete/src/SoftDeleteQueryBehavior.php',
            __DIR__ . '/src/fields/Table.php',
            __DIR__ . '/src/markdown/SafeLinkTrait.php',
            __DIR__ . '/src/models/FieldLayout.php',
        ],

        // param types are guessed from docblocks and inner calls, callers pass other types too
        AddArrayFunctionClosureParamTypeRector::class,
        AddArrowFunctionParamArrayWhereDimFetchRector::class,

        // keep the short $e names
        CatchExceptionNameMatchingTypeRector::class,

        // keep class names in messages as plain text
        UseClassKeywordForClassNameResolutionRector::class,

        // plugin classes can call the methods with wider visibility
        MakeInheritedMethodVisibilitySameAsParentRector::class,

        // compares values of mixed types, e.g. numeric array keys or ids from the database
        StrictArraySearchRector::class => [
            __DIR__ . '/src/controllers/ElementIndexSettingsController.php',
            __DIR__ . '/src/fields/Table.php',
            __DIR__ . '/src/helpers/Cp.php',
            __DIR__ . '/tests/unit/services/AssetsTest.php',
        ],

        // prompt validators get 2 arguments, is_numeric() accepts only 1
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class => [
            __DIR__ . '/src/console/controllers/SetupController.php',
        ],

        // the constructor sets the properties by a dynamic name
        // the tests set the properties in _before(), which PHPStan doesn't allow for readonly properties
        ReadOnlyPropertyRector::class => [
            __DIR__ . '/src/models/FsListing.php',
            __DIR__ . '/tests/unit/elements/DeletionBlockersTest.php',
            __DIR__ . '/tests/unit/mcp/ChangeWarningsTest.php',
        ],

        // never on public methods would break plugin classes that override them
        ReturnNeverTypeRector::class => [
            __DIR__ . '/lib',
            __DIR__ . '/src',
        ],
    ])
    // Rector caches in memory on CI by default. A file cache lets the CI workflow restore it between runs.
    ->withCache(cacheClass: FileCacheStorage::class)
    ->withRules([
        \Rector\CodeQuality\Rector\If_\ArrayExplicitBoolCompareRector::class,
        \Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector::class,
    ])
    ->withPhpSets(php82: true)
    ->withRules([
        \Rector\CodeQuality\Rector\FuncCall\ArrayMergeOfNonArraysToSimpleArrayRector::class,
        \Rector\CodeQuality\Rector\FuncCall\ChangeArrayPushToArrayAssignRector::class,
        \Rector\CodeQuality\Rector\Assign\CombinedAssignRector::class,
        \Rector\CodeQuality\Rector\FuncCall\CompactToVariablesRector::class,
        \Rector\CodeQuality\Rector\Class_\ConvertStaticToSelfRector::class,
        \Rector\CodeQuality\Rector\Concat\DirnameDirConcatStringToDirectStringPathRector::class,
        \Rector\CodeQuality\Rector\ClassMethod\InlineArrayReturnAssignRector::class,
    ])
    ->withConfiguredRule(\Rector\Renaming\Rector\FuncCall\RenameFunctionRector::class, [
        'join' => 'implode',
    ])
    ->withRules([
        \Rector\EarlyReturn\Rector\If_\ChangeIfElseValueAssignToEarlyReturnRector::class,
        \Rector\EarlyReturn\Rector\Return_\PreparedValueToEarlyReturnRector::class,
        \Rector\EarlyReturn\Rector\If_\RemoveAlwaysElseRector::class,
        \Rector\CodeQuality\Rector\Switch_\SingularSwitchToIfRector::class,
    ])
    ->withPreparedSets(deadCode: true, codingStyle: true, typeDeclarations: true, phpunitCodeQuality: true)
    ->withRules([
        \Rector\Instanceof_\Rector\Ternary\FlipNegatedTernaryInstanceofRector::class,
        \Rector\CodeQuality\Rector\Expression\InlineIfToExplicitIfRector::class,
        \Rector\CodeQuality\Rector\FuncCall\InlineIsAInstanceOfRector::class,
        \Rector\CodeQuality\Rector\LogicalAnd\LogicalToBooleanRector::class,
        \Rector\CodeQuality\Rector\BooleanNot\NegatedAndsToPositiveOrsRector::class,
        \Rector\CodeQuality\Rector\BooleanAnd\RepeatedAndNotEqualToNotInArrayRector::class,
        \Rector\CodeQuality\Rector\BooleanOr\RepeatedOrEqualToInArrayRector::class,
        \Rector\CodeQuality\Rector\BooleanNot\SimplifyDeMorganBinaryRector::class,
        \Rector\CodeQuality\Rector\If_\SimplifyIfReturnBoolRector::class,
        \Rector\CodeQuality\Rector\Equal\UseIdenticalOverEqualWithSameTypeRector::class,
    ])
    ->withRules([
        AddParamArrayDocblockBasedOnCallableNativeFuncCallRector::class,
        AddParamArrayDocblockFromDimFetchAccessRector::class,
        MergePhpstanDocTagIntoNativeRector::class,
        RemoveDeadConditionAboveReturnRector::class,
        RemoveDeadIfBlockRector::class,
        RemoveUnusedPrivateMethodParameterRector::class,
        RemoveUnusedPromotedPropertyRector::class,
        RemoveUnusedVariableAssignRector::class,
        StaticDataProviderClassMethodRector::class,
    ]);
