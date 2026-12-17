<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use Illuminate\Support\Facades\Facade;
use Override;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @method static void write(ExportSource $source, string $format, resource $stream, ?array $columns = null, array $labels = [], array $columnSettings = [], array $formatSettings = [], ?BaseExportTransformer $transformer = null)
 * @method static StreamedResponse response(ExportSource $source, string $format, ?array $columns = null, array $labels = [], array $columnSettings = [], array $formatSettings = [], ?BaseExportTransformer $transformer = null)
 * @method static string format(string $format)
 *
 * @see \CraftCms\Cms\Export\Export
 */
class Export extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Export\Export::class;
    }
}
