<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Heading;
use CraftCms\Cms\FieldLayout\LayoutElements\HorizontalRule;
use CraftCms\Cms\FieldLayout\LayoutElements\LineBreak;
use CraftCms\Cms\FieldLayout\LayoutElements\Markdown;
use CraftCms\Cms\FieldLayout\LayoutElements\Template;
use CraftCms\Cms\FieldLayout\LayoutElements\TextField;
use CraftCms\Cms\FieldLayout\LayoutElements\Tip;
use CraftCms\Cms\FieldLayout\LayoutElements\Users\PhotoField;
use CraftCms\Cms\FieldLayout\NativeFields;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;

function fluentField(string $handle = 'body'): PlainText
{
    return new PlainText([
        'name' => ucfirst($handle),
        'handle' => $handle,
        'uid' => Str::uuid()->toString(),
    ]);
}

it('creates a layout for an element type', function () {
    expect(FieldLayout::make(Entry::class)->type)->toBe(Entry::class);
});

it('uses the translated default tab name', function () {
    app(NativeFields::class)->register('translated-default-tab-test', function (FieldLayout $fieldLayout, array $fields) {
        $fields[] = new TextField([
            'attribute' => 'title',
            'mandatory' => true,
        ]);

        return $fields;
    });

    I18N::withLocale('de', null, function () {
        $layout = new FieldLayout;
        $name = FieldLayout::defaultTabName();
        $tab = $layout->getTab($name);

        $layout->tab($name, fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(Heading::make('Metadata')));

        expect($name)->toBe('Inhalt')
            ->and($layout->getTabs())->toBe([$tab])
            ->and($tab->getElements())->toHaveCount(2);
    });
});

it('creates and reuses attached tabs', function () {
    $layout = new FieldLayout;
    $content = Heading::make('Content');
    $metadata = Heading::make('Metadata');

    expect($layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add($content)))->toBe($layout);

    $tab = $layout->getTab(FieldLayout::defaultTabName());
    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add($metadata));

    expect($tab->getLayout())->toBe($layout)
        ->and($layout->getTabs())->toBe([$tab])
        ->and($tab->getElements())->toBe([$content, $metadata]);
});

it('creates tabs without a configuration callback', function () {
    $layout = new FieldLayout;

    expect($layout->tab('SEO'))->toBe($layout)
        ->and($layout->getTab('SEO')->name)->toBe('SEO');
});

it('rejects unknown tab names', function () {
    expect(fn (): FieldLayoutTab => new FieldLayout()->getTab('Missing'))
        ->toThrow(InvalidArgumentException::class);
});

it('adds elements with back references and dates', function () {
    $layout = new FieldLayout;
    $element = CustomField::make(fluentField());
    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add($element));
    $tab = $layout->getTab(FieldLayout::defaultTabName());

    expect($tab->getElements())->toBe([$element])
        ->and($element->getLayout())->toBe($layout)
        ->and($element->dateAdded)->not()->toBeNull();
});

it('rejects duplicate single-instance fields including within one batch', function () {
    $field = new class(['name' => 'Computed', 'handle' => 'computed', 'uid' => Str::uuid()->toString()]) extends PlainText
    {
        #[Override]
        public static function dbType(): null
        {
            return null;
        }
    };
    $layout = new FieldLayout;
    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(CustomField::make($field)));
    $tab = $layout->getTab(FieldLayout::defaultTabName());
    $batchLayout = new FieldLayout;

    expect(fn (): FieldLayoutTab => $tab->add(CustomField::make($field)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): FieldLayout => $batchLayout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(CustomField::make($field), CustomField::make($field))))
        ->toThrow(InvalidArgumentException::class);
});

it('allows duplicate multi-instance fields', function () {
    $field = fluentField();
    $layout = new FieldLayout;
    $body = CustomField::make($field);
    $secondaryBody = CustomField::make($field)->handle('secondaryBody');

    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(
        $body,
        $secondaryBody,
    ));

    expect($layout->getTab(FieldLayout::defaultTabName())->getElements())->toBe([$body, $secondaryBody]);
});

it('configures field elements fluently', function () {
    $userCondition = User::createCondition();
    $elementCondition = Entry::createCondition();
    $field = CustomField::make(fluentField())
        ->width(50)
        ->label('Teaser')
        ->instructions('Keep it short.')
        ->instructionsPosition('after')
        ->tip('Optional tip')
        ->warning('Required warning')
        ->required(false)
        ->userCondition($userCondition)
        ->elementCondition($elementCondition)
        ->editCondition($userCondition)
        ->elementEditCondition($elementCondition);

    expect($field->width)->toBe(50)
        ->and($field->label())->toBe('Teaser')
        ->and($field->instructions)->toBe('Keep it short.')
        ->and($field->instructionsPosition)->toBe('after')
        ->and($field->tip)->toBe('Optional tip')
        ->and($field->warning)->toBe('Required warning')
        ->and($field->required)->toBeFalse()
        ->and($field->getUserCondition())->toBe($userCondition)
        ->and($field->getElementCondition())->toBe($elementCondition)
        ->and($field->getEditCondition())->toBe($userCondition)
        ->and($field->getElementEditCondition())->toBe($elementCondition);
});

it('keeps custom field overrides synchronized', function () {
    $layout = new FieldLayout;
    $field = CustomField::make(fluentField())
        ->handle('teaser')
        ->label('Teaser')
        ->instructions('Short copy');

    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add($field));

    expect($field->attribute())->toBe('teaser')
        ->and($field->getField()->name)->toBe('Teaser')
        ->and($field->getField()->instructions)->toBe('Short copy')
        ->and($layout->getFieldByHandle('teaser'))->toBe($field->getField());

    $field->handle(null)->labelHidden(false)->instructions(null);

    expect($field->attribute())->toBe('body')
        ->and($field->label())->toBe('Body')
        ->and($field->getField()->instructions)->toBeNull()
        ->and($layout->getFieldByHandle('teaser'))->toBeNull()
        ->and($layout->getFieldByHandle('body'))->toBe($field->getField());

    $field->handle('summary');
    expect($layout->getFieldByHandle('body'))->toBeNull()
        ->and($layout->getFieldByHandle('summary'))->toBe($field->getField());
});

it('invalidates lookup caches when replacing a custom field', function (string $setter) {
    $original = fluentField();
    $replacement = fluentField('replacement');
    $replacement->id = 42;
    Fields::shouldReceive('getFieldByUid')->with($original->uid)->once()->andReturn($original);
    Fields::shouldReceive('getFieldByUid')->with($replacement->uid)->atMost()->once()->andReturn($replacement);
    Fields::shouldReceive('getFieldById')->with(42)->atMost()->once()->andReturn($replacement);
    $field = new CustomField(config: ['fieldUid' => $original->uid]);
    $layout = new FieldLayout;
    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add($field));

    expect($layout->getCustomFields())->toBe([$field->getField()])
        ->and($layout->getFieldByHandle('body'))->toBe($field->getField());
    $field->{$setter}(match ($setter) {
        'setField' => $replacement,
        'setFieldUid' => $replacement->uid,
        'setFieldId' => $replacement->id,
    });

    expect($layout->getFieldByHandle('body'))->toBeNull()
        ->and($layout->getCustomFields())->toBe([$field->getField()])
        ->and($layout->getFieldByUid($original->uid))->toBeNull()
        ->and($layout->getFieldByHandle('replacement'))->toBe($field->getField())
        ->and($field->getField())->not->toBe($replacement)
        ->and($field->getField()->uid)->toBe($replacement->uid);
})->with(['setField', 'setFieldUid', 'setFieldId']);

it('builds UI elements fluently', function () {
    $tip = Tip::make('Careful')->dismissible()->warning();
    $markdown = Markdown::make('Hello')->displayInPane(false);
    $template = Template::make('_includes/card')->templateMode(TemplateMode::Cp);

    expect(Heading::make('Metadata')->heading)->toBe('Metadata')
        ->and(Heading::make('Metadata')->collapsible)->toBeNull()
        ->and(Heading::make('Metadata')->collapsible()->collapsible)->toBe(Heading::COLLAPSIBLE_CLOSED)
        // What the setting posts for “No, always open”
        ->and(new Heading(['heading' => 'Metadata', 'collapsible' => ''])->collapsible)->toBeNull()
        ->and($tip->tip)->toBe('Careful')
        ->and($tip->dismissible)->toBeTrue()
        ->and($tip->style)->toBe(Tip::STYLE_WARNING)
        ->and($tip->warning(false)->style)->toBe(Tip::STYLE_TIP)
        ->and($markdown->content)->toBe('Hello')
        ->and($markdown->displayInPane)->toBeFalse()
        ->and($template->template)->toBe('_includes/card')
        ->and($template->templateMode)->toBe(TemplateMode::Cp->value)
        ->and($template->templateMode('site')->templateMode)->toBe('site')
        ->and(HorizontalRule::make())->toBeInstanceOf(HorizontalRule::class)
        ->and(LineBreak::make())->toBeInstanceOf(LineBreak::class);
});

it('configures persisted layout options fluently', function () {
    $layout = new FieldLayout;

    $layout
        ->generatedFields([[
            'uid' => 'generated-field',
            'name' => 'Summary',
        ]])
        ->cardView(['generatedField:generated-field'])
        ->thumbSources(['layoutElement:thumbnail', 'layoutElement:image'])
        ->cardThumbAlignment('start')
        ->cardThumbStyle('cover');

    expect($layout->getGeneratedFields())->toBe([[
        'uid' => 'generated-field',
        'name' => 'Summary',
    ]])
        ->and($layout->getCardView())->toBe(['generatedField:generated-field'])
        ->and($layout->thumbSources)->toBe(['layoutElement:thumbnail', 'layoutElement:image'])
        ->and($layout->getCardThumbAlignment())->toBe('start')
        ->and($layout->getCardThumbStyle())->toBe('cover');
});

it('maps the deprecated thumbFieldKey onto the first thumb source', function () {
    $layout = new FieldLayout(['cardView' => ['dateCreated'], 'thumbFieldKey' => 'layoutElement:thumbnail']);

    expect($layout->thumbSources)->toBe(['layoutElement:thumbnail'])
        ->and($layout->getConfig())->toHaveKey('thumbSources', ['layoutElement:thumbnail'])
        ->and($layout->getConfig())->not->toHaveKey('thumbFieldKey');

    $layout->thumbSources = ['layoutElement:image', 'layoutElement:thumbnail'];
    expect($layout->thumbFieldKey)->toBe('layoutElement:image');

    $layout->thumbFieldKey = null;
    expect($layout->thumbSources)->toBe([]);
});

it('defaults the card thumb style by element type, and keeps a chosen one through its config', function (string $type, ?string $style, string $expected) {
    $layout = new FieldLayout(['type' => $type, 'cardView' => ['dateCreated'], 'cardThumbStyle' => $style]);
    $config = $layout->getConfig();

    expect($layout->getCardThumbStyle())->toBe($expected)
        ->and($config['cardThumbStyle'])->toBe($expected)
        ->and(new FieldLayout(['type' => $type, ...$config])->getCardThumbStyle())->toBe($expected);
})->with([
    'asset default' => [Asset::class, null, 'auto'],
    'entry default' => [Entry::class, null, 'normal'],
    'asset set to normal' => [Asset::class, 'normal', 'normal'],
    'entry set to cover' => [Entry::class, 'cover', 'cover'],
    'asset set to cover' => [Asset::class, 'cover', 'cover'],
    'entry set to auto' => [Entry::class, 'auto', 'auto'],
]);

it('rejects invalid constrained fluent values', function () {
    expect(fn (): TextField => new TextField(['attribute' => 'title'])->instructionsPosition('middle'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): FieldLayout => new FieldLayout()->cardThumbAlignment('middle'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): FieldLayout => new FieldLayout()->cardThumbStyle('banner'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): Template => Template::make('_includes/card')->templateMode('invalid'))
        ->toThrow(ValueError::class);
});

it('adds elements with tab helpers', function () {
    $layout = new FieldLayout;

    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab
        ->field(fluentField(), fn (CustomField $field): CustomField => $field->required())
        ->heading('Metadata')
        ->tip('Keep this concise.', fn (Tip $tip): Tip => $tip->dismissible())
        ->warning('This is required.')
        ->markdown('## Details')
        ->template('_includes/card')
        ->horizontalRule()
        ->lineBreak());

    $elements = $layout
        ->getTab(FieldLayout::defaultTabName())
        ->getElements();

    expect($elements)->toHaveCount(8)
        ->and(array_any($elements, fn (FieldLayoutElement $element): bool => $element instanceof CustomField && $element->required))->toBeTrue()
        ->and(array_any($elements, fn (FieldLayoutElement $element): bool => $element instanceof Heading && $element->heading === 'Metadata'))->toBeTrue()
        ->and(array_any($elements, fn (FieldLayoutElement $element): bool => $element instanceof Tip && $element->dismissible))->toBeTrue()
        ->and(array_any($elements, fn (FieldLayoutElement $element): bool => $element instanceof Tip && $element->style === Tip::STYLE_WARNING))->toBeTrue()
        ->and(array_any($elements, fn (FieldLayoutElement $element): bool => $element instanceof Markdown))->toBeTrue()
        ->and(array_any($elements, fn (FieldLayoutElement $element): bool => $element instanceof Template))->toBeTrue()
        ->and(array_any($elements, fn (FieldLayoutElement $element): bool => $element instanceof HorizontalRule))->toBeTrue()
        ->and(array_any($elements, fn (FieldLayoutElement $element): bool => $element instanceof LineBreak))->toBeTrue();
});

it('invalidates field caches when fields are added and removed', function () {
    $layout = new FieldLayout;
    $field = fluentField();

    expect($layout->getCustomFields())->toBeEmpty();

    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(CustomField::make($field)));

    expect($layout->getCustomFields())->toHaveCount(1);

    $layout->removeField($field);

    expect($layout->getCustomFields())->toBeEmpty();
});

it('removes a field from every tab', function () {
    $layout = new FieldLayout;
    $field = fluentField();
    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(CustomField::make($field)));
    $layout->tab('SEO', fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(CustomField::make($field)->handle('seoBody')));

    $layout->removeField($field);

    expect($layout->getAllElements())->toBeEmpty();
});

it('removes tabs and rehomes mandatory fields', function () {
    app(NativeFields::class)->register('rehome-mandatory-fields-test', function (FieldLayout $fieldLayout, array $fields) {
        $fields[] = new TextField([
            'attribute' => 'title',
            'mandatory' => true,
        ]);

        return $fields;
    });

    $layout = new FieldLayout;
    $layout->tab('Legacy', fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(Heading::make('Legacy')));

    $layout->removeTab(FieldLayout::defaultTabName());

    $mandatoryField = array_find(
        $layout->getTab('Legacy')->getElements(),
        fn (FieldLayoutElement $element): bool => $element instanceof TextField && $element->attribute() === 'title',
    );

    expect($layout->getTabs())->toHaveCount(1)
        ->and($mandatoryField)->toBeInstanceOf(TextField::class);
});

it('keeps only the first instance of a native field', function (string $factory) {
    $createLayout = $factory === 'createFromConfig' ? FieldLayout::createFromConfig(...) : Fields::createLayout(...);
    $layout = $createLayout([
        'type' => User::class,
        'tabs' => [
            ['name' => 'Content', 'elements' => [
                ['type' => PhotoField::class, 'uid' => 'photo-1'],
                ['type' => PhotoField::class, 'uid' => 'photo-2'],
            ]],
            ['name' => 'Details', 'elements' => [
                ['type' => PhotoField::class, 'uid' => 'photo-3'],
                ['type' => Heading::class, 'uid' => 'heading', 'heading' => 'Details'],
            ]],
        ],
        'cardView' => ['layoutElement:photo-1', 'layoutElement:photo-3', 'username'],
        'thumbSources' => ['layoutElement:photo-2'],
    ]);

    $uids = fn (string $tab): array => array_map(
        fn (FieldLayoutElement $element): ?string => $element->uid,
        array_values(array_filter(
            $layout->getTab($tab)->getElements(),
            fn (FieldLayoutElement $element): bool => $element instanceof PhotoField || $element instanceof Heading,
        )),
    );

    expect($uids('Content'))->toBe(['photo-1'])
        ->and($uids('Details'))->toBe(['heading'])
        ->and($layout->getCardView())->toBe(['layoutElement:photo-1', 'username'])
        ->and($layout->thumbSources)->toBe(['layoutElement:photo-1']);
})->with(['createFromConfig', 'Fields::createLayout']);

it('round trips config after correcting generated handles', function (string $handle) {
    $layout = new FieldLayout;
    $layout->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(
        CustomField::make(fluentField())->required()->instructionsPosition('after'),
        Heading::make('Metadata'),
    ));
    $layout->reservedFieldHandles = ['title'];
    $layout->setGeneratedFields([
        ['uid' => 'first', 'handle' => 'same'],
        ['uid' => 'second', 'handle' => " $handle "],
    ]);

    for ($attempt = 0; $attempt < 2; $attempt++) {
        expect($layout->validate())->toBeFalse()
            ->and($layout->errors()->has('customFields'))->toBeTrue()
            ->and($layout->errors()->has('generatedFields.second.handle'))->toBeTrue()
            ->and($layout->getConfig()['generatedFields'][1]['handle'])->toBe($handle);
    }

    $fields = $layout->getGeneratedFields();
    $fields[1]['handle'] = ' corrected ';
    $layout->setGeneratedFields($fields);
    expect($layout->validate())->toBeTrue()->and($layout->errors()->isEmpty())->toBeTrue();
    $config = $layout->getConfig();

    expect(FieldLayout::createFromConfig($config)->getConfig())->toBe($config);
})->with(['duplicate' => 'same', 'native' => 'title', 'custom' => 'body', 'invalid' => 'bad-handle']);
