<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Export\EntryExportSource;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\ExportWarnings;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Export;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\File;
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
    $body = Field::factory()->create(['handle' => 'body', 'type' => PlainText::class]);
    $textBlock = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => $body->uid]),
            new CustomField(config: ['fieldUid' => $link->uid]),
        ])->create())
        ->create(['name' => 'text', 'handle' => 'text', 'hasTitleField' => true]);
    $blocks = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$textBlock->id]],
    ]);
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();

    $entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new EntryTitleField(['uid' => Str::uuid()->toString(), 'required' => true]),
            new CustomField(config: ['fieldUid' => $photos->uid]),
            new CustomField(config: ['fieldUid' => $related->uid]),
            new CustomField(config: ['fieldUid' => $blocks->uid]),
        ])->create())
        ->create(['handle' => 'page', 'name' => 'Page', 'hasTitleField' => true]);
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

    expect($run->filename)->toBe('pages-export-'.now()->format('Y-m-d').'.craft.json')
        ->and($file['craft']['matchCriteria'])->toBe(['slug' => 'slug'])
        ->and($file['craft']['map'])->toBe($this->exported['craft']['map'])
        ->and($team['authors'])->toBe([['uid' => $this->author->uid, 'username' => 'jo']])
        ->and($team['fields']['photos'])->toBe([['uid' => $this->asset->uid, 'filename' => 'photo.txt', 'folderPath' => '']])
        ->and(collect($file['items'])->pluck('saveAsDraft', 'title')->all())->toBe(['About' => false, 'Team' => false, 'Coming soon' => true])
        ->and($run->warnings)->toHaveCount(1);
});
