<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\Tip;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

it('keeps a custom width through the layout config and renders it', function (string $style) {
    $config = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            new Tip(['uid' => 'tip-test', 'tip' => 'Careful.', 'style' => $style, 'width' => 50]),
        ))
        ->getConfig();

    $element = FieldLayout::createFromConfig($config)->getTabs()[0]->getElements()[0];
    $context = new UiContext;
    $node = $element->uiNode(new FieldLayoutElementContext(null, $context));
    $payload = app(UiResolver::class)->resolve(Ui::make([$node]), $context);
    $callout = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('craft-callout[data-ui-node="tip-test"]');

    expect($config['tabs'][0]['elements'][0]['width'])->toBe(50)
        ->and($element)->toBeInstanceOf(Tip::class)
        ->and($element->width)->toBe(50)
        ->and($callout->attr('class'))->toContain('width-50');
})->with([Tip::STYLE_TIP, Tip::STYLE_WARNING]);
