<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Date as DateField;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Support\Facades\Date;

test('date and time previews in another language are marked with it, and numeric ones aren’t', function () {
    Cms::config()->timezone('UTC');
    $value = Date::parse('2026-11-04 09:00:00', 'UTC');

    [$time, $date, $field] = I18N::withLocale('de-DE', 'el-GR', fn () => [
        new Time()->getPreviewHtml($value, new Entry),
        new DateField(['showDate' => true, 'showTime' => false])->getPreviewHtml($value, new Entry),
        new DateField(['showDate' => false, 'showTime' => true])->getPreviewHtml($value, new Entry),
    ]);

    expect($time)->toBe("<span lang=\"el-GR\">9:00\u{202F}π.μ.</span>")
        ->and($field)->toBe($time)
        ->and($date)->toBe('4/11/2026');
});
