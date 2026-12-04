<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\DatabaseServiceProvider;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    config()->set('cache.stores.craft-database', ['driver' => 'database', 'table' => 'cache']);
    config()->set('cache.default', 'craft-database');
});

afterEach(function () {
    Cms::setIsInstalled();
});

it('uses the array cache store instead of a database one until Craft is installed', function (bool $installed, string $store) {
    Cms::setIsInstalled($installed);

    app()->register(DatabaseServiceProvider::class, force: true);

    expect(Cache::getStore())->toBeInstanceOf($store);
})->with([
    'not installed' => [false, ArrayStore::class],
    'installed' => [true, DatabaseStore::class],
]);
