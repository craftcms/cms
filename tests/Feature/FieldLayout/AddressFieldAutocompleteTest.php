<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\AddressField;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\CountryCodeField;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\OrganizationField;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\FullNameField;
use CraftCms\Cms\Http\Controllers\AddressesController;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Symfony\Component\DomCrawler\Crawler;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

function addressOwnedBy(User $owner): Address
{
    $address = new Address(['countryCode' => 'US']);
    $address->setOwnerId($owner->id);

    return $address;
}

beforeEach(function () {
    app(GeneralConfig::class)->users->showFirstAndLastNameFields = false;
    $this->admin = User::findOne();
    actingAs($this->admin);
});

it('gives the current user’s own address its autocomplete tokens, and turns them off on another user’s', function (bool $own, array $expected) {
    $owner = $own ? $this->admin : UserModel::factory()->createElement();
    $autocompletes = renderedAutocompletes(new AddressField, addressOwnedBy($owner));

    expect(Arr::only($autocompletes, ['address[addressLine1]', 'address[postalCode]']))->toBe($expected);
})->with([
    'own address' => [true, ['address[addressLine1]' => 'address-line1', 'address[postalCode]' => 'postal-code']],
    'someone else’s' => [false, ['address[addressLine1]' => 'off', 'address[postalCode]' => 'off']],
]);

it('keeps the current user’s autocomplete tokens when the address fields are refreshed', function (bool $own, string $expected) {
    $response = postJson(action([AddressesController::class, 'fields']), [
        'namespace' => 'address',
        'countryCode' => 'US',
        'belongsToCurrentUser' => $own,
    ])->assertOk();
    $html = new Crawler($response->json('fieldsHtml'));

    expect(collect($response->json('fieldDefinitions'))->firstWhere('name', 'addressLine1')['autocomplete'])->toBe($expected)
        ->and($html->filter('input[name$="[addressLine1]"]')->attr('autocomplete'))->toBe($expected);
})->with([
    'own address' => [true, 'address-line1'],
    'someone else’s' => [false, 'off'],
]);

it('gives the current user’s own address its country, name, and organization tokens, and turns them off on another user’s', function (bool $splitName, BaseField $field, bool $own, array $expected) {
    app(GeneralConfig::class)->users->showFirstAndLastNameFields = $splitName;
    $owner = $own ? $this->admin : UserModel::factory()->createElement();

    expect(renderedAutocompletes($field, addressOwnedBy($owner)))->toBe($expected);
})->with([
    'Country, own' => fn (): array => [false, new CountryCodeField, true, ['countryCode' => 'country']],
    'Country, someone else’s' => fn (): array => [false, new CountryCodeField, false, ['countryCode' => 'off']],
    'Full Name, own' => fn (): array => [false, new FullNameField, true, ['fullName' => 'name']],
    'Full Name, someone else’s' => fn (): array => [false, new FullNameField, false, ['fullName' => 'off']],
    'First and Last Name, own' => fn (): array => [true, new FullNameField(['uid' => 'full-name']), true, ['firstName' => 'given-name', 'lastName' => 'family-name']],
    'First and Last Name, someone else’s' => fn (): array => [true, new FullNameField(['uid' => 'full-name']), false, ['firstName' => 'off', 'lastName' => 'off']],
    'Organization, own' => fn (): array => [false, new OrganizationField, true, ['organization' => 'organization']],
    'Organization, someone else’s' => fn (): array => [false, new OrganizationField, false, ['organization' => 'off']],
]);
