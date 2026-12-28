<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

$entry = fn (string $title) => [
    'authorId' => '1',
    'sectionId' => '3000',
    'typeId' => '3000',
    'title' => $title,
    'nemMatrix' => [
        'new1' => [
            'type' => 'nemBlock',
            'fields' => [
                'nemText' => 'outer',
                'nemInnerMatrix' => [
                    'new1' => [
                        'type' => 'nemBlock',
                        'fields' => [
                            'nemText' => 'inner',
                        ],
                    ],
                ],
            ],
        ],
    ],
];

return [
    $entry('NEM entry saved directly'),
    $entry('NEM entry saved from a draft'),
];
