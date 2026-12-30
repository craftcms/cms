<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Range;

test('normalizeValue', function (mixed $value, int|float|null $expected) {
    expect(new Range()->normalizeValue($value, null))->toBe($expected);
})->with([
    'int' => [5, 5],
    'float' => [5.5, 5.5],
    'int string' => ['5', 5],
    'float string' => ['5.5', 5.5],
    'empty string' => ['', null],
    'null' => [null, null],
    'non-numeric string' => ['abc', null],
    // Saved by a Number field that showed a unit, before the field was converted
    'array without locale' => [['value' => '5'], 5],
    'number with a unit' => [['value' => 42, 'unit' => 'meter'], 42],
]);

test('getPreviewHtml shows the suffix as text', function () {
    $field = new Range(['suffix' => '<i>s</i>']);

    expect($field->getPreviewHtml(5, new Entry))->toBe('5&lt;i&gt;s&lt;/i&gt;');
});

test('previewPlaceholderHtml ignores negative steps', function () {
    $field = new Range(['min' => 0, 'max' => 3, 'step' => -1]);

    for ($i = 0; $i < 50; $i++) {
        expect($field->previewPlaceholderHtml(null, null))->toBeIn(['0', '1', '2', '3']);
    }
});

test('previewPlaceholderHtml counts steps from min', function () {
    $field = new Range(['min' => 1, 'max' => 7, 'step' => 3]);
    $samples = [];

    for ($i = 0; $i < 50; $i++) {
        $samples[] = $field->previewPlaceholderHtml(null, null);
    }

    expect(array_values(array_unique($samples)))->toEqualCanonicalizing(['1', '4', '7']);
});

test('previewPlaceholderHtml handles more steps than PHP_INT_MAX', function () {
    $field = new Range(['min' => -5, 'max' => 5, 'step' => 1e-18]);

    for ($i = 0; $i < 20; $i++) {
        $sample = (float) str_replace(',', '', $field->previewPlaceholderHtml(null, null));

        expect($sample)->toBeGreaterThanOrEqual(-5)
            ->and($sample)->toBeLessThanOrEqual(5);
    }
});
