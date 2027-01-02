<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Components\InputColor;
use CraftCms\Cms\Cp\FormFields;
use Symfony\Component\DomCrawler\Crawler;

describe('input-color', function (): void {
    it('renders a craft-input-color with a slotted hex input', function (): void {
        $html = InputColor::make()
            ->id('fill')
            ->name('fill')
            ->value('7ab55c')
            ->toHtml();

        expect($html)->toContain('<craft-input-color')
            ->and($html)->toContain('slot="input"')
            ->and($html)->toContain('id="fill"')
            ->and($html)->toContain('name="fill"')
            ->and($html)->toContain('value="7ab55c"');
    });

    it('keeps only the control props on the host', function (): void {
        $html = InputColor::make()->id('c')->name('c')->toHtml();

        // The component owns its type/layout; craft-input-only styling host
        // attributes must not appear on the element.
        expect($html)->toContain('<craft-input-color name="c">')
            ->and($html)->not->toContain('maxlength')
            ->and($html)->not->toContain('<craft-input-color type=');
    });

    it('emits alpha on the host only when the legacy config asks for it', function (): void {
        $host = fn (array $config) => new Crawler(FormFields::colorHtml(['id' => 'c', 'name' => 'c', ...$config]))->filter('craft-input-color');

        expect($host(['alpha' => true])->attr('alpha'))->toBe('')
            ->and($host([])->attr('alpha'))->toBeNull();
    });

    it('emits presets as a JSON array attribute', function (): void {
        $html = InputColor::make()->id('c')->presets(['#ffffff', '#000000'])->toHtml();

        expect($html)->toContain('presets=')
            ->and($html)->toContain('ffffff')
            ->and($html)->toContain('000000');
    });

    it('omits presets when empty', function (): void {
        $html = InputColor::make()->id('c')->toHtml();

        expect($html)->not->toContain('presets=');
    });
});

describe('FormFields::colorFromConfig', function (): void {
    it('strips a leading # from the value and keeps the .color-input class', function (): void {
        $html = FormFields::colorFromConfig([
            'id' => 'bg',
            'name' => 'bg',
            'value' => '#7ab55c',
        ])->toHtml();

        expect($html)->toContain('<craft-input-color')
            ->and($html)->toContain('value="7ab55c"')
            ->and($html)->not->toContain('value="#7ab55c"')
            ->and($html)->toContain('color-input');
    });

    it('passes presets through to the component', function (): void {
        $html = FormFields::colorFromConfig([
            'id' => 'bg',
            'presets' => ['#ffffff', '#7ab55c'],
        ])->toHtml();

        expect($html)->toContain('presets=')
            ->and($html)->toContain('7ab55c');
    });
});
