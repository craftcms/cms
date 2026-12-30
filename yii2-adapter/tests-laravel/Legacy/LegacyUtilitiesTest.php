<?php

declare(strict_types=1);

use craft\utilities\DbBackup as LegacyDbBackup;
use craft\utilities\PhpInfo as LegacyPhpInfo;
use CraftCms\Cms\Utility\Utilities\DbBackup;
use CraftCms\Cms\Utility\Utilities\PhpInfo;

it('shows the core utilities’ UI from their legacy classes', function(): void {
    expect(LegacyPhpInfo::ui())->toEqual(PhpInfo::ui())
        ->and(LegacyDbBackup::ui())->toEqual(DbBackup::ui())
        ->and(LegacyDbBackup::form())->toEqual(DbBackup::form())
        ->and(LegacyDbBackup::form())->not->toBeNull();
});

it('renders the core utilities’ UI as HTML from their legacy classes', function(): void {
    $action = preg_quote(htmlspecialchars(DbBackup::form()->action), '/');

    expect(LegacyDbBackup::contentHtml())
        ->toMatch("/<form method=\"post\" action=\"$action\"[^>]*>.*name=\"downloadBackup\".*<button type=\"submit\" class=\"btn submit\"[^>]*>.*<\\/button>.*<\\/form>/s");
});
