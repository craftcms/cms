<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementCaches;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\Yii2Adapter\Cache;
use CraftCms\Yii2Adapter\Tests\TestCase;
use yii\base\InvalidCallException;

uses(TestCase::class);

test('Yii and Craft share ownership of legacy collections', function(): void {
    $elements = Craft::$app->getElements();
    $caches = app(ElementCaches::class);
    $elements->startCollectingCacheInfo();
    $caches->collectCacheTags(['outer']);
    $caches->startCollectingCacheInfo();
    $elements->collectCacheTags(['inner']);

    expect($elements->stopCollectingCacheInfo()[0]->tags)->toBe(['inner'])
        ->and($caches->stopCollectingCacheInfo()[0]->tags)->toBe(['outer', 'inner'])
        ->and(fn() => $elements->stopCollectingCacheInfo())->toThrow(InvalidCallException::class);
});

test('values set with a native dependency are read back until it is invalidated', function(): void {
    $cache = new Cache(['keyPrefix' => 'adapter-test']);

    $cache->set('probe', 'hello', 60, new TagDependency('adapter-cache-test'));

    expect($cache->get('probe'))->toBe('hello')
        ->and($cache->exists('probe'))->toBeTrue()
        ->and($cache->multiGet(['probe', 'missing']))->toBe(['probe' => 'hello', 'missing' => false]);

    TagDependency::invalidate('adapter-cache-test');

    expect($cache->get('probe'))->toBeFalse()
        ->and($cache->exists('probe'))->toBeFalse()
        ->and($cache->multiGet(['probe']))->toBe(['probe' => false]);
});
