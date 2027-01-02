<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Elements\ContentBlock as ContentBlockElement;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

function createContentBlockSection(): array
{
    $innerField = Field::factory()->create(['handle' => 'blockText', 'type' => PlainText::class]);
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
    Fields::refreshFields();
    $entryType = EntryType::factory()->withField($contentBlockField)->create();
    $section = Section::factory()->withEntryTypes($entryType)->create(['type' => SectionType::Channel]);

    return [$section, $entryType, $contentBlockField];
}

function createContentBlockEntry(Section $section, EntryType $entryType, string $text): EntryElement
{
    $entry = Entry::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $entry->setFieldValue('testBlock', ['fields' => ['blockText' => $text]]);
    Elements::saveElement($entry);

    return $entry;
}

it('loads the content block for a clone of an entry from a multi-result query', function () {
    [$section, $entryType] = createContentBlockSection();
    $entryIds = array_map(
        fn (string $text): ?int => createContentBlockEntry($section, $entryType, $text)->id,
        ['first', 'second'],
    );

    [$entry] = EntryElement::find()->id($entryIds)->fixedOrder()->status(null)->all();
    $clone = clone $entry;

    $contentBlock = $clone->getFieldValue('testBlock');

    expect($contentBlock->id)->not->toBeNull()
        ->and($contentBlock->getFieldValue('blockText'))->toBe('first');
});

it('loads the content block for a revision queried on its own', function () {
    [$section, $entryType] = createContentBlockSection();
    $entry = createContentBlockEntry($section, $entryType, 'first');
    $revisionId = app(Revisions::class)->createRevision($entry, force: true);
    $entry->setFieldValue('testBlock', ['fields' => ['blockText' => 'second']]);
    expect(Elements::saveElement($entry))->toBeTrue();

    $revision = EntryElement::find()->id($revisionId)->revisions()->status(null)->one();
    $contentBlock = $revision->getFieldValue('testBlock');

    expect($contentBlock->id)->not->toBeNull()
        ->and($contentBlock->getIsRevision())->toBeTrue()
        ->and($contentBlock->getFieldValue('blockText'))->toBe('first');
});

it('preserves content blocks when resaving entries with their revisions', function () {
    [$section, $entryType] = createContentBlockSection();
    $expected = [];
    foreach (['first', 'second'] as $text) {
        $entry = createContentBlockEntry($section, $entryType, $text);
        $revisionId = app(Revisions::class)->createRevision($entry, force: true);
        $block = EntryElement::find()->id($revisionId)->revisions()->status(null)->one()->testBlock;
        expect($block->blockText)->toBe($text);
        $expected[$revisionId] = [$block->id, $text];
    }

    new ResaveElements(EntryElement::class, [
        'sectionId' => $section->id,
        'status' => null,
        'revisions' => null,
    ])->handle();

    foreach ($expected as $revisionId => [$blockId, $text]) {
        $block = EntryElement::find()->id($revisionId)->revisions()->status(null)->one()->testBlock;
        expect($block->id)->toBe($blockId)
            ->and($block->blockText)->toBe($text);
    }
});

it('lazy-loads content blocks for a query result without querying their owners', function () {
    [$section, $entryType] = createContentBlockSection();
    $entryIds = array_map(
        fn (string $text): ?int => createContentBlockEntry($section, $entryType, $text)->id,
        ['first', 'second', 'third'],
    );

    $entries = EntryElement::find()->id($entryIds)->fixedOrder()->status(null)->all();

    $entryQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$entryQueries) {
        if (preg_match('/from ["`]?(\w+_)?entries["`]?/i', $query->sql)) {
            $entryQueries++;
        }
    });

    foreach ($entries as $i => $entry) {
        $contentBlock = $entry->getFieldValue('testBlock');

        expect($contentBlock->getFieldValue('blockText'))->toBe(['first', 'second', 'third'][$i])
            ->and($contentBlock->getOwner())->toBe($entry)
            ->and($contentBlock->getPrimaryOwner())->toBe($entry);
    }

    expect($entryQueries)->toBe(0);
});

it('gives content blocks queried for several sites the owner from their own site', function () {
    $otherSite = Site::factory()->create();
    [$section, $entryType, $contentBlockField] = createContentBlockSection();
    SectionSiteSettings::factory()->create(['sectionId' => $section->id, 'siteId' => $otherSite->id]);
    $entry = createContentBlockEntry($section, $entryType, 'text');

    $owners = [
        EntryElement::find()->id($entry->id)->siteId(Sites::getPrimarySite()->id)->status(null)->one(),
        EntryElement::find()->id($entry->id)->siteId($otherSite->id)->status(null)->one(),
    ];

    $contentBlocks = ContentBlockElement::find()
        ->fieldId($contentBlockField->id)
        ->owner($owners)
        ->all();

    expect($contentBlocks)->toHaveCount(2);
    foreach ($contentBlocks as $contentBlock) {
        expect($contentBlock->getOwner())->toBe(collect($owners)->firstWhere('siteId', $contentBlock->siteId));
    }
});

/**
 * Creates entries `a` and `b` in two sites and entry `c` in the primary site only, with a translatable Content Block
 * field whose text names the entry and site, such as “a, second site”.
 *
 * @return array{ids: array<string, int>, secondSite: Site, field: Field}
 */
function createMultiSiteContentBlockEntries(): array
{
    [$section, $entryType, $contentBlockField] = createContentBlockSection();
    Field::where('handle', 'blockText')->update(['translationMethod' => TranslationMethod::Site->value]);
    Fields::refreshFields();
    app(EntryTypes::class)->refreshEntryTypes();

    $ids = ['c' => createContentBlockEntry($section, $entryType, 'c, first site')->id];

    $secondSite = Site::factory()->create();
    SectionSiteSettings::factory()->create(['sectionId' => $section->id, 'siteId' => $secondSite->id]);
    Sections::refreshSections();

    foreach (['a', 'b'] as $name) {
        $ids[$name] = createContentBlockEntry($section, $entryType, "$name, first site")->id;

        $block = ContentBlockElement::find()
            ->fieldId($contentBlockField->id)
            ->ownerId($ids[$name])
            ->siteId($secondSite->id)
            ->status(null)
            ->one();
        $block->setFieldValue('blockText', "$name, second site");
        expect(Elements::saveElement($block))->toBeTrue();
    }

    return ['ids' => $ids, 'secondSite' => $secondSite, 'field' => $contentBlockField];
}

/**
 * Switches between a site request, where element queries eager-load automatically, and a control panel request.
 */
function setContentBlockRequestContext(string $context): void
{
    request()->attributes->set('isCpRequest', $context === 'control panel');
    TemplateMode::set($context === 'control panel' ? TemplateMode::Cp : TemplateMode::Site);
}

it('loads the content block of each owner’s own site', function (string $context, Closure $owners, array $expected) {
    ['ids' => $ids, 'secondSite' => $secondSite] = createMultiSiteContentBlockEntries();
    setContentBlockRequestContext($context);

    $texts = $owners(EntryElement::find()->status(null)->orderBy(['elements_sites.siteId' => SORT_ASC, 'elements.id' => SORT_ASC]), $ids, $secondSite)
        ->collect()
        ->map(fn (EntryElement $owner) => $owner->getFieldValue('testBlock')->getFieldValue('blockText'))
        ->all();

    expect($texts)->toBe($expected);
})->with(['site request', 'control panel'])->with([
    'one owner in every site' => [
        fn ($query, $ids) => $query->id($ids['a'])->site('*'),
        ['a, first site', 'a, second site'],
    ],
    'several owners in every site' => [
        fn ($query, $ids) => $query->id([$ids['a'], $ids['b']])->site('*'),
        ['a, first site', 'b, first site', 'a, second site', 'b, second site'],
    ],
    'several owners in one site and one in another' => [
        fn ($query, $ids) => $query->id([$ids['c'], $ids['a']])->site('*'),
        ['c, first site', 'a, first site', 'a, second site'],
    ],
    'several owners in a non-primary site' => [
        fn ($query, $ids, $secondSite) => $query->id([$ids['a'], $ids['b']])->siteId($secondSite->id),
        ['a, second site', 'b, second site'],
    ],
    'one owner in a non-primary site' => [
        fn ($query, $ids, $secondSite) => $query->id($ids['a'])->siteId($secondSite->id),
        ['a, second site'],
    ],
]);

it('loads the content blocks of owners queried in several sites with one query per site', function () {
    ['ids' => $ids] = createMultiSiteContentBlockEntries();
    setContentBlockRequestContext('site request');

    $owners = EntryElement::find()->id([$ids['a'], $ids['b']])->site('*')->status(null)->all();

    $contentBlockQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$contentBlockQueries) {
        if (preg_match('/from ["`]?(\w+_)?contentblocks["`]?/i', $query->sql)) {
            $contentBlockQueries++;
        }
    });

    foreach ($owners as $owner) {
        $owner->getFieldValue('testBlock')->getFieldValue('blockText');
    }

    expect($contentBlockQueries)->toBe(2);
});

it('keeps each site’s content block when saving an owner queried in several sites', function (string $context) {
    ['ids' => $ids, 'secondSite' => $secondSite, 'field' => $field] = createMultiSiteContentBlockEntries();
    $blockIds = fn () => ContentBlockElement::find()->fieldId($field->id)->ownerId($ids['a'])->site('*')->status(null)->orderBy('elements_sites.siteId')->ids();
    $originalBlockIds = $blockIds();
    setContentBlockRequestContext($context);

    $owners = EntryElement::find()->id([$ids['a'], $ids['b']])->site('*')->status(null)->all();
    $owner = collect($owners)->first(fn (EntryElement $owner): bool => $owner->id === $ids['a'] && $owner->siteId === $secondSite->id);
    $owner->title = 'Renamed';
    expect(Elements::saveElement($owner))->toBeTrue();

    setContentBlockRequestContext('control panel');
    $texts = EntryElement::find()->id($ids['a'])->site('*')->status(null)->orderBy('elements_sites.siteId')->collect()
        ->map(fn (EntryElement $entry) => $entry->getFieldValue('testBlock')->getFieldValue('blockText'))
        ->all();

    expect($texts)->toBe(['a, first site', 'a, second site'])
        ->and($blockIds())->toBe($originalBlockIds);
})->with(['site request', 'control panel']);

it('matches empty and non-empty content blocks with empty params', function () {
    [$section, $entryType] = createContentBlockSection();
    $filledId = createContentBlockEntry($section, $entryType, 'filled')->id;
    $emptyId = createContentBlockEntry($section, $entryType, '')->id;

    $ids = fn (mixed $value) => EntryElement::find()->id([$filledId, $emptyId])->testBlock($value)->ids();

    expect($ids(':notempty:'))->toBe([$filledId])
        ->and($ids([':notempty:']))->toBe([$filledId])
        ->and($ids('not :empty:'))->toBe([$filledId])
        ->and($ids(':empty:'))->toBe([$emptyId])
        ->and($ids([':empty:']))->toBe([$emptyId]);
});

it('ignores unpublished drafts of content blocks for empty params', function () {
    [$section, $entryType] = createContentBlockSection();
    $entry = createContentBlockEntry($section, $entryType, '');

    $draft = app(Drafts::class)->createDraft($entry->getFieldValue('testBlock'), 1);
    $draft->setFieldValue('blockText', 'Draft text');
    expect(Elements::saveElement($draft))->toBeTrue();

    $ids = fn (mixed $value) => EntryElement::find()->id($entry->id)->testBlock($value)->ids();

    expect($ids(':notempty:'))->toBe([])
        ->and($ids(':empty:'))->toBe([$entry->id]);
});

it('counts trashed content blocks that revisions still read for empty params', function () {
    [$section, $entryType] = createContentBlockSection();
    $entry = createContentBlockEntry($section, $entryType, 'Text');

    $revisionId = app(Revisions::class)->createRevision($entry);
    $revision = fn (): ElementInterface|array|null => EntryElement::find()->id($revisionId)->revisions()->one();
    DB::table(Table::ELEMENTS)
        ->where('id', $revision()->getFieldValue('testBlock')->id)
        ->update(['dateDeleted' => now()]);

    expect($revision()->getFieldValue('testBlock')->getFieldValue('blockText'))->toBe('Text');

    $ids = fn (mixed $value) => EntryElement::find()->id($revisionId)->revisions()->testBlock($value)->ids();

    expect($ids(':notempty:'))->toBe([$revisionId])
        ->and($ids(':empty:'))->toBe([]);
});
