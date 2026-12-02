<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\ChannelTypes\EmailAddressesChannelType;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\CraftNotification;
use CraftCms\Cms\Notification\DestinationNotifiable;
use CraftCms\Cms\Notification\DestinationNotification;
use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\Notification\NotificationType;
use CraftCms\Cms\Notification\NotificationTypes;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\Notifications\MentionNotificationType;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

class NotificationsTestPersonalType extends NotificationType
{
    public static function handle(): string
    {
        return 'test:personal';
    }

    public static function label(): string
    {
        return 'Personal';
    }

    public static function recipientsLabel(): string
    {
        return 'One user';
    }
}

class NotificationsTestSiteWideType extends NotificationType implements SiteWideNotificationTypeInterface
{
    /** @var list<int> */
    public static array $defaultRecipientIds = [];

    public static function handle(): string
    {
        return 'test:siteWide';
    }

    public static function label(): string
    {
        return 'Site-wide';
    }

    public static function recipientsLabel(): string
    {
        return 'Some users';
    }

    public static function defaultRecipients(): Collection
    {
        return User::find()->id(self::$defaultRecipientIds)->collect()->whereInstanceOf(User::class)->values();
    }
}

class BrokenChannelType extends EmailAddressesChannelType
{
    public function __construct(array|object $config = [])
    {
        if ($config !== []) {
            throw new RuntimeException('Missing credentials');
        }

        parent::__construct($config);
    }

    public function handle(): string
    {
        return 'broken';
    }
}

/** @param array<string, array<string, mixed>> $types */
function notificationSettings(array $types): void
{
    app()->instance(Settings::class, new Settings(['types' => $types]));
}

function siteWideNotification(): CraftNotification
{
    return new CraftNotification('Something happened.')->notificationType(NotificationsTestSiteWideType::class);
}

beforeEach(function () {
    Edition::set(Edition::Pro);
    Notification::fake();
    notificationSettings([]);

    $this->admin = User::find()->admin()->one();
    $this->defaultRecipient = UserModel::factory()->createElement();
    $this->groupMember = UserModel::factory()->createElement();
    $this->group = UserGroup::factory()->create();
    $this->group->users()->sync([$this->groupMember->id]);
    NotificationsTestSiteWideType::$defaultRecipientIds = [$this->defaultRecipient->id];
});

it('sends notifications through the channels chosen for their type', function () {
    $notification = new CraftNotification('Hello')->notificationType(NotificationsTestPersonalType::class);
    $untyped = new CraftNotification('Hello');

    expect($notification->via($this->admin))->toBe([DatabaseChannel::class])
        ->and($untyped->via($this->admin))->toBe([DatabaseChannel::class]);

    notificationSettings(['test:personal' => ['channels' => ['email', 'removed-channel']]]);

    expect($notification->via($this->admin))->toBe([MailChannel::class])
        ->and($untyped->via($this->admin))->toBe([DatabaseChannel::class]);

    notificationSettings(['test:personal' => ['enabled' => false, 'channels' => ['cp', 'email']]]);

    expect($notification->via($this->admin))->toBe([]);
});

it('sends site-wide notifications to their default recipients until admins choose groups', function () {
    expect(app(Notifications::class)->send(siteWideNotification()))->toBeTrue();

    Notification::assertSentTo($this->defaultRecipient, CraftNotification::class);
    Notification::assertNotSentTo([$this->admin, $this->groupMember], CraftNotification::class);
});

it('sends site-wide notifications to the groups and admins an admin chose instead of the defaults', function () {
    notificationSettings(['test:siteWide' => ['channels' => ['cp'], 'recipients' => [$this->group->uid, Settings::ADMINS]]]);

    app(Notifications::class)->send(siteWideNotification());

    Notification::assertSentTo([$this->groupMember, $this->admin], CraftNotification::class);
    Notification::assertNotSentTo($this->defaultRecipient, CraftNotification::class);
});

it('falls back to default recipients when every chosen group was deleted', function () {
    notificationSettings(['test:siteWide' => ['channels' => ['cp'], 'recipients' => [$this->group->uid]]]);
    $this->group->delete();

    app(Notifications::class)->send(siteWideNotification());

    Notification::assertSentTo($this->defaultRecipient, CraftNotification::class);
    Notification::assertNotSentTo($this->groupMember, CraftNotification::class);
});

it('reports site-wide notifications with no channels or destinations as not sent', function () {
    notificationSettings(['test:siteWide' => ['channels' => []]]);

    expect(app(Notifications::class)->send(siteWideNotification()))->toBeFalse();
});

it('sends site-wide notifications only through the channels the notification chooses for each recipient', function () {
    notificationSettings(['test:siteWide' => ['channels' => ['cp', 'email'], 'recipients' => [Settings::ADMINS]]]);
    $notification = new class('Something happened.') extends CraftNotification
    {
        public function via(CraftUser $notifiable): array
        {
            return [DatabaseChannel::class];
        }
    };

    app(Notifications::class)->send($notification->notificationType(NotificationsTestSiteWideType::class));

    Notification::assertSentTo($this->admin, $notification::class, fn (CraftNotification $sent, array $channels): bool => $channels === [DatabaseChannel::class]);
    Notification::assertNotSentTo($this->admin, $notification::class, fn (CraftNotification $sent, array $channels): bool => in_array(MailChannel::class, $channels, true));
});

it('reports queued site-wide notifications with no channels or destinations as not sent', function () {
    notificationSettings(['test:siteWide' => ['channels' => []]]);
    $notification = new class('Something happened.') extends CraftNotification implements ShouldQueue {};

    expect(app(Notifications::class)->send($notification->notificationType(NotificationsTestSiteWideType::class)))->toBeFalse();
});

it('sends site-wide notifications to the other recipients and destinations when a destination’s channel type can’t be made', function () {
    Exceptions::fake();
    app(ChannelTypes::class)->register(BrokenChannelType::class);
    app()->instance(Settings::class, new Settings([
        'types' => ['test:siteWide' => ['channels' => ['broken', 'cp', 'ops'], 'recipients' => [Settings::ADMINS]]],
        'channels' => [
            'broken' => ['name' => 'Broken', 'type' => 'broken', 'settings' => ['addresses' => 'ops@example.com']],
            'ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com']],
        ],
    ]));

    expect(app(Notifications::class)->send(siteWideNotification()))->toBeTrue();
    Notification::assertSentTo($this->admin, CraftNotification::class);
    Notification::assertSentTo(new DestinationNotifiable, DestinationNotification::class, fn (DestinationNotification $notification): bool => $notification->channelHandle === 'ops');
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Missing credentials');
});

it('reports site-wide notifications whose only destination has an unavailable channel type as not sent', function () {
    app()->instance(Settings::class, new Settings([
        'types' => ['test:siteWide' => ['channels' => ['ops']]],
        'channels' => ['ops' => ['name' => 'Ops', 'type' => 'uninstalled-plugin-type', 'settings' => []]],
    ]));

    expect(app(Notifications::class)->send(siteWideNotification()))->toBeFalse();
});

it('sends site-wide notifications through the channels that work when another one fails', function () {
    Notification::swap(new ChannelManager(app()));
    Exceptions::fake();
    app()->bind(MailChannel::class, fn () => new class
    {
        public function send(mixed $notifiable, mixed $notification): never
        {
            throw new RuntimeException('SMTP is down');
        }
    });
    notificationSettings(['test:siteWide' => ['channels' => ['email', 'cp'], 'recipients' => [Settings::ADMINS]]]);

    expect(app(Notifications::class)->send(siteWideNotification()))->toBeTrue()
        ->and(UserModel::query()->findOrFail($this->admin->id)->notifications()->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'SMTP is down');
});

it('doesn’t send site-wide notifications of disabled types', function () {
    notificationSettings(['test:siteWide' => ['enabled' => false]]);

    expect(app(Notifications::class)->send(siteWideNotification()))->toBeFalse();

    Notification::assertNothingSent();
});

it('sends other notifications to the notifiables it’s given, unless their type is disabled', function () {
    $personal = fn () => new CraftNotification('Hello')->notificationType(NotificationsTestPersonalType::class);

    expect(app(Notifications::class)->send($personal(), $this->groupMember))->toBeTrue()
        ->and(app(Notifications::class)->send(new CraftNotification('Untyped'), [$this->admin]))->toBeTrue()
        ->and(app(Notifications::class)->send($personal(), []))->toBeFalse();

    Notification::assertSentTo($this->groupMember, CraftNotification::class);
    Notification::assertSentTo($this->admin, CraftNotification::class, fn (CraftNotification $sent): bool => $sent->getNotificationType() === null);
    Notification::assertNotSentTo($this->defaultRecipient, CraftNotification::class);

    notificationSettings(['test:personal' => ['enabled' => false]]);

    expect(app(Notifications::class)->send($personal(), $this->defaultRecipient))->toBeFalse();

    Notification::assertNotSentTo($this->defaultRecipient, CraftNotification::class);
});

it('takes notifiables only for notifications that aren’t site-wide', function () {
    expect(fn () => app(Notifications::class)->send(siteWideNotification(), $this->admin))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(Notifications::class)->send(
            new CraftNotification('Hello')->notificationType(NotificationsTestPersonalType::class),
        ))->toThrow(InvalidArgumentException::class);

    Notification::assertNothingSent();
});

it('rechecks a type’s channels when a queued notification is delivered', function () {
    $notification = new CraftNotification('Hello')->notificationType(NotificationsTestPersonalType::class);
    notificationSettings(['test:personal' => ['channels' => ['cp', 'email']]]);

    expect($notification->shouldSend($this->admin, MailChannel::class))->toBeTrue();

    notificationSettings(['test:personal' => ['channels' => ['cp']]]);

    expect($notification->shouldSend($this->admin, MailChannel::class))->toBeFalse()
        ->and($notification->shouldSend($this->admin, DatabaseChannel::class))->toBeTrue()
        ->and(new CraftNotification('Untyped')->shouldSend($this->admin, DatabaseChannel::class))->toBeTrue();

    notificationSettings(['test:personal' => ['enabled' => false, 'channels' => ['cp']]]);

    expect($notification->shouldSend($this->admin, DatabaseChannel::class))->toBeFalse();
});

it('only registers types whose handles the control panel can route to', function () {
    $type = fn (string $handle): string => (new class extends NotificationType
    {
        public static string $testHandle = '';

        public static function handle(): string
        {
            return self::$testHandle;
        }

        public static function label(): string
        {
            return 'Handle test';
        }

        public static function recipientsLabel(): string
        {
            return 'Nobody';
        }
    })::class;

    foreach (['orders', 'orders:', 'channels'] as $handle) {
        $class = $type($handle);
        $class::$testHandle = $handle;

        expect(fn () => app(NotificationTypes::class)->register($class))->toThrow(InvalidArgumentException::class);
    }
});

it('rejects recipients for types that choose their own', function () {
    $settings = new Settings(['types' => [MentionNotificationType::handle() => ['recipients' => [Settings::ADMINS]]]]);

    expect($settings->validate())->toBeFalse()
        ->and($settings->errors()->has('types.craft:mention.recipients'))->toBeTrue();
});

it('emails notifications with the control panel notification system message', function () {
    $notifiable = UserModel::query()->findOrFail($this->admin->id);
    $mail = new CraftNotification('Something is wrong.')
        ->title('Problem')
        ->url('https://example.com/fix')
        ->toMail($notifiable);
    $message = $mail->renderedMessage();
    $html = $mail->render();
    $mail->build();
    // The text template has CRLF line endings on Windows checkouts
    $text = str_replace("\r\n", "\n", view($mail->textView, $mail->buildViewData())->render());

    expect($message->subject)->toBe('Problem')
        ->and($message->htmlBody)->toContain('<h1>Problem</h1>')
        ->and($html)->toContain('Something is wrong.')
        ->and($html)->toMatch('/<a href="https:\/\/example\.com\/fix" class="button button-primary"[^>]*>View<\/a>/')
        ->and($text)->toContain("Something is wrong.\n\nView: https://example.com/fix");
});

it('emails a notification’s first button in place of a View button', function () {
    $mail = new CraftNotification('Something is wrong.')
        ->title('Problem')
        ->url('https://example.com/problem')
        ->buttons([
            new NotificationButtonData('Fix it', 'https://example.com/fix'),
            new NotificationButtonData('Read more', 'https://example.com/docs'),
        ])
        ->toMail(UserModel::query()->findOrFail($this->admin->id));

    expect($mail->render())
        ->toMatch('/<a href="https:\/\/example\.com\/fix" class="button button-primary"[^>]*>Fix it<\/a>/')
        ->not->toContain('>View</a>')
        ->not->toContain('Read more');
});

it('translates the email’s button label', function () {
    $html = new CraftNotification('Something is wrong.')
        ->buttons([new NotificationButtonData('cp_notification_heading', 'https://example.com/fix')])
        ->toMail(UserModel::query()->findOrFail($this->admin->id))
        ->render();

    expect($html)->toContain('>When a notification is sent by email:</a>');
});

it('emails notifications without a URL without a button', function () {
    $html = new CraftNotification('Something is wrong.')
        ->title('Problem')
        ->toMail(UserModel::query()->findOrFail($this->admin->id))
        ->render();

    expect($html)->toContain('Something is wrong.')->not->toContain('button-primary');
});
