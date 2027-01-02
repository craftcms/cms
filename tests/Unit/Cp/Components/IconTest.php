<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Components\Icon;
use CraftCms\Cms\Shared\Enums\Color;
use Illuminate\Support\HtmlString;

describe('name resolution', function (): void {
    it('renders the resolved name and family', function (): void {
        $html = Icon::make()->name('gear')->toHtml();

        expect($html)->toContain('name="gear"')
            ->and($html)->toContain('family=');
    });

    it('resolves legacy icon aliases', function (): void {
        expect(Icon::make()->name('settings')->toHtml())->toContain('name="gear"')
            ->and(Icon::make()->name('edit')->toHtml())->toContain('name="pencil"');
    });

    it('resolves custom icons to the custom-icons family', function (): void {
        $html = Icon::make()->name('move')->toHtml();

        expect($html)->toContain('name="grip-dots"')
            ->and($html)->toContain('family="custom-icons"');
    });

    it('lets an explicit family override the resolved one', function (): void {
        $html = Icon::make()->name('move')->family('classic')->toHtml();

        expect($html)->toContain('family="classic"')
            ->and($html)->not->toContain('custom-icons');
    });

    it('renders no icon attributes without a name', function (): void {
        expect(Icon::make()->toHtml())->toBe('<craft-icon></craft-icon>');
    });
});

describe('host attributes', function (): void {
    it('renders variant, label and appearance', function (): void {
        $html = Icon::make()
            ->name('gear')
            ->variant('regular')
            ->label('Settings')
            ->appearance('badge')
            ->toHtml();

        expect($html)->toContain('variant="regular"')
            ->and($html)->toContain('label="Settings"')
            ->and($html)->toContain('appearance="badge"');
    });

    it('renders the color as a data-color palette attribute', function (): void {
        expect(Icon::make()->name('pencil')->color(Color::Teal)->toHtml())
            ->toContain('data-color="teal"')
            ->and(Icon::make()->name('pencil')->color('rose')->toHtml())
            ->toContain('data-color="rose"');
    });

    it('merges additional host attributes', function (): void {
        $html = Icon::make()->name('gear')->attributes(['class' => 'cp-icon puny'])->toHtml();

        expect($html)->toContain('class="cp-icon puny"');
    });
});

describe('inline svg', function (): void {
    it('renders trusted svg markup in the default slot', function (): void {
        $html = Icon::make()->svg('<svg viewBox="0 0 10 10"></svg>')->toHtml();

        expect($html)->toContain('<svg viewBox="0 0 10 10"></svg>');
    });

    it('accepts Htmlable svg content', function (): void {
        $html = Icon::make()->svg(new HtmlString('<svg data-x></svg>'))->toHtml();

        expect($html)->toContain('<svg data-x></svg>');
    });

    it('inlines names it can’t fetch, until the name changes', function (): void {
        $path = dirname(__DIR__, 3).'/TestClasses/TestPlugin/src/icon.svg';
        $icon = Icon::make()->name($path);

        expect($icon->toHtml())->toContain('<rect')->not->toContain('name=')
            ->and($icon->name('gear')->toHtml())->toContain('name="gear"')->not->toContain('<svg')
            ->and(Icon::make()->name($path)->name(null)->toHtml())->toBe('<craft-icon></craft-icon>')
            ->and(Icon::make()->svg('<svg data-x></svg>')->name('gear')->toHtml())->toContain('<svg data-x></svg>')
            ->and(Icon::make()->svg('<svg data-x></svg>')->name($path)->toHtml())->toContain('<svg data-x></svg>')->not->toContain('<rect');
    });

    it('clears the slot when set back to null', function (): void {
        expect(Icon::make()->svg('<svg></svg>')->svg(null)->toHtml())
            ->not->toContain('<svg');
    });
});
