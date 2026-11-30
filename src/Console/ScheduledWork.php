<?php

declare(strict_types=1);

namespace CraftCms\Cms\Console;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Release\Releases;
use CraftCms\Cms\Site\Sites;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Throwable;

use function CraftCms\Cms\maxPowerCaptain;
use function CraftCms\Cms\withoutCraftUser;

/**
 * Runs Craft’s due scheduled tasks from site requests when Laravel’s scheduler isn’t running.
 *
 * @internal
 *
 * @since 6.0.0
 */
class ScheduledWork
{
    /**
     * Craft’s scheduled tasks that requests may run when the scheduler isn’t running. Each one’s `when()` filters
     * should pass only when it has work due.
     */
    private const array TASKS = [
        Releases::PUBLISH_DUE_TASK,
    ];

    private const string CHECK_KEY = 'craft:scheduled-work-check';

    public function __construct(
        private readonly SchedulerHeartbeat $heartbeat,
        private readonly Sites $sites,
    ) {}

    /**
     * Returns whether requests should run Craft’s due tasks: Craft is installed, the setting allows it, and Laravel’s
     * scheduler isn’t running.
     */
    public function shouldRun(): bool
    {
        return Cms::isInstalled()
            && Cms::config()->scheduler->runAutomatically
            && ! $this->heartbeat->isRunning();
    }

    /**
     * Returns whether this request should check for due tasks, claiming the check for the next minute when it should.
     */
    public function claimCheck(): bool
    {
        return $this->shouldRun() && Cache::add(self::CHECK_KEY, true, 60);
    }

    /**
     * Returns whether any of Craft’s tasks that requests may run has work due.
     */
    public function hasDueWork(): bool
    {
        return $this->dueEvents() !== [];
    }

    /**
     * Runs Craft’s tasks that are due, with the same filters and overlap protection as the scheduler. Like the
     * scheduler, they run without the request’s user and with disabled sites included.
     */
    public function runDue(): void
    {
        $events = $this->dueEvents();

        if ($events === []) {
            return;
        }

        maxPowerCaptain();

        withoutCraftUser(fn () => $this->sites->withDisabledSites(function () use ($events): void {
            foreach ($events as $event) {
                try {
                    $event->run(app());
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }));
    }

    /**
     * Returns the scheduled events for Craft’s tasks that are due and whose filters pass.
     *
     * @return Event[]
     */
    private function dueEvents(): array
    {
        $app = app();

        return array_values(array_filter(
            app(Schedule::class)->events(),
            fn (Event $event): bool => in_array($event->description, self::TASKS, true)
                && $event->isDue($app)
                && $event->filtersPass($app),
        ));
    }
}
