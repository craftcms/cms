<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Search\Events\KeywordsIndexing;
use CraftCms\Cms\Search\Jobs\FindAndReplace;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Search;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

it('provides a description with find and replace values', function () {
    $job = new FindAndReplace(
        find: 'old',
        replace: 'new',
    );

    $description = $job->getDescription();

    expect($description)->toContain('old')
        ->and($description)->toContain('new');
});

it('refreshes cached entries and search results after replacing a title', function (bool $trashed) {
    $entryId = Entry::factory()->indexed()->title('Hello World')->create()->getKey();
    if ($trashed) {
        Elements::deleteElement(EntryElement::findOne($entryId));
    }
    $query = fn () => EntryElement::find()->trashed($trashed)->id($entryId);
    $cachedTitle = fn () => $query()->cache()->one()->title;

    expect($cachedTitle())->toBe('Hello World')
        ->and($query()->search('title:World')->ids())->toBe([$entryId]);

    new FindAndReplace('World', 'Universe')->handle();

    expect($cachedTitle())->toBe('Hello Universe')
        ->and($query()->search('title:World')->ids())->toBeEmpty()
        ->and($query()->search('title:Universe')->ids())->toBe([$entryId]);
})->with(['live' => false, 'trashed' => true]);

it('replaces accented text in a searchable field', function () {
    $entry = Entry::factory()
        ->withField('body', PlainText::class, value: 'Un Éclair')
        ->createElementWithFields(['title' => 'Menu'])->element;

    new FindAndReplace('Éclair', 'Croissant')->handle();

    expect(EntryElement::findOne($entry->id)->getFieldValue('body'))->toBe('Un Croissant')
        ->and(EntryElement::find()->search('body:Croissant')->ids())->toBe([$entry->id]);
});

it('yields between replacements when indexing uses up the batch timeout', function () {
    Queue::fake();
    $first = Entry::factory()->title('Sunflower')->create()->getKey();
    $second = Entry::factory()->title('Sunflower seeds')->create()->getKey();
    $job = new FindAndReplace('Sunflower', 'Bluebell');
    Event::listen(KeywordsIndexing::class, function () use ($job) {
        $job->timeout = 0;
    });

    $job->handle();

    expect(EntryElement::find()->search('title:Bluebell')->ids())->toBe([$first])
        ->and(EntryElement::findOne($second)->title)->toBe('Sunflower seeds');

    Queue::pushed(FindAndReplace::class)->sole()->handle();
    expect(EntryElement::findOne($second)->title)->toBe('Bluebell seeds');
});

it('allows a second connection to cancel a job before the next batch', function () {
    Queue::fake();
    $first = Entry::factory()->title('Sunflower')->create()->getKey();
    $second = Entry::factory()->title('Sunflower seeds')->create()->getKey();
    app(JobProgress::class)->queued('replace-job', 'Replacing titles');
    DB::commit();

    $config = DB::connection()->getConfig();
    $config['busy_timeout'] = 0;
    config()->set('database.connections.canceller', $config);
    $job = new FindAndReplace('Sunflower', 'Bluebell');
    $cancel = fn () => DB::usingConnection('canceller', fn () => app(JobProgress::class)->cancel('replace-job'));
    if (DB::isSqlite()) {
        // Simulate slow indexing and cancel as soon as SQLite allows another writer.
        Event::listen(KeywordsIndexing::class, function () {
            Date::setTestNow(now()->addSeconds(2));
        });
        Event::listen(TransactionCommitted::class, function () use ($cancel) {
            if (DB::transactionLevel() === 0) {
                $cancel();
            }
        });
    } else {
        $job->batchSize = 1;
        Event::listen(KeywordsIndexing::class, $cancel);
    }

    $job->setJob(new class extends FakeJob
    {
        public function uuid(): string
        {
            return 'replace-job';
        }
    });
    try {
        $job->handle();
    } finally {
        Date::setTestNow();
        DB::purge('canceller');
    }

    expect(app(JobProgress::class)->exists('replace-job'))->toBeFalse()
        ->and(EntryElement::findOne($first)->title)->toBe(DB::isSqlite() ? 'Bluebell' : 'Sunflower')
        ->and(EntryElement::findOne($second)->title)->toBe('Sunflower seeds');
    Queue::assertNotPushed(FindAndReplace::class);
})->skip(fn () => DB::connection()->getDatabaseName() === ':memory:');

it('does not repeat committed replacements when retrying a failed batch', function () {
    $first = Entry::factory()->title('Sunflower')->create()->getKey();
    $entry = Entry::factory()->indexed()->title('Sunflower seeds')->createElement();
    $payload = serialize(new FindAndReplace('Sunflower', 'Sunflower oil'));
    $lock = Cache::lock("searchindex:$entry->id:$entry->siteId", 30);
    expect($lock->get())->toBeTrue();
    try {
        expect(fn () => unserialize($payload)->handle())
            ->toThrow(RuntimeException::class, 'search index lock');
    } finally {
        $lock->release();
    }

    expect(EntryElement::findOne($entry->id)->title)->toBe('Sunflower seeds');
    unserialize($payload)->handle();
    expect(EntryElement::findOne($first)->title)->toBe('Sunflower oil')
        ->and(EntryElement::findOne($entry->id)->title)->toBe('Sunflower oil seeds');
});

it('keeps the index locked until the replacement commits or rolls back', function (bool $commit) {
    $entry = Entry::factory()->indexed()->title('Sunflower')->createElement();
    $lock = Cache::lock("searchindex:$entry->id:$entry->siteId", 30);

    DB::beginTransaction();
    try {
        new FindAndReplace('Sunflower', 'Bluebell')->handle();
        expect($lock->get())->toBeFalse();
    } finally {
        if ($commit) {
            DB::commit();
        } else {
            DB::rollBack();
        }
    }

    expect($lock->get())->toBeTrue();
    $lock->release();
})->with(['commit' => true, 'rollback' => false]);

it('rolls back the replacement if indexing fails', function () {
    $id = Entry::factory()->indexed()->title('Sunflower')->create()->getKey();
    Event::listen(KeywordsIndexing::class, fn () => throw new RuntimeException('Indexing failed'));

    expect(fn () => new FindAndReplace('Sunflower', 'Bluebell')->handle())
        ->toThrow(RuntimeException::class, 'Indexing failed');

    expect(EntryElement::findOne($id)->title)->toBe('Sunflower')
        ->and(EntryElement::find()->search('title:Sunflower')->ids())->toBe([$id]);
});

it('refreshes a matching Matrix owner again in a synchronous continuation', function () {
    $type = EntryType::factory()->withFieldLayout()->create(['handle' => 'flower', 'hasTitleField' => true]);
    $owner = Entry::factory()
        ->withField('flowers', Matrix::class, ['entryTypes' => [$type->getKey()]], value: [
            'new1' => ['type' => 'flower', 'title' => 'Sunflower seeds'],
        ])
        ->createElementWithFields(['title' => 'Sunflower'])->element;

    $job = new FindAndReplace('Sunflower', 'Bluebell');
    $job->batchSize = 1;
    DB::transaction(fn () => dispatch_sync($job));

    expect(EntryElement::findOne($owner->id)->title)->toBe('Bluebell')
        ->and(EntryElement::find()->search('flowers:Bluebell')->ids())->toBe([$owner->id]);
});

it('updates search results for an entry and its draft when a shared nested entry changes', function () {
    $type = EntryType::factory()->withFieldLayout()->create(['handle' => 'flower', 'hasTitleField' => true]);
    $owner = Entry::factory()
        ->withField('flowers', Matrix::class, ['entryTypes' => [$type->getKey()]], value: [
            'new1' => ['type' => 'flower', 'title' => 'Sunflower'],
            'new2' => ['type' => 'flower', 'title' => 'Sunflower seeds'],
        ])
        ->createElementWithFields()->element;

    $draft = app(Drafts::class)->createDraft($owner);
    Search::indexElementAttributes($draft);
    $matches = fn (string $term) => EntryElement::find()->drafts(null)->search("flowers:$term")->ids();

    expect($matches('Sunflower'))->toEqualCanonicalizing([$owner->id, $draft->id]);

    $updates = [];
    Event::listen(KeywordsIndexing::class, function (KeywordsIndexing $event) use (&$updates) {
        if ($event->fieldId !== null) {
            $updates[] = $event->element->id;
        }
    });

    new FindAndReplace('Sunflower', 'Bluebell')->handle();

    expect($updates)->toEqualCanonicalizing([$owner->id, $draft->id])
        ->and($matches('Sunflower'))->toBeEmpty()
        ->and($matches('Bluebell'))->toEqualCanonicalizing([$owner->id, $draft->id]);
});

it('leaves content unchanged when the find string is empty', function () {
    $result = Entry::factory()
        ->withField('body', PlainText::class, value: 'Body text')
        ->createElementWithFields(['title' => 'Entry title']);
    $originalRow = DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $result->element->id)
        ->first(['title', 'content']);

    $updates = 0;
    DB::listen(function (QueryExecuted $query) use (&$updates) {
        if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, Table::ELEMENTS_SITES)) {
            $updates++;
        }
    });

    $job = new FindAndReplace(
        find: '',
        replace: 'something',
    );

    $job->handle();

    expect($updates)->toBe(0);

    $entry = EntryElement::findOne($result->element->id);

    expect($entry->title)->toBe('Entry title')
        ->and($entry->getFieldValue('body'))->toBe('Body text')
        ->and(DB::table(Table::ELEMENTS_SITES)
            ->where('elementId', $result->element->id)
            ->first(['title', 'content']))->toEqual($originalRow);
});

it('replaces every match once across batches when the replacement still matches', function () {
    Queue::fake();

    $entries = Entry::factory()->count(5)->create();
    $rowIds = DB::table(Table::ELEMENTS_SITES)
        ->whereIn('elementId', $entries->pluck('id'))
        ->orderBy('id')
        ->pluck('id');

    foreach ($rowIds as $i => $rowId) {
        DB::table(Table::ELEMENTS_SITES)->where('id', $rowId)->update(['title' => "foo $i"]);
    }

    $job = new FindAndReplace(
        find: 'foo',
        replace: 'foobar',
    );
    $job->batchSize = 2;
    $job->handle();

    $handled = 1;

    while ($handled < 10 && Queue::pushed(FindAndReplace::class)->count() >= $handled) {
        Queue::pushed(FindAndReplace::class)->get($handled - 1)->handle();
        $handled++;
    }

    expect($handled)->toBe(3)
        ->and(DB::table(Table::ELEMENTS_SITES)->whereIn('id', $rowIds)->orderBy('id')->pluck('title')->all())
        ->toBe($rowIds->keys()->map(fn (int $i) => "foobar $i")->all());
});

it('can replace with empty string', function () {
    Entry::factory()->create();
    $entry = EntryElement::find()->one();

    // Update the title to contain our search text
    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $entry->id)
        ->update(['title' => 'Remove This Word']);

    $job = new FindAndReplace(
        find: ' This',
        replace: '',
    );

    $job->handle();

    // Verify the replacement occurred
    $updated = DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $entry->id)
        ->first();

    expect($updated->title)->toBe('Remove Word');
});
