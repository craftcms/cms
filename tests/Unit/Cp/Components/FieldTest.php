<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Components\Field;
use Illuminate\Support\HtmlString;
use Twig\Markup;

use function CraftCms\Cms\ui;

describe('attributes', function (): void {
    it('renders the tag with label and boolean attributes', function (): void {
        $html = Field::make()
            ->label('My Label')
            ->required()
            ->translatable(true, 'Translates per site')
            ->toHtml();

        expect($html)->toStartWith('<craft-field')
            ->and($html)->toContain('label="My Label"')
            ->and($html)->toContain(' required')
            ->and($html)->toContain(' translatable')
            ->and($html)->toContain('translation-description="Translates per site"')
            ->and($html)->not->toContain('fieldset')
            ->and($html)->not->toContain('has-errors');
    });

    it('renders fieldset, read-only, status, orientation, and id', function (): void {
        $html = Field::make()
            ->id('my-field')
            ->fieldset()
            ->readOnly()
            ->status('modified', 'This field was modified')
            ->orientation('rtl')
            ->toHtml();

        expect($html)->toContain('id="my-field"')
            ->and($html)->toContain(' fieldset')
            ->and($html)->toContain(' readonly')
            ->and($html)->toContain('status="modified"')
            ->and($html)->toContain('status-label="This field was modified"')
            ->and($html)->toContain('orientation="rtl"');
    });

    it('only renders label-sr-only when set', function (): void {
        expect(Field::make()->label('My Label')->toHtml())
            ->not->toContain('label-sr-only');

        expect(Field::make()->label('My Label')->labelSrOnly()->toHtml())
            ->toContain(' label-sr-only');
    });

    it('only renders instructions-sr-only when set', function (): void {
        expect(Field::make()->instructions('Type { to insert a value.')->toHtml())
            ->not->toContain('instructions-sr-only');

        expect(Field::make()->instructions('Type { to insert a value.')->instructionsSrOnly()->toHtml())
            ->toContain(' instructions-sr-only');
    });

    it('only renders width when set', function (): void {
        expect(Field::make()->toHtml())
            ->not->toContain('width');

        expect(Field::make()->width('auto')->toHtml())
            ->toContain('width="auto"');
    });

    it('only renders instructions-position when after', function (): void {
        expect(Field::make()->instructions('Hi')->toHtml())
            ->not->toContain('instructions-position');

        expect(Field::make()->instructions('Hi')->instructionsPosition('after')->toHtml())
            ->toContain('instructions-position="after"');
    });

    it('merges additional host attributes', function (): void {
        $html = Field::make()
            ->attributes(['class' => 'a', 'data-foo' => '1'])
            ->attributes(['class' => 'b'])
            ->toHtml();

        expect($html)->toContain('class="a b"')
            ->and($html)->toContain('data-foo="1"');
    });
});

describe('slots', function (): void {
    it('applies the input slot to a single root element', function (): void {
        $html = Field::make()->input('<input type="text" name="foo">')->toHtml();

        expect($html)->toContainTag('input', ['type' => 'text', 'name' => 'foo', 'slot' => 'input']);
    });

    it('wraps non-element input content in a slotted span', function (): void {
        $html = Field::make()->input('plain text')->toHtml();

        expect($html)->toContain('<span slot="input">plain text</span>');
    });

    it('renders a nested component into the input slot', function (): void {
        $html = Field::make()
            ->input(Field::make()->label('Inner'))
            ->toHtml();

        expect($html)->toContain('<craft-field slot="input" label="Inner">');
    });

    it('renders markdown instructions into the help-text slot', function (): void {
        $html = Field::make()->instructions('Some **bold** text')->toHtml();

        expect($html)->toContain('slot="help-text"')
            ->and($html)->toContain('<strong>bold</strong>');
    });

    it('renders tip and warning slots with inline markdown', function (): void {
        $html = Field::make()->tip('A *tip*')->warning('A warning')->toHtml();

        expect($html)->toContain('slot="tip"')
            ->and($html)->toContain('<em>tip</em>')
            ->and($html)->toContain('slot="warning"');
    });

    it('renders an Htmlable label into the label slot instead of the attribute', function (): void {
        $html = Field::make()->label(new HtmlString('<span>Fancy</span>'))->toHtml();

        expect($html)->toContain('<span slot="label">Fancy</span>')
            ->and($html)->not->toContain('label="');
    });

    it('renders a Twig Markup label into the label slot instead of the attribute', function (): void {
        $html = Field::make()->label(new Markup('<b>All</b>', 'UTF-8'))->toHtml();

        expect($html)->toContain('<b slot="label">All</b>')
            ->and($html)->not->toContain('label="');
    });

    it('renders label-extra content', function (): void {
        $html = Field::make()->labelExtra('<button type="button">Copy</button>')->toHtml();

        expect($html)->toContain('<button type="button" slot="label-extra">Copy</button>');
    });
});

describe('errors', function (): void {
    it('renders an escaped error list into the feedback slot and flags has-errors', function (): void {
        $html = Field::make()->errors(['Bad one', 'Bad <two>'])->toHtml();

        expect($html)->toContain(' has-errors')
            ->and($html)->toContain('slot="feedback"')
            ->and($html)->toContain('class="error-list"')
            ->and($html)->toContain('<li>Bad one</li>')
            ->and($html)->toContain('<li>Bad &lt;two&gt;</li>');
    });

    it('drops the emphasis markers around a field name', function (): void {
        $html = Field::make()->errors(['The *Date* field is required.'])->toHtml();

        expect($html)->toContain('<li>The Date field is required.</li>');
    });

    it('ignores empty error arrays', function (): void {
        $html = Field::make()->errors([])->toHtml();

        expect($html)->not->toContain('has-errors')
            ->and($html)->not->toContain('slot="feedback"');
    });
});

it('casts to string and Htmlable', function (): void {
    $field = Field::make()->label('Cast');

    expect((string) $field)->toBe($field->toHtml())
        ->and($field->toHtml())->toContain('label="Cast"');
});

describe('component inputs', function (): void {
    it('names the input after the field and moves the shell to {id}-field', function (): void {
        $html = ui('field', [
            'id' => 'handle',
            'label' => 'Handle',
            'input' => ui('input', ['name' => 'handle']),
        ])->toHtml();

        expect($html)
            ->toContainTag('craft-field', ['id' => 'handle-field', 'data-attribute' => 'handle', 'data-error-key' => 'handle'])
            ->toContainTag('input', ['id' => 'handle', 'name' => 'handle', 'slot' => 'input']);
    });

    it('takes the shell id from an input that already has one', function (): void {
        $html = ui('field', ['input' => ui('textarea', ['id' => 'notes'])])->toHtml();

        expect($html)
            ->toContainTag('craft-field', ['id' => 'notes-field', 'data-attribute' => 'notes'])
            ->toContainTag('textarea', ['id' => 'notes']);
    });

    it('lets an explicit attribute, error key and data win', function (): void {
        $html = ui('field', [
            'id' => 'name',
            'attribute' => 'title',
            'errorKey' => 'entry.title',
            'attributes' => ['data' => ['foo' => 'bar']],
            'input' => ui('input', []),
        ])->toHtml();

        expect($html)->toContainTag('craft-field', [
            'data-attribute' => 'title',
            'data-error-key' => 'entry.title',
            'data-foo' => 'bar',
        ]);
    });

    it('disables the input along with the field', function (): void {
        expect(ui('field', ['id' => 'x', 'disabled' => true, 'input' => ui('input', [])])->toHtml())
            ->toContainTag('input', ['id' => 'x', 'disabled' => true]);
    });

    it('renders the same markup twice', function (): void {
        $field = ui('field', ['id' => 'x', 'input' => ui('input', [])]);

        expect($field->toHtml())->toBe($field->toHtml());
    });

    it('leaves string inputs alone', function (): void {
        expect(Field::make()->id('x')->input('<input id="y">')->toHtml())
            ->toContainTag('craft-field', ['id' => 'x', 'data-attribute' => false])
            ->toContainTag('input', ['id' => 'y']);
    });
});
