<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Validation\Rules;

use Closure;
use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Facades\Assets as AssetsService;
use CraftCms\Cms\Support\Facades\Folders;
use Illuminate\Contracts\Validation\ValidationRule;

use function CraftCms\Cms\t;

/**
 * Validates an asset's location (folder + filename).
 *
 * @since 6.0.0
 */
readonly class AssetLocationRule implements ValidationRule
{
    /** @param string|list<string>|null $allowedExtensions */
    public function __construct(
        private Asset $asset,
        private string $folderIdAttribute = 'folderId',
        private string $filenameAttribute = 'filename',
        private string $suggestedFilenameAttribute = 'suggestedFilename',
        private string $conflictingFilenameAttribute = 'conflictingFilename',
        private string $errorCodeAttribute = 'locationError',
        private string|array|null $allowedExtensions = null,
        private ?string $disallowedExtension = null,
        private ?string $filenameConflict = null,
        private ?string $replaceLocation = null,
        private ?Closure $lockDestination = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        [$folderId, $filename] = AssetsHelper::parseFileLocation($value);

        $hasNewFolderId = $folderId !== $this->asset->{$this->folderIdAttribute};
        $hasNewFilename = $filename !== $this->asset->{$this->filenameAttribute};

        if (! $hasNewFolderId && ! $hasNewFilename) {
            $this->asset->{$attribute} = null;

            return;
        }

        $folder = Folders::getFolderById($folderId);
        if ($folder === null) {
            $fail(t('Invalid folder ID: {folderId}', ['folderId' => $folderId]));

            return;
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $allowedExtensions = $this->allowedExtensions ?? Cms::config()->assets->allowedFileExtensions;

        if (is_array($allowedExtensions) && ! in_array($extension, $allowedExtensions, true)) {
            $this->addLocationError(
                Asset::ERROR_DISALLOWED_EXTENSION,
                $this->disallowedExtension ?? t('“{extension}” is not an allowed file extension.'),
                ['extension' => $extension],
                $fail,
            );

            return;
        }

        if ($value === $this->replaceLocation) {
            return;
        }

        $filename = AssetsHelper::prepareAssetName($filename);
        if (! $this->reserve($folder, $filename, $fail)) {
            return;
        }

        $suggestedFilename = AssetsService::getNameReplacementInFolder($filename, $folderId);

        if ($suggestedFilename !== $filename) {
            $this->asset->{$this->conflictingFilenameAttribute} = $filename;
            $this->asset->{$this->suggestedFilenameAttribute} = $suggestedFilename;

            if (! $this->asset->avoidFilenameConflicts) {
                $this->addLocationError(
                    Asset::ERROR_FILENAME_CONFLICT,
                    $this->filenameConflict ?? t('A file with the name “{filename}” already exists.'),
                    ['filename' => $filename],
                    $fail,
                );

                return;
            }

            if (! $this->reserve($folder, $suggestedFilename, $fail)) {
                return;
            }
        }

        $this->asset->{$attribute} = "{folder:$folderId}$suggestedFilename";
    }

    private function reserve(VolumeFolder $folder, string $filename, Closure $fail): bool
    {
        if ($this->lockDestination === null || ($this->lockDestination)($filename, $folder)) {
            return true;
        }

        $fail(t('Couldn’t save {type}.', ['type' => Asset::displayName()]));

        return false;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function addLocationError(
        string $errorCode,
        string $message,
        array $params,
        Closure $fail,
    ): void {
        $fail(strtr($message, array_map(
            fn ($value) => (string) $value,
            array_combine(
                array_map(fn ($key) => "{{$key}}", array_keys($params)),
                array_values($params),
            ),
        )));

        $this->asset->{$this->errorCodeAttribute} = $errorCode;
    }
}
