<?php

declare(strict_types=1);

use CraftCms\Cms\Database\LaravelMigrations;
use CraftCms\Cms\Support\Json;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('announcements') || ! DB::table('announcements')->exists()) {
            return;
        }

        if (DB::isMysql()) {
            app(LaravelMigrations::class)->ensureNotificationsTable();
            if (Schema::getColumnType('notifications', 'data') === 'text') {
                Schema::table('notifications', fn (Blueprint $table) => $table->longText('data')->change());
            }
        }

        $limits = ['heading' => 255, 'body' => 65535];
        $announcements = DB::table('announcements')
            ->select(['id', 'heading', 'body'])
            ->where(fn (Builder $query) => $query->where('heading', 'like', 't9n:%')->orWhere('body', 'like', 't9n:%'))
            ->lazyById(100);

        foreach ($announcements as $announcement) {
            $changes = [];
            foreach (['heading', 'body'] as $column) {
                $value = $announcement->$column;
                if (! str_starts_with($value, 't9n:')) {
                    continue;
                }

                $args = Json::decodeIfJson(substr($value, 4));
                if (is_array($args) && array_is_list($args) && is_string($args[0] ?? null)
                    && is_string($args[1] ?? null) && is_array($args[2] ?? []) && is_string($args[3] ?? '')) {
                    continue;
                }

                $changes[$column] = 't9n:'.Json::encode(['app', '{text}', ['text' => $value]]);
                if (strlen($changes[$column]) > $limits[$column]) {
                    Schema::table('announcements', fn (Blueprint $table) => $table->longText($column)->change());
                    $limits[$column] = PHP_INT_MAX;
                }
            }

            if ($changes !== []) {
                DB::table('announcements')->where('id', $announcement->id)->update($changes);
            }
        }
    }
};
