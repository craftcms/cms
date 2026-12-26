<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Resolvers\Mutations;

use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset as AssetElement;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Asset\Events\AssetReplaced;
use CraftCms\Cms\Asset\Events\AssetReplacing;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Filesystem\RemoteFileDownloader;
use CraftCms\Cms\Gql\Resolvers\ElementMutationResolver;
use CraftCms\Cms\Image\ImageHelper;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Url;
use GraphQL\Error\Error;
use GraphQL\Error\UserError;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Override;
use RuntimeException;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class Asset extends ElementMutationResolver
{
    #[Override]
    protected array $immutableAttributes = ['id', 'uid', 'volumeId', 'folderId'];

    private ?string $filename = null;

    /** @param array<string, mixed> $arguments */
    public function saveAsset(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): AssetElement
    {
        /** @var Volume $volume */
        $volume = $this->getResolutionData('volume');
        $canIdentify = ! empty($arguments['id']) || ! empty($arguments['uid']);

        $newFolderId = $arguments['newFolderId'] ?? null;

        if ($canIdentify) {
            $this->requireSchemaAction('volumes.'.$volume->uid, 'save');

            if (! empty($arguments['uid'])) {
                $asset = Elements::createElementQuery(AssetElement::class)->uid($arguments['uid'])->one();
            } else {
                $asset = Elements::getElementById($arguments['id'], AssetElement::class);
            }

            if (! $asset) {
                throw new Error('No such asset exists');
            }

            /** @var AssetElement $asset */
            if ($asset->volumeId !== $volume->id) {
                $this->requireSchemaAction('volumes.'.$asset->getVolume()->uid, 'save');
            }
        } else {
            $this->requireSchemaAction('volumes.'.$volume->uid, 'create');

            if (empty($arguments['_file'])) {
                throw new UserError('Impossible to create an asset without providing a file');
            }

            if (empty($newFolderId)) {
                $newFolderId = Folders::getRootFolderByVolumeId($volume->id)->id;
            }

            $asset = Elements::createElement([
                'type' => AssetElement::class,
                'volumeId' => $volume->id,
                'newFolderId' => $newFolderId,
            ]);
        }

        if (empty($newFolderId)) {
            // Assets saved with another volume’s mutation are moved to its root folder. (Set in the arguments too, so
            // an explicit `newFolderId: null` doesn’t overwrite it when the asset is populated.)
            /** @var AssetElement $asset */
            if (! $canIdentify || $asset->getVolumeId() !== $volume->id) {
                $asset->newFolderId = $arguments['newFolderId'] = Folders::getRootFolderByVolumeId($volume->id)->id;
            }
        } else {
            $folder = Folders::getFolderById($newFolderId);

            if (! $folder || $folder->volumeId !== $volume->id) {
                throw new UserError('Invalid folder id provided');
            }
        }

        /** @var AssetElement $asset */
        $asset->setVolumeId($volume->id);

        $asset = $this->populateElementWithData($asset, $arguments, $resolveInfo);

        $triggerReplaceEvents = $asset->ruleset->getScenario() === AssetRules::SCENARIO_REPLACE;

        if ($triggerReplaceEvents) {
            event($event = new AssetReplacing(
                asset: $asset,
                replaceWith: $asset->tempFilePath,
                filename: $this->filename,
            ));
            $this->filename = $event->filename;
        }

        /** @var AssetElement $asset */
        $asset = $this->saveElement($asset);

        if ($triggerReplaceEvents) {
            event(new AssetReplaced(
                asset: $asset,
                filename: $this->filename,
            ));
        }

        /** @var AssetElement */
        return Elements::getElementById($asset->id, AssetElement::class);
    }

    /** @param array<string, mixed> $arguments */
    public function deleteAsset(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): bool
    {
        $assetId = $arguments['id'];
        $hardDelete = $arguments['hardDelete'] ?? false;

        /** @var AssetElement|null $asset */
        $asset = Elements::getElementById($assetId, AssetElement::class);

        if (! $asset) {
            return false;
        }

        $volumeUid = DB::table(Table::VOLUMES)->uidById($asset->getVolumeId());
        $this->requireSchemaAction('volumes.'.$volumeUid, 'delete');
        $this->requireAllowedSitesForElement($asset);
        $this->requireUserAuthorization($asset, 'delete');

        return Elements::deleteElementById($assetId, hardDelete: $hardDelete);
    }

    /** @param array<string, mixed> $arguments */
    #[Override]
    protected function populateElementWithData(ElementInterface $element, array $arguments, ?ResolveInfo $resolveInfo = null): ElementInterface
    {
        if (! empty($arguments['_file'])) {
            $fileInformation = Arr::pull($arguments, '_file');
        }

        /** @var AssetElement $element */
        // Handle the upload before populating the rest of the asset, so field layout conditions that depend on the
        // file (such as its filename) can be evaluated. Make sure the user can save the asset first, though.
        if ($element->id) {
            $this->requireUserAuthorization($element, 'save');
        }

        $uploaded = ! empty($fileInformation) && $this->handleUpload($element, $fileInformation);

        $element = parent::populateElementWithData($element, $arguments, $resolveInfo);

        if ($uploaded) {
            $element->ruleset->useScenario($element->id
                ? AssetRules::SCENARIO_REPLACE
                : AssetRules::SCENARIO_CREATE
            );
        }

        return $element;
    }

    /** @param array{filename?: string, fileData?: string, url?: string} $fileInformation */
    protected function handleUpload(AssetElement $asset, array $fileInformation): bool
    {
        $tempPath = null;
        $filename = null;

        $allowedExtensions = Cms::config()->assets->allowedFileExtensions;

        if (! empty($fileInformation['fileData'])) {
            $dataString = $fileInformation['fileData'];
            $fileData = null;

            if (preg_match('/^data:((?<type>[a-z0-9]+\/[a-z0-9\+\.\-]+);)?base64,(?<data>.+)/i', (string) $dataString, $matches)) {
                // Decode the file
                $fileData = base64_decode($matches['data']);
            }

            if ($fileData) {
                if (empty($fileInformation['filename'])) {
                    // Make up a filename
                    $extension = null;
                    if (isset($matches['type'])) {
                        try {
                            $extension = File::getExtensionByMimeType($matches['type']);
                        } catch (InvalidArgumentException) {
                        }
                    }
                    if (! $extension) {
                        throw new UserError('Invalid file data provided.');
                    }
                    $filename = 'Upload.'.$extension;
                } else {
                    $filename = AssetsHelper::prepareAssetName($fileInformation['filename']);
                    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                }

                if (! in_array($extension, $allowedExtensions, true)) {
                    throw new UserError(t('“{extension}” is not an allowed file extension.', [
                        'extension' => $extension,
                    ]));
                }

                $tempPath = AssetsHelper::tempFilePath($extension);
                file_put_contents($tempPath, $fileData);
            } else {
                throw new UserError('Invalid file data provided');
            }
        } elseif (! empty($fileInformation['url'])) {
            $url = $fileInformation['url'];

            if (empty($fileInformation['filename'])) {
                $filename = AssetsHelper::prepareAssetName(pathinfo(Url::stripQueryString($url), PATHINFO_BASENAME));
            } else {
                $filename = AssetsHelper::prepareAssetName($fileInformation['filename']);
            }

            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (! in_array($extension, $allowedExtensions, true)) {
                throw new UserError(t('“{extension}” is not an allowed file extension.', [
                    'extension' => $extension,
                ]));
            }

            $tempPath = AssetsHelper::tempFilePath($extension);

            try {
                app(RemoteFileDownloader::class)->download($url, $tempPath, AssetsHelper::getMaxAssetUploadSize());
            } catch (RuntimeException $exception) {
                File::delete($tempPath);

                throw new UserError($exception->getMessage());
            }
        }

        if (! $tempPath || ! $filename) {
            return false;
        }

        $asset->tempFilePath = $tempPath;
        $this->filename = $filename;
        if ($asset->id !== null && $asset->getFilename() !== $filename) {
            $asset->newFilename = $filename;
        } else {
            $asset->setFilename($filename);
        }
        $asset->setMimeType(File::getMimeType($tempPath, checkExtension: false));
        $asset->avoidFilenameConflicts = true;

        // Set the file info the asset will have once saved, so field layout conditions are evaluated against the
        // uploaded file. (The asset recalculates these from the temp file when it’s saved.)
        $asset->kind = AssetsHelper::getFileKindByExtension($filename);

        if ($asset->kind === FileKind::Image->value) {
            [$width, $height] = ImageHelper::imageSize($tempPath);
            $asset->setWidth($width ?: null);
            $asset->setHeight($height ?: null);
        } else {
            $asset->setWidth(null);
            $asset->setHeight(null);
        }

        $asset->size = filesize($tempPath) ?: null;
        $modifiedTime = filemtime($tempPath);
        $asset->dateModified = $modifiedTime ? Date::createFromTimestampUTC($modifiedTime) : null;

        return true;
    }
}
