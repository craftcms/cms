<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Actions\Duplicate;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Http\Controllers\Elements\PerformElementActionController;
use CraftCms\Cms\Http\Controllers\Users\AddressesController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

it('requires login', function (): void {
    auth()->logout();

    get(action([AddressesController::class, 'index']))->assertRedirect(Cms::config()->routing->cpTrigger.'/login');
    postJson(action([AddressesController::class, 'store']))->assertUnauthorized();
    postJson(action([AddressesController::class, 'destroy']))->assertUnauthorized();
});

test('index', function (): void {
    get(action([AddressesController::class, 'index']))
        ->assertOk()
        ->assertSee(t('Addresses'));
});

test('index cards carry the nested actions the shared manager runs', function (): void {
    postJson(action([AddressesController::class, 'store']), [
        'userId' => auth()->id(),
        'title' => 'Home',
        'addressLine1' => '123 Fake Street',
        'administrativeArea' => 'CA',
        'locality' => 'San Francisco',
        'postalCode' => '94107',
    ])->assertOk();

    get(action([AddressesController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('users/Addresses')
            ->where('addresses.cards.0.actionMenuItems', function (Collection $items): bool {
                $items = $items->toArray();
                $attributes = collect($items)->pluck('attributes.data')->filter()->collapse();
                $actionNames = collect($items)->pluck('action.name')->filter()->unique()->values()->all();

                return $attributes->has('duplicate-action')
                    && $attributes->has('delete-action')
                    && $actionNames === ['craft:nested-element-action'];
            })
            ->where('addresses.cards.0.capabilities', [
                'copyable' => true,
                'duplicatable' => true,
                'deletable' => true,
                'comparable' => false,
            ]));
});

test('index renders the Inertia addresses page', function (): void {
    get(action([AddressesController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('users/Addresses')
            ->where('userId', auth()->id())
            ->where('showIndex', false)
            ->where('editable', true)
            ->where('title', t('Addresses'))
            ->has('crumbs', 3)
            // A list, not an object keyed by screen name: the shell hides the
            // secondary nav when it can't count the items.
            ->where('subnav.0.label', t('Profile'))
            ->has('details')
            ->where('addresses.viewMode', 'cards-grid')
            ->where('addresses.manager.attribute', 'addresses')
            ->where('addresses.manager.elementType', Address::class)
            ->where('addresses.manager.showInGrid', true)
            ->has('addresses.cards', 0));
});

test('saving and deleting a personal address returns its current trash status', function (): void {
    actingAs(UserModel::factory()->createElement());

    $response = postJson(action([AddressesController::class, 'store']), [
        'firstName' => 'John',
        'lastName' => 'Doe',
        'title' => 'Home',
        'addressLine1' => '123 Fake Street',
        'administrativeArea' => 'CA',
        'locality' => 'San Francisco',
        'postalCode' => '94107',
    ])->assertOk()->assertJsonPath('model.trashed', false);

    $id = $response->json('model.id');
    expect(Address::find()->ownerId(auth()->id())->ids())->toBe([$id]);

    $response = postJson(action([AddressesController::class, 'destroy']), [
        'addressId' => $id,
    ])->assertOk();

    expect(Address::findOne($id))->toBeNull()
        ->and(Address::find()->id($id)->trashed()->one()->dateDeleted)->not->toBeNull();
    $response->assertJsonPath('model.trashed', true);
});

test('store rejects a non-integer address id', function (): void {
    postJson(action([AddressesController::class, 'store']), [
        'userId' => auth()->id(),
        'addressId' => ['ownerId' => auth()->id()],
    ])->assertJsonValidationErrors(['addressId']);
});

test('store clears existing address fields', function (): void {
    postJson(action([AddressesController::class, 'store']), [
        'userId' => auth()->id(),
        'firstName' => 'John',
        'lastName' => 'Doe',
        'title' => 'Home',
        'addressLine1' => '123 Fake Street',
        'addressLine2' => 'Suite 100',
        'administrativeArea' => 'CA',
        'locality' => 'San Francisco',
        'postalCode' => '94107',
    ])->assertOk();

    $address = DB::table(Table::ADDRESSES)->first();

    postJson(action([AddressesController::class, 'store']), [
        'userId' => auth()->id(),
        'addressId' => $address->id,
        'firstName' => '',
        'lastName' => '',
        'addressLine2' => '',
    ])->assertOk();

    $address = DB::table(Table::ADDRESSES)->where('id', $address->id)->first();

    expect($address->firstName)->toBeNull()
        ->and($address->lastName)->toBeNull()
        ->and($address->addressLine2)->toBeNull();
});

test('store ignores ownership attributes', function (): void {
    $user = currentUser();
    $otherUser = UserModel::factory()->createElement();

    postJson(action([AddressesController::class, 'store']), [
        'userId' => $user->id,
        'primaryOwnerId' => $otherUser->id,
        'fieldId' => 1,
        'title' => 'Home',
        'addressLine1' => '123 Fake Street',
        'administrativeArea' => 'CA',
        'locality' => 'San Francisco',
        'postalCode' => '94107',
    ])->assertOk();

    $address = DB::table(Table::ADDRESSES)->first();

    expect($address->primaryOwnerId)->toBe($user->id)
        ->and($address->fieldId)->toBeNull();
});

describe('entry addresses', function (): void {
    beforeEach(function (): void {
        Edition::set(Edition::Pro);

        $addressesField = Field::factory()->create(['handle' => 'addresses', 'type' => Addresses::class]);
        $entryType = EntryType::factory()->withField($addressesField)->create();
        $section = Section::factory()->withEntryTypes($entryType)->create();
        EntryTypes::refreshEntryTypes();
        Fields::invalidateCaches();

        $this->entry = new Entry(['sectionId' => $section->id, 'typeId' => $entryType->id, 'title' => 'Office']);
        expect(Elements::saveElement($this->entry))->toBeTrue();

        $this->addressData = [
            'title' => 'Office',
            'countryCode' => 'US',
            'addressLine1' => '1 Entry Street',
            'administrativeArea' => 'CA',
            'locality' => 'San Francisco',
            'postalCode' => '94107',
        ];
        $this->entryAddress = new Address([
            'fieldId' => $addressesField->id,
            'ownerId' => $this->entry->id,
            ...$this->addressData,
        ]);
        expect(Elements::saveElement($this->entryAddress))->toBeTrue();

        $site = Sites::getPrimarySite();
        actingAs(UserModel::factory()
            ->withPermissions([
                'accessCp',
                "editSite:$site->uid",
                "viewEntries:$section->uid",
                "viewPeerEntries:$section->uid",
                "saveEntries:$section->uid",
                "savePeerEntries:$section->uid",
            ])
            ->createElement(['admin' => false]));

        expect(Gate::check('save', $this->entryAddress))->toBeTrue();
    });

    test('store does not edit an entry’s address', function (): void {
        postJson(action([AddressesController::class, 'store']), [
            ...$this->addressData,
            'userId' => $this->entry->id,
            'addressId' => $this->entryAddress->id,
            'addressLine1' => '2 Changed Street',
        ])->assertBadRequest()->assertJsonMissingPath('errors');

        expect(Address::findOne($this->entryAddress->id)->addressLine1)->toBe('1 Entry Street');
    });

    test('store does not add a personal address to an entry', function (): void {
        postJson(action([AddressesController::class, 'store']), [
            ...$this->addressData,
            'userId' => $this->entry->id,
            'addressLine1' => '3 New Street',
        ])->assertBadRequest()->assertJsonMissingPath('errors');

        expect(Address::find()->ownerId($this->entry->id)->ids())->toBe([$this->entryAddress->id]);
    });

    test('destroy does not delete an entry’s address', function (): void {
        postJson(action([AddressesController::class, 'destroy']), [
            'addressId' => $this->entryAddress->id,
        ])->assertBadRequest()->assertJsonMissingPath('errors');

        expect(Address::findOne($this->entryAddress->id))->not->toBeNull();
    });

    test('the editor can still save and delete their own address', function (): void {
        $id = postJson(action([AddressesController::class, 'store']), [
            ...$this->addressData,
            'addressLine1' => '4 Home Street',
        ])->assertOk()->json('model.id');

        postJson(action([AddressesController::class, 'destroy']), ['addressId' => $id])->assertOk();

        expect(Address::findOne($id))->toBeNull();
    });
});

test('duplicates a user address after opening the Addresses screen', function (): void {
    $user = User::findOne();
    $address = new Address([
        'ownerId' => $user->id,
        'title' => 'Home',
        'countryCode' => 'US',
        'addressLine1' => '123 Fake Street',
        'administrativeArea' => 'CA',
        'locality' => 'San Francisco',
        'postalCode' => '94107',
    ]);
    expect(Elements::saveElement($address))->toBeTrue();

    $response = getJson(action([AddressesController::class, 'index']), ['X-Inertia' => 'true'])->assertOk();

    postJson(action(PerformElementActionController::class), [
        ...$response->json('props.addresses.manager'),
        'elementAction' => Duplicate::class,
        'context' => ElementSources::CONTEXT_EMBEDDED_INDEX,
        'source' => '__IMP__',
        'elementIds' => [$address->id],
    ])->assertOk();

    expect(Address::find()->ownerId($user->id)->count())->toBe(2);
});
