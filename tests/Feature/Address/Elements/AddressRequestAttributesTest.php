<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;

it('applies the address UI control’s nested fields', function (): void {
    $address = new Address;

    $address->setAttributesFromRequest([
        'title' => 'Home',
        'countryCode' => 'US',
        'address' => [
            'addressLine1' => '1 QA Street',
            'administrativeArea' => 'OR',
            'locality' => 'Portland',
            'postalCode' => '97201',
        ],
    ]);

    expect($address->title)->toBe('Home')
        ->and($address->addressLine1)->toBe('1 QA Street')
        ->and($address->administrativeArea)->toBe('OR')
        ->and($address->locality)->toBe('Portland')
        ->and($address->postalCode)->toBe('97201');
});

it('prefers top-level attributes over the nested address fields', function (): void {
    $address = new Address;

    $address->setAttributesFromRequest([
        'locality' => 'Salem',
        'address' => ['locality' => 'Portland'],
    ]);

    expect($address->locality)->toBe('Salem');
});

it('drops a province from the previous country’s list when the country changes', function (): void {
    $address = new Address(['countryCode' => 'US']);

    $address->setAttributesFromRequest([
        'countryCode' => 'CA',
        'address' => ['administrativeArea' => 'AR'],
    ]);

    expect($address->countryCode)->toBe('CA')
        ->and($address->administrativeArea)->toBeNull();
});

it('drops a province with surrounding spaces from the previous country’s list', function (): void {
    $address = new Address(['countryCode' => 'US']);

    $address->setAttributesFromRequest([
        'countryCode' => 'CA',
        'address' => ['administrativeArea' => ' AR '],
    ]);

    expect($address->administrativeArea)->toBeNull();
});

it('keeps a province that belongs to the new country', function (): void {
    $address = new Address(['countryCode' => 'US']);

    $address->setAttributesFromRequest([
        'countryCode' => 'CA',
        'address' => ['administrativeArea' => 'NS'],
    ]);

    expect($address->administrativeArea)->toBe('NS');
});

it('keeps a province with surrounding spaces that belongs to the new country', function (): void {
    $address = new Address(['countryCode' => 'US']);

    $address->setAttributesFromRequest([
        'countryCode' => 'CA',
        'address' => ['administrativeArea' => ' NS '],
    ]);

    expect($address->administrativeArea)->toBe(' NS ');
});

it('keeps an unrecognized province when the country is unchanged', function (): void {
    $address = new Address(['countryCode' => 'CA', 'administrativeArea' => 'XX']);

    $address->setAttributesFromRequest([
        'countryCode' => 'CA',
        'address' => ['administrativeArea' => 'XX'],
    ]);

    expect($address->administrativeArea)->toBe('XX');
});

it('drops a province from the previous country’s list when the new country has no list', function (): void {
    $address = new Address(['countryCode' => 'US']);

    $address->setAttributesFromRequest([
        'countryCode' => 'DE',
        'address' => ['administrativeArea' => 'AR'],
    ]);

    expect($address->administrativeArea)->toBeNull();
});

it('keeps a typed administrative area when neither country lists it', function (): void {
    $address = new Address(['countryCode' => 'DE']);

    $address->setAttributesFromRequest([
        'countryCode' => 'FR',
        'address' => ['administrativeArea' => 'Bretagne'],
    ]);

    expect($address->administrativeArea)->toBe('Bretagne');
});

it('keeps the administrative area when the country is cleared', function (): void {
    $address = new Address(['countryCode' => 'US', 'administrativeArea' => 'OR']);

    $address->setAttributesFromRequest([
        'countryCode' => '',
        'address' => ['administrativeArea' => 'OR'],
    ]);

    expect($address->administrativeArea)->toBe('OR');
});
