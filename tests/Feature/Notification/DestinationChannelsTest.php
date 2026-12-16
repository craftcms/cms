<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\CraftNotification;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Notification\DestinationNotifiable;
use CraftCms\Cms\Notification\DestinationNotification;
use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\Notification\NotificationType;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\User\Conditions\EmailConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Notifications\MentionNotificationType;
use Illuminate\Mail\Mailer;
use Illuminate\Notifications\Notification as LaravelNotification;
use Illuminate\Support\Facades\Notification;

class DestinationChannelsTestType extends NotificationType implements SiteWideNotificationTypeInterface
{
    public static function handle(): string
    {
        return 'test:destination';
    }

    public static function label(): string
    {
        return 'Destination test';
    }

    public static function recipientsLabel(): string
    {
        return 'Nobody';
    }

    public static function defaultRecipientCondition(): UserCondition
    {
        return new UserCondition(User::class, [
            'conditionRules' => [['class' => EmailConditionRule::class, 'operator' => '=', 'value' => 'nobody@example.invalid']],
        ]);
    }
}

/** @param array<string, mixed> $channels */
function destinationSettings(array $channels, array $types = []): void
{
    app()->instance(Settings::class, new Settings(['channels' => $channels, 'types' => $types]));
}

function destinationTestNotification(): CraftNotification
{
    return new CraftNotification('The **build** failed.')
        ->notificationType(DestinationChannelsTestType::class)
        ->title('Build failed')
        ->url('https://example.com/builds/7');
}

function defineCapturingChannelType(): object
{
    $sent = new ArrayObject;
    Notification::extend('capture', fn () => new class($sent)
    {
        public function __construct(private ArrayObject $sent) {}

        public function send(object $notifiable, LaravelNotification $notification): void
        {
            $this->sent[] = [
                'route' => $notifiable->routeNotificationFor('capture', $notification),
                'message' => $notification->toCapture($notifiable),
            ];
        }
    });

    app(ChannelTypes::class)->extend(
        handle: 'capture',
        label: 'Capture',
        channel: 'capture',
        settings: ['room' => 'Room', 'prefix' => 'Prefix'],
        message: fn (NotificationMessage $message, array $settings): string => "{$settings['prefix']} {$message->title}: {$message->message} {$message->url}",
    );

    return $sent;
}

it('sends site-wide notifications once to each destination channel, even without recipients', function () {
    Notification::fake();
    destinationSettings(
        ['ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com']]],
        ['test:destination' => ['channels' => ['cp', 'ops']]],
    );

    expect(app(Notifications::class)->send(destinationTestNotification()))->toBeTrue();

    Notification::assertSentToTimes(new DestinationNotifiable, DestinationNotification::class, 1);
    Notification::assertSentTo(new DestinationNotifiable, DestinationNotification::class, fn (DestinationNotification $notification): bool => $notification->channelHandle === 'ops'
        && $notification->message->title === 'Build failed'
        && $notification->message->url === 'https://example.com/builds/7');
});

it('emails destination addresses with the notification’s content', function () {
    destinationSettings(
        ['ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com, oncall@example.com']]],
        ['test:destination' => ['channels' => ['ops']]],
    );

    app(Notifications::class)->send(destinationTestNotification());

    $messages = app(Mailer::class)->getSymfonyTransport()->messages();

    expect($messages)->toHaveCount(1);

    $email = $messages[0]->getOriginalMessage();

    expect(array_map(fn ($address) => $address->getAddress(), $email->getTo()))->toBe(['ops@example.com', 'oncall@example.com'])
        ->and($email->getSubject())->toBe('Build failed')
        ->and($email->getHtmlBody())->toContain('https://example.com/builds/7');
});

it('sends destination emails with the Reply-To address from the email settings', function () {
    ProjectConfig::set('email', [...ProjectConfig::get('email') ?? [], 'replyToEmail' => 'support@example.com']);
    destinationSettings(
        ['ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com']]],
        ['test:destination' => ['channels' => ['ops']]],
    );

    app(Notifications::class)->send(destinationTestNotification());

    $email = app(Mailer::class)->getSymfonyTransport()->messages()[0]->getOriginalMessage();

    expect(array_map(fn ($address) => $address->getAddress(), $email->getReplyTo()))->toBe(['support@example.com']);
});

it('skips a queued delivery when its channel now sends through another Laravel channel, or was deleted', function () {
    defineCapturingChannelType();
    $notification = new DestinationNotification(new NotificationMessage('Build failed', 'It failed.', null, 'Destination test'), 'ops');

    destinationSettings(['ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com']]]);

    expect($notification->shouldSend(new DestinationNotifiable, 'mail'))->toBeTrue();

    destinationSettings(['ops' => ['name' => 'Ops', 'type' => 'capture', 'settings' => ['room' => '#ops', 'prefix' => '>']]]);

    expect($notification->shouldSend(new DestinationNotifiable, 'mail'))->toBeFalse()
        ->and($notification->shouldSend(new DestinationNotifiable, 'capture'))->toBeTrue();

    destinationSettings([]);

    expect($notification->shouldSend(new DestinationNotifiable, 'capture'))->toBeFalse();
});

it('skips a queued delivery when its notification type was turned off or taken off the channel', function () {
    $ops = ['ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com']]];
    $notification = new DestinationNotification(
        new NotificationMessage('Build failed', 'It failed.'),
        'ops',
        notificationType: DestinationChannelsTestType::class,
    );

    destinationSettings($ops, ['test:destination' => ['channels' => ['ops']]]);

    expect($notification->shouldSend(new DestinationNotifiable, 'mail'))->toBeTrue();

    destinationSettings($ops, ['test:destination' => ['enabled' => false, 'channels' => ['ops']]]);

    expect($notification->shouldSend(new DestinationNotifiable, 'mail'))->toBeFalse();

    destinationSettings($ops, ['test:destination' => ['channels' => ['cp']]]);

    expect($notification->shouldSend(new DestinationNotifiable, 'mail'))->toBeFalse();
});

it('emails a notification’s buttons as its actions', function () {
    destinationSettings(
        ['ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com']]],
        ['test:destination' => ['channels' => ['ops']]],
    );

    app(Notifications::class)->send(destinationTestNotification()->buttons([
        new NotificationButtonData('Retry build', 'https://example.com/builds/7/retry'),
        new NotificationButtonData('Open logs', 'https://example.com/builds/7/logs'),
    ]));

    $html = app(Mailer::class)->getSymfonyTransport()->messages()[0]->getOriginalMessage()->getHtmlBody();

    expect($html)->toContain('Retry build')
        ->and($html)->toContain('https://example.com/builds/7/retry')
        ->and($html)->toContain('Open logs')
        ->and($html)->toContain('https://example.com/builds/7/logs')
        ->and($html)->not->toContain('>View<');
});

it('sends through channel types defined with a closure, with parsed settings', function () {
    $sent = defineCapturingChannelType();
    putenv('DESTINATION_TEST_ROOM=#builds');
    destinationSettings(
        ['builds' => ['name' => 'Builds', 'type' => 'capture', 'settings' => ['room' => '$DESTINATION_TEST_ROOM', 'prefix' => '[craft]']]],
        ['test:destination' => ['channels' => ['builds']]],
    );

    app(Notifications::class)->send(destinationTestNotification());
    putenv('DESTINATION_TEST_ROOM');

    expect($sent->getArrayCopy())->toBe([[
        'route' => '#builds',
        'message' => '[craft] Build failed: The **build** failed. https://example.com/builds/7',
    ]]);
});

it('sends test notifications to unsaved channel settings right away', function () {
    $sent = defineCapturingChannelType();

    app(Notifications::class)->sendTest(app(ChannelTypes::class)->make('capture', ['room' => '#test', 'prefix' => '>']));

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['route'])->toBe('#test')
        ->and($sent[0]['message'])->toStartWith('> Test notification:');
});

it('never sends personal notifications to destination channels', function () {
    destinationSettings(
        ['ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com']]],
        ['craft:mention' => ['channels' => ['cp', 'ops']]],
    );
    $settings = app(Settings::class);

    expect($settings->destinations(MentionNotificationType::class))->toBe([])
        ->and($settings->validate())->toBeFalse()
        ->and($settings->errors()->has('types.craft:mention.channels'))->toBeTrue();
});

it('validates the settings of the channels it saves, and the handles of every channel', function () {
    $settings = new Settings(['channels' => [
        'unsetEnv' => ['name' => 'Unset', 'type' => 'emailAddresses', 'settings' => ['addresses' => '$DESTINATION_TEST_UNSET_ADDRESSES']],
        'gone' => ['name' => 'Gone', 'type' => 'missing'],
        'email' => ['name' => 'Clash', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'a@example.com']],
        'new' => ['name' => 'New', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'a@example.com']],
        'id' => ['name' => 'Id', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'a@example.com']],
    ]]);
    $settings->setChannel('ops', ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com, not-an-address']]);

    expect($settings->validate())->toBeFalse()
        ->and(array_keys($settings->errors()->toArray()))->toEqualCanonicalizing([
            'channels.ops.settings.addresses',
            'channels.email',
            'channels.new',
            'channels.id',
        ]);

    $settings->setChannel('unsetEnv', $settings->channels['unsetEnv']);

    expect($settings->validate())->toBeFalse()
        ->and($settings->errors()->has('channels.unsetEnv.settings.addresses'))->toBeTrue();
});

it('skips destination channels whose type is no longer registered', function () {
    Notification::fake();
    destinationSettings(
        ['gone' => ['name' => 'Gone', 'type' => 'missing']],
        ['test:destination' => ['channels' => ['gone']]],
    );

    app(Notifications::class)->send(destinationTestNotification());

    Notification::assertNothingSent();
});
