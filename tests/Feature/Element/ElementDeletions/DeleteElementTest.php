<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\BulkOp\BulkOps;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Events\ElementCachesInvalidated;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleted;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleting;
use CraftCms\Cms\Element\Operations\ElementDeletions;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Structure\Models\StructureElement;
use CraftCms\Cms\Structure\Structures;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures as StructuresFacade;
use CraftCms\Cms\User\Elements\User;
use CraftCms\DependencyAwareCache\Events\TagsInvalidated;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->deletions = app(ElementDeletions::class);
    $this->bulkOps = app(BulkOps::class);
    $this->bulkOpConnection = DB::connection('db2');
    $this->drafts = app(Drafts::class);
    $this->revisions = app(Revisions::class);

    actingAs(User::findOne());
});

function insertSearchIndexRowForSite(int $elementId, int $siteId): void
{
    $row = [
        'elementId' => $elementId,
        'attribute' => 'title',
        'fieldId' => 0,
        'siteId' => $siteId,
        'keywords' => 'keywords',
    ];

    if (DB::connection()->isPgsql()) {
        $row['keywords_vector'] = 'keywords';
    }

    DB::table(Table::SEARCHINDEX)->insertOrIgnore($row);
}

it('returns false when beforeDelete vetoes the delete', function (): void {
    $entry = EntryModel::factory()->createElement();

    insertSearchIndexRowForSite($entry->id, $entry->siteId);

    Event::fake([
        ElementDeleting::class,
        ElementDeleted::class,
        CacheTagsInvalidated::class,
    ]);

    Event::listen(ElementLifecycleDeleting::class, function (ElementLifecycleDeleting $event) use ($entry): void {
        if ($event->element->id !== $entry->id) {
            return;
        }

        $event->isValid = false;
    });

    expect($this->deletions->deleteElement($entry))->toBeFalse()
        ->and(DB::table(Table::ELEMENTS)->where('id', $entry->id)->value('dateDeleted'))->toBeNull()
        ->and(DB::table(Table::SEARCHINDEX)->where('elementId', $entry->id)->exists())->toBeTrue();

    Event::assertDispatched(fn (ElementDeleting $event): bool => $event->element->id === $entry->id && $event->hardDelete === false);
    Event::assertNotDispatched(ElementDeleted::class);
    Event::assertNotDispatched(CacheTagsInvalidated::class);
});

it('soft deletes an element, cascades drafts and revisions, and tracks it in the current bulk op', function (): void {
    $entry = EntryModel::factory()->createElement();
    $entry->deletedWithOwner = true;

    $draft = app(Drafts::class)->createDraft($entry, name: 'Draft');

    /** @var Entry $revision */
    $revision = Elements::getElementById(
        app(Revisions::class)->createRevision($entry, notes: 'Revision notes'),
    );

    insertSearchIndexRowForSite($entry->id, $entry->siteId);

    Event::fake([
        ElementLifecycleDeleting::class,
        ElementLifecycleDeleted::class,
        ElementDeleting::class,
        ElementDeleted::class,
        CacheTagsInvalidated::class,
    ]);

    $key = $this->bulkOps->start();

    try {
        expect($this->deletions->deleteElement($entry))->toBeTrue()
            ->and(DB::table(Table::ELEMENTS)->where('id', $entry->id)->value('dateDeleted'))->not()->toBeNull()
            ->and((bool) DB::table(Table::ELEMENTS)->where('id', $entry->id)->value('deletedWithOwner'))->toBeTrue()
            ->and(DB::table(Table::SEARCHINDEX)->where('elementId', $entry->id)->exists())->toBeTrue()
            ->and(DB::table(Table::ELEMENTS)->where('id', $draft->id)->value('dateDeleted'))->not()->toBeNull()
            ->and(DB::table(Table::ELEMENTS)->where('id', $revision->id)->value('dateDeleted'))->not()->toBeNull()
            ->and(DB::table(Table::DRAFTS)->where('id', $draft->draftId)->exists())->toBeTrue()
            ->and(DB::table(Table::REVISIONS)->where('id', $revision->revisionId)->exists())->toBeTrue()
            ->and($this->bulkOpConnection->table(Table::ELEMENTS_BULKOPS)
                ->where('key', $key)
                ->where('elementId', $entry->id)
                ->count())->toBe(1);

        Event::assertDispatched(fn (ElementDeleting $event): bool => $event->element->id === $entry->id && $event->hardDelete === false);
        Event::assertDispatched(fn (ElementDeleted $event): bool => $event->element->id === $entry->id);
        Event::assertDispatched(fn (ElementLifecycleDeleting $event): bool => $event->element->id === $entry->id);
        Event::assertDispatched(fn (ElementLifecycleDeleted $event): bool => $event->element->id === $entry->id);
        Event::assertDispatched(fn (CacheTagsInvalidated $event): bool => $event->element?->id === $entry->id);
    } finally {
        $this->bulkOps->end($key);
    }
});

it('hard deletes an element and removes its search indexes without tracking it', function (): void {
    $entry = EntryModel::factory()->createElement();

    insertSearchIndexRowForSite($entry->id, $entry->siteId);

    Event::fake([
        ElementLifecycleDeleting::class,
        ElementLifecycleDeleted::class,
        ElementDeleting::class,
        ElementDeleted::class,
        CacheTagsInvalidated::class,
    ]);

    $key = $this->bulkOps->start();

    try {
        expect($this->deletions->deleteElement($entry, true))->toBeTrue()
            ->and(DB::table(Table::ELEMENTS)->where('id', $entry->id)->exists())->toBeFalse()
            ->and(DB::table(Table::SEARCHINDEX)->where('elementId', $entry->id)->exists())->toBeFalse()
            ->and($this->bulkOpConnection->table(Table::ELEMENTS_BULKOPS)
                ->where('key', $key)
                ->where('elementId', $entry->id)
                ->count())->toBe(0);

        Event::assertDispatched(fn (ElementDeleting $event): bool => $event->element->id === $entry->id && $event->hardDelete);
        Event::assertDispatched(fn (ElementDeleted $event): bool => $event->element->id === $entry->id);
        Event::assertDispatched(fn (ElementLifecycleDeleting $event): bool => $event->element->id === $entry->id);
        Event::assertDispatched(fn (ElementLifecycleDeleted $event): bool => $event->element->id === $entry->id);
        Event::assertDispatched(fn (CacheTagsInvalidated $event): bool => $event->element?->id === $entry->id);
    } finally {
        $this->bulkOps->end($key);
    }
});

it('allows ElementDeleting to force hard deleting derivative elements', function (string $type, string $table): void {
    $canonical = EntryModel::factory()->createElement();

    if ($type === 'draft') {
        $derivative = app(Drafts::class)->createDraft($canonical, name: 'Draft');
        $metadataId = $derivative->draftId;
    } else {
        /** @var Entry $derivative */
        $derivative = Elements::getElementById(
            app(Revisions::class)->createRevision($canonical, notes: 'Revision notes'),
        );
        $metadataId = $derivative->revisionId;
    }

    insertSearchIndexRowForSite($derivative->id, $derivative->siteId);

    $receivedHardDelete = null;
    $afterDeleteElementDispatched = false;

    Event::listen(ElementDeleting::class, function (ElementDeleting $event) use ($derivative, &$receivedHardDelete): void {
        if ($event->element->id !== $derivative->id) {
            return;
        }

        $receivedHardDelete = $event->hardDelete;
        $event->hardDelete = true;
    });

    Event::listen(ElementDeleted::class, function (ElementDeleted $event) use ($derivative, &$afterDeleteElementDispatched): void {
        if ($event->element->id !== $derivative->id) {
            return;
        }

        $afterDeleteElementDispatched = true;
    });

    expect($this->deletions->deleteElement($derivative))->toBeTrue()
        ->and($receivedHardDelete)->toBeFalse()
        ->and($derivative->hardDelete)->toBeTrue()
        ->and($derivative->dateDeleted)->not()->toBeNull()
        ->and(DB::table(Table::ELEMENTS)->where('id', $derivative->id)->exists())->toBeFalse()
        ->and(DB::table($table)->where('id', $metadataId)->exists())->toBeFalse()
        ->and(DB::table(Table::SEARCHINDEX)->where('elementId', $derivative->id)->exists())->toBeFalse()
        ->and($afterDeleteElementDispatched)->toBeTrue();
})->with([
    'draft' => ['draft', Table::DRAFTS],
    'revision' => ['revision', Table::REVISIONS],
]);

it('moves structure children up before removing the deleted element node', function (): void {
    [
        'structure' => $structure,
        'root' => $root,
        'children' => [$child1, $child2],
        'nested' => [$grandChild],
    ] = createStructureHierarchy();

    expect(StructureElement::where('structureId', $structure->id)->count())->toBe(4);

    $this->deletions->deleteElement($child1);

    $rootNode = StructureElement::where('structureId', $structure->id)
        ->where('elementId', $root->id)
        ->firstOrFail();

    $grandChildNode = StructureElement::where('structureId', $structure->id)
        ->where('elementId', $grandChild->id)
        ->firstOrFail();

    $childElementIds = $rootNode->children(1)
        ->orderBy('lft')
        ->pluck('elementId')
        ->all();

    expect(StructureElement::where('structureId', $structure->id)->count())->toBe(3)
        ->and(StructureElement::where('structureId', $structure->id)->where('elementId', $child1->id)->exists())->toBeFalse()
        ->and($grandChildNode->level)->toBe(1)
        ->and($grandChildNode->parents(1)->first()?->elementId)->toBe($root->id)
        ->and($childElementIds)->toBe([$grandChild->id, $child2->id]);
});

it('waits for the structure lock before removing the element node', function (): void {
    [
        'structure' => $structure,
        'nested' => [$grandChild],
    ] = createStructureHierarchy();

    $lock = Cache::lock('structure:'.$structure->id, 30);
    expect($lock->get())->toBeTrue();
    app(Structures::class)->mutexTimeout = 0;

    try {
        expect(fn () => $this->deletions->deleteElement($grandChild))->toThrow(LockTimeoutException::class);
    } finally {
        $lock->release();
    }

    expect(StructureElement::where('structureId', $structure->id)->where('elementId', $grandChild->id)->exists())->toBeTrue()
        ->and(DB::table(Table::ELEMENTS)->where('id', $grandChild->id)->value('dateDeleted'))->toBeNull();
});

it('holds the structure lock until the enclosing transaction commits', function (): void {
    [
        'structure' => $structure,
        'nested' => [$grandChild],
    ] = createStructureHierarchy();

    $lockHeldInTransaction = DB::transaction(function () use ($grandChild, $structure): bool {
        expect($this->deletions->deleteElement($grandChild))->toBeTrue();

        $lock = Cache::lock('structure:'.$structure->id, 30);
        $acquired = $lock->get();

        if ($acquired) {
            $lock->release();
        }

        return ! $acquired;
    });

    $lock = Cache::lock('structure:'.$structure->id, 30);

    expect($lockHeldInTransaction)->toBeTrue()
        ->and($lock->get())->toBeTrue();

    $lock->release();
});

it('takes the structure lock inside the release transaction, after its row locks', function (): void {
    ['nested' => [$grandChild]] = createStructureHierarchy();

    $outerLevel = DB::transactionLevel();
    $lockLevels = [];

    StructuresFacade::partialMock()
        ->shouldReceive('withLock')
        ->andReturnUsing(function (int $structureId, Closure $callback) use (&$lockLevels) {
            $lockLevels[] = DB::transactionLevel();

            return $callback();
        });

    expect($this->deletions->deleteElement($grandChild))->toBeTrue()
        ->and($lockLevels)->toBe([$outerLevel + 1]);
});

it('remembers an archived entry’s parent so it’s restored under it', function (): void {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [$siteId => '{slug}']);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteId]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteId], $parent->id);

    DB::table(Table::ELEMENTS)->where('id', $child->id)->update(['archived' => true]);
    $child = Entry::find()->id($child->id)->status(null)->archived()->one();

    expect($this->deletions->deleteElement($child))->toBeTrue()
        ->and(DB::table(Table::ENTRIES)->where('id', $child->id)->value('parentId'))->toBe($parent->id);
});

it('invalidates element caches only after the delete is committed', function (): void {
    $entry = EntryModel::factory()->createElement();
    $outerLevel = DB::transactionLevel();
    $invalidationLevels = [];

    Event::listen(function (CacheTagsInvalidated $event) use ($entry, &$invalidationLevels): void {
        if ($event->element?->id === $entry->id) {
            $invalidationLevels[] = DB::transactionLevel();
        }
    });

    expect($this->deletions->deleteElement($entry))->toBeTrue()
        ->and($invalidationLevels)->toBe([$outerLevel]);
});

it('invalidates the caches of an element and its nested elements once', function (): void {
    $blockType = EntryType::factory()->create(['hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $owner = EntryModel::factory()->withFieldLayout(FieldLayout::factory()->forField($matrixField))->createElement();
    $owner->setFieldValueFromRequest('blocks', [
        'entries' => [
            'new1' => ['type' => $blockType->handle, 'title' => 'A'],
            'new2' => ['type' => $blockType->handle, 'title' => 'B'],
        ],
        'sortOrder' => ['new1', 'new2'],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();
    $blockIds = $owner->getFieldValue('blocks')->status(null)->ids();

    $invalidations = [];
    Event::listen(TagsInvalidated::class, function (TagsInvalidated $event) use (&$invalidations): void {
        $invalidations[] = (array) $event->tags;
    });

    expect($blockIds)->toHaveCount(2)
        ->and($this->deletions->deleteElement($owner))->toBeTrue()
        ->and($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toContain("element::$owner->id", "element::$blockIds[0]", "element::$blockIds[1]")
        ->and($invalidations[0])->toBe(array_values(array_unique($invalidations[0])));
});

it('bypasses a deleted element’s caches until an enclosing transaction rolls back', function (): void {
    $entry = EntryModel::factory()->createElement();
    $cachedExists = fn (): bool => Entry::find()->id($entry->id)->cache()->exists();

    expect($cachedExists())->toBeTrue();

    $existsInListener = [];
    Event::listen(function (ElementDeleted $event) use ($entry, $cachedExists, &$existsInListener): void {
        if ($event->element->id === $entry->id) {
            $existsInListener[] = $cachedExists();
        }
    });

    $invalidatedEvents = 0;
    Event::listen(CacheTagsInvalidated::class, function () use (&$invalidatedEvents): void {
        $invalidatedEvents++;
    });

    DB::beginTransaction();

    expect($this->deletions->deleteElement($entry))->toBeTrue()
        ->and($existsInListener)->toBe([false])
        ->and($entry->trashed)->toBeTrue()
        ->and($entry->dateDeleted)->not->toBeNull()
        ->and($cachedExists())->toBeFalse();

    DB::rollBack();

    expect($cachedExists())->toBeTrue()
        ->and($entry->trashed)->toBeFalse()
        ->and($entry->dateDeleted)->toBeNull()
        ->and($invalidatedEvents)->toBe(0);
});

it('invalidates the caches of every deleted element after the commit when an CacheTagsInvalidated listener throws', function (): void {
    $first = EntryModel::factory()->createElement();
    $second = EntryModel::factory()->createElement();
    Event::listen(function (CacheTagsInvalidated $event) use ($first): void {
        if ($event->element?->id === $first->id) {
            throw new RuntimeException('Listener failed');
        }
    });

    $invalidated = [];
    Event::listen(TagsInvalidated::class, function (TagsInvalidated $event) use (&$invalidated): void {
        array_push($invalidated, ...(array) $event->tags);
    });

    DB::beginTransaction();

    expect($this->deletions->deleteElement($first))->toBeTrue()
        ->and($this->deletions->deleteElement($second))->toBeTrue()
        ->and(fn () => DB::commit())->toThrow(RuntimeException::class, 'Listener failed')
        ->and($invalidated)->toContain("element::$first->id", "element::$second->id")
        ->and(app(CacheInvalidator::class)->hasPending(["element::$first->id", "element::$second->id"]))->toBeFalse();
});

it('keeps the structure lock through later moves until the outer transaction commits', function (): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
        'nested' => [$grandChild],
    ] = createStructureHierarchy();

    $lockAvailable = function () use ($structure): bool {
        $contender = Cache::lock('structure:'.$structure->id, 30);
        $acquired = $contender->get();

        if ($acquired) {
            $contender->release();
        }

        return $acquired;
    };

    DB::beginTransaction();

    expect($this->deletions->deleteElement($grandChild))->toBeTrue()
        ->and(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeTrue()
        ->and($lockAvailable())->toBeFalse();

    DB::commit();

    expect($lockAvailable())->toBeTrue();
});

it('releases the structure lock when an ElementCachesInvalidated listener throws after the commit', function (string $next): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
        'nested' => [$grandChild],
    ] = createStructureHierarchy();

    Event::listen(function (ElementCachesInvalidated $event) use ($grandChild): void {
        if ($event->element?->id === $grandChild->id) {
            throw new RuntimeException('Listener failed');
        }
    });

    DB::beginTransaction();

    expect($this->deletions->deleteElement($grandChild))->toBeTrue()
        ->and(fn () => DB::commit())->toThrow(RuntimeException::class, 'Listener failed');

    // The next operation in the structure must take the lock itself, rather than treat the left-behind one as its own
    $next === 'move'
        ? expect(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeTrue()
        : expect($this->deletions->deleteElement($child2))->toBeTrue();

    $contender = Cache::lock('structure:'.$structure->id, 30);
    expect($contender->get())->toBeTrue();
    $contender->release();
})->with(['move', 'delete']);

it('rolls back the delete when afterDelete throws', function (): void {
    $entry = EntryModel::factory()->createElement();

    insertSearchIndexRowForSite($entry->id, $entry->siteId);

    $beforeDeleteElementDispatched = false;
    $afterDeleteElementDispatched = false;

    Event::listen(ElementDeleting::class, function (ElementDeleting $event) use ($entry, &$beforeDeleteElementDispatched): void {
        if ($event->element->id !== $entry->id) {
            return;
        }

        $beforeDeleteElementDispatched = true;
    });

    Event::listen(ElementLifecycleDeleted::class, function (ElementLifecycleDeleted $event) use ($entry): void {
        if ($event->element->id !== $entry->id) {
            return;
        }

        throw new RuntimeException('delete failed');
    });

    Event::listen(ElementDeleted::class, function (ElementDeleted $event) use ($entry, &$afterDeleteElementDispatched): void {
        if ($event->element->id !== $entry->id) {
            return;
        }

        $afterDeleteElementDispatched = true;
    });

    expect(fn () => $this->deletions->deleteElement($entry))
        ->toThrow(RuntimeException::class, 'delete failed');

    expect($beforeDeleteElementDispatched)->toBeTrue()
        ->and($afterDeleteElementDispatched)->toBeFalse()
        ->and(DB::table(Table::ELEMENTS)->where('id', $entry->id)->value('dateDeleted'))->toBeNull()
        ->and($entry->trashed)->toBeFalse()
        ->and($entry->dateDeleted)->toBeNull()
        ->and(DB::table(Table::SEARCHINDEX)->where('elementId', $entry->id)->exists())->toBeTrue();
});

it('updates the URIs of structure children it moves up', function (): void {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $siteId => "{parent.uri ?? 'pages'}/{slug}",
    ]);
    $entries = [];
    $parentId = null;

    foreach (['grandparent', 'parent', 'child', 'grandchild'] as $slug) {
        $entries[$slug] = saveEntryWithSlug($section, $entryType, $slug, [$siteId], $parentId);
        $parentId = $entries[$slug]->id;
    }

    $uris = fn () => [
        elementUri($entries['child']->id, $siteId),
        elementUri($entries['grandchild']->id, $siteId),
    ];

    expect($uris())->toBe(['pages/grandparent/parent/child', 'pages/grandparent/parent/child/grandchild']);

    expect($this->deletions->deleteElement($entries['parent']))->toBeTrue()
        ->and($uris())->toBe(['pages/grandparent/child', 'pages/grandparent/child/grandchild']);

    expect($this->deletions->deleteElement($entries['grandparent']))->toBeTrue()
        ->and($uris())->toBe(['pages/child', 'pages/child/grandchild']);
});

it('updates the URIs of structure children it moves up in every site', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $primarySiteId => '{slug}',
        $otherSiteId => "{parent.uri ?? 'pages'}/{slug}",
    ], PropagationMethod::Custom);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$otherSiteId, $primarySiteId]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$otherSiteId, $primarySiteId], $parent->id);
    $grandchild = saveEntryWithSlug($section, $entryType, 'grandchild', [$otherSiteId, $primarySiteId], $child->id);
    $otherSiteChild = saveEntryWithSlug($section, $entryType, 'other-site-child', [$otherSiteId], $parent->id);

    expect(elementUri($grandchild->id, $otherSiteId))->toBe('pages/parent/child/grandchild')
        ->and(elementUri($otherSiteChild->id, $otherSiteId))->toBe('pages/parent/other-site-child');

    expect($this->deletions->deleteElement(Entry::find()->id($parent->id)->siteId($primarySiteId)->one()))->toBeTrue()
        ->and(elementUri($child->id, $otherSiteId))->toBe('pages/child')
        ->and(elementUri($grandchild->id, $otherSiteId))->toBe('pages/child/grandchild')
        ->and(elementUri($otherSiteChild->id, $otherSiteId))->toBe('pages/other-site-child')
        ->and(elementUri($child->id, $primarySiteId))->toBe('child')
        ->and(elementUri($grandchild->id, $primarySiteId))->toBe('grandchild');
});

it('deletes each site’s nested entries when a Matrix field keeps them per site', function (bool $archived): void {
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

    $owner = EntryModel::factory()
        ->forSection($section)
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->createElement();
    $siteIds = [$owner->siteId, $secondSite->id];

    foreach ($siteIds as $siteId) {
        $siteOwner = Entry::find()->id($owner->id)->siteId($siteId)->status(null)->one();
        $siteOwner->setFieldValueFromRequest('blocks', [
            'entries' => ['new1' => ['type' => $blockType->handle, 'title' => "Block $siteId"]],
            'sortOrder' => ['new1'],
        ]);

        expect(Elements::saveElement($siteOwner))->toBeTrue();
    }

    DB::table(Table::ELEMENTS)->where('id', $owner->id)->update(['archived' => $archived]);

    expect(Elements::deleteElement(Entry::find()->id($owner->id)->status(null)->archived($archived)->one()))->toBeTrue();

    foreach ($siteIds as $siteId) {
        expect(Entry::find()->primaryOwnerId($owner->id)->siteId($siteId)->status(null)->count())->toBe(0)
            ->and(Entry::find()->primaryOwnerId($owner->id)->siteId($siteId)->status(null)->trashed()->where('elements.deletedWithOwner', true)->count())->toBe(1);
    }
})->with([
    'live owner' => false,
    'archived owner' => true,
]);
