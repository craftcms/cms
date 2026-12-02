<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use CraftCms\Cms\SystemMessage\SystemMessages as SystemMessagesService;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\Ui\Nodes\SystemMessages as SystemMessagesNode;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use Override;

use function CraftCms\Cms\t;

/**
 * SystemMessages represents a System Messages utility.
 *
 * @since 6.0.0
 */
class SystemMessages extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('System Messages');
    }

    #[Override]
    public static function id(): string
    {
        return 'system-messages';
    }

    #[Override]
    public static function icon(): string
    {
        return 'envelope';
    }

    #[Override]
    public static function contentMaxWidth(): bool
    {
        return true;
    }

    #[Override]
    public static function ui(): Ui
    {
        Edition::require(Edition::Pro);

        return Ui::make([
            SystemMessagesNode::make('system-messages', app(SystemMessagesService::class)->getAllMessages()->pluck('key')->all()),
        ]);
    }

    /**
     * Returns what the message editor needs to edit a message.
     *
     * @internal
     *
     * @return array{key: string, heading: string, subject: string, body: string, textExpanderTriggers: list<array<string, mixed>>}
     */
    public static function messageData(SystemMessage $message): array
    {
        return [
            'key' => $message->key,
            'heading' => $message->heading,
            'subject' => $message->subject,
            'body' => $message->body,
            'textExpanderTriggers' => self::textExpanderTriggers(app(SystemMessagesService::class)->getTemplateVariables($message)),
        ];
    }

    /**
     * Returns the languages messages can be edited in.
     *
     * @internal
     *
     * @return list<array{value: string, label: string}>
     */
    public static function locales(): array
    {
        return I18N::getSiteLocales()->map(fn (Locale $locale): array => [
            'value' => $locale->id,
            'label' => $locale->getDisplayName(app()->getLocale()),
        ])->values()->all();
    }

    /**
     * @param  array<string, string>  $variables
     * @return list<array<string, mixed>>
     */
    private static function textExpanderTriggers(array $variables): array
    {
        $options = collect($variables)
            ->map(function (string $label, string $name): array {
                $value = sprintf('{{%s}}', $name);

                return [
                    'label' => $label,
                    'value' => $value,
                    'keywords' => [$name],
                    'data' => ['hint' => $value],
                ];
            })
            ->values()
            ->all();

        return [[
            'trigger' => '{{',
            'boundary' => 'anywhere',
            'label' => t('Message Variables'),
            'options' => $options,
        ]];
    }
}
