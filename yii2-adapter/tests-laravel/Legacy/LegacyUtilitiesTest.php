<?php

declare(strict_types=1);

use craft\utilities\DbBackup as LegacyDbBackup;
use craft\utilities\PhpInfo as LegacyPhpInfo;
use CraftCms\Cms\Utility\Utilities\DbBackup;
use CraftCms\Cms\Utility\Utilities\PhpInfo;

it('shows the core utilities’ UI from their legacy classes', function() {
    expect(LegacyPhpInfo::ui())->toEqual(PhpInfo::ui())
        ->and(LegacyDbBackup::ui())->toEqual(DbBackup::ui())
        ->and(LegacyDbBackup::form())->toEqual(DbBackup::form())
        ->and(LegacyDbBackup::form())->not->toBeNull();
});
