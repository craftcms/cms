<?php

declare(strict_types=1);

namespace CraftCms\Cms\Update\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Support\Composer;
use Illuminate\Console\Command;
use Throwable;

use function Laravel\Prompts\spin;

/**
 * @since 6.0.0
 */
class ComposerInstallCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'craft:update:composer-install';

    #[\Override]
    protected $description = 'Installs Composer';

    #[\Override]
    protected $aliases = ['update/composer-install'];

    public function handle(Composer $composer): int
    {
        if ($reason = $composer->getUnavailableReason()) {
            $this->error($reason);

            return self::FAILURE;
        }

        $output = '';

        try {
            spin(function () use ($composer, &$output): void {
                $composer->install(callback: function ($type, $buffer) use (&$output): void {
                    $output .= $buffer;
                });

                $this->callSilent('package:discover');
            }, 'Performing composer install');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($output);

            throw $e;
        }
    }
}
