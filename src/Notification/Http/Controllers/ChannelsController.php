<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\Http\Controllers;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\Notification\SettingsUi;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\Validation\Rules\HandleRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Creates, edits, tests, and deletes destination channels.
 *
 * @since 6.0.0
 */
readonly class ChannelsController
{
    use RespondsWithFlash;

    public function __construct(
        private ChannelTypes $channelTypes,
        private GeneralConfig $generalConfig,
        private ProjectConfig $projectConfig,
        private SettingsUi $settingsUi,
        private UiResolver $uiResolver,
    ) {}

    public function index(Settings $settings): CpScreenResponse
    {
        return new CpScreenResponse()
            ->title(t('Channels'))
            ->subnav($this->settingsUi->subnav())
            ->crumbs($this->settingsUi->crumbs())
            ->ui($this->settingsUi->channels($settings, ! $this->generalConfig->allowAdminChanges));
    }

    public function create(): CpScreenResponse
    {
        return $this->screen(['name' => '', 'handle' => '', 'type' => 'emailAddresses', 'settings' => []], isNew: true);
    }

    public function edit(Settings $settings, string $channelHandle): CpScreenResponse
    {
        $channel = $settings->channels[$channelHandle] ?? null;

        abort_if($channel === null, 404, 'Channel not found');

        return $this->screen([
            'originalHandle' => $channelHandle,
            'name' => $channel['name'] ?? '',
            'handle' => $channelHandle,
            'type' => $channel['type'] ?? '',
            'settings' => $channel['settings'] ?? [],
        ], isNew: false);
    }

    /**
     * Rebuilds the channel Ui for the submitted values, so the settings follow the chosen type.
     */
    public function renderUi(Request $request): JsonResponse
    {
        $request->validate([
            'values' => ['required', 'array'],
            'scope' => ['present', 'array', 'size:0'],
        ]);

        $values = $request->array('values');

        return new JsonResponse([
            'ui' => $this->uiResolver->resolve(
                $this->settingsUi->channel($values, isNew: ($values['originalHandle'] ?? '') === ''),
                new UiContext(values: $values, refreshable: true),
            ),
        ]);
    }

    public function store(Request $request, Settings $settings): Response|CpScreenResponse
    {
        $originalHandle = $request->string('originalHandle')->toString() ?: null;

        abort_if($originalHandle !== null && ! isset($settings->channels[$originalHandle]), 404, 'Channel not found');

        [$handle, $channel] = $this->validated($request, $settings, $originalHandle);

        $channels = $settings->channels;
        $types = $settings->types;

        if ($originalHandle !== null && $originalHandle !== $handle) {
            unset($channels[$originalHandle]);

            // Keep routing the types that used the old handle
            foreach ($types as $typeHandle => $type) {
                if (isset($type['channels'])) {
                    $types[$typeHandle]['channels'] = array_values(array_map(
                        static fn (string $channel): string => $channel === $originalHandle ? $handle : $channel,
                        $type['channels'],
                    ));
                }
            }
        }

        $channels[$handle] = [
            'name' => $request->string('name')->toString(),
            'type' => $channel->handle(),
            'settings' => $channel->getSettings(),
        ];

        $this->save($settings, $channels, $types);

        return $this->asSuccess(t('Channel saved.'), redirect: route('craft.cp.settings.notifications.channels.index'));
    }

    /**
     * Sends a test notification with the submitted settings, without saving them.
     */
    public function test(Request $request, Settings $settings, Notifications $notifications): Response
    {
        $originalHandle = $request->string('originalHandle')->toString() ?: null;
        [, $channel] = $this->validated($request, $settings, $originalHandle);

        try {
            $notifications->sendTest($channel);
        } catch (Throwable $exception) {
            report($exception);

            return $this->asFailure(t('Couldn’t send the test notification: {error}', ['error' => $exception->getMessage()]));
        }

        // Go back to the form with its unsaved values, rather than the screen’s save redirect
        $request->flash();

        return $this->asSuccess(t('Test notification sent.'), redirect: url()->previous());
    }

    public function destroy(Settings $settings, string $channelHandle): Response
    {
        abort_if(! isset($settings->channels[$channelHandle]), 404, 'Channel not found');

        $channels = $settings->channels;
        unset($channels[$channelHandle]);

        $types = array_map(static function (array $type) use ($channelHandle): array {
            if (isset($type['channels'])) {
                $type['channels'] = array_values(array_diff($type['channels'], [$channelHandle]));
            }

            return $type;
        }, $settings->types);

        $this->save($settings, $channels, $types);

        return $this->asSuccess(t('Channel deleted.'));
    }

    /**
     * Validates the submitted channel, throwing errors at the form’s paths.
     *
     * @return array{string, ChannelTypeInterface}
     */
    private function validated(Request $request, Settings $settings, ?string $originalHandle): array
    {
        $taken = array_values(array_diff(array_map(strval(...), array_keys($settings->channels)), [$originalHandle]));

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'handle' => [
                'required',
                'string',
                'max:255',
                new HandleRule(array_column(RecipientChannel::cases(), 'value')),
                Rule::notIn($taken),
            ],
            'type' => ['required', 'string', Rule::in(array_keys($this->channelTypes->all()))],
            'settings' => ['nullable', 'array'],
        ], [
            'handle.not_in' => t('A channel with that handle already exists.'),
        ]);

        // Validate the channel’s settings too, so all errors show at once
        $errors = $validator->errors();
        $channel = $this->channelTypes->make($request->string('type')->toString(), $request->array('settings'));

        if ($channel !== null && ! $channel->validate()) {
            foreach ($channel->errors()->toArray() as $attribute => $messages) {
                foreach ($messages as $message) {
                    $errors->add("settings.{$attribute}", $message);
                }
            }
        }

        if ($errors->isNotEmpty() || $channel === null) {
            throw ValidationException::withMessages($errors->toArray());
        }

        return [$request->string('handle')->toString(), $channel];
    }

    /**
     * @param  array<string, mixed>  $channels
     * @param  array<string, mixed>  $types
     */
    private function save(Settings $settings, array $channels, array $types): void
    {
        Typecast::configure($settings, ['channels' => $channels, 'types' => $types]);

        if (! $settings->validate()) {
            throw ValidationException::withMessages($settings->errors()->getMessages());
        }

        $this->projectConfig->set(ProjectConfig::PATH_NOTIFICATIONS, $settings->toConfig(), 'Update notification channels.');
    }

    /** @param array<string, mixed> $values */
    private function screen(array $values, bool $isNew): CpScreenResponse
    {
        $readOnly = ! $this->generalConfig->allowAdminChanges;
        $title = $isNew ? t('New Channel') : ($values['name'] ?: t('Edit Channel'));

        // A test send comes back here with the unsaved values it used
        $values = array_replace($values, Arr::only(request()->old() ?? [], ['name', 'handle', 'type', 'settings']));

        return new CpScreenResponse()
            ->title($title)
            ->crumbs([
                ...$this->settingsUi->crumbs(),
                new ActionItem()->label(t('Channels'))->href(route('craft.cp.settings.notifications.channels.index')),
                new ActionItem()->label($title),
            ])
            ->redirectUrl('settings/notifications/channels')
            ->ui($this->settingsUi->channel($values, $isNew), new UiContext(
                values: $values,
                mode: $readOnly ? ControlMode::ReadOnly : ControlMode::Editable,
                refreshable: ! $readOnly,
            ), props: [
                'readOnly' => $readOnly,
                'refreshUrl' => $readOnly ? null : route('craft.cp.settings.notifications.channels.render-ui'),
                'submit' => $readOnly ? null : [
                    'method' => 'post',
                    'url' => route('craft.cp.settings.notifications.channels.store'),
                ],
                'formAdditionalButtons' => $readOnly ? [] : [[
                    'label' => t('Send test'),
                    'action' => route('craft.cp.settings.notifications.channels.test'),
                    'retainScroll' => true,
                ]],
            ]);
    }
}
