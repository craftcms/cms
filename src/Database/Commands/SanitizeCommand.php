<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Commands;

use Closure;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Database\Sanitize\Sanitize;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Override;

use function Laravel\Prompts\confirm;

/**
 * @since 6.0.0
 */
class SanitizeCommand extends Command
{
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:db:sanitize
        {--force : Run without asking for confirmation.}';

    #[Override]
    protected $description = 'Removes or replaces personal and sensitive data in the database, for copies used in development.';

    public function handle(Sanitize $sanitize, Connection $connection): int
    {
        $database = $connection->getDatabaseName();
        $host = implode(', ', array_filter((array) $connection->getConfig('host'), fn ($host): bool => is_string($host) && $host !== ''));
        $target = $host !== '' ? "$database on $host" : $database;

        $this->components->info("Sanitizing $target will:");

        foreach ($sanitize->plan($connection) as $name => $operations) {
            $this->line("  <options=bold>$name</>");
            $this->components->bulletList($operations);
        }

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->components->error('Pass --force to sanitize the database without confirmation.');

                return self::FAILURE;
            }

            if (! confirm("Sanitize $target? This can’t be undone.", default: false)) {
                $this->components->warn('Aborted.');

                return self::SUCCESS;
            }
        }

        $sanitize->run($connection, fn (string $name, Closure $run) => $this->components->task($name, $run));

        $this->components->success('Database sanitized.');
        $this->components->bulletList([
            'Rebuild the search index with craft:resave:all --update-search-index.',
            'Sign in by setting a user’s password with craft:users:set-password, or create an admin with craft:users:create --admin.',
            'Clear caches stored outside the database with craft:clear-caches:all.',
        ]);

        return self::SUCCESS;
    }
}
