<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Json;
use Symfony\Component\DomCrawler\Crawler;

it('shows JSON as text in its preview', function (mixed $value, string $json): void {
    $field = new Json;
    $code = new Crawler($field->getPreviewHtml($field->normalizeValueFromRequest($value, null), new Entry))->filter('code');

    expect($code->count())->toBe(1)
        ->and($code->filter('img')->count())->toBe(0)
        ->and($code->text())->toBe($json);
})->with([
    'valid JSON' => ['{"a":"<img src=x onerror=alert(1)>"}', '{"a":"<img src=x onerror=alert(1)>"}'],
    'invalid JSON' => ['{"a": <img src=x onerror=alert(1)>', '{"a": <img src=x onerror=alert(1)>'],
]);
