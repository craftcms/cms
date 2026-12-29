<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\UserPermissions;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    Cms::config()->gql->enableCaching = false;

    $this->user = UserModel::factory()->active()->createElement(['admin' => false]);
    $this->other = UserModel::factory()->active()->createElement(['admin' => false]);

    actingAs(UserModel::findOrFail($this->user->id));
});

/** @return array<string, mixed> */
function executeAddressMutation(GqlSchema $schema, string $query): array
{
    $gql = app(Gql::class);
    $gql->flushCaches();

    return $gql->executeQuery($schema, $query);
}

/** @return array<string, mixed> */
function executeAsUser(User $user, string $query): array
{
    $user = User::find()->id($user->id)->status(null)->one();

    return executeAddressMutation(app(Gql::class)->getSchemaForUser($user), $query);
}

/** @param array<string, mixed> $attributes */
function createAddressFor(ElementInterface $owner, array $attributes = []): Address
{
    $address = new Address;
    $address->setAttributes($attributes + [
        'title' => 'Address',
        'countryCode' => 'US',
        'addressLine1' => '9 Elm St',
        'locality' => 'Springfield',
        'administrativeArea' => 'IL',
        'postalCode' => '62701',
    ]);
    $address->setPrimaryOwner($owner);
    $address->setOwner($owner);
    Elements::saveElement($address, false);

    return $address;
}

function makeAdmin(User $user): void
{
    $user->admin = true;
    Elements::saveElement($user, false);
}

function assertCanChangeOtherUsersAddresses(User $user, User $other): void
{
    $theirs = createAddressFor($other);

    $result = executeAsUser($user, "mutation { save_Address(id: $theirs->id, addressLine1: \"Updated\") { addressLine1 } }");
    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['save_Address']['addressLine1'])->toBe('Updated');

    $result = executeAsUser($user, "mutation { save_Address(ownerId: $other->id, title: \"Toronto\", countryCode: \"CA\", addressLine1: \"1 Queen St\", locality: \"Toronto\", administrativeArea: \"ON\", postalCode: \"M5V 2T6\") { id } }");
    expect($result)->not->toHaveKey('errors');
    $newId = (int) $result['data']['save_Address']['id'];
    expect(Address::find()->id($newId)->one()->getPrimaryOwnerId())->toBe($other->id)
        ->and(Address::find()->ownerId($user->id)->count())->toBe(0);

    $result = executeAsUser($user, "mutation { deleteAddress(id: $theirs->id) }");
    expect($result['data']['deleteAddress'])->toBeTrue()
        ->and(Address::find()->ownerId($other->id)->ids())->toBe([$newId]);
}

it('gives every authenticated user the address mutations, unless the schema is read-only', function (): void {
    $scope = app(Gql::class)->getSchemaForUser($this->user)->scope;
    expect($scope)->toContain('addresses.all:save', 'addresses.all:delete');

    $readOnly = app(Gql::class)->getSchemaForUser($this->user, false);
    expect($readOnly->scope)->not->toContain('addresses.all:save');

    $result = executeAddressMutation($readOnly, 'mutation { save_Address(countryCode: "US") { id } }');
    expect($result['data'] ?? [])->not->toHaveKey('save_Address')
        ->and(Address::find()->primaryOwnerId($this->user->id)->count())->toBe(0);
});

it('saves new addresses to the authenticated user’s address book', function (): void {
    $result = executeAsUser($this->user, 'mutation { save_Address(title: "Home", countryCode: "US", addressLine1: "1 Main St", locality: "Springfield", administrativeArea: "IL", postalCode: "62701") { id title countryCode addressLine1 } }');

    expect($result)->not->toHaveKey('errors');
    $saved = $result['data']['save_Address'];
    expect($saved)->toMatchArray(['title' => 'Home', 'countryCode' => 'US', 'addressLine1' => '1 Main St']);

    $address = Address::find()->id($saved['id'])->one();
    expect($address->getPrimaryOwnerId())->toBe($this->user->id)
        ->and($address->fieldId)->toBeNull();

    $result = executeAsUser($this->user, '{ currentUser { addresses { id title } } }');
    expect($result['data']['currentUser']['addresses'])->toBe([['id' => $saved['id'], 'title' => 'Home']]);
});

it('saves numeric coordinates when an address custom field has a coordinate handle', function (): void {
    $field = FieldModel::factory()->create(['handle' => 'latitude', 'type' => PlainText::class]);
    FieldLayoutModel::factory()->forField($field)->create(['type' => Address::class]);
    Fields::refreshFields();

    $result = executeAsUser($this->user, 'mutation { save_Address(title: "Home", countryCode: "US", addressLine1: "1 Main St", locality: "Springfield", administrativeArea: "IL", postalCode: "62701", latitude: 45.5, longitude: -122.5) { id latitude longitude } }');

    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['save_Address'])->toMatchArray(['latitude' => 45.5, 'longitude' => -122.5])
        ->and(Address::find()->id($result['data']['save_Address']['id'])->one()->latitude)->toBe(45.5);
});

it('updates only the given attributes of existing addresses', function (): void {
    $address = createAddressFor($this->user);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, addressLine1: \"2 Side St\") { id addressLine1 locality } }");

    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['save_Address'])->toBe(['id' => (string) $address->id, 'addressLine1' => '2 Side St', 'locality' => 'Springfield'])
        ->and(Address::find()->primaryOwnerId($this->user->id)->count())->toBe(1);
});

it('identifies existing addresses by UID, without creating addresses for unknown UIDs', function (): void {
    $address = createAddressFor($this->user);

    $result = executeAsUser($this->user, "mutation { save_Address(uid: \"$address->uid\", addressLine1: \"3 Uid St\") { id addressLine1 } }");
    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['save_Address'])->toBe(['id' => (string) $address->id, 'addressLine1' => '3 Uid St']);

    $result = executeAsUser($this->user, 'mutation { save_Address(uid: "'.Str::uuid().'", countryCode: "US") { id } }');
    expect($result['errors'][0]['message'])->toBe('Unable to perform the action.')
        ->and(Address::find()->primaryOwnerId($this->user->id)->count())->toBe(1);
});

it('requires a country code for new addresses', function (): void {
    $result = executeAsUser($this->user, 'mutation { save_Address(addressLine1: "1 Main St") { id } }');

    expect($result['errors'][0]['message'])->toBe('A country code is required.')
        ->and(Address::find()->primaryOwnerId($this->user->id)->count())->toBe(0);
});

it('doesn’t let updates blank the country code', function (string $value): void {
    $address = createAddressFor($this->user);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, countryCode: $value) { id } }");

    expect($result['errors'][0]['message'])->toBe('A country code is required.')
        ->and(Address::find()->id($address->id)->one()->countryCode)->toBe('US');
})->with(['null' => 'null', 'empty string' => '""']);

it('keeps the country code when updates leave it out', function (): void {
    $address = createAddressFor($this->user);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, addressLine1: \"4 Quiet St\") { countryCode } }");

    expect($result['data']['save_Address']['countryCode'])->toBe('US');
});

it('keeps names consistent when one of them is updated', function (): void {
    $address = createAddressFor($this->user, ['fullName' => 'Pat Doe']);
    $fields = 'fullName firstName lastName';

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, firstName: \"Sam\") { $fields } }");
    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['save_Address'])->toBe(['fullName' => 'Sam Doe', 'firstName' => 'Sam', 'lastName' => 'Doe']);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, fullName: \"Alex Roe\") { $fields } }");
    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['save_Address'])->toBe(['fullName' => 'Alex Roe', 'firstName' => 'Alex', 'lastName' => 'Roe']);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, addressLine1: \"5 Name St\") { $fields } }");
    expect($result['data']['save_Address'])->toBe(['fullName' => 'Alex Roe', 'firstName' => 'Alex', 'lastName' => 'Roe']);
});

it('doesn’t let users change other users’ addresses', function (): void {
    $theirs = createAddressFor($this->other);

    foreach (["id: $theirs->id", "uid: \"$theirs->uid\""] as $identifier) {
        $result = executeAsUser($this->user, "mutation { save_Address($identifier, addressLine1: \"Hijacked\") { id } }");
        expect($result['errors'][0]['message'])->toBe('Unable to perform the action.');
    }
    expect(Address::find()->id($theirs->id)->one()->addressLine1)->toBe('9 Elm St');

    $result = executeAsUser($this->user, "mutation { deleteAddress(id: $theirs->id) }");
    expect($result['errors'][0]['message'])->toBe('Unable to perform the action.')
        ->and(Address::find()->id($theirs->id)->one())->not->toBeNull();
});

it('doesn’t let users add addresses for other users, or reveal whether they exist', function (string $arguments): void {
    $theirs = createAddressFor($this->other);
    $arguments = str_replace('{otherId}', (string) $this->other->id, $arguments);

    $result = executeAsUser($this->user, "mutation { save_Address($arguments) { id } }");

    expect($result['errors'][0]['message'])->toBe('Unable to perform the action.')
        ->and(Address::find()->ownerId($this->other->id)->ids())->toBe([$theirs->id])
        ->and(Address::find()->ownerId($this->user->id)->count())->toBe(0);
})->with([
    'complete address' => 'ownerId: {otherId}, title: "Theirs", countryCode: "US", addressLine1: "1 Main St", locality: "Springfield", administrativeArea: "IL", postalCode: "62701"',
    'other user without a country' => 'ownerId: {otherId}',
    'missing user' => 'ownerId: 999999, countryCode: "US"',
    'missing user without a country' => 'ownerId: 999999',
]);

it('doesn’t reveal who owns other users’ addresses', function (string $owner): void {
    $theirs = createAddressFor($this->other);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $theirs->id, ownerId: {$this->{$owner}->id}) { id } }");

    expect($result['errors'][0]['message'])->toBe('Unable to perform the action.');
})->with(['user', 'other']);

it('lets users who can edit users change their addresses', function (): void {
    app(UserPermissions::class)->saveUserPermissions($this->user->id, ['viewUsers', 'editUsers']);

    assertCanChangeOtherUsersAddresses($this->user, $this->other);
});

it('lets admins change other users’ addresses', function (): void {
    makeAdmin($this->user);

    assertCanChangeOtherUsersAddresses($this->user, $this->other);
});

it('doesn’t let addresses change owners', function (): void {
    app(UserPermissions::class)->saveUserPermissions($this->user->id, ['viewUsers', 'editUsers']);
    $address = createAddressFor($this->user);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, ownerId: {$this->other->id}) { id } }");
    expect($result['errors'][0]['message'])->toBe('An address’s owner can’t be changed.')
        ->and(Address::find()->id($address->id)->one()->getPrimaryOwnerId())->toBe($this->user->id);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, ownerId: {$this->user->id}, addressLine1: \"6 Same St\") { addressLine1 } }");
    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['save_Address']['addressLine1'])->toBe('6 Same St');
});

it('deletes addresses, and treats missing ones like other users’', function (): void {
    $address = createAddressFor($this->user);

    $result = executeAsUser($this->user, "mutation { deleteAddress(id: $address->id) }");
    expect($result['data']['deleteAddress'])->toBeTrue()
        ->and(Address::find()->id($address->id)->one())->toBeNull();

    $result = executeAsUser($this->user, "mutation { deleteAddress(id: $address->id) }");
    expect($result['errors'][0]['message'])->toBe('Unable to perform the action.');
});

it('only changes addresses in users’ address books, even for admins', function (): void {
    $address = createAddressFor(EntryModel::factory()->createElement(), ['addressLine1' => '5 Order Rd']);
    makeAdmin($this->user);

    $result = executeAsUser($this->user, "mutation { save_Address(id: $address->id, addressLine1: \"Nope\") { id } }");
    expect($result['errors'][0]['message'])->toBe('Unable to perform the action.');

    $result = executeAsUser($this->user, "mutation { deleteAddress(id: $address->id) }");
    expect($result['errors'][0]['message'])->toBe('Unable to perform the action.')
        ->and(Address::find()->id($address->id)->one()->addressLine1)->toBe('5 Order Rd');
});

it('doesn’t give schemas without a user the address mutations', function (bool $isPublic): void {
    expect(Json::encode(app(Gql::class)->getAllSchemaComponents()))->not->toContain('addresses.all');

    $address = createAddressFor($this->other);
    $schema = new GqlSchema([
        'name' => 'Token',
        'uid' => (string) Str::uuid(),
        'scope' => ['addresses.all:save', 'addresses.all:delete'],
        'isPublic' => $isPublic,
    ]);

    $result = executeAddressMutation($schema, 'mutation { save_Address(title: "Token", countryCode: "US", addressLine1: "3 Token Ln", locality: "Springfield", administrativeArea: "IL", postalCode: "62701") { id } }');
    expect($result['data'] ?? [])->not->toHaveKey('save_Address');

    $result = executeAddressMutation($schema, "mutation { deleteAddress(id: $address->id) }");
    expect($result['data'] ?? [])->not->toHaveKey('deleteAddress')
        ->and(Address::find()->ids())->toBe([$address->id]);
})->with(['token' => false, 'public' => true]);
