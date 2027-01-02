<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Components\Select;
use Symfony\Component\DomCrawler\Crawler;

it('renders a selected native option in the web component', function (): void {
    $crawler = new Crawler(Select::make()
        ->id('language')
        ->name('language')
        ->value('en')
        ->options([
            ['label' => 'French', 'value' => 'fr'],
            ['label' => 'English', 'value' => 'en'],
        ])
        ->required()
        ->toHtml());

    expect($crawler->filter('craft-select[name="language"][required]'))->toHaveCount(1)
        ->and($crawler->filter('select#language.form-control[name="language"][required][slot="input"]'))->toHaveCount(1)
        ->and($crawler->filter('option[value="en"][selected]')->text())->toBe('English');
});

it('renders multiple values and disabled options', function (): void {
    $crawler = new Crawler(Select::make()
        ->id('topics')
        ->name('topics[]')
        ->value(['one', 'two'])
        ->multiple()
        ->options([
            ['label' => 'One', 'value' => 'one'],
            ['label' => 'Two', 'value' => 'two', 'disabled' => true],
        ])
        ->toHtml());

    expect($crawler->filter('craft-select select[multiple][name="topics[]"]'))->toHaveCount(1)
        ->and($crawler->filter('option[selected]'))->toHaveCount(2)
        ->and($crawler->filter('option[value="two"][disabled]'))->toHaveCount(1);
});

it('heads runs of options sharing a group with an optgroup', function (): void {
    $crawler = new Crawler(Select::make()
        ->name('sort')
        ->value('field:abc')
        ->options([
            ['label' => 'Structure', 'value' => 'structure'],
            ['label' => 'Title', 'value' => 'title', 'group' => null],
            ['label' => 'Body', 'value' => 'field:abc', 'group' => 'Fields'],
            ['label' => 'Summary', 'value' => 'field:def', 'group' => 'Fields'],
        ])
        ->toHtml());

    expect($crawler->filter('select > option')->each(fn (Crawler $node) => $node->attr('value')))
        ->toBe(['structure', 'title'])
        ->and($crawler->filter('select > optgroup[label="Fields"] > option')->each(fn (Crawler $node) => $node->attr('value')))
        ->toBe(['field:abc', 'field:def'])
        ->and($crawler->filter('optgroup option[value="field:abc"][selected]'))->toHaveCount(1);
});
