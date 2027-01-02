<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address as AddressElement;
use CraftCms\Cms\Address\Models\Address;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Element\Queries\Events\ElementQueryPreparing;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->progressService = app(JobProgress::class);
});

it('provides a description', function (): void {
    $job = new ResaveElements(
        elementType: EntryElement::class,
    );

    $description = $job->getDescription();

    expect($description)->toContain('entries');
});

it('resaves elements when executed', function (): void {
    Entry::factory()->count(3)->create();

    $originalDates = EntryElement::find()
        ->collect()
        ->pluck('dateUpdated', 'id')
        ->toArray();

    $this->travel(1)->seconds();

    $job = new ResaveElements(
        elementType: EntryElement::class,
        touch: true,
    );

    // Execute the job directly (not via queue for testing)
    $job->handle();

    $newDates = EntryElement::find()
        ->collect()
        ->pluck('dateUpdated', 'id')
        ->toArray();

    foreach ($originalDates as $id => $originalDate) {
        expect($newDates[$id])->not->toBe($originalDate);
    }
});

it('respects criteria when resaving', function (): void {
    Entry::factory()->count(3)->create();

    $entries = EntryElement::find()->collect();
    $firstEntry = $entries->first();

    $this->travel(1)->seconds();

    $job = new ResaveElements(
        elementType: EntryElement::class,
        criteria: ['id' => $firstEntry->id],
        touch: true,
    );

    $job->handle();

    $updatedFirst = EntryElement::findOne($firstEntry->id);
    $otherEntry = EntryElement::findOne($entries->skip(1)->first()->id);

    expect($updatedFirst->dateUpdated)->not->toEqual($firstEntry->dateUpdated)
        ->and($otherEntry->dateUpdated)->toEqual($entries->skip(1)->first()->dateUpdated);
});

it('can set an attribute value', function (): void {
    Entry::factory()->create();

    $entry = EntryElement::findOne();
    $originalTitle = $entry->title;

    $job = new ResaveElements(
        elementType: EntryElement::class,
        set: 'title',
        to: 'fn() => "Updated Title"',
    );

    $job->handle();

    $updatedEntry = EntryElement::findOne($entry->id);

    expect($updatedEntry->title)->toBe('Updated Title');
});

it('respects ifEmpty when setting attribute', function (): void {
    Entry::factory()->create();

    $entry = EntryElement::findOne();
    $originalTitle = $entry->title;

    $job = new ResaveElements(
        elementType: EntryElement::class,
        set: 'title',
        to: 'fn() => "New Title"',
        ifEmpty: true,
    );

    $job->handle();

    $updatedEntry = EntryElement::findOne($entry->id);

    // Title should remain unchanged since it wasn't empty
    expect($updatedEntry->title)->toBe($originalTitle);
});

it('spawns next batch when there are more items', function (): void {
    Entry::factory()->count(3)->create();
    Queue::fake();

    $job = new ResaveElements(
        elementType: EntryElement::class,
        set: 'title',
        to: '=Updated {{ object.id }}',
        batchSize: 2,
    );
    $job->handle();

    expect($job->itemOffset)->toBe(2);
    $next = unserialize(serialize(Queue::pushed(ResaveElements::class)->sole()));
    expect($next->batchIndex)->toBe(1);
    $next->handle();

    foreach (EntryElement::find()->all() as $entry) {
        expect($entry->title)->toBe("Updated $entry->id");
    }
});

it('keeps selected entries when their titles stop matching between batches', function (): void {
    $section = Section::factory()->create();
    $entries = Entry::factory()->forSection($section)->title('Selected')->count(2)->create();
    Queue::fake();
    $job = new ResaveElements(
        elementType: EntryElement::class,
        criteria: ['title' => 'Selected'],
        batchSize: 1,
        setEnabledForSite: false,
    );
    $job->handle();
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entries->last()->id)->update(['title' => 'Renamed']);
    expect(EntryElement::find()->pluck('title')->all())->toBe(['Renamed']);
    unserialize(serialize(Queue::pushed(ResaveElements::class)->sole()))->handle();

    expect(EntryElement::find()->ids())->toBeEmpty();
});

it('resaves an address selected by field and draft owner', function (string $criterion): void {
    $field = Field::factory()->create(['type' => Addresses::class]);
    Fields::refreshFields();
    $owner = app(Drafts::class)->createDraft(Entry::factory()->createElement(), auth()->id());
    $address = Address::factory()->create(['primaryOwnerId' => $owner->id, 'fieldId' => $field->id]);
    DB::table(Table::ELEMENTS_OWNERS)->insert(['elementId' => $address->id, 'ownerId' => $owner->id, 'sortOrder' => 1]);
    expect(AddressElement::find()->fieldId($field->id)->{$criterion}($owner->id)->ids())->toBe([$address->id])
        ->and(AddressElement::find()->fieldId($field->id)->ids())->toBeEmpty();

    new ResaveElements(
        elementType: AddressElement::class,
        criteria: ['fieldId' => $field->id, $criterion => $owner->id],
        set: 'organization',
        to: 'fn() => "Craft"',
        setEnabledForSite: false,
    )->handle();

    expect($address->refresh()->organization)->toBe('Craft');
})->with(['ownerId', 'primaryOwnerId']);

it('captures each site copy once when a second delivery starts during selection', function (): void {
    $entries = Entry::factory()->forSection(Section::factory()->create())->count(3)->create();
    $job = new ResaveElements(
        elementType: EntryElement::class,
        criteria: ['status' => null, 'limit' => 2],
        batchSize: 1,
        setEnabledForSite: false,
    );
    $job->setJob(new SyncJob(app(), '{"uuid":"029b6429-964b-4a43-b85d-606cb4fa4893"}', 'sync', 'default'));
    $duplicate = clone $job;
    $overlapped = false;
    Event::listen(ElementQueryPreparing::class, function (ElementQueryPreparing $event) use ($duplicate, &$overlapped): void {
        if (! $overlapped && $event->query instanceof EntryQuery) {
            $overlapped = true;
            $duplicate->handle();
        }
    });

    $job->handle();

    expect($overlapped)->toBeTrue()
        ->and(DB::table(Table::ELEMENTS_RESAVES)->where('key', $job->job->uuid())->count())->toBe(2)
        ->and(EntryElement::find()->ids())->toBe([$entries->last()->id]);
});

it('retries the original selection when interrupted before acknowledgement', function (bool $initiallyEmpty): void {
    $section = Section::factory()->create();
    if (! $initiallyEmpty) {
        Entry::factory()->forSection($section)->create();
    }
    config(['queue.default' => 'database']);
    dispatch(new InterruptedResaveElements(
        elementType: EntryElement::class,
        criteria: ['status' => 'live', 'limit' => 1],
        setEnabledForSite: false,
    ));
    $worker = 'queue:work database --once --no-interaction --tries=2 --queue='.Cms::config()->queue->name;
    $this->artisan($worker)->assertSuccessful();
    expect(EntryElement::find()->ids())->toBeEmpty();

    $lateEntry = Entry::factory()->forSection($section)->create();
    $processed = collect();
    Event::listen(JobProcessed::class, fn (JobProcessed $event) => $processed->push($event->job->attempts()));
    $this->artisan($worker)->assertSuccessful();
    expect($processed->all())->toBe([2]);
    expect(EntryElement::find()->ids())->toBe([$lateEntry->id]);
})->with(['empty selection' => true, 'one match' => false]);

it('resumes status changes in the requested direction', function (array $criteria, int $remainingIndex, string $jobType = ResaveElements::class): void {
    $section = Section::factory()->withSites(Site::factory()->create())->create();
    $entries = Entry::factory()->forSection($section)->count(3)->create();
    Queue::fake();

    $job = new $jobType(
        elementType: EntryElement::class,
        criteria: $criteria + ['limit' => 2, 'status' => 'live'],
        batchSize: 1,
        setEnabledForSite: false,
    );
    $job->handle();
    unserialize(serialize(Queue::pushed($jobType)->sole()))->handle();

    expect(EntryElement::find()->ids())->toBe([$entries[$remainingIndex]->id]);
})->with([
    'plugin reverse order' => [[], 0, PluginResaveElements::class],
    'reverse' => [['inReverse' => true], 0],
    'forward' => [['inReverse' => 'false'], 2],
    'descending IDs' => [['orders' => [['column' => 'elements.id', 'direction' => 'desc']]], 0],
    'selected alias' => [['inReverse' => false, 'orders' => [['column' => 'entry_key', 'direction' => 'desc']]], 0, PluginResaveElements::class],
]);

it('keeps custom-order queue payloads bounded as the selection grows', function (): void {
    $section = Section::factory()->create();
    $payloadSize = function () use ($section): int {
        Entry::factory()->forSection($section)->count(30)->create();
        Queue::fake();
        $job = new ResaveElements(
            elementType: EntryElement::class,
            criteria: ['orders' => [['column' => 'elements_sites.title', 'direction' => 'asc']]],
            batchSize: 5,
            setEnabledForSite: false,
        );
        $job->handle();

        return strlen(serialize(Queue::pushed(ResaveElements::class)->sole()));
    };

    $first = $payloadSize();
    expect($payloadSize())->toBeLessThan($first + 100);
});

it('resumes a custom title order across entry IDs', function (): void {
    $section = Section::factory()->create();
    foreach (['Bravo', 'Zulu', 'Alpha'] as $title) {
        Entry::factory()->forSection($section)->title($title)->createElement();
    }
    Queue::fake();

    $job = new ResaveElements(
        elementType: EntryElement::class,
        criteria: ['orders' => [['column' => 'elements_sites.title', 'direction' => 'asc']], 'limit' => 2],
        batchSize: 1,
        setEnabledForSite: false,
    );
    $job->handle();
    expect(EntryElement::find()->orderBy('title')->pluck('title')->all())->toBe(['Bravo', 'Zulu']);
    unserialize(serialize(Queue::pushed(ResaveElements::class)->sole()))->handle();

    expect(EntryElement::find()->pluck('title')->all())->toBe(['Zulu']);
});

it('disables localized copies in title order across batches', function (array $criteria, array $remainingTitles, string $type = EntryElement::class): void {
    $site = Site::factory()->create();
    $section = Section::factory()->withSites($site)->create();
    $entry = Entry::factory()->forSection($section)->title('Zulu')->enabledForSites($site)->createElement();
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->where('siteId', $site->id)->update(['title' => 'Alpha']);
    expect(EntryElement::find()->site('*')->orderBy('title')->pluck('title')->all())->toBe(['Alpha', 'Zulu']);
    Queue::fake();

    $job = new ResaveElements(
        elementType: $type,
        criteria: ['site' => '*', 'orderBy' => 'title'] + $criteria,
        batchSize: 1,
        setEnabledForSite: false,
    );
    $job->handle();
    foreach (Queue::pushed(ResaveElements::class) as $next) {
        unserialize(serialize($next))->handle();
    }

    expect(EntryElement::find()->site('*')->pluck('title')->all())->toBe($remainingTitles);
})->with([
    'both batches' => [[], []],
    'inherited limit' => [[], [], LimitedResaveEntry::class],
    'first copy' => [['limit' => 1], ['Zulu']],
    'skip first copy' => [['offset' => 1], ['Alpha']],
]);

it('propagates both original matches when site IDs are supplied as a :dataset', function (Closure $format): void {
    $site = Site::factory()->create();
    $section = Section::factory()->withSites($site)->create();
    $entries = Entry::factory()->forSection($section)->count(2)->create();
    $siteIds = $format([EntryElement::find()->one()->siteId, $site->id]);
    expect(EntryElement::find()->siteId($siteIds)->count())->toBe(2);
    Queue::fake();

    $job = new ResaveElements(
        elementType: EntryElement::class,
        criteria: ['siteId' => $siteIds, 'status' => 'live', 'limit' => 2],
        batchSize: 1,
        propagateTo: [$site->id],
        setEnabledForSite: true,
    );
    $job->handle();
    unserialize(serialize(Queue::pushed(ResaveElements::class)->sole()))->handle();

    expect(EntryElement::find()->siteId($site->id)->ids())->toEqualCanonicalizing($entries->modelKeys());
})->with([
    'comma-separated string' => [fn (array $ids): string => implode(',', $ids)],
    'collection' => [collect(...)],
]);

it('disables one preferred copy per unique entry across batches', function (): void {
    $site = Site::factory()->create();
    $section = Section::factory()->withSites($site)->create();
    $entries = Entry::factory()->forSection($section)->count(2)->create();
    foreach (EntryElement::find()->get() as $entry) {
        $entry->setEnabledForSite([$entry->siteId => true, $site->id => true]);
        expect(Elements::saveElement($entry))->toBeTrue();
    }
    expect(EntryElement::find()->site('*')->count())->toBe(4);
    Queue::fake();

    $job = new ResaveElements(
        elementType: EntryElement::class,
        criteria: ['site' => '*', 'unique' => true, 'limit' => 2],
        batchSize: 1,
        setEnabledForSite: false,
    );
    $job->handle();
    unserialize(serialize(Queue::pushed(ResaveElements::class)->sole()))->handle();

    expect(EntryElement::find()->ids())->toBeEmpty()
        ->and(EntryElement::find()->siteId($site->id)->ids())->toEqualCanonicalizing($entries->modelKeys());
});

it('includes batch info in description for multi-batch jobs', function (): void {
    Entry::factory()->count(10)->create();

    $job = new ResaveElements(
        elementType: EntryElement::class,
    );
    $job->batchSize = 3;
    $job->batchIndex = 1;

    $description = $job->getDescription();

    expect($description)->toContain('batch');
});

class PluginResaveElements extends ResaveElements
{
    protected function getQuery(): EntryQuery
    {
        return parent::getQuery()->addSelect('elements.id as entry_key')->inReverse();
    }
}

class InterruptedResaveElements extends ResaveElements
{
    public function handle(): void
    {
        parent::handle();
        if ($this->attempts() === 1) {
            throw new RuntimeException('Interrupted after saving');
        }
    }
}

class LimitedResaveEntry extends EntryElement
{
    public static function find(): EntryQuery
    {
        return parent::find()->limit(1);
    }
}
