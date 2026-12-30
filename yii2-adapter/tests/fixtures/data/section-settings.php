<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

return [
    [
        'id' => '1000',
        'sectionId' => '1000',
        'siteId' => '1',
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
        'enabledByDefault' => true,
    ],
    [
        'id' => '1001',
        'sectionId' => '1001',
        'siteId' => '1',
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
        'enabledByDefault' => true,
    ],
    [
        'id' => '1002',
        'sectionId' => '1002',
        'siteId' => '1',
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
        'enabledByDefault' => true,
    ],
    [
        'id' => '1003',
        'sectionId' => '1003',
        'siteId' => '1',
        'hasUrls' => true,
        'uriFormat' => 'some-uri/{slug}',
        'template' => 'index',
        'enabledByDefault' => true,
    ],
    [
        'id' => '1004',
        'sectionId' => '1004',
        'siteId' => '1',
        'hasUrls' => true,
        'uriFormat' => 'some-uri/{slug}',
        'template' => 'test',
        'enabledByDefault' => true,
    ],
    [
        'id' => '1005',
        'sectionId' => '1005',
        'siteId' => '1',
        'hasUrls' => true,
        'uriFormat' => 'some-uri/{slug}',
        'template' => 'secondtest',
        'enabledByDefault' => true,
    ],
    [
        'id' => '1006',
        'sectionId' => '1006',
        'siteId' => '1',
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
        'enabledByDefault' => true,
    ],
    [
        'id' => '1011',
        'sectionId' => '1011',
        'siteId' => '1',
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
        'enabledByDefault' => true,
        'maxAuthors' => 3,
    ],


    // playwright
    [
        // Test Sorting
        'id' => '1012',
        'sectionId' => '1012',
        'siteId' => '1',
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
        'enabledByDefault' => true,
    ],
    [
        // Test Matrix
        'id' => '1013',
        'sectionId' => '1013',
        'siteId' => '1',
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
        'enabledByDefault' => true,
    ],
    [
        // Test Init UI Elements
        'id' => '1014',
        'sectionId' => '1014',
        'siteId' => '1',
        'hasUrls' => true,
        'uriFormat' => 'test-init-ui-elements/{slug}',
        'template' => null,
        'enabledByDefault' => true,
    ],
];
