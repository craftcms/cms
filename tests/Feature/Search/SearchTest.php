<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Search\Events\KeywordsIndexing;
use CraftCms\Cms\Search\Events\SearchPerformed;
use CraftCms\Cms\Search\Events\SearchResultsResolving;
use CraftCms\Cms\Search\Events\SearchScoresResolving;
use CraftCms\Cms\Search\Events\SearchStarting;
use CraftCms\Cms\Search\Jobs\UpdateSearchIndex;
use CraftCms\Cms\Search\SearchQuery;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Search;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Query;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

function createIndexedEntry(string $title, ?string $slug = null): EntryModel
{
    $factory = EntryModel::factory()
        ->indexed()
        ->title($title);

    if ($slug !== null) {
        $factory = $factory->slug($slug);
    }

    return $factory->create();
}

/** @return array{0: Entry, 1: Entry} */
function createEntriesWithMultiInstanceField(): array
{
    $field = Field::factory()->create(['type' => PlainText::class, 'handle' => 'body', 'searchable' => true]);
    $fieldLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'summary']),
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'teaser']),
    ]);

    return array_map(function (array $values) use ($fieldLayout) {
        $entry = EntryModel::factory()->withFieldLayout($fieldLayout)->createElement();
        $entry->setFieldValues($values);
        Elements::saveElement($entry);
        Search::indexElementAttributes($entry);

        return $entry;
    }, [
        ['summary' => 'apple', 'teaser' => 'pear'],
        ['summary' => 'pear', 'teaser' => 'apple'],
    ]);
}

function replaceWithLegacySearchIndexRow(Entry $entry, string $keywords): void
{
    DB::table(Table::SEARCHINDEX)
        ->where('elementId', $entry->id)
        ->where('attribute', 'field')
        ->delete();
    DB::table(Table::SEARCHINDEX)->insert([
        'elementId' => $entry->id,
        'attribute' => 'field',
        'fieldId' => (string) $entry->getFieldLayout()->getCustomFields()[0]->id,
        'layoutElementUid' => '0',
        'siteId' => $entry->siteId,
        'keywords' => " $keywords ",
        ...(DB::isPgsql() ? ['keywords_vector' => " $keywords "] : []),
    ]);
}

/** @return array<string, string> */
function indexedFieldKeywords(Entry $entry): array
{
    return DB::table(Table::SEARCHINDEX)
        ->where('elementId', $entry->id)
        ->where('attribute', 'field')
        ->get(['layoutElementUid', 'keywords'])
        ->mapWithKeys(fn (object $row) => [trim($row->layoutElementUid) => trim($row->keywords)])
        ->all();
}

describe('indexElementAttributes', function (): void {
    test('retries only standalone deadlocks when indexing keywords', function (string $title, bool $inTransaction, string $message, bool $retry): void {
        $entry = EntryModel::factory()->title($title)->createElement();
        if (! $inTransaction) {
            DB::rollBack();
        }

        Sleep::fake();
        $failed = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failed, $message): void {
            if (! $failed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, Table::SEARCHINDEX)) {
                $failed = true;
                throw new QueryException('mysql', $sql, $bindings, new PDOException($message));
            }
        });

        $rows = DB::table(Table::SEARCHINDEX)->where('elementId', $entry->id);
        try {
            if ($retry) {
                Search::indexElementAttributes($entry);
                expect($failed)->toBeTrue();
                expect((clone $rows)->where('attribute', 'title')->value('keywords'))->toBe(' orchard ');
            } else {
                expect(fn () => Search::indexElementAttributes($entry))->toThrow(QueryException::class, $message);
                expect($rows->exists())->toBeFalse();
            }
        } finally {
            $rows->delete();
        }
    })->with([
        'standalone' => ['Orchard', false, 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', true],
        'in a transaction' => ['Orchard', true, 'Deadlock found when trying to get lock', false],
        'deadlock in keywords only' => ['Breaking the deadlock', false, 'Duplicate entry', false],
    ]);

    test('indexes element title in the search index', function (): void {
        $entry = createIndexedEntry('Hello World');

        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->where('attribute', 'title')
            ->exists()
        )->toBeTrue();
    });

    test('indexes element slug in the search index', function (): void {
        $entry = createIndexedEntry('Hello World', 'hello-world');

        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->where('attribute', 'slug')
            ->exists()
        )->toBeTrue();
    });

    test('indexes each instance of a multi-instance field separately', function (): void {
        [$entry] = createEntriesWithMultiInstanceField();
        $layoutElements = collect($entry->getFieldLayout()->getCustomFields())
            ->mapWithKeys(fn (FieldInterface $field) => [$field->handle => $field->layoutElement->uid]);

        $keywords = DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->where('attribute', 'field')
            ->pluck('keywords', 'layoutElementUid')
            ->map(fn (string $keywords) => trim($keywords));

        expect($keywords->all())->toEqualCanonicalizing([
            $layoutElements['summary'] => 'apple',
            $layoutElements['teaser'] => 'pear',
        ]);
    });

    test('reindexes every instance of a field when one instance is reindexed', function (): void {
        [$entry] = createEntriesWithMultiInstanceField();
        $entry->setFieldValues(['summary' => 'plum', 'teaser' => 'fig']);

        Search::indexElementAttributes($entry, ['summary']);

        expect(array_values(indexedFieldKeywords($entry)))->toEqualCanonicalizing(['plum', 'fig']);
    });

    test('keeps legacy keywords for fields that aren’t being reindexed', function (): void {
        [$entry] = createEntriesWithMultiInstanceField();
        replaceWithLegacySearchIndexRow($entry, 'apple pear');

        Search::indexElementAttributes($entry, []);

        expect(indexedFieldKeywords($entry))->toBe(['0' => 'apple pear']);
    });

    test('replaces legacy keywords when their field is reindexed', function (): void {
        [$entry] = createEntriesWithMultiInstanceField();
        replaceWithLegacySearchIndexRow($entry, 'apple pear');

        Search::indexElementAttributes($entry, ['summary']);

        expect(indexedFieldKeywords($entry))->not->toHaveKey('0')
            ->and(array_values(indexedFieldKeywords($entry)))->toEqualCanonicalizing(['apple', 'pear']);
    });

    test('replaces existing index data on re-index', function (): void {
        $entry = createIndexedEntry('Original Title');

        $entry->element->siteSettings->first()->update(['title' => 'Updated Title']);
        $element = Elements::getElementById($entry->id);
        Search::indexElementAttributes($element);

        $keywords = DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->where('attribute', 'title')
            ->value('keywords');

        expect($keywords)->toContain('updated title');
        expect($keywords)->not->toContain('original title');
    });

    test('doesn’t delete keywords when indexing an element that has none yet', function (): void {
        $entry = createIndexedEntry('Hello World');
        DB::table(Table::SEARCHINDEX)->where('elementId', $entry->id)->delete();

        $deletes = [];
        DB::listen(function ($query) use (&$deletes): void {
            if (preg_match('/^\s*delete from [`"]?'.preg_quote(DB::getTablePrefix(), '/').Table::SEARCHINDEX.'[`"]?\s/i', $query->sql)) {
                $deletes[] = $query->sql;
            }
        });

        Search::indexElementAttributes(Elements::getElementById($entry->id));

        // A delete that matches nothing can take a gap lock on MySQL and deadlock against other transactions
        // inserting keywords for their own new elements
        expect($deletes)->toBe([])
            ->and(DB::table(Table::SEARCHINDEX)
                ->where('elementId', $entry->id)
                ->where('attribute', 'title')
                ->value('keywords'))->toContain('hello world');
    });

    test('replaces keywords another process indexed after checking for existing ones', function (): void {
        $entry = createIndexedEntry('Hello World');
        DB::table(Table::SEARCHINDEX)->where('elementId', $entry->id)->delete();

        // Within a MySQL transaction, the check reads a snapshot that can miss keywords another process
        // indexed since, so they show up only once the check has run
        $indexedElsewhere = false;
        DB::listen(function ($query) use ($entry, &$indexedElsewhere): void {
            if (! $indexedElsewhere && preg_match('/^\s*select exists\(select \* from [`"]?'.preg_quote(DB::getTablePrefix(), '/').Table::SEARCHINDEX.'[`"]?\s/i', $query->sql)) {
                $indexedElsewhere = true;
                DB::table(Table::SEARCHINDEX)->insert([
                    'elementId' => $entry->id,
                    'attribute' => 'title',
                    'fieldId' => '0',
                    'layoutElementUid' => '0',
                    'siteId' => Sites::getPrimarySite()->id,
                    'keywords' => ' stale title ',
                ]);
            }
        });

        Search::indexElementAttributes(Elements::getElementById($entry->id));

        expect($indexedElsewhere)->toBeTrue()
            ->and(DB::table(Table::SEARCHINDEX)
                ->where('elementId', $entry->id)
                ->where('attribute', 'title')
                ->pluck('keywords')
                ->all())->toBe([' hello world ']);
    })->skip(fn () => DB::isPgsql(), 'PostgreSQL aborts the transaction on a failed statement, and reads committed rows anyway.');

    test('fires KeywordsIndexing event', function (): void {
        Event::fake([KeywordsIndexing::class]);

        createIndexedEntry('Test Entry');

        Event::assertDispatched(KeywordsIndexing::class);
    });

    test('KeywordsIndexing event can cancel indexing', function (): void {
        Event::listen(function (KeywordsIndexing $event): void {
            if ($event->attribute === 'title') {
                $event->isValid = false;
            }
        });

        $entry = createIndexedEntry('Test Entry');

        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->where('attribute', 'title')
            ->exists()
        )->toBeFalse();
    });

    test('KeywordsIndexing event can modify keywords', function (): void {
        Event::listen(function (KeywordsIndexing $event): void {
            if ($event->attribute === 'title') {
                $event->keywords = 'custom keywords';
            }
        });

        $entry = createIndexedEntry('Test Entry');

        $keywords = DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->where('attribute', 'title')
            ->value('keywords');

        expect($keywords)->toContain('custom keywords');
    });

    test('truncates multibyte keywords at a word boundary', function (): void {
        $word = str_repeat('語', 7);
        Event::listen(function (KeywordsIndexing $event) use ($word): void {
            if ($event->attribute === 'title') {
                $event->keywords = trim(str_repeat("$word ", 3000));
            }
        });

        $entry = createIndexedEntry('Test Entry');

        $keywords = DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->where('attribute', 'title')
            ->value('keywords');

        expect(strlen($keywords))->toBeLessThan(3000 * strlen("$word "))
            ->and($keywords)->toEndWith(' ')
            ->and(array_unique(array_filter(explode(' ', $keywords))))->toBe([1 => $word]);
    });

    test('indexes the element again after a failed index', function (): void {
        $entry = createIndexedEntry('Original Title');
        $entry->element->siteSettings->first()->update(['title' => 'Updated Title']);
        $element = Elements::getElementById($entry->id);

        Event::listen(KeywordsIndexing::class, fn () => throw new RuntimeException('Indexing failed'));

        expect(fn () => Search::indexElementAttributes($element))->toThrow(RuntimeException::class);

        Event::forget(KeywordsIndexing::class);
        Search::indexElementAttributes($element);

        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->where('attribute', 'title')
            ->value('keywords')
        )->toContain('updated title');
    });

    test('indexes with specific field handles', function (): void {
        $entry = createIndexedEntry('Test Entry');

        $element = Elements::getElementById($entry->id);
        $result = Search::indexElementAttributes($element, ['nonExistentField']);

        expect($result)->toBeTrue();
    });
});

describe('searchElements', function (): void {
    test('finds elements by title', function (): void {
        $entry1 = createIndexedEntry('Unique Searchable Title');
        $entry2 = createIndexedEntry('Something Else Entirely');

        $query = entryQuery()->search('Unique Searchable');

        expect($query->count())->toBe(1);
        expect($query->one()->id)->toBe($entry1->id);
    });

    test('deleting a field removes its keywords from search results', function (): void {
        $field = new PlainText(['name' => 'Summary', 'handle' => 'summary', 'searchable' => true]);
        expect(Fields::saveField($field))->toBeTrue();

        $entry = EntryModel::factory()
            ->withFieldLayout(FieldLayout::factory()->forField($field))
            ->title('Orchard')
            ->createElement();
        $entry->setFieldValue('summary', 'Apricot');
        Search::indexElementAttributes($entry);

        expect(entryQuery()->search('apricot')->ids())->toBe([$entry->id]);
        expect(Fields::deleteField($field))->toBeTrue();
        expect(entryQuery()->search('apricot')->ids())->toBeEmpty()
            ->and(entryQuery()->search('orchard')->ids())->toBe([$entry->id]);
    });

    test('deleting a nested field removes its keywords from the owner’s search results', function (bool $archived, bool $disableSearch): void {
        $field = new PlainText(['name' => 'Summary', 'handle' => 'summary', 'searchable' => true]);
        expect(Fields::saveField($field))->toBeTrue();
        $block = EntryType::factory()->withFieldLayout(FieldLayout::factory()->forField($field))
            ->create(['handle' => 'block', 'hasTitleField' => false, 'titleFormat' => 'Orchard']);
        $matrix = Field::factory()->create([
            'handle' => 'blocks',
            'type' => Matrix::class,
            'searchable' => true,
            'settings' => ['entryTypes' => [$block->id]],
        ]);
        $owner = EntryModel::factory()->withFieldLayout(FieldLayout::factory()->forField($matrix))->createElement();
        $owner->archived = $archived;
        $owner->setFieldValue('blocks', ['new1' => ['type' => 'block', 'fields' => ['summary' => 'Apricot']]]);
        expect(Elements::saveElement($owner))->toBeTrue();
        $matches = fn (string $term) => entryQuery()->id($owner->id)->archived($archived)->search($term)->exists();
        expect($matches('apricot'))->toBeTrue();

        if ($disableSearch) {
            $field->searchable = false;
            expect(Fields::saveField($field))->toBeTrue();
        }

        expect(Fields::deleteField($field))->toBeTrue();
        expect($matches('apricot'))->toBeFalse()
            ->and($matches('orchard'))->toBeTrue();
    })->with([
        'live' => [false, false],
        'archived' => [true, false],
        'search disabled before deletion' => [false, true],
    ]);

    test('finds elements by a multi-instance field instance’s handle', function (): void {
        [, $entry2] = createEntriesWithMultiInstanceField();

        expect(entryQuery()->search('teaser:apple')->ids())->toBe([$entry2->id]);
    });

    test('matches keywords indexed before instances were indexed separately', function (): void {
        [, $entry2] = createEntriesWithMultiInstanceField();
        replaceWithLegacySearchIndexRow($entry2, 'pear apple');

        expect(entryQuery()->search('teaser:apple')->ids())->toBe([$entry2->id]);
    });

    test('scores a phrase of zeros matching keywords made only of zeros as 0', function (): void {
        $entry = createIndexedEntry('0 0');

        expect(Search::searchElements(entryQuery()->search('"0 0"')))->toBe(["$entry->id-".Sites::getPrimarySite()->id => 0]);
    });

    test('returns empty results for non-matching query', function (): void {
        createIndexedEntry('Hello World');

        expect(entryQuery()->search('zzzznonexistent')->count())->toBe(0);
    });

    test('ignores terms that are empty after normalization when subLeft is enabled', function (string $query, array $expected): void {
        $entries = [
            'hello' => createIndexedEntry('Hello World'),
            'other' => createIndexedEntry('Something Else'),
        ];

        $ids = entryQuery()->search(['query' => $query, 'subLeft' => true])->ids();

        expect($ids)->toEqualCanonicalizing(array_map(fn (string $key) => $entries[$key]->id, $expected));
    })->with([
        'punctuation' => ['&', []],
        'empty phrase' => ['""', []],
        'punctuation in an OR group' => ['hello OR &', ['hello']],
        'explicit attribute wildcard' => ['title:*', ['hello', 'other']],
    ]);

    test('matches quoted wildcards in exact attribute terms', function (string $query, array $expected): void {
        $entries = [
            'helloWorld' => createIndexedEntry('Hello World'),
            'helloThere' => createIndexedEntry('Hello There'),
            'otherWorld' => createIndexedEntry('Other World'),
        ];

        $ids = entryQuery()->search($query)->ids();

        expect($ids)->toEqualCanonicalizing(array_map(fn (string $key) => $entries[$key]->id, $expected));
    })->with([
        'exact phrase' => ['title::"hello world"', ['helloWorld']],
        'partial exact phrase' => ['title::"hello"', []],
        'quoted wildcard' => ['title::"*"', ['helloWorld', 'helloThere', 'otherWorld']],
        'quoted prefix wildcard' => ['title::"hello*"', ['helloWorld', 'helloThere']],
        'quoted suffix wildcard' => ['title::"*world"', ['helloWorld', 'otherWorld']],
    ]);

    test('finds elements by slug', function (): void {
        $entry = createIndexedEntry('My Title', 'my-custom-slug');

        expect(entryQuery()->search('custom slug')->count())->toBe(1);
    });

    test('scores title matches higher than slug matches', function (): void {
        $entry1 = createIndexedEntry('Alpha', 'searchterm');
        $entry2 = createIndexedEntry('Searchterm', 'something-else');

        $results = entryQuery()->search('searchterm')->orderByDesc('score')->get();

        expect($results)->toHaveCount(2);
        expect($results[0]->id)->toBe($entry2->id);
    });

    test('fires SearchStarting event', function (): void {
        createIndexedEntry('Test');

        Event::fake([SearchStarting::class]);

        $elementQuery = entryQuery()->search('Test');
        Search::searchElements($elementQuery);

        Event::assertDispatched(SearchStarting::class);
    });

    test('fires SearchResultsResolving event', function (): void {
        createIndexedEntry('Test');

        Event::fake([SearchResultsResolving::class]);

        $elementQuery = entryQuery()->search('Test');
        Search::searchElements($elementQuery);

        Event::assertDispatched(SearchResultsResolving::class);
    });

    test('fires SearchScoresResolving event', function (): void {
        createIndexedEntry('Test');

        Event::fake([SearchScoresResolving::class]);

        $elementQuery = entryQuery()->search('Test');
        Search::searchElements($elementQuery);

        Event::assertDispatched(SearchScoresResolving::class);
    });

    test('fires SearchPerformed event', function (): void {
        createIndexedEntry('Test');

        Event::fake([SearchPerformed::class]);

        $elementQuery = entryQuery()->search('Test');
        Search::searchElements($elementQuery);

        Event::assertDispatched(SearchPerformed::class);
    });

    test('SearchScoresResolving event can override scores', function (): void {
        $entry1 = createIndexedEntry('Apple');
        $entry2 = createIndexedEntry('Banana');

        $siteId = Sites::getCurrentSite()->id;
        $performedScores = null;

        Event::listen(function (SearchScoresResolving $event) use ($entry1, $entry2, $siteId): void {
            $event->scores = [
                "{$entry1->id}-{$siteId}" => 1,
                "{$entry2->id}-{$siteId}" => 100,
            ];
        });
        Event::listen(function (SearchPerformed $event) use (&$performedScores): void {
            $performedScores = $event->scores;
        });

        $results = entryQuery()->search('Apple')->orderByDesc('score')->get();

        expect($results)->toHaveCount(2)
            ->and($results[0]->id)->toBe($entry2->id)
            ->and(array_keys($performedScores))->toBe([
                "{$entry2->id}-{$siteId}",
                "{$entry1->id}-{$siteId}",
            ]);
    });

    test('SearchResultsResolving changes are scored and observed', function (): void {
        $entry1 = createIndexedEntry('Cherry');
        $entry2 = createIndexedEntry('Cherry Date');

        $siteId = Sites::getCurrentSite()->id;
        $performed = null;

        Event::listen(function (SearchResultsResolving $event) use ($entry2): void {
            $event->results = array_values(array_filter(
                $event->results,
                fn (array $result) => (int) $result['elementId'] === $entry2->id,
            ));
        });
        Event::listen(function (SearchPerformed $event) use (&$performed): void {
            $performed = $event;
        });

        $scores = Search::searchElements(entryQuery()->search('Cherry'));

        expect($scores)
            ->toHaveKey("{$entry2->id}-{$siteId}")
            ->not->toHaveKey("{$entry1->id}-{$siteId}")
            ->and(array_unique(array_column($performed->results, 'elementId')))->toBe([$entry2->id])
            ->and($performed->scores)->toBe($scores);
    });

    test('nested searches retain their own scoring terms', function (): void {
        createIndexedEntry('Alpha');
        createIndexedEntry('Alpha Beta');

        $expectedOuterScores = Search::searchElements(entryQuery()->search('Alpha'));
        $expectedNestedScores = Search::searchElements(entryQuery()->search('Beta'));
        $nestedScores = null;

        Event::listen(function (SearchResultsResolving $event) use (&$nestedScores): void {
            if ($event->query->getQuery() === 'Alpha') {
                $nestedScores = Search::searchElements(entryQuery()->search('Beta'));
            }
        });

        $outerScores = Search::searchElements(entryQuery()->search('Alpha'));

        expect($outerScores)->toBe($expectedOuterScores)
            ->and($nestedScores)->toBe($expectedNestedScores);
    });

    test('sequential searches retain their own scoring terms', function (): void {
        createIndexedEntry('Alpha');
        createIndexedEntry('Alpha Beta');

        $alphaScores = Search::searchElements(entryQuery()->search('Alpha'));
        $betaScores = Search::searchElements(entryQuery()->search('Beta'));

        expect(Search::searchElements(entryQuery()->search('Alpha')))->toBe($alphaScores)
            ->and(Search::searchElements(entryQuery()->search('Beta')))->toBe($betaScores);
    });

    test('search normalization follows the effective language', function (bool $reverse): void {
        $entries = [
            'de' => createIndexedEntry('maedchen', 'neutral'),
            'en' => createIndexedEntry('madchen', 'neutral'),
        ];
        $site = Site::find(Sites::getCurrentSite()->id);
        $languages = $reverse ? ['en', 'de', 'en'] : ['de', 'en', 'de'];

        foreach ($languages as $language) {
            $site->update(['language' => $language]);
            Sites::refreshSites();
            app()->setLocale($language === 'de' ? 'en' : 'de');
            $expected = ["{$entries[$language]->id}-{$site->id}" => 10000];

            expect(Search::searchElements(entryQuery()->siteId($site->id)->search('Mädchen')))->toBe($expected);
            app()->setLocale($language);

            foreach ([null, [$site->id]] as $siteId) {
                expect(Search::searchElements(entryQuery()->siteId($siteId)->search('Mädchen')))->toBe($expected);
            }
        }
    })->with([false, true]);

    test('failed nested searches do not clear outer scoring terms', function (): void {
        createIndexedEntry('Alpha');
        createIndexedEntry('Alpha Beta');

        $expectedScores = Search::searchElements(entryQuery()->search('Alpha'));
        $failedQuery = null;

        Event::listen(function (SearchResultsResolving $event) use (&$failedQuery): void {
            if ($event->query->getQuery() === 'Alpha') {
                $failedQuery = Search::createDbQuery('', entryQuery());
            }
        });

        $scores = Search::searchElements(entryQuery()->search('Alpha'));

        expect($failedQuery)->toBeFalse()
            ->and($scores)->toBe($expectedScores);
    });

    test('concurrent searches retain their own scoring terms', function (): void {
        createIndexedEntry('Alpha');
        createIndexedEntry('Alpha Beta');

        $expectedScores = Search::searchElements(entryQuery()->search('Alpha'));
        $searchFiber = null;

        Event::listen(function (SearchResultsResolving $event) use (&$searchFiber): void {
            if ($event->query->getQuery() === 'Alpha' && Fiber::getCurrent() === $searchFiber) {
                Fiber::suspend();
            }
        });

        $searchFiber = new Fiber(fn () => Search::searchElements(entryQuery()->search('Alpha')));
        $searchFiber->start();

        Search::searchElements(entryQuery()->search('Beta'));
        $searchFiber->resume();

        expect($searchFiber->getReturn())->toBe($expectedScores);
    });
});

describe('normalizeSearchQuery', function (): void {
    test('returns SearchQuery as-is', function (): void {
        $searchQuery = new SearchQuery('foo');
        $result = Search::normalizeSearchQuery($searchQuery);

        expect($result)->toBe($searchQuery);
    });

    test('converts string to SearchQuery', function (): void {
        $result = Search::normalizeSearchQuery('foo bar');

        expect($result)->toBeInstanceOf(SearchQuery::class);
        expect($result->getQuery())->toBe('foo bar');
    });

    test('converts array with query key to SearchQuery', function (): void {
        $result = Search::normalizeSearchQuery([
            'query' => 'foo bar',
            'subLeft' => true,
        ]);

        expect($result)->toBeInstanceOf(SearchQuery::class);
        expect($result->getQuery())->toBe('foo bar');

        $tokens = $result->getTokens();
        expect($tokens[0]->subLeft)->toBeTrue();
    });
});

describe('createDbQuery', function (): void {
    test('returns a query builder for valid search', function (): void {
        createIndexedEntry('Findable Entry');

        $query = Search::createDbQuery('Findable', entryQuery());

        expect($query)->not->toBeFalse();
    });

    test('returns false for empty search tokens', function (): void {
        $query = Search::createDbQuery('', entryQuery());

        expect($query)->toBeFalse();
    });

    test('supports terms with quotes via bound parameters', function (): void {
        createIndexedEntry("John's Favorite Entry");

        expect(entryQuery()->search("John's")->count())->toBe(1);
    });
});

describe('queueIndexElement', function (): void {
    test('dispatches UpdateSearchIndex job to queue', function (): void {
        Queue::fake();

        $entry = EntryModel::factory()->create();
        $element = Elements::getElementById($entry->id);

        Search::queueIndexElement($element, ['title']);

        Queue::assertPushed(UpdateSearchIndex::class);
    });

    test('creates a search index queue record', function (): void {
        Queue::fake();

        $entry = EntryModel::factory()->create();
        $element = Elements::getElementById($entry->id);

        Search::queueIndexElement($element, ['title', 'slug']);

        expect(DB::table(Table::SEARCHINDEXQUEUE)
            ->where('elementId', $entry->id)
            ->exists()
        )->toBeTrue();

        expect(DB::table(Table::SEARCHINDEXQUEUE_FIELDS)
            ->whereIn('fieldHandle', ['title', 'slug'])
            ->count()
        )->toBe(2);
    });
});

describe('indexElementIfQueued', function (): void {
    test('updates the indexed title of an archived entry', function (): void {
        $entry = entryQuery()->id(createIndexedEntry('Sunflower')->id)->firstOrFail();
        $entry->archived = true;
        expect(Elements::saveElement($entry))->toBeTrue();
        expect(entryQuery()->archived()->search('title:Sunflower')->ids())->toBe([$entry->id]);

        Queue::fake();
        $entry->updateSearchIndexImmediately = false;
        $entry->title = 'Bluebell';
        expect(Elements::saveElement($entry))->toBeTrue();

        Search::indexElementIfQueued($entry->id, $entry->siteId, Entry::class);

        expect(entryQuery()->archived()->search('title:Bluebell')->ids())->toBe([$entry->id])
            ->and(entryQuery()->archived()->search('title:Sunflower')->ids())->toBeEmpty();
    });

    test('indexes element when queued', function (): void {
        $entry = EntryModel::factory()->create();
        $entry->element->siteSettings->first()->update(['title' => 'Queued Entry']);

        $siteId = Sites::getCurrentSite()->id;

        $jobId = DB::table(Table::SEARCHINDEXQUEUE)->insertGetId([
            'elementId' => $entry->id,
            'siteId' => $siteId,
            'reserved' => false,
        ]);

        DB::table(Table::SEARCHINDEXQUEUE_FIELDS)->insert([
            'jobId' => $jobId,
            'fieldHandle' => 'title',
        ]);

        Search::indexElementIfQueued($entry->id, $siteId, Entry::class);

        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->exists()
        )->toBeTrue();

        expect(DB::table(Table::SEARCHINDEXQUEUE)
            ->where('id', $jobId)
            ->exists()
        )->toBeFalse();
    });

    test('does nothing when element is not queued', function (): void {
        Search::indexElementIfQueued(99999, 1);

        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', 99999)
            ->exists()
        )->toBeFalse();
    });

    test('processes reserved jobs only once their worker abandoned them', function (?int $reservedSecondsAgo, bool $indexed): void {
        $entry = EntryModel::factory()->create();
        $siteId = Sites::getCurrentSite()->id;

        DB::table(Table::SEARCHINDEXQUEUE)->insert([
            'elementId' => $entry->id,
            'siteId' => $siteId,
            'reserved' => true,
            'dateReserved' => $reservedSecondsAgo === null ? null : Query::prepareDateForDb(now()->subSeconds($reservedSecondsAgo)),
        ]);

        Search::indexElementIfQueued($entry->id, $siteId, Entry::class);

        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->exists()
        )->toBe($indexed);
    })->with([
        'reserved just now' => [10, false],
        'reserved over 5 minutes ago' => [301, true],
        'reserved before reservations were dated' => [null, true],
    ]);
});

describe('deleteOrphanedIndexes', function (): void {
    test('removes search index rows for non-existent elements', function (): void {
        $entry = createIndexedEntry('Valid Entry');

        $orphanedRow = [
            'elementId' => 999999,
            'attribute' => 'title',
            'fieldId' => '0',
            'siteId' => Sites::getCurrentSite()->id,
            'keywords' => ' orphaned ',
        ];

        if (DB::connection()->isPgsql()) {
            $orphanedRow['keywords_vector'] = 'orphaned';
        }

        DB::table(Table::SEARCHINDEX)->insert($orphanedRow);

        $countBefore = DB::table(Table::SEARCHINDEX)->count();

        Search::deleteOrphanedIndexes();

        expect(DB::table(Table::SEARCHINDEX)->count())->toBe($countBefore - 1);
        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', 999999)
            ->exists()
        )->toBeFalse();
        expect(DB::table(Table::SEARCHINDEX)
            ->where('elementId', $entry->id)
            ->exists()
        )->toBeTrue();
    });
});

describe('deleteOrphanedIndexJobs', function (): void {
    test('removes search index queue rows for non-existent elements', function (): void {
        $entry = EntryModel::factory()->create();

        DB::table(Table::SEARCHINDEXQUEUE)->insert([
            'elementId' => $entry->id,
            'siteId' => 1,
            'reserved' => false,
        ]);

        DB::table(Table::SEARCHINDEXQUEUE)->insert([
            'elementId' => 999999,
            'siteId' => 1,
            'reserved' => false,
        ]);

        Search::deleteOrphanedIndexJobs();

        expect(DB::table(Table::SEARCHINDEXQUEUE)
            ->where('elementId', $entry->id)
            ->exists()
        )->toBeTrue();
        expect(DB::table(Table::SEARCHINDEXQUEUE)
            ->where('elementId', 999999)
            ->exists()
        )->toBeFalse();
    });
});

describe('shouldCallSearchElements', function (): void {
    test('returns false by default', function (): void {
        expect(Search::shouldCallSearchElements(entryQuery()))->toBeFalse();
    });
});
