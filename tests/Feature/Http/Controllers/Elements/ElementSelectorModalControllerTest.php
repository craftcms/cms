<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Conditions\FilenameConditionRule;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Events\FolderActionsResolving;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Element\Conditions\TitleConditionRule;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Http\Controllers\Elements\ElementSelectorModalController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Search;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Tests\TestClasses\Field\ModeThumbnailField;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    $this->postBody = fn (array $payload = []) => postJson(
        action(ElementSelectorModalController::class),
        array_merge([
            'context' => ElementSources::CONTEXT_MODAL,
            'elementType' => Entry::class,
            'viewMode' => 'table',
        ], $payload),
        ['Accept' => 'application/json'],
    );
});

it('serves the index props the modal renders from', function (): void {
    $response = ($this->postBody)();

    $response->assertOk();
    expect($response->json('html'))->toBeNull();

    $props = $response->json('props');
    expect($props)->toBeArray();
    expect($props['elementType'])->toBe(Entry::class);
    expect($props['sources'])->toBeArray()->not->toBeEmpty();
});

it('leaves the rows out of a first payload that names no view mode', function (): void {
    EntryModel::factory()->createElement();

    $props = ($this->postBody)(['viewMode' => null])->assertOk()->json('props');

    expect($props['sources'])->not->toBeEmpty()
        ->and($props)->not->toHaveKeys(['data', 'pagination', 'structure']);
    expect(($this->postBody)()->json('props.data'))->toHaveCount(1);
});

it('resolves sources in the modal context, not the index context', function (): void {
    $props = ($this->postBody)()->json('props');

    expect($props['context'])->toBe(ElementSources::CONTEXT_MODAL);
});

it('uses fit for modal thumbnail presence and list rendering', function (string $supportedMode, bool $hasThumb): void {
    $entry = EntryModel::factory()->withField('thumbnail', ModeThumbnailField::class, value: $supportedMode)
        ->createElementWithFields()->element;
    $layout = $entry->getFieldLayout();
    $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];
    expect(Fields::saveLayout($layout))->toBeTrue();

    $response = ($this->postBody)()->assertOk();
    expect($response->json('props.data.0.elementInfo.hasThumb'))->toBe($hasThumb);
    $title = $response->json('props.data.0.title');
    if ($hasThumb) {
        expect($title)->toContainTag('craft-thumbnail', ['mode' => 'fit', 'sizes' => 'calc(30rem/16)']);
    } else {
        expect($title)->not->toContainTag('craft-thumbnail');
    }
})->with(['fit provider' => ['fit', true], 'crop-only provider' => ['crop', false]]);

it('narrows the sources to the ones the opener allows', function (?string $source): void {
    $sourceKeys = fn (array $payload) => collect(
        ($this->postBody)($payload)->json('props.sources')
    )
        ->where('type', '!=', ElementSources::TYPE_HEADING)
        ->pluck('key')
        ->filter()
        ->values()
        ->all();

    // Users rather than entries: they're the fixture type with more than one
    // source, so narrowing can actually be observed.
    $all = $sourceKeys(['elementType' => User::class]);
    expect($all)->toContain('admins', 'inactive');
    expect(count($all))->toBeGreaterThan(2);

    expect($sourceKeys([
        'elementType' => User::class,
        'sources' => ['admins', 'inactive'],
    ]))->toBe(['admins', 'inactive']);

    UserModel::factory()->createElement(['active' => false, 'pending' => false]);
    $props = ($this->postBody)(['elementType' => User::class, 'sources' => ['inactive'], 'source' => $source])->json('props');
    expect($props['source']['key'])->toBe('inactive')
        ->and($props['pagination']['total'])->toBe(1)->and($props['data'])->toHaveCount(1);
})->with(['absent' => null, 'invalid' => 'missing', 'not allowed' => 'admins']);

// A click in the modal is a selection. A linked title would instead navigate
// the CP behind the modal to the element's edit screen, dropping the selection
// the opener was collecting — so nothing in the modal's payload links out.
//
// Users rather than entries throughout: they're the fixture type that actually
// has rows, and they support all three view modes.
describe('titles are not links', function (): void {
    // Without this the rest would pass for the wrong reason — an element with no
    // edit URL renders unlinked everywhere, modal or not.
    beforeEach(fn () => expect(User::findOne()->getCpEditUrl())->not->toBeNull());

    it('renders table titles as plain chips rather than links', function (): void {
        $titles = collect(($this->postBody)(['elementType' => User::class])->json('props.data'))
            ->pluck('title');

        expect($titles)->not->toBeEmpty();
        $titles->each(fn (string $title) => expect($title)
            ->toContain('craft-chip')
            ->not->toContain('CpLink'));
    });

    it('hands thumbs no url to navigate to', function (): void {
        $thumbs = collect(($this->postBody)([
            'elementType' => User::class,
            'viewMode' => 'thumbs',
        ])->json('props.data'));

        expect($thumbs)->not->toBeEmpty();
        $thumbs->each(fn (array $thumb) => expect($thumb['url'])->toBeNull());
    });
});

describe('asset folders', function (): void {
    beforeEach(function (): void {
        config()->set('filesystems.disks.test-disk', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/element-selector-modal-test/test-disk'),
        ]);

        $this->volume = Volumes::getVolumeById(Volume::factory()->create([
            'disk' => 'test-disk',
            'handle' => 'testvolume',
            'name' => 'Test volume',
        ])->id);

        $this->postAssets = fn (array $payload = []) => ($this->postBody)([
            'elementType' => Asset::class,
            'source' => "volume:{$this->volume->uid}",
            // What the Assets field sends; folders are only listed when asked for.
            'showFolders' => true,
            ...$payload,
        ])->assertOk()->json('props');
    });

    it('marks folder rows so they can’t be selected', function (): void {
        $first = Folders::ensureFolderByFullPathAndVolume('first', $this->volume)->id;
        $second = Folders::ensureFolderByFullPathAndVolume('second', $this->volume)->id;

        $rows = collect(($this->postAssets)()['data']);

        expect($rows->pluck('isFolder')->all())->toBe([true, true])
            ->and($rows->pluck('id')->all())
            ->toEqualCanonicalizing(["folder:{$first}", "folder:{$second}"]);
    });

    it('links folder titles’ labels to the folder', function (): void {
        Folders::ensureFolderByFullPathAndVolume('a-subfolder', $this->volume);

        $title = ($this->postAssets)()['data'][0]['title'];

        // Only the label is the link, not the whole chip.
        expect($title)->toStartWith('<craft-chip')
            ->toMatch('/<a class="label-link" href="[^"]*assets\/testvolume\/a-subfolder" data-folder-link>/');
    });

    it('links folder labels in the card and thumb views', function (): void {
        Folders::ensureFolderByFullPathAndVolume('a-subfolder', $this->volume);

        $card = ($this->postAssets)(['viewMode' => 'cards'])['data'][0];
        $thumb = ($this->postAssets)(['viewMode' => 'thumbs'])['data'][0];

        expect($card['cardContentHtml'])
            ->toMatch('/<a class="label-link" href="[^"]*assets\/testvolume\/a-subfolder" data-folder-link>/')
            ->and($thumb['url'])->toBeNull()
            ->and($thumb['labelUrl'])->toEndWith('assets/testvolume/a-subfolder')
            ->and($thumb['labelLinkAttributes'])->toBe(['data-folder-link' => '']);
    });

    it('keeps folder links in read-only mode', function (): void {
        Folders::ensureFolderByFullPathAndVolume('a-subfolder', $this->volume);

        $title = ($this->postAssets)(['readOnly' => true])['data'][0]['title'];

        expect($title)->toMatch('/<a class="label-link" href="[^"]*assets\/testvolume\/a-subfolder" data-folder-link>/');
    });

    it('lists the requested subfolder, with a trail back to the volume root', function (): void {
        Folders::ensureFolderByFullPathAndVolume('parent/child', $this->volume);
        $parent = Folders::findFolder(['volumeId' => $this->volume->id, 'path' => 'parent/']);

        $props = ($this->postAssets)(['folderId' => $parent->id]);

        expect(collect($props['data'])->pluck('label')->all())->toBe(['child'])
            // Uploads land in the folder on screen.
            ->and($props['source']['data']['folder-id'])->toBe($parent->id)
            ->and(collect($props['folderBreadcrumbs'])->map(fn (array $crumb) => [$crumb['label'], $crumb['folderId']])->all())
            ->toBe([
                ['Test volume', Folders::getRootFolderByVolumeId($this->volume->id)->id],
                ['parent', $parent->id],
            ]);
    });

    it('lets plugins add buttons for the folder on screen, but not in the folder picker', function (): void {
        $parent = Folders::ensureFolderByFullPathAndVolume('parent', $this->volume);
        $root = Folders::getRootFolderByVolumeId($this->volume->id);

        Event::listen(function (FolderActionsResolving $event): void {
            $event->actions[] = [
                'label' => "Generate in {$event->folder->id} ({$event->context})",
                'action' => ['type' => 'event', 'name' => 'my-plugin:generate'],
            ];
        });

        expect(($this->postAssets)(['folderId' => $parent->id])['folderActions'])->toBe([[
            'label' => "Generate in {$parent->id} (modal)",
            'action' => ['type' => 'event', 'name' => 'my-plugin:generate'],
        ]])
            ->and(($this->postAssets)()['folderActions'][0]['label'])->toBe("Generate in {$root->id} (modal)")
            ->and(($this->postAssets)(['folderId' => $parent->id, 'foldersOnly' => true])['folderActions'])->toBe([])
            ->and(($this->postBody)()->json('props.folderActions'))->toBe([]);
    });

    it('searches subfolders when asked to, as the assets index does', function (): void {
        $child = Folders::ensureFolderByFullPathAndVolume('parent/child', $this->volume);
        $parent = Folders::findFolder(['volumeId' => $this->volume->id, 'path' => 'parent/']);
        $nestedAsset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $child->id,
            'filename' => 'nested-needle.txt',
            'kind' => 'text',
        ]);
        Search::indexElementAttributes($nestedAsset);

        $search = ['folderId' => $parent->id, 'search' => 'nested-needle'];
        $ids = fn (array $props) => collect($props['data'])->pluck('id')->all();

        $props = ($this->postAssets)($search);
        expect($props['canSearchSubfolders'])->toBeTrue()
            ->and($ids($props))->not->toContain($nestedAsset->id);

        $props = ($this->postAssets)([...$search, 'includeSubfolders' => 1]);
        expect($props['includeSubfolders'])->toBeTrue()
            ->and($ids($props))->toContain($nestedAsset->id);

        $props = ($this->postAssets)([...$search, 'includeSubfolders' => 1, 'showFolders' => false]);
        expect($props['canSearchSubfolders'])->toBeFalse()
            ->and($props['includeSubfolders'])->toBeFalse()
            ->and($ids($props))->not->toContain($nestedAsset->id);
    });

    it('filters subfolders when asked to, listing only the matching files', function (): void {
        $child = Folders::ensureFolderByFullPathAndVolume('parent/child', $this->volume);
        $parent = Folders::findFolder(['volumeId' => $this->volume->id, 'path' => 'parent/']);
        $nestedAsset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $child->id,
            'filename' => 'nested-needle.txt',
            'kind' => 'text',
        ]);

        $folder = ['folderId' => $parent->id, 'includeSubfolders' => 1];
        $filter = ['condition' => [
            'class' => AssetCondition::class,
            'conditionRules' => [[
                'class' => FilenameConditionRule::class,
                'operator' => 'bw',
                'value' => 'nested',
            ]],
        ]];
        $ids = fn (array $props) => collect($props['data'])->pluck('id')->all();

        $props = ($this->postAssets)($folder);
        expect($props['canSearchSubfolders'])->toBeFalse()
            ->and($props['includeSubfolders'])->toBeFalse()
            ->and($ids($props))->toBe(["folder:{$child->id}"]);

        $props = ($this->postAssets)([...$folder, ...$filter]);
        expect($props['canSearchSubfolders'])->toBeTrue()
            ->and($props['includeSubfolders'])->toBeTrue()
            ->and($ids($props))->toBe([$nestedAsset->id]);

        // The folder picker still lists the subfolders
        $props = ($this->postAssets)([...$folder, ...$filter, 'foldersOnly' => true]);
        expect($ids($props))->toBe(["folder:{$child->id}"]);
    });

    it('keeps a subfolder source within that subfolder', function (): void {
        $child = Folders::ensureFolderByFullPathAndVolume('restricted/child', $this->volume);
        Folders::ensureFolderByFullPathAndVolume('outside', $this->volume);
        $restricted = Folders::findFolder(['volumeId' => $this->volume->id, 'path' => 'restricted/']);
        $sources = ["volume:{$this->volume->uid}", "volume:{$this->volume->uid}/folder:{$restricted->uid}"];
        $crumbs = fn (array $props) => collect($props['folderBreadcrumbs'])->pluck('folderId')->all();

        $props = ($this->postAssets)([
            'source' => "folder:{$restricted->uid}",
            'sources' => $sources,
            'folderId' => Folders::getRootFolderByVolumeId($this->volume->id)->id,
        ]);

        expect(collect($props['data'])->pluck('label')->all())->toBe(['child'])
            ->and($crumbs($props))->toBe([$restricted->id]);

        $props = ($this->postAssets)(['source' => "folder:{$restricted->uid}", 'sources' => $sources, 'folderId' => $child->id]);

        expect($crumbs($props))->toBe([$restricted->id, $child->id]);
    });

    it('ignores a requested folder outside the current volume', function (): void {
        Folders::ensureFolderByFullPathAndVolume('mine', $this->volume);
        $otherVolumeId = Volume::factory()->create(['disk' => 'test-disk'])->id;
        Volumes::reset();
        $otherVolume = Volumes::getVolumeById($otherVolumeId);
        $elsewhere = Folders::ensureFolderByFullPathAndVolume('elsewhere', $otherVolume)->id;

        $props = ($this->postAssets)(['folderId' => $elsewhere]);

        expect(collect($props['data'])->pluck('label')->all())->toBe(['mine'])
            ->and($props['folderBreadcrumbs'])->toHaveCount(1);
    });
});

it('keeps the opener’s selection condition when the user changes the filters', function (): void {
    EntryModel::factory()->createElement(['title' => 'Allowed']);
    EntryModel::factory()->createElement(['title' => 'Excluded']);

    $titleCondition = fn (string $operator, string $value) => [
        'class' => EntryCondition::class,
        'elementType' => Entry::class,
        'conditionRules' => [
            ['class' => TitleConditionRule::class, 'operator' => $operator, 'value' => $value],
        ],
    ];

    $response = ($this->postBody)([
        'selectionCondition' => $titleCondition('=', 'Allowed'),
        'condition' => $titleCondition('!=', 'Neither'),
    ])->assertOk();

    expect(collect($response->json('props.data'))->pluck('label')->all())->toBe(['Allowed']);
});

it('excludes the target IDs supplied by replacement modals', function (): void {
    $first = EntryModel::factory()->createElement();
    $second = EntryModel::factory()->createElement();
    $replacement = EntryModel::factory()->createElement();

    $response = ($this->postBody)([
        'criteria' => ['id' => ['not', $first->id, $second->id]],
    ])->assertOk();

    expect(array_column($response->json('props.data'), 'id'))->toBe([$replacement->id]);
});

describe('read-only indexes', function (): void {
    it('links table titles to their elements', function (): void {
        $titles = collect(($this->postBody)([
            'elementType' => User::class,
            'readOnly' => true,
        ])->json('props.data'))->pluck('title');

        expect($titles)->not->toBeEmpty();
        $titles->each(fn (string $title) => expect($title)->toContain('CpLink'));
    });

    it('hands thumbs the url to navigate to', function (): void {
        $thumbs = collect(($this->postBody)([
            'elementType' => User::class,
            'viewMode' => 'thumbs',
            'readOnly' => true,
        ])->json('props.data'));

        expect($thumbs)->not->toBeEmpty();
        $thumbs->each(fn (array $thumb) => expect($thumb['url'])->not->toBeNull());
    });

    it('narrows the elements by the requested criteria', function (): void {
        $user = UserModel::factory()->createElement();

        $props = ($this->postBody)([
            'elementType' => User::class,
            'readOnly' => true,
            'criteria' => ['id' => $user->id],
        ])->json('props');

        expect($props['pagination']['total'])->toBe(1);
    });
});

describe('read-only card view', function (): void {
    beforeEach(function (): void {
        $this->cardContent = fn (bool $readOnly) => ($this->postBody)([
            'elementType' => User::class,
            'viewMode' => 'cards',
            'readOnly' => $readOnly,
        ])->json('props.data.0.cardContentHtml');
    });

    it('links card titles to their elements', function (): void {
        expect(($this->cardContent)(true))->toContain('href="');
    });

    it('leaves card titles unlinked when selecting', function (): void {
        expect(($this->cardContent)(false))->not->toContain('href="');
    });
});

it('shows entry statuses on cards when their entry type shows the Status field', function (bool $showStatusField): void {
    $entryType = EntryType::factory()->create(['showStatusField' => $showStatusField]);
    $section = Section::factory()->withEntryTypes($entryType)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();

    $cardContent = ($this->postBody)([
        'viewMode' => 'cards',
        'criteria' => ['id' => $entry->id],
    ])->json('props.data.0.cardContentHtml');

    expect($cardContent)->toBeString();

    if ($showStatusField) {
        expect($cardContent)->toContain('<craft-badge fill="live" shape="circle">Live</craft-badge>');
    } else {
        expect($cardContent)->not->toContain('<craft-badge');
    }
})->with([
    'Status field shown' => true,
    'Status field hidden' => false,
]);
