<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Console\Application as ConsoleApplication;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Commands\UpdateElementStatusesCommand;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementStatuses;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementStatusChanged;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Commands\UpdateStatusesCommand;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Updates;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    Date::setTestNow('2026-10-01 12:00:00');

    $this->changes = [];
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event): void {
        $this->changes[] = [$event->element->id, $event->oldStatus, $event->newStatus];
    });

    $this->scheduledEntry = function (string $postDate, bool $enabled = true): Entry {
        $entry = EntryModel::factory()->createElement();
        Sections::refreshSections();
        EntryTypes::refreshEntryTypes();
        $entry->postDate = Date::parse($postDate);
        $entry->enabled = $enabled;
        expect(Elements::saveElement($entry))->toBeTrue();
        $this->changes = [];

        return $entry;
    };
});

afterEach(function (): void {
    Date::setTestNow();
});

it('announces each entry going live once, from the first run in its post date’s minute', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:30');
    $invalidatedIds = [];
    Event::listen(CacheTagsInvalidated::class, function (CacheTagsInvalidated $event) use (&$invalidatedIds): void {
        $invalidatedIds[] = $event->element?->id;
    });

    Date::setTestNow('2026-10-01 12:04:59');
    expect(app(ElementStatuses::class)->updateScheduled())->toBe(0);

    // The scheduler missed 12:05, so the 12:06 run catches up
    Date::setTestNow('2026-10-01 12:06:00');
    expect(app(ElementStatuses::class)->updateScheduled())->toBe(1)
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]])
        ->and($invalidatedIds)->toBe([$entry->id])
        ->and(DB::table(Table::ENTRIES)->where('id', $entry->id)->value('status'))->toBe(Entry::STATUS_LIVE);

    Date::setTestNow('2026-10-01 12:07:00');
    expect(app(ElementStatuses::class)->updateScheduled())->toBe(0)
        ->and($this->changes)->toHaveCount(1);
});

it('considers an entry live from the start of its post date’s minute, as entry queries do', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:04:45');

    Date::setTestNow('2026-10-01 12:04:30');
    $loaded = Entry::find()->id($entry->id)->status(null)->one();

    expect($loaded->getStatus())->toBe(Entry::STATUS_LIVE)
        ->and(Entry::find()->id($entry->id)->status(Entry::STATUS_LIVE)->exists())->toBeTrue()
        ->and(app(ElementStatuses::class)->updateScheduled())->toBe(1);
});

it('announces a save that changes the status, and not again from the next run', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');

    Date::setTestNow('2026-10-01 12:05:20');
    expect(Elements::saveElement($entry))->toBeTrue()
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]])
        ->and(app(ElementStatuses::class)->updateScheduled())->toBe(0)
        ->and($this->changes)->toHaveCount(1);
});

it('announces a status change once when one transaction saves the entry more than once', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 11:00:00');

    DB::transaction(function () use ($entry): void {
        expect(Elements::saveElement($entry))->toBeTrue();
        $entry->enabled = false;
        expect(Elements::saveElement($entry))->toBeTrue();
    });

    expect($this->changes)->toBe([[$entry->id, Entry::STATUS_LIVE, Entry::STATUS_DISABLED]]);
});

it('doesn’t announce a save whose savepoint rolled back', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 11:00:00');

    DB::transaction(function () use ($entry): void {
        expect(Elements::saveElement($entry))->toBeTrue();

        try {
            DB::transaction(function () use ($entry): never {
                $entry->postDate = Date::parse('2026-10-01 13:00:00');
                expect(Elements::saveElement($entry))->toBeTrue();

                throw new RuntimeException;
            });
        } catch (RuntimeException) {
        }
    });

    expect($this->changes)->toBe([])
        ->and(Entry::find()->id($entry->id)->status(Entry::STATUS_LIVE)->exists())->toBeTrue();
});

it('announces a save whose later saves rolled back with their savepoint', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 13:00:00');
    $announcedStatuses = [];
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$announcedStatuses): void {
        $announcedStatuses[] = $event->element->getStatus();
    });

    DB::transaction(function () use ($entry): void {
        $entry->postDate = Date::parse('2026-10-01 11:00:00');
        expect(Elements::saveElement($entry))->toBeTrue();

        try {
            DB::transaction(function () use ($entry): never {
                $entry->postDate = Date::parse('2026-10-01 13:00:00');
                expect(Elements::saveElement($entry))->toBeTrue()
                    ->and(Elements::saveElement($entry))->toBeTrue();

                throw new RuntimeException;
            });
        } catch (RuntimeException) {
        }
    });

    expect($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]])
        ->and($announcedStatuses)->toBe([Entry::STATUS_LIVE]);
});

it('announces a new entry saved twice in one transaction as new', function (): void {
    $existing = ($this->scheduledEntry)('2026-10-01 11:00:00');
    $entry = new Entry([
        'sectionId' => $existing->sectionId,
        'typeId' => $existing->typeId,
        'title' => 'New',
        'postDate' => Date::parse('2026-10-01 11:00:00'),
    ]);

    DB::transaction(function () use ($entry): void {
        expect(Elements::saveElement($entry))->toBeTrue()
            ->and(Elements::saveElement($entry))->toBeTrue();
    });

    expect($this->changes)->toBe([[$entry->id, null, Entry::STATUS_LIVE]]);
});

it('still announces other entries’ changes after a listener throws', function (): void {
    $first = ($this->scheduledEntry)('2026-10-01 13:00:00');
    $second = ($this->scheduledEntry)('2026-10-01 13:00:00');
    $thrown = false;
    Event::listen(ElementStatusChanged::class, function () use (&$thrown): void {
        if (! $thrown) {
            $thrown = true;
            throw new RuntimeException;
        }
    });

    DB::transaction(function () use ($first, $second): void {
        foreach ([$first, $second] as $entry) {
            $entry->postDate = Date::parse('2026-10-01 11:00:00');
            expect(Elements::saveElement($entry))->toBeTrue();
        }
    });

    expect($this->changes)->toBe([
        [$first->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE],
        [$second->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE],
    ]);
});

it('still announces the other sites after a listener throws for one', function (): void {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($otherSite)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $entry->postDate = Date::parse('2026-10-01 12:05:00');
    expect(Elements::saveElement($entry))->toBeTrue();

    $thrown = false;
    $siteIds = [];
    Event::listen(ElementStatusChanged::class, function () use (&$thrown): void {
        if (! $thrown) {
            $thrown = true;
            throw new RuntimeException;
        }
    });
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$siteIds): void {
        $siteIds[] = $event->element->siteId;
    });

    Date::setTestNow('2026-10-01 12:05:00');

    expect(app(ElementStatuses::class)->updateScheduled())->toBe(1)
        ->and($siteIds)->toHaveCount(1);
});

it('still announces the other sites after a listener throws for one, in a transaction', function (): void {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($otherSite)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $entry->postDate = Date::parse('2026-10-01 12:05:00');
    expect(Elements::saveElement($entry))->toBeTrue();

    $thrown = false;
    $siteIds = [];
    Event::listen(ElementStatusChanged::class, function () use (&$thrown): void {
        if (! $thrown) {
            $thrown = true;
            throw new RuntimeException;
        }
    });
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$siteIds): void {
        $siteIds[] = $event->element->siteId;
    });

    Date::setTestNow('2026-10-01 12:05:00');

    DB::transaction(function (): void {
        expect(app(ElementStatuses::class)->updateScheduled())->toBe(1);
    });

    expect($siteIds)->toHaveCount(1);
});

it('announces an entry going live in its other sites after one of its sites is deleted', function (): void {
    [$deletedSite, $otherSite] = [Site::factory()->create(), Site::factory()->create()];
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($deletedSite, $otherSite)->create();
    DB::table(Table::SECTIONS_SITES)->where('sectionId', $section->id)->where('siteId', Sites::getPrimarySite()->id)->delete();
    Sections::refreshSections();
    $entry = new Entry([
        'sectionId' => $section->id,
        'typeId' => $entryType->id,
        'siteId' => $otherSite->id,
        'title' => 'Launch',
        'postDate' => Date::parse('2026-10-01 12:05:00'),
    ]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $this->changes = [];
    $invalidatedIds = [];
    Event::listen(CacheTagsInvalidated::class, function (CacheTagsInvalidated $event) use (&$invalidatedIds): void {
        $invalidatedIds[] = $event->element?->id;
    });

    // Deleting a site soft-deletes it and leaves its `elements_sites` rows until each entry is saved again
    DB::table(Table::SITES)->where('id', $deletedSite->id)->update(['dateDeleted' => now()]);
    Sites::refreshSites();

    Date::setTestNow('2026-10-01 12:05:00');

    expect(app(ElementStatuses::class)->updateScheduled())->toBe(1)
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]])
        ->and($invalidatedIds)->toBe([$entry->id]);
});

it('announces a change once when a run and saves of the entry share a transaction', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');

    DB::transaction(function () use ($entry): void {
        expect(Elements::saveElement($entry))->toBeTrue();
        Date::setTestNow('2026-10-01 12:05:00');
        expect(app(ElementStatuses::class)->updateScheduled())->toBe(1)
            ->and(Elements::saveElement($entry))->toBeTrue();
    });

    expect($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]]);
});

it('announces a run’s change with what a later save in its transaction committed', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');
    $titles = [];
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$titles): void {
        $titles[] = $event->element->title;
    });
    Date::setTestNow('2026-10-01 12:05:00');

    DB::transaction(function () use ($entry): void {
        expect(app(ElementStatuses::class)->updateScheduled())->toBe(1);
        $entry->title = 'Launched';
        expect(Elements::saveElement($entry))->toBeTrue();
    });

    expect($titles)->toBe(['Launched']);
});

it('still announces a run’s change after a cache invalidation listener throws', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');
    Event::listen(CacheTagsInvalidated::class, function (): never {
        throw new RuntimeException;
    });
    Date::setTestNow('2026-10-01 12:05:00');

    expect(app(ElementStatuses::class)->updateScheduled())->toBe(1)
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]]);
});

it('announces a run’s own change, not one committed right after it', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');
    Date::setTestNow('2026-10-01 12:05:00');

    // Another request disables the entry right after the run’s status update commits
    $disabled = false;
    Event::listen(TransactionCommitted::class, function () use (&$disabled, $entry): void {
        if (! $disabled) {
            $disabled = true;
            DB::table(Table::ELEMENTS)->where('id', $entry->id)->update(['enabled' => false]);
        }
    });

    expect(app(ElementStatuses::class)->updateScheduled())->toBe(1)
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]]);
});

it('announces a save that a listener saves the entry again inside, in an outer transaction', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 11:00:00', enabled: false);

    $resaved = false;
    Event::listen(ElementPersisted::class, function (ElementPersisted $event) use (&$resaved, $entry): void {
        if (! $resaved && $event->element->id === $entry->id) {
            $resaved = true;
            expect(Elements::saveElement(Entry::find()->id($entry->id)->status(null)->one()))->toBeTrue();
        }
    });

    DB::transaction(function () use ($entry): void {
        $entry->enabled = true;
        expect(Elements::saveElement($entry))->toBeTrue();
    });

    expect($resaved)->toBeTrue()
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_DISABLED, Entry::STATUS_LIVE]]);
});

it('doesn’t report invalidated caches for a run that rolls back', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');
    $invalidatedIds = [];
    Event::listen(CacheTagsInvalidated::class, function (CacheTagsInvalidated $event) use (&$invalidatedIds): void {
        $invalidatedIds[] = $event->element?->id;
    });
    Date::setTestNow('2026-10-01 12:05:00');

    try {
        DB::transaction(function (): never {
            expect(app(ElementStatuses::class)->updateScheduled())->toBe(1);

            throw new RuntimeException;
        });
    } catch (RuntimeException) {
    }

    expect($invalidatedIds)->toBe([])
        ->and(app(ElementStatuses::class)->updateScheduled())->toBe(1)
        ->and($invalidatedIds)->toBe([$entry->id]);
});

it('announces an entry propagated to a new site in that site only', function (): void {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($otherSite)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $entry->postDate = Date::parse('2026-10-01 11:00:00');
    expect(Elements::saveElement($entry))->toBeTrue();
    // As if the section was just enabled for the other site
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->where('siteId', $otherSite->id)->delete();

    $siteChanges = [];
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$siteChanges): void {
        $siteChanges[] = [$event->element->siteId, $event->oldStatus, $event->newStatus];
    });

    Elements::propagateElement($entry, $otherSite->id);

    expect($siteChanges)->toBe([[$otherSite->id, null, Entry::STATUS_LIVE]]);
});

it('announces an entry propagated to a new site after a cancelled save of it', function (): void {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($otherSite)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $entry->postDate = Date::parse('2026-10-01 11:00:00');
    expect(Elements::saveElement($entry))->toBeTrue();
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->where('siteId', $otherSite->id)->delete();

    // Cancel the save, but not the propagation below
    Event::listen(ElementSaving::class, function (ElementSaving $event): void {
        if (! $event->element->propagating) {
            $event->isValid = false;
        }
    });
    expect(Elements::saveElement($entry))->toBeFalse();

    $siteChanges = [];
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$siteChanges): void {
        $siteChanges[] = [$event->element->siteId, $event->oldStatus, $event->newStatus];
    });

    Elements::propagateElement($entry, $otherSite->id);

    expect($siteChanges)->toBe([[$otherSite->id, null, Entry::STATUS_LIVE]]);
});

it('announces an entry being archived in every site', function (): void {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($otherSite)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $entry->postDate = Date::parse('2026-10-01 11:00:00');
    expect(Elements::saveElement($entry))->toBeTrue();

    $siteChanges = [];
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$siteChanges): void {
        $siteChanges[] = [$event->element->siteId, $event->oldStatus, $event->newStatus];
    });

    $entry->archived = true;
    expect(Elements::saveElement($entry))->toBeTrue();

    expect($siteChanges)->toEqualCanonicalizing([
        [Sites::getPrimarySite()->id, Entry::STATUS_LIVE, Entry::STATUS_ARCHIVED],
        [$otherSite->id, Entry::STATUS_LIVE, Entry::STATUS_ARCHIVED],
    ]);
});

it('announces every site when one transaction propagates an entry to two new sites', function (): void {
    $sites = [Site::factory()->create(), Site::factory()->create()];
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites(...$sites)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $entry->postDate = Date::parse('2026-10-01 11:00:00');
    expect(Elements::saveElement($entry))->toBeTrue();
    $siteIds = [$sites[0]->id, $sites[1]->id];
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->whereIn('siteId', $siteIds)->delete();

    $siteChanges = [];
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$siteChanges): void {
        $siteChanges[] = [$event->element->siteId, $event->oldStatus, $event->newStatus];
    });

    DB::transaction(function () use ($entry, $siteIds): void {
        foreach ($siteIds as $siteId) {
            Elements::propagateElement($entry, $siteId);
        }
    });

    expect($siteChanges)->toBe([
        [$siteIds[0], null, Entry::STATUS_LIVE],
        [$siteIds[1], null, Entry::STATUS_LIVE],
    ]);
});

it('announces a disabled entry going live when it’s enabled, not when its post date passes', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00', enabled: false);

    Date::setTestNow('2026-10-01 12:06:00');
    expect(app(ElementStatuses::class)->updateScheduled())->toBe(1)
        ->and($this->changes)->toBe([]);

    $entry->enabled = true;
    expect(Elements::saveElement($entry))->toBeTrue()
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_DISABLED, Entry::STATUS_LIVE]]);
});

it('doesn’t announce or track drafts and revisions, or the nested entries copied for them', function (): void {
    $matrixEntryType = EntryType::factory()->create(['hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$matrixEntryType->id]],
    ]);
    $ownerModel = EntryModel::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
        ->create();
    $owner = Entry::find()->id($ownerModel->id)->status(null)->one();
    $owner->setFieldValueFromRequest('matrixField', [
        'entries' => ['new1' => ['type' => $matrixEntryType->handle, 'title' => 'Block', 'enabled' => true]],
        'sortOrder' => ['new1'],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();
    $this->changes = [];

    $userId = User::findOne()->id;
    app(Drafts::class)->createDraft($owner, $userId);
    app(Drafts::class)->createDraft($owner, $userId, provisional: true);
    app(Revisions::class)->createRevision($owner, force: true);

    $copyIds = DB::table(Table::ELEMENTS)->whereNotNull('canonicalId')->pluck('id')->all();
    DB::table(Table::ENTRIES)->whereIn('id', $copyIds)->update(['status' => Entry::STATUS_EXPIRED]);

    expect($copyIds)->not->toBeEmpty()
        ->and($this->changes)->toBe([])
        ->and(app(ElementStatuses::class)->updateScheduled())->toBe(0);
});

it('doesn’t announce nested entries added or edited in a draft', function (): void {
    $matrixEntryType = EntryType::factory()->create(['hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$matrixEntryType->id]],
    ]);
    $ownerModel = EntryModel::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
        ->create();
    $owner = Entry::find()->id($ownerModel->id)->status(null)->one();
    $owner->setFieldValueFromRequest('matrixField', [
        'entries' => ['new1' => ['type' => $matrixEntryType->handle, 'title' => 'Block', 'enabled' => true]],
        'sortOrder' => ['new1'],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();
    $blockId = $owner->getFieldValue('matrixField')->status(null)->one()->id;
    $this->changes = [];

    $draft = app(Drafts::class)->createDraft($owner, User::findOne()->id, provisional: true);
    $draft->setFieldValueFromRequest('matrixField', [
        'entries' => [
            $blockId => ['type' => $matrixEntryType->handle, 'title' => 'Edited', 'enabled' => true],
            'new1' => ['type' => $matrixEntryType->handle, 'title' => 'New', 'enabled' => true],
        ],
        'sortOrder' => [$blockId, 'new1'],
    ]);
    expect(Elements::saveElement($draft))->toBeTrue();

    $draftBlockIds = DB::table(Table::ENTRIES)->where('primaryOwnerId', $draft->id)->pluck('id')->all();
    DB::table(Table::ENTRIES)->whereIn('id', $draftBlockIds)->update(['status' => Entry::STATUS_PENDING]);
    app(ElementStatuses::class)->updateScheduled();

    expect($draftBlockIds)->toHaveCount(2)
        ->and($this->changes)->toBe([])
        ->and(DB::table(Table::ENTRIES)->whereIn('id', $draftBlockIds)->pluck('status')->unique()->all())->toBe([Entry::STATUS_LIVE]);
});

it('announces status changes in every site when a draft is applied', function (): void {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($otherSite)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $entry->setEnabledForSite([Sites::getPrimarySite()->id => true, $otherSite->id => false]);
    expect(Elements::saveElement($entry))->toBeTrue();

    $siteChanges = [];
    Event::listen(ElementStatusChanged::class, function (ElementStatusChanged $event) use (&$siteChanges): void {
        $siteChanges[] = [$event->element->siteId, $event->oldStatus, $event->newStatus];
    });

    $draft = app(Drafts::class)->createDraft($entry, User::findOne()->id);
    $draft->setEnabledForSite([Sites::getPrimarySite()->id => true, $otherSite->id => true]);
    expect(Elements::saveElement($draft))->toBeTrue();
    app(Drafts::class)->applyDraft($draft);

    expect($siteChanges)->toBe([[$otherSite->id, Entry::STATUS_DISABLED, Entry::STATUS_LIVE]]);
});

it('announces a status change once when the scheduled task updates it during a save', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');
    Date::setTestNow('2026-10-01 12:05:20');

    $ran = false;
    Event::listen(ElementSaving::class, function () use (&$ran): void {
        if (! $ran) {
            $ran = true;
            expect(app(ElementStatuses::class)->updateScheduled())->toBe(1);
        }
    });

    expect(Elements::saveElement($entry))->toBeTrue()
        ->and($ran)->toBeTrue()
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]]);
});

it('announces a status change once when the scheduled task updates it after a save, before the save commits', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');

    DB::transaction(function () use ($entry): void {
        expect(Elements::saveElement($entry))->toBeTrue();

        Date::setTestNow('2026-10-01 12:05:20');
        expect(app(ElementStatuses::class)->updateScheduled())->toBe(1);
    });

    expect($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]]);
});

it('updates statuses from the craft:update-element-statuses command', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');
    Date::setTestNow('2026-10-01 12:06:00');

    $this->artisan('craft:update-element-statuses')
        ->expectsOutputToContain('Updated 1 status.')
        ->assertSuccessful();

    expect($this->changes)->toBe([[$entry->id, Entry::STATUS_PENDING, Entry::STATUS_LIVE]]);
});

it('leaves stored statuses to craft:update-statuses when staticStatuses is on', function (): void {
    app(GeneralConfig::class)->staticStatuses = true;
    $entry = ($this->scheduledEntry)('2026-10-01 12:05:00');
    Date::setTestNow('2026-10-01 12:06:00');

    expect(app(ElementStatuses::class)->updateScheduled())->toBe(0)
        ->and($this->changes)->toBe([])
        ->and(Entry::find()->id($entry->id)->status(Entry::STATUS_PENDING)->exists())->toBeTrue();
});

it('logs a deprecation when the command runs by a deprecated name, with or without the craft: prefix', function (string $name, bool $deprecated): void {
    Deprecator::shouldReceive('log')->times($deprecated ? 1 : 0);
    $console = new ConsoleApplication(app(), app(Dispatcher::class), 'test');
    $console->setAutoExit(false);
    $console->add(app(UpdateElementStatusesCommand::class));
    $console->add(app(UpdateStatusesCommand::class));

    expect($console->run(new ArrayInput(['command' => $name]), new BufferedOutput))->toBe(0);
})->with([
    ['update-element-statuses', false],
    ['craft:update-element-statuses', false],
    ['update-statuses', true],
    ['update-statuses/index', true],
    ['craft:update-statuses', true],
]);

it('schedules status updates every minute', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->firstOrFail(fn (ScheduledEvent $event) => $event->description === 'craft:update-element-statuses');

    expect($event->expression)->toBe('* * * * *')
        ->and($event->filtersPass(app()))->toBeTrue();
});

it('doesn’t update statuses while a Craft update is pending', function (): void {
    ($this->scheduledEntry)('2026-10-01 12:05:00');
    Date::setTestNow('2026-10-01 12:05:00');
    Updates::partialMock()->shouldReceive('isCraftUpdatePending')->andReturnTrue();

    $this->artisan(UpdateElementStatusesCommand::class)->assertSuccessful();

    expect(app(ElementStatuses::class)->updateScheduled())->toBe(0)
        ->and($this->changes)->toBe([]);
});

it('announces an entry expiring once, from the first run in its expiry date’s minute', function (): void {
    $entry = ($this->scheduledEntry)('2026-10-01 11:00:00');
    $entry->expiryDate = Date::parse('2026-10-01 12:10:30');
    expect(Elements::saveElement($entry))->toBeTrue();
    $this->changes = [];

    Date::setTestNow('2026-10-01 12:09:59');
    expect(app(ElementStatuses::class)->updateScheduled())->toBe(0);

    Date::setTestNow('2026-10-01 12:10:00');
    expect(app(ElementStatuses::class)->updateScheduled())->toBe(1)
        ->and($this->changes)->toBe([[$entry->id, Entry::STATUS_LIVE, Entry::STATUS_EXPIRED]])
        ->and(DB::table(Table::ENTRIES)->where('id', $entry->id)->value('status'))->toBe(Entry::STATUS_EXPIRED)
        ->and(Entry::find()->id($entry->id)->status(Entry::STATUS_EXPIRED)->exists())->toBeTrue()
        ->and(app(ElementStatuses::class)->updateScheduled())->toBe(0);
});
