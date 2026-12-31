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

class DropCategoriesSupportCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:drop-categories-support
        {--force : Force the operation to run when allowAdminChanges is disabled.}
    ';

    #[Override]
    protected $description = 'Drops support for categories';

    public function handle(Migrator $migrator): int
    {
        $schema = Craft::$app->getDb()->getSchema();
        $categoriesTable = $schema->getRawTableName(LegacyTable::CATEGORIES);
        $categoryGroupsTable = $schema->getRawTableName(LegacyTable::CATEGORYGROUPS);
        $categoryGroupsSitesTable = $schema->getRawTableName(LegacyTable::CATEGORYGROUPS_SITES);

        if (!Schema::hasTable($categoriesTable)) {
            $this->info("<fg=cyan>$categoriesTable</> table doesn’t exist.");

            return self::SUCCESS;
        }

        if (!$this->confirmToProceed('Admin changes are disallowed for this environment.')) {
            return self::FAILURE;
        }

        $this->components->task(
            "Dropping <fg=cyan>$categoryGroupsSitesTable</> table",
            function() use ($categoryGroupsSitesTable): void {
                Schema::dropIfExists($categoryGroupsSitesTable);
            },
        );

        $this->components->task(
            "Dropping <fg=cyan>$categoriesTable</> table",
            function() use ($categoriesTable): void {
                Schema::dropIfExists($categoriesTable);
            },
        );

        $this->components->task(
            "Dropping <fg=cyan>$categoryGroupsTable</> table",
            function() use ($categoryGroupsTable): void {
                Schema::dropIfExists($categoryGroupsTable);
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
