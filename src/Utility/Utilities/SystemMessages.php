<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Utilities\SystemMessagesController;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use CraftCms\Cms\SystemMessage\SystemMessages as SystemMessagesService;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Card;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use Override;

use function CraftCms\Cms\t;

/**
 * Lists the system messages, each of which opens in a slideout to be edited.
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

        return Ui::make(app(SystemMessagesService::class)->getAllMessages()
            ->map(fn (SystemMessage $message): Group => self::messageNode($message))
            ->values()
            ->all());
    }

    /**
     * Shows a message as a card under its heading, with a button that opens it in a slideout to be edited.
     *
     * @internal
     */
    public static function messageNode(SystemMessage $message, int $headingLevel = 2): Group
    {
        return Group::make("$message->key-section", [
            Heading::make("$message->key-heading", $message->heading)->level($headingLevel),
            Card::make($message->key, [
                TemplateContent::make("$message->key-body", Html::tag('pre', Html::encode($message->body), [
                    'class' => 'whitespace-pre-wrap wrap-anywhere font-mono text-xs',
                ]))->trusted(),
            ])
                ->label($message->subject)
                ->actions(Button::make("$message->key-edit", t('Edit “{name}”', ['name' => self::name($message)]))
                    ->icon('pencil')
                    ->iconOnly()
                    ->url(self::editUrl($message))
                    ->slideout()),
        ])->gap(Spacing::Medium);
    }

    /**
     * Returns the URL of the slideout that edits a message.
     *
     * @internal
     */
    public static function editUrl(SystemMessage $message): string
    {
        return action([SystemMessagesController::class, 'show'], ['key' => $message->key]);
    }

    /**
     * The message’s heading, without the colon it’s written with.
     */
    public static function name(SystemMessage $message): string
    {
        return rtrim($message->heading, ':：');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function textExpanderTriggersFor(SystemMessage $message): array
    {
        return self::textExpanderTriggers(app(SystemMessagesService::class)->getTemplateVariables($message));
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

        return [
            [
                'trigger' => '{{',
                'boundary' => 'anywhere',
                'label' => t('Message Variables'),
                'options' => $options,
            ],
        ];
    }
}
