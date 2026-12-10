<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static void log(string $key, string $message, string|null $file = null, int|null $line = null)
 * @method static void logTwigDeprecation(string $message, array $traces)
 * @method static void storeLogs()
 * @method static array getRequestLogs()
 * @method static int getTotalLogs()
 * @method static array getLogs(int|null $limit = null)
 * @method static \CraftCms\Cms\Deprecator\Models\DeprecationError|null getLogById(int $logId)
 * @method static bool deleteLogById(int $id)
 * @method static bool deleteAllLogs()
 * @method static array findOrigin(array $traces)
 *
 * @see \CraftCms\Cms\Deprecator\Deprecator
 */
class Deprecator extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Deprecator\Deprecator::class;
    }
}
