<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Import;

use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\ImportFileConflict;
use CraftCms\Cms\Asset\Exceptions\AssetException;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Import\Data\FieldMappingSetting;
use CraftCms\Cms\Import\FieldHandlers\FieldImportHandlerInterface;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Support\Facades\Assets as AssetsService;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\ImportLog;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\UrlValidator\UrlValidator;
use Override;
use Throwable;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\t;

/**
 * Turns files referenced in an imported Assets field value (absolute URLs or local paths) into assets.
 *
 * @since 6.0.0
 */
class AssetsFieldImportHandler implements FieldImportHandlerInterface
{
    #[Override]
    public static function fieldClass(): string
    {
        return AssetsField::class;
    }

    #[Override]
    public function normalizeValue(FieldInterface $field, mixed $value, BaseImporter $importer, ?ElementInterface $rootOwner = null, array $importSettings = []): mixed
    {
        if (! $field instanceof AssetsField) {
            return $value;
        }

        if (is_string($value) || is_int($value)) {
            $value = [$value];
        }

        if (! is_array($value) || ! array_is_list($value)) {
            return $value;
        }

        $items = [];

        foreach ($value as $item) {
            if ($item instanceof Asset) {
                $item = $item->id;
            }

            if (is_numeric($item)) {
                $items[] = (int) $item;
            } elseif (is_string($item) && trim($item) !== '') {
                $items[] = trim($item);
            }
        }

        // nothing to upload, so it’s just a list of asset IDs
        if (! array_any($items, fn (string|int $item): bool => is_string($item))) {
            return $value;
        }

        $conflict = ImportFileConflict::tryFrom((string) ($importSettings['fileConflict'] ?? '')) ?? ImportFileConflict::UseExisting;

        if ($importer->previewing) {
            return $this->previewedAssets($field, $items, $conflict, $importer, $rootOwner);
        }

        // resolve files that are already there up front, so they don’t make the element look changed
        if ($conflict === ImportFileConflict::UseExisting && $rootOwner?->id) {
            $items = $this->resolveExistingFiles($field, $items, $rootOwner);

            if (! array_any($items, fn (int|string $item): bool => is_string($item))) {
                return array_values(array_unique($items));
            }
        }

        // if the upload location can’t be resolved yet (e.g. an `{id}` subpath on a new entry), this is the user’s temp folder;
        // the field moves the new assets from there into place once the element is saved
        $isCanonical = $rootOwner?->getRootOwner()->getIsCanonical() ?? true;
        $folder = Folders::getFolderById($field->resolveDynamicPathToFolderId($rootOwner, $isCanonical)) ?? AssetsService::getUserTemporaryUploadFolder();

        return $this->importedAssetIds($field, $items, $conflict, $importer, $folder);
    }

    #[Override]
    public function mappingSettings(FieldInterface $field): array
    {
        return [
            new FieldMappingSetting(
                name: 'fileConflict',
                label: t('What should happen when an incoming file matches an existing one?'),
                options: ImportFileConflict::asOptions(),
                default: ImportFileConflict::UseExisting->value,
                instructions: t('Incoming files are matched against existing assets by filename, within the folder they’d be uploaded to. Only applies when related assets are matched by ID or file.'),
            ),
        ];
    }

    /**
     * Returns the assets a preview relates, in their incoming order. A preview can't upload anything, so each file the
     * import would upload is an unsaved asset in its place, and the field validates and compares as it would after the
     * import. A file whose extension isn't allowed, or a local file the import can't read, is left out, as the import
     * would leave it.
     *
     * An asset is related once, and so is a file, by its name, unless the import keeps both: the import reuses the
     * asset a file's first upload made for any later file of the same name, but keeping both uploads each one anew.
     *
     * @param  list<int|string>  $items
     * @return ElementCollection<int, Asset>
     */
    private function previewedAssets(AssetsField $field, array $items, ImportFileConflict $conflict, BaseImporter $importer, ?ElementInterface $rootOwner): ElementCollection
    {
        if ($conflict !== ImportFileConflict::KeepBoth && $rootOwner !== null) {
            $items = $this->resolveExistingFiles($field, $items, $rootOwner);
        }

        $ids = array_values(array_unique(array_filter($items, is_int(...))));
        $existing = collect($ids === [] ? [] : Asset::find()->id($ids)->status(null)->site('*')->unique()->all())->keyBy('id');
        $assets = [];
        $related = [];
        $allowLocalPath = ! $importer::isRemoteSource($importer->source);

        foreach ($items as $item) {
            // a local file the import can't read relates nothing
            if (is_string($item) && ! Url::isAbsoluteUrl($item)) {
                try {
                    if (! $allowLocalPath) {
                        continue;
                    }

                    AssetsHelper::resolveImportFilePath($item);
                } catch (Throwable) {
                    continue;
                }
            }

            $key = match (true) {
                is_int($item) => "id:$item",
                $conflict === ImportFileConflict::KeepBoth => null,
                default => 'file:'.AssetsHelper::importFilename($item),
            };

            if ($key !== null && isset($related[$key])) {
                continue;
            }

            if ($key !== null) {
                $related[$key] = true;
            }

            if (is_int($item)) {
                // an ID that isn't an asset relates nothing, as it wouldn't on import
                $asset = $existing->get($item);

                if ($asset instanceof Asset) {
                    $assets[] = $asset;
                }

                continue;
            }

            $filename = AssetsHelper::importFilename($item);

            try {
                // without an extension, the file would have to be fetched to find out what it is
                if (pathinfo($filename, PATHINFO_EXTENSION) !== '') {
                    AssetsHelper::ensureImportExtensionAllowed($filename, $field->getAllowedExtensions());
                }
            } catch (Throwable) {
                continue;
            }

            $asset = new Asset;
            $asset->setFilename($filename);
            $assets[] = $asset;
        }

        return new ElementCollection($assets);
    }

    /**
     * Turns imported asset IDs and file references into the list of asset IDs to relate, in their incoming order,
     * creating or reusing assets for the files.
     *
     * @param  list<int|string>  $items
     * @return list<int>
     */
    private function importedAssetIds(AssetsField $field, array $items, ImportFileConflict $conflict, BaseImporter $importer, VolumeFolder $folder): array
    {
        $urlValidator = $importer::urlValidator();

        $assetIds = [];

        foreach ($items as $item) {
            if (is_int($item)) {
                $assetIds[] = $item;

                continue;
            }

            try {
                $assetIds[] = $this->importFile($field, $item, $conflict, $urlValidator, $importer, $folder);
            } catch (Throwable $e) {
                ImportLog::warning("Couldn’t import “{$item}” into the {$field->name} field: ".$e->getMessage());
            }
        }

        return array_values(array_unique($assetIds));
    }

    /**
     * Creates or reuses an asset for an imported file, and returns its ID.
     * Replacing an existing asset’s file is deferred until the item has been imported.
     *
     * @throws AssetException if the file isn’t allowed or the asset can’t be saved
     */
    private function importFile(AssetsField $field, string $source, ImportFileConflict $conflict, UrlValidator $urlValidator, BaseImporter $importer, VolumeFolder $folder): int
    {
        $allowLocalPath = ! $importer::isRemoteSource($importer->source);
        $filename = AssetsHelper::importFilename($source);
        $tempPath = null;

        try {
            // without an extension, the file has to be fetched to find out what it is
            if (pathinfo($filename, PATHINFO_EXTENSION) === '') {
                [$tempPath, $filename] = AssetsHelper::fetchImportFile($urlValidator, $source, $filename, $allowLocalPath);
            }

            AssetsHelper::ensureImportExtensionAllowed($filename, $field->getAllowedExtensions());

            $existingAsset = $conflict === ImportFileConflict::KeepBoth ? null : $this->findExistingAsset($filename, $folder);

            if ($existingAsset !== null) {
                // only replace the file once the item has gone through
                if ($conflict === ImportFileConflict::Replace) {
                    $importer->afterItemImported(fn () => $this->replaceFile($field, $existingAsset, $source, $urlValidator, $allowLocalPath));
                }

                if ($tempPath !== null) {
                    File::delete($tempPath);
                }

                return $existingAsset->id;
            }

            $tempPath ??= AssetsHelper::fetchImportFile($urlValidator, $source, $filename, $allowLocalPath)[0];
            $asset = $this->createAsset($tempPath, $filename, $folder);
        } catch (Throwable $e) {
            if ($tempPath !== null) {
                File::delete($tempPath);
            }

            throw $e;
        }

        if ($asset->id === null) {
            File::delete($tempPath);

            throw new AssetException('Couldn’t save the asset due to validation errors: '.implode(', ', $asset->getFirstErrors()));
        }

        return $asset->id;
    }

    /**
     * Replaces an existing asset’s file with an imported one, logging any failure.
     */
    private function replaceFile(AssetsField $field, Asset $asset, string $source, UrlValidator $urlValidator, bool $allowLocalPath): void
    {
        $tempPath = null;

        try {
            [$tempPath] = AssetsHelper::fetchImportFile($urlValidator, $source, $asset->getFilename(), $allowLocalPath);
            AssetsService::replaceAssetFile($asset, $tempPath, $asset->getFilename());

            if (! empty($asset->getFirstErrors())) {
                throw new AssetException('Couldn’t save the asset due to validation errors: '.implode(', ', $asset->getFirstErrors()));
            }
        } catch (Throwable $e) {
            if ($tempPath !== null) {
                File::delete($tempPath);
            }

            ImportLog::warning("Couldn’t replace the file of “{$asset->getFilename()}” with “{$source}” in the {$field->name} field: ".$e->getMessage());
        }
    }

    /**
     * Swaps the imported file references that match an existing asset in the element’s upload folder for that asset’s ID.
     *
     * @param  list<int|string>  $items
     * @return list<int|string>
     */
    private function resolveExistingFiles(AssetsField $field, array $items, ElementInterface $element): array
    {
        try {
            $folder = Folders::getFolderById($field->resolveDynamicPathToFolderId($element, false));
        } catch (Throwable) {
            return $items;
        }

        if ($folder === null || $folder->volumeId === null) {
            return $items;
        }

        return array_map(function (int|string $item) use ($folder): int|string {
            if (is_int($item)) {
                return $item;
            }

            $filename = AssetsHelper::importFilename($item);

            if (pathinfo($filename, PATHINFO_EXTENSION) === '') {
                return $item;
            }

            return $this->findExistingAsset($filename, $folder)->id ?? $item;
        }, $items);
    }

    /**
     * Returns the existing asset in the folder with the given filename, if there is one.
     */
    private function findExistingAsset(string $filename, VolumeFolder $folder): ?Asset
    {
        if ($folder->volumeId === null) {
            return null;
        }

        // we're searching through the default uploads folder only
        return Asset::find()
            ->folderId($folder->id)
            ->filename(Query::escapeParam($filename))
            ->status(null)
            ->site('*')
            ->unique()
            ->one();
    }

    /**
     * Creates and saves a new asset in the given folder from a file at a temp path.
     */
    private function createAsset(string $tempPath, string $filename, VolumeFolder $folder): Asset
    {
        $asset = new Asset;
        $asset->tempFilePath = $tempPath;
        $asset->setFilename($filename);
        $asset->setMimeType(File::getMimeType($tempPath, checkExtension: false));
        $asset->newFolderId = $folder->id;
        $asset->setVolumeId($folder->volumeId);
        $asset->uploaderId = craftAuth()->id();
        $asset->avoidFilenameConflicts = true;
        $asset->ruleset->useScenario(AssetRules::SCENARIO_CREATE);

        Elements::saveElement($asset);

        return $asset;
    }
}
