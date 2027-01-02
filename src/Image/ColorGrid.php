<?php

declare(strict_types=1);

namespace CraftCms\Cms\Image;

/**
 * Builds and smooths grids of an image's region colors.
 *
 * Colors are mixed in linear light, weighted by opacity, so a region of fine black and white detail averages to the
 * gray it reads as, rather than a darker one, and transparent pixels don't tint what they're mixed with.
 *
 * @see Images::colors()
 * @see Data\ImageColors::$grid
 * @since 6.0.0
 */
class ColorGrid
{
    /**
     * Averages an image's pixels into a grid of regions.
     *
     * Pixels that straddle a region's edge count toward it by how much of them it covers.
     *
     * @param  list<array{int, int, int, float}>  $pixels  The image's pixels, row by row, as red, green, and blue values
     *                                                     from 0 to 255, and an alpha value from 0 to 1
     * @return list<list<string>> Rows of hex colors, top to bottom
     */
    public static function average(array $pixels, int $width, int $height, int $columns, int $rows): array
    {
        $grid = [];

        for ($row = 0; $row < $rows; $row++) {
            $top = $row * $height / $rows;
            $bottom = ($row + 1) * $height / $rows;
            $cells = [];

            for ($column = 0; $column < $columns; $column++) {
                $left = $column * $width / $columns;
                $right = ($column + 1) * $width / $columns;
                $weights = 0.0;
                $sums = [0.0, 0.0, 0.0, 0.0];

                for ($y = (int) floor($top); $y < (int) ceil($bottom); $y++) {
                    $coverageY = min($y + 1, $bottom) - max($y, $top);

                    for ($x = (int) floor($left); $x < (int) ceil($right); $x++) {
                        $weight = (min($x + 1, $right) - max($x, $left)) * $coverageY;
                        $weights += $weight;
                        $sums = self::add($sums, self::premultiplied($pixels[$y * $width + $x]), $weight);
                    }
                }

                $cells[] = self::hex(array_map(fn (float $sum): float => $sum / $weights, $sums));
            }

            $grid[] = $cells;
        }

        return $grid;
    }

    /**
     * Finds how light the darker and lighter parts of each of an image’s regions are, for choosing text colors that
     * are legible over them.
     *
     * Each pixel counts toward the region its center is in. Pixels that are mostly transparent are left out, since
     * what shows through them depends on what’s behind the image.
     *
     * @param  list<array{int, int, int, float}>  $pixels  The image’s pixels, row by row, as red, green, and blue values
     *                                                     from 0 to 255, and an alpha value from 0 to 1
     * @return list<list<array{float, float}|null>> Rows of each region’s 10th and 90th percentile WCAG relative
     *                                              luminance, top to bottom, or `null` for regions with no mostly
     *                                              opaque pixels
     *
     * @see Data\ImageColors::$luminance
     */
    public static function luminance(array $pixels, int $width, int $height, int $columns, int $rows): array
    {
        $cells = array_fill(0, $rows, array_fill(0, $columns, []));

        foreach ($pixels as $index => [$red, $green, $blue, $alpha]) {
            if ($alpha < 0.5) {
                continue;
            }

            $x = $index % $width;
            $y = intdiv($index, $width);
            $column = min($columns - 1, (int) floor(($x + 0.5) * $columns / $width));
            $row = min($rows - 1, (int) floor(($y + 0.5) * $rows / $height));
            $cells[$row][$column][] = self::relativeLuminance($red, $green, $blue);
        }

        return array_map(fn (array $row): array => array_map(function (array $values): ?array {
            if ($values === []) {
                return null;
            }

            sort($values);

            return [round(self::percentile($values, 0.1), 3), round(self::percentile($values, 0.9), 3)];
        }, $row), $cells);
    }

    /**
     * Returns the WCAG relative luminance of an sRGB color, from 0 (black) to 1 (white).
     */
    public static function relativeLuminance(int $red, int $green, int $blue): float
    {
        return 0.2126 * self::toLinear($red) + 0.7152 * self::toLinear($green) + 0.0722 * self::toLinear($blue);
    }

    /**
     * Returns a percentile of sorted values, interpolating between the two nearest ones.
     *
     * @param  non-empty-list<float>  $sorted
     */
    private static function percentile(array $sorted, float $fraction): float
    {
        $position = (count($sorted) - 1) * $fraction;
        $lower = (int) floor($position);
        $upper = min(count($sorted) - 1, $lower + 1);

        return $sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($position - $lower);
    }

    /**
     * Scales a grid up with Catmull-Rom interpolation between the regions' centers, so it can be scaled up further
     * without the creases that bilinear scaling leaves between regions.
     *
     * @param  list<list<string>>  $grid  Rows of hex colors
     * @return list<list<string>> Rows of hex colors, `$scale` times as many in each direction
     */
    public static function interpolate(array $grid, int $scale): array
    {
        $colors = array_map(fn (array $row): array => array_map(
            fn (string $color): array => self::premultiplied(self::parse($color)),
            $row,
        ), $grid);
        $rows = count($colors);
        $columns = count($colors[0] ?? []);

        // Interpolating across then down is the same as a bicubic filter, for a fraction of the work. Rows of the same
        // length share their taps, as do all columns, so each set is only worked out once.
        $rowTaps = [];
        $wide = [];

        foreach ($colors as $row) {
            $line = [];

            foreach ($rowTaps[count($row)] ??= self::taps(count($row), $columns * $scale, $scale) as [$a, $b, $c, $d, $wa, $wb, $wc, $wd]) {
                $line[] = self::mix($row[$a], $row[$b], $row[$c], $row[$d], $wa, $wb, $wc, $wd);
            }

            $wide[] = $line;
        }

        $output = [];

        foreach (self::taps($rows, $rows * $scale, $scale) as [$a, $b, $c, $d, $wa, $wb, $wc, $wd]) {
            $cells = [];

            foreach ($wide[$a] as $x => $color) {
                $cells[] = self::hex(self::mix($color, $wide[$b][$x], $wide[$c][$x], $wide[$d][$x], $wa, $wb, $wc, $wd));
            }

            $output[] = $cells;
        }

        return $output;
    }

    /**
     * Returns which four inputs each output pixel of a line mixes, and their Catmull-Rom weights.
     *
     * @return list<array{int, int, int, int, float, float, float, float}>
     */
    private static function taps(int $count, int $length, int $scale): array
    {
        $last = $count - 1;
        $taps = [];

        for ($index = 0; $index < $length; $index++) {
            // Where this output pixel's center falls between the input's region centers
            $position = ($index + 0.5) / $scale - 0.5;
            $start = (int) floor($position);
            $t = $position - $start;
            $taps[] = [
                max(0, min($last, $start - 1)),
                max(0, min($last, $start)),
                max(0, min($last, $start + 1)),
                max(0, min($last, $start + 2)),
                ((-$t + 2) * $t - 1) * $t / 2,
                ((3 * $t - 5) * $t * $t + 2) / 2,
                ((-3 * $t + 4) * $t + 1) * $t / 2,
                ($t - 1) * $t * $t / 2,
            ];
        }

        return $taps;
    }

    /**
     * Sums four premultiplied colors by their weights.
     *
     * @param  array{float, float, float, float}  $a
     * @param  array{float, float, float, float}  $b
     * @param  array{float, float, float, float}  $c
     * @param  array{float, float, float, float}  $d
     * @return array{float, float, float, float}
     */
    private static function mix(array $a, array $b, array $c, array $d, float $wa, float $wb, float $wc, float $wd): array
    {
        return [
            0.0 + $a[0] * $wa + $b[0] * $wb + $c[0] * $wc + $d[0] * $wd,
            0.0 + $a[1] * $wa + $b[1] * $wb + $c[1] * $wc + $d[1] * $wd,
            0.0 + $a[2] * $wa + $b[2] * $wb + $c[2] * $wc + $d[2] * $wd,
            0.0 + $a[3] * $wa + $b[3] * $wb + $c[3] * $wc + $d[3] * $wd,
        ];
    }

    /**
     * @param  array{float, float, float, float}  $sums
     * @param  array{float, float, float, float}  $color
     * @return array{float, float, float, float}
     */
    private static function add(array $sums, array $color, float $weight): array
    {
        return [
            $sums[0] + $color[0] * $weight,
            $sums[1] + $color[1] * $weight,
            $sums[2] + $color[2] * $weight,
            $sums[3] + $color[3] * $weight,
        ];
    }

    /**
     * @param  array{int, int, int, float}  $color
     * @return array{float, float, float, float} Linear red, green, and blue, multiplied by alpha, then alpha
     */
    private static function premultiplied(array $color): array
    {
        [$red, $green, $blue, $alpha] = $color;

        return [
            self::toLinear($red) * $alpha,
            self::toLinear($green) * $alpha,
            self::toLinear($blue) * $alpha,
            $alpha,
        ];
    }

    /**
     * Parses a `#rrggbb` or `#rrggbbaa` hex color.
     *
     * @return array{int, int, int, float} Red, green, and blue values from 0 to 255, and an alpha value from 0 to 1
     */
    public static function parse(string $hex): array
    {
        return [
            (int) hexdec(substr($hex, 1, 2)),
            (int) hexdec(substr($hex, 3, 2)),
            (int) hexdec(substr($hex, 5, 2)),
            strlen($hex) > 7 ? hexdec(substr($hex, 7, 2)) / 255 : 1.0,
        ];
    }

    /**
     * Formats a premultiplied linear color as `#rrggbb`, or `#rrggbbaa` if it isn't fully opaque.
     *
     * @param  array{float, float, float, float}  $color
     */
    private static function hex(array $color): string
    {
        [$red, $green, $blue, $alpha] = $color;

        // Unpremultiplied by the unclamped alpha, so an interpolated alpha that overshoots 1 doesn't brighten the color.
        if ($alpha > 0) {
            $red = self::toSrgb($red / $alpha);
            $green = self::toSrgb($green / $alpha);
            $blue = self::toSrgb($blue / $alpha);
        } else {
            $red = 0;
            $green = 0;
            $blue = 0;
        }

        $alphaByte = (int) round(max(0.0, min(1.0, $alpha)) * 255);

        return $alphaByte < 255
            ? sprintf('#%02x%02x%02x%02x', $red, $green, $blue, $alphaByte)
            : sprintf('#%02x%02x%02x', $red, $green, $blue);
    }

    /**
     * Converts an sRGB channel from 0 to 255 to linear light, from 0 to 1.
     */
    public static function toLinear(int $channel): float
    {
        $value = $channel / 255;

        return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }

    /**
     * Converts linear light from 0 to 1 to an sRGB channel from 0 to 255.
     */
    public static function toSrgb(float $linear): int
    {
        $linear = max(0.0, min(1.0, $linear));
        $value = $linear <= 0.0031308 ? $linear * 12.92 : 1.055 * $linear ** (1 / 2.4) - 0.055;

        return (int) round($value * 255);
    }
}
