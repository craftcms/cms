<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\SystemMessage\SystemMessages as SystemMessagesService;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;
use CraftCms\Cms\Utility\Utilities\SystemMessages as SystemMessagesUtility;
use Illuminate\Support\Traits\Conditionable;

/**
 * Lists system messages the way the System Messages utility does, each with a button that edits it in a slideout.
 *
 * Unknown message keys are skipped.
 *
 * @since 6.0.0
 */
class SystemMessages implements Node
{
    use Conditionable;

    private int $headingLevel = 2;

    /** @param list<string> $keys */
    private function __construct(
        private readonly string $uid,
        private readonly array $keys,
    ) {}

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        $level = $node->props['headingLevel'];
        $messages = array_map(static fn (array $message): string => Html::tag("h{$level}", Html::encode(rtrim($message['heading'], ':')), [
            'class' => ["cp-h{$level}"],
        ]).Html::tag('p', Html::encode($message['subject'])), $node->props['messages']);

        return Html::tag('div', implode('', $messages), ['data-ui-node' => $node->uid]);
    }

    /** @param list<string> $keys The keys of the messages to list */
    public static function make(string $uid, array $keys): self
    {
        return new self($uid, $keys);
    }

    /** Sets the level of the messages’ headings, so they fit under the headings around them. */
    public function headingLevel(int $level): static
    {
        $this->headingLevel = $level;

        return $this;
    }

    public function component(): string
    {
        return 'craft:system-messages';
    }

    public function uid(): ?string
    {
        return $this->uid;
    }

    public function props(): array
    {
        $allMessages = app(SystemMessagesService::class)->getAllMessages()->keyBy('key');
        $messages = [];

        foreach ($this->keys as $key) {
            if (($message = $allMessages->get($key)) !== null) {
                $messages[] = SystemMessagesUtility::messageData($message);
            }
        }

        return [
            'messages' => $messages,
            'locales' => SystemMessagesUtility::locales(),
            'primaryLanguage' => Sites::getPrimarySite()->getLanguage(),
            'headingLevel' => $this->headingLevel,
        ];
    }

    public function getControl(): ?Control
    {
        return null;
    }

    public function children(): array
    {
        return [];
    }
}
