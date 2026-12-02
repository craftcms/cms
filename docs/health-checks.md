# Health checks

Craft's health checks run on a schedule to catch site problems that need attention, such as critical security updates or debug mode left on in production. Results appear under **Utilities → Health**, a one-line status appears in **Utilities → System Report**, and failing checks can alert administrators through Craft's [notifications](notifications.md) system.

> Health checks are built for ongoing operational checks. For one-time environment and server compatibility checks, see **Utilities → System Report**.

Craft ships with two built-in health checks:

| Check | Handle | Schedule | Notification type | What it checks |
| --- | --- | --- | --- | --- |
| `CriticalUpdatesCheck` | `craft:criticalUpdates` | Daily | `CriticalUpdatesNotificationType` (`craft:criticalUpdates`) | Checks Craft's updates API for critical Craft or plugin releases, lists each critical version, and links to **Utilities → Updates**. |
| `DebugModeCheck` | `craft:debugMode` | Daily | `DebugModeNotificationType` (`craft:debugMode`) | Fails when `APP_DEBUG` is enabled (`config('app.debug')`) while the application environment is `production`. |

## Using the Health utility

Open **Utilities → Health** to see every registered check grouped by its latest state:

- **Needs attention**: failed checks first, followed by checks that couldn't run.
- **Not checked yet**: checks that haven't run yet.
- **Passed**: checks that passed on their latest run.

The **Health** item in the **Utilities** menu displays a badge with the number of currently failed checks.

Each check row shows its status icon, label, Markdown-formatted message (or its description before it has run), the notification it sends on failure, when it last ran, and any action buttons returned by the result. If a check's notification type is disabled, its label shows `(off)`. Administrators can click the notification name to edit its routing and channels in a slideout without leaving the utility.

Click **Run checks** in the toolbar to run every registered check immediately. If a failed check provides an HTTP action button (such as a remediation button), clicking it runs the action and, on success, reruns that single check, moves focus to the check's heading, and announces its updated status.

**Utilities → System Report** also includes a **Health** summary line (for example, `1 of 2 health checks failed.`) with a **View health checks** link for users who have access to the utility.

## How checks run and notify

Each registered check is scheduled separately through Laravel's scheduler under the event name `craft:health-checks:{handle}` with `withoutOverlapping()` enabled. Scheduled checks are skipped until Craft is installed and has no pending Craft updates, so the scheduler never queries the `healthchecks` table before its migration has run.

> Laravel's scheduler (`php artisan schedule:run`) must be running for scheduled health checks to execute automatically.

When `HealthChecks::run()` executes a check, Craft handles locking, locale, status persistence, and notification deduplication:

- **Per-check lock**: Craft acquires a cache lock keyed to the check's handle (`health-check:{handle}`) around the run, notification send, and database write. Concurrent scheduler and control panel runs wait their turn instead of sending duplicate alerts or writing stale results.
- **Consistent locale**: Craft executes each check in the primary site's language so translated failure messages and their fingerprints stay the same regardless of who ran the check.
- **Persisted results**: Craft stores each check's latest status, message, serialized actions, failure fingerprint, `dateChecked`, and `dateNotified` in the `healthchecks` table.

### Check statuses

Every run produces a `CraftCms\Cms\Health\Enums\HealthCheckStatus`:

| Status | Value | Behavior |
| --- | --- | --- |
| `Passed` | `passed` | Clears the stored failure fingerprint and `dateNotified` timestamp. |
| `Failed` | `failed` | Hashes the failure message (`xxh128`) as the failure fingerprint and sends the check's notification when due. |
| `Unknown` | `unknown` | Recorded automatically when `run()` throws an exception (the exception is reported). Keeps the previous fingerprint and `dateNotified` so transient errors do not mark a failing check as fixed or trigger duplicate alerts once it recovers. |

### Notification deduplication and reminders

A failing check does not send its notification on every run. Craft sends a `CraftCms\Cms\Health\Notifications\HealthCheckFailed` notification only when one of the following is true:

1. The failure's message fingerprint changed from the previous run (for example, a new critical release became available).
2. No notification has been recorded yet for this failure (the check just started failing, its notification type was previously disabled or had no channels, or delivery failed on the previous run).
3. The check's `remindAfter()` interval has elapsed since `dateNotified` (evaluated to the end of that minute, so a scheduled run that starts a few seconds earlier than the previous one is not delayed by a full cycle).

If notification delivery fails completely, Craft reports the exception, still saves the check result, and leaves `dateNotified` empty so the next run retries. Once the notification reaches at least one recipient channel or destination, Craft records `dateNotified` so working channels do not receive duplicate alerts while another channel is broken.

## Creating a health check

Plugins add health checks by extending `CraftCms\Cms\Health\HealthCheck` (which implements `CraftCms\Cms\Health\Contracts\HealthCheckInterface`). Craft resolves your check class through Laravel's service container when running it, so you can inject services through its constructor.

```php
<?php

declare(strict_types=1);

namespace Acme\Backups\Health;

use Acme\Backups\BackupRepository;
use Acme\Backups\Notifications\RecentBackupNotificationType;
use Carbon\CarbonInterval;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Health\Data\HealthCheckResult;
use CraftCms\Cms\Health\HealthCheck;
use CraftCms\Cms\Support\Url;
use DateInterval;
use Illuminate\Console\Scheduling\CallbackEvent;

use function CraftCms\Cms\t;

class RecentBackupCheck extends HealthCheck
{
    public function __construct(
        private readonly BackupRepository $backups,
    ) {}

    public static function handle(): string
    {
        return 'acme-backups:recentBackup';
    }

    public static function label(): string
    {
        return t('Recent database backup', category: 'acme-backups');
    }

    public static function description(): ?string
    {
        return t('Checks that a database backup completed within the last 24 hours.', category: 'acme-backups');
    }

    public static function notificationType(): ?string
    {
        return RecentBackupNotificationType::class;
    }

    public static function remindAfter(): ?DateInterval
    {
        return CarbonInterval::days(1);
    }

    public static function schedule(CallbackEvent $event): CallbackEvent
    {
        return $event->hourly();
    }

    public function run(): HealthCheckResult
    {
        $latest = $this->backups->latest();

        if ($latest !== null && $latest->createdAt->gt(now()->subDay())) {
            return HealthCheckResult::passed(
                t('Last backup completed {time}.', ['time' => $latest->createdAt->diffForHumans()], category: 'acme-backups'),
            );
        }

        return HealthCheckResult::failed(
            t('No database backup has completed in the last 24 hours.', category: 'acme-backups'),
            [
                new ActionItem()
                    ->label(t('Back up now', category: 'acme-backups'))
                    ->action([
                        'type' => 'http',
                        'method' => 'POST',
                        'url' => route('acme-backups.run', absolute: false),
                    ]),
                new ActionItem()
                    ->label(t('Backup settings', category: 'acme-backups'))
                    ->href(Url::cpUrl('settings/plugins/acme-backups')),
            ],
        );
    }
}
```

If your check cannot determine the state, such as when an external API is unreachable, throw an exception instead of returning `HealthCheckResult::passed()`. Craft catches the exception, reports it, and stores the check as `Unknown` without clearing an existing failure.

| Method | Required | Default | Description |
| --- | --- | --- | --- |
| `handle()` | Yes | None | Globally unique handle. Prefix it with your plugin handle, such as `acme-backups:recentBackup`. Duplicate handles throw `InvalidArgumentException`. |
| `label()` | Yes | None | Display name shown in **Utilities → Health**. |
| `description()` | No | `null` | Short explanation of what the check verifies, shown before the check has run. |
| `notificationType()` | No | `null` | Class name of a `SiteWideNotificationTypeInterface` sent when the check fails, or `null` to skip notifications. Registered with `NotificationTypes` automatically. |
| `remindAfter()` | No | `CarbonInterval::days(7)` | How long a check must keep failing before Craft resends its notification. Return `null` to notify only when the failure message changes or the check fails again after passing. |
| `schedule(CallbackEvent $event)` | No | `$event->daily()` | Configures the Laravel scheduler cadence for this check, such as `$event->hourly()` or `$event->everySixHours()`. Checks that call external APIs should run no more than daily. |
| `run()` | Yes | None | Runs the check and returns `HealthCheckResult::passed()` or `HealthCheckResult::failed()`. |

### Returning messages and actions

`HealthCheckResult::passed(?string $message = null)` accepts an optional Markdown message. `HealthCheckResult::failed(string $message, array $actions = [])` requires a Markdown message explaining what is wrong and how to fix it, and accepts an optional list of `CraftCms\Cms\Cp\Data\ActionItem` buttons.

Messages are parsed as Markdown in **Utilities → Health**, in the control panel notification center, and in emails, so you can include bulleted lists, inline code, or links. Keep failure messages deterministic when nothing has changed. Including a changing timestamp in a failure message changes its fingerprint and resends the notification on every run.

Actions work in two ways:

- **Link actions** (`->href(...)`): appear as buttons in **Utilities → Health** and are copied onto the `HealthCheckFailed` notification as `NotificationButtonData` buttons. The first link action also becomes the notification's URL and primary email button. Pass absolute URLs (using `Url::cpUrl()` or `route()`) so links work in emails and destination channels.
- **HTTP actions** (`->action(['type' => 'http', ...])`): appear as interactive buttons in **Utilities → Health** (see [server-driven menu actions](server-driven-menu-actions.md)). They are omitted from notifications because they only operate inside the control panel. When an HTTP action succeeds, the Health utility automatically reruns that check. Pass relative URLs (such as `route('acme-backups.run', absolute: false)`) so scheduled runs outside a web request do not bake in the wrong host.

### Registering a health check

Register your health checks in your plugin's service provider `boot()` method using `CraftCms\Cms\Health\HealthCheckTypes`:

```php
use Acme\Backups\Health\RecentBackupCheck;
use CraftCms\Cms\Health\HealthCheckTypes;

public function boot(HealthCheckTypes $healthCheckTypes): void
{
    $healthCheckTypes->register(RecentBackupCheck::class);
}
```

You do not need to register your check's notification type separately. `HealthServiceProvider` registers every notification type returned by `HealthCheckInterface::notificationType()` with `NotificationTypes` automatically.

To remove a registered check (for example, in a project module), call `$healthCheckTypes->remove(SomeCheck::class)`.

## Connecting a notification type

Health check notifications are site-wide notification types so administrators can route them to **Admins**, user groups, or destination channels under **Settings → Notifications**. Extend `CraftCms\Cms\Health\Notifications\HealthCheckNotificationType` to inherit the default health check settings: active **Admins** as default recipients, and **Control panel** and **Email** as default channels.

```php
<?php

declare(strict_types=1);

namespace Acme\Backups\Notifications;

use CraftCms\Cms\Health\Notifications\HealthCheckNotificationType;

use function CraftCms\Cms\t;

class RecentBackupNotificationType extends HealthCheckNotificationType
{
    public static function handle(): string
    {
        return 'acme-backups:recentBackup';
    }

    public static function label(): string
    {
        return t('Database backup overdue', category: 'acme-backups');
    }

    public static function description(): ?string
    {
        return t('Sent when no database backup has completed in the last 24 hours. Craft checks every hour.', category: 'acme-backups');
    }
}
```

When a check fails, Craft sends `CraftCms\Cms\Health\Notifications\HealthCheckFailed` with:

- the notification type's `label()` as the title,
- the check result's Markdown message as the body,
- the `triangle-exclamation` icon,
- the result's link actions as buttons, and the first link action's URL as the notification's URL.

If a check should only report its status in **Utilities → Health** and **Utilities → System Report** without sending alerts, leave `notificationType()` returning `null`.

## Running checks programmatically

Resolve `CraftCms\Cms\Health\HealthChecks` from the container to run checks or read their stored results from PHP:

```php
use Acme\Backups\Health\RecentBackupCheck;
use CraftCms\Cms\Health\HealthChecks;

$healthChecks = app(HealthChecks::class);

// Run a single check (acquires its lock, saves the result, and notifies if due)
$result = $healthChecks->run(RecentBackupCheck::class);

// Run every registered check
$healthChecks->runAll();

// Read the latest stored rows from the healthchecks table, keyed by handle
$results = $healthChecks->results();
```

## Testing

Combine Laravel's `Notification::fake()` with `HealthChecks::run()` and `$this->travel()` to test check logic, deduplication, and reminder intervals:

```php
use Acme\Backups\Health\RecentBackupCheck;
use CraftCms\Cms\Health\Enums\HealthCheckStatus;
use CraftCms\Cms\Health\HealthChecks;
use CraftCms\Cms\Health\HealthCheckTypes;
use CraftCms\Cms\Health\Notifications\HealthCheckFailed;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Notification;

it('notifies admins when backups are overdue and reminds them after a day', function () {
    Notification::fake();

    $admin = User::find()->admin()->one();
    $healthChecks = app(HealthChecks::class);

    app(HealthCheckTypes::class)->register(RecentBackupCheck::class);

    // First failure sends a notification
    $result = $healthChecks->run(RecentBackupCheck::class);
    expect($result->status)->toBe(HealthCheckStatus::Failed);
    Notification::assertSentTo($admin, HealthCheckFailed::class);

    // Running again before remindAfter() elapses does not resend
    $this->travel(12)->hours();
    $healthChecks->run(RecentBackupCheck::class);

    $sentCount = Notification::sent($admin, HealthCheckFailed::class)
        ->unique(fn (HealthCheckFailed $notification): int => spl_object_id($notification))
        ->count();
    expect($sentCount)->toBe(1);

    // Running after remindAfter() elapses sends a reminder
    $this->travel(13)->hours();
    $healthChecks->run(RecentBackupCheck::class);

    $sentCount = Notification::sent($admin, HealthCheckFailed::class)
        ->unique(fn (HealthCheckFailed $notification): int => spl_object_id($notification))
        ->count();
    expect($sentCount)->toBe(2);
});
```

## Permissions

- Accessing **Utilities → Health**, running checks from the utility, and seeing the **View health checks** link in **Utilities → System Report** require the **Health** utility permission (`utility:health`).
- Editing a check's notification routing from the utility requires administrator access (and `allowAdminChanges` enabled to save changes to project config).
- Editing email message copy in the notification slideout requires Craft Pro and access to the **System Messages** utility, and remains available even when `allowAdminChanges` is disabled.
