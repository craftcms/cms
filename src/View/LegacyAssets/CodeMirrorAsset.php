<?php

declare(strict_types=1);

namespace CraftCms\Cms\View\LegacyAssets;

use CraftCms\Cms\View\HtmlStack;

/**
 * Loads nothing. The control panel always includes `Craft.CodeEditor`, a CodeMirror 6 editor.
 *
 * @deprecated
 *
 * @internal
 *
 * @since 6.0.0
 */
class CodeMirrorAsset implements LegacyAssetInterface
{
    public array $depends = [];

    public function register(HtmlStack $htmlStack): void {}
}
