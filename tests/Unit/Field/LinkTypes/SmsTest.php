<?php

declare(strict_types=1);

use CraftCms\Cms\Field\LinkTypes\Sms;

test('normalizeValue', function (string $value, string $expected): void {
    expect(new Sms()->normalizeValue($value))->toBe($expected);
})->with([
    ['sms:123', 'sms:123'],
    ['123', 'sms:123'],
    ['sms:123?body=hello there', 'sms:123&body=hello%20there'],
]);
