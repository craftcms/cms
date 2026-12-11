<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\SchedulerHeartbeat;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Support\Facades\Context;

uses(DatabaseTestCase::class);

it('returns the info row through the legacy application, ignoring columns the legacy model lacks', function() {
    app(SchedulerHeartbeat::class)->record();
    Context::forgetHidden('craft.info');

    expect(Craft::$app->getInfo()->schemaVersion)->toBe(Cms::SCHEMA_VERSION);
});
