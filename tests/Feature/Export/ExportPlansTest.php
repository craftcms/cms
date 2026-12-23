<?php

declare(strict_types=1);

use CraftCms\Cms\Activity\EventTypes\ExportPlanRan;
use CraftCms\Cms\Activity\Models\ActivityEvent;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Export\EntryExportSource;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportRunStatus;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Export\Export as ExportService;
use CraftCms\Cms\Export\ExportPlans;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\Jobs\FinishExport;
use CraftCms\Cms\Export\Jobs\StartExport;
use CraftCms\Cms\Export\Models\ExportRun;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\GarbageCollection\Actions\RemoveStaleExportData;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ExportElementIndexController;
use CraftCms\Cms\Http\Controllers\Export\ExportPlansController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Export;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Export\UserExportSource;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function () {
    Storage::fake(Cms::config()->getExportDisk());
    actingAs($this->admin = User::findOne());

    $entryType = EntryType::factory()->create();
    $this->section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    Sections::refreshSections();

    $this->entry = fn (string $title) => EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($entryType)
        ->createElement(['title' => $title, 'slug' => strtolower($title)]);

    $this->newsPlan = fn (int $batchSize = 100) => new ExportPlan(['editable' => true])
        ->name('News')
        ->handle('news')
        ->source(new ExportStep(
            new EntryExportSource(['section' => 'news', 'orderBy' => 'title asc']),
            ExportColumnMode::Chosen,
            [['key' => 'title', 'label' => 'Headline']],
            batchSize: $batchSize,
        ));
});

it('stores a plan’s source as its only step, in an import step’s shape, and exports the same after loading it', function () {
    ($this->entry)('Beta');
    ($this->entry)('Alpha');
    expect(app(ExportPlans::class)->savePlan(($this->newsPlan)()))->toBeTrue();

    $steps = Json::decode(DB::table(Table::EXPORT_PLANS)->where('handle', 'news')->value('steps'));

    expect($steps)->toHaveCount(1)
        ->and(array_keys($steps[0]))->toBe(['uid', 'type', 'transformer', 'batchSize', 'enabled', 'settings'])
        ->and($steps[0]['type'])->toBe(EntryExportSource::class)
        ->and($steps[0]['settings'])->toMatchArray([
            'section' => $this->section->uid,
            'columnMode' => 'chosen',
            'columns' => [['key' => 'title', 'label' => 'Headline']],
        ]);

    $stream = fopen('php://memory', 'w+b');
    Export::writePlan(app(ExportPlans::class)->getPlanByHandle('news'), $stream);
    rewind($stream);

    expect(stream_get_contents($stream))->toBe("Headline\nAlpha\nBeta\n");
});

it('lists registered plans after the stored ones, and doesn’t let them be edited', function () {
    expect(app(ExportPlans::class)->savePlan(($this->newsPlan)()))->toBeTrue();
    app(ExportPlans::class)->register('codeNews', fn () => ($this->newsPlan)()->name('Code News')->handle('codeNews'));

    $plans = app(ExportPlans::class)->getAllPlans();

    expect($plans->keys()->all())->toBe(['news', 'codeNews'])
        ->and($plans->get('codeNews')->isEditable())->toBeFalse()
        ->and(app(ExportPlans::class)->savePlan($plans->get('codeNews')))->toBeFalse()
        ->and(DB::table(Table::EXPORT_PLANS)->pluck('handle')->all())->toBe(['news']);
});

it('offers to run a saved or registered plan from its page, only to those who can run export plans', function () {
    expect(app(ExportPlans::class)->savePlan($plan = ($this->newsPlan)()))->toBeTrue();
    app(ExportPlans::class)->register('codeNews', fn () => ($this->newsPlan)()->name('Code News')->handle('codeNews'));
    $runTarget = fn (string $url) => get($url)->assertOk()->inertiaProps('runTarget');

    expect($runTarget(route('craft.cp.export.edit', ['handle' => 'news'])))->toBe(['uid' => $plan->uid])
        ->and($runTarget(route('craft.cp.export.edit', ['handle' => 'codeNews'])))->toBe(['handle' => 'codeNews'])
        ->and($runTarget(route('craft.cp.export.create')))->toBeNull();

    actingAs(UserModel::factory()->withPermissions(['accessCp', 'viewExportPlans', 'saveExportPlans'])->createElement());

    expect($runTarget(route('craft.cp.export.edit', ['handle' => 'news'])))->toBeNull();
});

it('saves a plan and runs it, only for those who can run export plans', function (array $permissions, int $status) {
    actingAs($user = UserModel::factory()->withPermissions(['accessCp', 'viewExportPlans', 'saveExportPlans', ...$permissions])->createElement());

    postJson(action([ExportPlansController::class, 'store']), [
        'name' => 'News',
        'handle' => 'news',
        'type' => EntryExportSource::class,
        'settings' => ['section' => 'news'],
        'allColumns' => true,
        'format' => 'csv',
        'run' => true,
    ])->assertStatus($status);

    $runs = ExportRun::query()->get();

    if ($status === 200) {
        expect(app(ExportPlans::class)->getPlanByHandle('news'))->not->toBeNull()
            ->and($runs)->toHaveCount(1)
            ->and($runs[0]->planHandle)->toBe('news')
            ->and($runs[0]->userId)->toBe($user->id)
            ->and($runs[0]->trigger)->toBe(ExportRunTrigger::ControlPanel);
    } else {
        expect(app(ExportPlans::class)->getPlanByHandle('news'))->toBeNull()
            ->and($runs)->toBeEmpty();
    }
})->with([
    'can run export plans' => [['triggerExportPlans'], 200],
    'can’t' => [[], 403],
]);

it('writes a queued run’s file across several jobs, names it after its plan, and tells its user where to download it', function () {
    $this->travelTo('2026-03-04 12:00:00');
    foreach (['Echo', 'Alpha', 'Delta', 'Charlie', 'Bravo'] as $title) {
        ($this->entry)($title);
    }
    $plan = ($this->newsPlan)(batchSize: 2);
    expect(app(ExportPlans::class)->savePlan($plan))->toBeTrue();

    $run = Export::dispatchExport($plan, ExportRunTrigger::ControlPanel, $this->admin->id)->refresh();
    $disk = ExportRuns::disk();

    expect($run->status)->toBe(ExportRunStatus::Successful)
        ->and($run->exported)->toBe(5)
        ->and($disk->get($run->path))->toBe("Headline\nAlpha\nBravo\nCharlie\nDelta\nEcho\n")
        ->and($disk->allFiles(FinishExport::runPath($run->uid)))->toBe([$run->path]);

    $notification = Json::decode(DB::table('notifications')->where('notifiable_id', $this->admin->id)->sole()->data);

    expect($notification['kind'])->toBe('export-finished')
        ->and($notification['buttons'][0])->toMatchArray([
            'label' => 'Download news-export-2026-03-04.csv',
            'url' => route('craft.cp.export.runs.download', ['runId' => $run->uid]),
        ]);
});

it('lets a run’s file be downloaded by its user, and by those who can run plans when it’s a plan’s run', function (?string $planHandle, array $permissions, bool $ownRun, int $status) {
    $user = UserModel::factory()->withPermissions($permissions)->createElement();
    $run = ExportRun::create([
        'uid' => 'run',
        'planHandle' => $planHandle,
        'name' => 'News',
        'status' => ExportRunStatus::Successful,
        'userId' => $ownRun ? $user->id : $this->admin->id,
        'format' => 'csv',
        'filename' => 'news.csv',
        'path' => 'exports/run/news.csv',
    ]);
    ExportRuns::disk()->put($run->path, "Headline\nAlpha\n");

    actingAs($user);
    $response = get(ExportRuns::downloadUrl($run))->assertStatus($status);

    if ($status === 200) {
        expect($response->streamedContent())->toBe("Headline\nAlpha\n");
    }
})->with([
    'own index export' => [null, ['accessCp'], true, 200],
    'plan run, can run plans' => ['news', ['accessCp', 'viewExportPlans', 'triggerExportPlans'], false, 200],
    'plan run, can only view plans' => ['news', ['accessCp', 'viewExportPlans'], false, 403],
    'someone else’s index export, can run plans' => [null, ['accessCp', 'viewExportPlans', 'triggerExportPlans'], false, 403],
]);

it('sends Inertia requests for a run’s file to its URL, so the browser downloads it', function () {
    $run = ExportRun::create([
        // a full UUID, as PostgreSQL pads shorter values in the uid column
        'uid' => (string) Str::uuid(),
        'name' => 'News',
        'status' => ExportRunStatus::Successful,
        'userId' => $this->admin->id,
        'format' => 'csv',
        'filename' => 'news.csv',
        'path' => 'exports/news/news.csv',
    ]);
    ExportRuns::disk()->put($run->path, "Headline\nAlpha\n");

    actingAs($this->admin);
    $version = get(route('craft.cp.export.index'))->assertOk()->inertiaPage()['version'];

    get(ExportRuns::downloadUrl($run), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])->assertConflict()
        ->assertHeader('X-Inertia-Location', ExportRuns::downloadUrl($run));
});

it('lists plans’ runs as their activity, newest first, and records each run in the activity feed', function () {
    ($this->entry)('Alpha');
    expect(app(ExportPlans::class)->savePlan($news = ($this->newsPlan)()))->toBeTrue();
    app(ExportPlans::class)->register('codeNews', fn () => ($this->newsPlan)()->name('Code News')->handle('codeNews'));
    $codeNews = app(ExportPlans::class)->getPlanByHandle('codeNews');
    $indexExport = ($this->newsPlan)()->name('Entries export')->handle(null);

    foreach ([$news, $news, $indexExport, $codeNews] as $i => $plan) {
        $this->travelTo("2026-03-04 12:0$i:00");
        Export::dispatchExport($plan, ExportRunTrigger::ControlPanel, $this->admin->id);
    }

    $listed = fn (array $query = []) => array_column(get(route('craft.cp.export.activity', $query))->assertOk()->inertiaProps('runs'), 'plan');
    $panel = get(route('craft.cp.export.edit', ['handle' => 'news']))->assertOk()->inertiaProps('runs');
    $events = ActivityEvent::query()->where('eventType', ExportPlanRan::class)->orderBy('id')->get();

    expect(array_column($listed(), 'name'))->toBe(['Code News', 'News', 'News'])
        ->and($listed(['plan' => 'news']))->toBe(array_fill(0, 2, ['name' => 'News', 'url' => route('craft.cp.export.edit', ['handle' => 'news'])]))
        ->and($panel['count'])->toBe(2)
        ->and($panel['latest'])->toHaveCount(2)
        ->and($panel['url'])->toBe(route('craft.cp.export.activity', ['plan' => 'news']))
        ->and($events->pluck('subjectId')->all())->toBe([$news->uid, $news->uid, 'codeNews'])
        ->and($events->pluck('actorId')->unique()->all())->toBe([$this->admin->id]);
});

it('queues an element index export of more elements than it downloads straight away', function () {
    Queue::fake();
    $this->travelTo('2026-03-04 12:00:00');
    EntryModel::factory()->count(ExportService::DIRECT_EXPORT_LIMIT + 1)->create();

    postJson(action(ExportElementIndexController::class), [
        'context' => 'index',
        'source' => '*',
        'elementType' => Entry::class,
        'type' => 'all',
        'format' => 'csv',
        'criteria' => ['status' => null],
    ])->assertOk()->assertJsonPath('message', fn (string $message) => str_contains($message, 'exported in the background'));

    $run = ExportRun::query()->sole();

    expect($run->trigger)->toBe(ExportRunTrigger::ElementIndex)
        ->and($run->userId)->toBe($this->admin->id)
        ->and($run->planHandle)->toBeNull()
        ->and($run->filename)->toBe('all-entries-export-2026-03-04.csv');
    Queue::assertPushed(StartExport::class);
});

it('opens a new plan prefilled with an element index’s section, sort and visible columns, without saving it', function () {
    ($this->entry)('Beta');
    ($this->entry)('Alpha');

    $response = post(action([ExportPlansController::class, 'fromIndex']), [
        'context' => 'index',
        'source' => "section:{$this->section->uid}",
        'elementType' => Entry::class,
        'criteria' => ['status' => null],
        'sort' => [['field' => 'title', 'direction' => 'desc']],
        'columns' => ['slug', 'title'],
    ])->assertRedirect(route('craft.cp.export.create'));

    expect(app(ExportPlans::class)->getEditablePlans())->toBeEmpty();

    $values = get($response->headers->get('location'))->assertOk()->viewData('page')['props']['ui']['values'];

    expect($values['type'])->toBe(EntryExportSource::class)
        ->and($values['settings'])->toMatchArray([
            'section' => $this->section->uid,
            'indexSource' => null,
            'orderBy' => 'title desc',
        ])
        ->and($values['allColumns'])->toBeFalse()
        ->and($values['format'])->toBe('json');

    // the user saves the form as it was prefilled
    post(action([ExportPlansController::class, 'store']), $values)->assertRedirect();
    $plan = app(ExportPlans::class)->getEditablePlans()->sole();
    $stream = fopen('php://memory', 'w+b');
    Export::writePlan($plan, $stream);
    rewind($stream);

    expect(Json::decode(stream_get_contents($stream)))->toBe([
        ['slug' => 'beta', 'title' => 'Beta'],
        ['slug' => 'alpha', 'title' => 'Alpha'],
    ]);
});

it('runs a plan from the command line, to a file or as a queued run', function () {
    ($this->entry)('Alpha');
    expect(app(ExportPlans::class)->savePlan(($this->newsPlan)()))->toBeTrue();
    $path = sys_get_temp_dir().'/'.uniqid('export-').'.csv';

    artisan('craft:export:run', ['plan' => 'news', '--output' => $path])->assertSuccessful();
    expect(file_get_contents($path))->toBe("Headline\nAlpha\n");
    File::delete($path);

    artisan('craft:export:run', ['plan' => 'news', '--queue' => true])->assertSuccessful();
    $run = ExportRun::query()->sole();
    expect($run->trigger)->toBe(ExportRunTrigger::Console)
        ->and($run->status)->toBe(ExportRunStatus::Successful)
        ->and(ExportRuns::disk()->get($run->path))->toBe("Headline\nAlpha\n");
});

it('deletes runs’ files after 7 days, and the runs of element index exports along with them', function () {
    $disk = ExportRuns::disk();
    $make = function (string $uid, ?string $planHandle, int $daysOld) use ($disk) {
        $path = FinishExport::runPath($uid).'/export.csv';
        $disk->put($path, 'x');
        touch($disk->path($path), now()->subDays($daysOld)->getTimestamp());
        $run = new ExportRun([
            'uid' => $uid,
            'planHandle' => $planHandle,
            'name' => 'Export',
            'status' => ExportRunStatus::Successful,
            'format' => 'csv',
            'filename' => 'export.csv',
            'path' => $path,
        ]);
        $run->dateCreated = now()->subDays($daysOld);
        $run->save();

        return $path;
    };
    // real UUIDs, as Postgres pads shorter values to the uid column's fixed length
    [$stalePlanUid, $staleIndexUid, $freshUid] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
    $stalePlanRun = $make($stalePlanUid, 'news', 8);
    $staleIndexRun = $make($staleIndexUid, null, 8);
    $freshRun = $make($freshUid, null, 6);

    app(RemoveStaleExportData::class)();

    $disk->assertMissing($stalePlanRun);
    $disk->assertMissing($staleIndexRun);
    $disk->assertExists($freshRun);
    expect(ExportRun::query()->pluck('path', 'uid')->sortKeys()->all())->toBe(collect([
        $freshUid => $freshRun,
        $stalePlanUid => null,
    ])->sortKeys()->all());
});

it('opens the new export plan screen', function () {
    get(route('craft.cp.export.create'))->assertOk();
});

it('exports sensitive data a plan leaves unmasked only when someone who can export sensitive data runs it', function (array $permissions, string $file) {
    $user = UserModel::factory()->withPermissions(['accessCp', 'viewExportPlans', 'triggerExportPlans', ...$permissions])->createElement();
    UserModel::factory()->createElement(['username' => 'jo', 'email' => 'jo@example.com']);
    $plan = new ExportPlan(['editable' => true])
        ->name('People')
        ->handle('people')
        ->source(new UserExportSource(['orderBy' => 'id desc', 'limit' => 1]), columns: [
            ['key' => 'username'],
            ['key' => 'email', 'mask' => 'none'],
        ]);
    expect(app(ExportPlans::class)->savePlan($plan))->toBeTrue();

    $run = Export::dispatchExport(app(ExportPlans::class)->getPlanByHandle('people'), ExportRunTrigger::ControlPanel, $user->id)->refresh();

    expect(ExportRuns::disk()->get($run->path))->toBe($file);
})->with([
    'can export sensitive data' => [['exportSensitiveData'], "Username,Email\njo,jo@example.com\n"],
    'can’t' => [[], "Username,Email\njo,\n"],
]);

it('lets only people who can export sensitive data download a run with sensitive data unmasked', function (array $runnerPermissions, array $downloaderPermissions, bool $canDownload) {
    $runner = UserModel::factory()->withPermissions(['accessCp', 'viewExportPlans', 'triggerExportPlans', ...$runnerPermissions])->createElement();
    $downloader = UserModel::factory()->withPermissions(['accessCp', 'viewExportPlans', 'triggerExportPlans', ...$downloaderPermissions])->createElement();
    UserModel::factory()->createElement(['username' => 'jo', 'email' => 'jo@example.com']);
    $plan = new ExportPlan(['editable' => true])
        ->name('People')
        ->handle('people')
        ->source(new UserExportSource(['orderBy' => 'id desc', 'limit' => 1]), columns: [
            ['key' => 'username'],
            ['key' => 'email', 'mask' => 'none'],
        ]);
    expect(app(ExportPlans::class)->savePlan($plan))->toBeTrue();
    $run = Export::dispatchExport(app(ExportPlans::class)->getPlanByHandle('people'), ExportRunTrigger::ControlPanel, $runner->id)->refresh();

    actingAs($downloader);

    $response = get(ExportRuns::downloadUrl($run));
    $canDownload ? $response->assertOk() : $response->assertForbidden();
    expect(app(ExportRuns::class)->toArray($run, $downloader))->toMatchArray([
        'downloadUrl' => $canDownload ? ExportRuns::downloadUrl($run) : null,
        'downloadNote' => $canDownload ? null : 'Contains sensitive data, which only people who can export sensitive data can download.',
    ]);
})->with([
    'unmasked, and the downloader can export sensitive data' => [['exportSensitiveData'], ['exportSensitiveData'], true],
    'unmasked, and the downloader can’t' => [['exportSensitiveData'], [], false],
    'masked, as its runner couldn’t export sensitive data' => [[], [], true],
]);

it('includes sensitive data in an element index export only when someone who can export it asks', function (array $permissions, bool $include, string $file) {
    UserModel::factory()->createElement(['username' => 'jo', 'email' => 'jo@example.com']);
    actingAs(UserModel::factory()->withPermissions(['accessCp', 'editUsers', ...$permissions])->createElement());

    $response = postJson(action(ExportElementIndexController::class), [
        'context' => 'index',
        'source' => '*',
        'elementType' => User::class,
        'type' => 'visible',
        'format' => 'csv',
        'columns' => ['username', 'email'],
        'criteria' => ['status' => null, 'search' => 'jo@example.com'],
        'includeSensitiveData' => $include,
    ])->assertOk();

    expect($response->streamedContent())->toBe($file);
})->with([
    'asked, and can' => [['exportSensitiveData'], true, "Username,Email\njo,jo@example.com\n"],
    'asked, but can’t' => [[], true, "Username,Email\njo,\n"],
    'can, but didn’t ask' => [['exportSensitiveData'], false, "Username,Email\njo,\n"],
]);

it('rejects duplicate headers and the Craft format for a plan spanning entry types', function () {
    EntryType::factory()->withFieldLayout()->create();
    EntryType::factory()->withFieldLayout()->create();
    $data = [
        'name' => 'Entries', 'handle' => 'entries', 'type' => EntryExportSource::class,
        'columns' => ['id' => ['include' => true, 'label' => ' Code '], 'title' => ['include' => true, 'label' => 'code']],
        'format' => 'craft.json',
    ];
    postJson(action([ExportPlansController::class, 'store']), $data)->assertJsonValidationErrors(['columns.title.label', 'format']);
});

it('stores a mask only when it differs from the field’s “On export” choice and the field type offers it', function () {
    $notes = FieldModel::factory()->create(['handle' => 'notes', 'type' => PlainText::class, 'sensitive' => true, 'exportMask' => 'redact']);
    $count = FieldModel::factory()->create(['handle' => 'count', 'type' => Number::class, 'sensitive' => true]);
    $related = FieldModel::factory()->create(['handle' => 'related', 'type' => Entries::class]);
    $first = FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $notes->uid]),
        new CustomField(config: ['fieldUid' => $count->uid]),
        new CustomField(config: ['fieldUid' => $related->uid]),
    ])->create();
    $second = FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $notes->uid, 'exportMask' => 'remove']),
        new CustomField(config: ['fieldUid' => $related->uid]),
    ])->create();
    Section::factory()->withEntryTypes(
        EntryType::factory()->withFieldLayout($first)->create(),
        EntryType::factory()->withFieldLayout($second)->create(),
    )->create(['handle' => 'orders']);
    Fields::refreshFields();
    Sections::refreshSections();

    postJson(action([ExportPlansController::class, 'store']), [
        'name' => 'Orders',
        'handle' => 'orders',
        'type' => EntryExportSource::class,
        'settings' => ['section' => 'orders'],
        'columns' => [
            'notes' => ['include' => true, 'layouts' => [$first->uid => ['mask' => 'redact'], $second->uid => ['mask' => 'redact']]],
            'count' => ['include' => true, 'layouts' => [$first->uid => ['mask' => 'hash']]],
            'related' => ['include' => true, 'layouts' => [$first->uid => ['exportAs' => 'id'], $second->uid => ['exportAs' => 'title']]],
        ],
        'format' => 'csv',
    ])->assertOk();

    expect(app(ExportPlans::class)->getPlanByHandle('orders')->step->columns)->toBe([
        ['key' => 'notes', 'layouts' => [$second->uid => ['mask' => 'redact']]],
        ['key' => 'count'],
        ['key' => 'related', 'layouts' => [$first->uid => ['settings' => ['exportAs' => 'id']]]],
    ]);
});

it('lets only those who can export sensitive data save a plan that leaves it unmasked', function (array $permissions, array $columns) {
    actingAs(UserModel::factory()->withPermissions(['accessCp', 'viewExportPlans', 'saveExportPlans', ...$permissions])->createElement());

    postJson(action([ExportPlansController::class, 'store']), [
        'name' => 'People',
        'handle' => 'people',
        'type' => UserExportSource::class,
        'columns' => [
            'username' => ['include' => true, 'mask' => 'hash'],
            'email' => ['include' => true, 'mask' => 'none'],
            'fullName' => ['include' => true, 'mask' => 'remove'],
        ],
        'format' => 'csv',
    ])->assertOk();

    expect(app(ExportPlans::class)->getPlanByHandle('people')->step->columns)->toBe($columns);
})->with([
    'can export sensitive data' => [['exportSensitiveData'], [['key' => 'username', 'mask' => 'hash'], ['key' => 'email', 'mask' => 'none'], ['key' => 'fullName']]],
    'can’t' => [[], [['key' => 'username', 'mask' => 'hash'], ['key' => 'email'], ['key' => 'fullName']]],
]);

function nestedFieldsRequest(array $permissions): array
{
    $code = FieldModel::factory()->create(['handle' => 'code', 'type' => PlainText::class, 'sensitive' => true]);
    $note = FieldModel::factory()->create(['handle' => 'note', 'type' => PlainText::class]);
    $blockType = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $code->uid]),
        new CustomField(config: ['fieldUid' => $note->uid]),
    ]))->create(['handle' => 'block']);
    $blocks = FieldModel::factory()->create(['handle' => 'blocks', 'type' => Matrix::class, 'settings' => ['entryTypes' => [$blockType->id]]]);
    $entryType = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $blocks->uid]),
    ]))->create();
    Section::factory()->withEntryTypes($entryType)->create(['handle' => 'pages']);
    Fields::refreshFields();
    Sections::refreshSections();
    actingAs(UserModel::factory()->withPermissions(['accessCp', 'viewExportPlans', 'saveExportPlans', ...$permissions])->createElement());

    return [
        ['type' => EntryExportSource::class, 'settings' => ['section' => 'pages'], 'path' => ['blocks']],
        array_key_first(new EntryExportSource(['section' => 'pages'])->columns(['blocks'])[0]->nestedLayouts),
    ];
}

it('shows each field of a column’s nested elements, and whether the plan includes it', function () {
    [$request, $layout] = nestedFieldsRequest([]);

    $ui = postJson(action([ExportPlansController::class, 'nestedColumns']), [...$request, 'nested' => [
        $layout => ['columnMode' => 'chosen', 'columns' => [['key' => 'note']]],
    ]])->assertOk()->json('ui.values.nested.'.$layout);

    expect($ui['all'])->toBeFalse()
        ->and(array_map(fn (array $row) => [$row['include'], $row['mask']], $ui['columns']))->toBe([
            'code' => [false, 'remove'],
            'note' => [true, 'none'],
        ]);
});

it('lets only those who can export sensitive data leave nested fields unmasked', function (array $permissions, array $columns) {
    [$request, $layout] = nestedFieldsRequest($permissions);

    $nested = postJson(action([ExportPlansController::class, 'nestedColumns']), [...$request, 'apply' => true, 'values' => ['nested' => [
        $layout => ['all' => false, 'columns' => [
            'code' => ['include' => true, 'mask' => 'none'],
            'note' => ['include' => false, 'mask' => 'hash'],
        ]],
    ]]])->assertOk()->json('nested');

    expect($nested)->toBe([$layout => ['columnMode' => 'chosen', 'columns' => $columns]]);
})->with([
    'can export sensitive data' => [['exportSensitiveData'], [['key' => 'code', 'mask' => 'none']]],
    'can’t' => [[], [['key' => 'code']]],
]);

it('exports every column with all columns chosen, the plan’s first, with their header labels', function () {
    ($this->entry)('Alpha');
    $plan = ($this->newsPlan)();
    $plan->step->columnMode = ExportColumnMode::All;
    $stream = fopen('php://memory', 'w+b');
    Export::writePlan($plan, $stream);
    rewind($stream);
    $headers = str_getcsv(explode("\n", stream_get_contents($stream))[0], escape: '');

    expect(array_slice($headers, 0, 3))->toBe(['Headline', 'ID', 'UID'])
        ->and(count($headers))->toBe(count($plan->step->source->columns()));
});

it('loads plans that exported their element index source’s table columns as plans that chose them', function () {
    DB::table(Table::EXPORT_PLANS)->insert([
        'name' => 'Indexed',
        'handle' => 'indexed',
        'format' => 'csv',
        'steps' => Json::encode([[
            'type' => EntryExportSource::class,
            'settings' => ['indexSource' => "section:{$this->section->uid}", 'columnMode' => 'index'],
        ]]),
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid()->toString(),
    ]);
    $step = app(ExportPlans::class)->getPlanByHandle('indexed')->step;

    expect($step->columnMode)->toBe(ExportColumnMode::Chosen)
        ->and($step->columnKeys())->toBe($step->source->indexColumnKeys())
        ->and($step->columnKeys())->not->toBeEmpty();
});
