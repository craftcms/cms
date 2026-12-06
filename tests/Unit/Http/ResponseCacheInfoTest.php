<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Http\ResponseCacheInfo;
use CraftCms\Cms\Support\Facades\CacheTags;

it('has no cache info until it starts collecting', function () {
    $cacheInfo = app(ResponseCacheInfo::class);

    app(ElementCaches::class)->startCollectingCacheInfo();
    CacheTags::add('a');
    app(ElementCaches::class)->setCacheExpiryDate(now()->addHour());

    expect($cacheInfo->getTags())->toBe([])
        ->and($cacheInfo->getExpiryDate())->toBeNull();
});

it('reports the tags and earliest expiry date collected until it stops', function () {
    $this->freezeSecond();
    $cacheInfo = app(ResponseCacheInfo::class);
    $cacheInfo->start();

    CacheTags::add(['a', '', 'b']);
    CacheTags::add('a');
    app(ElementCaches::class)->setCacheExpiryDate(now()->addMinutes(20));
    app(ElementCaches::class)->setCacheExpiryDate(now()->addMinutes(10));

    expect($cacheInfo->getTags())->toBe(['a', 'b'])
        ->and($cacheInfo->getExpiryDate()?->getTimestamp())->toBe(now()->addMinutes(10)->getTimestamp());

    $cacheInfo->stop();

    expect($cacheInfo->getTags())->toBe([])
        ->and($cacheInfo->getExpiryDate())->toBeNull();
});

it('includes tags from collections still open inside the response', function () {
    $cacheInfo = app(ResponseCacheInfo::class);
    $cacheInfo->start();
    CacheTags::add('page');

    app(ElementCaches::class)->startCollectingCacheInfo();
    CacheTags::add('inner');

    expect($cacheInfo->getTags())->toEqualCanonicalizing(['page', 'inner']);

    app(ElementCaches::class)->stopCollectingCacheInfo();

    expect($cacheInfo->getTags())->toEqualCanonicalizing(['page', 'inner']);
});

it('closes collections left open inside it when it stops', function () {
    $cacheInfo = app(ResponseCacheInfo::class);
    $cacheInfo->start();
    app(ElementCaches::class)->startCollectingCacheInfo();

    $cacheInfo->stop();

    expect(app(ElementCaches::class)->isCollectingCacheInfo())->toBeFalse();
});
