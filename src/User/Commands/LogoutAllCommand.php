<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use Illuminate\Session\SessionManager;

/**
 * @since 6.0.0
 */
class LogoutAllCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'craft:users:logout-all';

    #[\Override]
    protected $description = 'Logs all users out of the system.';

    #[\Override]
    protected $aliases = ['users/logout-all', 'users/logoutAll', 'users:logoutAll'];

    public function handle(SessionManager $sessionManager): void
    {
        $this->components->task(
            'Logging out all users',
            fn (): int|false => $sessionManager->getHandler()->gc(0),
        );
    }
}
