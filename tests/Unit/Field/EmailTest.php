<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Email;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\DomCrawler\Crawler;

it('keeps an address with a quoted local part inside its preview link', function (): void {
    $field = new Email;
    $address = '"onmouseover=alert(1)//"@example.com';

    expect(Validator::make(['email' => $address], ['email' => $field->getElementRules(new Entry)])->passes())->toBeTrue();

    $link = new Crawler($field->getPreviewHtml($address, new Entry))->filter('a');

    expect($link->count())->toBe(1)
        ->and($link->attr('href'))->toBe("mailto:$address")
        ->and($link->attr('onmouseover'))->toBeNull()
        ->and($link->text())->toBe($address);
});
