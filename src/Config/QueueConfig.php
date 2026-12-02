<?php

declare(strict_types=1);

namespace CraftCms\Cms\Config;

/**
 * Settings for Craft’s queue jobs.
 *
 * @since 6.0.0
 */
class QueueConfig extends BaseConfig
{
    /** The name of the queue Craft jobs are sent to. */
    public string $name = 'default';

    /** The name of the queue lower-priority Craft jobs are sent to. */
    public string $lowPriorityName = 'default';

    /** @var list<string> The names of the queues whose jobs have their progress tracked. */
    public array $trackedNames = ['default'];

    public function name(string $value): self
    {
        $this->name = $value;

        return $this;
    }

    public function lowPriorityName(string $value): self
    {
        $this->lowPriorityName = $value;

        return $this;
    }

    /** @param list<string> $value */
    public function trackedNames(array $value): self
    {
        $this->trackedNames = array_values($value);

        return $this;
    }
}
