<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Support\CmsAssets;
use CraftCms\Cms\Support\Html;

describe('resolveIconName', function (): void {
    it('maps legacy aliases', function (): void {
        expect(Icons::resolveIconName('settings'))->toBe('gear');
    });

    it('resolves earth aliases to a concrete earth icon', function (): void {
        expect(Icons::resolveIconName('earth'))->toStartWith('earth-')
            ->and(Icons::resolveIconName('world'))->toStartWith('earth-');
    });
});

describe('resolveIconFamily', function (): void {
    it('returns the physical icon family', function (string $icon, string $family): void {
        expect(Icons::resolveIconFamily($icon))->toBe($family);
    })->with([
        'custom' => ['graphql', 'custom-icons'],
        'unknown' => ['not-an-icon', 'solid'],
    ]);
});

describe('resolveIconData', function (): void {
    it('returns name and family keys for a custom icon', function (): void {
        $data = Icons::resolveIconData('graphql');

        expect($data)->toHaveKeys(['name', 'family'])
            ->and($data['name'])->toBe('graphql')
            ->and($data['family'])->toBe('custom-icons');
    });

    it('returns name and family keys for a system icon', function (): void {
        $data = Icons::resolveIconData('gear');

        expect($data)->toHaveKeys(['name', 'family'])
            ->and($data['name'])->toBe('gear')
            ->and($data['family'])->not->toBe('custom-icons');
    });
});

describe('resolveIconPath', function (): void {
    it('returns a custom-icons path for a custom icon', function (): void {
        $path = Icons::resolveIconPath('graphql');

        expect($path)->toBe(CmsAssets::resourcesPath('icons/custom-icons/graphql.svg'));
    });

    it('resolves legacy icon names', function (): void {
        expect(Icons::resolveIconPath('move'))
            ->toBe(CmsAssets::resourcesPath('icons/custom-icons/grip-dots.svg'));
    });

    it('returns a path ending in .svg for a system icon', function (): void {
        $path = Icons::resolveIconPath('gear');

        expect($path)->toEndWith('gear.svg')
            ->and($path)->not->toContain('custom-icons');
    });
});

describe('svg', function (): void {
    it('returns null for null icon', function (): void {
        expect(Icons::svg(null))->toBeNull();
    });

    it('returns fallback svg when icon is invalid and fallback label exists', function (): void {
        $html = Icons::svg('definitely-not-a-real-icon', fallbackLabel: 'Fallback Label');

        expect($html)->toContain('<svg')
            ->and($html)->toContain('Fallback Label');
    });

    it('loads icons named with their folder', function (string $icon): void {
        $svg = Icons::svg($icon, fallbackLabel: 'Fallback Label');
        preg_match_all('/<path\b[^>]*>/', $svg, $paths);
        preg_match_all('/<path\b[^>]*>/', file_get_contents(CmsAssets::resourcesPath("icons/$icon.svg")), $filePaths);

        expect($svg)->not->toContain('Fallback Label')
            ->and($paths[0])->not->toBeEmpty()->toBe($filePaths[0]);
    })->with(['custom-icons/craft-cms', 'custom-icons/graphql']);

    // An XML declaration is not valid HTML, and the CP feeds these straight to
    // Vue's runtime template compiler, which throws on it in a production
    // build — taking the surrounding subtree down. Several of the bundled
    // custom icons are authored with one, c-outline (the default system icon)
    // among them.
    it('strips the XML declaration from icons that ship with one', function (string $icon): void {
        $svg = Icons::svg($icon);

        expect($svg)->not->toContain('<?xml')
            ->and($svg)->toStartWith('<svg');
    })->with(['c-outline', 'c-debug', 'craft-cms', 'craft-partners', 'default-plugin']);

    it('mirrors the original icon for flipped icon names', function (string $icon, string $original): void {
        $svg = Icons::svg($icon);
        $originalSvg = Icons::svg($original);

        expect($svg)->toContain('style="scale: -1 1;"')
            ->and(Html::parseTagAttributes($svg)['viewBox'])->toBe(Html::parseTagAttributes($originalSvg)['viewBox'])
            ->and(strip_tags($svg, '<path>'))->toBe(strip_tags($originalSvg, '<path>'))
            ->and($originalSvg)->not->toContain('scale');
    })->with([
        ['sidebar-nav-flip', 'sidebar-nav'],
        ['sidebar-nav-flip-light', 'sidebar-nav-light'],
    ]);
});
