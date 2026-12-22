<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Export;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\ExportWarnings;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Nodes\Field;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * Exports assets, optionally from one volume.
 *
 * @since 6.0.0
 */
class AssetExportSource extends ElementExportSource
{
    /**
     * @var string|null The UID of the volume to export assets from.
     */
    public protected(set) ?string $volume = null;

    #[Override]
    public static function targetClass(): string
    {
        return Asset::class;
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Assets');
    }

    #[Override]
    public static function layoutOwnerName(): string
    {
        return t('volume');
    }

    #[Override]
    public static function pluralLayoutOwnerName(): string
    {
        return t('volumes');
    }

    #[Override]
    protected static function settingNames(): array
    {
        return [...parent::settingNames(), 'volume'];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [...parent::getSettingsRules(), 'volume' => ['nullable', 'string']];
    }

    /**
     * Sets the volume by handle, ID or UID.
     */
    public function volume(string|int|null $volume): self
    {
        $this->volume = $volume === null || $volume === ''
            ? null
            : (self::findModel($volume, Volumes::getVolumeById(...), Volumes::getVolumeByUid(...), Volumes::getVolumeByHandle(...)) ?? throw new InvalidArgumentException("No volume found for “{$volume}”."))->uid;

        return $this;
    }

    #[Override]
    protected function scopeSettingsUi(): array
    {
        return [
            Field::make(t('Volume'), Choice::make('volume')
                ->options(Volumes::getAllVolumes()
                    ->map(fn ($volume): array => ['label' => t($volume->name, category: 'site'), 'value' => $volume->uid])
                    ->values()
                    ->all())
                ->placeholder(t('All volumes'))
                ->reactive()),
        ];
    }

    #[Override]
    public function scope(): array
    {
        return ['volume' => $this->volume !== null ? Volumes::getVolumeByUid($this->volume)?->handle : null];
    }

    /**
     * Returns the URL Import can download an asset's file from, or null and warns the export when the file has no
     * public URL, as files on volumes without them don't.
     */
    public static function publicUrl(Asset $asset): ?string
    {
        $url = $asset->getUrl();

        if ($url === null) {
            app(ExportWarnings::class)->add(t('Files in the “{volume}” volume have no public URLs, so they were exported by filename only, and importing them won’t upload them.', [
                'volume' => t($asset->getVolume()->name, category: 'site'),
            ]));
        }

        return $url;
    }

    #[Override]
    protected function scopeQuery(ElementQueryInterface $query): ElementQueryInterface
    {
        /** @var AssetQuery<Asset> $query */
        if ($this->volume !== null) {
            $query->volume(Volumes::getVolumeByUid($this->volume)?->handle);
        }

        return $query;
    }

    #[Override]
    protected function fieldLayouts(): array
    {
        if ($this->fieldLayouts === null && $this->volume !== null) {
            $volume = Volumes::getVolumeByUid($this->volume);

            return $volume ? [$volume->getFieldLayout()] : [];
        }

        return parent::fieldLayouts();
    }

    #[Override]
    protected function typeColumns(): array
    {
        return [
            ExportColumn::make('volume', t('Volume'), fn (Asset $asset): ?string => $asset->getVolume()->handle),
            ExportColumn::make('folderPath', t('Folder'), fn (Asset $asset): ?string => $asset->getFolder()->path)
                ->aliases('location'),
            ExportColumn::make('filename', t('Filename'))->importAs('filename'),
            ExportColumn::make('url', t('URL'), fn (Asset $asset, array $settings): ?string => ExportColumn::isCraftFormat($settings)
                ? self::publicUrl($asset)
                : $asset->getUrl())
                ->aliases('link')
                ->importAs('tempFilePath'),
            ExportColumn::make('kind', t('File Kind')),
            ExportColumn::make('size', t('File Size')),
            ExportColumn::make('width', t('Width'), fn (Asset $asset): ?int => $asset->getWidth()),
            ExportColumn::make('height', t('Height'), fn (Asset $asset): ?int => $asset->getHeight()),
            ExportColumn::make('dateModified', t('File Modified Date')),
        ];
    }
}
