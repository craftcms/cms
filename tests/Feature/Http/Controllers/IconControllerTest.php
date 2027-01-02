<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\IconSets;
use CraftCms\Cms\Http\Controllers\IconController;
use CraftCms\Cms\Support\CmsAssets;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    File::ensureDirectoryExists(CmsAssets::resourcesPath('icons/solid'));
    File::ensureDirectoryExists(CmsAssets::resourcesPath('icons/custom-icons'));

    $indexPath = CmsAssets::resourcesPath('icons/index.php');

    if (! File::exists($indexPath)) {
        File::put($indexPath, <<<'php_WRAP'
            <?php
            return [
                'gear' => [
                    'name' => ' gear ',
                    'terms' => ' cog cogwheel configuration gear mechanical modify settings sprocket tool wheel ',
                    'pro' => false,
                    'styles' => ['solid', 'regular', 'light', 'thin', 'duotone'],
               ],
               '00' => [
                    'name' => ' 00 ',
                    'terms' => '',
                    'pro' => true,
                    'styles' => ['solid', 'regular', 'light', 'thin', 'duotone'],
               ],
            ];
        php_WRAP);
    }

    // Free
    if (! File::exists(CmsAssets::resourcesPath('icons/solid/gear.svg'))) {
        File::put(CmsAssets::resourcesPath('icons/solid/gear.svg'), '<svg></svg>');
    }

    // Pro
    if (! File::exists(CmsAssets::resourcesPath('icons/solid/00.svg'))) {
        File::put(CmsAssets::resourcesPath('icons/solid/00.svg'), '<svg></svg>');
    }

    // Custom
    if (! File::exists(CmsAssets::resourcesPath('icons/custom-icons/element-card.svg'))) {
        File::put(CmsAssets::resourcesPath('icons/custom-icons/element-card.svg'), '<svg></svg>');
    }
});

describe('iconSvg', function (): void {
    test('svg returns JSON response with icon SVG markup', function (): void {
        get(action([IconController::class, 'svg'], ['icon' => 'gear']))
            ->assertOk()
            ->assertHeader('content-type', 'application/json')
            ->assertJsonStructure(['iconSvg']);
    });

    test('svg picks the icon from the query string on GET requests, not the request body', function (): void {
        $gear = get(action([IconController::class, 'svg'], ['icon' => 'gear']))->json('iconSvg');

        $this->json('GET', action([IconController::class, 'svg'], ['icon' => 'gear']), ['icon' => 'info'])
            ->assertOk()
            ->assertExactJson(['iconSvg' => $gear]);
        $this->json('GET', action([IconController::class, 'svg']), ['icon' => 'gear'])
            ->assertJsonValidationErrors(['icon']);
        // QUERY requests carry their input in the body.
        $this->json('QUERY', action([IconController::class, 'svg']), ['icon' => 'gear'])
            ->assertOk()
            ->assertExactJson(['iconSvg' => $gear]);
    });

    test('svg requires icon parameter', function (): void {
        postJson(action([IconController::class, 'svg']))
            ->assertJsonValidationErrors(['icon']);
    });

    test('svg validates icon is string', function (): void {
        postJson(action([IconController::class, 'svg']), [
            'icon' => 123,
        ])->assertJsonValidationErrors(['icon']);
    });

    test('svg processes legacy icon names', function (): void {
        $json = get(action([IconController::class, 'svg'], ['icon' => 'settings']))
            ->assertOk()
            ->json();

        expect($json['iconSvg'])
            ->toBeString()
            ->toContain('<svg');
    });

    test('svg handles custom icons', function (): void {
        $json = get(action([IconController::class, 'svg'], ['icon' => 'element-card']))
            ->assertOk()
            ->json();

        expect($json['iconSvg'])
            ->toBeString()
            ->toContain('<svg');
    });

    test('svg returns empty string for invalid icons', function (): void {
        $json = get(action([IconController::class, 'svg'], ['icon' => 'non-existent-icon-xyz']))
            ->assertOk()
            ->json();

        expect($json['iconSvg'])->toBe('');
    });

    test('svg rejects icon names that could be used for path traversal', function (string $icon): void {
        get(action([IconController::class, 'svg'], ['icon' => $icon]))->assertBadRequest();
    })->with([
        '../../../../etc/passwd',
        '@webroot/index.php',
        'foo/bar',
        'foo.svg',
    ]);
});

describe('pickerOptions', function (): void {
    test('pickerOptions returns JSON response with correct structure', function (): void {
        get(action([IconController::class, 'pickerOptions']))
            ->assertOk()
            ->assertHeader('content-type', 'application/json')
            ->assertJsonStructure(['icons' => [['name', 'svg']]]);
    });

    test('pickerOptions lists each icon by name with its SVG', function (): void {
        $icons = collect(get(action([IconController::class, 'pickerOptions']))
            ->assertOk()
            ->json('icons'));

        $gear = $icons->firstWhere('name', 'gear');

        expect($gear)->not->toBeNull()
            ->and($gear['svg'])->toContain('<svg');
    });

    test('pickerOptions validates search parameter rejects non-string', function (): void {
        postJson(action([IconController::class, 'pickerOptions']), [
            'search' => 123,
        ])->assertJsonValidationErrors(['search']);
    });

    test('pickerOptions validates freeOnly parameter rejects non-boolean', function (): void {
        postJson(action([IconController::class, 'pickerOptions']), [
            'freeOnly' => 'yes',
        ])->assertJsonValidationErrors(['freeOnly']);
    });

    test('pickerOptions excludes pro icons when freeOnly is true', function (): void {
        $json = get(action([IconController::class, 'pickerOptions'], ['freeOnly' => true]))
            ->assertOk()
            ->json();

        $names = collect($json['icons'])->pluck('name')->all();

        // Should contain free icons (checking for a known free icon: '0')
        expect($names)->toContain('gear');

        // Should not contain pro icons (checking for a known pro icon: '00')
        expect($names)->not->toContain('00');
    });

    test('pickerOptions includes pro icons when freeOnly is false', function (): void {
        $json = get(action([IconController::class, 'pickerOptions'], ['freeOnly' => false]))
            ->assertOk()
            ->json();

        $names = collect($json['icons'])->pluck('name')->all();

        // Should contain both free and pro icons
        expect($names)
            ->toContain('gear')  // free icon
            ->toContain('00'); // pro icon
    });

    test('pickerOptions defaults freeOnly to true', function (): void {
        $json = get(action([IconController::class, 'pickerOptions']))
            ->assertOk()
            ->json();

        $names = collect($json['icons'])->pluck('name')->all();

        // Should not contain pro icons by default
        expect($names)->not->toContain('00');
    });

    test('pickerOptions filters icons by search term', function (): void {
        $json = get(action([IconController::class, 'pickerOptions'], ['search' => 'cog']))
            ->assertOk()
            ->json();

        $names = collect($json['icons'])->pluck('name')->all();

        // Should contain icons matching 'cog' in name or terms
        expect($names)
            ->toContain('gear');
    });

    test('pickerOptions handles multi-word search', function (): void {
        $json = get(action([IconController::class, 'pickerOptions'], ['search' => 'cog modify']))
            ->assertOk()
            ->json();

        $names = collect($json['icons'])->pluck('name')->all();

        // Should find icons that match both terms
        expect($names)->toContain('gear');
    });

    test('pickerOptions returns empty list for non-matching search', function (): void {
        $json = get(action([IconController::class, 'pickerOptions'], ['search' => 'xyznonexistent']))
            ->assertOk()
            ->json();

        expect($json['icons'])->toBe([]);
    });

    test('pickerOptions treats empty search string as no search', function (): void {
        $jsonWithEmpty = get(action([IconController::class, 'pickerOptions'], ['search' => '']))
            ->assertOk()
            ->json();

        $jsonWithoutSearch = get(action([IconController::class, 'pickerOptions']))
            ->assertOk()
            ->json();

        // Both should return the same result (all free icons)
        expect($jsonWithEmpty['icons'])->toBe($jsonWithoutSearch['icons']);
    });

    test('pickerOptions caches results for non-search requests', function (): void {
        Cache::forget('icon-picker-options-icons:free');
        Cache::forget('icon-picker-options-icons');

        // First request should generate HTML
        $firstResponse = get(action([IconController::class, 'pickerOptions']))
            ->assertOk()
            ->json();

        // Second request should use cached HTML
        $secondResponse = get(action([IconController::class, 'pickerOptions']))
            ->assertOk()
            ->json();

        expect($firstResponse['icons'])->toBe($secondResponse['icons']);
    });

    test('pickerOptions uses separate cache keys for freeOnly true and false', function (): void {
        Cache::forget('icon-picker-options-icons:free');
        Cache::forget('icon-picker-options-icons');

        $freeOnlyResponse = get(action([IconController::class, 'pickerOptions'], ['freeOnly' => true]))
            ->assertOk()
            ->json();

        $allIconsResponse = get(action([IconController::class, 'pickerOptions'], ['freeOnly' => false]))
            ->assertOk()
            ->json();

        // Results should be different (all icons has more content)
        expect(Cache::has('icon-picker-options-icons:free'))->toBeTrue();
        expect(Cache::has('icon-picker-options-icons'))->toBeTrue();
    });

    test('pickerOptions does not cache search requests', function (): void {
        Cache::forget('icon-picker-options-icons:free');
        Cache::forget('icon-picker-options-icons');

        // Search requests should not be cached
        $searchResponse = get(action([IconController::class, 'pickerOptions'], ['search' => 'zero']))
            ->assertOk()
            ->json();

        expect($searchResponse['icons'])->toBeArray();

        expect(Cache::has('icon-picker-options-icons:free'))->toBeFalse();
        expect(Cache::has('icon-picker-options-icons'))->toBeFalse();
    });
});

describe('custom icon sets', function (): void {
    beforeEach(function (): void {
        $this->iconDir = storage_path('framework/testing/custom-icons-'.Str::uuid());
        File::ensureDirectoryExists($this->iconDir);
        File::put("$this->iconDir/arrow-thing.svg", '<svg viewBox="0 0 10 10"><path d="M0 0h10v10z"/></svg>');
        File::put("$this->iconDir/star.svg", '<svg viewBox="0 0 10 10"><path d="M5 0l5 10H0z"/></svg>');

        Cms::config()->customIconPath = $this->iconDir;
        app()->forgetInstance(IconSets::class);
    });

    afterEach(function (): void {
        Cms::config()->customIconPath = null;
        app()->forgetInstance(IconSets::class);
        File::deleteDirectory($this->iconDir);
    });

    test('svg returns custom icon SVG markup', function (): void {
        expect(get(action([IconController::class, 'svg'], ['icon' => 'custom:arrow-thing']))
            ->assertOk()
            ->json('iconSvg'))->toContain('d="M0 0h10v10z"');
    });

    test('pickerOptions only lists Font Awesome icons by default', function (): void {
        $json = get(action([IconController::class, 'pickerOptions']))->assertOk()->json();

        expect(collect($json['icons'])->pluck('set')->unique()->all())->toBe([IconSets::FONT_AWESOME])
            ->and($json['sets'])->toBe([['handle' => IconSets::FONT_AWESOME, 'name' => 'Font Awesome']]);
    });

    test('pickerOptions lists the requested sets in order', function (): void {
        $json = get(action([IconController::class, 'pickerOptions'], [
            'sets' => [IconSets::CUSTOM, 'nonexistent', IconSets::FONT_AWESOME],
        ]))->assertOk()->json();

        $icons = collect($json['icons']);

        expect(collect($json['sets'])->pluck('handle')->all())->toBe([IconSets::CUSTOM, IconSets::FONT_AWESOME])
            ->and($icons->first())->toMatchArray(['name' => 'arrow-thing', 'value' => 'custom:arrow-thing', 'set' => IconSets::CUSTOM])
            ->and($icons->firstWhere('name', 'gear'))->toMatchArray(['value' => 'gear', 'set' => IconSets::FONT_AWESOME]);
    });

    test('pickerOptions lists every set for *', function (): void {
        expect(collect(get(action([IconController::class, 'pickerOptions'], ['sets' => '*']))
            ->assertOk()
            ->json('sets'))->pluck('handle')->all())->toBe([IconSets::FONT_AWESOME, IconSets::CUSTOM]);
    });

    test('pickerOptions searches custom icon names', function (): void {
        expect(collect(get(action([IconController::class, 'pickerOptions'], ['sets' => [IconSets::CUSTOM], 'search' => 'arrow']))
            ->assertOk()
            ->json('icons'))->pluck('value')->all())->toBe(['custom:arrow-thing']);
    });

    test('pickerOptions rejects a non-array sets value', function (): void {
        postJson(action([IconController::class, 'pickerOptions']), ['sets' => 'custom'])
            ->assertJsonValidationErrors(['sets']);
    });
});
