<?php

namespace CraftCms\Yii2Adapter\Console;

use Closure;
use Craft;
use craft\db\Table as LegacyTable;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Yii2Adapter\DeprecatedConcepts;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Schema;
use Override;

class DropTagsSupportCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:drop-tags-support
        {--force : Force the operation to run when allowAdminChanges is disabled.}
    ';

    #[Override]
    protected $description = 'Drops support for tags';

    public function handle(Migrator $migrator): int
    {
        $schema = Craft::$app->getDb()->getSchema();
        $tagsTable = $schema->getRawTableName(LegacyTable::TAGS);
        $tagGroupsTable = $schema->getRawTableName(LegacyTable::TAGGROUPS);

        if (!Schema::hasTable($tagsTable)) {
            $this->info("<fg=cyan>$tagsTable</> table doesn’t exist.");

            return self::SUCCESS;
        }

        if (!$this->confirmToProceed('Admin changes are disallowed for this environment.')) {
            return self::FAILURE;
        }

        $this->components->task(
            "Dropping <fg=cyan>$tagsTable</> table",
            function() use ($tagsTable): void {
                Schema::dropIfExists($tagsTable);
            },
        );

        $this->components->task(
            "Dropping <fg=cyan>$tagGroupsTable</> table",
            function() use ($tagGroupsTable): void {
                Schema::dropIfExists($tagGroupsTable);
            },
        );

        DeprecatedConcepts::resetSupport();

        return self::SUCCESS;
    }

    protected function getDefaultConfirmCallback(): Closure
    {
        return fn(): bool => !Cms::config()->allowAdminChanges;
    }
}
