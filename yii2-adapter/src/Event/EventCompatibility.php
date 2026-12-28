<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Event;

use Craft;
use craft\base\Element;
use craft\base\Field as LegacyField;
use craft\controllers\AssetsController;
use craft\controllers\ElementsController;
use craft\controllers\UsersController;
use craft\db\Connection;
use craft\elements\Asset;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\EditionChangeEvent;
use craft\helpers\Assets;
use craft\helpers\Cp as CpHelper;
use craft\imagetransforms\ImageTransformer;
use craft\models\FieldLayout;
use craft\services\Addresses;
use craft\services\Assets as LegacyAssets;
use craft\services\Auth;
use craft\services\Dashboard;
use craft\services\Drafts;
use craft\services\Elements;
use craft\services\Entries;
use craft\services\Fields;
use craft\services\Fs;
use craft\services\Gc;
use craft\services\Gql as LegacyGql;
use craft\services\Icons;
use craft\services\ImageTransforms;
use craft\services\Plugins as LegacyPlugins;
use craft\services\ProjectConfig as LegacyProjectConfig;
use craft\services\Revisions;
use craft\services\Routes;
use craft\services\Search as LegacySearch;
use craft\services\Sites;
use craft\services\Structures;
use craft\services\UserGroups;
use craft\services\UserPermissions;
use craft\services\Users;
use craft\services\Utilities;
use craft\services\Volumes;
use craft\utilities\AssetIndexes;
use craft\utilities\ClearCaches;
use craft\web\Application;
use craft\web\twig\variables\Cp;
use craft\web\View;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition\Events\EditionChanged;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\View\TemplateCacheCollectors;
use CraftCms\DependencyAwareCache\Events\TagsInvalidated;
use CraftCms\Yii2Adapter\IdentityWrapper;
use CraftCms\Yii2Adapter\Shared\Concerns\LegacyEventConstants;
use CraftCms\Yii2Adapter\View\LegacyAssetBundleCollector;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use yii\caching\TagDependency as YiiTagDependency;

readonly class EventCompatibility
{
    public function boot(): void
    {
        app(BulkOpDeferralBridge::class)->boot();

        /**
         * Elements
         */
        Element::registerEvents();
        Asset::registerEvents();
        Entry::registerEvents();
        new NestedElementManagerEventCompatibility()->boot();
        User::registerEvents();
        ElementQuery::registerEvents();

        /**
         * FieldLayouts
         */
        LegacyEventConstants::registerEvents();
        FieldLayout::registerEvents();

        /**
         * Fields
         */
        LegacyField::registerEvents();

        /**
         * Helpers
         */
        Assets::registerEvents();
        CpHelper::registerEvents();

        /**
         * Services
         */
        Addresses::registerEvents();
        LegacyAssets::registerEvents();
        Auth::registerEvents();
        Connection::registerEvents();
        Drafts::registerEvents();
        Elements::registerEvents();
        Entries::registerEvents();
        Fields::registerEvents();
        Fs::registerEvents();
        Gc::registerEvents();
        Icons::registerEvents();
        LegacyGql::registerEvents();
        LegacySearch::registerEvents();
        Dashboard::registerEvents();
        LegacyPlugins::registerEvents();
        LegacyProjectConfig::registerEvents();
        Revisions::registerEvents();
        Routes::registerEvents();
        Sites::registerEvents();
        Structures::registerEvents();
        UserGroups::registerEvents();
        UserPermissions::registerEvents();
        Users::registerEvents();
        View::registerEvents();
        Volumes::registerEvents();
        ImageTransforms::registerEvents();
        ImageTransformer::registerEvents();

        /**
         * Controllers
         */
        AssetsController::registerEvents();
        UsersController::registerEvents();
        ElementsController::registerEvents();

        /**
         * Utilities
         */
        AssetIndexes::registerEvents();
        ClearCaches::registerEvents();

        /**
         * Variables
         */
        Cp::registerEvents();

        Event::listen(function(EditionChanged $event): void {
            /** @var Application $craft */
            $craft = app('Craft');

            // Fire an 'afterEditionChange' event
            if (!$craft->hasEventHandlers(Application::EVENT_AFTER_EDITION_CHANGE)) {
                return;
            }

            $craft->trigger(Application::EVENT_AFTER_EDITION_CHANGE, new EditionChangeEvent([
                'oldEdition' => $event->oldEdition->value,
                'newEdition' => $event->newEdition->value,
            ]));
        });

        Event::listen(function(Authenticated $event): void {
            if ($event->guard !== Cms::config()->security->getAuthGuard()) {
                return;
            }

            // The guard may hold the user model rather than its element, and
            // IdentityWrapper copies an element's public properties.
            $user = $event->user instanceof CraftUser ? $event->user->asElement() : $event->user;
            app('Craft')->getUser()->setIdentity(new IdentityWrapper($user));
        });

        Event::listen(function(Login $event): void {
            if ($event->guard !== Cms::config()->security->getAuthGuard()) {
                return;
            }

            // The guard may hold the user model rather than its element, and
            // IdentityWrapper copies an element's public properties.
            $user = $event->user instanceof CraftUser ? $event->user->asElement() : $event->user;
            app('Craft')->getUser()->setIdentity(new IdentityWrapper($user));
        });

        Event::listen(Logout::class, function(Logout $event): void {
            if ($event->guard !== Cms::config()->security->getAuthGuard()) {
                return;
            }

            app('Craft')->getUser()->setIdentity(null);
        });

        Event::listen(function(TagsInvalidated $event): void {
            YiiTagDependency::invalidate(Craft::$app->getCache(), $event->tags);
        });

        app(TemplateCacheCollectors::class)->register(LegacyAssetBundleCollector::class);

        LegacyGqlEvents::register();
    }

    /** @internal */
    public function finalizeRegistrationEvents(): void
    {
        LegacyField::finalizeRegistrationEvents();
        Auth::finalizeRegistrationEvents();
        Elements::finalizeRegistrationEvents();
        Fields::finalizeRegistrationEvents();
        Fs::finalizeRegistrationEvents();
        Dashboard::finalizeRegistrationEvents();
        UserPermissions::finalizeRegistrationEvents();
        View::finalizeRegistrationEvents();
        ImageTransforms::finalizeRegistrationEvents();
    }
}
