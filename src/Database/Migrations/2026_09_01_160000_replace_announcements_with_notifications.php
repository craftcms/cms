<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\LaravelMigrations;
use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Notification\CraftNotification;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        app(LaravelMigrations::class)->ensureNotificationsTable();

        if (! Schema::hasTable('announcements')) {
            return;
        }

        $provider = config(sprintf('auth.guards.%s.provider', Cms::config()->security->getAuthGuard()));
        /** @var class-string<Model> $authModel */
        $authModel = config("auth.providers.$provider.model");
        $notifiableType = (new $authModel)->getMorphClass();

        DB::table('announcements')
            ->leftJoin(Table::PLUGINS, 'announcements.pluginId', '=', 'plugins.id')
            ->select([
                'announcements.id',
                'announcements.userId',
                'announcements.heading',
                'announcements.body',
                'announcements.dateRead',
                'announcements.dateCreated',
                'plugins.handle as pluginHandle',
            ])
            ->where(function (Builder $query): void {
                $query
                    ->where('announcements.unread', true)
                    ->orWhere('announcements.dateRead', '>', Query::prepareDateForDb(now()->subDays(7)));
            })
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('announcements.pluginId')
                    ->orWhereNotNull('plugins.handle');
            })
            ->orderBy('announcements.id')
            ->chunk(100, function (Collection $announcements) use ($notifiableType): void {
                DB::table('notifications')->insert($announcements->map(fn (object $announcement): array => [
                    'id' => (string) Str::uuid(),
                    'type' => CraftNotification::TYPE,
                    'notifiable_type' => $notifiableType,
                    'notifiable_id' => $announcement->userId,
                    'data' => Json::encode(Arr::whereNotNull([
                        'kind' => 'announcement',
                        'title' => $this->convertTranslation($announcement->heading),
                        'message' => $this->convertTranslation($announcement->body),
                        'byline' => $announcement->pluginHandle ?? 'Craft CMS',
                        'icon' => $announcement->pluginHandle === null ? 'custom-icons/craft-cms' : null,
                        'buttons' => [],
                    ])),
                    'read_at' => $announcement->dateRead,
                    'created_at' => $announcement->dateCreated,
                    'updated_at' => $announcement->dateCreated,
                ])->all());
            });

        Schema::drop('announcements');
    }

    /**
     * Converts a Craft 5 lazy translation (`t9n:[category, message, params, language]`)
     * to Craft 6’s argument order.
     */
    private function convertTranslation(string $value): string
    {
        if (! str_starts_with($value, 't9n:')) {
            return $value;
        }

        $args = Json::decode(substr($value, 4));

        if (! is_array($args) || ! is_string($args[1] ?? null)) {
            return $value;
        }

        return I18N::prep($args[1], $args[2] ?? [], $args[0], $args[3] ?? null);
    }
};
