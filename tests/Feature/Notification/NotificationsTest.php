<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\CraftNotification;
use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\Notification\NotificationType;
use CraftCms\Cms\Notification\NotificationTypes;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\Release\Notifications\ReleaseFailedNotificationType;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Conditions\GroupConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\Notifications\MentionNotificationType;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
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
    /** The UID of the user group its default recipient condition matches */
    public static string $defaultGroupUid = '';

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

    public static function defaultRecipientCondition(): UserCondition
    {
        return new UserCondition(User::class, [
            'conditionRules' => [['class' => GroupConditionRule::class, 'values' => [self::$defaultGroupUid]]],
        ]);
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
    $defaultGroup = UserGroup::factory()->create();
    $defaultGroup->users()->sync([$this->defaultRecipient->id]);
    NotificationsTestSiteWideType::$defaultGroupUid = $defaultGroup->uid;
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

it('sends site-wide notifications to the users who match their default recipient condition', function () {
    expect(app(Notifications::class)->send(siteWideNotification()))->toBeTrue();

    Notification::assertSentTo($this->defaultRecipient, CraftNotification::class);
    Notification::assertNotSentTo([$this->admin, $this->groupMember], CraftNotification::class);
});

it('sends site-wide notifications to the users who match the condition an admin chose instead', function () {
    notificationSettings(['test:siteWide' => ['channels' => ['cp'], 'recipientCondition' => [
        'class' => UserCondition::class,
        'conditionRules' => [
            'operator' => 'or',
            'rules' => [
                ['class' => GroupConditionRule::class, 'values' => [$this->group->uid]],
                ['class' => AdminConditionRule::class, 'value' => true],
            ],
        ],
    ]]]);

    app(Notifications::class)->send(siteWideNotification());

    Notification::assertSentTo([$this->groupMember, $this->admin], CraftNotification::class);
    Notification::assertNotSentTo($this->defaultRecipient, CraftNotification::class);
});

it('sends release failures to admins and users who can manage releases', function () {
    app(UserPermissions::class)->saveGroupPermissions($this->group->id, ['manageReleases']);

    expect(app(Notifications::class)->recipients(ReleaseFailedNotificationType::class)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->admin->id, $this->groupMember->id])->sort()->values()->all());
});

it('sends site-wide notifications to no one when their recipient condition can’t be loaded', function () {
    notificationSettings(['test:siteWide' => ['channels' => ['cp'], 'recipientCondition' => [
        'class' => 'Missing\\Plugin\\Condition',
        'conditionRules' => [['class' => 'Missing\\Plugin\\Rule']],
    ]]]);

    app(Notifications::class)->send(siteWideNotification());

    Notification::assertNothingSent();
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

it('rejects recipient conditions for types that choose their own recipients', function () {
    $settings = new Settings(['types' => [MentionNotificationType::handle() => ['recipientCondition' => [
        'class' => UserCondition::class,
        'conditionRules' => [['class' => AdminConditionRule::class, 'value' => true]],
    ]]]]);

    expect($settings->validate())->toBeFalse()
        ->and($settings->errors()->has('types.craft:mention.recipientCondition'))->toBeTrue();
});

it('emails notifications with the control panel notification system message', function () {
    $notifiable = UserModel::query()->findOrFail($this->admin->id);
    $message = new CraftNotification('Something is wrong.')
        ->title('Problem')
        ->url('https://example.com/fix')
        ->toMail($notifiable)
        ->renderedMessage();

    expect($message->subject)->toBe('Problem')
        ->and($message->textBody)->toContain('Something is wrong.')
        ->and($message->textBody)->toContain('https://example.com/fix');
});
