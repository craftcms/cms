<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Models\Address;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;

test('eager-loaded addresses match getAddresses() for every user', function () {
    $field = Field::factory()->create(['type' => Addresses::class]);
    Fields::refreshFields();

    $user1 = UserModel::factory()->create();
    $user2 = UserModel::factory()->create();

    $address1 = Address::factory()->create(['primaryOwnerId' => $user1->id]);
    $address2 = Address::factory()->create(['primaryOwnerId' => $user2->id]);
    $fieldAddress = Address::factory()->create([
        'primaryOwnerId' => $user2->id,
        'fieldId' => $field->id,
    ]);
    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $fieldAddress->id,
        'ownerId' => $user2->id,
        'sortOrder' => 1,
    ]);

    $eagerLoaded = User::find()
        ->id([$user1->id, $user2->id])
        ->with('addresses')
        ->get()
        ->keyBy('id')
        ->map(fn (User $user) => $user->getAddresses()->pluck('id')->all());

    $lazyLoaded = collect([$user1->id, $user2->id])
        ->mapWithKeys(fn (int $id): array => [$id => User::find()->id($id)->one()->getAddresses()->pluck('id')->all()]);

    expect($eagerLoaded->all())->toEqual([
        $user1->id => [$address1->id],
        $user2->id => [$address2->id],
    ])->and($eagerLoaded->all())->toEqual($lazyLoaded->all());
});
