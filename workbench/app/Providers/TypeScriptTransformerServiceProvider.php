<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use CraftCms\Cms\Ai\Assistant\Data\ElementParams;
use CraftCms\Cms\Ai\Assistant\Data\Proposal;
use CraftCms\Cms\Asset\Data\UploadResult;
use CraftCms\Cms\Condition\ConditionBuilderPayload;
use CraftCms\Cms\Condition\ConditionRulePayload;
use CraftCms\Cms\Condition\Enums\GroupOperator;
use CraftCms\Cms\Cp\CommandPalette\CommandPaletteItem;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Data\NavNode;
use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Cp\Data\NotificationData;
use CraftCms\Cms\Dashboard\Data\WidgetData;
use CraftCms\Cms\Dashboard\Data\WidgetTypeData;
use CraftCms\Cms\Element\Data\NestedElementCard;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Data\EntryTypeIndexData;
use CraftCms\Cms\Filesystem\Data\UploadSessionData;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Data\GqlToken;
use CraftCms\Cms\Http\ViewModels\AssetIndexViewModel;
use CraftCms\Cms\Http\ViewModels\ContentIndexViewModel;
use CraftCms\Cms\Http\ViewModels\EntryIndexViewModel;
use CraftCms\Cms\Http\ViewModels\FieldEditViewModel;
use CraftCms\Cms\Http\ViewModels\ImportPlanEditViewModel;
use CraftCms\Cms\Http\ViewModels\ReleaseViewModel;
use CraftCms\Cms\Http\ViewModels\UserAddressesViewModel;
use CraftCms\Cms\Http\ViewModels\UserIndexViewModel;
use CraftCms\Cms\Http\ViewModels\UserPasskeysViewModel;
use CraftCms\Cms\Http\ViewModels\UserPermissionsViewModel;
use CraftCms\Cms\Http\ViewModels\UserPreferencesViewModel;
use CraftCms\Cms\Http\ViewModels\UserSignInProvidersViewModel;
use CraftCms\Cms\Http\ViewModels\UserTokensViewModel;
use CraftCms\Cms\Http\ViewModels\WorkflowEditViewModel;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Import\Data\CompoundMappingColumn;
use CraftCms\Cms\Import\Data\FieldMappingSetting;
use CraftCms\Cms\Import\Data\ImportPlanIndexData;
use CraftCms\Cms\Import\Data\ImportStep;
use CraftCms\Cms\Import\Data\MappingColumn;
use CraftCms\Cms\Import\Data\MappingColumnGroup;
use CraftCms\Cms\Import\Data\MappingValues;
use CraftCms\Cms\Import\Data\NestedMappingPayload;
use CraftCms\Cms\Import\Data\SourceColumn;
use CraftCms\Cms\Import\Data\StepMappingPayload;
use CraftCms\Cms\Import\Data\StepUiPayload;
use CraftCms\Cms\Release\Data\AttachedReleaseData;
use CraftCms\Cms\Release\Data\ReleaseDetailData;
use CraftCms\Cms\Release\Data\ReleaseItemData;
use CraftCms\Cms\Release\Data\ReleaseReadiness;
use CraftCms\Cms\Release\Data\ReleaseSummaryData;
use CraftCms\Cms\Release\Enums\ReleaseStatus;
use CraftCms\Cms\Route\Data\Route;
use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Enums\CreateActionPosition;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiPayload;
use CraftCms\Cms\Update\Data\UpdaterState;
use CraftCms\Cms\Update\Data\Updates;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\User\Data\PermissionGroup;
use CraftCms\Cms\User\Data\UserSettings;
use CraftCms\Cms\View\HtmlFragment;
use CraftCms\Cms\Workflow\Data\WorkflowDraftReviewData;
use CraftCms\Cms\Workflow\Data\WorkflowReviewData;
use CraftCms\Cms\Workflow\Data\WorkflowStageData;
use CraftCms\Cms\Workflow\Enums\WorkflowStatus;
use DateTimeInterface;
use Spatie\LaravelTypeScriptTransformer\TypeScriptTransformerApplicationServiceProvider;
use Spatie\TypeScriptTransformer\Transformers\EnumTransformer;
use Spatie\TypeScriptTransformer\TypeScriptTransformerConfigFactory;
use Workbench\App\TypeScript\ClassListClassTransformer;
use Workbench\App\TypeScript\ClassListTransformedProvider;
use Workbench\App\TypeScript\ExportedNamespaceWriter;
use Workbench\App\TypeScript\ViewModelTransformer;

class TypeScriptTransformerServiceProvider extends TypeScriptTransformerApplicationServiceProvider
{
    protected function configure(TypeScriptTransformerConfigFactory $config): void
    {
        $config
            ->outputDirectory(dirname(__DIR__, 3).'/resources/js/generated')
            ->writer(new ExportedNamespaceWriter('types.d.ts'))
            ->replaceType(DateTimeInterface::class, 'string')
            ->provider(new ClassListTransformedProvider(
                [
                    ElementParams::class,
                    Proposal::class,
                    UploadResult::class,
                    UploadSessionData::class,
                    GqlSchema::class,
                    GqlToken::class,
                    ImageTransform::class,
                    ImportPlanIndexData::class,
                    FieldMappingSetting::class,
                    MappingColumn::class,
                    CompoundMappingColumn::class,
                    MappingColumnGroup::class,
                    MappingValues::class,
                    NestedMappingPayload::class,
                    SourceColumn::class,
                    ImportStep::class,
                    StepUiPayload::class,
                    StepMappingPayload::class,
                    EntryType::class,
                    EntryTypeIndexData::class,
                    NestedElementCard::class,
                    ChoicePresentation::class,
                    ControlMode::class,
                    CreateActionPosition::class,
                    ControlPayload::class,
                    ConditionBuilderPayload::class,
                    ConditionRulePayload::class,
                    AttachedReleaseData::class,
                    ReleaseDetailData::class,
                    ReleaseItemData::class,
                    ReleaseReadiness::class,
                    ReleaseSummaryData::class,
                    ReleaseStatus::class,
                    GroupOperator::class,
                    UiPayload::class,
                    WidgetData::class,
                    WidgetTypeData::class,
                    NodePayload::class,
                    ActionItem::class,
                    NavItem::class,
                    NavNode::class,
                    CommandPaletteItem::class,
                    NotificationButtonData::class,
                    NotificationData::class,
                    Permission::class,
                    PermissionGroup::class,
                    Route::class,
                    Updates::class,
                    UpdaterState::class,
                    HtmlFragment::class,
                    AssetIndexViewModel::class,
                    ContentIndexViewModel::class,
                    ReleaseViewModel::class,
                    EntryIndexViewModel::class,
                    FieldEditViewModel::class,
                    ImportPlanEditViewModel::class,
                    UserAddressesViewModel::class,
                    UserIndexViewModel::class,
                    UserPasskeysViewModel::class,
                    UserPermissionsViewModel::class,
                    UserPreferencesViewModel::class,
                    UserSettings::class,
                    UserSignInProvidersViewModel::class,
                    UserTokensViewModel::class,
                    WorkflowEditViewModel::class,
                    WorkflowDraftReviewData::class,
                    WorkflowReviewData::class,
                    WorkflowStageData::class,
                    WorkflowStatus::class,
                ],
                [
                    new EnumTransformer,
                    new ViewModelTransformer,
                    new ClassListClassTransformer,
                ],
            ));
    }
}
