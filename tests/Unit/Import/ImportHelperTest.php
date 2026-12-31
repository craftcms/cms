<?php

declare(strict_types=1);

use CraftCms\Cms\Import\Data\CompoundMappingColumn;
use CraftCms\Cms\Import\Data\MappingColumn;
use CraftCms\Cms\Import\Data\SourceColumn;
use CraftCms\Cms\Import\ImportHelper;
use CraftCms\Cms\Support\Attributes\Importable;
use CraftCms\Cms\Tests\Support\Import\TestImporter;
use Twig\Sandbox\SecurityError;

/** @param list<string> $path */
function importMappingColumn(array $path, bool $isContainer = false): MappingColumn
{
    $prefixedHandle = array_shift($path).implode('', array_map(fn (string $segment) => "[$segment]", $path));

    return MappingColumn::make(handle: end($path) ?: $prefixedHandle, label: $prefixedHandle, prefixedHandle: $prefixedHandle, isContainer: $isContainer);
}

/** @return list<SourceColumn> */
function importSourceColumns(string ...$values): array
{
    return array_map(fn (string $value) => new SourceColumn($value, $value), $values);
}

it('returns an empty array when the field layout is null', function () {
    $result = ImportHelper::getDestinationColsForFieldLayout(null);

    expect($result)->toBe([]);
});

it('decodes a JSON-encoded string into an array', function () {
    expect(ImportHelper::decodeRecursive('["a","b"]'))->toBe(['a', 'b']);
});

it('decodes each JSON-encoded string element inside an array', function () {
    expect(ImportHelper::decodeRecursive(['["a","b"]', '["c","d"]']))->toBe([['a', 'b'], ['c', 'd']]);
});

it('recursively decodes a JSON-encoded string element inside an array', function () {
    expect(ImportHelper::decodeRecursive(['["a","b"]']))->toBe([['a', 'b']]);
});

it('unpacks a JSON-encoded falsy value instead of leaving it as a string', function () {
    expect(ImportHelper::decodeRecursive(['flag' => 'false', 'count' => '0']))->toBe(['flag' => false, 'count' => 0]);
});

it('derives a column\'s path and input names from its prefixed handle', function () {
    $col = MappingColumn::make('title', 'Title', 'outer[fields][title]');

    expect($col->prefixedHandleAsArray)->toBe(['outer', 'fields', 'title'])
        ->and($col->prefixedHandleForMap)->toBe('map[outer][fields][title]')
        ->and($col->prefixedHandleForMatchCriteria)->toBe('matchCriteria[outer][fields][title]')
        ->and($col->prefixedHandleForClear)->toBe('clearableItems[outer][fields][title]');
});

it('renames a top-level key', function () {
    $result = ImportHelper::remapData(['b' => 'a'], ['a' => 1]);

    expect($result)->toBe(['b' => 1]);
});

it('leaves unmapped keys in the output', function () {
    $result = ImportHelper::remapData(['b' => 'a'], ['a' => 1, 'c' => 2]);

    expect($result)->toBe(['b' => 1, 'c' => 2]);
});

it('doesn’t set a key when the rule is null', function () {
    $result = ImportHelper::remapData(['b' => null], ['a' => 1]);

    expect(array_keys($result))->not()->toContain('b');
    expect($result['a'])->toBe(1);
});

it('doesn’t pass through an incoming key of the same name when the rule is null', function () {
    $result = ImportHelper::remapData(['b' => null], ['b' => 1, 'c' => 2]);

    expect($result)->toBe(['c' => 2]);
});

it('doesn’t pass through a nested incoming key of the same name when the rule is null', function () {
    $data = ['address' => ['street' => '123 Main St', 'city' => 'Boston', 'zip' => '02101']];
    $map = ['address' => ['street' => 'address.street', 'zip' => null]];

    $result = ImportHelper::remapData($map, $data);

    expect($result['address'])->toBe(['street' => '123 Main St', 'city' => 'Boston']);
});

it('still passes through a root key when a nested rule of the same name is null', function () {
    $data = ['title' => 'Root', 'address' => ['street' => '123 Main St']];
    $map = ['location' => ['street' => 'address.street', 'title' => null]];

    $result = ImportHelper::remapData($map, $data);

    expect($result['title'])->toBe('Root');
});

it('sets a key to an empty string when the rule is the sentinel \'""\'', function () {
    $result = ImportHelper::remapData(['b' => '""'], ['a' => 1]);

    expect($result['b'])->toBe('');
});

it('maps a missing source path to null', function () {
    $result = ImportHelper::remapData(['b' => 'missing'], ['a' => 1]);

    expect($result['b'])->toBeNull();
    expect($result['a'])->toBe(1);
});

it('maps a nested sub-object when leaves share a common path prefix', function () {
    $data = ['address' => ['street' => '123 Main St', 'city' => 'Boston']];
    $map = ['location' => ['street' => 'address.street', 'city' => 'address.city']];

    $result = ImportHelper::remapData($map, $data);

    expect($result['location'])->toBe(['street' => '123 Main St', 'city' => 'Boston']);
    expect($result)->not()->toHaveKey('address');
});

it('keeps unused keys inside a mapped nested object', function () {
    $data = ['address' => ['street' => '123 Main St', 'city' => 'Boston', 'zip' => '02101']];
    $map = ['location' => ['street' => 'address.street', 'city' => 'address.city']];

    $result = ImportHelper::remapData($map, $data);

    expect($result['location']['zip'])->toBe('02101');
});

it('applies the map to each row when the source resolves to a list', function () {
    $data = ['items' => [['name' => 'Alice', 'age' => 30], ['name' => 'Bob', 'age' => 25]]];
    $map = ['people' => ['fullName' => 'items.name', 'years' => 'items.age']];

    $result = ImportHelper::remapData($map, $data);

    expect($result['people'])->toBe([
        ['fullName' => 'Alice', 'years' => 30],
        ['fullName' => 'Bob', 'years' => 25],
    ]);
});

it('passes non-array rows inside a list through unchanged', function () {
    $data = ['tags' => ['php', 'laravel']];
    $map = ['keywords' => ['upper' => 'tags.upper']];

    $result = ImportHelper::remapData($map, $data);

    expect($result['keywords'])->toBe(['php', 'laravel']);
});

it('flattens a block-type container into a flat list with a type key on each row', function () {
    $data = [
        'blocks' => [
            'heading' => [['text' => 'Hello']],
            'text' => [['body' => 'Content']],
        ],
    ];
    $map = [
        'blocks' => [
            'heading' => ['title' => 'blocks.heading.text'],
            'text' => ['content' => 'blocks.text.body'],
        ],
    ];

    $result = ImportHelper::remapData($map, $data);

    expect($result['blocks'])->toBe([
        ['type' => 'heading', 'title' => 'Hello'],
        ['type' => 'text', 'content' => 'Content'],
    ]);
});

it('omits items for block types present in source but absent from the map', function () {
    $data = [
        'blocks' => [
            'heading' => [['text' => 'Hello']],
            'image' => [['url' => 'img.png']],
        ],
    ];
    $map = [
        'blocks' => [
            'heading' => ['title' => 'blocks.heading.text'],
        ],
    ];

    $result = ImportHelper::remapData($map, $data);

    expect($result['blocks'])->toHaveCount(1);
    expect($result['blocks'][0]['type'])->toBe('heading');
});

it('produces no items for block types in the map that are absent from source', function () {
    $data = [
        'blocks' => [
            'heading' => [['text' => 'Hello']],
        ],
    ];
    $map = [
        'blocks' => [
            'heading' => ['title' => 'blocks.heading.text'],
            'missing' => ['content' => 'blocks.missing.body'],
        ],
    ];

    $result = ImportHelper::remapData($map, $data);

    expect($result['blocks'])->toHaveCount(1)
        ->and($result['blocks'][0]['type'])->toBe('heading');
});

it('dispatches each row of a nested inline-typed container to only its matching sibling type', function () {
    $data = [
        'fields' => [
            'plainText' => 'foo3',
            'innerMatrix' => [
                ['type' => 'simple2', 'title' => 'nested 1', 'fields' => ['plainText' => 'bar']],
                ['type' => 'simple', 'title' => 'nested 2', 'fields' => ['plainText' => 'baz'], 'matchCriteria' => ['title' => 'title']],
            ],
        ],
    ];
    $map = [
        'fields' => [
            'plainText' => null,
            'innerMatrix' => [
                'simple' => ['title' => 'fields.innerMatrix.title', 'fields' => ['plainText' => 'fields.innerMatrix.fields.plainText']],
                'simple2' => ['title' => 'fields.innerMatrix.title', 'fields' => ['plainText' => 'fields.innerMatrix.fields.plainText']],
            ],
        ],
    ];

    $result = ImportHelper::remapData($map, $data);

    expect($result['fields']['innerMatrix'])->toBe([
        ['type' => 'simple2', 'title' => 'nested 1', 'fields' => ['plainText' => 'bar']],
        ['type' => 'simple', 'title' => 'nested 2', 'fields' => ['plainText' => 'baz'], 'matchCriteria' => ['title' => 'title']],
    ]);
});

it('keeps a nested container field keyed under fields when the block type maps no other field', function () {
    $map = [
        'matrixOuter' => [
            'withMatrix' => [
                'title' => 'matrixOuter.title',
                'fields' => [
                    'matrixInner' => [
                        'withPlainText' => [
                            'title' => 'matrixOuter.fields.matrixInner.title',
                            'fields' => [
                                'plainText' => 'matrixOuter.fields.matrixInner.fields.plainText',
                                'plainText2' => 'matrixOuter.fields.matrixInner.fields.plainText2',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];
    $data = [
        'matrixOuter' => [
            [
                'type' => 'withMatrix',
                'matchCriteria' => ['title' => 'title'],
                'title' => 'outer matrix 1',
                'fields' => [
                    'matrixInner' => [
                        [
                            'type' => 'withPlainText',
                            'matchCriteria' => ['title' => 'title'],
                            'title' => 'inner matrix entry',
                            'fields' => ['plainText' => 'foo', 'plainText2' => 'bar'],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $result = ImportHelper::remapData($map, $data);

    expect($result['matrixOuter'])->toBe([
        [
            'type' => 'withMatrix',
            'title' => 'outer matrix 1',
            'fields' => [
                'matrixInner' => [
                    [
                        'type' => 'withPlainText',
                        'title' => 'inner matrix entry',
                        'fields' => ['plainText' => 'foo', 'plainText2' => 'bar'],
                        'matchCriteria' => ['title' => 'title'],
                    ],
                ],
            ],
            'matchCriteria' => ['title' => 'title'],
        ],
    ]);
});

it('still flattens a grouped-by-type nested container inside a block\'s fields', function () {
    $map = [
        'matrixOuter' => [
            'withMatrix' => [
                'title' => 'matrixOuter.title',
                'fields' => [
                    'matrixInner' => [
                        'withPlainText' => [
                            'title' => 'matrixOuter.fields.matrixInner.withPlainText.title',
                            'fields' => ['plainText' => 'matrixOuter.fields.matrixInner.withPlainText.plainText'],
                        ],
                    ],
                ],
            ],
        ],
    ];
    $data = [
        'matrixOuter' => [
            [
                'type' => 'withMatrix',
                'title' => 'outer matrix 1',
                'fields' => [
                    'matrixInner' => [
                        'withPlainText' => [
                            ['title' => 'inner matrix entry', 'plainText' => 'foo'],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $result = ImportHelper::remapData($map, $data);

    expect($result['matrixOuter'][0]['fields']['matrixInner'])->toBe([
        [
            'type' => 'withPlainText',
            'title' => 'inner matrix entry',
            'fields' => ['plainText' => 'foo'],
        ],
    ]);
});

it('suggests a source column that exactly matches the destination handle', function () {
    $destinationCols = [importMappingColumn(['myContent'])];
    $sourceDataCols = [new SourceColumn('Please select', ''), ...importSourceColumns('myContent')];

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe(['myContent' => 'myContent']);
});

it('suggests a source column whose normalized handle matches, even when spelled differently', function () {
    $destinationCols = [importMappingColumn(['myContent'])];
    $sourceDataCols = importSourceColumns('My Content');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe(['myContent' => 'My Content']);
});

it('leaves a destination column unmapped when no source column matches', function () {
    $destinationCols = [importMappingColumn(['myContent'])];
    $sourceDataCols = importSourceColumns('unrelated');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe([]);
});

it('suggests nothing for a destination the map already has a value for', function () {
    $destinationCols = [importMappingColumn(['myContent'])];
    $sourceDataCols = importSourceColumns('myContent');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, ['myContent' => 'alreadyMapped']);

    expect($result)->toBe([]);
});

it('skips container columns since they have no value of their own', function () {
    $destinationCols = [importMappingColumn(['matrixField'], true)];
    $sourceDataCols = importSourceColumns('matrixField');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe([]);
});

it('recurses into a compound column\'s subfields', function () {
    $destinationCols = [
        new CompoundMappingColumn(null, [
            importMappingColumn(['location', 'lat']),
            importMappingColumn(['location', 'lng']),
        ]),
    ];
    $sourceDataCols = importSourceColumns('lat', 'lng');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe(['location' => ['lat' => 'lat', 'lng' => 'lng']]);
});

it('suggests a nested leaf without repeating a sibling the map already has', function () {
    $destinationCols = [importMappingColumn(['address', 'city'])];
    $sourceDataCols = importSourceColumns('city');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, ['address' => ['street' => 'streetCol']]);

    expect($result)->toBe(['address' => ['city' => 'city']]);
});

it('prefers the source column that matches the destination\'s whole path over a bare handle match', function () {
    $destinationCols = [
        importMappingColumn(['title']),
        importMappingColumn(['outerMatrix', 'withText', 'title']),
    ];
    $sourceDataCols = importSourceColumns('title', 'outerMatrix.withText.title');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    // the more specific match is assigned (and so keyed) first
    expect($result)->toBe([
        'outerMatrix' => ['withText' => ['title' => 'outerMatrix.withText.title']],
        'title' => 'title',
    ]);
});

it('gives a source column that matches a destination\'s whole path to that destination alone', function () {
    $destinationCols = [
        importMappingColumn(['title']),
        importMappingColumn(['outerMatrix', 'withText', 'title']),
    ];
    $sourceDataCols = importSourceColumns('title');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe(['title' => 'title']);
});

it('falls back to a source column that only matches the tail of a nested destination\'s path', function () {
    $destinationCols = [
        importMappingColumn(['title']),
        importMappingColumn(['outerMatrix', 'withText', 'title']),
    ];
    $sourceDataCols = importSourceColumns('withText.title');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe([
        'outerMatrix' => ['withText' => ['title' => 'withText.title']],
    ]);
});

it('reuses a partially matched source column across every entry type that wants it', function () {
    $destinationCols = [
        importMappingColumn(['outerMatrix', 'withText', 'title']),
        importMappingColumn(['outerMatrix', 'withImage', 'title']),
    ];
    $sourceDataCols = importSourceColumns('title');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe([
        'outerMatrix' => [
            'withText' => ['title' => 'title'],
            'withImage' => ['title' => 'title'],
        ],
    ]);
});

it('matches a source column that names only some of the destination\'s path segments', function () {
    $destinationCols = [
        importMappingColumn(['outerMatrix', 'withText', 'fields', 'plainText']),
    ];
    $sourceDataCols = importSourceColumns('outerMatrix.plainText');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe([
        'outerMatrix' => ['withText' => ['fields' => ['plainText' => 'outerMatrix.plainText']]],
    ]);
});

it('does not match a source column whose last segment isn\'t the destination\'s own handle', function () {
    $destinationCols = [
        importMappingColumn(['outerMatrix', 'withText', 'fields', 'plainText']),
    ];
    $sourceDataCols = importSourceColumns('outerMatrix.fields', 'outerMatrix.fields.plainText2');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe([]);
});

it('never suggests a match criteria column, which belongs to a different tree', function () {
    $destinationCols = [
        importMappingColumn(['matrixOuter', 'withMatrix', 'title']),
    ];
    $sourceDataCols = importSourceColumns('matrixOuter.matchCriteria.title');

    $result = ImportHelper::suggestMapValues($destinationCols, $sourceDataCols, []);

    expect($result)->toBe([]);
});

it('resolves a rule path relative to the current base path', function () {
    $data = [
        'rows' => [
            ['orig' => 'Alice'],
            ['orig' => 'Bob'],
        ],
    ];
    $map = ['rows' => ['name' => 'rows.orig']];

    $result = ImportHelper::remapData($map, $data);

    expect($result['rows'][0]['name'])->toBe('Alice');
    expect($result['rows'][1]['name'])->toBe('Bob');
});

it('falls back to root data when the rule path does not start with the current base path', function () {
    $data = [
        'meta' => ['author' => 'Craft'],
        'items' => [['title' => 'Entry 1']],
    ];
    $map = [
        'items' => [
            'title' => 'items.title',
            'source' => 'meta.author',
        ],
    ];

    $result = ImportHelper::remapData($map, $data);

    expect($result['items'][0]['source'])->toBe('Craft');
});

it('drops match criteria checked on fields that aren’t mapped', function () {
    $importer = new TestImporter()
        ->map(['title' => 'name', 'slug' => '', 'body' => null, 'nested' => ['text' => '']])
        ->matchCriteria(['title' => '1', 'slug' => '1', 'body' => 1, 'missing' => '1', 'nested' => ['text' => '1']]);

    expect(ImportHelper::normalizeMatchCriteriaFromImporterConfig($importer))->toBe(['title' => 'name']);
});

it('keeps match criteria pointing at incoming data keys without a map', function () {
    $importer = new TestImporter()->matchCriteria(['title' => 'name']);

    expect(ImportHelper::normalizeMatchCriteriaFromImporterConfig($importer))->toBe(['title' => 'name']);
});

it('renders a template rule against the incoming data', function () {
    $result = ImportHelper::remapData(
        ['title' => ImportHelper::TEMPLATE_RULE],
        ['first' => 'Ada', 'last' => 'Lovelace'],
        ['title' => '{first} {last}'],
    );

    expect($result)->toBe(['title' => 'Ada Lovelace']);
});

it('renders a template rule without variables as plain text', function () {
    $result = ImportHelper::remapData(['title' => ImportHelper::TEMPLATE_RULE], ['a' => 1], ['title' => 'Imported']);

    expect($result['title'])->toBe('Imported');
});

it('renders a template rule that reads a column whose name isn\'t an identifier', function () {
    $result = ImportHelper::remapData(
        ['title' => ImportHelper::TEMPLATE_RULE],
        ['author' => ['First Name' => 'Ada']],
        ['title' => "By {{ object.author['First Name'] }}"],
    );

    expect($result['title'])->toBe('By Ada');
});

it('renders a template rule inside a list against each row', function () {
    $data = ['items' => [['name' => 'Alice', 'age' => 30], ['name' => 'Bob', 'age' => 25]]];
    $map = ['people' => ['fullName' => 'items.name', 'label' => ImportHelper::TEMPLATE_RULE]];
    $templates = ['people' => ['label' => '{items.name} ({items.age})']];

    $result = ImportHelper::remapData($map, $data, $templates);

    expect($result['people'])->toBe([
        ['fullName' => 'Alice', 'label' => 'Alice (30)'],
        ['fullName' => 'Bob', 'label' => 'Bob (25)'],
    ]);
});

it('finds the list to map from a nested map made only of template rules', function () {
    $data = ['items' => [['name' => 'Alice', 'age' => 30], ['name' => 'Bob', 'age' => 25]]];
    $map = ['people' => ['label' => ImportHelper::TEMPLATE_RULE]];
    $templates = ['people' => ['label' => '{items.name} ({items.age})']];

    $result = ImportHelper::remapData($map, $data, $templates);

    expect($result['people'])->toBe([
        ['label' => 'Alice (30)'],
        ['label' => 'Bob (25)'],
    ]);
});

it('renders a template rule inside a block-type container against each row of its type', function () {
    $data = ['blocks' => ['heading' => [['text' => 'Hello'], ['text' => 'Bye']]]];
    $map = ['blocks' => ['heading' => ['title' => ImportHelper::TEMPLATE_RULE]]];
    $templates = ['blocks' => ['heading' => ['title' => '{blocks.heading.text}!']]];

    $result = ImportHelper::remapData($map, $data, $templates);

    expect($result['blocks'])->toBe([
        ['type' => 'heading', 'title' => 'Hello!'],
        ['type' => 'heading', 'title' => 'Bye!'],
    ]);
});

it('renders template rules in the sandbox', function () {
    ImportHelper::remapData(['title' => ImportHelper::TEMPLATE_RULE], [], ['title' => "{{ include('foo') }}"]);
})->throws(SecurityError::class);

it('offers source columns as template variables, as print tags when their path isn\'t made of identifiers', function () {
    $triggers = ImportHelper::templateTextExpanderTriggers([
        new SourceColumn('Please select', ''),
        new SourceColumn('Use template', ImportHelper::TEMPLATE_RULE),
        new SourceColumn('Title', 'title'),
        new SourceColumn('First Name', 'author.First Name'),
    ]);

    expect($triggers)->toHaveCount(1)
        ->and($triggers[0]['trigger'])->toBe('{')
        ->and(array_column($triggers[0]['options'], 'value'))->toBe(["{{ object.author['First Name'] }}", '{title}']);
});

it('applies a nested map with a single path to each row of the list it reads from', function () {
    $data = ['items' => [['name' => 'Alice'], ['name' => 'Bob']]];

    $result = ImportHelper::remapData(['people' => ['label' => 'items.name']], $data);

    expect($result['people'])->toBe([['label' => 'Alice'], ['label' => 'Bob']]);
});

it('maps the object a nested map with a single path reads from, keeping its unused keys', function () {
    $data = ['address' => ['street' => '123 Main St', 'city' => 'Boston']];

    $result = ImportHelper::remapData(['location' => ['road' => 'address.street']], $data);

    expect($result['location'])->toBe(['road' => '123 Main St', 'city' => 'Boston']);
    expect($result)->not()->toHaveKey('address');
});

it('reads a nested map from the parent its paths share when they end at different depths', function () {
    $data = ['a' => ['b' => ['c' => 1], 'd' => 2]];

    $result = ImportHelper::remapData(['x' => ['p' => 'a.b', 'q' => 'a.b.c']], $data);

    expect($result['x'])->toBe(['p' => ['c' => 1], 'q' => 1, 'd' => 2]);
});

it('finds the list to map from a nested map made only of a template rule that reads one path', function () {
    $data = ['items' => [['name' => 'Alice'], ['name' => 'Bob']]];
    $map = ['people' => ['label' => ImportHelper::TEMPLATE_RULE]];
    $templates = ['people' => ['label' => 'Hi {items.name}']];

    $result = ImportHelper::remapData($map, $data, $templates);

    expect($result['people'])->toBe([['label' => 'Hi Alice'], ['label' => 'Hi Bob']]);
});

it('renders a template without the incoming data’s reserved keys, while still passing them on', function () {
    $result = ImportHelper::remapData(
        ['title' => ImportHelper::TEMPLATE_RULE],
        ['name' => 'Ada', 'matchCriteria' => ['title' => 'Ada']],
        ['title' => '{name}{matchCriteria.title}'],
    );

    expect($result)->toBe(['title' => 'Ada', 'matchCriteria' => ['title' => 'Ada']]);
});

it('reads importable property defaults without a deprecation, leaving a property without one null', function () {
    $target = new class
    {
        #[Importable('count', 'Count')]
        public int $count;

        #[Importable('title', 'Title')]
        public string $title = 'Untitled';
    };
    $importer = new class extends TestImporter
    {
        public static string $target;

        #[Override]
        public static function targetClass(): string
        {
            return self::$target;
        }
    };
    $importer::$target = $target::class;

    $deprecations = [];
    set_error_handler(function (int $errno, string $message) use (&$deprecations): bool {
        $deprecations[] = $message;

        return true;
    }, E_DEPRECATED);

    try {
        $defaults = array_column(ImportHelper::getImportableProperties($importer), 'defaultValue', 'name');
    } finally {
        restore_error_handler();
    }

    expect($deprecations)->toBe([])
        ->and($defaults)->toBe(['count' => null, 'title' => 'Untitled']);
});
