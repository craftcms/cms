<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Health\Checks\CriticalUpdatesCheck;
use CraftCms\Cms\Health\Checks\DebugModeCheck;
use CraftCms\Cms\Health\Data\HealthCheckResult;
use CraftCms\Cms\Health\Enums\HealthCheckStatus;
use CraftCms\Cms\Health\HealthCheck;
use CraftCms\Cms\Health\HealthChecks;
use CraftCms\Cms\Health\HealthCheckTypes;
use CraftCms\Cms\Health\Notifications\CriticalUpdatesNotificationType;
use CraftCms\Cms\Health\Notifications\DebugModeNotificationType;
use CraftCms\Cms\Health\Notifications\HealthCheckFailed;
use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\Notification\NotificationTypes;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Updates;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\Utility\Utilities\Health;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

beforeEach(function () {
    Notification::fake();
    QuietHealthCheck::$passes = false;
    QuietHealthCheck::$schedule = null;
    $this->admin = User::find()->admin()->one();
    $this->healthChecks = app(HealthChecks::class);
});

/** @param list<array<string, mixed>> ...$responses Each check’s Craft releases, or an empty list for a check that can’t reach the API */
function fakeCraftReleases(array ...$responses): void
{
    $sequence = Http::sequence();

    foreach ($responses as $releases) {
        $releases === []
            ? $sequence->pushResponse(new ConnectionException('Offline'))
            : $sequence->push(['cms' => ['releases' => $releases], 'plugins' => []]);
    }

    Http::fake([Api::craftApiEndpoint().'/updates*' => $sequence]);
}

/** @return list<string> The messages of the health check notifications admins were sent, in order */
function healthCheckMessages(User $admin): array
{
    $notifiable = UserModel::query()->findOrFail($admin->id);

    // Each channel is sent separately, so a notification is listed once per channel
    return Notification::sent($admin, HealthCheckFailed::class)
        ->unique(fn (HealthCheckFailed $notification): int => spl_object_id($notification))
        ->map(fn (HealthCheckFailed $notification): string => $notification->toDatabase($notifiable)['message'])
        ->values()
        ->all();
}

class QuietHealthCheck extends HealthCheck
{
    public static bool $passes = false;

    public static ?Closure $schedule = null;

    public static function handle(): string
    {
        return 'test:quiet';
    }

    public static function label(): string
    {
        return 'Quiet';
    }

    public static function schedule(CallbackEvent $event): CallbackEvent
    {
        return self::$schedule ? (self::$schedule)($event) : $event->hourly();
    }

    public function run(): HealthCheckResult
    {
        return self::$passes ? HealthCheckResult::passed() : HealthCheckResult::failed('Something is wrong.', actions: [
            new ActionItem()->label('Fix it')->action(['type' => 'http', 'method' => 'POST', 'url' => '/admin/fix']),
            new ActionItem()->label('Read more')->href('https://craftcms.com/docs'),
        ]);
    }
}

class NaggingHealthCheck extends HealthCheck
{
    public static ?DateInterval $remindAfter = null;

    public static function handle(): string
    {
        return 'test:nagging';
    }

    public static function label(): string
    {
        return 'Nagging';
    }

    public static function notificationType(): ?string
    {
        return DebugModeNotificationType::class;
    }

    public static function remindAfter(): ?DateInterval
    {
        return self::$remindAfter;
    }

    public function run(): HealthCheckResult
    {
        return HealthCheckResult::failed('Still wrong.');
    }
}

class TranslatedHealthCheck extends NaggingHealthCheck
{
    public static function handle(): string
    {
        return 'test:translated';
    }

    public function run(): HealthCheckResult
    {
        return HealthCheckResult::failed(t('Save'));
    }
}

it('repeats a failure on the next run after its reminder interval, even one that starts a few seconds earlier', function () {
    NaggingHealthCheck::$remindAfter = CarbonInterval::day();

    $this->travelTo(today()->addSeconds(10));
    $this->healthChecks->run(NaggingHealthCheck::class);
    $this->travelTo(now()->addDay()->startOfDay()->addSeconds(2));
    $this->healthChecks->run(NaggingHealthCheck::class);

    expect(healthCheckMessages($this->admin))->toHaveCount(2);
});

it('repeats a failure as often as its check says', function (?DateInterval $remindAfter, int $expected) {
    NaggingHealthCheck::$remindAfter = $remindAfter;

    $this->healthChecks->run(NaggingHealthCheck::class);
    $this->travel(2)->hours();
    $this->healthChecks->run(NaggingHealthCheck::class);
    $this->travel(2)->days();
    $this->healthChecks->run(NaggingHealthCheck::class);
    $this->travel(30)->days();
    $this->healthChecks->run(NaggingHealthCheck::class);

    expect(healthCheckMessages($this->admin))->toHaveCount($expected);
})->with([
    'every hour' => [CarbonInterval::hour(), 4],
    'every day' => [CarbonInterval::day(), 3],
    'every 3 days' => [CarbonInterval::days(3), 2],
    'never' => [null, 1],
]);

it('registers the notification types of the checks', function () {
    app(HealthCheckTypes::class)->register(QuietHealthCheck::class);

    expect(app(NotificationTypes::class)->getTypeByHandle('craft:criticalUpdates'))->toBe(CriticalUpdatesNotificationType::class)
        ->and(app(NotificationTypes::class)->getTypeByHandle('craft:debugMode'))->toBe(DebugModeNotificationType::class);
});

it('tells admins about critical releases only, through the control panel and email', function () {
    $user = UserModel::factory()->withPermissions(['accessCp'])->createElement(['admin' => false, 'username' => 'editor']);
    fakeCraftReleases([['version' => '6.0.2'], ['version' => '6.0.1', 'critical' => true]]);

    $result = $this->healthChecks->run(CriticalUpdatesCheck::class);

    $channels = [];
    Notification::assertSentTo($this->admin, HealthCheckFailed::class, function (HealthCheckFailed $notification, array $sentChannels) use (&$channels): bool {
        $channels = [...$channels, ...$sentChannels];

        return true;
    });
    expect($channels)->toBe([DatabaseChannel::class, MailChannel::class]);
    Notification::assertNotSentTo($user, HealthCheckFailed::class);
    expect($result->status)->toBe(HealthCheckStatus::Failed)
        ->and(healthCheckMessages($this->admin))->toHaveCount(1)
        ->and(healthCheckMessages($this->admin)[0])->toBe("Install these critical updates as soon as possible:\n\n- Craft CMS 6.0.1")
        ->and($this->healthChecks->results()->get('craft:criticalUpdates')->status)->toBe('failed');
});

it('sends the same failure once a week, and again as soon as it changes', function () {
    $critical = ['version' => '6.0.1', 'critical' => true];
    fakeCraftReleases([$critical], [$critical], [$critical], [['version' => '6.0.2', 'critical' => true], $critical]);

    $this->healthChecks->run(CriticalUpdatesCheck::class);
    $this->travel(6)->days();
    $this->healthChecks->run(CriticalUpdatesCheck::class);
    $this->travel(2)->days();
    $this->healthChecks->run(CriticalUpdatesCheck::class);
    $this->healthChecks->run(CriticalUpdatesCheck::class);

    expect(healthCheckMessages($this->admin))->toHaveCount(3)
        ->and(healthCheckMessages($this->admin)[2])->toContain('6.0.2, 6.0.1');
});

it('saves a failed check’s result when its notification can’t be sent, and sends it on the next run', function () {
    $notifications = Mockery::mock(Notifications::class);
    $notifications->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP is down'));
    $notifications->shouldReceive('send')->once()->andReturnTrue();
    $healthChecks = new HealthChecks(app(HealthCheckTypes::class), $notifications);

    $healthChecks->run(NaggingHealthCheck::class);
    $result = $healthChecks->results()->get('test:nagging');
    expect($result->status)->toBe('failed')->and($result->dateNotified)->toBeNull();

    $healthChecks->run(NaggingHealthCheck::class);
    expect($healthChecks->results()->get('test:nagging')->dateNotified)->not->toBeNull();
});

it('sends a failure once, whichever language it runs in', function () {
    I18N::withLocale('nl', null, fn () => $this->healthChecks->run(TranslatedHealthCheck::class));
    $this->healthChecks->run(TranslatedHealthCheck::class);

    expect(healthCheckMessages($this->admin))->toBe(['Save'])
        ->and($this->healthChecks->results()->get('test:translated')->message)->toBe('Save');
});

it('sends a failure again after the check passes, but not after it couldn’t check', function () {
    $critical = ['version' => '6.0.1', 'critical' => true];
    fakeCraftReleases([$critical], [], [$critical], [['version' => '6.0.2']], [$critical]);

    $this->healthChecks->run(CriticalUpdatesCheck::class);
    expect($this->healthChecks->run(CriticalUpdatesCheck::class)->status)->toBe(HealthCheckStatus::Unknown);
    $this->healthChecks->run(CriticalUpdatesCheck::class);
    expect($this->healthChecks->run(CriticalUpdatesCheck::class)->status)->toBe(HealthCheckStatus::Passed);
    $this->healthChecks->run(CriticalUpdatesCheck::class);

    expect(healthCheckMessages($this->admin))->toHaveCount(2);
});

it('sends a failure once its notification type is turned back on', function () {
    config()->set('app.debug', true);
    $environment = app()->environment();
    app()->instance('env', 'production');

    try {
        app()->instance(Settings::class, new Settings(['types' => ['craft:debugMode' => ['enabled' => false]]]));
        $this->healthChecks->run(DebugModeCheck::class);
        expect(healthCheckMessages($this->admin))->toBe([]);

        app()->instance(Settings::class, new Settings([]));
        $this->healthChecks->run(DebugModeCheck::class);
        expect(healthCheckMessages($this->admin))->toHaveCount(1);
    } finally {
        app()->instance('env', $environment);
    }
});

it('only fails the debug mode check in production', function (string $environment, bool $debug, HealthCheckStatus $status) {
    config()->set('app.debug', $debug);
    $original = app()->environment();
    app()->instance('env', $environment);

    try {
        expect(app(DebugModeCheck::class)->run()->status)->toBe($status);
    } finally {
        app()->instance('env', $original);
    }
})->with([
    'debug in production' => ['production', true, HealthCheckStatus::Failed],
    'debug in staging' => ['staging', true, HealthCheckStatus::Passed],
    'no debug in production' => ['production', false, HealthCheckStatus::Passed],
]);

it('lists checks in the Health utility and runs them from it', function () {
    app(HealthCheckTypes::class)->register(QuietHealthCheck::class);
    actingAs(UserModel::query()->findOrFail($this->admin->id));

    get('admin/utilities/health')->assertOk()->assertSee('Not checked yet', false);

    post(route('craft.cp.utilities.health.run'))->assertRedirect();

    get('admin/utilities/health')->assertOk()->assertSee('Something is wrong.', false);
    get('admin/utilities/system-report')->assertOk()->assertSee('1 of 3 health checks failed.', false);
});

it('runs only the posted check, such as after one of its actions', function () {
    app(HealthCheckTypes::class)->register(QuietHealthCheck::class);
    actingAs(UserModel::query()->findOrFail($this->admin->id));

    post(route('craft.cp.utilities.health.run'), ['check' => 'test:quiet'])->assertRedirect();

    expect($this->healthChecks->results()->keys()->all())->toBe(['test:quiet']);

    post(route('craft.cp.utilities.health.run'), ['check' => 'test:missing'])->assertNotFound();
});

it('schedules each check as often as it says', function () {
    app(HealthCheckTypes::class)->register(QuietHealthCheck::class);
    app()->forgetInstance(Schedule::class);

    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_starts_with((string) $event->description, 'craft:health-checks:'))
        ->mapWithKeys(fn ($event): array => [$event->description => $event->expression])
        ->all();

    expect($events)->toBe([
        'craft:health-checks:craft:criticalUpdates' => '0 0 * * *',
        'craft:health-checks:craft:debugMode' => '0 0 * * *',
        'craft:health-checks:test:quiet' => '0 * * * *',
    ]);
});

it('says when each check runs next', function (Closure $schedule, string $nextCheck) {
    $this->travelTo(Date::parse('2026-12-17 14:20:05', 'UTC'));
    config()->set('app.schedule_timezone', 'UTC');
    QuietHealthCheck::$schedule = $schedule;
    app(HealthCheckTypes::class)->register(QuietHealthCheck::class);

    expect(collect(Health::checks())->pluck('nextCheck', 'label')->all())->toBe([
        'Critical updates' => '2026-12-18T00:00:00+00:00',
        'Debug mode in production' => '2026-12-18T00:00:00+00:00',
        'Quiet' => $nextCheck,
    ]);
})->with([
    'every few seconds' => [fn (CallbackEvent $event) => $event->everyThirtySeconds(), '2026-12-17T14:20:35+00:00'],
    'every few minutes' => [fn (CallbackEvent $event) => $event->everyFiveMinutes(), '2026-12-17T14:25:00+00:00'],
    'hourly' => [fn (CallbackEvent $event) => $event->hourlyAt(17), '2026-12-17T15:17:00+00:00'],
    'weekly' => [fn (CallbackEvent $event) => $event->weeklyOn(1, '8:00'), '2026-12-21T08:00:00+00:00'],
    'a cron expression' => [fn (CallbackEvent $event) => $event->cron('30 2 * * 1,3,5'), '2026-12-18T02:30:00+00:00'],
]);

it('says when a check runs next in the scheduler’s time zone', function () {
    $this->travelTo(Date::parse('2026-12-17 14:20:05', 'UTC'));
    config()->set('app.schedule_timezone', 'America/New_York');

    expect(collect(Health::checks())->firstWhere('handle', 'craft:debugMode')['nextCheck'])
        ->toBe('2026-12-18T00:00:00-05:00');
});

it('doesn’t run scheduled checks while a Craft update is pending', function () {
    Updates::shouldReceive('isCraftUpdatePending')->andReturnTrue();
    app()->forgetInstance(Schedule::class);

    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_starts_with((string) $event->description, 'craft:health-checks:'));

    expect($events)->not->toBeEmpty()
        ->and($events->filter(fn ($event): bool => $event->filtersPass(app())))->toBeEmpty();
});

it('summarizes the checks’ results', function () {
    $checks = app(HealthCheckTypes::class);

    expect(Health::summary())->toBe('Some health checks haven’t run yet.');

    config()->set('app.debug', false);
    fakeCraftReleases([], [['version' => '6.0.1']]);
    $this->healthChecks->runAll();
    expect(Health::summary())->toBe('1 health check couldn’t run.');

    $this->healthChecks->runAll();
    expect(Health::summary())->toBe('All 2 health checks passed.');

    $checks->register(QuietHealthCheck::class);
    $this->healthChecks->run(QuietHealthCheck::class);
    expect(Health::summary())->toBe('1 of 3 health checks failed.');
});

it('shows each check’s notification, which admins can edit in a slideout', function () {
    app(HealthCheckTypes::class)->register(QuietHealthCheck::class);
    app()->instance(Settings::class, new Settings(['types' => ['craft:debugMode' => ['enabled' => false]]]));
    $notifications = fn (): array => collect(Health::checks())->pluck('notification', 'label')->all();

    actingAs(UserModel::query()->findOrFail($this->admin->id));

    expect($notifications())->toBe([
        'Critical updates' => [
            'label' => 'Critical updates available',
            'enabled' => true,
            'editUrl' => route('craft.cp.settings.notifications.edit', ['typeHandle' => 'craft:criticalUpdates']),
        ],
        'Debug mode in production' => [
            'label' => 'Debug mode on in production',
            'enabled' => false,
            'editUrl' => route('craft.cp.settings.notifications.edit', ['typeHandle' => 'craft:debugMode']),
        ],
        'Quiet' => null,
    ]);

    actingAs(UserModel::factory()->withPermissions(['accessCp', 'utility:health'])->create(['admin' => false]));

    expect(collect($notifications())->pluck('editUrl')->all())->toBe([null, null, null]);
});

it('shows a failed check’s actions until it passes', function () {
    app(HealthCheckTypes::class)->register(QuietHealthCheck::class);
    $actions = fn (): array => collect(collect(Health::checks())->firstWhere('handle', 'test:quiet')['actions'])
        ->map(fn (array $action): array => [$action['label'], $action['href'], $action['action']])
        ->all();

    $this->healthChecks->run(QuietHealthCheck::class);

    expect($actions())->toBe([
        ['Fix it', null, ['type' => 'http', 'method' => 'POST', 'url' => '/admin/fix']],
        ['Read more', 'https://craftcms.com/docs', null],
    ]);

    QuietHealthCheck::$passes = true;
    $this->healthChecks->run(QuietHealthCheck::class);

    expect($actions())->toBe([]);
});

it('sends a failed check’s link actions as the notification’s buttons', function () {
    $notifiable = UserModel::query()->findOrFail($this->admin->id);
    $notification = new HealthCheckFailed(NaggingHealthCheck::class, HealthCheckResult::failed('Still wrong.', actions: [
        new ActionItem()->label('Fix it')->action(['type' => 'http', 'method' => 'POST', 'url' => '/admin/fix']),
        new ActionItem()->label('View updates')->href('https://example.com/updates'),
    ]));

    expect(collect($notification->toDatabase($notifiable)['buttons'])->map(fn (array $button): array => [$button['label'], $button['url']])->all())
        ->toBe([['View updates', 'https://example.com/updates']])
        ->and($notification->toDatabase($notifiable)['url'])->toBe('https://example.com/updates');
});
