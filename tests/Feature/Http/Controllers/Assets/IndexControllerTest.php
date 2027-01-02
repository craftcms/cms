<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Actions\DeleteAssets;
use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Conditions\FilenameConditionRule;
use CraftCms\Cms\Asset\Elements\Asset as AssetElement;
use CraftCms\Cms\Asset\Events\FolderActionsResolving;
use CraftCms\Cms\Asset\Events\ThumbUrlResolving;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Events\QueryForTableAttributePreparing;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Http\Controllers\Elements\PerformElementActionController;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Image\ImageTransformer;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\ElementSources as ElementSourcesFacade;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Search;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::findOne());

    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/index-controller-test/test-disk'),
    ]);
});

it('requires authentication', function () {
    auth()->logout();

    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets")
        ->assertRedirect();
});

it('renders the assets index page', function () {
    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets")
        ->assertOk();
});

it('sets the CP-relative path for legacy URL generation', function () {
    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets")
        ->assertOk()
        ->assertSee('"path":"assets"', false)
        ->assertDontSee(sprintf('"path":"%s/assets"', $cpTrigger), false);
});

it('renders with a default source', function () {
    $volume = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);

    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets?defaultSource={$volume->handle}")->assertOk();
});

it('sends the bare index to the first source it lists', function () {
    $volume = Volume::factory()->create([
        'disk' => 'disk:test-disk',
        'handle' => 'firstvolume',
    ]);

    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets?search=cat")
        ->assertRedirectContains("/{$cpTrigger}/assets/{$volume->handle}")
        ->assertRedirectContains('search=cat');
});

it('leaves an index that names its source where it is', function () {
    Volume::factory()->create([
        'disk' => 'disk:test-disk',
        'handle' => 'firstvolume',
    ]);

    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets?source=temp")->assertOk();
});

it('preloads existing thumbnail indexes for the displayed assets', function (int $sourceWidth, int $sourceHeight, array $transforms) {
    Queue::fake();
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = Folders::getRootFolderByVolumeId($volume->id);
    $imageTransformer = new ImageTransformer;

    foreach (range(1, 3) as $number) {
        $asset = Asset::factory()->createElement([
            'volumeId' => $volume->id,
            'folderId' => $folder->id,
            'filename' => "image-{$number}.jpg",
            'kind' => 'image',
            'width' => $sourceWidth,
            'height' => $sourceHeight,
            'dateModified' => now()->subMinute(),
        ]);

        foreach ($transforms as [$width, $height]) {
            $imageTransformer->getTransformIndex($asset, new ImageTransform([
                'width' => $width,
                'height' => $height,
                'mode' => 'fit',
            ]));
        }
    }

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, Table::IMAGETRANSFORMINDEX)) {
            $queries[] = $query;
        }
    });

    $response = get(route('craft.cp.assets.index', ['defaultSource' => $volume->handle, 'per_page' => 2, 'viewMode' => 'table']), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('component', 'assets/Index')
        ->assertJsonCount(2, 'props.data');

    expect($queries)->toHaveCount(2);

    $displayedIds = array_column($response->json('props.data'), 'id');
    sort($displayedIds);

    foreach ($queries as $query) {
        $queriedIds = array_values(array_filter($query->bindings, is_int(...)));
        sort($queriedIds);

        expect($queriedIds)->toBe($displayedIds);
    }

    expect(DB::table(Table::IMAGETRANSFORMINDEX)->count())->toBe(6);
})->with([
    'landscape' => [800, 400, [[30, 30], [60, 60]]],
    'portrait' => [400, 600, [[30, 30], [60, 60]]],
    'square' => [600, 600, [[30, 30], [60, 60]]],
]);

it('preloads thumbnail indexes for the assets that no ThumbUrlResolving listener handles', function () {
    Queue::fake();
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = Folders::getRootFolderByVolumeId($volume->id);
    $imageTransformer = new ImageTransformer;
    $assets = [];

    foreach (['font.ttf', 'image-1.jpg', 'image-2.jpg'] as $filename) {
        $assets[] = $asset = Asset::factory()->createElement([
            'volumeId' => $volume->id,
            'folderId' => $folder->id,
            'filename' => $filename,
            'kind' => 'image',
            'width' => 800,
            'height' => 400,
            'dateModified' => now()->subMinute(),
        ]);

        foreach ([30, 60] as $size) {
            $imageTransformer->getTransformIndex($asset, new ImageTransform([
                'width' => $size,
                'height' => $size,
                'mode' => 'fit',
            ]));
        }
    }

    $fontId = $assets[0]->id;
    $requests = [];
    Event::listen(ThumbUrlResolving::class, function (ThumbUrlResolving $event) use ($fontId, &$requests): void {
        $requests[] = [$event->asset->id, $event->width];

        if ($event->asset->id === $fontId) {
            $event->url = "https://example.test/specimen-{$event->width}.png";
        }
    });

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, Table::IMAGETRANSFORMINDEX)) {
            $queries[] = $query;
        }
    });

    $response = get(route('craft.cp.assets.index', ['defaultSource' => $volume->handle, 'viewMode' => 'table']), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonCount(3, 'props.data');

    $imageIds = [$assets[1]->id, $assets[2]->id];
    $titles = array_column($response->json('props.data'), 'title', 'id');

    expect($queries)->toHaveCount(2)
        ->and(array_map(fn (QueryExecuted $query): array => array_values(array_filter($query->bindings, is_int(...))), $queries))
        ->each->toEqualCanonicalizing($imageIds)
        ->and($titles[$fontId])->toContain('https://example.test/specimen-30.png')
        ->and($requests)->toEqualCanonicalizing([
            [$fontId, 30], [$fontId, 60],
            [$imageIds[0], 30], [$imageIds[0], 60],
            [$imageIds[1], 30], [$imageIds[1], 60],
        ]);
});

it('preserves custom thumbnail URLs without resolving the configured transformer', function () {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $asset = Asset::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => Folders::getRootFolderByVolumeId($volume->id)->id,
        'filename' => 'image.jpg',
        'kind' => 'image',
        'width' => 800,
        'height' => 400,
    ]);
    useAssetTransformer('missing');
    $requests = [];
    Event::listen(ThumbUrlResolving::class, function (ThumbUrlResolving $event) use (&$requests): void {
        $requests[] = [$event->asset->id, $event->width, $event->height];
        $event->url = 'https://example.test/custom-thumb.jpg';
    });

    get(route('craft.cp.assets.index', ['defaultSource' => $volume->handle, 'viewMode' => 'table']), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.data.0.title', fn (string $html): bool => str_contains($html, 'https://example.test/custom-thumb.jpg'));

    expect($requests)->toBe([[$asset->id, 30, 30], [$asset->id, 60, 60]]);
});

it('preserves thumbnail overrides on asset subclasses', function () {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    Asset::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => Folders::getRootFolderByVolumeId($volume->id)->id,
        'filename' => 'custom-thumbnail.jpg',
        'kind' => 'image',
        'width' => 800,
        'height' => 400,
    ]);
    useAssetTransformer('missing');
    Event::listen(QueryForTableAttributePreparing::class, function (QueryForTableAttributePreparing $event): void {
        if ($event->elementType === AssetElement::class) {
            $event->query->elementType = CustomThumbnailIndexAsset::class;
        }
    });

    get(route('craft.cp.assets.index', ['defaultSource' => $volume->handle, 'viewMode' => 'table']), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonCount(1, 'props.data')
        ->assertJsonPath('props.data.0.title', fn (string $html): bool => str_contains($html, 'https://example.test/subclass-thumbnail.jpg'));
});

it('reports thumbnail jobs created while rendering the requested page data', function (bool $inertia, bool $queueOnly) {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    Asset::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => Folders::getRootFolderByVolumeId($volume->id)->id,
        'filename' => 'missing-thumbnails.jpg',
        'kind' => 'image',
        'width' => 800,
        'height' => 400,
    ]);
    config(['queue.default' => 'database']);

    expect(DB::table(Table::JOBPROGRESS)->count())->toBe(0);

    $headers = $inertia ? ['X-Inertia' => 'true'] : [];
    if ($queueOnly) {
        $headers += [
            'X-Inertia-Partial-Component' => 'assets/Index',
            'X-Inertia-Partial-Data' => 'queue',
        ];
    }

    $response = get(route('craft.cp.assets.index', ['defaultSource' => $volume->handle, ...($queueOnly ? [] : ['viewMode' => 'table'])]), $headers)->assertOk();

    if (! $inertia) {
        $response->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('queue.hasWaitingJobs', true)
            ->where('queue.hasReservedJobs', false)
            ->where('queue.displayedJob', fn ($job): bool => $job !== null)
            ->has('data', 1));

        expect(DB::table(Table::JOBPROGRESS)->count())->toBe(2);

        return;
    }

    $response->assertJsonPath('props.queue.hasWaitingJobs', ! $queueOnly)
        ->assertJsonPath('props.queue.hasReservedJobs', false);

    if ($queueOnly) {
        $response->assertJsonMissingPath('props.data')
            ->assertJsonPath('props.queue.displayedJob', null);
    } else {
        $response->assertJsonCount(1, 'props.data');

        expect($response->json('props.queue.displayedJob'))->not()->toBeNull();
    }

    expect(DB::table(Table::JOBPROGRESS)->count())->toBe($queueOnly ? 0 : 2);
})->with([
    'Inertia response' => [true, false],
    'initial HTML' => [false, false],
    'queue only' => [true, true],
]);

it('includes a volume’s subfolders in the index results', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);

    $volume = Volumes::getVolumeById($volumeModel->id);
    Folders::ensureFolderByFullPathAndVolume('a-subfolder', $volume);

    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets/{$volumeModel->handle}?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('assets/Index')
            ->where('pagination.total', 1)
            ->has('data', 1)
            // The folder row is flagged and carries the URL to navigate into it.
            ->where('data.0.isFolder', true)
            ->where('data.0.parentFolderId', Folders::getRootFolderByVolumeId($volumeModel->id)->id)
            ->where('data.0.folderUrl', fn (string $url): bool => str_contains($url, "assets/{$volumeModel->handle}/a-subfolder"))
            // Only the chip's label is the link, not the whole chip.
            ->where('data.0.title', fn (string $html): bool => str_starts_with($html, '<craft-chip')
                && preg_match("/<a class=\"label-link\" href=\"[^\"]*assets\\/{$volumeModel->handle}\\/a-subfolder\" data-folder-link>/", $html) === 1)
        );
});

it('lists folders by name ahead of assets in the source’s default sort', function (?string $attribute, string $direction, array $expectedFolders, array $expectedFilenames) {
    $field = Field::factory()->create(['handle' => 'body', 'type' => PlainText::class]);
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
        'fieldLayoutId' => FieldLayout::factory()->forField($field)->create(['type' => AssetElement::class])->id,
    ]);
    Fields::refreshFields();
    $volume = Volumes::getVolumeById($volumeModel->id);
    $rootFolderId = Folders::getRootFolderByVolumeId($volume->id)->id;

    // Created out of name order, so only sorting by name lists alpha first.
    Folders::ensureFolderByFullPathAndVolume('zeta', $volume);
    Folders::ensureFolderByFullPathAndVolume('alpha', $volume);

    // The bodies sort differently from the filenames and the creation order.
    foreach (['a.txt' => 'Charlie', 'b.txt' => 'Alpha', 'c.txt' => 'Bravo'] as $filename => $body) {
        $asset = Asset::factory()->createElement([
            'volumeId' => $volume->id,
            'folderId' => $rootFolderId,
            'filename' => $filename,
        ]);
        $asset->setFieldValue('body', $body);
        Elements::saveElement($asset);
    }

    ElementSourcesFacade::saveSources(AssetElement::class, [[
        'type' => ElementSources::TYPE_NATIVE,
        'key' => "volume:$volume->uid",
        'defaultSort' => [$attribute ?? "field:$field->uid", $direction],
    ]]);

    get('/'.Cms::config()->routing->cpTrigger."/assets/{$volume->handle}?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', 5)
            ->where('data', fn (Collection $rows): bool => $rows
                ->map(fn (array $row) => $row['folderName'] ?? $row['assetFilename'])
                ->all() === [...$expectedFolders, ...$expectedFilenames])
        );
})->with([
    // A custom field sort is a raw order, which has no column for folders to follow.
    'custom field ascending' => [null, 'asc', ['alpha', 'zeta'], ['b.txt', 'c.txt', 'a.txt']],
    'custom field descending' => [null, 'desc', ['alpha', 'zeta'], ['a.txt', 'c.txt', 'b.txt']],
    'filename descending' => ['filename', 'desc', ['zeta', 'alpha'], ['c.txt', 'b.txt', 'a.txt']],
]);

it('links folder labels in the card and thumb views', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    Folders::ensureFolderByFullPathAndVolume('a-subfolder', Volumes::getVolumeById($volumeModel->id));
    $folderLink = "/<a class=\"label-link\" href=\"[^\"]*assets\\/{$volumeModel->handle}\\/a-subfolder\" data-folder-link>/";
    $url = '/'.Cms::config()->routing->cpTrigger."/assets/{$volumeModel->handle}";

    get("{$url}?viewMode=cards")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.cardContentHtml', fn (string $html): bool => preg_match($folderLink, $html) === 1)
        );

    get("{$url}?viewMode=thumbs")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.url', null)
            ->where('data.0.labelUrl', fn (string $labelUrl): bool => str_ends_with($labelUrl, "assets/{$volumeModel->handle}/a-subfolder"))
            ->where('data.0.labelLinkAttributes', ['data-folder-link' => ''])
        );
});

it('scopes the results to the subfolder named in the path', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);

    $volume = Volumes::getVolumeById($volumeModel->id);
    // parent/ holds child/, so browsing parent/ should list child/ — not the
    // volume root's folders.
    $parent = Folders::ensureFolderByFullPathAndVolume('parent', $volume);
    Folders::ensureFolderByFullPathAndVolume('parent/child', $volume);

    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets/{$volumeModel->handle}/parent?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('source.data.folder-id', $parent->id)
            ->where('pagination.total', 1)
            ->has('data', 1)
            ->where('data.0.isFolder', true)
            ->where('data.0.folderUrl', fn (string $url): bool => str_contains($url, "assets/{$volumeModel->handle}/parent/child"))
        );
});

it('passes the route path segment through as defaultSource', function () {
    $volume = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);

    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets/{$volume->handle}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('assets/Index')
            // The raw path echoes back so client reloads keep the folder in the
            // URL; the resolved source key drives which source is active.
            ->where('defaultSource', $volume->handle)
            ->where('source.key', "volume:{$volume->uid}")
        );
});

it('shows the volume breadcrumb when selecting a source from the sidebar', function () {
    $volume = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
        'name' => 'Test volume',
    ]);

    get(route('craft.cp.assets.index', ['source' => "volume:{$volume->uid}"]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('source.key', "volume:{$volume->uid}")
            ->has('breadcrumbs', 1)
            ->where('breadcrumbs.0.label', 'Test volume')
        );
});

it('sends breadcrumb labels as plain text, for the page to escape', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
        'name' => 'Photos & <b>Art</b>',
    ]);
    Folders::ensureFolderByFullPathAndVolume('R&D', Volumes::getVolumeById($volumeModel->id));

    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume/R&D']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('breadcrumbs.0.label', 'Photos & <b>Art</b>')
            ->where('breadcrumbs.1.label', 'R&D')
        );
});

it('provides current-folder actions and moves relative to its parent', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    $volume = Volumes::getVolumeById($volumeModel->id);
    $root = Folders::getRootFolderByVolumeId($volumeModel->id);
    $parent = Folders::ensureFolderByFullPathAndVolume('parent', $volume);
    $folder = Folders::ensureFolderByFullPathAndVolume('parent/managed', $volume);

    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume/parent/managed']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('breadcrumbs.2.items', function ($actions) use ($folder, $parent, $root, $volumeModel): bool {
            $actions = $actions->keyBy('label');
            $rename = $actions->get('Rename folder')['action']['detail'];
            $move = $actions->get('Move folder')['action']['detail'];

            return $actions->keys()->all() === [
                'New subfolder',
                'Rename folder',
                'Move folder',
                'Delete folder',
            ]
                && $rename['folderIds'] === [$folder->id]
                && $move['folderIds'] === [$folder->id]
                && $move['sources'] === ["volume:{$volumeModel->uid}"]
                && $move['defaultSource'] === "volume:{$volumeModel->uid}"
                && array_column($move['defaultSourcePath'], 'folderId') === [$root->id, $parent->id]
                && $move['disabledFolderIds'] === [$folder->id, $parent->id]
                && str_contains($move['redirectUrl'], '/assets/testvolume/parent');
        }));
});

it('runs element actions on the assets in the subfolder on screen', function (bool $selectAll) {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    $volume = Volumes::getVolumeById($volumeModel->id);
    $folder = Folders::ensureFolderByFullPathAndVolume('pages', $volume);
    $rootAsset = Asset::factory()->createElement([
        'volumeId' => $volumeModel->id,
        'folderId' => Folders::getRootFolderByVolumeId($volumeModel->id)->id,
    ]);
    $folderAsset = Asset::factory()->createElement([
        'volumeId' => $volumeModel->id,
        'folderId' => $folder->id,
    ]);

    $source = null;
    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume/pages']))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$source): void {
            $source = $page->toArray()['props']['source'];
        });

    postJson(action(PerformElementActionController::class), [
        'elementAction' => DeleteAssets::class,
        'elementType' => AssetElement::class,
        'context' => 'index',
        'source' => $source['keyPath'] ?? $source['key'],
        ...($selectAll ? ['selectAll' => true] : ['elementIds' => [$folderAsset->id]]),
    ])->assertOk();

    expect(AssetElement::find()->id($folderAsset->id)->exists())->toBeFalse()
        ->and(AssetElement::find()->id($rootAsset->id)->exists())->toBeTrue();
})->with([
    'selected assets' => false,
    'every asset' => true,
]);

it('runs element actions on the descendant assets a subfolder search lists', function (bool $selectAll) {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    $volume = Volumes::getVolumeById($volumeModel->id);
    $child = Folders::ensureFolderByFullPathAndVolume('parent/child', $volume);
    $nestedAsset = Asset::factory()->createElement([
        'volumeId' => $volumeModel->id,
        'folderId' => $child->id,
        'filename' => 'nested-needle.txt',
        'kind' => 'text',
    ]);
    Search::indexElementAttributes($nestedAsset);

    $props = null;
    get(route('craft.cp.assets.index', [
        'defaultSource' => 'testvolume/parent',
        'search' => 'nested-needle',
        'includeSubfolders' => 1,
    ]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

    postJson(action(PerformElementActionController::class), [
        'elementAction' => DeleteAssets::class,
        'elementType' => AssetElement::class,
        'context' => 'index',
        'source' => $props['source']['keyPath'] ?? $props['source']['key'],
        'criteria' => [...$props['queryCriteria'], 'search' => 'nested-needle'],
        ...($selectAll ? ['selectAll' => true] : ['elementIds' => [$nestedAsset->id]]),
    ])->assertOk();

    expect(AssetElement::find()->id($nestedAsset->id)->exists())->toBeFalse();
})->with([
    'selected assets' => false,
    'every asset' => true,
]);

it('optionally searches the current folder’s descendants', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    $volume = Volumes::getVolumeById($volumeModel->id);
    $child = Folders::ensureFolderByFullPathAndVolume('parent/child', $volume);
    $nestedAsset = Asset::factory()->createElement([
        'volumeId' => $volumeModel->id,
        'folderId' => $child->id,
        'filename' => 'nested-needle.txt',
        'kind' => 'text',
    ]);
    Search::indexElementAttributes($nestedAsset);

    $url = route('craft.cp.assets.index', [
        'defaultSource' => 'testvolume/parent',
        'search' => 'nested-needle',
        'viewMode' => 'table',
    ]);

    get($url, ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.canSearchSubfolders', true)
        ->assertJsonPath('props.includeSubfolders', false)
        ->assertJsonMissing(['id' => $nestedAsset->id]);

    get("{$url}&includeSubfolders=1", ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.canSearchSubfolders', true)
        ->assertJsonPath('props.includeSubfolders', true)
        ->assertJsonFragment(['id' => $nestedAsset->id]);
});

it('optionally filters the current folder’s descendants, listing only the matching files', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    $volume = Volumes::getVolumeById($volumeModel->id);
    $child = Folders::ensureFolderByFullPathAndVolume('parent/child', $volume);
    $match = Asset::factory()->createElement([
        'volumeId' => $volumeModel->id,
        'folderId' => $child->id,
        'filename' => 'nested-needle.txt',
        'kind' => 'text',
    ]);
    Asset::factory()->createElement([
        'volumeId' => $volumeModel->id,
        'folderId' => $child->id,
        'filename' => 'nested-other.txt',
        'kind' => 'text',
    ]);

    $query = [
        'defaultSource' => 'testvolume/parent',
        'viewMode' => 'table',
    ];
    $condition = [
        'class' => AssetCondition::class,
        'conditionRules' => [[
            'class' => FilenameConditionRule::class,
            'operator' => 'bw',
            'value' => 'nested-needle',
        ]],
    ];

    // Browsing alone doesn't offer it
    get(route('craft.cp.assets.index', [...$query, 'includeSubfolders' => 1]), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.canSearchSubfolders', false)
        ->assertJsonPath('props.includeSubfolders', false)
        ->assertJsonFragment(['isFolder' => true]);

    get(route('craft.cp.assets.index', [...$query, 'condition' => $condition]), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.canSearchSubfolders', true)
        ->assertJsonPath('props.includeSubfolders', false)
        ->assertJsonMissing(['id' => $match->id]);

    $response = get(route('craft.cp.assets.index', [...$query, 'condition' => $condition, 'includeSubfolders' => 1]), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.canSearchSubfolders', true)
        ->assertJsonPath('props.includeSubfolders', true);

    // Neither the other file nor the child folder
    expect($response->json('props.data.*.id'))->toBe([$match->id]);
});

it('offers descendant search after redirecting to the implicitly selected default volume', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    Folders::ensureFolderByFullPathAndVolume('child', Volumes::getVolumeById($volumeModel->id));

    $response = get(route('craft.cp.assets.index', ['search' => 'needle']), ['X-Inertia' => 'true'])
        ->assertRedirect();

    get($response->headers->get('Location'), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.source.key', "volume:{$volumeModel->uid}")
        ->assertJsonPath('props.canSearchSubfolders', true);
});

it('lets plugins add buttons for the folder on screen', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    $folder = Folders::ensureFolderByFullPathAndVolume('parent', Volumes::getVolumeById($volumeModel->id));

    Event::listen(function (FolderActionsResolving $event) {
        $event->actions[] = [
            'label' => "Generate in {$event->folder->name} ({$event->context})",
            'action' => ['type' => 'event', 'name' => 'my-plugin:generate', 'detail' => ['folderId' => $event->folder->id]],
        ];
    });

    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume/parent']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('folderActions', 1)
            ->where('folderActions.0.label', 'Generate in parent (index)')
            ->where('folderActions.0.action.detail.folderId', $folder->id)
            ->where('breadcrumbs.1.items', fn ($items): bool => ! $items->contains('label', 'Generate in parent (index)'))
        );
});

it('provides folder actions separately from element actions', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    Folders::ensureFolderByFullPathAndVolume('managed', Volumes::getVolumeById($volumeModel->id));

    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('actions', function ($actions): bool {
                $folderActions = $actions->where('appliesTo', 'folders');

                return $folderActions->pluck('label')->all() === [
                    'Rename folder',
                    'Move folder',
                    'Delete folder',
                ] && $actions->where('appliesTo', 'elements')->isNotEmpty();
            })
        );
});

it('limits the Move folder picker to volumes folders can move into', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    Folders::ensureFolderByFullPathAndVolume('managed', Volumes::getVolumeById($volumeModel->id));

    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('actions', function ($actions) use ($volumeModel): bool {
                $sources = $actions->firstWhere('key', 'move-folder')['action']['detail']['sources'];

                return in_array("volume:{$volumeModel->uid}", $sources, true)
                    && collect($sources)->doesntContain(fn (string $key): bool => str_contains($key, 'temp'));
            })
        );
});

it('hands asset file actions to the page as client events', function () {
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    $root = Folders::getRootFolderByVolumeId($volumeModel->id);

    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('actions', function ($actions) use ($root): bool {
                $actions = $actions->keyBy('key');
                $move = $actions->get('move-assets');

                return $actions->get('rename-file')['action'] === ['type' => 'event', 'name' => 'assets:rename-file']
                    && $actions->get('rename-file')['selectionAttribute'] === 'movable'
                    && $actions->get('copy-reference-tag')['action'] === ['type' => 'event', 'name' => 'assets:copy-reference-tag']
                    && $actions->get('edit-image')['selectionAttribute'] === 'imageEditable'
                    && array_key_exists('imageEditorRatios', $actions->get('edit-image')['action']['detail'])
                    && $move['action']['name'] === 'assets:move-assets'
                    && $move['action']['detail']['sources'] !== []
                    && $move['action']['detail']['disabledFolderIds'] === [$root->id];
            })
        );
});

it('offers Show in folder only when searching or filtering subfolders', function (array $query, bool $offered) {
    Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);

    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume', ...$query]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('actions', fn ($actions): bool => $actions->contains('key', 'show-in-folder') === $offered)
        );
})->with([
    'browsing' => [[], false],
    'searching the folder' => [['search' => 'photo'], false],
    'searching subfolders' => [['search' => 'photo', 'includeSubfolders' => 1], true],
    'filtering the folder' => [['condition' => ['class' => AssetCondition::class, 'conditionRules' => [['class' => FilenameConditionRule::class, 'operator' => 'bw', 'value' => 'photo']]]], false],
    'filtering subfolders' => [['condition' => ['class' => AssetCondition::class, 'conditionRules' => [['class' => FilenameConditionRule::class, 'operator' => 'bw', 'value' => 'photo']]], 'includeSubfolders' => 1], true],
]);

it('gives asset rows what their file actions need', function () {
    Queue::fake();
    $volumeModel = Volume::factory()->create([
        'disk' => 'test-disk',
        'handle' => 'testvolume',
    ]);
    $rootFolderId = Folders::getRootFolderByVolumeId($volumeModel->id)->id;
    Asset::factory()->createElement([
        'volumeId' => $volumeModel->id,
        'folderId' => $rootFolderId,
        'filename' => 'photo.jpg',
        'kind' => 'image',
        'width' => 400,
        'height' => 300,
    ]);

    get(route('craft.cp.assets.index', ['defaultSource' => 'testvolume', 'viewMode' => 'table']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.assetFilename', 'photo.jpg')
            ->where('data.0.folderId', $rootFolderId)
            ->where('data.0.imageWidth', 400)
            ->where('data.0.imageHeight', 300)
            ->where('data.0.capabilities.movable', true)
            ->where('data.0.capabilities.replaceable', true)
            ->has('data.0.capabilities.imageEditable')
            ->has('data.0.capabilities.hasUrl')
        );
});

class CustomThumbnailIndexAsset extends AssetElement
{
    protected function thumbUrl(int $size, ImageTransformMode $mode = ImageTransformMode::Fit): ?string
    {
        return 'https://example.test/subclass-thumbnail.jpg';
    }
}

it('gives the index a header trail like every other index has', function () {
    $volume = Volume::factory()->create([
        'disk' => 'disk:test-disk',
        'handle' => 'testvolume',
        'name' => 'Test Volume',
    ]);

    $cpTrigger = Cms::config()->routing->cpTrigger;

    // The folder chain in the pane is the trail *within* a volume. These are
    // the trail *to* it, which the header had none of.
    get("/{$cpTrigger}/assets/{$volume->handle}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('crumbs', fn (Collection $crumbs): bool => $crumbs->count() === 2
                && $crumbs->first()['label'] === 'Assets'
                && str_ends_with((string) $crumbs->first()['href'], '/assets')
                && $crumbs->last()['label'] === 'Test Volume'
                && $crumbs->last()['href'] === null
            )
            ->etc()
        );
});

it('leaves the bare index a single crumb', function () {
    $cpTrigger = Cms::config()->routing->cpTrigger;

    get("/{$cpTrigger}/assets")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('crumbs', fn (Collection $crumbs): bool => $crumbs->isNotEmpty()
                && $crumbs->first()['label'] === 'Assets'
            )
            ->etc()
        );
});
