<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;

/**
 * Runs the queue from the Queue Manager utility, and reloads its screen as jobs change.
 *
 * @since 6.0.0
 *
 * @internal
 */
final readonly class QueueTracker implements Node
{
    private function __construct(
        private string $uid,
        private bool $hasReservedJobs,
        private bool $hasWaitingJobs,
    ) {}

    public static function make(string $uid, bool $hasReservedJobs, bool $hasWaitingJobs): self
    {
        return new self($uid, $hasReservedJobs, $hasWaitingJobs);
    }

    public function component(): string
    {
        return 'craft:queue-tracker';
    }

    public function uid(): string
    {
        return $this->uid;
    }

    public function props(): array
    {
        return [
            'hasReservedJobs' => $this->hasReservedJobs,
            'hasWaitingJobs' => $this->hasWaitingJobs,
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

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        return '';
    }
}
