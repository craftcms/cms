<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fieldlayoutelements\addresses;

use craft\elements\Address;
use craft\fieldlayoutelements\addresses\LatLongField;
use craft\test\TestCase;

/**
 * Unit tests for the Latitude/Longitude address field layout element
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class LatLongFieldTest extends TestCase
{
    public function testPreviewHtmlShowsLatitudeFirst(): void
    {
        $address = new Address(['latitude' => '50.8503', 'longitude' => '4.3517']);

        self::assertSame('50.8503, 4.3517', (new LatLongField())->previewHtml($address));
    }
}
