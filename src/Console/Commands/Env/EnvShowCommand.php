<?php

declare(strict_types=1);

namespace CraftCms\Cms\Console\Commands\Env;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Support\Env;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;

/**
 * @since 6.0.0
 */
class EnvShowCommand extends Command implements PromptsForMissingInput
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'craft:env:show {name}';

    #[\Override]
    protected $description = 'Displays the value of an environment variable, or sets its value if $name contains `=`.';

    #[\Override]
    protected $aliases = ['env', 'env/show'];

    public function handle(): int
    {
        $name = $this->argument('name');

        if (str_contains($name, '=')) {
            [$name, $value] = explode('=', $name, 2);

            return $this->call('craft:env:set', ['name' => $name, 'value' => $value]);
        }

        $value = Env::get($name);

        $this->components->info(var_export($value, true));

        return self::SUCCESS;
    }
}
