<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

function visibilityPayload(Ui $ui): UiPayload
{
    return app(UiResolver::class)->resolve($ui, new UiContext(
        values: ['subpath' => 'a/b'],
    ));
}

it('omits the hidden prop while a node is visible', function (): void {
    $payload = visibilityPayload(Ui::make([
        Field::make('Subpath', Text::make('subpath')),
        Field::make('Explicit', Text::make('other'))->visible(),
    ]));

    expect($payload->nodes[0]->props)->not->toHaveKey('hidden')
        ->and($payload->nodes[1]->props)->not->toHaveKey('hidden');
});

it('keeps a hidden field resolved, with its value intact', function (): void {
    // The whole reason hiding isn't the same as omitting: an omitted node drops
    // its value from the payload, so it stops posting and the setting resets.
    $payload = visibilityPayload(Ui::make([
        Field::make('Subpath', Text::make('subpath'))->visible(false),
    ]));

    expect($payload->nodes[0]->props['hidden'])->toBeTrue()
        ->and($payload->nodes[0]->control->path)->toBe(['subpath'])
        ->and($payload->values)->toBe(['subpath' => 'a/b']);
});

it('treats hidden(true) and visible(false) the same', function (): void {
    $payload = visibilityPayload(Ui::make([
        Field::make('A', Text::make('a'))->hidden(),
        Field::make('B', Text::make('b'))->visible(false),
    ]));

    expect($payload->nodes[0]->props['hidden'])->toBeTrue()
        ->and($payload->nodes[1]->props['hidden'])->toBeTrue();
});

it('renders a hidden field with both the attribute and the class', function (): void {
    $payload = visibilityPayload(Ui::make([
        Field::make('Subpath', Text::make('subpath'))->hidden(),
    ]));
    $field = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('craft-field');

    expect($field->attr('hidden'))->not->toBeNull()
        ->and($field->attr('class'))->toContain('hidden')
        // Still in the DOM, so it still posts.
        ->and($field->filter('input[name="subpath"]'))->toHaveCount(1);
});

it('hides a group in either appearance, keeping its children resolved', function (): void {
    $children = fn (): array => [Field::make('Subpath', Text::make('subpath'))];

    $section = visibilityPayload(Ui::make([
        Group::make('section', $children())->label('Section')->hidden(),
    ]));
    $field = visibilityPayload(Ui::make([
        Group::make('as-field', $children())->asField()->label('As field')->hidden(),
    ]));

    $sectionHtml = new Crawler(app(UiHtmlRenderer::class)->render($section));
    $fieldHtml = new Crawler(app(UiHtmlRenderer::class)->render($field));

    expect($sectionHtml->filter('[data-ui-node="section"]')->attr('hidden'))->not->toBeNull()
        ->and($fieldHtml->filter('craft-field[fieldset]')->attr('hidden'))->not->toBeNull()
        ->and($section->values)->toBe(['subpath' => 'a/b'])
        ->and($field->values)->toBe(['subpath' => 'a/b']);
});

it('exposes the current state through isVisible()', function (): void {
    expect(Field::make('A', Text::make('a'))->isVisible())->toBeTrue()
        ->and(Field::make('A', Text::make('a'))->hidden()->isVisible())->toBeFalse()
        ->and(Group::make('g')->visible(false)->isVisible())->toBeFalse();
});
