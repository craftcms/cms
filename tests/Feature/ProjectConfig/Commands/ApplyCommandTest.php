<?php

declare(strict_types=1);

use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\Artisan;

it('labels each applied path with the kind of change', function (): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set('applyTestUpdated.value', 'yaml');
    $projectConfig->set('applyTestAdded.value', 'yaml');
    $projectConfig->regenerateExternalConfig();

    $projectConfig->muteEvents = true;
    $projectConfig->set('applyTestUpdated.value', 'db');
    $projectConfig->remove('applyTestAdded');
    $projectConfig->set('applyTestRemoved.value', 'db');
    $projectConfig->muteEvents = false;
    $projectConfig->saveModifiedConfigData();

    $exitCode = Artisan::call('craft:project-config:apply');

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())
        ->toContain('⇂ adding applyTestAdded ')
        ->toContain('⇂ updating applyTestUpdated ')
        ->toContain('⇂ removing applyTestRemoved ');
});
