<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use Illuminate\Support\Facades\Facade;
use Override;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @method static void write(ExportSource $source, string $format, resource $stream, ?array $columns = null, array $labels = [], array $columnSettings = [], array $formatSettings = [], ?BaseExportTransformer $transformer = null, array $masks = [], bool $allowUnmasked = true, ?string $filename = null)
 * @method static StreamedResponse response(ExportSource $source, string $format, ?array $columns = null, array $labels = [], array $columnSettings = [], array $formatSettings = [], ?BaseExportTransformer $transformer = null, array $masks = [], bool $allowUnmasked = true)
 * @method static string format(string $format)
 * @method static void writePlan(\CraftCms\Cms\Export\Data\ExportPlan $plan, resource $stream)
 * @method static \CraftCms\Cms\Export\Models\ExportRun|null dispatchExport(\CraftCms\Cms\Export\Data\ExportPlan $plan, ?\CraftCms\Cms\Export\Enums\ExportRunTrigger $trigger = null, ?int $userId = null, ?string $connection = null, ?string $filename = null)
 * @method static array headers(array $columns, array $labels = [], ?array $firstRow = null, array $masks = [])
 * @method static array with(array $columns, ?BaseExportTransformer $transformer = null)
 * @method static \Generator rows(ExportSource $source, iterable $items, array $columns, array $columnSettings = [], ?BaseExportTransformer $transformer = null, array $masks = [], bool $craftFormat = false)
 * @method static bool isCraftFormat(string $format)
 * @method static array formatSettings(ExportSource $source, string $format, array $columns, array $formatSettings = [])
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
