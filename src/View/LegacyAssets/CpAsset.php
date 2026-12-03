<?php

declare(strict_types=1);

namespace CraftCms\Cms\View\LegacyAssets;

use CraftCms\Cms\View\HtmlStack;

/**
 * @deprecated
 *
 * @internal
 *
 * @since 6.0.0
 */
class CpAsset implements LegacyAssetInterface
{
    public array $depends = [
        // TailwindResetAsset::class,
        AnimationBlockerAsset::class,
        D3Asset::class,
        ThemeAsset::class,
    ];

    public function register(HtmlStack $htmlStack): void
    {
        $htmlStack->icons([
            'arrow-down',
            'arrow-left',
            'arrow-right',
            'arrow-right-arrow-left',
            'arrow-up',
            'arrow-up-right-from-square',
            'arrows-rotate',
            'asterisk',
            'asterisk-slash',
            'clone',
            'clone-dashed',
            'duplicate',
            'edit',
            'gear',
            'image',
            'image-slash',
            'move',
            'pencil',
            'plus',
            'remove',
            'trash',
            'xmark',
        ]);
    }
}
