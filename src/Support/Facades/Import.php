<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use CraftCms\Cms\Element\Import\ElementImporter;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Import\Data\ImportPlan as ImportPlanData;
use CraftCms\Cms\Import\Data\ItemPreview;
use CraftCms\Cms\Import\Enums\ImportItemOutcome;
use CraftCms\Cms\Import\Enums\ImportRunTrigger;
use CraftCms\Cms\Import\FieldHandlers\FieldImportHandlerInterface;
use CraftCms\Cms\Import\Importers\BaseImporter;
use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static array getAllDataTypes()
 * @method static array getDataTypeExtensions()
 * @method static array getDataTypesForExtension(string $filePath)
 * @method static ?string getDataTypeFromExtension(string $filePath)
 * @method static array getDataTypeCandidates(string $filePath)
 * @method static string getSample(string $filePath)
 * @method static ?string getDataTypeError(string $filePath, ?string $dataType = null)
 * @method static array getAllImporterTypes()
 * @method static ?FieldImportHandlerInterface getFieldImportHandlerFor(FieldInterface $field)
 * @method static bool dispatchImport(ImportPlanData $importPlan, ?string $connection = null, ?ImportRunTrigger $trigger = null, int $delay = 0)
 * @method static bool cancelRun(ImportPlanData $importPlan, string $runId)
 * @method static bool isRunning(ImportPlanData $importPlan)
 * @method static void unlock(ImportPlanData $importPlan)
 * @method static array<string, mixed>|null runState(ImportPlanData $importPlan, bool $withFailures = true)
 * @method static ImportItemOutcome importItem(BaseImporter $importer, array $data, array $matchCriteria = [], ?string $runId = null)
 * @method static ItemPreview previewItem(ElementImporter $importer, array $data, array $matchCriteria = [])
 * @method static string getRawData(string $filePath)
 * @method static array getFormattedData(string $filePath, ?BaseImporter $importer = null)
 * @method static ?array getDataHeadings(string $filePath, ?BaseImporter $importer = null)
 * @method static array processData(BaseImporter $importer, array $data, mixed $element)
 *
 * @see \CraftCms\Cms\Import\Import
 */
class Import extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Import\Import::class;
    }
}
