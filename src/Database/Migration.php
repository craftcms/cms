<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database;

use Closure;
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Console\Concerns\InteractsWithIO;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Database\Migrations\Migration as LaravelMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * @since 6.0.0
 */
abstract class Migration extends LaravelMigration
{
    use InteractsWithIO;

    protected bool $silent = false;

    public function __construct()
    {
        $this->input = new ArrayInput([]);
        $this->output = new OutputStyle($this->input, new ConsoleOutput);
        $this->components = new Factory($this->output);
    }

    public function silent(): self
    {
        $this->silent = true;
        $this->output = new OutputStyle($this->input, new NullOutput);
        $this->components = new Factory($this->output);

        return $this;
    }

    /**
     * Renames a table to `{table}_old` (or `{table}_old1`, `{table}_old2`, …) if it exists, so a new one can be
     * created in its place.
     *
     * Install migrations can call this before creating their tables, to keep tables left over from a previous install,
     * such as in a database restored from another environment.
     *
     * The archived table's indexes, and its `id` sequence on PostgreSQL, are renamed along with it, and its foreign
     * keys are dropped on MySQL, since those names must be unique across the database.
     *
     * Names are kept within the database's identifier length limit, including the table prefix: the table name is
     * shortened before its `_old` suffix, and longer index and sequence names end with a hash of the full name.
     *
     * @throws RuntimeException if the table prefix leaves no room for the archived table's name
     */
    public function archiveTableIfExists(string $table): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $driver = DB::getDriverName();
        $prefix = DB::getTablePrefix();
        $maxLength = match ($driver) {
            'mysql', 'mariadb' => 64,
            'pgsql' => 63,
            default => null,
        };

        $i = 0;

        do {
            $suffix = $i === 0 ? '_old' : "_old$i";
            $i++;
            $baseLength = $maxLength === null
                ? strlen($table)
                : min(strlen($table), $maxLength - strlen($prefix) - strlen($suffix));

            if ($baseLength < 1) {
                throw new RuntimeException("The `{$prefix}{$table}` table can’t be archived, because its table prefix leaves no room for an `{$suffix}` suffix.");
            }

            $newName = substr($table, 0, $baseLength).$suffix;
        } while (Schema::hasTable($newName));

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                foreach (Schema::getForeignKeys($table) as $foreignKey) {
                    $blueprint->dropForeign($foreignKey['name']);
                }
            });
        }

        Schema::rename($table, $newName);

        $rawTable = $prefix.$table;
        $rawNewName = $prefix.$newName;

        Schema::table($newName, function (Blueprint $blueprint) use ($newName, $rawTable, $rawNewName, $maxLength) {
            foreach (Schema::getIndexes($newName) as $index) {
                if (strtolower($index['name']) === 'primary') {
                    continue;
                }

                $blueprint->renameIndex($index['name'], $this->limitObjectName(str_starts_with($index['name'], "{$rawTable}_")
                    ? $rawNewName.substr($index['name'], strlen($rawTable))
                    : "{$rawNewName}_{$index['name']}", $maxLength));
            }
        });

        if ($driver === 'pgsql' && ($sequence = DB::scalar('select pg_get_serial_sequence(?, ?)', [$rawNewName, 'id']))) {
            DB::statement(sprintf(
                'alter sequence %s rename to %s',
                $sequence,
                DB::getQueryGrammar()->wrap($this->limitObjectName("{$rawNewName}_id_seq", $maxLength)),
            ));
        }
    }

    /**
     * Makes project config changes, unless the incoming project config already has them.
     *
     * Craft records the migration’s name in the project config, in `system.configMigrations`, or
     * `plugins.<handle>.configMigrations` for a plugin’s migration. Environments that run the migration later with
     * that project config skip the callback, so it doesn’t make the changes twice, or undo changes made since, such as
     * an admin revoking a permission the migration granted.
     *
     * ```php
     * public function up(): void
     * {
     *     $this->changeProjectConfig(function (ProjectConfig $projectConfig) {
     *         $projectConfig->set('foo.bar', true);
     *     });
     * }
     * ```
     *
     * @param  Closure(ProjectConfig): void  $callback
     *
     * @throws LogicException if the migration isn’t one of Craft’s or a plugin’s
     */
    protected function changeProjectConfig(Closure $callback): void
    {
        $projectConfig = app(ProjectConfig::class);
        $path = $this->configMigrationsPath();
        $name = basename((string) new ReflectionClass($this)->getFileName(), '.php');

        if (! in_array($name, (array) ($projectConfig->get($path, true) ?? []), true)) {
            $callback($projectConfig);
        }

        $recorded = (array) ($projectConfig->get($path) ?? []);

        if (! in_array($name, $recorded, true)) {
            $recorded[] = $name;
            sort($recorded);
            $projectConfig->set($path, $recorded, "Record the “{$name}” migration");
        }

        $projectConfig->saveModifiedConfigData();
    }

    private function configMigrationsPath(): string
    {
        $directory = realpath(dirname((string) new ReflectionClass($this)->getFileName()));

        if ($directory === realpath(Aliases::get('@migrations'))) {
            return ProjectConfig::PATH_CONFIG_MIGRATIONS;
        }

        foreach (app(Plugins::class)->getAllPlugins() as $plugin) {
            if ($directory === realpath($plugin->getMigrationsPath())) {
                return ProjectConfig::PATH_PLUGINS.".$plugin->handle.configMigrations";
            }
        }

        throw new LogicException(static::class.' isn’t one of Craft’s or a plugin’s migrations.');
    }

    /**
     * Shortens a database object name to the given length, ending it with a hash of the full name so it stays unique.
     */
    private function limitObjectName(string $name, ?int $maxLength): string
    {
        if ($maxLength === null || strlen($name) <= $maxLength) {
            return $name;
        }

        return substr($name, 0, $maxLength - 9).'_'.substr(md5($name), 0, 8);
    }
}
