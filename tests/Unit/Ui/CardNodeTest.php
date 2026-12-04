<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Card;
use CraftCms\Cms\Ui\Nodes\TextContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

it('renders a card’s label and actions across its top, and the rest as its body', function () {
    $ui = Ui::make([
        Card::make('message', [TextContent::make('body', "Hello\n<there>")->monospace()])
            ->label('Subject')
            ->actions(Button::make('edit', 'Edit')->icon('pencil')->iconOnly()->url('/edit')->slideout()),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext);

    expect($payload->nodes[0]->props['actions'])->toBe(['edit'])
        ->and(array_map(fn ($child) => $child->uid, $payload->nodes[0]->children))->toBe(['edit', 'body']);

    $card = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('[data-ui-node="message"]');
    $button = $card->filter('[slot="actions"] [data-ui-node="edit"]');
    $body = $card->filter('[data-ui-node="body"]');

    expect($card->nodeName())->toBe('craft-card')
        ->and($card->filter('[slot="label"]')->text())->toBe('Subject')
        ->and($button->attr('href'))->toBe('/edit')
        ->and($button->filter('craft-icon')->attr('label'))->toBe('Edit')
        ->and($body->text(normalizeWhitespace: false))->toBe("Hello\n<there>")
        ->and(explode(' ', $body->attr('class')))->toContain('whitespace-pre-wrap', 'font-mono');
});

it('renders a labeled button with its variant, a prefix icon, and as a download', function () {
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Button::make('download', 'Download')->icon('download')->url('/download')->variant('accent')->download(),
    ]), new UiContext);
    $button = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('craft-button');

    expect($button->attr('variant'))->toBe('accent')
        ->and($button->attr('download'))->not->toBeNull()
        ->and($button->filter('craft-icon')->attr('slot'))->toBe('prefix')
        ->and($button->text())->toBe('Download');
});
