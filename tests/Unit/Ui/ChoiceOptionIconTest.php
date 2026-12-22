<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

function iconChoiceHtml(ChoicePresentation $presentation): Crawler
{
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Field::make('Options', Choice::make('options')
            ->presentation($presentation)
            ->multiple($presentation === ChoicePresentation::Checkboxes)
            ->options([
                ['label' => 'Icon', 'value' => 'icon', 'icon' => 'star', 'color' => '#ff0000'],
                ['label' => 'Color', 'value' => 'color', 'color' => '#00ff00'],
                ['label' => 'Plain', 'value' => 'plain'],
            ])),
    ]), new UiContext);

    return new Crawler(app(UiHtmlRenderer::class)->render($payload));
}

it('shows each option’s icon or color before its label', function (ChoicePresentation $presentation) {
    $crawler = iconChoiceHtml($presentation);

    expect($crawler->filter('craft-icon'))->toHaveCount(1)
        ->and($crawler->filter('craft-icon')->attr('style'))->toBe('color: #ff0000;')
        ->and($crawler->filter('craft-indicator'))->toHaveCount(1)
        ->and($crawler->filter('craft-indicator')->attr('fill'))->toBe('#00ff00');
})->with([
    'checkboxes' => ChoicePresentation::Checkboxes,
    'radios' => ChoicePresentation::Radios,
]);

it('shows a button’s icon beside its label unless options show only their icons', function (bool $multiple) {
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Field::make('Align', Choice::make('align')
            ->presentation(ChoicePresentation::Buttons)
            ->multiple($multiple)
            ->iconsOnly(false)
            ->options([
                ['label' => 'Left', 'value' => 'left', 'icon' => 'arrow-left'],
            ])),
    ]), new UiContext);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $option = $crawler->filter($multiple ? 'craft-button' : 'craft-radio')->first();

    expect(trim($option->text()))->toBe('Left')
        ->and($option->attr('title'))->toBeNull()
        ->and($option->attr('aria-label'))->toBeNull()
        ->and($option->filter('craft-icon[label]'))->toHaveCount(0);
})->with([
    'single' => false,
    'multiple' => true,
]);

it('renders saved custom checkboxes and an “Add option” button when custom options are allowed', function () {
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Field::make('Options', Choice::make('options')
            ->presentation(ChoicePresentation::Checkboxes)
            ->multiple()
            ->allowCustom()
            ->options([
                ['label' => 'A', 'value' => 'a'],
                ['label' => 'mine', 'value' => 'mine', 'custom' => true],
            ])
            ->value(['mine'])),
    ]), new UiContext);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $custom = $crawler->filter('[data-custom]');

    expect($custom)->toHaveCount(1)
        ->and($custom->filter('input[type=checkbox]')->attr('value'))->toBe('mine')
        ->and($custom->filter('input[type=checkbox]')->attr('checked'))->not->toBeNull()
        ->and($custom->filter('input.custom-option-input')->attr('value'))->toBe('mine')
        ->and(trim($crawler->filter('craft-button.add')->text()))->toBe('Add option');
});

it('renders a “Custom:” radio with a text input when custom options are allowed', function (mixed $value, ?string $customValue) {
    $options = [['label' => 'A', 'value' => 'a']];

    if ($customValue !== null) {
        $options[] = ['label' => $customValue, 'value' => $customValue, 'custom' => true];
    }

    $payload = app(UiResolver::class)->resolve(Ui::make([
        Field::make('Option', Choice::make('option')
            ->presentation(ChoicePresentation::Radios)
            ->allowCustom()
            ->options($options)
            ->value($value)),
    ]), new UiContext);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $radios = $crawler->filter('input[type=radio]');
    $custom = $radios->last();

    expect($radios)->toHaveCount(2)
        ->and($custom->attr('value'))->toBe($customValue ?? '')
        ->and($custom->attr('checked') !== null)->toBe($customValue !== null)
        ->and($crawler->filter('input.custom-option-input'))->toHaveCount(1)
        ->and($crawler->filter('input.custom-option-input')->attr('value') ?? '')->toBe($customValue ?? '');
})->with([
    'with a saved custom value' => ['mine', 'mine'],
    'without one' => ['a', null],
]);

it('shows an option’s info as a toggletip beside its label and its help text below it, except on buttons and cards', function (ChoicePresentation $presentation, bool $multiple, bool $thumbnail, bool $described) {
    $option = fn (string $value) => [
        'label' => ucfirst($value),
        'value' => $value,
        'info' => "About $value",
        'helpText' => "Choose $value",
        ...($thumbnail ? ['thumbnail' => ['svg' => '<svg></svg>']] : []),
    ];
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Field::make('Mode', Choice::make('mode')
            ->presentation($presentation)
            ->multiple($multiple)
            ->options([$option('fit'), $option('crop')])),
    ]), new UiContext);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($crawler->filter('label[slot="label"] + craft-info-icon[slot="label"][data-info]')->each(fn (Crawler $icon) => $icon->text()))
        ->toBe($described ? ['About fit', 'About crop'] : [])
        ->and($crawler->filter('craft-info-icon')->each(fn (Crawler $icon) => $icon->attr('label')))
        ->toBe($described ? ['More info about Fit', 'More info about Crop'] : [])
        ->and($crawler->filter('[slot="help-text"][data-help-text]')->each(fn (Crawler $help) => $help->text()))
        ->toBe($described ? ['Choose fit', 'Choose crop'] : []);
})->with([
    'checkboxes' => [ChoicePresentation::Checkboxes, true, false, true],
    'add menu' => [ChoicePresentation::AddMenu, true, false, true],
    'radios' => [ChoicePresentation::Radios, false, false, true],
    'buttons' => [ChoicePresentation::Buttons, false, false, false],
    'cards' => [ChoicePresentation::Radios, false, true, false],
]);
