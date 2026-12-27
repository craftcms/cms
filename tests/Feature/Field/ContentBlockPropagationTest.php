<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Elements\ContentBlock as ContentBlockElement;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;

/**
 * Covers how a content block’s values reach an entry’s other sites, which should follow the translation method of
 * each field in the block and the propagation method of each Matrix field in it, as they would outside a block.
 *
 * @see https://github.com/craftcms/cms/issues/22051
 */
beforeEach(function () {
    $this->otherSite = Site::factory()->create();
    Sites::refreshSites();
});

/**
 * Creates a section on both sites whose entry type has no fields yet, and a content block field holding a Plain Text
 * field and a Matrix field with the given settings.
 */
function contentBlockPropagationFixture(Site $otherSite, string $translationMethod, PropagationMethod $propagationMethod, bool $required = false): object
{
    $childEntryType = EntryType::factory()->create(['handle' => 'child', 'hasTitleField' => true]);
    $textField = Field::factory()->create([
        'handle' => 'blockText',
        'type' => PlainText::class,
        'translationMethod' => $translationMethod,
    ]);
    $matrixField = Field::factory()->create([
        'handle' => 'blockEntries',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$childEntryType->id], 'propagationMethod' => $propagationMethod->value],
    ]);
    Fields::refreshFields();

    $contentBlockField = Field::factory()->create([
        'handle' => 'testBlock',
        'type' => ContentBlock::class,
        'settings' => [
            'fieldLayouts' => [
                Str::uuid()->toString() => [
                    'tabs' => [
                        [
                            'uid' => Str::uuid()->toString(),
                            'name' => 'Content',
                            'elements' => array_map(fn (Field $field) => [
                                'uid' => Str::uuid()->toString(),
                                'type' => CustomField::class,
                                'fieldUid' => $field->uid,
                                'required' => $required && $field->is($textField),
                            ], [$textField, $matrixField]),
                        ],
                    ],
                ],
            ],
        ],
    ]);
    Fields::refreshFields();

    $entryType = EntryType::factory()->withFieldLayout()->create();
    $section = Section::factory()
        ->withEntryTypes($entryType)
        ->withSites($otherSite)
        ->create(['type' => SectionType::Channel, 'propagationMethod' => PropagationMethod::All]);

    return (object) [
        'section' => $section,
        'entryType' => $entryType,
        'contentBlockField' => $contentBlockField,
        'matrixField' => $matrixField,
    ];
}

/**
 * Adds the content block field to the entry type, as an admin would after it has entries.
 */
function addContentBlockToEntryType(object $fixture): void
{
    $layout = FieldLayout::factory()->forField(Field::find($fixture->contentBlockField->id))->create();
    $fixture->entryType->update(['fieldLayoutId' => $layout->id]);
    app(EntryTypes::class)->refreshEntryTypes();
}

function saveContentBlockEntry(object $fixture, int $siteId, ?int $entryId = null, string $text = 'text', string $childTitle = 'Child', bool $propagateRequired = false): EntryElement
{
    $entry = $entryId
        ? EntryElement::find()->id($entryId)->siteId($siteId)->status(null)->one()
        : new EntryElement([
            'sectionId' => $fixture->section->id,
            'typeId' => $fixture->entryType->id,
            'siteId' => $siteId,
            'title' => 'Entry',
        ]);

    if ($entry->getFieldLayout()?->getFieldByHandle('testBlock')) {
        $entry->setFieldValue('testBlock', [
            'fields' => [
                'blockText' => $text,
                'blockEntries' => ['new1' => ['type' => 'child', 'title' => $childTitle]],
            ],
        ]);
    }

    $entry->propagateRequired = $propagateRequired;
    expect(Elements::saveElement($entry))->toBeTrue();

    return $entry;
}

/**
 * Returns what the entry’s content block holds in a site.
 *
 * @return array{blockId: ?int, text: ?string, childIds: list<int>, childTitles: list<string>}
 */
function contentBlockInSite(object $fixture, int $entryId, int $siteId): array
{
    $entry = EntryElement::find()->id($entryId)->siteId($siteId)->status(null)->one();
    /** @var ContentBlockElement $block */
    $block = $entry->getFieldValue('testBlock');
    $children = $block->id
        ? EntryElement::find()
            ->ownerId($block->id)
            ->fieldId($fixture->matrixField->id)
            ->siteId($siteId)
            ->status(null)
            ->all()
        : [];

    return [
        'blockId' => $block->id,
        'text' => $block->getFieldValue('blockText'),
        'childIds' => array_map(fn (EntryElement $child) => $child->id, $children),
        'childTitles' => array_map(fn (EntryElement $child) => $child->title, $children),
    ];
}

it('copies every value of a new entry’s content block to its other sites', function (string $translationMethod, PropagationMethod $propagationMethod, bool $sharesChildren) {
    $fixture = contentBlockPropagationFixture($this->otherSite, $translationMethod, $propagationMethod);
    addContentBlockToEntryType($fixture);

    $entry = saveContentBlockEntry($fixture, $this->otherSite->id, text: 'other site text', childTitle: 'Other site child');

    $otherSiteBlock = contentBlockInSite($fixture, $entry->id, $this->otherSite->id);
    $primaryBlock = contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id);

    expect($primaryBlock['blockId'])->toBe($otherSiteBlock['blockId'])
        ->and($primaryBlock['text'])->toBe('other site text')
        ->and($primaryBlock['childTitles'])->toBe(['Other site child'])
        ->and($primaryBlock['childIds'] === $otherSiteBlock['childIds'])->toBe($sharesChildren);
})->with([
    'field translated for each site, entries not propagated' => ['site', PropagationMethod::None, false],
    'field not translated, entries propagated to all sites' => ['none', PropagationMethod::All, true],
    'field translated for each site, entries propagated to all sites' => ['site', PropagationMethod::All, true],
    'field not translated, entries not propagated' => ['none', PropagationMethod::None, false],
]);

it('gives an existing entry’s other sites only the shared values of its first content block', function (string $translationMethod, PropagationMethod $propagationMethod, ?string $expectedText, array $expectedChildTitles, bool $sharesChildren) {
    $fixture = contentBlockPropagationFixture($this->otherSite, $translationMethod, $propagationMethod);
    $entry = saveContentBlockEntry($fixture, Sites::getPrimarySite()->id);
    addContentBlockToEntryType($fixture);

    saveContentBlockEntry($fixture, $this->otherSite->id, $entry->id, 'other site text', 'Other site child');

    $otherSiteBlock = contentBlockInSite($fixture, $entry->id, $this->otherSite->id);
    $primaryBlock = contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id);

    expect($otherSiteBlock['text'])->toBe('other site text')
        ->and($otherSiteBlock['childTitles'])->toBe(['Other site child'])
        ->and($primaryBlock['blockId'])->toBe($otherSiteBlock['blockId'])
        ->and($primaryBlock['text'])->toBe($expectedText)
        ->and($primaryBlock['childTitles'])->toBe($expectedChildTitles)
        ->and($primaryBlock['childIds'] === $otherSiteBlock['childIds'])->toBe($sharesChildren);
})->with([
    'field translated for each site, entries not propagated' => ['site', PropagationMethod::None, null, [], false],
    'field not translated, entries propagated to all sites' => ['none', PropagationMethod::All, 'other site text', ['Other site child'], true],
    'field translated for each site, entries propagated to all sites' => ['site', PropagationMethod::All, null, ['Other site child'], true],
    'field not translated, entries not propagated' => ['none', PropagationMethod::None, 'other site text', [], false],
]);

it('gives an existing content block’s other sites only its shared values', function (string $translationMethod, PropagationMethod $propagationMethod, string $expectedText, array $expectedChildTitles) {
    $fixture = contentBlockPropagationFixture($this->otherSite, $translationMethod, $propagationMethod);
    addContentBlockToEntryType($fixture);
    $entry = saveContentBlockEntry($fixture, Sites::getPrimarySite()->id, text: 'primary text', childTitle: 'Primary child');

    saveContentBlockEntry($fixture, $this->otherSite->id, $entry->id, 'other site text', 'Other site child');

    $primaryBlock = contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id);

    expect($primaryBlock['text'])->toBe($expectedText)
        ->and($primaryBlock['childTitles'])->toBe($expectedChildTitles);
})->with([
    'field translated for each site, entries not propagated' => ['site', PropagationMethod::None, 'primary text', ['Primary child']],
    'field not translated, entries propagated to all sites' => ['none', PropagationMethod::All, 'other site text', ['Other site child']],
    'field translated for each site, entries propagated to all sites' => ['site', PropagationMethod::All, 'primary text', ['Other site child']],
    'field not translated, entries not propagated' => ['none', PropagationMethod::None, 'other site text', ['Primary child']],
]);

it('gives a site an existing entry gains every value of its first content block', function () {
    $fixture = contentBlockPropagationFixture($this->otherSite, 'site', PropagationMethod::None);
    $entry = saveContentBlockEntry($fixture, Sites::getPrimarySite()->id);
    addContentBlockToEntryType($fixture);
    $newSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create(['sectionId' => $fixture->section->id, 'siteId' => $newSite->id]);
    Sections::refreshSections();

    saveContentBlockEntry($fixture, $this->otherSite->id, $entry->id, 'other site text', 'Other site child');

    $otherSiteBlock = contentBlockInSite($fixture, $entry->id, $this->otherSite->id);
    $primaryBlock = contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id);
    $newSiteBlock = contentBlockInSite($fixture, $entry->id, $newSite->id);

    expect($primaryBlock['text'])->toBeNull()
        ->and($primaryBlock['childTitles'])->toBe([])
        ->and($newSiteBlock['blockId'])->toBe($otherSiteBlock['blockId'])
        ->and($newSiteBlock['text'])->toBe('other site text')
        ->and($newSiteBlock['childTitles'])->toBe(['Other site child'])
        ->and($newSiteBlock['childIds'])->not->toBe($otherSiteBlock['childIds']);
});

it('gives an existing entry’s other sites the required values of its first content block when propagating them', function (bool $propagateRequired, ?string $expectedText) {
    $fixture = contentBlockPropagationFixture($this->otherSite, 'site', PropagationMethod::None, required: true);
    $entry = saveContentBlockEntry($fixture, Sites::getPrimarySite()->id);
    addContentBlockToEntryType($fixture);

    saveContentBlockEntry($fixture, $this->otherSite->id, $entry->id, 'other site text', 'Other site child', $propagateRequired);

    expect(contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id)['text'])->toBe($expectedText);
})->with([
    'propagating required values' => [true, 'other site text'],
    'not propagating required values' => [false, null],
]);

it('restores a content block from the remaining site when its entry is deleted for a site it still propagates to', function (string $translationMethod, PropagationMethod $propagationMethod) {
    $fixture = contentBlockPropagationFixture($this->otherSite, $translationMethod, $propagationMethod);
    addContentBlockToEntryType($fixture);
    $fixture->section->update(['enableVersioning' => false]);
    Sections::refreshSections();
    $entry = saveContentBlockEntry($fixture, Sites::getPrimarySite()->id, text: 'primary text', childTitle: 'Primary child');
    saveContentBlockEntry($fixture, $this->otherSite->id, $entry->id, 'other site text', 'Other site child');
    $primaryBlock = contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id);

    Elements::deleteElementForSite(EntryElement::find()->id($entry->id)->siteId($this->otherSite->id)->status(null)->one());

    $otherSiteBlock = contentBlockInSite($fixture, $entry->id, $this->otherSite->id);

    expect(contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id))->toBe($primaryBlock)
        ->and($otherSiteBlock['blockId'])->toBe($primaryBlock['blockId'])
        ->and($otherSiteBlock['text'])->toBe($primaryBlock['text'])
        ->and($otherSiteBlock['childTitles'])->toBe($primaryBlock['childTitles']);
})->with('content block propagation settings');

it('removes a content block from only the site its entry is deleted for', function (string $translationMethod, PropagationMethod $propagationMethod) {
    $fixture = contentBlockPropagationFixture($this->otherSite, $translationMethod, $propagationMethod);
    addContentBlockToEntryType($fixture);
    $fixture->section->update(['enableVersioning' => false]);
    Sections::refreshSections();
    $entry = saveContentBlockEntry($fixture, Sites::getPrimarySite()->id, text: 'primary text', childTitle: 'Primary child');
    saveContentBlockEntry($fixture, $this->otherSite->id, $entry->id, 'other site text', 'Other site child');
    $primaryBlock = contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id);
    $fixture->section->update(['propagationMethod' => PropagationMethod::Custom]);
    Sections::refreshSections();

    Elements::deleteElementForSite(EntryElement::find()->id($entry->id)->siteId($this->otherSite->id)->status(null)->one());

    expect(EntryElement::find()->id($entry->id)->siteId($this->otherSite->id)->status(null)->one())->toBeNull()
        ->and(contentBlockInSite($fixture, $entry->id, Sites::getPrimarySite()->id))->toBe($primaryBlock)
        ->and(ContentBlockElement::find()->id($primaryBlock['blockId'])->site('*')->status(null)->pluck('elements_sites.siteId')->all())
        ->toBe([Sites::getPrimarySite()->id]);
})->with('content block propagation settings');

dataset('content block propagation settings', [
    'field translated for each site, entries not propagated' => ['site', PropagationMethod::None],
    'field not translated, entries propagated to all sites' => ['none', PropagationMethod::All],
    'field translated for each site, entries propagated to all sites' => ['site', PropagationMethod::All],
    'field not translated, entries not propagated' => ['none', PropagationMethod::None],
]);
