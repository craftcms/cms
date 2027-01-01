<?php

namespace CraftCms\Yii2Adapter\Console;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Database\Table;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Override;

class MigrateSessionsTableCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:migrate:sessions-table
        {--force : Force the operation to run when allowAdminChanges is disabled.}
    ';

    #[Override]
    protected $description = 'Migrates the sessions table to the new format';

    public function handle(): int
    {
        if (Schema::hasColumn(Table::SESSIONS, 'payload')) {
            $this->info('Sessions table already migrated.');

            return self::SUCCESS;
        }

        if (!$this->confirmToProceed('Admin changes are disallowed for this environment.')) {
            return self::FAILURE;
        }

        $this->components->task(
            'Dropping old sessions table',
            fn() => Schema::dropIfExists(Table::SESSIONS),
        );

        $this->components->task(
            'Creating new sessions table',
            function(): void {
                Schema::create('sessions', function(Blueprint $table): void {
                    $table->string('id')->primary();
                    $table->foreignId('user_id')->nullable()->index();
                    $table->string('ip_address', 45)->nullable();
                    $table->text('user_agent')->nullable();
                    $table->longText('payload');
                    $table->integer('last_activity')->index();
                });
            },
        );

        return self::SUCCESS;
    }

    protected function getDefaultConfirmCallback(): Closure
    {
        return fn(): bool => !Cms::config()->allowAdminChanges;
    }
}
