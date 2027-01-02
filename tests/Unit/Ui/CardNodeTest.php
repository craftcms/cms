<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Card;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

it('renders a card’s label and actions across its top, and the rest as its body', function (): void {
    $ui = Ui::make([
        Card::make('message', [TemplateContent::make('body', '<p>Hello</p>')])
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
        ->and($button->nodeName())->toBe('a')
        ->and($button->attr('href'))->toBe('/edit')
        ->and($button->filter('craft-icon')->attr('label'))->toBeNull()
        ->and($button->filter('.visually-hidden')->text())->toBe('Edit')
        ->and($card->filter('craft-tooltip[invoker-relation="label"]')->attr('for'))->toBe($button->attr('id'))
        ->and($card->filter('craft-tooltip')->text())->toBe('Edit')
        ->and($body->filter('p')->text())->toBe('Hello');
});

it('renders a URL button as a native link that downloads its file without JavaScript', function (): void {
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Button::make('download', 'Download')->icon('download')->url('/download')->variant('accent')->download(),
    ]), new UiContext);
    $button = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('[data-ui-node="download"]');

    expect($button->nodeName())->toBe('a')
        ->and($button->attr('href'))->toBe('/download')
        ->and($button->attr('download'))->not->toBeNull()
        ->and($button->filter('craft-icon')->attr('name'))->toBe('download')
        ->and($button->text())->toBe('Download')
        ->and($button->attr('id'))->toBeNull()
        ->and(new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('craft-tooltip')->count())->toBe(0);
});
