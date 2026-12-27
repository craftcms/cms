<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter;

use craft\base\Event as YiiEvent;
use craft\base\FieldLayoutComponent;
use CraftCms\Cms\Asset\Data\FolderCriteria as AssetFolderCriteria;
use CraftCms\Cms\Asset\Data\Volume as AssetVolume;
use CraftCms\Cms\Asset\Data\VolumeFolder as AssetVolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Element\Actions\ElementAction;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Filesystem\Data\FsListing as FilesystemFsListing;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Data\GqlToken;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\Data\ImageTransformIndex;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Yii2Adapter\Behavior\LegacyBehaviorCatalog;
use CraftCms\Yii2Adapter\Behavior\LegacyBehaviorCompatibility;
use CraftCms\Yii2Adapter\Behavior\Mixins\LegacyBehaviorMixin;
use CraftCms\Yii2Adapter\LooseEnds\LegacyUsage;
use CraftCms\Yii2Adapter\Mixins\AssetMixin;
use CraftCms\Yii2Adapter\Mixins\ElementMixin;
use CraftCms\Yii2Adapter\Mixins\ElementQueryMixin;
use CraftCms\Yii2Adapter\Mixins\FieldLayoutMixin;
use CraftCms\Yii2Adapter\Mixins\ImageTransformIndexMixin;
use CraftCms\Yii2Adapter\Mixins\NestedElementManagerMixin;
use CraftCms\Yii2Adapter\Mixins\UserMixin;
use CraftCms\Yii2Adapter\Mixins\ValidateMixin;
use CraftCms\Yii2Adapter\Mixins\VolumeMixin;
use Illuminate\Foundation\Application;

readonly class CompatibilityMixins
{
    public function register(): void
    {
        foreach (LegacyBehaviorCatalog::registrations() as $class => $legacyClasses) {
            foreach ($legacyClasses as $legacyClass) {
                LegacyBehaviorCompatibility::register($class, $legacyClass);
            }
        }

        Field::macro('trigger', function($name, mixed $event = null): void {
            LegacyUsage::record('Field-trigger', 'Calling ->trigger on a Field is deprecated. Switch to component events instead.');

            $event ??= new YiiEvent();

            YiiEvent::trigger($this, $name, $event);
        });

        Application::macro('isEphemeral', function(): bool {
            LegacyUsage::record('app()->isEphemeral()', '`app()->isEphemeral()` is deprecated. Craft no longer changes its behavior based on `CRAFT_EPHEMERAL`, so check whether the path you write to is writable instead.');

            return Env::parseBoolean('$CRAFT_EPHEMERAL') === true;
        });

        foreach ([BaseRelationField::class, Matrix::class] as $fieldClass) {
            $fieldClass::macro('setShowCardsInGrid', function(mixed $value): void {
            });
        }

        foreach (LegacyBehaviorCatalog::mixinTargets() as $class) {
            $class::mixin(new LegacyBehaviorMixin());
        }

        ElementAction::mixin(new ValidateMixin());
        Element::mixin(new ValidateMixin());
        Element::mixin(new ElementMixin());
        Field::mixin(new ValidateMixin());
        FieldLayoutComponent::mixin(new ValidateMixin());
        ElementQuery::mixin(new ElementQueryMixin());
        FieldLayout::mixin(new FieldLayoutMixin());
        User::mixin(new UserMixin());
        Asset::mixin(new AssetMixin());
        NestedElementManager::mixin(new NestedElementManagerMixin());
        AssetFolderCriteria::mixin(new ValidateMixin());
        AssetVolume::mixin(new ValidateMixin());
        AssetVolume::mixin(new VolumeMixin());
        AssetVolumeFolder::mixin(new ValidateMixin());
        FilesystemFsListing::mixin(new ValidateMixin());
        GqlSchema::mixin(new ValidateMixin());
        GqlToken::mixin(new ValidateMixin());
        Widget::mixin(new ValidateMixin());
        ImageTransform::mixin(new ValidateMixin());
        ImageTransformIndex::mixin(new ValidateMixin());
        ImageTransformIndex::mixin(new ImageTransformIndexMixin());

        app()->booted(function(): void {
            LegacyBehaviorCompatibility::registerDefinedBehaviorMethodsFromRegisteredEvents();
        });
    }
}
