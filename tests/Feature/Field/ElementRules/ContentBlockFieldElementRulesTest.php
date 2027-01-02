<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Str;

test('content block field merges nested field errors onto the element', function (): void {
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'innerText',
        'type' => PlainText::class,
    ]);

    Fields::invalidateCaches();
    Fields::refreshFields();

    $layoutUid = Str::uuid()->toString();
    $contentBlockSettings = [
        'fieldLayouts' => [
            $layoutUid => [
                'tabs' => [
                    [
                        'uid' => Str::uuid()->toString(),
                        'name' => 'Content',
                        'elements' => [
                            [
                                'uid' => Str::uuid()->toString(),
                                'type' => CustomField::class,
                                'fieldUid' => $innerField->uid,
                                'required' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $result = EntryModel::factory()
        ->withField('contentBlock', ContentBlock::class, $contentBlockSettings, value: ['fields' => ['innerText' => null]])
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->validate();
    // An error deeper than any of the block's controls keeps its path, as it does outside a content block, so the
    // control that owns it can place it.
    $result->element->errors()->add('contentBlock.innerText.0', 'Deeper error');

    expect($result->element->errors()->has('contentBlock.innerText'))->toBeTrue()
        // The editor shows it on the nested field's control, at `fields.contentBlock.fields.innerText`.
        ->and($result->element->uiErrors())
        ->toHaveKey('contentBlock.fields.innerText')
        ->toHaveKey('contentBlock.fields.innerText.0')
        ->not->toHaveKey('contentBlock.innerText');
});

test('content block field preserves nested values through element validation', function (): void {
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'innerText',
        'type' => PlainText::class,
    ]);

    $contentBlockField = Fields::createField([
        'name' => 'Content Block',
        'handle' => 'contentBlock',
        'type' => ContentBlock::class,
        'settings' => [
            'fieldLayouts' => [
                Str::uuid()->toString() => [
                    'tabs' => [
                        [
                            'uid' => Str::uuid()->toString(),
                            'name' => 'Content',
                            'elements' => [
                                [
                                    'uid' => Str::uuid()->toString(),
                                    'type' => CustomField::class,
                                    'fieldUid' => $innerField->uid,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    expect(Fields::saveField($contentBlockField))->toBeTrue();

    Fields::invalidateCaches();
    Fields::refreshFields();

    $result = EntryModel::factory()
        ->withField('contentBlock', ContentBlock::class, $contentBlockField->getSettings())
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->setFieldValueFromRequest('contentBlock', [
        'fields' => [
            'innerText' => 'Nested content block value',
        ],
    ]);

    expect($result->element->getFieldValue('contentBlock')->getFieldValue('innerText'))
        ->toBe('Nested content block value');

    $result->element->validate();

    expect($result->element->getFieldValue('contentBlock')->getFieldValue('innerText'))
        ->toBe('Nested content block value');
});

test('matrix field preserves nested values through element validation', function (): void {
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'innerText',
        'type' => PlainText::class,
    ]);

    $matrixEntryType = EntryType::factory()
        ->withField($innerField)
        ->create([
            'name' => 'Matrix Block',
            'handle' => 'matrixBlock',
            'hasTitleField' => true,
        ]);

    $matrixField = Field::factory()->create([
        'name' => 'Matrix Field',
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$matrixEntryType->id]],
    ]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $result = EntryModel::factory()
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$matrixEntryType->id]])
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $blockUid = Str::uuid()->toString();

    $result->element->setFieldValueFromRequest('matrixField', [
        'entries' => [
            "uid:$blockUid" => [
                'type' => $matrixEntryType->handle,
                'title' => 'Block 1',
                'enabled' => true,
                'fields' => [
                    'innerText' => 'Nested matrix value',
                ],
            ],
        ],
        'sortOrder' => [$blockUid],
    ]);

    expect($result->element->getFieldValue('matrixField')->one()->getFieldValue('innerText'))
        ->toBe('Nested matrix value');

    $result->element->validate();

    expect($result->element->getFieldValue('matrixField')->one()->getFieldValue('innerText'))
        ->toBe('Nested matrix value');
});
