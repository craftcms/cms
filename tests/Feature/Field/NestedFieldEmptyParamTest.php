<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Support\Facades\Elements;

beforeEach(function (): void {
    $this->blockType = EntryType::factory()->create(['handle' => 'emptyParamBlock', 'hasTitleField' => true]);
    $this->addressesField = Field::factory()->create(['handle' => 'testAddresses', 'type' => Addresses::class]);
    $this->otherAddressesField = Field::factory()->create(['handle' => 'otherAddresses', 'type' => Addresses::class]);
    $this->matrixField = Field::factory()->create([
        'handle' => 'testBlocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$this->blockType->id]],
    ]);

    $this->ownerLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $this->addressesField->uid]),
        new CustomField(config: ['fieldUid' => $this->matrixField->uid]),
    ])->create();
});

function saveNestedEmptyParamElement(ElementInterface $element): void
{
    expect(Elements::saveElement($element))->toBeTrue();
}

/**
 * GraphQL passes `[QueryArgument]` arguments as lists, so `:notempty:` arrives as `[':notempty:']`.
 */
test('nested element fields match empty params as a string or a one-item list', function (string $handle): void {
    $filled = entryQuery()->id(EntryModel::factory()->withFieldLayout($this->ownerLayout)->create()->id)->one();
    $empty = entryQuery()->id(EntryModel::factory()->withFieldLayout($this->ownerLayout)->create()->id)->one();

    $nested = $handle === 'testAddresses'
        ? new Address(['fieldId' => $this->addressesField->id, 'ownerId' => $filled->id, 'countryCode' => 'US', 'title' => 'Home'])
        : new Entry(['fieldId' => $this->matrixField->id, 'ownerId' => $filled->id, 'typeId' => $this->blockType->id, 'title' => 'Block']);
    saveNestedEmptyParamElement($nested);

    $ids = fn (mixed $value) => Entry::find()->id([$filled->id, $empty->id])->{$handle}($value)->ids();

    expect($ids(':notempty:'))->toBe([$filled->id])
        ->and($ids([':notempty:']))->toBe([$filled->id])
        ->and($ids(['not :empty:']))->toBe([$filled->id])
        ->and($ids(':empty:'))->toBe([$empty->id])
        ->and($ids([':empty:']))->toBe([$empty->id])
        ->and($ids([$nested->id]))->toBe([$filled->id]);
})->with(['testAddresses', 'testBlocks']);

test('a one-item list empty param requires every field sharing the handle to be empty', function (): void {
    $otherLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $this->otherAddressesField->uid, 'handle' => 'testAddresses']),
    ])->create();

    $filled = entryQuery()->id(EntryModel::factory()->withFieldLayout($this->ownerLayout)->create()->id)->one();
    $other = entryQuery()->id(EntryModel::factory()->withFieldLayout($otherLayout)->create()->id)->one();
    saveNestedEmptyParamElement(new Address([
        'fieldId' => $this->addressesField->id,
        'ownerId' => $filled->id,
        'countryCode' => 'US',
        'title' => 'Home',
    ]));

    $ids = fn (mixed $value) => Entry::find()->id([$filled->id, $other->id])->testAddresses($value)->ids();

    expect($ids(':empty:'))->toBe([$other->id])
        ->and($ids([':empty:']))->toBe([$other->id]);
});
