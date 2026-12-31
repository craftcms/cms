<?php

declare(strict_types=1);

use craft\helpers\Db;
use CraftCms\Yii2Adapter\Tests\TestCase;

uses(TestCase::class);

test('parseParam matches escaped values', function(string $value): void {
    $param = Db::escapeParam($value);

    expect(Db::parseParam('foo', $param))->toBe(['foo' => $value])
        ->and(Db::parseParam('foo', [$param, 'bar']))->toBe(['foo' => [$value, 'bar']])
        ->and(Db::parseParam('foo', ['or', 'bar', $param]))->toBe(['foo' => ['bar', $value]])
        ->and(Db::parseParam('foo', ['not', $param]))->toBe(['not', ['foo' => $value]])
        ->and(Db::parseParam('foo', "!=$param"))->toBe(['!=', 'foo', $value])
        ->and(Db::parseParam('foo', "$param*"))->toBe(['like', 'foo', "$value%", false]);
})->with([
    ['or'],
    ['AND'],
    ['Not'],
    ['Or Jazz'],
    ['and then'],
    ['Oregon'],
    ['nothing'],
    ['this or that'],
]);

test('parseParam treats unescaped logical operators as operators', function(?array $expected, string|array $value): void {
    expect(Db::parseParam('foo', $value))->toBe($expected);
})->with([
    [null, 'or'],
    [null, 'not'],
    [['foo' => ['a', 'b']], 'or a, b'],
    [['not', ['foo' => ['a', 'b']]], 'not a, b'],
    [['foo' => '\or-jazz'], '\or-jazz'],
]);
