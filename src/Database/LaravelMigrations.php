<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

/**
 * @since 6.0.0
 */
#[Singleton]
class LaravelMigrations
{
    public function ensureTables(): void
    {
        $this->ensurePasswordResetTokensTable();
        $this->ensureCacheTables();
        $this->ensureQueueTables();
        $this->ensureSessionsTable();
        $this->ensureNotificationsTable();
        $this->ensurePassportTables();
        $this->ensureAgentConversationTables();
    }

    public function ensurePasswordResetTokensTable(): void
    {
        if (Schema::hasTable(Table::PASSWORD_RESET_TOKENS)) {
            return;
        }

        Schema::create(Table::PASSWORD_RESET_TOKENS, function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function ensureCacheTables(): void
    {
        if (! Schema::hasTable(Table::CACHE)) {
            Schema::create(Table::CACHE, function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->bigInteger('expiration')->index();
            });
        }

        if (! Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->string('owner');
                $table->bigInteger('expiration')->index();
            });
        }
    }

    public function ensureQueueTables(): void
    {
        if (! Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table): void {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedSmallInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }

        if (! Schema::hasTable('job_batches')) {
            Schema::create('job_batches', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('name');
                $table->integer('total_jobs');
                $table->integer('pending_jobs');
                $table->integer('failed_jobs');
                $table->longText('failed_job_ids');
                $table->mediumText('options')->nullable();
                $table->integer('cancelled_at')->nullable();
                $table->integer('created_at');
                $table->integer('finished_at')->nullable();
            });
        }

        if (! Schema::hasTable('failed_jobs')) {
            Schema::create('failed_jobs', function (Blueprint $table): void {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }
    }

    public function ensurePassportTables(): void
    {
        if (! Schema::hasTable(Table::OAUTH_DEVICE_CODES)) {
            Schema::create(Table::OAUTH_DEVICE_CODES, function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->foreignId('user_id')->nullable()->index();
                $table->foreignUuid('client_id')->index();
                $table->char('user_code', 8)->unique();
                $table->text('scopes');
                $table->boolean('revoked');
                $table->dateTime('user_approved_at')->nullable();
                $table->dateTime('last_polled_at')->nullable();
                $table->dateTime('expires_at')->nullable();
            });
        }

        if (! Schema::hasTable(Table::OAUTH_AUTH_CODES)) {
            Schema::create(Table::OAUTH_AUTH_CODES, function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->foreignId('user_id')->index();
                $table->foreignUuid('client_id');
                $table->text('scopes')->nullable();
                $table->boolean('revoked');
                $table->dateTime('expires_at')->nullable();
            });
        }

        if (! Schema::hasTable(Table::OAUTH_ACCESS_TOKENS)) {
            Schema::create(Table::OAUTH_ACCESS_TOKENS, function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->foreignId('user_id')->nullable()->index();
                $table->foreignUuid('client_id');
                $table->string('name')->nullable();
                $table->text('scopes')->nullable();
                $table->boolean('revoked');
                $table->timestamps();
                $table->dateTime('expires_at')->nullable();
            });
        }

        if (! Schema::hasTable(Table::OAUTH_REFRESH_TOKENS)) {
            Schema::create(Table::OAUTH_REFRESH_TOKENS, function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->char('access_token_id', 80)->index();
                $table->boolean('revoked');
                $table->dateTime('expires_at')->nullable();
            });
        }

        if (! Schema::hasTable(Table::OAUTH_CLIENTS)) {
            Schema::create(Table::OAUTH_CLIENTS, function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->nullableMorphs('owner');
                $table->string('name');
                $table->string('secret')->nullable();
                $table->string('provider')->nullable();
                $table->text('redirect_uris');
                $table->text('grant_types');
                $table->boolean('revoked');
                $table->timestamps();
            });
        }
    }

    /**
     * Creates the tables `laravel/ai` stores agent conversations in, such as the AI assistant’s.
     */
    public function ensureAgentConversationTables(): void
    {
        if (! Schema::hasTable(Table::AGENT_CONVERSATIONS)) {
            Schema::create(Table::AGENT_CONVERSATIONS, function (Blueprint $table): void {
                $table->string('id', 36)->primary();
                $table->string('participant_type')->nullable();
                $table->unsignedBigInteger('participant_id')->nullable();
                $table->string('title');
                $table->timestamps();

                $table->index(['participant_type', 'participant_id', 'updated_at'], 'participant_updated_at_index');
            });
        }

        if (! Schema::hasTable(Table::AGENT_CONVERSATION_MESSAGES)) {
            Schema::create(Table::AGENT_CONVERSATION_MESSAGES, function (Blueprint $table): void {
                $table->string('id', 36)->primary();
                $table->string('conversation_id', 36)->index();
                $table->string('participant_type')->nullable();
                $table->unsignedBigInteger('participant_id')->nullable();
                $table->string('agent');
                $table->string('role', 25);
                // Wider than `laravel/ai`’s own migration, as MySQL’s `text` can’t hold a message’s images, or a long message.
                $table->longText('content');
                $table->longText('attachments');
                $table->longText('steps');
                $table->text('usage');
                $table->text('meta');
                $table->string('status', 25);
                $table->timestamps();

                $table->index(['conversation_id', 'participant_type', 'participant_id', 'updated_at'], 'conversation_index');
                $table->index(['participant_type', 'participant_id', 'agent'], 'participant_index');
            });
        }
    }

    public function ensureNotificationsTable(): void
    {
        if (Schema::hasTable('notifications')) {
            return;
        }

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function ensureSessionsTable(): void
    {
        if (Schema::hasTable(Table::SESSIONS)) {
            return;
        }

        Schema::create(Table::SESSIONS, function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function ensureMigrationTableTrackColumn(): void
    {
        if (! Schema::hasTable(Table::MIGRATIONS) || Schema::hasColumn(Table::MIGRATIONS, 'track')) {
            return;
        }

        Schema::table(Table::MIGRATIONS, function (Blueprint $table): void {
            $table->string('track')->nullable()->after('id');
        });
    }

    /**
     * Converts a Yii-era migration table (`name`, `applyTime`) to the Laravel
     * format (`migration`, `batch`), keeping the applied history.
     */
    public function ensureMigrationTableFormat(): void
    {
        if (! Schema::hasTable(Table::MIGRATIONS) || Schema::hasColumn(Table::MIGRATIONS, 'migration')) {
            return;
        }

        $history = DB::table(Table::MIGRATIONS)->get();

        Schema::drop(Table::MIGRATIONS);

        app(Migrator::class)->getRepository()->createRepository();

        $rows = $history
            ->map(fn (stdClass $migration): array => [
                'migration' => $this->migrationName($migration),
                'track' => ($migration->track ?? null) === 'content' ? null : $migration->track,
                'batch' => 1,
            ])
            ->all();

        if ($rows === []) {
            return;
        }

        DB::table(Table::MIGRATIONS)->insert($rows);
    }

    /**
     * Craft's own migrations were renamed from Yii's `mYYMMDD_HHMMSS_name` to
     * Laravel's `YYYY_MM_DD_HHMMSS_name`. Plugin tracks keep whatever they were
     * applied under, so their still-Yii-named files continue to match.
     */
    private function migrationName(stdClass $migration): string
    {
        $name = (string) $migration->name;

        if (($migration->track ?? null) !== 'craft') {
            return $name;
        }

        return preg_replace('/^m(\d{2})(\d{2})(\d{2})_(\d{6})_/', '20$1_$2_$3_$4_', $name) ?? $name;
    }
}
