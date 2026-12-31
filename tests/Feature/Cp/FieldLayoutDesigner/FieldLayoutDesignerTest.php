<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\FieldLayoutDesigner\FieldLayoutDesigner;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\Heading;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroup;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroupEnd;
use CraftCms\Cms\FieldLayout\LayoutElements\Tip;
use Symfony\Component\DomCrawler\Crawler;

it('marks where each layout group ends, so the designer can put its elements in its box', function () {
    $tip = fn (string $uid) => new Tip(['uid' => $uid, 'tip' => $uid]);
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            new LayoutGroupEnd(['uid' => 'stray-end']),
            new LayoutGroup(['uid' => 'saved-before-ends']),
            $tip('in-first'),
            new Heading(['uid' => 'heading', 'heading' => 'Heading']),
            new LayoutGroup(['uid' => 'second']),
            $tip('in-second'),
            new LayoutGroupEnd(['uid' => 'second-end']),
            new LayoutGroupEnd(['uid' => 'extra-end']),
            $tip('after-second'),
            new LayoutGroup(['uid' => 'last']),
        ));

    $html = app(FieldLayoutDesigner::class)->html($layout);
    $elements = (new Crawler($html))
        ->filter('.fld-tabcontent > .fld-element, .fld-tabcontent > .fld-group-end')
        ->each(fn (Crawler $node) => $node->matches('.fld-group-end') ? 'end' : $node->attr('data-uid'));

    expect($elements)->toBe([
        'saved-before-ends', 'in-first', 'end',
        'heading',
        'second', 'in-second', 'end',
        'after-second',
        'last', 'end',
    ]);
});
