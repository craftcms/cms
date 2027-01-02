<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Events\ElementRestored;
use CraftCms\Cms\Element\Events\ElementRestoring;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\Models\Draft;
use CraftCms\Cms\Element\Models\Element as ElementModel;
use CraftCms\Cms\Element\Models\Revision;
use CraftCms\Cms\Element\Operations\ElementDeletions;
use CraftCms\Cms\Element\Operations\ElementWrites;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Search\Search;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('restores a trashed entry and updates restore side effects', function (): void {
    Event::fake([ElementRestoring::class, ElementRestored::class]);

    $entry = Entry::factory()->createElement();
    app(Elements::class)->deleteElement($entry);
    $entry = EntryElement::find()->id($entry->id)->trashed()->one();
    $entry->deletedWithOwner = true;
    $entry->trashed = true;

    DB::table(Table::ELEMENTS)->where('id', $entry->id)->update([
        'deletedWithOwner' => true,
    ]);

    $deletions = app(ElementDeletions::class);

    expect($deletions->restoreElements([$entry]))->toBeTrue();

    $elementRecord = ElementModel::withTrashed()->findOrFail($entry->id);

    expect($elementRecord->dateDeleted)->toBeNull()
        ->and($elementRecord->deletedWithOwner)->toBeNull()
        ->and($entry->trashed)->toBeFalse()
        ->and($entry->dateDeleted)->toBeNull()
        ->and($entry->deletedWithOwner)->toBeNull();

    Event::assertDispatched(fn (ElementRestoring $event) => $event->element->id === $entry->id);
    Event::assertDispatched(fn (ElementRestored $event) => $event->element->id === $entry->id);
});

it('reads fresh cached queries from ElementRestored listeners', function (): void {
    $entry = Entry::factory()->createElement();
    app(Elements::class)->deleteElement($entry);

    expect(EntryElement::find()->id($entry->id)->cache()->exists())->toBeFalse();

    $existsInListener = [];
    Event::listen(function (ElementRestored $event) use ($entry, &$existsInListener): void {
        if ($event->element->id === $entry->id) {
            $existsInListener[] = EntryElement::find()->id($entry->id)->cache()->exists();
        }
    });

    $trashedEntry = EntryElement::find()->id($entry->id)->trashed()->one();

    expect(app(ElementDeletions::class)->restoreElements([$trashedEntry]))->toBeTrue()
        ->and($existsInListener)->toBe([true])
        ->and(EntryElement::find()->id($entry->id)->cache()->exists())->toBeTrue();
});

it('bypasses a restored element’s caches until an enclosing transaction rolls back, without caching the restore', function (): void {
    $entry = Entry::factory()->createElement();
    app(Elements::class)->deleteElement($entry);
    $cachedExists = fn (): bool => EntryElement::find()->id($entry->id)->cache()->exists();

    expect($cachedExists())->toBeFalse();

    DB::beginTransaction();
    $trashedEntry = EntryElement::find()->id($entry->id)->trashed()->one();

    expect(app(ElementDeletions::class)->restoreElements([$trashedEntry]))->toBeTrue()
        ->and($cachedExists())->toBeTrue();

    DB::rollBack();

    expect($cachedExists())->toBeFalse();
});

it('indexes the nested entries an owner restores with it, including ones restored in the same batch', function (): void {
    $leafType = EntryType::factory()->create(['hasTitleField' => true]);
    $innerField = Field::factory()->create([
        'handle' => 'inner',
        'type' => Matrix::class,
        'searchable' => true,
        'settings' => ['entryTypes' => [$leafType->id]],
    ]);
    $blockType = EntryType::factory()->withField($innerField)->create(['hasTitleField' => true]);
    $outerField = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'searchable' => true,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $owner = Entry::factory()->withFieldLayout(FieldLayout::factory()->forField($outerField))->createElement();
    $owner->setFieldValueFromRequest('blocks', [
        'entries' => [
            'new1' => [
                'type' => $blockType->handle,
                'title' => 'Alpha',
                'fields' => [
                    'inner' => [
                        'entries' => ['new1' => ['type' => $leafType->handle, 'title' => 'Bravo']],
                        'sortOrder' => ['new1'],
                    ],
                ],
            ],
        ],
        'sortOrder' => ['new1'],
    ]);

    expect(app(Elements::class)->saveElement($owner))->toBeTrue();

    $blockId = $owner->getFieldValue('blocks')->status(null)->ids()[0];

    expect(app(Elements::class)->deleteElement($owner))->toBeTrue();

    DB::table(Table::SEARCHINDEX)->where('elementId', $owner->id)->delete();

    expect(app(Elements::class)->restoreElements([
        EntryElement::find()->id($owner->id)->trashed()->with(['blocks'])->one(),
        EntryElement::find()->id($blockId)->status(null)->trashed()->one(),
    ]))->toBeTrue()
        ->and(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $owner->id)
            ->where('fieldId', $outerField->id)
            ->value('keywords'))->toBe(' alpha bravo ');
});

it('keeps an owner in the trash when its nested entries can’t be restored with it', function (): void {
    $blockType = EntryType::factory()->create(['hasTitleField' => true]);
    $field = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => [
            'entryTypes' => [$blockType->id],
            'siteSettings' => [Sites::getPrimarySite()->uid => ['uriFormat' => '{owner.title}/{id}']],
        ],
    ]);
    $owner = Entry::factory()->withFieldLayout(FieldLayout::factory()->forField($field))->createElement(['title' => 'Light']);
    $owner->setFieldValueFromRequest('blocks', [
        'entries' => ['new1' => ['type' => $blockType->handle, 'title' => 'Alpha']],
        'sortOrder' => ['new1'],
    ]);

    expect(app(Elements::class)->saveElement($owner))->toBeTrue();

    $blockId = $owner->getFieldValue('blocks')->status(null)->ids()[0];

    expect(app(Elements::class)->deleteElement($owner))->toBeTrue();

    // A URI can't contain spaces, so the block fails essential validation once it takes the owner's new title.
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $owner->id)->update(['title' => 'Invalid owner']);

    expect(fn () => app(Elements::class)->restoreElements([EntryElement::find()->id($owner->id)->trashed()->one()]))
        ->toThrow(RuntimeException::class, "Unable to restore the nested elements of element {$owner->id}")
        ->and(ElementModel::withTrashed()->findOrFail($owner->id)->dateDeleted)->not->toBeNull()
        ->and(ElementModel::withTrashed()->findOrFail($blockId)->dateDeleted)->not->toBeNull();
});

it('indexes the content blocks owners restore with them', function (int $ownerCount): void {
    ['owner' => $owner, 'field' => $blockField] = createContentBlockOwner('Alpha');
    $ownerIds = [$owner->id];

    for ($i = 1; $i < $ownerCount; $i++) {
        $ownerIds[] = app(Elements::class)->duplicateElement($owner)->id;
    }

    foreach (EntryElement::find()->id($ownerIds)->all() as $element) {
        expect(app(Elements::class)->deleteElement($element))->toBeTrue();
    }

    DB::table(Table::SEARCHINDEX)->whereIn('elementId', $ownerIds)->delete();

    foreach (EntryElement::find()->id($ownerIds)->trashed()->all() as $element) {
        expect(app(Elements::class)->restoreElement($element))->toBeTrue();
    }

    expect(contentBlockKeywords($ownerIds, $blockField->id))->toBe(array_fill(0, $ownerCount, ' alpha '));
})->with([
    'one owner' => 1,
    'owners restored from one query' => 2,
]);

it('indexes the content block an owner restores alongside live owners', function (): void {
    ['owner' => $owner, 'field' => $blockField] = createContentBlockOwner('Alpha');
    $liveOwner = app(Elements::class)->duplicateElement($owner);

    expect(app(Elements::class)->deleteElement($owner))->toBeTrue();

    DB::table(Table::SEARCHINDEX)->where('elementId', $owner->id)->delete();

    $owners = EntryElement::find()->id([$liveOwner->id, $owner->id])->trashed(null)->orderBy('elements.id desc')->all();
    $owners[0]->getFieldValue('block');

    expect($owners[1]->id)->toBe($owner->id)
        ->and(app(Elements::class)->restoreElement($owners[1]))->toBeTrue()
        ->and(contentBlockKeywords([$owner->id], $blockField->id))->toBe([' alpha ']);
});

it('doesn’t index a content block that was trashed before its owner', function (): void {
    ['owner' => $owner, 'field' => $blockField] = createContentBlockOwner('Alpha');

    expect(app(Elements::class)->deleteElement($owner->getFieldValue('block')))->toBeTrue();

    $owner = EntryElement::find()->id($owner->id)->one();
    $owner->setFieldValueFromRequest('block', ['fields' => ['blockText' => 'Bravo']]);

    expect(app(Elements::class)->saveElement($owner))->toBeTrue()
        ->and(app(Elements::class)->deleteElement($owner))->toBeTrue();

    DB::table(Table::SEARCHINDEX)->where('elementId', $owner->id)->delete();

    expect(app(Elements::class)->restoreElement($owner))->toBeTrue()
        ->and(contentBlockKeywords([$owner->id], $blockField->id))->toBe([' bravo ']);
});

it('indexes the content block each site restores', function (bool $archived): void {
    $innerField = Field::factory()->create(['handle' => 'blockText', 'type' => PlainText::class, 'searchable' => true, 'translationMethod' => 'site']);
    Fields::refreshFields();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create();
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create(['sectionId' => $section->id, 'siteId' => $secondSite->id, 'hasUrls' => false]);
    Sections::refreshSections();

    $result = Entry::factory()->forSection($section)->forEntryType($entryType)->withField('block', ContentBlock::class, [
        'fieldLayouts' => [
            Str::uuid()->toString() => [
                'tabs' => [[
                    'name' => 'Content',
                    'elements' => [['uid' => Str::uuid()->toString(), 'type' => CustomField::class, 'fieldUid' => $innerField->uid]],
                ]],
            ],
        ],
    ], value: ['fields' => ['blockText' => 'Alpha']])->createElementWithFields();
    $blockField = $result->field('block');
    $blockField->update(['searchable' => true]);
    Fields::invalidateCaches();
    Fields::refreshFields();

    $siteOwner = EntryElement::find()->id($result->element->id)->siteId($secondSite->id)->status(null)->one();
    $siteOwner->setFieldValueFromRequest('block', ['fields' => ['blockText' => 'Bravo']]);

    expect(app(Elements::class)->saveElement($siteOwner))->toBeTrue();

    DB::table(Table::ELEMENTS)->where('id', $result->element->id)->update(['archived' => $archived]);

    expect(app(Elements::class)->deleteElement(EntryElement::find()->id($result->element->id)->archived($archived)->one()))->toBeTrue();

    DB::table(Table::SEARCHINDEX)->where('elementId', $result->element->id)->delete();

    expect(app(Elements::class)->restoreElement(EntryElement::find()->id($result->element->id)->archived($archived)->trashed()->one()))->toBeTrue()
        ->and(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $result->element->id)
            ->where('fieldId', $blockField->id)
            ->orderBy('siteId')
            ->pluck('keywords', 'siteId')
            ->all())->toBe([
                $result->element->siteId => ' alpha ',
                $secondSite->id => ' bravo ',
            ]);
})->with([
    'live owner' => false,
    'archived owner' => true,
]);

it('restores each site’s nested entries when a Matrix field keeps them per site', function (bool $archived): void {
    $blockType = EntryType::factory()->create(['hasTitleField' => true]);
    $field = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id], 'propagationMethod' => 'none'],
    ]);
    Fields::refreshFields();
    $section = Section::factory()->withEntryTypes($blockType)->create();
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create(['sectionId' => $section->id, 'siteId' => $secondSite->id, 'hasUrls' => false]);
    Sections::refreshSections();

    $owner = Entry::factory()
        ->forSection($section)
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->createElement();
    $titlesBySite = [$owner->siteId => 'Alpha', $secondSite->id => 'Bravo'];

    foreach ($titlesBySite as $siteId => $title) {
        $siteOwner = EntryElement::find()->id($owner->id)->siteId($siteId)->status(null)->one();
        $siteOwner->setFieldValueFromRequest('blocks', [
            'entries' => ['new1' => ['type' => $blockType->handle, 'title' => $title]],
            'sortOrder' => ['new1'],
        ]);

        expect(app(Elements::class)->saveElement($siteOwner))->toBeTrue();
    }

    DB::table(Table::ELEMENTS)->where('id', $owner->id)->update(['archived' => $archived]);

    expect(app(Elements::class)->deleteElement(EntryElement::find()->id($owner->id)->status(null)->archived($archived)->one()))->toBeTrue()
        ->and(app(Elements::class)->restoreElement(EntryElement::find()->id($owner->id)->siteId($secondSite->id)->status(null)->archived($archived)->trashed()->one()))->toBeTrue();

    foreach ($titlesBySite as $siteId => $title) {
        expect(EntryElement::find()->id($owner->id)->siteId($siteId)->status(null)->archived($archived)->one()
            ->getFieldValue('blocks')->status(null)->pluck('title')->all())->toBe([$title]);
    }
})->with([
    'live owner' => false,
    'archived owner' => true,
]);

it('indexes a restored element rather than its placeholder', function (): void {
    ['owner' => $owner, 'field' => $blockField] = createContentBlockOwner('Alpha');
    $draft = app(Drafts::class)->createDraft($owner, 1);

    expect(app(Elements::class)->deleteElement($owner))->toBeTrue();

    DB::table(Table::SEARCHINDEX)->where('elementId', $owner->id)->delete();
    $trashedOwner = EntryElement::find()->id($owner->id)->trashed()->one();
    app(Elements::class)->setPlaceholderElement(EntryElement::find()->id($draft->id)->drafts()->status(null)->trashed(null)->one());

    expect(app(Elements::class)->restoreElement($trashedOwner))->toBeTrue()
        ->and(contentBlockKeywords([$owner->id], $blockField->id))->toBe([' alpha ']);
});

it('returns false when an element vetoes restore in beforeRestore', function (): void {
    $action = restoreElementsService();
    $element = new TestRestoreElement(beforeRestoreResult: false);

    expect($action->restoreElements([$element]))->toBeFalse()
        ->and($element->afterRestoreCalls)->toBe(0);
});

it('returns false and rolls back when essential validation fails on the primary element', function (): void {
    $elementRecord = ElementModel::factory()->create([
        'type' => TestRestoreElement::class,
        'dateDeleted' => now(),
        'deletedWithOwner' => true,
    ]);

    $action = restoreElementsService();
    $element = new TestRestoreElement(validateResult: false);
    $element->id = $elementRecord->id;
    $element->siteId = 1;

    expect($action->restoreElements([$element]))->toBeFalse();

    expect(ElementModel::withTrashed()->findOrFail($elementRecord->id)->dateDeleted)->not->toBeNull();
});

it('throws when an element has no supported sites', function (): void {
    $action = restoreElementsService();
    $element = new TestRestoreElement(supportedSites: []);

    $action->restoreElements([$element]);
})->throws(UnsupportedSiteException::class, 'has no supported sites');

it('throws when an element is restored in an unsupported site', function (): void {
    $action = restoreElementsService();
    $site = Site::factory()->create(['handle' => 'unsupported-site']);
    $element = new TestRestoreElement(supportedSites: [['siteId' => $site->id]]);

    $action->restoreElements([$element]);
})->throws(UnsupportedSiteException::class, 'unsupported site');

it('throws and rolls back when another supported site fails essential validation', function (): void {
    $otherSite = Site::factory()->create(['handle' => 'rollback-site']);

    $elementRecord = ElementModel::factory()->create([
        'type' => TestRestoreElement::class,
        'dateDeleted' => now(),
    ]);

    $siteElement = new TestRestoreElement(validateResult: false);
    $siteElement->id = $elementRecord->id;
    $siteElement->siteId = $otherSite->id;

    $query = Mockery::mock(ElementQueryInterface::class);
    $query->shouldReceive('siteId')->once()->andReturnSelf();
    $query->shouldReceive('status')->once()->andReturnSelf();
    $query->shouldReceive('archived')->once()->andReturnSelf();
    $query->shouldReceive('trashed')->once()->andReturnSelf();
    $query->shouldReceive('ignorePlaceholders')->once()->andReturnSelf();
    $query->shouldReceive('all')->once()->andReturn([$siteElement]);

    $action = restoreElementsService();
    $element = new TestRestoreElement(localizedQuery: $query, supportedSites: [
        ['siteId' => 1],
        ['siteId' => $otherSite->id],
    ]);
    $element->id = $elementRecord->id;
    $element->siteId = 1;

    expect(fn () => $action->restoreElements([$element]))->toThrow(Exception::class, "Element {$element->id} doesn't pass essential validation for site {$otherSite->id}.");

    expect(ElementModel::withTrashed()->findOrFail($elementRecord->id)->dateDeleted)->not->toBeNull();
});

it('stores the unique URIs an element gets in each site when it’s restored', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'a/{slug}',
        $otherSiteId => 'b/{slug}',
    ]);
    $trashed = saveEntryWithSlug($section, $entryType, 'page', [$primarySiteId, $otherSiteId]);
    app(Elements::class)->deleteElement($trashed);
    $replacement = saveEntryWithSlug($section, $entryType, 'page', [$primarySiteId, $otherSiteId]);

    expect(app(Elements::class)->restoreElement(EntryElement::find()->id($trashed->id)->trashed()->one()))->toBeTrue()
        ->and(elementUri($trashed->id, $primarySiteId))->toBe('a/page-2')
        ->and(elementUri($trashed->id, $otherSiteId))->toBe('b/page-2')
        ->and(elementUri($replacement->id, $primarySiteId))->toBe('a/page')
        ->and(elementUri($replacement->id, $otherSiteId))->toBe('b/page');
});

it('builds a restored structure entry’s URIs from the parent it’s restored under', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $primarySiteId => "{parent.uri ?? 'pages'}/{slug}",
        $otherSiteId => "{parent.uri ?? 'pages'}/{slug}",
    ]);
    $siteIds = [$primarySiteId, $otherSiteId];
    $parent = saveEntryWithSlug($section, $entryType, 'parent', $siteIds);
    $child = saveEntryWithSlug($section, $entryType, 'child', $siteIds, $parent->id);
    // A root entry takes the URI the child would have at the root
    saveEntryWithSlug($section, $entryType, 'child', $siteIds);
    app(Elements::class)->deleteElement($child);

    expect(app(Elements::class)->restoreElement(EntryElement::find()->id($child->id)->trashed()->one()))->toBeTrue()
        ->and(elementUri($child->id, $primarySiteId))->toBe('pages/parent/child')
        ->and(elementUri($child->id, $otherSiteId))->toBe('pages/parent/child');
});

it('keeps the slugs of structure entries restored with their structure nodes', function (): void {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [$siteId => "{parent.uri ?? 'pages'}/{slug}"]);
    $about = saveEntryWithSlug($section, $entryType, 'about', [$siteId]);
    $nested = saveEntryWithSlug($section, $entryType, 'contact', [$siteId], $about->id);
    $root = saveEntryWithSlug($section, $entryType, 'contact', [$siteId]);
    // Entries deleted along with their section keep their structure nodes
    DB::table(Table::ELEMENTS)->whereIn('id', [$about->id, $nested->id, $root->id])->update(['dateDeleted' => now()]);

    expect(app(Elements::class)->restoreElements(EntryElement::find()->id([$nested->id, $root->id, $about->id])->fixedOrder()->trashed()->all()))->toBeTrue()
        ->and(elementUri($nested->id, $siteId))->toBe('pages/about/contact')
        ->and(elementUri($root->id, $siteId))->toBe('pages/contact');
});

it('updates descendants restored before their parent', function (): void {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [$siteId => "{parent.uri ?? 'pages'}/{slug}"]);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteId]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteId], $parent->id);
    // Entries deleted along with their section keep their structure nodes
    DB::table(Table::ELEMENTS)->whereIn('id', [$parent->id, $child->id])->update(['dateDeleted' => now()]);
    DB::table(Table::SECTIONS_SITES)->where('sectionId', $section->id)->update(['uriFormat' => "{parent.uri ?? 'docs'}/{slug}"]);
    Sections::refreshSections();

    expect(app(Elements::class)->restoreElements(EntryElement::find()->id([$child->id, $parent->id])->fixedOrder()->trashed()->all()))->toBeTrue()
        ->and(elementUri($parent->id, $siteId))->toBe('docs/parent')
        ->and(elementUri($child->id, $siteId))->toBe('docs/parent/child');
});

it('keeps an element in the trash when it can’t get a unique URI where it’s restored', function (): void {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [$siteId => "{parent.uri ?? 'pages'}/{title|lower}"]);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteId]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteId], $parent->id);
    app(Elements::class)->deleteElement($child);
    // A sibling takes the child’s URI under the parent, though the child’s URI would be free at the root
    $sibling = saveEntryWithSlug($section, $entryType, 'child', [$siteId], $parent->id);

    expect(app(Elements::class)->restoreElement(EntryElement::find()->id($child->id)->trashed()->one()))->toBeFalse()
        ->and(EntryElement::find()->id($child->id)->trashed()->exists())->toBeTrue()
        ->and(elementUri($sibling->id, $siteId))->toBe('pages/parent/child');
});

it('builds a restored entry’s URI from where it’s placed when its parent is disabled', function (): void {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [$siteId => "{parent.uri ?? 'pages'}/{slug}"]);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteId]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteId], $parent->id);
    app(Elements::class)->deleteElement($child);
    // A sibling takes the child’s URI under the parent, which is then disabled
    saveEntryWithSlug($section, $entryType, 'child', [$siteId], $parent->id);
    DB::table(Table::ELEMENTS)->where('id', $parent->id)->update(['enabled' => false]);

    // The child is restored at the root, where its URI is free
    expect(app(Elements::class)->restoreElement(EntryElement::find()->id($child->id)->trashed()->one()))->toBeTrue()
        ->and(elementUri($child->id, $siteId))->toBe('pages/child');
});

it('restores drafts and revisions, reindexes supported sites, and invalidates caches for each element', function (): void {
    Event::fake([ElementRestoring::class, ElementRestored::class]);

    $otherSite = Site::factory()->create(['handle' => 'localized-site']);

    $elementRecord = ElementModel::factory()->create([
        'type' => TestRestoreElement::class,
        'dateDeleted' => now(),
    ]);

    $draft = Draft::factory()->create([
        'canonicalId' => $elementRecord->id,
        'provisional' => false,
        'trackChanges' => true,
    ]);

    $revision = Revision::create([
        'canonicalId' => $elementRecord->id,
        'creatorId' => 1,
        'num' => 1,
        'notes' => null,
    ]);

    $draftElement = ElementModel::factory()->create([
        'type' => TestRestoreElement::class,
        'draftId' => $draft->id,
        'dateDeleted' => now(),
    ]);

    $revisionElement = ElementModel::factory()->create([
        'type' => TestRestoreElement::class,
        'revisionId' => $revision->id,
        'dateDeleted' => now(),
    ]);

    $siteElement = new TestRestoreElement;
    $siteElement->id = $elementRecord->id;
    $siteElement->siteId = $otherSite->id;

    $query = Mockery::mock(ElementQueryInterface::class);
    $query->shouldReceive('siteId')->once()->andReturnSelf();
    $query->shouldReceive('status')->once()->andReturnSelf();
    $query->shouldReceive('archived')->once()->andReturnSelf();
    $query->shouldReceive('trashed')->once()->andReturnSelf();
    $query->shouldReceive('ignorePlaceholders')->once()->andReturnSelf();
    $query->shouldReceive('all')->once()->andReturn([$siteElement]);

    $indexed = [];
    $invalidated = [];

    $search = Mockery::mock(Search::class);
    $search->shouldReceive('indexElementAttributes')
        ->twice()
        ->andReturnUsing(function (ElementInterface $element, ?array $fieldHandles = null) use (&$indexed): bool {
            $indexed[] = [$element->id, $element->siteId];

            return true;
        });

    $elementCaches = Mockery::mock(ElementCaches::class)->makePartial();
    $elementCaches->shouldReceive('invalidateForElementAfterCommit')
        ->once()
        ->andReturnUsing(function (ElementInterface $element) use (&$invalidated): void {
            $invalidated[] = [$element->id, $element->siteId];
        });

    $deletions = app(ElementDeletions::class, [
        'elements' => Mockery::mock(Elements::class),
        'elementWrites' => Mockery::mock(ElementWrites::class),
        'elementCaches' => $elementCaches,
        'search' => $search,
    ]);

    $element = new TestRestoreElement(localizedQuery: $query, supportedSites: [
        ['siteId' => 1],
        ['siteId' => $otherSite->id],
    ]);
    $element->id = $elementRecord->id;
    $element->siteId = 1;
    $element->trashed = true;

    expect($deletions->restoreElements([$element]))->toBeTrue();

    expect(ElementModel::withTrashed()->findOrFail($draftElement->id)->dateDeleted)->toBeNull()
        ->and(ElementModel::withTrashed()->findOrFail($revisionElement->id)->dateDeleted)->toBeNull()
        ->and($indexed)->toBe([
            [$element->id, 1],
            [$siteElement->id, $otherSite->id],
        ])
        ->and($invalidated)->toBe([
            [$element->id, 1],
        ])
        ->and($element->afterRestoreCalls)->toBe(1);
});

/**
 * @return array{owner: EntryElement, field: Field}
 */
function createContentBlockOwner(string $text): array
{
    $innerField = Field::factory()->create(['handle' => 'blockText', 'type' => PlainText::class, 'searchable' => true]);
    Fields::refreshFields();
    $result = Entry::factory()->withField('block', ContentBlock::class, [
        'fieldLayouts' => [
            Str::uuid()->toString() => [
                'tabs' => [[
                    'name' => 'Content',
                    'elements' => [['uid' => Str::uuid()->toString(), 'type' => CustomField::class, 'fieldUid' => $innerField->uid]],
                ]],
            ],
        ],
    ], value: ['fields' => ['blockText' => $text]])->createElementWithFields();
    $blockField = $result->field('block');
    $blockField->update(['searchable' => true]);
    Fields::invalidateCaches();
    Fields::refreshFields();

    return [
        'owner' => EntryElement::find()->id($result->element->id)->one(),
        'field' => $blockField,
    ];
}

/**
 * @param  int[]  $ownerIds
 * @return string[]
 */
function contentBlockKeywords(array $ownerIds, int $fieldId): array
{
    return DB::table(Table::SEARCHINDEX)
        ->whereIn('elementId', $ownerIds)
        ->where('fieldId', $fieldId)
        ->orderBy('elementId')
        ->pluck('keywords')
        ->all();
}

function restoreElementsService(): ElementDeletions
{
    $search = Mockery::mock(Search::class);
    $search->shouldReceive('indexElementAttributes')->andReturn(true);

    $elementCaches = Mockery::mock(ElementCaches::class)->makePartial();
    $elementCaches->shouldReceive('invalidateForElement')->andReturn([]);

    return app(ElementDeletions::class, [
        'elements' => Mockery::mock(Elements::class),
        'elementWrites' => Mockery::mock(ElementWrites::class),
        'elementCaches' => $elementCaches,
        'search' => $search,
    ]);
}

class TestRestoreElement extends Element
{
    public int $afterRestoreCalls = 0;

    public function __construct(
        array $config = [],
        private readonly bool $beforeRestoreResult = true,
        private readonly bool $validateResult = true,
        private readonly ?ElementQueryInterface $localizedQuery = null,
        private readonly array $supportedSites = [['siteId' => 1]],
    ) {
        parent::__construct($config);
        $this->siteId ??= 1;
        $this->id ??= 999;
    }

    #[Override]
    public static function displayName(): string
    {
        return 'Test Restore Element';
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return true;
    }

    #[Override]
    public function beforeRestore(): bool
    {
        return $this->beforeRestoreResult;
    }

    #[Override]
    public function afterRestore(): void
    {
        $this->afterRestoreCalls++;
    }

    #[Override]
    public function validate($attributeNames = null, $clearErrors = true, bool $throw = false): bool
    {
        return $this->validateResult;
    }

    #[Override]
    public function getSupportedSites(): array
    {
        return $this->supportedSites;
    }

    #[Override]
    public function getLocalizedQuery(): ElementQueryInterface
    {
        if ($this->localizedQuery !== null) {
            return $this->localizedQuery;
        }

        $query = Mockery::mock(ElementQueryInterface::class);
        $query->shouldReceive('siteId')->andReturnSelf();
        $query->shouldReceive('status')->andReturnSelf();
        $query->shouldReceive('trashed')->andReturnSelf();
        $query->shouldReceive('all')->andReturn([]);

        return $query;
    }
}
