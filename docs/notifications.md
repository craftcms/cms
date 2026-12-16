# Notifications

Craft gives administrators one place under **Settings → Notifications** to control which notifications Craft and plugins send, who receives them, and which channels deliver them. Notification types can deliver to the control panel notification center, to each recipient's email address, or to shared destination channels such as a team inbox or webhook.

> Notifications are persistent records meant for people to read and act on later. Short-lived feedback after a save or action belongs in [messages](messages.md), and audit trails belong in [activity logging](activity-logging.md).

Craft builds on Laravel's notification system and adds three concepts on top of it:

- **Notification types**: events Craft or a plugin notifies about, grouped into personal types and site-wide types.
- **Channels**: per-recipient channels (**Control panel** and **Email**) and configured destination channels that wrap Laravel notification channels.
- **Routing settings**: project config rules that turn types on or off, choose their channels, and filter the recipients of site-wide types.

## How notification routing works

Every registered notification type is either **personal** or **site-wide**:

- **Personal types** concern specific users determined when the notification is created, such as a user mentioned in a comment or the reviewers assigned to a draft. Personal notifications only go to per-recipient channels (**Control panel** and **Email**). They never go to shared destination channels, and administrators cannot override their recipients.
- **Site-wide types** concern the whole site, such as a failed scheduled release. Each type has a default recipient condition, which administrators can replace with their own user condition rules. Administrators can also route them to destination channels.

Craft ships with seven built-in notification types. The five workflow types live in `CraftCms\Cms\Workflow\UserReview`, one for each event in a user-review stage:

| Type | Handle | Kind | Default recipients | Default channels | System message |
| --- | --- | --- | --- | --- | --- |
| `MentionNotificationType` | `craft:mention` | Personal | The mentioned user | Control panel, Email | `comment_mention` |
| `ReviewRequestedNotificationType` | `craft:workflowReviewRequested` | Personal | The stage's reviewers who haven't reviewed the draft yet | Control panel, Email | `workflow_review_requested` |
| `ReviewCommentedNotificationType` | `craft:workflowReviewCommented` | Personal | The person who submitted the draft, or the reviewers when that person comments | Control panel, Email | `workflow_review_commented` |
| `ChangesRequestedNotificationType` | `craft:workflowChangesRequested` | Personal | The person who submitted the draft | Control panel, Email | `workflow_changes_requested` |
| `ApprovedNotificationType` | `craft:workflowApproved` | Personal | The person who submitted the draft and the users who can apply it | Control panel, Email | `workflow_approved` |
| `InvalidatedNotificationType` | `craft:workflowInvalidated` | Personal | The person who submitted the draft | Control panel, Email | `workflow_invalidated` |
| `ReleaseFailedNotificationType` | `craft:releaseFailed` | Site-wide | Active admins and users with the `manageReleases` permission | Control panel | `cp_notification` |

## Configuring notifications

Administrators manage notification routing from **Settings → Notifications**. Each registered type appears as a card showing its label, the plugin that registered it (if any), its description, its active recipients, its channels, and (in Craft Pro) the system message its emails use, which you can edit straight from the card.

Flip the switch on a card to turn a notification type on or off. For a type with no saved settings, this saves its current default channels, so later changes to the type's defaults no longer apply. Click the edit button on a card to open its settings in a slideout:

- **Status**: choose **Enabled**, **Disabled**, or an environment variable reference such as `$SEND_REVIEWS`. When controlled by an environment variable, Craft parses it as a boolean. An unset variable leaves the notification enabled, and `false` turns it off. The card displays the variable name in place of the switch because its value can differ per environment.
- **Recipients**: for site-wide types, edit the user condition rules that pick the recipients, such as a user group, a permission, an email domain, or whether the user is an admin. Active users who match the condition receive the notification. The field starts with the type's default condition, and a condition with no rules falls back to it. A condition that can't be loaded, such as one using a rule from an uninstalled plugin, matches no one. For personal types, this field is read-only and displays who receives the notification.
- **Channels**: choose any combination of **Control panel**, **Email**, and (for site-wide types) configured destination channels. Clearing all channels and saving stops the notification from sending anywhere; only types with no saved configuration use their `defaultChannels()`.
- **System Message** (Craft Pro): previews the system message the type uses when sending through the **Email** channel so you can customize its subject and body per language directly from the slideout. Changes apply everywhere that system message is used. Because Craft stores system messages in the database rather than project config, you can still edit them when `allowAdminChanges` is disabled.

### Project config

Craft stores notification settings and destination channels in project config under `notifications`:

```yaml
notifications:
  types:
    'craft:releaseFailed':
      enabled: '$SEND_RELEASE_FAILURES'
      channels:
        - cp
        - email
        - opsInbox
      recipientCondition:
        class: CraftCms\Cms\User\Conditions\UserCondition
        conditionRules:
          operator: and
          rules:
            - class: CraftCms\Cms\User\Conditions\PermissionConditionRule
              uid: 8c1d0e7a-3f2b-4a61-9e5d-2b7c4f9a1d30
              value: manageReleases
            - class: CraftCms\Cms\User\Conditions\GroupConditionRule
              uid: 3e9b7c2d-6a41-4f08-b5d3-9c1e2a4f7b80
              operator: in
              values:
                - 5f8a2b1c-8f30-4c9d-9a4e-1b2c3d4e5f60
  channels:
    opsInbox:
      name: 'Ops inbox'
      type: emailAddresses
      settings:
        addresses: '$OPS_ALERT_EMAILS'
```

Types with no entry under `notifications.types` stay enabled and use their default channels and recipients. If a plugin is uninstalled, its saved type settings stay in project config and are ignored until the plugin is installed again.

## Destination channels

Destination channels live under **Settings → Notifications → Channels**. Each channel sends site-wide notifications once to a fixed destination, such as a shared email address or a webhook URL, instead of sending one copy per user. A site-wide notification routed to a destination channel still sends there even when it has no user recipients.

Craft includes one built-in channel type, **Email addresses** (`CraftCms\Cms\Notification\ChannelTypes\EmailAddressesChannelType`, handle `emailAddresses`), which emails a comma-separated list of addresses using Craft's configured mail settings. Its **Email Addresses** field supports environment variables: type `$` to pick a variable such as `$OPS_ALERT_EMAILS`.

Channel handles must be valid Craft handles and cannot be `cp` or `email` (the reserved handles for per-recipient channels) or `new`. Renaming a channel's handle automatically updates every notification type that routes to it.

If a channel references a channel type that is no longer registered, such as after its plugin is uninstalled, Craft skips it when sending and shows a warning when you open the channel's settings.

### Testing a channel

Click **Send test** on a channel's edit screen to verify its configuration before saving. Craft validates the form, sends a test notification synchronously through the channel using the unsaved values, and returns you to the form with those values intact.

### Deleting a channel

When you delete a destination channel that notification types still route to, Craft displays a resolvable deletion blocker listing each affected notification type and whether it has other channels remaining. Confirming the resolution deletes the channel and removes it from those notification types.

## Creating a notification type

Plugins expose notifications in **Settings → Notifications** by creating a notification type class that extends `CraftCms\Cms\Notification\NotificationType` (which implements `CraftCms\Cms\Notification\Contracts\NotificationTypeInterface`).

### Personal notification type

Use a personal notification type when your code decides which user or users should receive each notification:

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce\Notifications;

use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\NotificationType;

use function CraftCms\Cms\t;

class OrderAssignedNotificationType extends NotificationType
{
    public static function handle(): string
    {
        return 'commerce:orderAssigned';
    }

    public static function label(): string
    {
        return t('Order assigned', category: 'commerce');
    }

    public static function description(): ?string
    {
        return t('Sent when an order is assigned to a staff member.', category: 'commerce');
    }

    public static function recipientsLabel(): string
    {
        return t('The assigned user', category: 'commerce');
    }

    public static function defaultChannels(): array
    {
        return [RecipientChannel::ControlPanel, RecipientChannel::Email];
    }
}
```

### Site-wide notification type

Implement `CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface` when administrators should be able to choose its recipients with user condition rules and route it to destination channels:

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce\Notifications;

use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\NotificationType;
use CraftCms\Cms\User\Conditions\PermissionConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;

use function CraftCms\Cms\t;

class OrderPlacedNotificationType extends NotificationType implements SiteWideNotificationTypeInterface
{
    public static function handle(): string
    {
        return 'commerce:orderPlaced';
    }

    public static function label(): string
    {
        return t('Order placed', category: 'commerce');
    }

    public static function description(): ?string
    {
        return t('Sent when a customer completes an order.', category: 'commerce');
    }

    public static function recipientsLabel(): string
    {
        return t('Users who can manage orders', category: 'commerce');
    }

    public static function defaultRecipientCondition(): UserCondition
    {
        return new UserCondition(User::class, [
            'conditionRules' => [
                ['class' => PermissionConditionRule::class, 'value' => 'commerce-manageOrders'],
            ],
        ]);
    }
}
```

### Registering notification types

Register your notification types from your plugin's service provider `boot()` method:

```php
use Acme\Commerce\Notifications\OrderAssignedNotificationType;
use Acme\Commerce\Notifications\OrderPlacedNotificationType;
use CraftCms\Cms\Notification\NotificationTypes;

public function boot(NotificationTypes $types): void
{
    $types->register(
        OrderAssignedNotificationType::class,
        OrderPlacedNotificationType::class,
    );
}
```

| Method | Required | Description |
| --- | --- | --- |
| `handle()` | Yes | Globally unique handle. A prefix, such as your plugin handle, then a colon and a name, such as `commerce:orderPlaced`. Handles must start with a letter and contain only letters, numbers, underscores, hyphens, and colons. Handles without a colon and a name throw `InvalidArgumentException`. Duplicate handles throw `InvalidArgumentException`. |
| `label()` | Yes | Display name shown on the Notifications screen and in the slideout. |
| `recipientsLabel()` | Yes | Describes who receives the notification. Shown as read-only for personal types and as the default recipient summary for site-wide types. |
| `description()` | No | Short explanation shown under the label. Defaults to `null`. |
| `defaultChannels()` | No | Returns a `list<RecipientChannel>` used when no settings are saved yet. Defaults to `[RecipientChannel::ControlPanel]`. |
| `systemMessage()` | No | Returns the key of the system message the type's emails use, shown in its edit slideout, or `null` to show none. Defaults to `'cp_notification'`. A type has at most one system message, so notifications that send different emails for different events should use a type for each event. |
| `defaultRecipientCondition()` | Site-wide only | Returns the `UserCondition` that picks the recipients when administrators haven't saved one. Active users who match it receive the notification. Use rules that work in every Craft edition. |

## Building and sending notifications

Notifications extend `CraftCms\Cms\Notification\CraftNotification` (which extends Laravel's `Illuminate\Notifications\Notification`). `CraftCms\Cms\Cp\Notifications\CpNotification` is deprecated. It now extends `CraftNotification` and logs a deprecation warning; use `CraftNotification` in new code.

Pass the message body to `parent::__construct()`, then configure the notification using its fluent builder methods:

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce\Notifications;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Notification\CraftNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

use function CraftCms\Cms\t;

class OrderPlacedNotification extends CraftNotification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $orderNumber,
        public readonly string $orderUrl,
    ) {
        parent::__construct(t('Order #{number} has been completed.', ['number' => $orderNumber], category: 'commerce'));

        $this->queue = Cms::config()->queue->name;
        $this
            ->notificationType(OrderPlacedNotificationType::class)
            ->title(t('Order placed', category: 'commerce'))
            ->icon('cart-shopping')
            ->url($orderUrl)
            ->buttons([
                new NotificationButtonData(t('View order', category: 'commerce'), $orderUrl),
            ]);
    }
}
```

### Builder methods

| Method | Description |
| --- | --- |
| `notificationType(string $type)` | Associates the notification with a `NotificationTypeInterface` class so Craft routes it according to **Settings → Notifications**. Without this, `via()` only returns `DatabaseChannel::class` (the control panel notification center). |
| `title(string\|Closure\|null $title)` | Heading shown in the notification center, emails, and destination channels. |
| `byline(string\|Closure\|null $byline)` | Secondary text shown in the notification center, such as a comment author's name. |
| `icon(string\|Closure\|null $icon)` | Craft icon name shown in the notification center. Defaults to `bell`. |
| `image(string\|Closure $url, string\|Closure $alt)` | Image URL and alt text shown in the notification center. |
| `url(string\|Closure\|null $url)` | Link for the notification. Pass an absolute URL, such as one from `route()`, `Url::cpUrl()`, or `$element->getCpEditUrl()`, since emails and destination channels are usually sent from a queue worker. |
| `buttons(array\|Closure $buttons)` | List of `CraftCms\Cms\Cp\Data\NotificationButtonData` actions (`label`, `url`, optional `target`, `icon`, and `variant`). |
| `kind(string $kind)` | Identifier stored in the `notifications` database payload. Defaults to `static::class`. |

Personal notifications can pass closures of the form `fn (CraftUser $notifiable): string` to the constructor message, `title()`, `byline()`, `icon()`, `image()`, `url()`, and `buttons()` to tailor content per user.

Site-wide notifications that may go to destination channels must pass plain strings (and a plain array for `buttons()`) to the constructor message, `title()`, `url()`, and `buttons()`. Destination channels have no `CraftUser` recipient, so `CraftNotification::toNotificationMessage()` throws a `LogicException` if any of those values is a closure.

### Sending notifications

Send notifications with the `CraftCms\Cms\Support\Facades\Notifications` facade. Pass the users who should receive a **personal** notification:

```php
use Acme\Commerce\Notifications\OrderAssignedNotification;
use CraftCms\Cms\Support\Facades\Notifications;

Notifications::send(new OrderAssignedNotification($order), $user);

// Or a list of users
Notifications::send(new OrderAssignedNotification($order), $users);
```

Send a **site-wide** notification without users. Craft sends it to the active users who match the type's recipient condition and to the destination channels administrators chose:

```php
use Acme\Commerce\Notifications\OrderPlacedNotification;
use CraftCms\Cms\Support\Facades\Notifications;

Notifications::send(new OrderPlacedNotification(
    orderNumber: $order->number,
    orderUrl: $order->getCpEditUrl(),
));
```

`Notifications::send()` does nothing when the notification's type is turned off. Otherwise it sends the notification through the channels chosen for its type, and returns whether there was anyone to send it to: at least one user or, for site-wide types, a destination channel. It throws an `InvalidArgumentException` when you pass users for a site-wide notification, or leave them out for any other notification.

Laravel's own `$user->notify()` and `Notification::send()` also respect a personal type's settings, because `CraftNotification::via()` asks Craft which channels are enabled for the type. It returns `[DatabaseChannel::class]`, `[MailChannel::class]`, both, or `[]` when the type is disabled or routed to no recipient channels.

You can also inspect resolved routing through the `Notifications` facade:

```php
use CraftCms\Cms\Support\Facades\Notifications;

// Active Laravel recipient channels for a type (empty array when disabled)
$channels = Notifications::channels(OrderPlacedNotificationType::class);

// Users who receive a site-wide type, after its recipient condition
$recipients = Notifications::recipients(OrderPlacedNotificationType::class);
```

### Customizing email system messages

By default, `CraftNotification::toMail()` renders Craft's built-in `cp_notification` system message with `title`, `message`, and `link` variables.

If your notification type needs its own editable email copy, register a system message with `CraftCms\Cms\SystemMessage\SystemMessages`, return its key from your notification type's `systemMessage()` method, and override `toMail()` on your notification class:

```php
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use CraftCms\Cms\SystemMessage\SystemMessages;

use function CraftCms\Cms\t;

// In your plugin's service provider boot() method
public function boot(SystemMessages $systemMessages): void
{
    $systemMessages->register('commerce_order_placed', fn () => new SystemMessage([
        'key' => 'commerce_order_placed',
        'heading' => t('When an order is placed:', category: 'commerce'),
        'subject' => 'New order #{{ orderNumber }}',
        'body' => "Hey {{ user.friendlyName|e }},\n\nOrder #{{ orderNumber }} was placed.\n\n<{{ link }}>",
        'variables' => [
            'orderNumber' => t('Order number', category: 'commerce'),
            'link' => t('Order link', category: 'commerce'),
        ],
    ]));
}
```

Return the key from your notification type:

```php
public static function systemMessage(): ?string
{
    return 'commerce_order_placed';
}
```

Override `toMail()` on your notification class to render it:

```php
use CraftCms\Cms\Support\Template;
use CraftCms\Cms\SystemMessage\Mailables\SystemMessageMailable;
use CraftCms\Cms\SystemMessage\SystemMessages;
use CraftCms\Cms\User\Contracts\CraftUser;

public function toMail(CraftUser $notifiable): SystemMessageMailable
{
    return app(SystemMessages::class)->mailable(
        key: 'commerce_order_placed',
        user: $notifiable->asElement(),
        variables: [
            'orderNumber' => $this->orderNumber,
            'link' => Template::raw($this->orderUrl),
        ],
    );
}
```

The message then appears under **System Message** inside the notification type's slideout as well as in **Utilities → System Messages**.

## Creating a destination channel type

Destination channel types bridge Craft notifications to any Laravel notification channel, including community packages from [Laravel Notification Channels](https://laravel-notification-channels.com).

When Craft sends to a destination channel, it routes the notification to your channel type's `route()`, and answers any `to*()` method the Laravel channel calls (such as `toSlack()`, `toTelegram()`, or `toWebhook()`) with your channel type's `message()`.

Both the `message` closure passed to `ChannelTypes::extend()` and `ChannelType::message()` receive a `CraftCms\Cms\Notification\Data\NotificationMessage`:

| Property / method | Type | Description |
| --- | --- | --- |
| `title` | `string` | Notification title, or the notification type's label if no title was set. |
| `message` | `string` | Notification message body (Markdown). |
| `url` | `?string` | The notification's URL, or `null`. |
| `typeLabel` | `string` | Display label of the notification type. |
| `buttons` | `list<NotificationButtonData>` | Explicit action buttons on the notification, with absolute URLs. |
| `actions()` | `list<NotificationButtonData>` | Returns `$buttons` when non-empty, or a single `"View"` action using `$url` when `$buttons` is empty and `$url` is set. |

### Registering a channel type in a project

Projects do not need a plugin or a custom class to connect a Laravel notification channel package. Call `ChannelTypes::extend()` from a service provider's `boot()` method:

```php
<?php

declare(strict_types=1);

namespace App\Providers;

use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use Illuminate\Support\ServiceProvider;
use NotificationChannels\Telegram\TelegramChannel;
use NotificationChannels\Telegram\TelegramMessage;

class AppServiceProvider extends ServiceProvider
{
    public function boot(ChannelTypes $channelTypes): void
    {
        $channelTypes->extend(
            handle: 'telegram',
            label: 'Telegram',
            channel: TelegramChannel::class,
            settings: [
                'chatId' => 'Chat ID',
            ],
            message: function (NotificationMessage $message, array $settings): TelegramMessage {
                $telegram = TelegramMessage::create("*{$message->title}*\n{$message->message}");

                foreach ($message->actions() as $action) {
                    $telegram->button($action->label, $action->url);
                }

                return $telegram;
            },
            icon: 'telegram',
        );
    }
}
```

Parameters of `ChannelTypes::extend()`:

| Parameter | Type | Description |
| --- | --- | --- |
| `handle` | `string` | Globally unique handle. Starts with a letter and contains only letters, numbers, underscores, hyphens, and colons. |
| `label` | `string` | Display name shown in the **Channel Type** selector. |
| `channel` | `string` | Laravel notification channel class or driver name. |
| `settings` | `array<string, string>` | Map of setting keys to field labels. Craft renders each as a required text field with `$` environment variable auto-suggest and validates it with `EnvValueRule(['required', 'string'])`. |
| `message` | `Closure(NotificationMessage, array<string, string\|null>): mixed` | Builds the Laravel channel's message object or payload from the `NotificationMessage` and env-parsed settings. |
| `route` | `?Closure(array<string, string\|null>): mixed` | Optional. Returns the route value for `routeNotificationFor()` from the env-parsed settings. Defaults to the first setting's parsed value. |
| `icon` | `string` | Optional Craft icon name. Defaults to `'paper-plane'`. |
| `sensitive` | `?list<string>` | Optional. The settings that hold credentials, such as a webhook URL or a bot token, which Craft redacts for MCP clients. Defaults to every setting. |

You can also wrap a custom Laravel notification channel class this way.

### Registering a channel type class from a plugin

When a channel needs custom validation rules, optional or non-text settings controls, or reusable packaging in a plugin, extend `CraftCms\Cms\Notification\ChannelType` instead. Craft serializes non-static public properties declared on your subclass into project config as the channel's settings:

```php
<?php

declare(strict_types=1);

namespace Acme\Webhooks\Channels;

use Acme\Webhooks\WebhookChannel; // Your Laravel notification channel class
use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Notification\ChannelType;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Validation\Rules\EnvValueRule;

use function CraftCms\Cms\t;

class WebhookChannelType extends ChannelType
{
    public ?string $webhookUrl = null;

    public ?string $prefix = null;

    public function handle(): string
    {
        return 'acme:webhook';
    }

    public function label(): string
    {
        return t('Webhook', category: 'webhooks');
    }

    public function icon(): string
    {
        return 'webhook';
    }

    public function laravelChannel(): string
    {
        return WebhookChannel::class;
    }

    public function getRules(): array
    {
        return [
            'webhookUrl' => new EnvValueRule(['required', 'url:https']),
            'prefix' => new EnvValueRule(['nullable', 'string', 'max:100']),
        ];
    }

    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return Ui::make([
            Field::make(t('Webhook URL', category: 'webhooks'), Text::make('webhookUrl')
                ->value($this->webhookUrl)
                ->suggestEnvVars())
                ->tip(t('Type <kbd>$</kbd> to choose an environment variable.'))
                ->required(),
            Field::make(t('Prefix', category: 'webhooks'), Text::make('prefix')
                ->value($this->prefix)
                ->suggestEnvVars()),
        ]);
    }

    public function route(): ?string
    {
        return Env::parse($this->webhookUrl);
    }

    /** @return array<string, mixed> */
    public function message(NotificationMessage $message): array
    {
        $prefix = Env::parse($this->prefix);
        $title = $prefix ? "{$prefix} {$message->title}" : $message->title;

        return [
            'title' => $title,
            'message' => $message->message,
            'url' => $message->url,
            'type' => $message->typeLabel,
            'actions' => array_map(
                static fn (NotificationButtonData $action): array => [
                    'label' => $action->label,
                    'url' => $action->url,
                ],
                $message->actions(),
            ),
        ];
    }
}
```

Register the class from your plugin's service provider:

```php
use Acme\Webhooks\Channels\WebhookChannelType;
use CraftCms\Cms\Notification\ChannelTypes;

public function boot(ChannelTypes $channelTypes): void
{
    $channelTypes->register(WebhookChannelType::class);
}
```

Craft stores settings as they were entered, so `$ENV_VAR` references stay intact in project config. Wrap the rules of settings that accept environment variables with `EnvValueRule` in `getRules()`, so they validate the parsed value, and parse them with `Env::parse()` in `route()` and `message()`.

A destination, such as a webhook URL, is often enough to send to it, so Craft redacts every setting of a `ChannelType` subclass for MCP clients. Override `sensitiveSettings()` to return only the names of the settings that hold credentials, or `[]` when none do, as the built-in **Email addresses** type does.

## MCP tools

Craft exposes notification routing and destination channels through its [MCP configuration tools](mcp.md#configuration-tools):

- **`notifications` configuration type**: supports `list`, `get`, and `update` (notification types are registered in code, so `create` and `delete` are not supported). Identify a type with `{"handle": "craft:releaseFailed"}`. Updates accept `enabled` (`true`, `false`, or an environment variable string such as `"$SEND_RELEASE_FAILURES"`), `channels` (an array of channel handles; an empty list stops sending), and `recipientCondition` (for site-wide types: a user condition config; omit it to keep the saved condition, or pass one with no rules to restore the type's default). Call `condition_schema` with the context `notification-recipients` to list the rules it accepts. Reads also return `defaultRecipients` and `defaultRecipientCondition`.
- **`notification-channels` configuration type**: supports `list`, `get`, `create`, `update`, and `delete`. Identify a channel with `{"handle": "opsInbox"}`. Renaming a channel's `handle` keeps existing notification routing intact, and deleting a channel removes it from routed notification types. Craft redacts the settings each channel type marks as sensitive, and other values whose names look sensitive, on read, and keeps their stored values when you leave them redacted on update.
- **Channel type schemas**: call `component_types_list` with `kind: "notification-channel"` to list registered channel types, and `component_types_get` with `kind: "notification-channel"` and a channel type handle to inspect its settings schema.

## Testing

Combine Laravel's `Notification::fake()` with a container-bound `CraftCms\Cms\Notification\Settings` instance to test notification routing without touching project config:

```php
use Acme\Commerce\Notifications\OrderPlacedNotification;
use Acme\Commerce\Notifications\OrderPlacedNotificationType;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\Support\Facades\Notifications;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\Notification;

it('routes site-wide notifications to admins', function () {
    Notification::fake();

    app()->instance(Settings::class, new Settings([
        'channels' => [
            'ops' => [
                'name' => 'Ops',
                'type' => 'emailAddresses',
                'settings' => ['addresses' => 'ops@example.com'],
            ],
        ],
        'types' => [
            OrderPlacedNotificationType::handle() => [
                'enabled' => true,
                'channels' => ['cp', 'email', 'ops'],
                'recipientCondition' => [
                    'class' => UserCondition::class,
                    'conditionRules' => [
                        ['class' => AdminConditionRule::class, 'value' => true],
                    ],
                ],
            ],
        ],
    ]));

    $admin = User::find()->admin()->one();
    $notification = new OrderPlacedNotification('1001', 'https://example.com/orders/1001');

    expect($notification->via($admin))->toBe([DatabaseChannel::class, MailChannel::class]);
    expect(Notifications::send($notification))->toBeTrue();

    Notification::assertSentTo($admin, OrderPlacedNotification::class);
});
```

## Permissions

- **Settings → Notifications** and **Settings → Notifications → Channels** require administrator access.
- Both screens are read-only when `allowAdminChanges` is disabled: administrators can inspect current routing and channel settings, but cannot toggle notifications, change routing, or create, edit, test, or delete channels.
- Editing email messages inside a notification type's slideout requires Craft Pro and access to the **System Messages** utility, and remains available even when `allowAdminChanges` is disabled.
