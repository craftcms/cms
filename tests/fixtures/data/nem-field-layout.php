<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

use craft\elements\Entry;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Link;
use craft\fields\Matrix;
use craft\fields\Money;
use craft\fields\PlainText;
use craft\fields\Time;

return [
    [
        'uid' => 'nem-field-layout-owner-----------uid',
        'type' => Entry::class,
        'tabs' => [
            [
                'name' => 'Content',
                'fields' => [
                    [
                        'uid' => 'nem-native-field-owner-----------uid',
                        'type' => EntryTitleField::class,
                        'required' => true,
                    ],
                    [
                        'uid' => 'nem-field-matrix-----------------uid',
                        'name' => 'NEM Matrix',
                        'handle' => 'nemMatrix',
                        'type' => Matrix::class,
                        'propagationMethod' => 'none',
                        'entryTypes' => [
                            'nem-entry-type-block-------------uid',
                        ],
                        'required' => false,
                    ],
                ],
            ],
        ],
    ],
    [
        'uid' => 'nem-field-layout-block-----------uid',
        'type' => Entry::class,
        'tabs' => [
            [
                'name' => 'Content',
                'fields' => [
                    [
                        'uid' => 'nem-field-text-------------------uid',
                        'name' => 'NEM Text',
                        'handle' => 'nemText',
                        'type' => PlainText::class,
                        'searchable' => true,
                        'required' => false,
                    ],
                    [
                        'uid' => 'nem-field-time-------------------uid',
                        'name' => 'NEM Time',
                        'handle' => 'nemTime',
                        'type' => Time::class,
                        'required' => false,
                    ],
                    [
                        'uid' => 'nem-field-price------------------uid',
                        'name' => 'NEM Price',
                        'handle' => 'nemPrice',
                        'type' => Money::class,
                        'required' => false,
                    ],
                    [
                        'uid' => 'nem-field-link-------------------uid',
                        'name' => 'NEM Link',
                        'handle' => 'nemLink',
                        'type' => Link::class,
                        'showLabelField' => true,
                        'advancedFields' => ['target', 'title'],
                        'fullGraphqlData' => false,
                        'required' => false,
                    ],
                    // A Matrix field nested inside a Matrix block, so 2-level-nested regression
                    // scenarios (e.g. #18461) can be reproduced.
                    [
                        'uid' => 'nem-field-inner-matrix-----------uid',
                        'name' => 'NEM Inner Matrix',
                        'handle' => 'nemInnerMatrix',
                        'type' => Matrix::class,
                        'propagationMethod' => 'none',
                        'entryTypes' => [
                            'nem-entry-type-block-------------uid',
                        ],
                        'required' => false,
                    ],
                ],
            ],
        ],
    ],
    // An owner whose Matrix field propagates to all sites, while its blocks' `nemInnerMatrix`
    // doesn't propagate, so adding a site duplicates 2nd-level nested entries into it.
    [
        'uid' => 'nem-field-layout-prop-owner------uid',
        'type' => Entry::class,
        'tabs' => [
            [
                'name' => 'Content',
                'fields' => [
                    [
                        'uid' => 'nem-native-field-prop-owner------uid',
                        'type' => EntryTitleField::class,
                        'required' => true,
                    ],
                    [
                        'uid' => 'nem-field-propagating-matrix-----uid',
                        'name' => 'NEM Propagating Matrix',
                        'handle' => 'nemPropagatingMatrix',
                        'type' => Matrix::class,
                        'propagationMethod' => 'all',
                        'entryTypes' => [
                            'nem-entry-type-block-------------uid',
                        ],
                        'required' => false,
                    ],
                ],
            ],
        ],
    ],
];
