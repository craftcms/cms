<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset;

use Closure;
use CraftCms\Cms\Asset\Analysis\Data\ImageAnalysis;
use CraftCms\Cms\Asset\Data\AssetIngest;
use CraftCms\Cms\Asset\Data\AssetIngestResult;
use CraftCms\Cms\Asset\Data\UploadResult;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\AssetIngestStatus;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Asset\Exceptions\MalformedImageException;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Filesystem\Data\UploadedFile;
use CraftCms\Cms\Filesystem\Exceptions\InvalidFsException;
use CraftCms\Cms\Filesystem\Exceptions\InvalidSubpathException;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Translation\Formatter;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class AssetUploadHandler
{
    public function __construct(
        private Assets $assets,
        private Folders $folders,
        private Fields $fields,
        private Elements $elements,
        private ImageDuplicates $imageDuplicates,
        private ElementHtml $elementHtml,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{VolumeFolder, ElementConditionInterface|null, int|null} The folder to upload to, the condition
     *                                                                       uploads must match, and the volume they’ll end up in, which is the Assets
     *                                                                       field’s upload volume when the folder is the user’s temporary folder
     */
    public function resolveTarget(array $parameters, bool $authorizedGuest = false): array
    {
        $folderId = (int) ($parameters['folderId'] ?? 0) ?: null;
        $fieldId = (int) ($parameters['fieldId'] ?? 0) ?: null;

        abort_if(! $folderId && ! $fieldId, 400, 'No target destination provided for uploading');

        if (empty($folderId)) {
            /** @var AssetsField|null $field */
            $field = $this->fields->getFieldById($fieldId);

            abort_if(! $field instanceof AssetsField, 400, 'The field provided is not an Assets field');

            if ($elementId = (int) ($parameters['elementId'] ?? 0)) {
                $siteId = (int) ($parameters['siteId'] ?? 0) ?: null;
                $element = $this->elements->getElementById($elementId, null, $siteId);
            } else {
                $element = null;
            }

            try {
                $folderId = $field->resolveDynamicPathToFolderId($element);
            } catch (InvalidFsException|InvalidSubpathException $e) {
                // The field’s upload location can’t be resolved for this element, such as {slug} for a user
                abort(400, $e->getMessage());
            }
            $destinationVolumeId = $field->getUploadVolume()?->id;

            $selectionCondition = $field->getSelectionCondition();
            if ($selectionCondition instanceof ElementCondition) {
                $selectionCondition->referenceElement = $element;
            }
        } else {
            $selectionCondition = null;
            $destinationVolumeId = null;
        }

        abort_if(empty($folderId), 400, 'The target destination provided for uploading is not valid');

        $folder = $this->folders->findFolder(['id' => $folderId]);

        abort_if(! $folder, 400, 'The target folder provided for uploading is not valid');

        if (! $authorizedGuest) {
            Gate::authorize('uploadAsset', $folder);
        }

        return [$folder, $selectionCondition, $folder->volumeId ?? $destinationVolumeId];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  ImageAnalysis|null  $analysis  What the uploader already read from the file
     */
    public function store(
        array $parameters,
        UploadedFile $file,
        bool $authorizedGuest = false,
        ?int $uploaderId = null,
        ?ImageAnalysis $analysis = null,
    ): UploadResult {
        $target = $this->resolveTarget($parameters, $authorizedGuest);
        [$folder, $selectionCondition] = $target;
        // Overrides written before the destination volume was returned only return the folder and condition
        $destinationVolumeId = $target[2] ?? $folder->volumeId;

        // Save the asset in the site it was uploaded from
        $asset = null;
        $siteId = (int) ($parameters['siteId'] ?? 0) ?: null;
        if ($siteId && ! $authorizedGuest && Sites::getEditableSiteIds()->contains($siteId)) {
            $asset = new Asset;
            $asset->siteId = $siteId;
        }

        $result = $this->ingest(new AssetIngest(
            source: $file,
            filename: $file->filename,
            mimeType: $file->mimeType(),
            folder: $folder,
            sanitizeOnUpload: $authorizedGuest || ! request()->isCpRequest() || Cms::config()->assets->sanitizeCpImageUploads,
            selectionCondition: $selectionCondition,
            temporaryFolder: $selectionCondition ? $this->assets->getUserTemporaryUploadFolder() : null,
            analysis: $analysis,
            uploaderId: $uploaderId,
            asset: $asset,
        ));

        return $this->uploadResult($result, $destinationVolumeId);
    }

    public function ingest(AssetIngest $ingest): AssetIngestResult
    {
        try {
            return $this->performIngest($ingest);
        } finally {
            $ingest->source->release();
        }
    }

    private function performIngest(AssetIngest $ingest): AssetIngestResult
    {
        $asset = $ingest->asset ?? new Asset;

        if ($asset->id !== null) {
            throw new InvalidArgumentException('Asset ingest requires an unsaved asset.');
        }

        $folder = $ingest->folder;
        $validTarget = false;

        if ($folder->id !== null && ($persistedFolder = $this->folders->getFolderById($folder->id)) !== null) {
            $folder = $persistedFolder;
            $validTarget = true;
        }

        $filename = AssetsHelper::prepareAssetName($ingest->filename);
        $moveAfterSelection = false;
        $fieldValues = [];

        if ($validTarget && $ingest->selectionCondition && $ingest->temporaryFolder) {
            $tempFolder = $ingest->temporaryFolder;

            if ($folder->id !== $tempFolder->id) {
                // upload to the user's temp folder initially, with a temp name
                $destinationFolder = $folder;
                $destinationFilename = $this->assets->getNameReplacementInFolder($filename, $folder->id);
                // The staged asset is saved with the temporary volume’s field layout, so save field values after moving it
                $fieldValues = ($dirtyFields = $asset->getDirtyFields()) ? $asset->getFieldValues($dirtyFields) : [];
                $folder = $tempFolder;
                // Drop the dot uniqid() adds, so a file without an extension doesn’t get one when it’s moved
                $extension = pathinfo($filename, PATHINFO_EXTENSION);
                $filename = str_replace('.', '', uniqid('asset', true)).($extension !== '' ? ".$extension" : '');
                $moveAfterSelection = true;
            }
        }

        $asset->uploadSource = $ingest->source;
        $asset->uploadAnalysis = $ingest->analysis;
        $asset->sanitizeOnUpload = $ingest->sanitizeOnUpload;
        $asset->setFilename($filename);
        $asset->setMimeType($ingest->mimeType);
        $asset->newFolderId = $folder->id;
        $asset->setVolumeId($folder->volumeId);
        $asset->uploaderId = $ingest->uploaderId;
        $asset->avoidFilenameConflicts = true;

        if ($moveAfterSelection && ! $asset->title) {
            $asset->title = AssetsHelper::filename2Title(pathinfo($destinationFilename, PATHINFO_FILENAME));
        }

        $asset->ruleset->useScenario(AssetRules::SCENARIO_CREATE);

        if (! $validTarget) {
            $asset->errors()->add('newLocation', t('The target folder provided for uploading is not valid.'));

            return new AssetIngestResult(AssetIngestStatus::Invalid, $asset);
        }

        if (! $this->saveUpload($asset, fn (): bool => $this->elements->saveElement($asset))) {
            return new AssetIngestResult(AssetIngestStatus::Invalid, $asset);
        }

        if ($ingest->selectionCondition) {
            // Match the asset as it will be once it’s moved to its upload location
            $candidate = $asset;

            if ($moveAfterSelection) {
                $candidate = clone $asset;
                $candidate->setFilename($destinationFilename);
                $candidate->folderId = $destinationFolder->id;
                $candidate->setVolumeId($destinationFolder->volumeId);
            }

            if (! $ingest->selectionCondition->matchElement($candidate)) {
                $this->elements->deleteElement($asset, true);

                return new AssetIngestResult(
                    AssetIngestStatus::Rejected,
                    $asset,
                    message: t('{filename} isn’t selectable for this field.', [
                        'filename' => $ingest->filename,
                    ]),
                );
            }

            if ($moveAfterSelection) {
                $asset->newFilename = $destinationFilename;
                $asset->newFolderId = $destinationFolder->id;
                // Fail rather than rename if the checked filename was taken since, so the condition still holds
                $asset->avoidFilenameConflicts = false;
                $asset->ruleset->useScenario(AssetRules::SCENARIO_MOVE);

                if (! $this->elements->saveElement($asset)) {
                    $this->elements->deleteElement($asset, true);

                    return new AssetIngestResult(AssetIngestStatus::Invalid, $asset);
                }

                if ($fieldValues !== []) {
                    $asset->setVolumeId($destinationFolder->volumeId);
                    $asset->setFieldValues($fieldValues);
                    $asset->ruleset->useScenario(AssetRules::SCENARIO_DEFAULT);

                    if (! $this->elements->saveElement($asset)) {
                        $this->elements->deleteElement($asset, true);

                        return new AssetIngestResult(AssetIngestStatus::Invalid, $asset);
                    }
                }
            }
        }

        $conflictingAsset = $asset->conflictingFilename !== null
            ? $this->assets->findAcrossSites()
                ->folderId($asset->folderId)
                ->filename(Query::escapeParam($asset->conflictingFilename))
                ->one()
            : null;

        return new AssetIngestResult(AssetIngestStatus::Saved, $asset, $conflictingAsset);
    }

    /**
     * @param  int|null  $destinationVolumeId  The volume the asset will end up in
     */
    private function uploadResult(AssetIngestResult $result, ?int $destinationVolumeId): UploadResult
    {
        if ($result->status === AssetIngestStatus::Invalid) {
            return $this->failure($result->asset);
        }

        if ($result->status === AssetIngestStatus::Rejected) {
            return new UploadResult(['message' => $result->message], 400);
        }

        $asset = $result->asset;

        // try to get uploaded asset's URL
        $url = null;
        try {
            $url = $asset->getUrl();
        } catch (Throwable) {
            // do nothing
        }

        if ($asset->conflictingFilename !== null) {
            $conflictingAsset = $result->conflictingAsset;

            return new UploadResult([
                'conflict' => t('A file with the name “{filename}” already exists.', ['filename' => $asset->conflictingFilename]),
                'assetId' => $asset->id,
                'filename' => $asset->conflictingFilename,
                'conflictingAssetId' => $conflictingAsset->id ?? null,
                'suggestedFilename' => $asset->suggestedFilename,
                'conflictingAssetUrl' => ($conflictingAsset && $conflictingAsset->getVolume()->sourceHasUrls()) ? $conflictingAsset->getUrl() : null,
                'url' => $url,
                'duplicates' => $this->duplicates($asset, $destinationVolumeId),
                'luminance' => $asset->analysis?->colors?->luminance ?: null,
            ]);
        }

        return new UploadResult([
            'filename' => $asset->getFilename(),
            'assetId' => $asset->id,
            'url' => $url,
            'duplicates' => $this->duplicates($asset, $destinationVolumeId),
            'luminance' => $asset->analysis?->colors?->luminance ?: null,
        ]);
    }

    /**
     * Returns the images an uploaded one looks like a copy of, which the uploader can view, so they can be told
     * before they use it, with the details to compare them by.
     *
     * @return list<array{id: int, title: string, url: string, chipHtml: string, thumbUrl: string|null, alt: string|null, luminance: list<list<list<float>|null>>|null, filename: string, width: int|null, height: int|null, size: int|null, extension: string, location: string, dateCreated: string|null, uploader: string|null}>
     */
    private function duplicates(Asset $asset, ?int $destinationVolumeId): array
    {
        if ($asset->kind !== FileKind::Image->value) {
            return [];
        }

        $formatter = I18N::getFormatter();

        return array_values(array_map(
            fn (Asset $duplicate): array => [
                'id' => $duplicate->id,
                'title' => (string) $duplicate->title,
                'url' => (string) $duplicate->getCpEditUrl(),
                'chipHtml' => $this->elementHtml->elementChipHtml($duplicate, [
                    'autoReload' => false,
                    'hyperlink' => true,
                    'hyperlinkUrl' => (string) $duplicate->getCpEditUrl(),
                ]),
                'thumbUrl' => $this->assets->getThumbUrl($duplicate, 1280, 1280, false, ImageTransformMode::Fit),
                'alt' => $duplicate->alt,
                'luminance' => $duplicate->analysis?->colors?->luminance ?: null,
                'filename' => $duplicate->getFilename(),
                'width' => $duplicate->getWidth(),
                'height' => $duplicate->getHeight(),
                'size' => $duplicate->size,
                'extension' => $duplicate->getExtension(),
                'location' => implode(' / ', [
                    t($duplicate->getVolume()->name, category: 'site'),
                    ...Arr::whereNotEmpty(explode('/', (string) $duplicate->folderPath)),
                ]),
                'dateCreated' => $duplicate->dateCreated
                    ? $formatter->asDatetime($duplicate->dateCreated, Formatter::FORMAT_WIDTH_SHORT)
                    : null,
                'uploader' => $duplicate->getUploader()?->getName(),
            ],
            array_filter(
                $this->imageDuplicates->find($asset, volumeId: $destinationVolumeId),
                static fn (Asset $duplicate): bool => Gate::check('view', $duplicate),
            ),
        ));
    }

    /**
     * @param  ImageAnalysis|null  $analysis  What the uploader already read from the file
     */
    public function replace(int $assetId, UploadedFile $file, ?ImageAnalysis $analysis = null): UploadResult
    {
        $asset = $this->assets->getAssetById($assetId);
        abort_unless($asset !== null, 404, 'Asset not found.');
        Gate::authorize('replaceFile', $asset);

        $asset->uploadSource = $file;
        $asset->uploadAnalysis = $analysis;
        $this->saveUpload($asset, fn () => $this->assets->replaceAssetFile(
            $asset,
            $file->localPath(),
            // Clean the name as new uploads do, so “my file.txt” replaces my-file.txt without a conflict
            AssetsHelper::prepareAssetName($file->filename),
            $file->mimeType(),
        ));

        if ($asset->errors()->isNotEmpty()) {
            return $this->failure($asset);
        }

        return $this->replacementResult($asset, $asset->id);
    }

    /**
     * Saves an uploaded asset, reporting a malformed file, such as an SVG that isn’t valid XML, as a validation error
     * rather than letting it fail the request. The save is rolled back, so the asset and its file are unchanged.
     * Other failures, such as running out of memory, still fail the request, so the upload is kept for a retry.
     *
     * @param  Closure(): mixed  $save
     */
    private function saveUpload(Asset $asset, Closure $save): bool
    {
        try {
            return $save() !== false;
        } catch (MalformedImageException $e) {
            $asset->errors()->add('filename', $e->getMessage());

            return false;
        }
    }

    public function replacementResult(Asset $resultingAsset, int $assetId): UploadResult
    {
        return new UploadResult([
            'assetId' => $assetId,
            'filename' => $resultingAsset->getFilename(),
            'formattedSize' => $resultingAsset->getFormattedSize(0),
            'formattedSizeInBytes' => $resultingAsset->getFormattedSizeInBytes(false),
            'formattedDateUpdated' => I18N::getFormatter()->asDatetime(
                $resultingAsset->dateUpdated,
                Formatter::FORMAT_WIDTH_SHORT,
                true,
            ),
            'dimensions' => $resultingAsset->getDimensions(),
            'updatedTimestamp' => $resultingAsset->dateUpdated->getTimestamp(),
            'resultingUrl' => $resultingAsset->getUrl(),
        ]);
    }

    private function failure(Asset $asset): UploadResult
    {
        return new UploadResult([
            'modelName' => 'model',
            'modelClass' => $asset::class,
            'model' => Arr::toArray($asset),
            'errors' => $asset->errors()->getMessages(),
        ], 400);
    }
}
