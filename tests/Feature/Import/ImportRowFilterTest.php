<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Import\EntryImporter;
use CraftCms\Cms\Import\Data\ImportPlan as ImportPlanData;
use CraftCms\Cms\Import\ImportRuns;
use CraftCms\Cms\Import\Jobs\Import as ImportJob;
use CraftCms\Cms\Import\Models\ImportRun;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\SystemMessage\Import\SystemMessageImporter;
use CraftCms\Cms\Tests\Support\ImportFixtures;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Bus::fake();

    $root = Aliases::get('@root');
    Aliases::set('@root', dirname(__DIR__, 3));
    $this->beforeApplicationDestroyed(fn () => Aliases::set('@root', $root));
});

it('imports only the items of a shared file that pass each step’s row filter, and counts the rest, even a null one, as skipped', function () {
    $news = ImportFixtures::entryTypeWithTitle(attrs: ['handle' => 'news', 'name' => 'News']);
    $article = ImportFixtures::entryTypeWithTitle(attrs: ['handle' => 'article', 'name' => 'Article']);
    Section::factory()->withEntryTypes($news, $article)->create(['handle' => 'blog', 'minAuthors' => 0]);
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();

    $step = fn (string $uid, string $entryType) => new EntryImporter([
        'uid' => $uid,
        'source' => 'tests/Fixtures/Import/entries-mixed-types.json',
        'settings' => [
            'site' => Sites::getPrimarySite()->handle,
            'section' => 'blog',
            'entryType' => $entryType,
            'map' => ['title' => 'title'],
            'rowFilter' => ['key' => 'type', 'values' => $entryType],
        ],
    ]);
    $importPlan = new ImportPlanData(['name' => 'Blog', 'handle' => 'blog', 'uid' => 'plan-uid', 'steps' => [$step('news-step', 'news'), $step('article-step', 'article')]]);
    app(ImportRuns::class)->start($importPlan, 'run-id', null, null);

    foreach (['news-step', 'article-step'] as $stepUid) {
        [$job] = new ImportJob($importPlan, $stepUid, 'run-id')->withFakeBatch();
        $job->handle();
    }

    $steps = ImportRun::query()->where('uid', 'run-id')->sole()->steps;
    $titles = fn (int $typeId) => Entry::find()->section('blog')->typeId($typeId)->status(null)->orderBy('title')->collect()->pluck('title')->all();

    expect($titles($news->id))->toBe(['Launch day', 'Second launch'])
        ->and($titles($article->id))->toBe(['How we built it'])
        ->and($steps['news-step']['counts'])->toBe(['created' => 2, 'updated' => 0, 'unchanged' => 0, 'skipped' => 2, 'failed' => 0])
        ->and($steps['article-step']['counts'])->toBe(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'skipped' => 3, 'failed' => 0]);
});

it('compares an item’s value with the filter values as a string, reaching into nested data', function (array $rowFilter, mixed $item, bool $passes) {
    expect(new SystemMessageImporter(['settings' => ['rowFilter' => $rowFilter]])->matchesRowFilter($item))->toBe($passes);
})->with([
    'a number' => [['key' => 'id', 'values' => ['7']], ['id' => 7], true],
    'a number given as one' => [['key' => 'id', 'values' => 7], ['id' => '7'], true],
    'true' => [['key' => 'featured', 'values' => ['true']], ['featured' => true], true],
    'false' => [['key' => 'featured', 'values' => ['true']], ['featured' => false], false],
    'nested data' => [['key' => 'meta.type', 'values' => ['news', 'events']], ['meta' => ['type' => 'events']], true],
    'a key with a dot in it' => [['key' => 'meta.type', 'values' => ['news']], ['meta.type' => 'news'], true],
    'another value' => [['key' => 'type', 'values' => ['news']], ['type' => 'News'], false],
    'a missing key' => [['key' => 'type', 'values' => ['news']], ['title' => 'news'], false],
    'a list' => [['key' => 'type', 'values' => ['news']], ['type' => ['news']], false],
    'no filter' => [['key' => ' ', 'values' => []], 'not an item', true],
]);

it('requires both a key and values for a row filter', function (array $rowFilter, string $attribute, string $message) {
    $importer = new SystemMessageImporter(['settings' => ['rowFilter' => $rowFilter]]);

    expect(fn () => $importer->validateSettings())->toThrow(
        fn (ValidationException $e) => expect($e->errors())->toBe([$attribute => [$message]]),
    );
})->with([
    'no values' => [['key' => 'type', 'values' => ['', ' ']], 'settings.rowFilter.values', 'Enter at least one value to import items with.'],
    'no key' => [['values' => ['news']], 'settings.rowFilter.key', 'Enter the key to filter items by.'],
]);
