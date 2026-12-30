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

class AddTagsSupportCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:add-tags-support
        {--force : Force the operation to run when allowAdminChanges is disabled.}
    ';

    #[Override]
    protected $description = 'Adds support for tags';

    public function handle(Migrator $migrator): int
    {
        $schema = Craft::$app->getDb()->getSchema();
        $tagsTable = $schema->getRawTableName(LegacyTable::TAGS);
        $tagGroupsTable = $schema->getRawTableName(LegacyTable::TAGGROUPS);

        if (Schema::hasTable($tagsTable)) {
            $this->info("<fg=cyan>$tagsTable</> table already exists.");

            return self::SUCCESS;
        }

        if (!$this->confirmToProceed('Admin changes are disallowed for this environment.')) {
            return self::FAILURE;
        }

        $this->components->task(
            "Creating <fg=cyan>$tagsTable</> table",
            function() use ($tagsTable): void {
                Schema::create($tagsTable, function(Blueprint $table): void {
                    $table->integer('id');
                    $table->integer('groupId');
                    $table->boolean('deletedWithGroup')->nullable();
                    $table->dateTime('dateCreated');
                    $table->dateTime('dateUpdated');
                });
            },
        );

        $this->components->task(
            "Creating <fg=cyan>$tagGroupsTable</> table",
            function() use ($tagGroupsTable): void {
                Schema::create($tagGroupsTable, function(Blueprint $table): void {
                    $table->integer('id', true);
                    $table->string('name');
                    $table->string('handle');
                    $table->integer('fieldLayoutId')->nullable();
                    $table->dateTime('dateCreated');
                    $table->dateTime('dateUpdated');
                    $table->dateTime('dateDeleted')->nullable()->default(null);
                    $table->char('uid', 36)->default('0');
                });
                Schema::createIndex($tagGroupsTable, ['name']);
                Schema::createIndex($tagGroupsTable, ['handle']);
                Schema::createIndex($tagGroupsTable, ['dateDeleted']);
            },
        );

        $this->components->task(
            'Creating foreign keys',
            function() use ($tagsTable, $tagGroupsTable): void {
                Schema::table($tagsTable, function(Blueprint $table) use ($tagGroupsTable): void {
                    $table->foreign('groupId')->references('id')->on($tagGroupsTable)->cascadeOnDelete();
                    $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
                });
                Schema::table($tagGroupsTable, function(Blueprint $table): void {
                    $table->foreign('fieldLayoutId')->references('id')->on(Table::FIELDLAYOUTS)->nullOnDelete();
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
