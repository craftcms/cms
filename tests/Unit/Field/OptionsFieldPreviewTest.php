<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\BaseOptionsField;
use CraftCms\Cms\Field\Checkboxes;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\MultiSelect;
use CraftCms\Cms\Field\RadioButtons;
use Symfony\Component\DomCrawler\Crawler;

it('shows option labels and values as text in its preview', function (BaseOptionsField $field, mixed $value) {
    $body = new Crawler($field->getPreviewHtml($field->normalizeValue($value, null), new Entry))->filter('body');

    expect($body->filter('i')->count())->toBe(0)
        ->and($body->text())->toBe('<i>x</i>');
})->with([
    'custom Checkboxes value' => fn (): array => [
        new Checkboxes([
            'customOptions' => true,
            'options' => [['label' => 'A', 'value' => 'a', 'default' => false]],
        ]),
        ['<i>x</i>'],
    ],
    'custom Radio Buttons value' => fn (): array => [
        new RadioButtons([
            'customOptions' => true,
            'options' => [['label' => 'A', 'value' => 'a', 'default' => false]],
        ]),
        '<i>x</i>',
    ],
    'Dropdown value that’s no longer an option' => fn (): array => [
        new Dropdown([
            'options' => [['label' => 'A', 'value' => 'a', 'default' => false]],
        ]),
        '<i>x</i>',
    ],
    'Dropdown option label' => fn (): array => [
        new Dropdown([
            'options' => [['label' => '<i>x</i>', 'value' => 'a', 'default' => false]],
        ]),
        'a',
    ],
    'Multi-select option label' => fn (): array => [
        new MultiSelect([
            'options' => [['label' => '<i>x</i>', 'value' => 'a', 'default' => false]],
        ]),
        ['a'],
    ],
]);
