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

/**
 * A `<select>` with no selected option shows its first one, so an optional
 * setting that was never set looks set — and saving posts nothing, because
 * nothing changed. These cover the blank option that makes the empty state
 * visible, and the cases that don't need one.
 *
 * @param  array<string, mixed>  $values
 */
function choiceCrawler(Choice $control, bool $required = false, array $values = []): Crawler
{
    $field = Field::make('Volume', $control);

    if ($required) {
        $field->required();
    }

    $payload = app(UiResolver::class)->resolve(
        Ui::make([$field]),
        new UiContext(namespace: 'settings', values: ['settings' => $values]),
    );

    return new Crawler(app(UiHtmlRenderer::class)->render($payload));
}

/** @return list<string> */
function choiceOptionValues(Crawler $crawler): array
{
    return $crawler->filter('select[name="settings[volume]"] option')->each(
        fn (Crawler $option) => (string) $option->attr('value'),
    );
}

function volumeChoice(): Choice
{
    return Choice::make('volume')->options([
        ['label' => 'Images', 'value' => 'volume:images'],
        ['label' => 'Documents', 'value' => 'volume:docs'],
    ]);
}

it('serializes keyed options as a JSON list', function (): void {
    $options = [
        1 => ['label' => 'Images', 'value' => 'volume:images'],
        3 => ['label' => 'Documents', 'value' => 'volume:docs'],
    ];

    expect(Choice::make('volume')->options($options)->props()['options'])
        ->toBe(array_values($options));
});

it('offers a blank option so an unset value is visible as unset', function (): void {
    $crawler = choiceCrawler(volumeChoice());

    expect(choiceOptionValues($crawler))->toBe(['', 'volume:images', 'volume:docs'])
        // The blank is the one selected — without it nothing would be, and the
        // browser would show "Images" for a setting that was never set.
        ->and($crawler->filter('select[name="settings[volume]"] option[selected]')->attr('value'))->toBe('');
});

it('keeps the blank once a value is chosen, so it can be unset again', function (): void {
    $crawler = choiceCrawler(volumeChoice(), values: ['volume' => 'volume:docs']);

    expect(choiceOptionValues($crawler))->toBe(['', 'volume:images', 'volume:docs'])
        ->and($crawler->filter('select option[value="volume:docs"][selected]'))->toHaveCount(1);
});

it('shows a disabled prompt for an empty required select', function (?string $placeholder): void {
    $control = volumeChoice();
    if ($placeholder !== null) {
        $control->placeholder($placeholder);
    }

    $crawler = choiceCrawler($control, required: true, values: ['volume' => '']);
    $prompt = $crawler->filter('select[required] > option[value=""][selected][disabled]');

    expect(choiceOptionValues($crawler))->toBe(['', 'volume:images', 'volume:docs'])
        ->and($prompt)->toHaveCount(1)
        ->and($prompt->text())->toBe($placeholder ?? 'Select…');
})->with([null, 'Choose a volume']);

it('leaves options that already carry an empty value alone', function (): void {
    $control = Choice::make('volume')->options([
        ['label' => 'None', 'value' => ''],
        ['label' => 'Images', 'value' => 'volume:images'],
    ]);

    expect(choiceOptionValues(choiceCrawler($control)))
        ->toBe(['', 'volume:images']);
});

it('leaves a multi-select alone, which shows its empty state already', function (): void {
    // `multiple()` alone presents as checkboxes; the `<select multiple>` is
    // what this rule has to leave untouched.
    $crawler = choiceCrawler(
        volumeChoice()->multiple()->presentation(ChoicePresentation::Select),
    );

    expect($crawler->filter('select[multiple] option')->each(
        fn (Crawler $option) => (string) $option->attr('value'),
    ))->toBe(['volume:images', 'volume:docs']);
});
