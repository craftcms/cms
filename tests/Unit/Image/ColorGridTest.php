<?php

declare(strict_types=1);

use CraftCms\Cms\Image\ColorGrid;

describe('average', function (): void {
    it('mixes colors in linear light', function (): void {
        $pixels = [[0, 0, 0, 1.0], [255, 255, 255, 1.0]];

        expect(ColorGrid::average($pixels, 2, 1, 1, 1))->toBe([['#bcbcbc']]);
    });

    it('splits pixels that straddle regions by how much of them each covers', function (): void {
        $pixels = [[255, 0, 0, 1.0], [0, 0, 255, 1.0], [0, 0, 255, 1.0]];

        expect(ColorGrid::average($pixels, 3, 1, 2, 1))->toBe([['#d5009c', '#0000ff']]);
    });

    it('doesn’t let transparent pixels tint the colors they’re mixed with', function (): void {
        $pixels = [[200, 30, 40, 1.0], [0, 0, 0, 0.0]];

        expect(ColorGrid::average($pixels, 2, 1, 1, 1))->toBe([['#c81e2880']]);
    });
});

describe('interpolate', function (): void {
    it('scales a grid up by the given factor', function (): void {
        $grid = ColorGrid::interpolate(array_fill(0, 3, array_fill(0, 4, '#3a6ea5')), 3);

        expect($grid)->toHaveCount(9)->each->toBe(array_fill(0, 12, '#3a6ea5'));
    });

    it('keeps the colors placeholders and BlurHashes were made with', function (): void {
        // Asset placeholders and BlurHashes are built from these colors, so they shouldn't shift by even one step
        expect(ColorGrid::interpolate([['#000000', '#ff8000'], ['#3a6ea580', '#ffffff']], 2))->toBe([
            ['#000000', '#7b2e00', '#e66300', '#ff7300fe'],
            ['#000030e3', '#82584fea', '#e99774fa', '#ffa97f'],
            ['#001e7693', '#999aacae', '#f0e0ddea', '#fff0ea'],
            ['#00359b6e', '#a7bad493', '#f3fbffe3', '#ffffff'],
        ]);
    });

    it('keeps transparent regions transparent', function (): void {
        $row = ColorGrid::interpolate([['#3a6ea5', '#3a6ea500']], 2)[0];

        expect($row[0])->toBe('#3a6ea5')
            ->and(array_last($row))->toBe('#00000000');
    });
});

describe('luminance', function (): void {
    it('finds how light the darker and lighter parts of each region are', function (): void {
        // The same image the browser sampler’s tests use, so the two stay in step
        $pixels = [];

        for ($y = 0; $y < 30; $y++) {
            for ($x = 0; $x < 40; $x++) {
                $pixels[] = [($x * 7 + $y * 13) % 256, ($x * $y) % 256, ($x + $y * 3) % 256, 1.0];
            }
        }

        expect(ColorGrid::luminance($pixels, 40, 30, 4, 3))->toBe([
            [[0.004, 0.084], [0.032, 0.299], [0.096, 0.457], [0.021, 0.512]],
            [[0.072, 0.259], [0.036, 0.607], [0.024, 0.597], [0.11, 0.616]],
            [[0.02, 0.485], [0.072, 0.651], [0.119, 0.659], [0.024, 0.598]],
        ]);
    });

    it('leaves mostly transparent pixels out', function (): void {
        $pixels = [[0, 0, 0, 1.0], [255, 255, 255, 0.4], [255, 255, 255, 0.4], [255, 255, 255, 0.4]];

        expect(ColorGrid::luminance($pixels, 4, 1, 2, 1))->toBe([[[0.0, 0.0], null]]);
    });
});
