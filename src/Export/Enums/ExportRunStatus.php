<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Enums;

/**
 * Where an export run stands.
 *
 * @since 6.0.0
 */
enum ExportRunStatus: string
{
    /** Queued, and not started yet. */
    case Pending = 'pending';

    case Running = 'running';

    /** Wrote its file, which can be downloaded. */
    case Successful = 'successful';

    /** Had a job fail, so it has no file. */
    case Failed = 'failed';

    public function isFinished(): bool
    {
        return $this === self::Successful || $this === self::Failed;
    }
}
