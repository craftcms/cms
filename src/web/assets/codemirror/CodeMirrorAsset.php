<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\codemirror;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * CodeMirror asset bundle.
 *
 * Registers a `Craft.CodeEditor` class, which turns a textarea into a CodeMirror 6 editor:
 *
 * ```js
 * new Craft.CodeEditor(textarea, {
 *   language: 'json', // or 'javascript', 'css'
 *   schema: {type: 'object'}, // optional JSON schema for JSON validation and autocomplete
 * });
 * ```
 */
class CodeMirrorAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/dist';

    public $depends = [
        CpAsset::class,
    ];

    public $js = [
        'codemirror.js',
    ];
}
