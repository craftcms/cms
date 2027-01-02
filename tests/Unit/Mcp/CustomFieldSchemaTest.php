<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Country;
use CraftCms\Cms\Field\Markdown;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Mcp\Schema\CustomFieldSchema;
use Mcp\Server\Exception\ToolCallException;

it('uses field-provided MCP input schemas', function (): void {
    $field = new class(['name' => 'Variant', 'handle' => 'variant', 'instructions' => 'Choose a supported variant.', 'uid' => '86c62b1e-65a9-4835-896b-265cc7aa41d8']) extends PlainText implements InputSchemaFieldInterface
    {
        public function getInputSchema(): array
        {
            return [
                'type' => 'string',
                'enum' => ['primary', 'secondary'],
            ];
        }
    };
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(CustomField::make($field)->required()));
    $entry = new class($layout) extends Entry
    {
        public function __construct(private readonly FieldLayout $layout)
        {
            parent::__construct();
        }

        public function getFieldLayout(): FieldLayout
        {
            return $this->layout;
        }
    };

    expect(app(CustomFieldSchema::class)->forElement($entry))->toMatchArray([
        'properties' => [
            'variant' => [
                'type' => 'string',
                'enum' => ['primary', 'secondary'],
                'title' => 'Variant',
                'description' => 'Choose a supported variant.',
            ],
        ],
        'required' => ['variant'],
        'additionalProperties' => false,
    ]);
});

it('rejects a time it can’t parse, rather than clearing the field, but lets other fields be cleared', function (): void {
    $time = new Time(['name' => 'Opens at', 'handle' => 'opens', 'uid' => '5f0b6c1e-7c3d-4e8a-9a51-2d4b8c9e0f17']);
    $country = new Country(['name' => 'Country', 'handle' => 'country', 'uid' => '0c6f4a8e-2b1d-4f7a-8e3c-9d5b7a1f2e46']);
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(CustomField::make($time))->add(CustomField::make($country)));
    $entry = new class($layout) extends Entry
    {
        public function __construct(private readonly FieldLayout $layout)
        {
            parent::__construct();
        }

        public function getFieldLayout(): FieldLayout
        {
            return $this->layout;
        }
    };
    $schema = app(CustomFieldSchema::class);

    expect($schema->prepareValues($entry, ['opens' => '2:30 PM']))->toBe(['opens' => '2:30 PM'])
        ->and($schema->prepareValues($entry, ['country' => '__blank__']))->toBe(['country' => '__blank__'])
        ->and(fn () => $schema->prepareValues($entry, ['opens' => 'half past nine']))
        ->toThrow(ToolCallException::class, 'opens');
});

it('keeps a date or time format with the field’s instructions', function (): void {
    $field = new Time(['name' => 'Opens at', 'handle' => 'opens', 'instructions' => 'When the doors open.', 'uid' => '5f0b6c1e-7c3d-4e8a-9a51-2d4b8c9e0f17']);
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(CustomField::make($field)));
    $entry = new class($layout) extends Entry
    {
        public function __construct(private readonly FieldLayout $layout)
        {
            parent::__construct();
        }

        public function getFieldLayout(): FieldLayout
        {
            return $this->layout;
        }
    };

    expect(app(CustomFieldSchema::class)->forElement($entry)['properties']['opens']['description'])
        ->toBe("A time of day, such as 14:30 or 2:30 PM.\n\nWhen the doors open.");
});

it('says a Markdown field takes Markdown, with the field’s instructions', function (): void {
    $field = new Markdown(['name' => 'Body', 'handle' => 'body', 'instructions' => 'The article.', 'uid' => '3a7d1c2e-9b4f-4e6a-8c5d-1f2e3a4b5c6d']);
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(CustomField::make($field)));
    $entry = new class($layout) extends Entry
    {
        public function __construct(private readonly FieldLayout $layout)
        {
            parent::__construct();
        }

        public function getFieldLayout(): FieldLayout
        {
            return $this->layout;
        }
    };

    $schema = app(CustomFieldSchema::class)->forElement($entry)['properties']['body'];

    expect($schema['contentMediaType'])->toBe('text/markdown')
        ->and($schema['description'])->toStartWith('Markdown,')
        ->toContain('Not HTML.')
        ->toEndWith("\n\nThe article.");
});

it('takes Money amounts as integers in the minor unit, and rejects decimals', function (): void {
    $field = new Money(['name' => 'Price', 'handle' => 'price', 'currency' => 'USD', 'uid' => '7e2c4b1a-3d5f-4a6b-9c8d-0e1f2a3b4c5d']);
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(CustomField::make($field)));
    $entry = new class($layout) extends Entry
    {
        public function __construct(private readonly FieldLayout $layout)
        {
            parent::__construct();
        }

        public function getFieldLayout(): FieldLayout
        {
            return $this->layout;
        }
    };
    $schema = app(CustomFieldSchema::class);

    foreach ([1250, -1250, 0, null] as $value) {
        expect($schema->prepareValues($entry, ['price' => $value]))->toBe(['price' => $value]);
    }

    expect(fn () => $schema->prepareValues($entry, ['price' => 12.5]))
        ->toThrow(ToolCallException::class, 'Invalid fields: /price: ');
});

it('describes Money amounts in the field’s currency', function (string $currency, string $description): void {
    $field = new Money(['name' => 'Price', 'handle' => 'price', 'currency' => $currency, 'uid' => '7e2c4b1a-3d5f-4a6b-9c8d-0e1f2a3b4c5d']);
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(CustomField::make($field)));
    $entry = new class($layout) extends Entry
    {
        public function __construct(private readonly FieldLayout $layout)
        {
            parent::__construct();
        }

        public function getFieldLayout(): FieldLayout
        {
            return $this->layout;
        }
    };

    expect(app(CustomFieldSchema::class)->forElement($entry)['properties']['price'])
        ->toBe(['type' => ['integer', 'null'], 'description' => $description, 'title' => 'Price']);
})->with([
    'USD' => ['USD', 'An integer amount in the minor unit of USD. For example, 1234 is 12.34 USD.'],
    'JPY' => ['JPY', 'An integer amount in the minor unit of JPY. For example, 1234 is 1234 JPY.'],
    // Currencies can be withdrawn from ISO 4217 after a field is set to them
    'unknown' => ['XXQ', 'An integer amount in the minor unit of XXQ.'],
]);
