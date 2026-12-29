<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

return [
    [
        'id' => '3000',
        'fieldLayoutId' => null,
        'name' => 'NEM Owner',
        'handle' => 'nemOwner',
        'titleFormat' => null,
        'fieldLayoutUid' => 'nem-field-layout-owner-----------uid',
        'uid' => 'nem-entry-type-owner-------------uid',
    ],
    [
        'id' => '3001',
        'fieldLayoutId' => null,
        'name' => 'NEM Block',
        'handle' => 'nemBlock',
        'hasTitleField' => false,
        'titleFormat' => '{id}',
        'fieldLayoutUid' => 'nem-field-layout-block-----------uid',
        'uid' => 'nem-entry-type-block-------------uid',
    ],
    [
        'id' => '3002',
        'fieldLayoutId' => null,
        'name' => 'NEM Propagating Owner',
        'handle' => 'nemPropagatingOwner',
        'titleFormat' => null,
        'fieldLayoutUid' => 'nem-field-layout-prop-owner------uid',
        'uid' => 'nem-entry-type-prop-owner--------uid',
    ],
];
