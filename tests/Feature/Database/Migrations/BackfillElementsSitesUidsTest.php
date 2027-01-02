<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

it('gives each element site row saved with a uid of 0 its own UUID', function () {
    $existingId = DB::table(Table::ELEMENTS_SITES)->where('elementId', User::findOne()->id)->value('id');
    $existingUid = DB::table(Table::ELEMENTS_SITES)->where('id', $existingId)->value('uid');

    // More rows than one chunk, so a backfill that skips rows after its first chunk leaves some behind.
    $now = now()->format('Y-m-d H:i:s');
    DB::table(Table::ELEMENTS)->insert(array_fill(0, 1001, [
        'type' => 'BackfillTestElement',
        'dateCreated' => $now,
        'dateUpdated' => $now,
    ]));
    $siteId = Sites::getPrimarySite()->id;
    DB::table(Table::ELEMENTS_SITES)->insert(
        DB::table(Table::ELEMENTS)->where('type', 'BackfillTestElement')->pluck('id')
            ->map(fn (int $elementId): array => [
                'elementId' => $elementId,
                'siteId' => $siteId,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => '0',
            ])
            ->all(),
    );

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_06_000000_backfill_elements_sites_uids.php';
    $migration->up();

    $uids = DB::table(Table::ELEMENTS_SITES)->pluck('uid', 'id');

    expect($existingUid)->toBeUuid()
        ->and($uids[$existingId])->toBe($existingUid)
        ->and($uids->filter(fn (string $uid): bool => $uid === '0'))->toBeEmpty()
        ->and($uids->unique())->toHaveCount($uids->count())
        ->and($uids->every(fn (string $uid) => Str::isUuid($uid)))->toBeTrue();
});
