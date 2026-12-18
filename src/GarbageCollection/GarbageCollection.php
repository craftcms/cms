<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection;

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Console\SchedulerHeartbeat;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Elements\ContentBlock;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedDraftsAndRevisions;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedFieldLayouts;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedForeignKeyRows;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedNestedElements;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedRelations;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedSearchIndexes;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedSearchIndexJobs;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedStructureElements;
use CraftCms\Cms\GarbageCollection\Actions\DeletePartialElements;
use CraftCms\Cms\GarbageCollection\Actions\DeletePointlessChangeData;
use CraftCms\Cms\GarbageCollection\Actions\DeleteStaleAiConversations;
use CraftCms\Cms\GarbageCollection\Actions\DeleteStaleBulkOpData;
use CraftCms\Cms\GarbageCollection\Actions\DeleteStaleElementActivity;
use CraftCms\Cms\GarbageCollection\Actions\DeleteStaleNotifications;
use CraftCms\Cms\GarbageCollection\Actions\DeleteStaleOAuthData;
use CraftCms\Cms\GarbageCollection\Actions\DeleteTrashedAssetFiles;
use CraftCms\Cms\GarbageCollection\Actions\DeleteUnsupportedSiteEntries;
use CraftCms\Cms\GarbageCollection\Actions\FireRunEvent;
use CraftCms\Cms\GarbageCollection\Actions\GarbageCollectionAction;
use CraftCms\Cms\GarbageCollection\Actions\HardDelete;
use CraftCms\Cms\GarbageCollection\Actions\HardDeleteElements;
use CraftCms\Cms\GarbageCollection\Actions\HardDeleteStructures;
use CraftCms\Cms\GarbageCollection\Actions\HardDeleteVolumes;
use CraftCms\Cms\GarbageCollection\Actions\PurgeExpiredActivity;
use CraftCms\Cms\GarbageCollection\Actions\PurgePendingUsers;
use CraftCms\Cms\GarbageCollection\Actions\PurgeUnsavedDrafts;
use CraftCms\Cms\GarbageCollection\Actions\RemoveEmptyTempFolders;
use CraftCms\Cms\GarbageCollection\Actions\RemoveExpiredUploads;
use CraftCms\Cms\GarbageCollection\Actions\RemoveStaleExportData;
use CraftCms\Cms\GarbageCollection\Actions\RemoveStaleImportData;
use CraftCms\Cms\GarbageCollection\Jobs\RunGarbageCollection;
use CraftCms\Cms\Queue\Models\JobProgress;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Lottery;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @since 6.0.0
 */
class GarbageCollection
{
    /**
     * @var int The number of items that should be deleted in a single batch.
     */
    public const int CHUNK_SIZE = 10_000;

    /**
     * @var int the probability (parts per million) that garbage collection (GC) should be performed
     *          on a request while Laravel’s scheduler isn’t running. Defaults to 10, meaning 0.001% chance.
     *          While the scheduler is running, GC runs daily instead.
     *
     * This number should be between 0 and 1000000. A value 0 means no GC will be performed at all unless forced.
     */
    public int $probability = 10;

    /**
     * @var bool whether [[hardDelete()]] should delete *all* soft-deleted rows,
     *           rather than just the ones that were deleted long enough ago to be ready
     *           for hard-deletion per the <config5:softDeleteDuration> config setting.
     */
    public bool $deleteAllTrashed = false;

    /**
     * @var bool Whether CLI output should be muted.
     */
    public bool $silent = false;

    /**
     * @var ?OutputInterface The output to use when garbage collection is run from a console command.
     */
    public ?OutputInterface $output = null;

    public function __construct(
        private readonly ElementCaches $elementCaches,
    ) {}

    /**
     * Possibly runs garbage collection.
     *
     * @param  bool  $force  Whether garbage collection should be forced. If left as `false`, then
     *                       garbage collection will only run if a random condition passes, factoring in [[probability]].
     */
    public function run(bool $force = false): void
    {
        if (! $force && ! $this->shouldRun()) {
            return;
        }

        $this->runActions([
            PurgeUnsavedDrafts::class,
            PurgePendingUsers::class,
            DeleteStaleElementActivity::class,
            PurgeExpiredActivity::class,
            DeleteStaleBulkOpData::class,
            DeleteStaleNotifications::class,
            DeleteStaleAiConversations::class,
            DeleteStaleOAuthData::class,

            // elements should always go first
            HardDeleteElements::class,
            [HardDelete::class, [
                'tables' => [
                    Table::ENTRYTYPES,
                    Table::EXPORT_PLANS,
                    Table::FIELDS,
                    Table::IMPORT_PLANS,
                    Table::SECTIONS,
                ],
            ]],
            [DeletePartialElements::class, ['elementType' => Address::class, 'table' => Table::ADDRESSES]],
            [DeletePartialElements::class, ['elementType' => Asset::class, 'table' => Table::ASSETS]],
            [DeletePartialElements::class, ['elementType' => ContentBlock::class, 'table' => Table::CONTENTBLOCKS]],
            [DeletePartialElements::class, ['elementType' => Entry::class, 'table' => Table::ENTRIES]],
            [DeletePartialElements::class, ['elementType' => User::class, 'table' => Table::USERS]],
            DeleteTrashedAssetFiles::class,
            [DeleteOrphanedFieldLayouts::class, ['elementType' => Asset::class, 'table' => Table::VOLUMES]],
            [DeleteOrphanedFieldLayouts::class, ['elementType' => Entry::class, 'table' => Table::ENTRYTYPES]],
            DeleteUnsupportedSiteEntries::class,
            [DeleteOrphanedNestedElements::class, ['elementType' => Address::class, 'table' => Table::ADDRESSES]],
            [DeleteOrphanedNestedElements::class, ['elementType' => ContentBlock::class, 'table' => Table::CONTENTBLOCKS]],
            [DeleteOrphanedNestedElements::class, ['elementType' => Entry::class, 'table' => Table::ENTRIES]],

            // Fire a 'run' event
            // Note this should get fired *before* orphaned drafts & revisions are deleted
            // (see https://github.com/craftcms/cms/issues/14309)
            FireRunEvent::class,

            DeleteOrphanedDraftsAndRevisions::class,
            DeleteOrphanedSearchIndexes::class,
            DeleteOrphanedRelations::class,
            DeleteOrphanedSearchIndexJobs::class,
            DeleteOrphanedStructureElements::class,
            DeleteOrphanedForeignKeyRows::class,
            DeletePointlessChangeData::class,
            HardDeleteStructures::class,
            [HardDelete::class, ['tables' => [
                Table::FIELDLAYOUTS,
                Table::SITES,
            ]]],
            HardDeleteVolumes::class,
            RemoveEmptyTempFolders::class,
            RemoveExpiredUploads::class,
            RemoveStaleImportData::class,
            RemoveStaleExportData::class,
        ]);

        Artisan::call('model:prune', [
            '--model' => [JobProgress::class],
        ], $this->output);

        // Invalidate all element caches so any hard-deleted elements don't look like they still exist
        $this->elementCaches->invalidateAll();
    }

    public function queue(): void
    {
        if (! $this->shouldRun() || app(SchedulerHeartbeat::class)->isRunning()) {
            return;
        }

        dispatch(new RunGarbageCollection);
    }

    /**
     * @param array<array{
     *     0: class-string<GarbageCollectionAction>,
     *     1: array<string, mixed>
     * }|class-string<GarbageCollectionAction>> $actions
     */
    public function runActions(array $actions): void
    {
        foreach ($actions as $action) {
            if (is_array($action)) {
                [$action, $params] = $action;
            }

            app($action, array_merge([
                'garbageCollection' => $this,
            ], $params ?? []))();
        }
    }

    private function shouldRun(): bool
    {
        return Lottery::odds($this->probability, 1_000_000)->choose();
    }
}
