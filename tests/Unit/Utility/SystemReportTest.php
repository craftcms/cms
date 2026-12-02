<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\Utility\Utilities\SystemReport;

it('lists each requirement with a status icon', function () {
    $payload = app(UiResolver::class)->resolve(SystemReport::ui(), new UiContext)->jsonSerialize();

    expect(array_column($payload['nodes'], 'uid'))
        ->toBe(['application-info', 'plugins', 'aliases', 'requirements']);

    $requirements = collect($payload['nodes'][3]['children'])->firstWhere('uid', 'requirements-table');

    expect($requirements['props']['rows'])->not->toBeEmpty()
        ->each(function ($row) {
            $row->status->color->toBeIn(['success', 'warning', 'danger']);
            $row->memo->toHaveKey('html');
        });
});
