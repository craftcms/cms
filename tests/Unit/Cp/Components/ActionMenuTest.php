<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Components\ActionMenu;

it('renders handle and description lines under the label', function () {
    $html = ActionMenu::make()->items([
        ['label' => 'News', 'handle' => 'news', 'description' => 'Timely <stories>'],
    ])->toHtml();

    expect($html)
        ->toContain('<span class="menu-item-description mt-2xs text-xs font-mono text-quiet">news</span><span class="menu-item-description mt-2xs text-xs text-quiet">Timely &lt;stories&gt;</span>')
        ->toContain('<span class="inline-flex flex-col items-start gap-2xs">News<span');
});

it('renders a bare label without secondary lines', function () {
    expect(ActionMenu::make()->items([['label' => 'News']])->toHtml())
        ->not->toContain('menu-item-description')
        ->not->toContain('inline-flex');
});

it('renders keywords for the search filter', function () {
    expect(ActionMenu::make()->items([['label' => 'News', 'keywords' => 'news story']])->toHtml())
        ->toContainTag('craft-action-item', ['data-keywords' => 'news story']);
});

it('asks for an elevated session before posting when an item requires one', function () {
    $items = ActionMenu::make()->menuItems([
        ['label' => 'Remove', 'action' => 'auth/remove-method', 'requireElevatedSession' => true],
        ['label' => 'Rename', 'action' => 'auth/rename-method'],
    ])->getItems();

    expect($items[0]['action'])->toMatchArray(['type' => 'http', 'requireElevatedSession' => true])
        ->and($items[1]['action'])->not->toHaveKey('requireElevatedSession');
});

it('makes its invoker flush only when asked', function () {
    expect(ActionMenu::make()->items([['label' => 'News']])->toHtml())
        ->not->toContain('flush');

    expect(ActionMenu::make()->items([['label' => 'News']])->flush()->toHtml())
        ->toMatch('/<craft-button [^>]*\bflush\b[^>]*slot="invoker"|<craft-button [^>]*slot="invoker"[^>]*\bflush\b/');

    expect(ActionMenu::make()->items([['label' => 'News']])->flush('inline')->toHtml())
        ->toContain('flush="inline"');
});

it('renders a submenu as a nested menu opened from an item', function () {
    $html = ActionMenu::make()->menuItems([
        ['label' => 'Text'],
        ['type' => 'submenu', 'label' => 'Media', 'items' => [
            ['label' => 'Delete all', 'destructive' => true],
            ['label' => 'Image', 'url' => 'images/new'],
        ]],
    ])->toHtml();

    $dom = new DOMDocument;
    @$dom->loadHTML($html);
    $submenu = new DOMXPath($dom)->query('//craft-action-menu[@submenu]')->item(0);

    expect($submenu)->not->toBeNull()
        ->and($submenu->firstChild->nodeName)->toBe('craft-action-item')
        ->and($submenu->firstChild->getAttribute('slot'))->toBe('invoker')
        ->and($submenu->firstChild->textContent)->toBe('Media');

    $items = new DOMXPath($dom)->query('div[@slot="content"]/craft-action-item', $submenu);

    // Its items are normalized like the menu's own: the link is a link, and
    // the destructive item sorts to the end.
    expect(array_map(fn (DOMElement $item): string => $item->textContent, iterator_to_array($items)))
        ->toBe(['Image', 'Delete all'])
        ->and($items->item(0)->getAttribute('href'))->toEndWith('images/new');
});
