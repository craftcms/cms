<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Export\EntryExportSource;
use CraftCms\Cms\Entry\Import\EntryImporter;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\ExportWarnings;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Import\Import;
use CraftCms\Cms\Import\ImportHelper;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Export;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Tests\Support\ImportFixtures;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\UrlValidator\UrlValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    actingAs(User::findOne());

    config()->set('filesystems.disks.craft-format-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/craft-format'),
        'url' => 'https://cdn.example.test/files',
    ]);
    Storage::disk('craft-format-disk')->deleteDirectory('');
    $this->volume = Volume::factory()->create([
        'handle' => 'media',
        'disk' => 'craft-format-disk',
        'hasUrls' => true,
        'fieldLayoutId' => FieldLayout::factory()->create(['type' => Asset::class])->id,
    ]);
    $rootFolder = Folders::getRootFolderByVolumeId($this->volume->id);
    $this->asset = AssetModel::factory()->createElement([
        'volumeId' => $this->volume->id,
        'folderId' => $rootFolder->id,
        'filename' => 'photo.txt',
        'kind' => 'text',
    ]);
    Storage::disk('craft-format-disk')->put('photo.txt', 'photo contents');

    $photos = Field::factory()->create([
        'handle' => 'photos',
        'type' => AssetsField::class,
        'settings' => ['defaultUploadLocationSource' => "volume:{$this->volume->uid}"],
    ]);
    $related = Field::factory()->create(['handle' => 'related', 'type' => Entries::class]);
    $link = Field::factory()->create(['handle' => 'link', 'type' => Entries::class]);
    $blocks = ImportFixtures::matrixField('blocks', [ImportFixtures::blockEntryType('text', [ImportFixtures::plainTextField('body'), $link])]);
    Fields::refreshFields();

    $entryType = ImportFixtures::entryTypeWithTitle([
        new CustomField(config: ['fieldUid' => $photos->uid]),
        new CustomField(config: ['fieldUid' => $related->uid]),
        new CustomField(config: ['fieldUid' => $blocks->uid]),
    ], ['handle' => 'page', 'name' => 'Page']);
    $structure = Structure::factory()->create();
    $this->section = Section::factory()->withEntryTypes($entryType)->create([
        'handle' => 'pages',
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
        'minAuthors' => 0,
    ]);
    Sections::refreshSections();

    $this->author = UserModel::factory()->createElement(['username' => 'jo', 'email' => 'jo@example.com']);

    $newEntry = function (string $title, array $fields = []) use ($entryType): Entry {
        $entry = new Entry(['sectionId' => $this->section->id, 'typeId' => $entryType->id, 'title' => $title, 'slug' => Str::slug($title)]);
        $entry->setAuthorIds([$this->author->id]);
        $entry->setFieldValues($fields);

        return $entry;
    };

    $parent = $newEntry('About');
    expect(Elements::saveElement($parent))->toBeTrue();
    Structures::appendToRoot($structure->id, $parent);

    $child = $newEntry('Team', [
        'photos' => [$this->asset->id],
        'related' => [$parent->id],
        'blocks' => ['sortOrder' => ['new1'], 'entries' => ['new1' => ['type' => 'text', 'title' => 'Intro', 'fields' => ['body' => 'Hello', 'link' => [$parent->id]]]]],
    ]);
    expect(Elements::saveElement($child))->toBeTrue();
    Structures::append($structure->id, $child, $parent);

    $draft = $newEntry('Coming soon');
    expect(app(Drafts::class)->saveElementAsDraft($draft, $this->author->id))->toBeTrue();

    $this->exportFile = Path::temp('craft-format-'.bin2hex(random_bytes(4)).'.craft.json');
    $stream = fopen($this->exportFile, 'wb');
    Export::write(new EntryExportSource(['section' => 'pages', 'includeDrafts' => true]), 'craft.json', $stream);
    fclose($stream);
    $this->exported = json_decode(file_get_contents($this->exportFile), true, flags: JSON_THROW_ON_ERROR);
});

afterEach(function () {
    File::delete($this->exportFile);
    Storage::disk('craft-format-disk')->deleteDirectory('');
});

it('writes a header that suggests matching by readable keys, and items that refer to content by UID and a readable key, without IDs', function () {
    $header = $this->exported['craft'];
    $items = collect($this->exported['items'])->keyBy('title');
    $team = $items['Team'];

    expect($header)->toMatchArray([
        'formatVersion' => 1,
        'source' => 'entries',
        'site' => Sites::getPrimarySite()->handle,
        'section' => 'pages',
        'matchCriteria' => ['slug' => 'slug'],
    ])
        ->and($header['map'])->toMatchArray([
            'uid' => 'uid',
            'title' => 'title',
            'authorIds' => 'authors',
            'parentId' => 'parent',
            'saveAsDraft' => 'saveAsDraft',
            'related' => 'fields.related',
            'blocks' => ['text' => ['title' => 'fields.blocks.title', 'fields' => ['body' => 'fields.blocks.fields.body', 'link' => 'fields.blocks.fields.link']]],
        ])
        ->and($header['fieldSettings'])->toBe([
            'authorIds' => ['matchBy' => 'username'],
            'related' => ['matchBy' => 'slug'],
            'blocks' => ['text' => ['fields' => ['link' => ['matchBy' => 'slug']]]],
        ])
        ->and(str_contains(file_get_contents($this->exportFile), '"id"'))->toBeFalse()
        ->and($team['authors'])->toBe([['uid' => $this->author->uid, 'username' => 'jo']])
        ->and($team['parent'])->toBe(['uid' => $items['About']['uid'], 'slug' => 'about'])
        ->and($team['fields']['related'])->toBe([['uid' => $items['About']['uid'], 'slug' => 'about']])
        ->and($team['fields']['photos'])->toBe([[
            'uid' => $this->asset->uid,
            'filename' => 'photo.txt',
            'folderPath' => '',
            'url' => 'https://cdn.example.test/files/photo.txt',
        ]])
        ->and($team['fields']['blocks'])->toBe([['type' => 'text', 'title' => 'Intro', 'slug' => $team['fields']['blocks'][0]['slug'], 'enabled' => true, 'fields' => [
            'body' => 'Hello',
            'link' => [['uid' => $items['About']['uid'], 'slug' => 'about']],
        ]]])
        ->and($team['saveAsDraft'])->toBeFalse()
        ->and($items['Coming soon']['saveAsDraft'])->toBeTrue();
});

it('imports into an environment without the content with the header’s suggestions, and updates what it created when imported again', function () {
    // an environment where the content doesn't exist yet, and the author was created separately, with its own UID
    Entry::find()->section('pages')->drafts(null)->status(null)->each(fn (Entry $entry) => Elements::deleteElement($entry, hardDelete: true));
    Elements::deleteElement($this->asset, hardDelete: true);
    DB::table(Table::ELEMENTS)->where('id', $this->author->id)->update(['uid' => (string) Str::uuid()]);
    Http::fake(['cdn.example.test/*' => Http::response('photo contents', 200, ['Content-Type' => 'text/plain'])]);

    $header = $this->exported['craft'];
    $importer = new class extends EntryImporter
    {
        public static function urlValidator(?callable $resolver = null): UrlValidator
        {
            return parent::urlValidator(fn () => ['93.184.216.34']);
        }
    };
    $importer->site($header['site'])
        ->transformer(null)
        ->section('pages')
        ->entryType('page')
        ->source($this->exportFile)
        ->map($header['map'])
        ->matchCriteria($header['matchCriteria'])
        ->fieldSettings($header['fieldSettings']);
    $import = app(Import::class);
    $importFile = function () use ($import, $importer): void {
        foreach ($import->getFormattedData($this->exportFile, $importer) as $item) {
            $import->importItem($importer, $item, ImportHelper::normalizeMatchCriteriaFromImporterConfig($importer));
        }
    };

    $importFile();
    $firstIds = Entry::find()->section('pages')->drafts(null)->draftOf(false)->status(null)->ids();
    // a second import finds what the first one created, although each got a new UID
    $importFile();

    $team = Entry::find()->section('pages')->slug('team')->one();
    $about = Entry::find()->section('pages')->slug('about')->one();
    $draft = Entry::find()->section('pages')->drafts()->draftOf(false)->status(null)->one();
    $photo = $team->getFieldValue('photos')->one();
    $block = $team->getFieldValue('blocks')->one();

    expect($team->getParent()?->id)->toBe($about->id)
        ->and($team->getAuthorIds())->toBe([$this->author->id])
        ->and($team->getFieldValue('related')->ids())->toBe([$about->id])
        ->and($block->title)->toBe('Intro')
        ->and($block->getFieldValue('body'))->toBe('Hello')
        ->and($photo->getFilename())->toBe('photo.txt')
        ->and($photo->getContents())->toBe('photo contents')
        ->and($team->uid)->not->toBe(collect($this->exported['items'])->firstWhere('title', 'Team')['uid'])
        ->and($draft?->title)->toBe('Coming soon')
        ->and(Entry::find()->section('pages')->count())->toBe(2)
        ->and(Entry::find()->section('pages')->drafts(null)->draftOf(false)->status(null)->ids())->toBe($firstIds)
        ->and($team->getFieldValue('photos')->ids())->toBe([$photo->id]);
});

it('updates the same content in place when matched by UID where the UIDs match', function () {
    $header = $this->exported['craft'];
    $importer = new EntryImporter()
        ->site($header['site'])
        ->section('pages')
        ->entryType('page')
        ->transformer(null)
        ->map($header['map'])
        // what the person importing changes from the header's suggestions to match by UID
        ->matchCriteria(['uid' => 'uid'])
        ->fieldSettings(['authorIds' => ['matchBy' => 'uid'], 'related' => ['matchBy' => 'uid'], 'blocks' => ['text' => ['fields' => ['link' => ['matchBy' => 'uid']]]]]);
    $team = Entry::find()->section('pages')->slug('team')->one();
    $team->setAuthorIds([]);
    $team->setFieldValue('related', []);
    $team->setFieldValue('blocks', []);
    expect(Elements::saveElement($team))->toBeTrue();
    $import = app(Import::class);

    foreach ($import->getFormattedData($this->exportFile, $importer) as $item) {
        $import->importItem($importer, $item, ImportHelper::normalizeMatchCriteriaFromImporterConfig($importer));
    }

    $team = Entry::find()->id($team->id)->one();

    expect($team->getAuthorIds())->toBe([$this->author->id])
        ->and($team->getFieldValue('related')->ids())->toBe([Entry::find()->section('pages')->slug('about')->one()->id])
        ->and($team->getFieldValue('photos')->ids())->toBe([$this->asset->id])
        ->and($team->getFieldValue('blocks')->one()->getFieldValue('link')->ids())->toBe([Entry::find()->section('pages')->slug('about')->one()->id])
        ->and(Entry::find()->section('pages')->drafts(null)->draftOf(false)->status(null)->count())->toBe(3);
});

it('exports files without public URLs by filename only, and warns about them', function () {
    $this->volume->update(['hasUrls' => false]);
    app(Volumes::class)->reset();
    $stream = fopen('php://memory', 'w+b');
    Export::write(new EntryExportSource(['section' => 'pages']), 'craft.json', $stream, ['title', 'photos']);
    rewind($stream);
    $items = collect(json_decode(stream_get_contents($stream), true)['items'])->keyBy('title');

    expect($items['Team']['fields']['photos'])->toBe([['uid' => $this->asset->uid, 'filename' => 'photo.txt', 'folderPath' => '']])
        ->and(app(ExportWarnings::class)->pull())->toHaveCount(1);
});

it('writes a queued run’s file in the Craft format, keeping the run’s warnings', function () {
    Storage::fake(Cms::config()->getExportDisk());
    $this->volume->update(['hasUrls' => false]);
    app(Volumes::class)->reset();
    $plan = new ExportPlan(['editable' => true])
        ->name('Pages')
        ->handle('pages')
        ->format('craft.json')
        ->source(new ExportStep(
            new EntryExportSource(['section' => 'pages', 'includeDrafts' => true]),
            ExportColumnMode::All,
            batchSize: 1,
        ));

    $run = Export::dispatchExport($plan, ExportRunTrigger::ControlPanel, User::findOne()->id)->refresh();
    $file = json_decode(ExportRuns::disk()->get($run->path), true);
    $team = collect($file['items'])->firstWhere('title', 'Team');

    expect($run->filename)->toBe('entries.craft.json')
        ->and($file['craft']['matchCriteria'])->toBe(['slug' => 'slug'])
        ->and($file['craft']['map'])->toBe($this->exported['craft']['map'])
        ->and($team['authors'])->toBe([['uid' => $this->author->uid, 'username' => 'jo']])
        ->and($team['fields']['photos'])->toBe([['uid' => $this->asset->uid, 'filename' => 'photo.txt', 'folderPath' => '']])
        ->and(collect($file['items'])->pluck('saveAsDraft', 'title')->all())->toBe(['About' => false, 'Team' => false, 'Coming soon' => true])
        ->and($run->warnings)->toHaveCount(1);
});
