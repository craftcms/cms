<?php

namespace CraftCms\Yii2Adapter\Console;

use Closure;
use Craft;
use craft\db\Table as LegacyTable;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Yii2Adapter\DeprecatedConcepts;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Override;

class AddGlobalSetsSupportCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:add-global-sets-support
        {--force : Force the operation to run when allowAdminChanges is disabled.}
    ';

    #[Override]
    protected $description = 'Adds support for global sets';

    public function handle(Migrator $migrator): int
    {
        $schema = Craft::$app->getDb()->getSchema();
        $globalSetsTable = $schema->getRawTableName(LegacyTable::GLOBALSETS);

        if (Schema::hasTable($globalSetsTable)) {
            $this->info("<fg=cyan>$globalSetsTable</> table already exists.");

            return self::SUCCESS;
        }

        if (!$this->confirmToProceed('Admin changes are disallowed for this environment.')) {
            return self::FAILURE;
        }

        $this->components->task(
            "Creating <fg=cyan>$globalSetsTable</> table",
            function() use ($globalSetsTable): void {
                Schema::create($globalSetsTable, function(Blueprint $table): void {
                    $table->integer('id', true);
                    $table->string('name');
                    $table->string('handle');
                    $table->integer('fieldLayoutId')->nullable();
                    $table->unsignedSmallInteger('sortOrder')->nullable();
                    $table->dateTime('dateCreated');
                    $table->dateTime('dateUpdated');
                    $table->char('uid', 36)->default('0');
                });
                Schema::createIndex($globalSetsTable, ['name']);
                Schema::createIndex($globalSetsTable, ['handle']);
                Schema::createIndex($globalSetsTable, ['fieldLayoutId']);
                Schema::createIndex($globalSetsTable, ['sortOrder']);
            },
        );

        $this->components->task(
            'Creating foreign keys',
            function() use ($globalSetsTable): void {
                Schema::table($globalSetsTable, function(Blueprint $table): void {
                    $table->foreign('fieldLayoutId')->references('id')->on(Table::FIELDLAYOUTS)->nullOnDelete();
                    $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
                });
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
