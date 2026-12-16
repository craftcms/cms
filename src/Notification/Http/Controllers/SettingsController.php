<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\Http\Controllers;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\NotificationTypes;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\Notification\SettingsUi;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Utility\Utilities\SystemMessages as SystemMessagesUtility;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * Settings → Notifications, where administrators route notification types to channels.
 *
 * @since 6.0.0
 */
readonly class SettingsController
{
    use RespondsWithFlash;

    public function __construct(
        private GeneralConfig $generalConfig,
        private NotificationTypes $types,
        private ProjectConfig $projectConfig,
        private SettingsUi $settingsUi,
    ) {}

    public function index(Settings $settings): CpScreenResponse
    {
        return new CpScreenResponse()
            ->title(t('Notifications'))
            ->subnav($this->settingsUi->subnav())
            ->crumbs($this->settingsUi->crumbs())
            ->inertiaPage('settings/notifications/Index', [
                'notifications' => $this->settingsUi->summaries($settings),
                'readOnly' => ! $this->generalConfig->allowAdminChanges,
                // For editing the system messages shown on the notifications
                'systemMessageLocales' => SystemMessagesUtility::locales(),
                'primaryLanguage' => Sites::getPrimarySite()->getLanguage(),
            ]);
    }

    /**
     * Edits one notification type, usually in a slideout from the Notifications page.
     */
    public function edit(Settings $settings, string $typeHandle): CpScreenResponse
    {
        return $this->screen($this->type($typeHandle), $settings);
    }

    public function store(Request $request, Settings $settings, string $typeHandle): Response
    {
        $type = $this->type($typeHandle);

        Typecast::configure($settings, ['types' => [
            ...$settings->types,
            $typeHandle => [
                'enabled' => $request->input('enabled', true),
                'channels' => self::handles($request->input('channels', [])),
                // Personal types choose their own recipients
                'recipients' => is_subclass_of($type, SiteWideNotificationTypeInterface::class)
                    ? self::handles($request->input('recipients', []))
                    : null,
            ],
        ]]);

        // A validation exception, rather than the screen again, so a slideout keeps itself open and shows the errors
        if (! $settings->validate()) {
            $prefix = "types.{$typeHandle}.";

            throw ValidationException::withMessages(collect($settings->errors()->getMessages())
                ->mapWithKeys(fn (array $messages, string $key): array => [
                    str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key => $messages,
                ])
                ->all());
        }

        $this->projectConfig->set(ProjectConfig::PATH_NOTIFICATIONS, $settings->toConfig(), 'Update notification settings.');

        return $this->asSuccess(t('Notification settings saved.'));
    }

    /**
     * Enables or disables one notification type, from the switch on its card.
     */
    public function status(Request $request, Settings $settings, string $typeHandle): Response
    {
        $type = $this->type($typeHandle);
        $enabled = filter_var($request->validate(['enabled' => ['required', 'boolean']])['enabled'], FILTER_VALIDATE_BOOLEAN);

        Typecast::configure($settings, ['types' => [
            ...$settings->types,
            // Keep the type’s recipients and channels, and its default channels if it has none saved yet
            $typeHandle => [
                ...($settings->types[$typeHandle] ?? ['channels' => $this->settingsUi->values($type, $settings)['channels']]),
                'enabled' => $enabled,
            ],
        ]]);

        $this->projectConfig->set(ProjectConfig::PATH_NOTIFICATIONS, $settings->toConfig(), 'Update notification settings.');

        return $this->asSuccess($enabled
            ? t('Notification enabled.')
            : t('Notification disabled.'));
    }

    /**
     * Returns the submitted values of a multi-select, without the blank a form posts when nothing is selected.
     *
     * @return list<string>
     */
    private static function handles(mixed $values): array
    {
        return array_values(array_filter(array_map(strval(...), (array) $values), static fn (string $value): bool => $value !== ''));
    }

    /** @return class-string<NotificationTypeInterface> */
    private function type(string $typeHandle): string
    {
        $type = $this->types->getTypeByHandle($typeHandle);

        abort_if($type === null, 404, 'Notification type not found');

        return $type;
    }

    /** @param class-string<NotificationTypeInterface> $type */
    private function screen(string $type, Settings $settings): CpScreenResponse
    {
        $readOnly = ! $this->generalConfig->allowAdminChanges;

        return new CpScreenResponse()
            ->title($type::label())
            ->crumbs([
                ...$this->settingsUi->crumbs(),
                new ActionItem()->label($type::label()),
            ])
            ->redirectUrl('settings/notifications')
            ->ui($this->settingsUi->notification($type, $settings), new UiContext(
                values: $this->settingsUi->values($type, $settings),
                errors: $settings->errors()->getMessages(),
                mode: $readOnly ? ControlMode::ReadOnly : ControlMode::Editable,
            ), props: [
                'readOnly' => $readOnly,
                'submit' => $readOnly ? null : [
                    'method' => 'post',
                    'url' => route('craft.cp.settings.notifications.store', ['typeHandle' => $type::handle()]),
                ],
            ]);
    }
}
