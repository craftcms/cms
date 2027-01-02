<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Data\Volume as VolumeData;
use CraftCms\Cms\Asset\Events\VolumeSaving;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Http\Controllers\Settings\VolumesController;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\DomCrawler\Crawler;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/volumes-test/test-disk'),
    ]);

    $this->volumes = app(Volumes::class);
});

function createTestVolume(array $overrides = []): VolumeData
{
    $volumes = app(Volumes::class);

    $volume = new VolumeData(array_merge([
        'name' => 'Test Volume',
        'handle' => 'testVolume',
        'disk' => 'test-disk',
    ], $overrides));

    $volumes->saveVolume($volume);

    app()->forgetInstance(Volumes::class);

    return app(Volumes::class)->getVolumeByHandle($volume->handle);
}

it('requires authentication', function (): void {
    Auth::logout();
    $volume = createTestVolume();

    get(action([VolumesController::class, 'index']))->assertRedirect();
    get(action([VolumesController::class, 'create']))->assertRedirect();
    postJson(action([VolumesController::class, 'renderUi']))->assertUnauthorized();
    postJson(action([VolumesController::class, 'store']))->assertUnauthorized();
    deleteJson(action([VolumesController::class, 'destroy'], ['volumeId' => $volume->id]))->assertUnauthorized();
    postJson(action([VolumesController::class, 'reorder']))->assertUnauthorized();
});

it('requires admin changes', function (): void {
    $volume = createTestVolume();

    Cms::config()->allowAdminChanges = false;

    get(action([VolumesController::class, 'index']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Ui')
            ->where('readOnly', true)
            ->where('ui.nodes.0.props.createUrl', null)
            ->where('ui.nodes.0.props.reorderUrl', null)
            ->where('ui.nodes.0.props.deletable', false)
            ->where('ui.nodes.0.props.rows.0.name.url', action([VolumesController::class, 'edit'], ['volumeId' => $volume->id]))
            ->missing('ui.nodes.0.props.rows.0._deleteUrl'));

    get(action([VolumesController::class, 'edit'], ['volumeId' => $volume->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ui.nodes', fn (Collection $nodes): bool => collect(flattenUiNodes($nodes->toArray()))
                ->filter(fn (array $node): bool => isset($node['control']))
                ->every(fn (array $node): bool => $node['control']['mode'] === 'readOnly'))
            ->where('contentNotice', fn (string $notice): bool => str_contains(
                strip_tags($notice),
                t("Changes to these settings aren\u{2019}t permitted in this environment."),
            )));

    get(action([VolumesController::class, 'create']))->assertForbidden();
    postJson(action([VolumesController::class, 'renderUi']))->assertForbidden();
    postJson(action([VolumesController::class, 'store']), [
        'name' => 'Test',
        'handle' => 'test',
        'disk' => 'test-disk',
    ])->assertForbidden();
    deleteJson(action([VolumesController::class, 'destroy'], ['volumeId' => $volume->id]))->assertForbidden();
    postJson(action([VolumesController::class, 'reorder']), ['ids' => [$volume->id]])->assertForbidden();
});

describe('index', function (): void {
    test('index preserves manual order with edit links, copyable handles, and named deletion', function (): void {
        $firstVolume = createTestVolume(['name' => 'Volume B', 'handle' => 'volumeB', 'subpath' => 'b']);
        $secondVolume = createTestVolume(['name' => 'Volume A', 'handle' => 'volumeA', 'subpath' => 'a']);

        get(action([VolumesController::class, 'index']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Ui')
                ->where('ui.nodes.0.props.reorderUrl', action([VolumesController::class, 'reorder']))
                ->where('ui.nodes.0.props.deletable', true)
                ->where('ui.nodes.0.props.rows', function (Collection $rows) use ($firstVolume, $secondVolume): bool {
                    expect($rows->pluck('id')->all())->toBe([$firstVolume->id, $secondVolume->id]);

                    $row = $rows[0];
                    $handle = new Crawler($row['handle']['html'])->filter('craft-copy-attribute');

                    expect($row['name']['label'])->toBe('Volume B')
                        ->and($row['name']['url'])->toBe(action([VolumesController::class, 'edit'], ['volumeId' => $firstVolume->id]))
                        ->and($row['_deleteUrl'])->toBe(action([VolumesController::class, 'destroy'], ['volumeId' => $firstVolume->id]))
                        ->and($row['_deleteConfirmMessage'])->toBe('Are you sure you want to delete “Volume B”?')
                        ->and($handle->attr('value'))->toBe('volumeB')
                        ->and($handle->text())->toBe('volumeB');

                    return true;
                }));
    });

    test('empty index offers volume creation', function (): void {
        get(action([VolumesController::class, 'index']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Ui')
                ->where('ui.nodes.0.props.rows', [])
                ->where('ui.nodes.0.props.emptyMessage', t('No volumes exist yet.'))
                ->where('ui.nodes.0.props.createLabel', t('New volume'))
                ->where('ui.nodes.0.props.createUrl', action([VolumesController::class, 'create'])));
    });
});

describe('create / edit', function (): void {
    test('create renders a functional UI', function (): void {
        get(action([VolumesController::class, 'create']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('title', t('Create a new asset volume'))
                ->where('ui.values.volumeId', null)
                ->where('ui.values.name', '')
                ->where('submit.url', action([VolumesController::class, 'store']))
                ->where('ui.nodes', function (Collection $nodes): bool {
                    $nodes = collect(flattenUiNodes($nodes->toArray()));
                    $paths = $nodes->pluck('control.path');

                    return $nodes->contains(
                        fn (array $node): bool => ($node['control']['path'] ?? null) === ['disk']
                            && collect($node['control']['props']['options'] ?? [])->contains('value', 'test-disk'),
                    )
                        && $paths->contains(['hasUrls'])
                        && $nodes->contains(
                            fn (array $node): bool => ($node['control']['path'] ?? null) === ['subpath']
                                && ! empty($node['control']['props']['textExpanderTriggers']),
                        )
                        && $paths->doesntContain(['transformFsHandle'])
                        && $paths->doesntContain(['transformSubpath'])
                        && $nodes->contains(
                            fn (array $node): bool => ($node['control']['path'] ?? null) === ['assetTransformer']
                                && collect($node['control']['props']['options'] ?? [])->contains('value', 'craft')
                                && collect($node['control']['props']['options'] ?? [])->contains(
                                    fn (array $option): bool => $option['value'] === '' && $option['label'] === t('Default ({driver})', ['driver' => 'craft']),
                                ),
                        );
                }));
    });

    test('edit loads existing volume', function (): void {
        $volume = createTestVolume();

        get(action([VolumesController::class, 'edit'], ['volumeId' => $volume->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('title', $volume->name)
                ->where('ui.values.volumeId', $volume->id)
                ->where('ui.values.name', $volume->name)
                ->where('ui.values.handle', $volume->handle));
    });

    test('filesystem options disable targets used by other root volumes', function (): void {
        $volume = createTestVolume();
        $hasDiskOption = fn (bool $disabled): Closure => fn (Collection $nodes): bool => collect(flattenUiNodes($nodes->toArray()))->contains(
            fn (array $node): bool => ($node['control']['path'] ?? null) === ['disk']
                && collect($node['control']['props']['options'] ?? [])
                    ->flatMap(fn (array $item): array => $item['options'] ?? [$item])
                    ->contains(fn (array $option): bool => $option['value'] === 'test-disk' && $option['disabled'] === $disabled),
        );

        get(action([VolumesController::class, 'create']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ui.nodes', $hasDiskOption(true)));

        get(action([VolumesController::class, 'edit'], ['volumeId' => $volume->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ui.nodes', $hasDiskOption(false)));
    });

    test('submits slideout saves to the volume endpoint', function (): void {
        get(action([VolumesController::class, 'create']), [
            'Accept' => 'application/json',
            'X-Craft-Container-Id' => 'volume-slideout',
            'X-Requested-With' => 'XMLHttpRequest',
        ])
            ->assertOk()
            ->assertJsonPath('formAttributes.action', Url::cpUrl('settings/assets/volumes'));
    });

    test('preserves entered values when the UI refreshes', function (): void {
        postJson(action([VolumesController::class, 'renderUi']), [
            'values' => [
                'volumeId' => null,
                'name' => 'New Volume',
                'handle' => 'newVolume',
                'disk' => 'test-disk',
                'hasUrls' => true,
                'subpath' => '',
                'titleTranslationMethod' => 'site',
                'titleTranslationKeyFormat' => '',
                'altTranslationMethod' => 'none',
                'altTranslationKeyFormat' => '',
                'fieldLayout' => [],
            ],
            'scope' => [],
        ])
            ->assertOk()
            ->assertJsonPath('ui.values.handle', 'newVolume')
            ->assertJsonPath('ui.values.disk', 'test-disk')
            ->assertJsonPath('ui.values.hasUrls', true);
    });

    test('edit returns 404 for non-existent volume', function (): void {
        get(action([VolumesController::class, 'edit'], ['volumeId' => 999]))
            ->assertNotFound();
    });
});

describe('store', function (): void {
    it('rejects a list of disks', function (): void {
        postJson(action([VolumesController::class, 'store']), ['disk' => ['test-disk']])
            ->assertJsonValidationErrors(['disk']);
    });

    test('store creates volume with valid data', function (): void {
        $response = postJson(
            action([VolumesController::class, 'store']),
            [
                'name' => 'New Volume',
                'handle' => 'newVolume',
                'disk' => 'test-disk',
                'hasUrls' => true,
            ],
            ['Accept' => 'text/html', 'X-Inertia' => 'true'],
        );

        app()->forgetInstance(Volumes::class);
        $volume = app(Volumes::class)->getVolumeByHandle('newVolume');
        expect($volume)->not()->toBeNull();
        expect($volume->name)->toBe('New Volume')
            ->and($volume->hasUrls)->toBeTrue();
        $response->assertRedirect(Url::cpUrl("settings/assets/volumes/{$volume->id}"));
    });

    test('store returns the persisted field layout ID for a new volume', function (): void {
        $response = postJson(action([VolumesController::class, 'store']), [
            'name' => 'New Volume',
            'handle' => 'newVolume',
            'disk' => 'test-disk',
            'fieldLayout' => ['tabs' => [['name' => 'Metadata']]],
        ])->assertOk();

        $fieldLayoutId = DB::table(Table::VOLUMES)->where('handle', 'newVolume')->value('fieldLayoutId');

        expect($fieldLayoutId)->not->toBeNull();
        $response->assertJsonPath('volume.fieldLayoutId', (int) $fieldLayoutId);
    });

    test('store updates existing volume', function (): void {
        $volume = createTestVolume();

        postJson(action([VolumesController::class, 'store']), [
            'volumeId' => $volume->id,
            'name' => 'Updated Volume',
            'handle' => 'testVolume',
            'disk' => 'test-disk',
        ])->assertOk();

        app()->forgetInstance(Volumes::class);
        $updated = app(Volumes::class)->getVolumeByHandle('testVolume');
        expect($updated->name)->toBe('Updated Volume');
    });

    test('store rejects an invalid title translation method without changing the volume', function (): void {
        $volume = createTestVolume(['titleTranslationMethod' => TranslationMethod::Language]);

        postJson(action([VolumesController::class, 'store']), [
            'volumeId' => $volume->id,
            'name' => $volume->name,
            'handle' => $volume->handle,
            'disk' => $volume->disk,
            'titleTranslationMethod' => 'not-a-method',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.titleTranslationMethod.0', 'The selected title translation method is invalid.');

        $this->assertDatabaseHas(Table::VOLUMES, ['id' => $volume->id, 'titleTranslationMethod' => 'language']);
        expect(ProjectConfig::get("volumes.{$volume->uid}.titleTranslationMethod"))->toBe('language');
    });

    test('store saves the asset transformer', function (string $assetTransformer): void {
        postJson(action([VolumesController::class, 'store']), [
            'name' => 'New Volume',
            'handle' => 'newVolume',
            'disk' => 'test-disk',
            'assetTransformer' => $assetTransformer,
        ])->assertOk();

        app()->forgetInstance(Volumes::class);
        $volume = app(Volumes::class)->getVolumeByHandle('newVolume');
        expect($volume->assetTransformer)->toBe($assetTransformer)
            ->and(ProjectConfig::get("volumes.{$volume->uid}.assetTransformer"))->toBe($assetTransformer);
    })->with(['craft', '$CRAFT_TEST_UNSET_ASSET_TRANSFORMER']);

    test('store rejects unregistered asset transformers', function (): void {
        postJson(action([VolumesController::class, 'store']), [
            'name' => 'New Volume',
            'handle' => 'newVolume',
            'disk' => 'test-disk',
            'assetTransformer' => 'missing',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('assetTransformer');
    });

    test('store saves the propagation method', function (): void {
        postJson(action([VolumesController::class, 'store']), [
            'name' => 'New Volume',
            'handle' => 'newVolume',
            'disk' => 'test-disk',
            'propagationMethod' => 'all',
        ])->assertOk();

        app()->forgetInstance(Volumes::class);
        expect(app(Volumes::class)->getVolumeByHandle('newVolume')->propagationMethod)->toBe(PropagationMethod::All);
    });

    test('store defaults new volumes to custom propagation', function (): void {
        postJson(action([VolumesController::class, 'store']), [
            'name' => 'New Volume',
            'handle' => 'newVolume',
            'disk' => 'test-disk',
        ])->assertOk();

        app()->forgetInstance(Volumes::class);
        expect(app(Volumes::class)->getVolumeByHandle('newVolume')->propagationMethod)->toBe(PropagationMethod::Custom);
    });

    test('store rejects unsupported propagation methods', function (): void {
        postJson(action([VolumesController::class, 'store']), [
            'name' => 'New Volume',
            'handle' => 'newVolume',
            'disk' => 'test-disk',
            'propagationMethod' => 'siteGroup',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('propagationMethod');
    });

    test('store returns validation errors for invalid data', function (): void {
        postJson(action([VolumesController::class, 'store']), [
            'name' => '',
            'handle' => '',
            'disk' => '',
        ])->assertUnprocessable();
    });

    test('store validates changes made by saving event listeners', function (): void {
        Event::listen(VolumeSaving::class, function (VolumeSaving $event): void {
            $event->volume->handle = '';
        });

        postJson(action([VolumesController::class, 'store']), [
            'name' => 'New Volume',
            'handle' => 'newVolume',
            'disk' => 'test-disk',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('handle');
    });
});

describe('delete', function (): void {
    test('delete removes volume', function (): void {
        $volume = createTestVolume();

        deleteJson(action([VolumesController::class, 'destroy'], ['volumeId' => $volume->id]))->assertOk();

        app()->forgetInstance(Volumes::class);
        get(action([VolumesController::class, 'index']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ui.nodes.0.props.rows', fn (Collection $rows): bool => $rows->pluck('id')->doesntContain($volume->id)));
    });
});

describe('reorder', function (): void {
    test('rejects malformed reorder IDs without changing volume order', function (Closure $ids): void {
        $first = createTestVolume(['name' => 'Volume A', 'handle' => 'volumeA', 'subpath' => 'a']);
        $second = createTestVolume(['name' => 'Volume B', 'handle' => 'volumeB', 'subpath' => 'b']);
        ProjectConfig::rebuild();

        postJson(action([VolumesController::class, 'reorder']), ['ids' => $ids($first->id, $second->id)])
            ->assertUnprocessable();

        app()->forgetInstance(Volumes::class);
        expect(app(Volumes::class)->getAllVolumes()->pluck('id')->all())->toBe([$first->id, $second->id]);
    })->with([
        'JSON string' => [fn (int $first, int $second): string => json_encode([$second, $first])],
        'duplicate IDs' => [fn (int $first, int $second): array => [$second, $first, $second]],
        'non-integer ID' => [fn (int $first, int $second): array => [$second, 'invalid', $first]],
    ]);

    test('reorder changes volume order', function (): void {
        $volume1 = createTestVolume(['name' => 'Volume A', 'handle' => 'volumeA', 'subpath' => 'a']);
        $volume2 = createTestVolume(['name' => 'Volume B', 'handle' => 'volumeB', 'subpath' => 'b']);

        ProjectConfig::rebuild();

        postJson(action([VolumesController::class, 'reorder']), [
            'ids' => [$volume2->id, $volume1->id],
        ])->assertOk();

        app()->forgetInstance(Volumes::class);
        get(action([VolumesController::class, 'index']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ui.nodes.0.props.rows', fn (Collection $rows): bool => $rows->pluck('id')->all() === [$volume2->id, $volume1->id]));
    });
});
