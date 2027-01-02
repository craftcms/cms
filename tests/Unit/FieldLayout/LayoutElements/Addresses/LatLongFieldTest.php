<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LatLongField;

it('shows the latitude before the longitude in previews', function (): void {
    $address = new Address(['latitude' => '50.8503', 'longitude' => '4.3517']);

    expect(new LatLongField()->previewHtml($address))->toBe('50.8503, 4.3517');
});
