<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Conditions\TitleConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use Illuminate\Support\Facades\DB;

function createTitleRule(string $operator, string $value = ''): TitleConditionRule
{
    $condition = new ElementCondition(Entry::class);
    $rule = $condition->createConditionRule(TitleConditionRule::class);
    $rule->operator = $operator;
    $rule->value = $value;

    return $rule;
}

function createTitleConditionWithRule(string $operator, string $value = ''): ElementCondition
{
    $condition = new ElementCondition(Entry::class);
    $condition->forQuery = true;
    $rule = $condition->createConditionRule(TitleConditionRule::class);
    $rule->operator = $operator;
    $rule->value = $value;
    $condition->addConditionRule($rule);

    return $condition;
}

function createEntryWithTitle(?string $title): Entry
{
    $model = EntryModel::factory()->create();

    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $model->id)
        ->update(['title' => $title]);

    return Entry::find()->id($model->id)->one();
}

describe('matchElement', function (): void {
    it('evaluates the condition rule against the element', function (string $operator, string $ruleValue, ?string $title, bool $expected): void {
        $rule = createTitleRule($operator, $ruleValue);
        $element = createEntryWithTitle($title);

        expect($rule->matchElement($element))->toBe($expected);
    })->with([
        'eq: matches exact title' => ['=', 'Hello', 'Hello', true],
        'eq: does not match when title differs' => ['=', 'Hello', 'Goodbye', false],
        'eq: is case-sensitive' => ['=', 'hello', 'Hello', false],
        'bw: matches when title begins with value' => ['bw', 'Hello', 'Hello World', true],
        'bw: does not match when title does not begin with value' => ['bw', 'World', 'Hello World', false],
        'bw: is case-insensitive' => ['bw', 'hello', 'Hello World', true],
        'ew: matches when title ends with value' => ['ew', 'World', 'Hello World', true],
        'ew: does not match when title does not end with value' => ['ew', 'Hello', 'Hello World', false],
        'ew: is case-insensitive' => ['ew', 'world', 'Hello World', true],
        'contains: matches when title contains value' => ['**', 'lo Wo', 'Hello World', true],
        'contains: does not match when title does not contain value' => ['**', 'Foo', 'Hello World', false],
        'contains: is case-insensitive' => ['**', 'lo wo', 'Hello World', true],
        'not contains: matches when title does not contain value' => ['!**', 'Foo', 'Hello World', true],
        'not contains: does not match when title contains value' => ['!**', 'lo Wo', 'Hello World', false],
        'not contains: is case-insensitive' => ['!**', 'lo wo', 'Hello World', false],
        'not contains: does not match when title is null' => ['!**', 'Foo', null, false],
        'not contains: does not match when title contains value with a comma' => ['!**', 'Hello, W', 'Hello, World', false],
        'not bw: matches when title ends with value' => ['!bw', 'World', 'Hello World', true],
        'not bw: matches when title contains value' => ['!bw', 'lo Wo', 'Hello World', true],
        'not bw: does not match when title begins with value' => ['!bw', 'Hello', 'Hello World', false],
        'not bw: is case-insensitive' => ['!bw', 'hello', 'Hello World', false],
        'not bw: does not match when title is null' => ['!bw', 'Foo', null, false],
        'not bw: does not match when title begins with value with a comma' => ['!bw', 'Hello, W', 'Hello, World', false],
        'not ew: matches when title begins with value' => ['!ew', 'Hello', 'Hello World', true],
        'not ew: matches when title contains value' => ['!ew', 'lo Wo', 'Hello World', true],
        'not ew: does not match when title ends with value' => ['!ew', 'World', 'Hello World', false],
        'not ew: is case-insensitive' => ['!ew', 'world', 'Hello World', false],
        'not ew: does not match when title is null' => ['!ew', 'Foo', null, false],
        'not ew: does not match when title ends with value with a comma' => ['!ew', 'o, World', 'Hello, World', false],
        'empty: matches when title is empty string' => ['empty', '', '', true],
        'empty: matches when title is null' => ['empty', '', null, true],
        'empty: does not match when title has a value' => ['empty', '', 'Hello', false],
        'notempty: matches when title has a value' => ['notempty', '', 'Hello', true],
        'notempty: does not match when title is empty string' => ['notempty', '', '', false],
        'notempty: does not match when title is null' => ['notempty', '', null, false],
        'passthrough: matches any title when rule value is empty string' => ['=', '', 'Anything', true],
        'passthrough: matches empty title when rule value is empty string' => ['bw', '', '', true],
    ]);
});

describe('modifyQuery', function (): void {
    describe('OPERATOR_EQ (=)', function (): void {
        it('returns only entries with matching title', function (): void {
            createEntryWithTitle('Hello');
            createEntryWithTitle('Goodbye');

            $condition = createTitleConditionWithRule('=', 'Hello');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(1);
            expect($query->one()->title)->toBe('Hello');
        });

        it('returns no entries when none match', function (): void {
            createEntryWithTitle('Hello');

            $condition = createTitleConditionWithRule('=', 'Nonexistent');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(0);
        });
    });

    describe('OPERATOR_BEGINS_WITH (bw)', function (): void {
        it('returns entries whose title begins with value', function (): void {
            createEntryWithTitle('Hello World');
            createEntryWithTitle('Hey There');
            createEntryWithTitle('Goodbye');

            $condition = createTitleConditionWithRule('bw', 'He');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(2);
        });
    });

    describe('OPERATOR_ENDS_WITH (ew)', function (): void {
        it('returns entries whose title ends with value', function (): void {
            createEntryWithTitle('Hello World');
            createEntryWithTitle('Brave New World');
            createEntryWithTitle('Goodbye');

            $condition = createTitleConditionWithRule('ew', 'World');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(2);
        });
    });

    describe('OPERATOR_CONTAINS (**)', function (): void {
        it('returns entries whose title contains value', function (): void {
            createEntryWithTitle('Hello World');
            createEntryWithTitle('World Hello');
            createEntryWithTitle('Goodbye');

            $condition = createTitleConditionWithRule('**', 'World');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(2);
        });

        it('returns no entries when none contain value', function (): void {
            createEntryWithTitle('Hello');

            $condition = createTitleConditionWithRule('**', 'xyz');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(0);
        });
    });

    describe('OPERATOR_NOT_CONTAINS (!**)', function (): void {
        it('returns entries whose title does not contain value', function (): void {
            createEntryWithTitle('Hello, World');
            createEntryWithTitle('hello, there');
            createEntryWithTitle('Hello there');
            createEntryWithTitle('Goodbye');

            $condition = createTitleConditionWithRule('!**', 'HELLO, ');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(2);
            expect(array_map(fn (Entry $entry) => $entry->title, $query->all()))->not->toContain('Hello, World', 'hello, there');
        });
    });

    describe('OPERATOR_NOT_BEGINS_WITH (!bw)', function (): void {
        it('returns entries whose title does not begin with value', function (): void {
            createEntryWithTitle('Hello, World');
            createEntryWithTitle('hello, there');
            createEntryWithTitle('Say hello, there');
            createEntryWithTitle('Goodbye');
            createEntryWithTitle(null);

            $condition = createTitleConditionWithRule('!bw', 'HELLO, ');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect(array_map(fn (Entry $entry) => $entry->title, $query->all()))
                ->toEqualCanonicalizing(['Say hello, there', 'Goodbye']);
        });
    });

    describe('OPERATOR_NOT_ENDS_WITH (!ew)', function (): void {
        it('returns entries whose title does not end with value', function (): void {
            createEntryWithTitle('Hello, World');
            createEntryWithTitle('Goodbye, world');
            createEntryWithTitle('Goodbye, world!');
            createEntryWithTitle('World');
            createEntryWithTitle(null);

            $condition = createTitleConditionWithRule('!ew', ', WORLD');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect(array_map(fn (Entry $entry) => $entry->title, $query->all()))
                ->toEqualCanonicalizing(['Goodbye, world!', 'World']);
        });
    });

    describe('OPERATOR_EMPTY (empty)', function (): void {
        it('returns entries with null title', function (): void {
            createEntryWithTitle(null);
            createEntryWithTitle('Hello');

            $condition = createTitleConditionWithRule('empty');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(1);
            expect($query->one()->title)->toBeNull();
        });
    });

    describe('OPERATOR_NOT_EMPTY (notempty)', function (): void {
        it('returns entries with non-null title', function (): void {
            createEntryWithTitle('Hello');
            createEntryWithTitle(null);

            $condition = createTitleConditionWithRule('notempty');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(1);
            expect($query->one()->title)->toBe('Hello');
        });
    });

    describe('empty value passthrough', function (): void {
        it('does not filter when rule value is empty string', function (): void {
            createEntryWithTitle('Hello');
            createEntryWithTitle('World');

            $condition = createTitleConditionWithRule('=', '');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(2);
        });
    });

    describe('unknown operator', function (): void {
        it('ignores the rule', function (): void {
            createEntryWithTitle('Hello');
            createEntryWithTitle('Goodbye');

            $condition = createTitleConditionWithRule('*=', 'Hello');
            $query = Entry::find();
            $condition->modifyQuery($query);

            expect($query->count())->toBe(2);
        });
    });
});
