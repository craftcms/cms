<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Policies\AddressPolicy;
use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\Policies\AssetPolicy;
use CraftCms\Cms\Asset\Policies\VolumeFolderPolicy;
use CraftCms\Cms\Element\Policies\ElementPolicy;
use CraftCms\Cms\Entry\Policies\EntryPolicy;
use CraftCms\Cms\Field\Policies\ContentBlockPolicy;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Release\Policies\ReleasePolicy;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Structure\Policies\StructurePolicy;
use CraftCms\Cms\User\Policies\UserPolicy;
use CraftCms\Cms\User\UserPermissions;
use CraftCms\Cms\User\Users;
use CraftCms\Cms\View\DeltaRegistry;
use CraftCms\Cms\View\HtmlStack;
use CraftCms\Cms\View\InputNamespace;
use CraftCms\Cms\View\PageLifecycle;
use CraftCms\Cms\View\TemplateHooks;

it('binds operation-local services as scoped', function (string $class): void {
    $first = app($class);

    expect(app($class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app($class))->not->toBe($first);
})->with([
    'assets' => [Assets::class],
    'address policy' => [AddressPolicy::class],
    'asset policy' => [AssetPolicy::class],
    'volume folder policy' => [VolumeFolderPolicy::class],
    'content block policy' => [ContentBlockPolicy::class],
    'element policy' => [ElementPolicy::class],
    'entry policy' => [EntryPolicy::class],
    'release policy' => [ReleasePolicy::class],
    'structure policy' => [StructurePolicy::class],
    'user policy' => [UserPolicy::class],
    'GQL execution' => [Gql::class],
    'route tokens' => [RouteTokens::class],
    'users' => [Users::class],
    'user permissions' => [UserPermissions::class],
    'delta registry' => [DeltaRegistry::class],
    'HTML stack' => [HtmlStack::class],
    'input namespace' => [InputNamespace::class],
    'page lifecycle' => [PageLifecycle::class],
    'template hooks' => [TemplateHooks::class],
]);
