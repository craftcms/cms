<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Http\Controllers\Utilities\AssetIndexesController;
use CraftCms\Cms\Support\Facades\AssetIndexer;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Enums\Direction;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\AssetIndexingSessions;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Form;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Events\AssetIndexVolumesResolving;
use CraftCms\Cms\Utility\Utility;
use Override;

use function CraftCms\Cms\t;

/**
 * AssetIndexes represents a AssetIndexes dashboard widget.
 *
 * @since 6.0.0
 */
class AssetIndexes extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('Asset Indexes');
    }

    #[Override]
    public static function id(): string
    {
        return 'asset-indexes';
    }

    #[Override]
    public static function icon(): string
    {
        return 'image';
    }

    /**
     * Returns all the available volumes for indexing.
     *
     * @return Volume[]
     */
    public static function volumes(): array
    {
        $volumes = Volumes::getAllVolumes()->all();

        event($event = new AssetIndexVolumesResolving($volumes));

        return $event->volumes;
    }

    #[Override]
    public static function ui(): Ui
    {
        $volumeOptions = array_map(fn (Volume $volume): array => [
            'label' => $volume->name,
            'value' => (string) $volume->id,
        ], self::volumes());

        return Ui::make([
            AssetIndexingSessions::make('sessions', AssetIndexer::getExistingIndexingSessions()),
            Form::make('start', [
                Field::make(t('Volumes'), Choice::make('volumes')
                    ->multiple()
                    ->options(array_values($volumeOptions))
                    ->allOption()
                    ->value([Choice::ALL_VALUE])),
                Group::make('options', [
                    Field::make(t('List empty folders'), Lightswitch::make('listEmptyFolders'))
                        ->instructions(t('Include empty folders in the review step.')),
                    Field::make(t('Analyze images'), Lightswitch::make('analyzeImages'))
                        ->instructions(t('Sample missing image colors and metadata, and queue images for AI tasks.')),
                ])->label(t('Options')),
                Group::make('buttons', [
                    Button::make('start-submit', t('Update asset indexes'))->variant('accent')->submit(),
                ])->direction(Direction::Horizontal),
            ])->action(action([AssetIndexesController::class, 'startIndexing'])),
        ])->gap(Spacing::XLarge);
    }
}
