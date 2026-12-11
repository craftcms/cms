<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Asset\Models\AssetIndexingSession;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;

use function CraftCms\Cms\t;

/**
 * The Asset Indexes utility’s indexing sessions, which the browser runs.
 *
 * @since 6.0.0
 *
 * @internal
 */
final readonly class AssetIndexingSessions implements Node
{
    /** @param list<array<string, mixed>> $sessions */
    private function __construct(
        private string $uid,
        private array $sessions,
    ) {}

    /** @param iterable<AssetIndexingSession> $sessions */
    public static function make(string $uid, iterable $sessions): self
    {
        $data = [];

        foreach ($sessions as $session) {
            $data[] = $session->toArray();
        }

        return new self($uid, $data);
    }

    public function component(): string
    {
        return 'craft:asset-indexing-sessions';
    }

    public function uid(): string
    {
        return $this->uid;
    }

    public function props(): array
    {
        return ['sessions' => $this->sessions];
    }

    public function getControl(): ?Control
    {
        return null;
    }

    public function children(): array
    {
        return [];
    }

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        $items = array_map(function (array $session): string {
            $volumes = Json::decode($session['indexedVolumes'] ?? null) ?: [];

            return Html::tag('li', Html::encode(implode(', ', $volumes)).' '.Html::tag('craft-progress-bar', '', [
                'total' => $session['totalEntries'] ?? 0,
                'processed' => $session['processedEntries'] ?? 0,
                'show-status' => true,
            ]));
        }, $node->props['sessions']);

        if ($items === []) {
            return '';
        }

        return Html::tag('ul', implode('', $items), [
            'aria-label' => t('Volumes Being Indexed'),
            'data-ui-node' => $node->uid,
        ]);
    }
}
