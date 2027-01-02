<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Checkboxes;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\MultiSelect;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

class TestActiveQueryField extends PlainText
{
    public static ?ElementQuery $activeQueryDuringModify = null;

    public static bool $throw = false;

    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        self::$activeQueryDuringModify = ElementQuery::$activeQuery;

        if (self::$throw) {
            throw new RuntimeException('Active query failure.');
        }

        parent::modifyQuery($query, $instances, $value, $elementQuery);
    }

    public static function reset(): void
    {
        self::$activeQueryDuringModify = null;
        self::$throw = false;
    }
}

beforeEach(function (): void {
    TestActiveQueryField::reset();
    ElementQuery::$activeQuery = null;
});

afterEach(function (): void {
    TestActiveQueryField::reset();
    ElementQuery::$activeQuery = null;
});

it('can query custom fields', function (): void {
    actingAs(User::findOne());

    $field = Field::factory()->create([
        'handle' => 'textField',
        'type' => PlainText::class,
    ]);

    EntryModel::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->create();

    /** @var Entry $entry */
    $entry = entryQuery()->first();
    $entry->title = 'Test entry';
    $entry->setFieldValue('textField', 'Foo');

    Elements::saveElement($entry);

    expect(entryQuery()->textField('Foo')->count())->toBe(1);
    expect(entryQuery()->textField('Fo*')->count())->toBe(1);
    expect(entryQuery()->textField([
        'value' => 'fo*',
        'caseInsensitive' => true,
    ])->count())->toBe(1);
    expect(entryQuery()->textField([
        'value' => 'FO*',
        'caseInsensitive' => true,
    ])->count())->toBe(1);
    expect(entryQuery()->textField([
        'value' => 'not *OO',
        'caseInsensitive' => true,
    ])->count())->toBe(0);

    // SQLite's LIKE operator is case-insensitive for ASCII by default and does not
    // support case-sensitive wildcard matching without custom functions or GLOB.
    if (DB::getDriverName() !== 'sqlite') {
        expect(entryQuery()->textField([
            'value' => 'fo*',
            'caseInsensitive' => false,
        ])->count())->toBe(0);
    }

    expect(entryQuery()->textField('bar')->count())->toBe(0);

    $query = entryQuery()->textField('Foo');
    expect($query->getCountForPagination())->toBe(1)
        ->and($query->all())->toHaveCount(1)
        ->and($query->clone()->textField('bar')->all())->toBeEmpty()
        ->and($query->clone()->withCustomFields(false)->toRawSql())->toBe(entryQuery()->withCustomFields(false)->textField('Foo')->toRawSql());
});

it('only stores explicitly supplied custom field criteria', function (): void {
    $queriedField = Field::factory()->create([
        'handle' => 'queriedField',
        'type' => PlainText::class,
    ]);
    Field::factory()->create([
        'handle' => 'unusedField',
        'type' => PlainText::class,
    ]);

    EntryModel::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($queriedField))
        ->create();

    $query = entryQuery()->queriedField('Foo');
    $queryWithExplicitNull = entryQuery()
        ->queriedField('Foo')
        ->unusedField(null);
    $querySql = $query->toSql();
    $queryBindings = $query->getBindings();
    $clone = clone $query;
    $roundTrippedCriteria = $query->getCriteria()
        |> (fn (array $criteria) => array_intersect_key($criteria, array_flip(['queriedField', 'unusedField'])))
        |> serialize(...)
        |> unserialize(...);

    expect($query->getCriteria())
        ->toHaveKey('queriedField', 'Foo')
        ->not->toHaveKey('unusedField')
        ->and($queryWithExplicitNull->getCriteria())
        ->toHaveKey('unusedField', null)
        ->and($clone->getCriteria())
        ->toHaveKey('queriedField', 'Foo')
        ->not->toHaveKey('unusedField')
        ->and($roundTrippedCriteria)
        ->toHaveKey('queriedField', 'Foo')
        ->not->toHaveKey('unusedField')
        ->and(entryQuery()->unusedField('Foo')->count())
        ->toBe(0)
        ->and($querySql)
        ->toBe($queryWithExplicitNull->toSql())
        ->and($queryBindings)
        ->toEqual($queryWithExplicitNull->getBindings());
});

it('returns custom field criteria for handles that match query properties', function (string $handle): void {
    $field = Field::factory()->create([
        'handle' => $handle,
        'type' => PlainText::class,
    ]);

    EntryModel::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->create();

    $query = entryQuery();
    $query->{$handle} = 'Foo';

    expect($query->getCriteria())
        ->toHaveKey($handle, 'Foo')
        ->and(entryQuery()->where('elements.id', 1)->getCriteria())
        ->not->toHaveKey($handle);
})->with(['where', 'table', 'columns']);

it('includes entries whose multi-option field is still empty in not one of queries', function (): void {
    actingAs(User::findOne());

    $field = Field::factory()->create([
        'handle' => 'checkboxField',
        'type' => Checkboxes::class,
        'settings' => [
            'options' => [
                ['label' => 'Option A', 'value' => 'a'],
                ['label' => 'Option B', 'value' => 'b'],
            ],
        ],
    ]);

    $fieldLayout = FieldLayout::factory()->forField($field)->create();

    $neverModifiedEntry = EntryModel::factory()
        ->withFieldLayout($fieldLayout)
        ->createElement(['title' => 'Never modified']);

    $clearedEntry = EntryModel::factory()
        ->withFieldLayout($fieldLayout)
        ->createElement(['title' => 'Cleared']);
    $clearedEntry->setFieldValue('checkboxField', []);
    Elements::saveElement($clearedEntry);

    $otherOptionEntry = EntryModel::factory()
        ->withFieldLayout($fieldLayout)
        ->createElement(['title' => 'Other option']);
    $otherOptionEntry->setFieldValue('checkboxField', ['b']);
    Elements::saveElement($otherOptionEntry);

    $excludedEntry = EntryModel::factory()
        ->withFieldLayout($fieldLayout)
        ->createElement(['title' => 'Excluded option']);
    $excludedEntry->setFieldValue('checkboxField', ['a']);
    Elements::saveElement($excludedEntry);

    $resultIds = entryQuery()
        ->checkboxField(['not', 'a'])
        ->ids();

    expect($resultIds)
        ->toContain($neverModifiedEntry->id, $clearedEntry->id, $otherOptionEntry->id)
        ->not->toContain($excludedEntry->id);
});

it('matches option values that are also logical operators', function (string $fieldType): void {
    actingAs(User::findOne());

    $options = ['x', 'or', 'and', 'not'];
    $field = Field::factory()->create([
        'handle' => 'optionsField',
        'type' => $fieldType,
        'settings' => [
            'options' => array_map(fn (string $option): array => ['label' => $option, 'value' => $option], $options),
        ],
    ]);
    $fieldLayout = FieldLayout::factory()->forField($field)->create();

    $ids = [];
    foreach ($options as $option) {
        $entry = EntryModel::factory()->withFieldLayout($fieldLayout)->createElement();
        $entry->setFieldValue('optionsField', $fieldType === Dropdown::class ? $option : [$option]);
        Elements::saveElement($entry);
        $ids[] = $entry->id;
    }

    foreach ([['or'], ['and'], ['not'], ['or', 'x'], ['x', 'or'], ['not', 'and']] as $values) {
        $param = array_map(Query::escapeParam(...), $values);
        $expected = array_values(array_filter($ids, fn (int $id, int $i) => in_array($options[$i], $values, true), ARRAY_FILTER_USE_BOTH));

        expect(entryQuery()->id($ids)->optionsField($param)->orderBy('elements.id')->ids())
            ->toBe($expected, 'in ['.implode(', ', $values).']')
            ->and(entryQuery()->id($ids)->optionsField(['not', ...$param])->orderBy('elements.id')->ids())
            ->toBe(array_values(array_diff($ids, $expected)), 'not in ['.implode(', ', $values).']');
    }
})->with([
    'checkboxes' => [Checkboxes::class],
    'dropdown' => [Dropdown::class],
    'multi-select' => [MultiSelect::class],
]);

it('matches multi-option values across field layouts when some entries store a single value', function (string $fieldType): void {
    actingAs(User::findOne());

    $field = Field::factory()->create([
        'handle' => 'optionsField',
        'type' => $fieldType,
        'settings' => [
            'options' => [
                ['label' => 'Option A', 'value' => 'a'],
                ['label' => 'Option B', 'value' => 'b'],
            ],
        ],
    ]);
    $fieldLayouts = [
        FieldLayout::factory()->forField($field)->create(),
        FieldLayout::factory()->forField($field)->create(),
    ];

    $createEntry = function (FieldLayout $fieldLayout, array|string $value): int {
        $entry = EntryModel::factory()->withFieldLayout($fieldLayout)->createElement();

        if (is_array($value)) {
            $entry->setFieldValue('optionsField', $value);
            Elements::saveElement($entry);

            return $entry->id;
        }

        // Saving the entry would normalize the value to a list, so write it directly
        $uid = $entry->getFieldLayout()->getFieldByHandle('optionsField')->layoutElement->uid;
        $content = DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->value('content');
        DB::table(Table::ELEMENTS_SITES)
            ->where('elementId', $entry->id)
            ->update(['content' => Json::encode([...Json::decode($content ?? '{}'), $uid => $value])]);

        return $entry->id;
    };

    $ids = [
        $createEntry($fieldLayouts[0], ['a']),
        $createEntry($fieldLayouts[1], ['a', 'b']),
        $createEntry($fieldLayouts[1], ['b']),
        $createEntry($fieldLayouts[0], 'a'),
        $createEntry($fieldLayouts[1], 'b'),
    ];

    expect(entryQuery()->id($ids)->optionsField('a')->orderBy('elements.id')->ids())
        ->toBe([$ids[0], $ids[1], $ids[3]])
        ->and(entryQuery()->id($ids)->optionsField(['not', 'a'])->orderBy('elements.id')->ids())
        ->toBe([$ids[2], $ids[4]]);
})->with([
    'checkboxes' => [Checkboxes::class],
    'multi-select' => [MultiSelect::class],
]);

it('exposes the active query while applying custom field query params', function (): void {
    $field = Field::factory()->create([
        'handle' => 'activeQueryField',
        'type' => TestActiveQueryField::class,
    ]);

    EntryModel::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->create();

    $query = entryQuery()->activeQueryField('Foo');

    expect(ElementQuery::$activeQuery)->toBeNull();

    $query->count();

    expect(TestActiveQueryField::$activeQueryDuringModify)->toBeInstanceOf($query::class)
        ->and(TestActiveQueryField::$activeQueryDuringModify->getCriteria()['activeQueryField'])->toBe('Foo')
        ->and(ElementQuery::$activeQuery)->toBeNull();
});

it('clears the active query when custom field query modification fails', function (): void {
    $field = Field::factory()->create([
        'handle' => 'activeQueryField',
        'type' => TestActiveQueryField::class,
    ]);

    EntryModel::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->create();

    TestActiveQueryField::$throw = true;

    $query = entryQuery()->activeQueryField('Foo');

    expect(fn () => $query->count())->toThrow(RuntimeException::class, 'Active query failure.');

    expect(TestActiveQueryField::$activeQueryDuringModify)->toBeInstanceOf($query::class)
        ->and(TestActiveQueryField::$activeQueryDuringModify->getCriteria()['activeQueryField'])->toBe('Foo')
        ->and(ElementQuery::$activeQuery)->toBeNull();
});
