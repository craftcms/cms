<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\SystemMessage\SystemMessages as SystemMessagesService;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\BooleanMenu;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Combobox;
use CraftCms\Cms\Ui\Controls\ConditionBuilder;
use CraftCms\Cms\Ui\Controls\Handle;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Scope;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\SystemMessages as SystemMessagesUtility;

use function CraftCms\Cms\t;

/**
 * Builds the Settings → Notifications screens.
 *
 * @internal
 *
 * @since 6.0.0
 */
readonly class SettingsUi
{
    public function __construct(
        private NotificationTypes $types,
        private ChannelTypes $channelTypes,
        private Plugins $plugins,
        private Utilities $utilities,
        private SystemMessagesService $systemMessages,
    ) {}

    /**
     * Returns a summary of each notification type for the Notifications page, which lists them like system messages.
     *
     * Each summary includes its type’s system message when the user can edit it, the way the type’s edit screen does.
     *
     * @return list<array{handle: string, label: string, description: ?string, plugin: ?string, enabled: bool|string, recipients: string, channels: list<array{label: string, icon: string}>, systemMessage: ?array{name: string, editUrl: string}, editUrl: string, statusUrl: string}>
     */
    public function summaries(Settings $settings): array
    {
        $channelOptions = collect($this->channelOptions($settings, true))->keyBy('value');
        $messages = $this->canEditSystemMessages() ? $this->systemMessages->getAllMessages()->keyBy('key') : collect();
        $summaries = [];

        foreach ($this->types->typesByHandle()->all() as $handle => $type) {
            $values = $this->values($type, $settings);
            $messageKey = $type::systemMessage();
            $message = $messageKey !== null ? $messages->get($messageKey) : null;
            $enabled = $settings->types[$handle]['enabled'] ?? true;
            $condition = is_subclass_of($type, SiteWideNotificationTypeInterface::class) ? $settings->recipientCondition($type) : null;
            // Saving the edit screen saves the default condition’s rules as they were, which isn’t a change
            $hasCustomRecipients = $condition !== null
                && self::rules($condition) !== self::rules($type::defaultRecipientCondition()->getConfig());
            $pluginHandle = $this->plugins->getPluginHandleByClass($type);

            $summaries[] = [
                'handle' => $handle,
                'label' => $type::label(),
                'description' => $type::description(),
                'plugin' => $pluginHandle !== null ? ($this->plugins->getPlugin($pluginHandle)->name ?? $pluginHandle) : null,
                // An environment variable shows as its name, since it can differ per environment
                'enabled' => is_string($enabled) && str_starts_with($enabled, '$') ? $enabled : $settings->isEnabled($type),
                'recipients' => $hasCustomRecipients ? t('Users who match a custom condition') : $type::recipientsLabel(),
                // In the edit screen’s order, rather than the order they were chosen
                'channels' => $channelOptions
                    ->filter(fn (array $option): bool => in_array($option['value'], $values['channels'], true))
                    ->map(fn (array $option): array => ['label' => $option['label'], 'icon' => $option['icon']])
                    ->values()
                    ->all(),
                'systemMessage' => $message !== null ? [
                    'name' => SystemMessagesUtility::name($message),
                    'editUrl' => SystemMessagesUtility::editUrl($message),
                ] : null,
                'editUrl' => route('craft.cp.settings.notifications.edit', ['typeHandle' => $handle]),
                'statusUrl' => route('craft.cp.settings.notifications.status', ['typeHandle' => $handle]),
            ];
        }

        return $summaries;
    }

    /**
     * Builds the edit screen for one notification type: its status, recipients, and channels.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     */
    public function notification(string $type, Settings $settings): Ui
    {
        $isSiteWide = is_subclass_of($type, SiteWideNotificationTypeInterface::class);

        return Ui::make([
            ...$this->notificationFields($type, $settings, $isSiteWide),
            ...$this->systemMessage($type),
        ]);
    }

    /**
     * @param  class-string<NotificationTypeInterface>  $type
     * @return list<Node>
     */
    private function notificationFields(string $type, Settings $settings, bool $isSiteWide): array
    {
        return [
            Field::make(t('Status'), BooleanMenu::make('enabled')
                ->yesLabel(t('Enabled'))
                ->noLabel(t('Disabled'))
                ->includeEnvVars())
                ->width(FieldWidth::Half),
            $isSiteWide
                ? Field::make(t('Recipients'), ConditionBuilder::make('recipientCondition')
                    ->conditionClass(UserCondition::class)
                    ->forProjectConfig())
                    ->instructions(t('Active users who match these rules receive it. With no rules, it goes to its default recipients: {recipients}.', [
                        'recipients' => mb_lcfirst($type::recipientsLabel()),
                    ]))
                : Field::make(t('Recipients'), Text::make('recipientsLabel')->mode(ControlMode::ReadOnly))
                    ->instructions(t('Craft chooses who receives this notification.')),
            Field::make(t('Channels'), Choice::make('channels')
                ->multiple()
                ->options($this->channelOptions($settings, $isSiteWide)))
                ->instructions($isSiteWide
                    ? t('Control panel and Email go to each recipient. Other channels use their own configuration and ignore the Recipients setting.')
                    : t('Personal notifications only go to each recipient, never to a shared destination.')),
        ];
    }

    /**
     * Shows the system message a type’s emails use, the way the System Messages utility does.
     *
     * Messages are saved in the database for each language, so administrators can edit them even when admin changes are
     * disallowed.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     * @return list<Node>
     */
    private function systemMessage(string $type): array
    {
        $key = $type::systemMessage();
        $message = $key !== null && $this->canEditSystemMessages() ? $this->systemMessages->getMessage($key) : null;

        if ($message === null) {
            return [];
        }

        return [
            Heading::make('notification-system-messages-heading', t('System Message'))
                ->description(t('A preview of the system message sent through the Email channel. Changes apply everywhere the message is used.')),
            SystemMessagesUtility::messageNode($message, 3),
        ];
    }

    /**
     * Returns a condition config’s rules without their UIDs, to compare them with another condition’s.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function rules(array $config): array
    {
        $rules = $config['conditionRules'] ?? [];
        array_walk_recursive($rules, static function (mixed &$value, string|int $key): void {
            if ($key === 'uid') {
                $value = null;
            }
        });

        return $rules;
    }

    /**
     * Returns whether the user can edit system messages, which takes Craft Pro and access to the System Messages utility.
     */
    private function canEditSystemMessages(): bool
    {
        return Edition::get()->value >= Edition::Pro->value && $this->utilities->checkAuthorization(SystemMessagesUtility::class);
    }

    /**
     * Returns the values of one notification type’s edit screen.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     * @return array<string, mixed>
     */
    public function values(string $type, Settings $settings): array
    {
        $handle = $type::handle();
        $isSiteWide = is_subclass_of($type, SiteWideNotificationTypeInterface::class);

        return [
            'enabled' => BooleanMenu::optionValue($settings->types[$handle]['enabled'] ?? true),
            ...($isSiteWide
                ? ['recipientCondition' => $settings->recipientCondition($type) ?? $type::defaultRecipientCondition()->getConfig()]
                : ['recipientsLabel' => $type::recipientsLabel()]),
            'channels' => isset($settings->types[$handle])
                ? ($settings->types[$handle]['channels'] ?? [])
                : array_map(static fn (RecipientChannel $channel): string => $channel->value, $type::defaultChannels()),
        ];
    }

    /**
     * Builds a channel’s edit screen. The type’s settings follow the type in the form values.
     *
     * @param  array<string, mixed>  $values
     */
    public function channel(array $values, bool $isNew): Ui
    {
        $channelType = $this->channelTypes->make((string) ($values['type'] ?? ''), (array) ($values['settings'] ?? []));
        $handle = Handle::make('handle');

        if ($isNew) {
            $handle->source('name');
        }

        $nodes = [
            HiddenField::make('originalHandle'),
            Field::make(t('Name'), Text::make('name')->autofocus())
                ->required()
                ->width(FieldWidth::Half),
            Field::make(t('Handle'), $handle)
                ->required()
                ->width(FieldWidth::Half),
            Field::make(t('Channel Type'), Combobox::make('type')
                ->options(array_values(array_map(static fn (ChannelTypeInterface $type): array => [
                    'label' => $type->label(),
                    'value' => $type->handle(),
                ], $this->channelTypes->all())))
                ->requireOptionMatch()
                ->showAllOnEmpty()
                ->reactive())
                ->required(),
        ];

        if ($channelType !== null) {
            $nodes[] = Scope::make(['settings'], $channelType->settingsUi()->nodes(), 'notification-channel-settings');
        } elseif (($values['type'] ?? '') !== '') {
            $nodes[] = Callout::make('notification-channel-missing-type', t('The “{type}” channel type isn’t registered anymore, so this channel doesn’t send anything. Install the plugin that provides it, or choose another type.', [
                'type' => $values['type'],
            ]))->variant('warning');
        }

        return Ui::make($nodes);
    }

    /** @return list<array{label: string, value: string, icon: string}> */
    private function channelOptions(Settings $settings, bool $includeDestinations): array
    {
        $options = array_map(static fn (RecipientChannel $channel): array => [
            'label' => $channel->label(),
            'value' => $channel->value,
            'icon' => $channel === RecipientChannel::ControlPanel ? 'bell' : 'envelope',
        ], RecipientChannel::cases());

        if ($includeDestinations) {
            foreach ($settings->channels as $handle => $channel) {
                $options[] = [
                    'label' => (string) ($channel['name'] ?? $handle),
                    'value' => (string) $handle,
                    'icon' => $this->channelTypes->make((string) ($channel['type'] ?? ''))?->icon() ?? 'triangle-exclamation',
                ];
            }
        }

        return $options;
    }

    /**
     * Builds the channels screen: a table of the destination channels administrators created.
     */
    public function channels(Settings $settings, bool $readOnly): Ui
    {
        return Ui::make([Table::make('notification-channels')
            ->columns([
                ['key' => 'name', 'label' => t('Name')],
                ['key' => 'type', 'label' => t('Type')],
                ['key' => 'usedBy', 'label' => t('Used by')],
            ])
            ->rows(collect($settings->channels)->map(fn (array $channel, int|string $handle): array => [
                'id' => (string) $handle,
                'name' => [
                    'label' => (string) ($channel['name'] ?? $handle),
                    'url' => route('craft.cp.settings.notifications.channels.edit', ['channelHandle' => (string) $handle]),
                ],
                'type' => $this->channelTypes->make((string) ($channel['type'] ?? ''))?->label()
                    ?? t('Missing ({type})', ['type' => $channel['type'] ?? '']),
                'usedBy' => t('{count, plural, =0{No notifications} =1{1 notification} other{# notifications}}', [
                    'count' => collect($settings->types)->filter(fn (array $type): bool => in_array((string) $handle, $type['channels'] ?? [], true))->count(),
                ]),
                ...($readOnly ? [] : [
                    '_deleteUrl' => route('craft.cp.settings.notifications.channels.destroy', ['channelHandle' => (string) $handle]),
                    '_deleteConfirmMessage' => t('Are you sure you want to delete the “{name}” channel?', ['name' => $channel['name'] ?? $handle]),
                ]),
            ])->values())
            ->emptyMessage(t('No channels exist yet.'))
            ->unless($readOnly, fn (Table $table): Table => $table
                ->createAction(t('New channel'), route('craft.cp.settings.notifications.channels.create'))
                ->createActionInPageHeader()
                ->deletable()
                ->deletionBlockers('notification-channel')),
        ]);
    }

    /**
     * Returns the Notifications settings subnav.
     *
     * @return list<NavItem>
     */
    public function subnav(): array
    {
        $path = request()->craftPath();

        return [
            new NavItem()
                ->label(t('Notifications'))
                ->href(route('craft.cp.settings.notifications.index'))
                ->selected($path === 'settings/notifications'),
            new NavItem()
                ->label(t('Channels'))
                ->href(route('craft.cp.settings.notifications.channels.index'))
                ->selected($path === 'settings/notifications/channels'),
        ];
    }

    /**
     * Returns the trail to the Notifications settings. Screens with the subnav get its selected item appended client-side.
     *
     * @return list<ActionItem>
     */
    public function crumbs(): array
    {
        return [
            new ActionItem()->label(t('Settings'))->href(route('craft.cp.settings.index')),
            new ActionItem()->label(t('Notifications'))->href(route('craft.cp.settings.notifications.index')),
        ];
    }
}
