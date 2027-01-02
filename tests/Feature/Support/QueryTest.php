<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Database\Expressions\JsonExtract;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Support\Query;
use Illuminate\Support\Facades\DB;

test('whereParam', function (string $column, mixed $param, array $expected): void {
    DB::table(Table::MIGRATIONS)->delete();

    foreach (range(1, 5) as $i) {
        DB::table(Table::MIGRATIONS)->insert([
            'track' => 'test',
            'migration' => 'test-'.$i,
            'batch' => $i,
        ]);
    }

    $query = DB::table(Table::MIGRATIONS);

    expect($query->whereParam($column, $param)->pluck('batch')->all())->toEqual($expected);
})->with([
    ['batch', '1', [1]],
    ['batch', '1, 2', [1, 2]],
    ['batch', [1, 2], [1, 2]],
    ['batch', 'and >1, <3', [2]],
    ['batch', '>1, <3', [1, 2, 3, 4, 5]], // OR
    ['batch', '<= 1', [1]],
    ['batch', '!= 1', [2, 3, 4, 5]],
    ['batch', 'and not 1, not 3', [2, 4, 5]],
    ['batch', ':empty:', []],
    ['batch', ':notempty:', [1, 2, 3, 4, 5]],
    ['batch', ':notempty:', [1, 2, 3, 4, 5]],
    ['migration', 'test*', [1, 2, 3, 4, 5]],
    ['migration', 'test-1', [1]],
]);

test('whereParam treats % and _ as literal characters in LIKE patterns', function (string $param, array $expected): void {
    DB::table(Table::MIGRATIONS)->delete();

    foreach (['save-100%-now', '100-items', 'a_b', 'a1b'] as $i => $migration) {
        DB::table(Table::MIGRATIONS)->insert([
            'track' => 'test',
            'migration' => $migration,
            'batch' => $i + 1,
        ]);
    }

    expect(DB::table(Table::MIGRATIONS)->whereParam('migration', $param)->orderBy('batch')->pluck('batch')->all())->toEqual($expected);
})->with([
    'literal percent' => ['*100%*', [1]],
    'not like literal percent' => ['!= *100%*', [2, 3, 4]],
    'literal underscore' => ['*a_b*', [3]],
    'wildcard' => ['*100*', [1, 2]],
    'escaped percent' => ['*100\\%*', [1]],
]);

test('whereParam includes null JSON values for none-of conditions', function (): void {
    DB::table(Table::MIGRATIONS)->delete();

    DB::table(Table::MIGRATIONS)->insert([
        [
            'track' => null,
            'migration' => 'empty-json-value',
            'batch' => 1,
        ],
        [
            'track' => 'field_1',
            'migration' => 'excluded-field-one',
            'batch' => 2,
        ],
        [
            'track' => 'field_2',
            'migration' => 'excluded-field-two',
            'batch' => 3,
        ],
        [
            'track' => 'field_3',
            'migration' => 'included-field-three',
            'batch' => 4,
        ],
    ]);

    $jsonMatches = DB::table(Table::MIGRATIONS)
        ->whereParam('track', ['not', 'field_1', 'field_2'], columnType: Query::TYPE_JSON)
        ->orderBy('batch')
        ->pluck('migration')
        ->all();

    $stringMatches = DB::table(Table::MIGRATIONS)
        ->whereParam('track', ['not', 'field_1', 'field_2'], columnType: Query::TYPE_STRING)
        ->orderBy('batch')
        ->pluck('migration')
        ->all();

    expect($jsonMatches)->toBe(['empty-json-value', 'included-field-three'])
        ->and($stringMatches)->toBe(['included-field-three']);
});

test('null query params distinguish SQL expressions from JSON column selectors', function (): void {
    $ids = [];
    foreach ([null, '{}', '{"value":""}', '{"value":"null"}', '{"value":"present"}'] as $content) {
        $entry = EntryModel::factory()->createElement();
        DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->update(['content' => $content]);
        $ids[] = $entry->id;
    }

    $query = fn () => DB::table(Table::ELEMENTS_SITES)->whereIn('elementId', $ids)->orderBy('elementId');
    $column = new JsonExtract('content', 'value');

    foreach ([$column, 'content->value'] as $column) {
        expect($query()->whereParam($column, ':empty:', columnType: Query::TYPE_STRING)->pluck('elementId')->all())
            ->toBe(array_slice($ids, 0, 3))
            ->and($query()->whereParam($column, ':notempty:', columnType: Query::TYPE_STRING)->pluck('elementId')->all())
            ->toBe(array_slice($ids, 3));
    }

    expect($query()->whereBooleanParam(new JsonExtract('content', 'value'), null)->pluck('elementId')->all())
        ->toBe(array_slice($ids, 0, 2));
});

test('whereNumericParam throws if not numeric', function (): void {
    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('Invalid numeric value: foo');

    DB::table(Table::MIGRATIONS)->whereNumericParam('batch', 'foo');
});

test('whereBooleanParam', function (): void {
    DB::table(Table::MIGRATIONS)->insert([
        'track' => 'false',
        'migration' => 'false',
        'batch' => 0,
    ]);

    DB::table(Table::MIGRATIONS)->insert([
        'track' => 'true',
        'migration' => 'true',
        'batch' => 1,
    ]);

    // @TODO: 'false' is considered a true value, should we change this?
    foreach ([true, 1, '1', 'true', 'false'] as $param) {
        expect(DB::table(Table::MIGRATIONS)->whereBooleanParam('batch', $param)->pluck('track'))->toContain('true');
        expect(DB::table(Table::MIGRATIONS)->whereBooleanParam('batch', $param)->pluck('track'))->not()->toContain('false');
    }

    foreach ([false, 0] as $param) {
        expect(DB::table(Table::MIGRATIONS)->whereBooleanParam('batch', $param)->pluck('track'))->not()->toContain('true');
        expect(DB::table(Table::MIGRATIONS)->whereBooleanParam('batch', $param)->pluck('track'))->toContain('false');
    }
});

test('whereDateParam', function (string $param, array $expected): void {
    Volume::factory()->create([
        'name' => 'test-today',
        'dateCreated' => Query::prepareDateForDb(today()),
    ]);

    Volume::factory()->create([
        'name' => 'test-yesterday',
        'dateCreated' => Query::prepareDateForDb(today()->subDay()),
    ]);

    Volume::factory()->create([
        'name' => 'test-yesterday-late',
        'dateCreated' => Query::prepareDateForDb(today()->subHour()),
    ]);

    Volume::factory()->create([
        'name' => 'test-tomorrow',
        'dateCreated' => Query::prepareDateForDb(today()->addDay()),
    ]);

    $query = DB::table(Table::VOLUMES)->whereDateParam('dateCreated', $param);

    expect($query->pluck('name')->all())->toEqual($expected);
})->with([
    ['today', ['test-today']],
    ['tomorrow', ['test-tomorrow']],
    ['> today', ['test-tomorrow']],
    ['>= today', ['test-today', 'test-tomorrow']],
    ['< today', ['test-yesterday', 'test-yesterday-late']],
    ['< today, > today', ['test-yesterday', 'test-yesterday-late', 'test-tomorrow']],
]);

test('whereDateParam compares DateTime values in UTC', function (): void {
    Volume::factory()->create([
        'name' => 'test-today',
        'dateCreated' => Query::prepareDateForDb(today()),
    ]);

    $query = DB::table(Table::VOLUMES)->whereDateParam('dateCreated', today()->setTimezone('Asia/Tokyo'));

    expect($query->pluck('name')->all())->toEqual(['test-today']);
});

test('escapeParam', function (string $param, string $expected): void {
    expect(Query::escapeParam($param))->toBe($expected);
})->with([
    ['*', '\*'],
    [',', '\,'],
    [',*', '\,\*'],
    ['\,\*', '\,\*'],
    ['>10', '\>10'],
    ['not :empty:', '\not :empty:'],
    [':notempty:', '\:notempty:'],
    [':empty:', '\:empty:'],
    ['NOT :EMPTY:', '\NOT :EMPTY:'],
    [':NOTEMPTY:', '\:NOTEMPTY:'],
    [':EMPTY:', '\:EMPTY:'],
    [':foo:', ':foo:'],
    ['or', '\or'],
    ['AND', '\AND'],
    ['Not', '\Not'],
    ['Or Jazz', '\Or Jazz'],
    ['and then', '\and then'],
    ['Not Jazz', '\Not Jazz'],
    ['Or a, b', '\Or a\, b'],
    ['Or, b', 'Or\, b'],
    ['Oregon', 'Oregon'],
    ['Andy', 'Andy'],
    ['nothing', 'nothing'],
    ['or-jazz', 'or-jazz'],
    ['this or that', 'this or that'],
]);

test('whereParam matches escaped values', function (string $value): void {
    DB::table(Table::MIGRATIONS)->delete();

    foreach ([$value, 'Jazz', 'then', 'bar', 'x'] as $i => $migration) {
        DB::table(Table::MIGRATIONS)->insert([
            'track' => 'test',
            'migration' => $migration,
            'batch' => $i + 1,
        ]);
    }

    $param = Query::escapeParam($value);
    $matches = fn (mixed $param) => DB::table(Table::MIGRATIONS)
        ->whereParam('migration', $param)
        ->orderBy('batch')
        ->pluck('migration')
        ->all();

    expect($matches($param))->toBe([$value])
        ->and($matches([$param]))->toBe([$value])
        ->and($matches([$param, 'bar']))->toBe([$value, 'bar'])
        ->and($matches(['or', 'bar', $param]))->toBe([$value, 'bar'])
        ->and($matches(['not', $param]))->toBe(['Jazz', 'then', 'bar', 'x'])
        ->and($matches("!=$param"))->toBe(['Jazz', 'then', 'bar', 'x'])
        ->and($matches("$param*"))->toBe([$value]);
})->with([
    ['or'],
    ['AND'],
    ['Not'],
    ['Or Jazz'],
    ['and then'],
    ['Not Jazz'],
    ['Oregon'],
    ['nothing'],
    ['this or that'],
]);

test('whereParam treats unescaped logical operators as operators', function (mixed $param, array $expected): void {
    DB::table(Table::MIGRATIONS)->delete();

    foreach (['or', 'and', 'not', 'a', 'b'] as $i => $migration) {
        DB::table(Table::MIGRATIONS)->insert([
            'track' => 'test',
            'migration' => $migration,
            'batch' => $i + 1,
        ]);
    }

    expect(DB::table(Table::MIGRATIONS)->whereParam('migration', $param)->orderBy('batch')->pluck('migration')->all())
        ->toBe($expected);
})->with([
    'or' => ['or', ['or', 'and', 'not', 'a', 'b']],
    'and' => ['and', ['or', 'and', 'not', 'a', 'b']],
    'not' => ['not', ['or', 'and', 'not', 'a', 'b']],
    'or a, b' => ['or a, b', ['a', 'b']],
    'OR array' => [['OR', 'a', 'b'], ['a', 'b']],
    'not a, b' => ['not a, b', ['or', 'and', 'not']],
]);

test('escapeCommas', function (string $param, string $expected): void {
    expect(Query::escapeCommas($param))->toBe($expected);
})->with([
    ['foo, bar', 'foo\, bar'],
    ['foo, bar*', 'foo\, bar*'],
    ['foo\, bar', 'foo\, bar'],
]);

test('escapeForLike', function (string $param, string $expected): void {
    expect(Query::escapeForLike($param))->toBe($expected);
})->with([
    ['_foo', '\\_foo'],
    ['foo_bar', 'foo\\_bar'],
    ['foo_', 'foo\\_'],
]);

test('parseColumnType', function (string $columnType, ?string $expected): void {
    expect(Query::parseColumnType($columnType))->toBe($expected);
})->with([
    ['STRING(255)', 'string'],
    ['DECIMAL(14,4)', 'decimal'],
    ['"invalid"', null],
]);

test('parseColumnLength', function (string $columnType, ?int $expected): void {
    expect(Query::parseColumnLength($columnType))->toBe($expected);
})->with([
    'string with length' => ['STRING(255)', 255],
    'integer with length' => ['INTEGER(11)', 11],
    'no length' => ['TEXT', null],
    'decimal with precision and scale returns null' => ['DECIMAL(14,4)', null],
    'invalid' => ['"invalid"', null],
]);

test('parseColumnPrecisionAndScale', function (string $columnType, ?array $expected): void {
    expect(Query::parseColumnPrecisionAndScale($columnType))->toBe($expected);
})->with([
    'decimal' => ['DECIMAL(14,4)', [14, 4]],
    'decimal with spaces' => ['DECIMAL(10, 2)', [10, 2]],
    'no precision/scale' => ['INTEGER(11)', null],
    'no parens' => ['TEXT', null],
    'invalid' => ['"invalid"', null],
]);

test('getSimplifiedColumnType', function (string $columnType, string $expected): void {
    expect(Query::getSimplifiedColumnType($columnType))->toBe($expected);
})->with([
    'integer is numeric' => ['INTEGER', Query::SIMPLE_TYPE_NUMERIC],
    'bigint is numeric' => ['BIGINT', Query::SIMPLE_TYPE_NUMERIC],
    'decimal is numeric' => ['DECIMAL(14,4)', Query::SIMPLE_TYPE_NUMERIC],
    'float is numeric' => ['FLOAT', Query::SIMPLE_TYPE_NUMERIC],
    'tinyint is numeric' => ['TINYINT', Query::SIMPLE_TYPE_NUMERIC],
    'string is textual' => ['STRING(255)', Query::SIMPLE_TYPE_TEXTUAL],
    'text is textual' => ['TEXT', Query::SIMPLE_TYPE_TEXTUAL],
    'char is textual' => ['CHAR(1)', Query::SIMPLE_TYPE_TEXTUAL],
    'enum is textual' => ['ENUM', Query::SIMPLE_TYPE_TEXTUAL],
    'boolean stays boolean' => ['BOOLEAN', Query::TYPE_BOOLEAN],
    'datetime stays datetime' => ['DATETIME', Query::TYPE_DATETIME],
    'json stays json' => ['JSON', Query::TYPE_JSON],
]);

test('areColumnTypesCompatible', function (string $typeA, string $typeB, bool $expected): void {
    expect(Query::areColumnTypesCompatible($typeA, $typeB))->toBe($expected);
})->with([
    'same type' => ['INTEGER', 'INTEGER', true],
    'both numeric' => ['INTEGER', 'BIGINT', true],
    'both textual' => ['STRING(255)', 'TEXT', true],
    'numeric and textual' => ['INTEGER', 'STRING(255)', false],
    'numeric and boolean' => ['INTEGER', 'BOOLEAN', false],
    'decimal and float' => ['DECIMAL(14,4)', 'FLOAT', true],
]);

test('isNumericColumnType', function (string $columnType, bool $expected): void {
    expect(Query::isNumericColumnType($columnType))->toBe($expected);
})->with([
    'integer' => ['INTEGER', true],
    'bigint' => ['BIGINT', true],
    'float' => ['FLOAT', true],
    'decimal' => ['DECIMAL(14,4)', true],
    'string' => ['STRING(255)', false],
    'text' => ['TEXT', false],
    'boolean' => ['BOOLEAN', false],
]);

test('isTextualColumnType', function (string $columnType, bool $expected): void {
    expect(Query::isTextualColumnType($columnType))->toBe($expected);
})->with([
    'string' => ['STRING(255)', true],
    'text' => ['TEXT', true],
    'char' => ['CHAR(1)', true],
    'tinytext' => ['TINYTEXT', true],
    'mediumtext' => ['MEDIUMTEXT', true],
    'longtext' => ['LONGTEXT', true],
    'enum' => ['ENUM', true],
    'integer' => ['INTEGER', false],
    'boolean' => ['BOOLEAN', false],
]);

test('unescapeParam', function (string $param, string $expected): void {
    expect(Query::unescapeParam($param))->toBe($expected);
})->with([
    'escaped asterisk' => ['\*', '*'],
    'escaped comma' => ['\,', ','],
    'escaped comma and asterisk' => ['\,\*', ',*'],
    'escaped operator >' => ['\>10', '>10'],
    'escaped not' => ['\not :empty:', 'not :empty:'],
    'no escaping needed' => ['hello', 'hello'],
    'escaped or' => ['\or', 'or'],
    'escaped AND' => ['\AND', 'AND'],
    'escaped Not' => ['\Not', 'Not'],
    'escaped leading or' => ['\Or Jazz', 'Or Jazz'],
    'escaped leading or and comma' => ['\Or a\, b', 'Or a, b'],
    'unescaped word' => ['Oregon', 'Oregon'],
    'escaped word' => ['\Oregon', '\Oregon'],
    'escaped or in the middle' => ['this \or that', 'this \or that'],
    'backslash before or and punctuation' => ['\or-jazz', '\or-jazz'],
]);

test('escapeParam and unescapeParam are inverse operations', function (string $value): void {
    expect(Query::unescapeParam(Query::escapeParam($value)))->toBe($value);
})->with([
    'asterisk' => ['*'],
    'comma' => [','],
    'operator' => ['>10'],
    'not empty' => ['not :empty:'],
    ':notempty:' => [':notempty:'],
    ':empty:' => [':empty:'],
    'plain text' => ['hello world'],
    'or' => ['or'],
    'leading and' => ['And then'],
    'not' => ['not'],
]);

test('normalizeParam resolves values', function (): void {
    $value = [1, 2, 3];

    $result = Query::normalizeParam($value, fn ($item) => $item * 10);

    expect($result)->toBeTrue();
    expect($value)->toBe([10, 20, 30]);
});

test('normalizeParam preserves operator prefix', function (): void {
    $value = ['and', 1, 2];

    $result = Query::normalizeParam($value, fn ($item) => $item * 10);

    expect($result)->toBeTrue();
    expect($value)->toBe(['and', 10, 20]);
});

test('normalizeParam returns false when resolver returns falsy', function (): void {
    $value = [1, 2, 3];

    $result = Query::normalizeParam($value, fn ($item) => $item === 2 ? null : $item);

    expect($result)->toBeFalse();
});

test('normalizeParam handles null value', function (): void {
    $value = null;

    $result = Query::normalizeParam($value, fn ($item) => $item);

    expect($result)->toBeTrue();
});

test('normalizeParam wraps non-array value', function (): void {
    $value = 5;

    $result = Query::normalizeParam($value, fn ($item) => $item * 10);

    expect($result)->toBeTrue();
    expect($value)->toBe([50]);
});

test('whereMoneyParam', function (): void {
    DB::table(Table::MIGRATIONS)->delete();

    DB::table(Table::MIGRATIONS)->insert([
        'track' => 'money-100',
        'migration' => 'test-money-1',
        'batch' => 100,
    ]);

    DB::table(Table::MIGRATIONS)->insert([
        'track' => 'money-200',
        'migration' => 'test-money-2',
        'batch' => 200,
    ]);

    DB::table(Table::MIGRATIONS)->insert([
        'track' => 'money-300',
        'migration' => 'test-money-3',
        'batch' => 300,
    ]);

    // 1.00 USD = 100 minor units
    $query = DB::table(Table::MIGRATIONS)
        ->where('migration', 'like', 'test-money-%')
        ->whereMoneyParam('batch', 'USD', '1.00');

    expect($query->pluck('track')->all())->toBe(['money-100']);

    // > 1.00 USD
    $query = DB::table(Table::MIGRATIONS)
        ->where('migration', 'like', 'test-money-%')
        ->whereMoneyParam('batch', 'USD', '> 1.00');

    expect($query->pluck('track')->all())->toBe(['money-200', 'money-300']);
});

test('prepareDateForDb with DateTime', function (): void {
    $date = new DateTime('2024-06-15 14:30:00', new DateTimeZone('America/New_York'));

    $result = Query::prepareDateForDb($date);

    // Should be converted to UTC
    expect($result)->toBe('2024-06-15 18:30:00');
});

test('prepareDateForDb with null returns null', function (): void {
    expect(Query::prepareDateForDb(null))->toBeNull();
});

test('prepareDateForDb with invalid value returns null', function (): void {
    expect(Query::prepareDateForDb('not-a-date'))->toBeNull();
});

test('prepareValueForDb passes through scalar values', function (mixed $value, mixed $expected): void {
    expect(Query::prepareValueForDb($value))->toBe($expected);
})->with([
    'string' => ['hello', 'hello'],
    'integer' => [42, 42],
    'float' => [3.14, 3.14],
    'boolean true' => [true, true],
    'boolean false' => [false, false],
    'null' => [null, null],
]);

test('prepareValueForDb converts DateTime to UTC string', function (): void {
    $date = new DateTime('2024-06-15 14:30:00', new DateTimeZone('America/New_York'));

    expect(Query::prepareValueForDb($date))->toBe('2024-06-15 18:30:00');
});

test('prepareValueForDb converts ISO-8601 string to UTC date string', function (): void {
    $iso = '2024-06-15T14:30:00-04:00';

    expect(Query::prepareValueForDb($iso))->toBe('2024-06-15 18:30:00');
});

test('prepareValueForDb leaves Expression instances alone', function (): void {
    $expression = DB::raw('NOW()');

    expect(Query::prepareValueForDb($expression))->toBe($expression);
});

test('prepareValueForDb JSON-encodes arrays for non-JSON columns', function (): void {
    $value = ['foo' => 'bar', 'baz' => 1];

    $result = Query::prepareValueForDb($value);

    expect($result)->toBe('{"foo":"bar","baz":1}');
});

test('prepareValueForDb returns array for JSON column type', function (): void {
    $value = ['foo' => 'bar', 'baz' => 1];

    $result = Query::prepareValueForDb($value, Query::TYPE_JSON);

    expect($result)->toBe(['foo' => 'bar', 'baz' => 1]);
});

test('prepareValueForDb casts bool to int for numeric column types', function (): void {
    expect(Query::prepareValueForDb(true, Query::TYPE_INTEGER))->toBe(1);
    expect(Query::prepareValueForDb(false, Query::TYPE_INTEGER))->toBe(0);
    expect(Query::prepareValueForDb(true, Query::TYPE_SMALLINT))->toBe(1);
});

test('prepareValueForDb does not cast bool for non-numeric columns', function (): void {
    expect(Query::prepareValueForDb(true))->toBeTrue();
    expect(Query::prepareValueForDb(true, Query::TYPE_BOOLEAN))->toBeTrue();
});

test('prepareValuesForDb processes an array of mixed values', function (): void {
    $values = [
        'name' => 'test',
        'count' => 42,
        'date' => new DateTime('2024-01-01 00:00:00', new DateTimeZone('UTC')),
        'data' => ['nested' => true],
    ];

    $result = Query::prepareValuesForDb($values);

    expect($result)->toBe([
        'name' => 'test',
        'count' => 42,
        'date' => '2024-01-01 00:00:00',
        'data' => '{"nested":true}',
    ]);
});

test('prepareValuesForDb with empty array returns empty array', function (): void {
    expect(Query::prepareValuesForDb([]))->toBe([]);
});
