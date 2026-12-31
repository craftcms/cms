<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Import\EntryImporter;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Http\Controllers\Import\ImportPlansController;
use CraftCms\Cms\Import\Import;
use CraftCms\Cms\Import\ImportHelper;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Tests\Support\ImportFixtures;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::findOne());

    // sources resolve against @root, which is the Testbench skeleton
    $root = Aliases::get('@root');
    Aliases::set('@root', dirname(__DIR__, 3));
    $this->beforeApplicationDestroyed(fn () => Aliases::set('@root', $root));

    $related = Field::factory()->create(['handle' => 'related', 'type' => Entries::class]);
    Fields::refreshFields();
    $this->relatedUid = (string) Str::uuid();
    $entryType = ImportFixtures::entryTypeWithTitle([new CustomField(config: ['uid' => $this->relatedUid, 'fieldUid' => $related->uid])], ['handle' => 'page', 'name' => 'Page']);
    Section::factory()->withEntryTypes($entryType)->create([
        'handle' => 'pages',
        'type' => SectionType::Structure,
        'structureId' => Structure::factory()->create()->id,
        'minAuthors' => 0,
    ]);
    Sections::refreshSections();

    // an author created separately, so its UID isn't the one in the file
    $this->author = UserModel::factory()->createElement(['username' => 'jo', 'email' => 'jo@example.com']);

    $this->step = fn (array $settings = []) => [
        'uid' => (string) Str::uuid7(),
        'type' => EntryImporter::class,
        'source' => 'tests/Fixtures/Import/entries.craft.json',
        'transformer' => null,
        'batchSize' => null,
        'settings' => ['site' => Sites::getPrimarySite()->handle, 'section' => 'pages', 'entryType' => 'page', ...$settings],
    ];
});

it('starts an import step’s mapping from a Craft file’s header, reading rows from its items', function () {
    $response = postJson(action([ImportPlansController::class, 'stepMapping']), ['step' => ($this->step)()])->assertOk();
    $columns = array_column($response->json('sourceDataCols'), 'value');

    expect($response->json('values.map'))->toBe(['uid' => 'uid', 'title' => 'title', 'slug' => 'slug', 'authorIds' => 'authors', 'parentId' => 'parent', $this->relatedUid => 'fields.related'])
        ->and($response->json('values.matchCriteria'))->toBe(['slug' => 'slug'])
        ->and($response->json('values.fieldSettings'))->toBe(['authorIds' => ['matchBy' => 'username'], $this->relatedUid => ['matchBy' => 'slug']])
        ->and($columns)->toContain('title', 'authors.uid', 'fields.related')
        ->and($columns)->not->toContain('craft', 'items.title');
});

it('keeps the mapping of a step that already maps a Craft file’s data', function () {
    $response = postJson(action([ImportPlansController::class, 'stepMapping']), ['step' => ($this->step)(['map' => ['title' => 'slug']])])->assertOk();

    expect($response->json('values.map'))->toBe(['title' => 'slug'])
        ->and($response->json('values.matchCriteria'))->toBe([]);
});

it('imports a Craft file’s items with its header’s suggestions, resolving its references to authors, parents and related entries', function () {
    $file = dirname(__DIR__, 2).'/Fixtures/Import/entries.craft.json';
    $header = json_decode(file_get_contents($file), true)['craft'];
    $importer = new EntryImporter()
        ->site(Sites::getPrimarySite()->handle)
        ->section('pages')
        ->entryType('page')
        ->transformer(null)
        ->map($header['map'])
        ->matchCriteria($header['matchCriteria'])
        ->fieldSettings($header['fieldSettings']);
    $import = app(Import::class);
    $importFile = function () use ($import, $importer, $file): void {
        foreach ($import->getFormattedData($file, $importer) as $item) {
            $import->importItem($importer, $item, ImportHelper::normalizeMatchCriteriaFromImporterConfig($importer));
        }
    };

    $importFile();
    $ids = Entry::find()->section('pages')->ids();
    $importFile();

    $about = Entry::find()->section('pages')->slug('about')->one();
    $team = Entry::find()->section('pages')->slug('team')->one();

    expect(Entry::find()->section('pages')->ids())->toBe($ids)
        ->and($ids)->toHaveCount(2)
        ->and($team->getParent()?->id)->toBe($about->id)
        ->and($team->getAuthorIds())->toBe([$this->author->id])
        ->and($team->getFieldValue('related')->ids())->toBe([$about->id])
        ->and($about->uid)->not->toBe('0d3b8c4e-6f0a-4d8e-9a3b-6f7c2e1d5a90');
});
