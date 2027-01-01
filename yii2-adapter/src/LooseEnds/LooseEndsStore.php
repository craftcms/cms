<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\LooseEnds;

use Carbon\CarbonImmutable;
use CraftCms\Cms\Support\Query;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;
use Throwable;

/**
 * Stores the runtime usage the Yii2 Loose Ends utility shows, as it happens.
 *
 * Findings from the report’s checks aren’t stored, since the checks run each time the report loads.
 *
 * @internal
 */
#[Singleton]
class LooseEndsStore
{
    public const string TABLE = 'yii2looseends';

    /**
     * Caches how many findings the checks returned the last time the report loaded, for the utility’s badge.
     */
    public const string FINDING_COUNT_CACHE_KEY = 'yii2-loose-ends:finding-count';

    /**
     * The cache key that holds the error from the last failed attempt to save usage, until a later one succeeds.
     */
    public const string WRITE_ERROR_CACHE_KEY = 'yii2-loose-ends:write-error';

    /**
     * How long to wait before writing runtime usage that was already written, in seconds.
     */
    private const int USAGE_WRITE_INTERVAL = 3600;

    private ?bool $tableExists = null;

    private ?bool $hasPluginColumn = null;

    /**
     * Whether the table was dropped during this request, so usage recorded afterward doesn’t create it again.
     */
    private bool $dropped = false;

    public function tableExists(): bool
    {
        if ($this->tableExists !== null) {
            return $this->tableExists;
        }

        // A failed check is left to surface, as reporting the table as missing would claim nothing was recorded.
        return $this->tableExists = Schema::hasTable(self::TABLE);
    }

    public function ensureTable(): void
    {
        if ($this->tableExists()) {
            $this->ensurePluginColumn();

            return;
        }

        try {
            $this->createTable();
        } catch (Throwable $e) {
            // Another request may have created it first.
            $this->tableExists = null;

            if (!$this->tableExists()) {
                throw $e;
            }
        }

        $this->tableExists = true;
        $this->hasPluginColumn = true;
    }

    /**
     * Adds the `plugin` column to a table created before it existed, in Craft 6.0.0-beta.2 and earlier.
     */
    private function ensurePluginColumn(): void
    {
        if ($this->hasPluginColumn ??= Schema::hasColumn(self::TABLE, 'plugin')) {
            return;
        }

        try {
            Schema::table(self::TABLE, fn(Blueprint $table) => $table->string('plugin')->nullable()->after('line'));
        } catch (Throwable $e) {
            // Another request may have added it first.
            if (!Schema::hasColumn(self::TABLE, 'plugin')) {
                throw $e;
            }
        }

        $this->hasPluginColumn = true;
    }

    private function createTable(): void
    {
        Schema::create(self::TABLE, function(Blueprint $table): void {
            $table->increments('id');
            $table->string('key');
            $table->char('fingerprint', 40);
            $table->string('section', 20);
            $table->string('severity', 20);
            $table->text('message');
            $table->text('file')->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->string('plugin')->nullable();
            $table->dateTime('lastSeen');
            $table->unique(['key', 'fingerprint']);
        });
    }

    /**
     * Drops the table.
     */
    public function drop(): void
    {
        Schema::dropIfExists(self::TABLE);
        Cache::forget(self::FINDING_COUNT_CACHE_KEY);
        Cache::forget(self::WRITE_ERROR_CACHE_KEY);
        $this->tableExists = false;
        $this->dropped = true;
    }

    /**
     * Stores runtime usage.
     *
     * @param list<array{key: string, message: string, section: Section, severity: Severity, file: string|null, line: int|null, plugin: string|null}> $usages
     */
    public function recordUsages(array $usages): void
    {
        if ($this->dropped) {
            return;
        }

        $pending = [];

        foreach ($usages as $usage) {
            $fingerprint = $this->fingerprint($usage['file'], $usage['line'], $usage['plugin']);
            $pending[$this->cacheKey($usage['key'], $fingerprint)] = [$usage, $fingerprint];
        }

        if ($pending === []) {
            return;
        }

        // Most usage was already written within the interval, so check it all in one read before claiming any
        $written = array_filter(Cache::many(array_keys($pending)));
        $now = Query::prepareDateForDb(CarbonImmutable::now());

        foreach ($pending as $cacheKey => [$usage, $fingerprint]) {
            if (isset($written[$cacheKey]) || !Cache::add($cacheKey, true, self::USAGE_WRITE_INTERVAL)) {
                continue;
            }

            try {
                $this->ensureTable();

                DB::table(self::TABLE)->upsert([
                    'key' => $usage['key'],
                    'fingerprint' => $fingerprint,
                    'section' => $usage['section']->value,
                    'severity' => $usage['severity']->value,
                    'message' => $usage['message'],
                    'file' => $usage['file'],
                    'line' => $usage['line'],
                    'plugin' => $usage['plugin'],
                    'lastSeen' => $now,
                ], ['key', 'fingerprint'], ['message', 'lastSeen']);
            } catch (Throwable $e) {
                // Let the next occurrence try again, rather than waiting out the interval.
                Cache::forget($cacheKey);
                // The usage is lost, so the report mustn’t claim nothing depends on the adapter until saving works again.
                rescue(fn() => Cache::forever(self::WRITE_ERROR_CACHE_KEY, $e->getMessage()), report: false);

                throw $e;
            }

            Cache::forget(self::WRITE_ERROR_CACHE_KEY);
        }
    }

    /**
     * Returns the stored runtime usage, most recently seen first.
     *
     * @return Collection<int, stdClass>
     */
    public function usages(): Collection
    {
        if (!$this->tableExists()) {
            return collect();
        }

        return DB::table(self::TABLE)->orderByDesc('lastSeen')->get();
    }

    /**
     * Returns the number of items the report showed the last time it loaded, plus any runtime usage stored since.
     */
    public function outstandingCount(): int
    {
        $count = (int)Cache::get(self::FINDING_COUNT_CACHE_KEY, 0);

        // Best-effort, as it’s only a badge.
        try {
            return $this->tableExists() ? $count + DB::table(self::TABLE)->count() : $count;
        } catch (Throwable) {
            return $count;
        }
    }

    /**
     * Deletes runtime usage that the user has marked resolved. It comes back if it’s seen again.
     */
    public function resolveUsage(int $id): bool
    {
        if (!$this->tableExists()) {
            return false;
        }

        $row = DB::table(self::TABLE)->where('id', $id)->first();

        if (!$row) {
            return false;
        }

        DB::table(self::TABLE)->where('id', $id)->delete();
        Cache::forget($this->cacheKey($row->key, $row->fingerprint));

        return true;
    }

    private function fingerprint(?string $file, ?int $line, ?string $plugin): string
    {
        // Plugin paths are relative to the plugin, so the plugin is part of the fingerprint. Project usage keeps the
        // fingerprint it had before plugins were tracked, so it still matches stored rows.
        return sha1(($plugin !== null ? "$plugin|" : '') . ($file ?? '') . ':' . ($line ?? ''));
    }

    private function cacheKey(string $key, string $fingerprint): string
    {
        return 'yii2-loose-ends:' . sha1("$key|$fingerprint");
    }
}
