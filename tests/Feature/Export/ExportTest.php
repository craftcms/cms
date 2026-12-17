<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Export\EntryExportSource;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Export\Formats\Xlsx;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Sources\QueryExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Export;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Export\UserExportSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;

beforeEach(function () {
    actingAs(User::findOne());
});

function exportJson(ExportSource $source, ...$options): array
{
    $stream = fopen('php://memory', 'w+b');
    Export::write($source, 'json', $stream, ...$options);
    rewind($stream);

    return json_decode(stream_get_contents($stream), true, flags: JSON_THROW_ON_ERROR);
}

it('exports authors, parents and related entries by readable keys by default, or by the attribute chosen', function () {
    $structure = Structure::factory()->create();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'handle' => 'pages',
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);
    Sections::refreshSections();
    $related = EntryModel::factory()->createElement(['title' => 'Related']);
    $parent = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Parent']);
    $child = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withField('relatedEntries', Entries::class, value: [$related->id])
        ->createElementWithFields(['title' => 'Child'])
        ->element;
    Structures::appendToRoot($structure->id, $parent);
    Structures::append($structure->id, $child, $parent);
    $author = User::findOne();
    $child = Entry::find()->id($child->id)->one();
    $child->setAuthorIds([$author->id]);
    expect(Elements::saveElement($child))->toBeTrue();

    $source = new EntryExportSource(['section' => 'pages']);
    $columns = ['title', 'authors', 'parent', 'relatedEntries'];

    expect(exportJson($source, $columns))->toBe([
        ['title' => 'Parent', 'authors' => [], 'parent' => null, 'relatedEntries' => []],
        ['title' => 'Child', 'authors' => [$author->username], 'parent' => 'Parent', 'relatedEntries' => ['Related']],
    ])->and(exportJson($source, $columns, columnSettings: [
        'authors' => ['exportAs' => 'uid'],
        'parent' => ['exportAs' => 'uid'],
        'relatedEntries' => ['exportAs' => 'uid'],
    ])[1])->toBe([
        'title' => 'Child',
        'authors' => [$author->uid],
        'parent' => $parent->uid,
        'relatedEntries' => [$related->uid],
    ]);
});

it('exports unpublished drafts only when they are included', function () {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    Sections::refreshSections();
    EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Published']);
    $draft = new Entry([
        'sectionId' => $section->id,
        'typeId' => $entryType->id,
        'title' => 'Unpublished draft',
    ]);
    expect(app(Drafts::class)->saveElementAsDraft($draft, User::findOne()->id))->toBeTrue();

    expect(exportJson(new EntryExportSource(['section' => 'news']), ['title', 'draft']))
        ->toBe([['title' => 'Published']])
        ->and(exportJson(new EntryExportSource(['section' => 'news', 'includeDrafts' => true, 'orderBy' => 'title desc']), ['title', 'draft']))
        ->toBe([
            ['title' => 'Unpublished draft', 'draft' => true],
            ['title' => 'Published', 'draft' => false],
        ]);
});

it('exports only the user columns the source declares and the user field layout adds', function () {
    $rows = exportJson(new UserExportSource);

    expect(array_keys($rows[0]))->toBe([
        'id', 'uid', 'status', 'enabled', 'dateCreated', 'dateUpdated',
        'username', 'email', 'firstName', 'lastName', 'groups', 'admin', 'lastLoginDate', 'addresses',
        'fullName',
    ]);
});

it('lets a transformer reshape rows, and takes the headers from its rows', function () {
    EntryModel::factory()->createElement(['title' => 'Hello', 'slug' => 'hello']);
    $transformer = new class extends BaseExportTransformer
    {
        public function transform(array $row, mixed $item, ExportSource $source): array
        {
            return ['heading' => strtoupper($row['title']), 'link' => "/blog/{$item->slug}"];
        }
    };
    $stream = fopen('php://memory', 'w+b');

    Export::write(new EntryExportSource, 'csv', $stream, ['title'], transformer: $transformer);
    rewind($stream);

    expect(stream_get_contents($stream))->toBe("heading,link\nHELLO,/blog/hello\n");
});

it('exports a query builder with the keys of its first row as columns', function () {
    DB::table(Table::SYSTEMMESSAGES)->insert([
        ['language' => 'en-US', 'key' => 'welcome', 'subject' => 'Hi', 'body' => 'Welcome', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => 'a'],
        ['language' => 'en-US', 'key' => 'goodbye', 'subject' => 'Bye', 'body' => 'Farewell', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => 'b'],
    ]);

    $source = new QueryExportSource(fn () => DB::table(Table::SYSTEMMESSAGES)->select(['key', 'subject'])->orderBy('key'));

    expect(exportJson($source))->toBe([
        ['key' => 'goodbye', 'subject' => 'Bye'],
        ['key' => 'welcome', 'subject' => 'Hi'],
    ]);
});

it('refuses download responses with more xlsx rows than the limit, but not csv ones', function () {
    $source = fn () => new QueryExportSource(fn () => array_map(fn (int $id) => ['id' => $id], range(1, Xlsx::ROW_LIMIT + 1)));

    expect(fn () => Export::response($source(), 'xlsx'))->toThrow(OverflowException::class)
        ->and(Export::response($source(), 'csv')->getStatusCode())->toBe(200);
});

it('exports the entries of a section to a file from the command line', function () {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    Sections::refreshSections();
    EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => '=Breaking']);
    EntryModel::factory()->createElement(['title' => 'Elsewhere']);
    $path = sys_get_temp_dir().'/export-command-test.csv';

    artisan('craft:export:entries', [
        '--section' => 'news',
        '--columns' => 'title,section',
        '--output' => $path,
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect(file_get_contents($path))->toBe("Title,Section\n\"\t=Breaking\",news\n");
    File::delete($path);
});
