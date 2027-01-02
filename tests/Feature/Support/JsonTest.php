<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Support\Json;
use Illuminate\Support\Facades\File;

test('encode', function (string $expected, mixed $data): void {
    expect(Json::encode($data))->toBe($expected);
})->with([
    ['{"test":"test"}', ['test' => 'test']],
    ['{"test":"€"}', ['test' => '€']],
]);

test('decode', function (mixed $expected, mixed $str, bool $asArray): void {
    expect(Json::decode($str, $asArray))->toEqualCanonicalizing($expected);
})->with([
    'object as array' => [['test' => 'test'], '{"test":"test"}', true],
    'object as object' => [(object) ['test' => 'test'], '{"test":"test"}', false],
    'array' => [['test'], '["test"]', true],
    'string' => ['test', '"test"', true],
    'integer' => [42, '42', true],
    'boolean' => [true, 'true', true],
    'JSON null' => [null, 'null', true],
    'empty string' => [null, '', true],
    'null' => [null, null, true],
]);

test('decode rejects invalid values', function (mixed $value): void {
    expect(fn () => Json::decode($value))
        ->toThrow(InvalidArgumentException::class, 'Invalid JSON data.');
})->with([
    'malformed JSON' => ['{"test":"test"'],
    'non-string value' => [[]],
]);

test('decodeIfJson', function (mixed $expected, string $str): void {
    expect(Json::decodeIfJson($str))->toBe($expected);
})->with(function (): array {
    $basicArray = [
        'WHAT DO WE WANT' => 'JSON',
        'WHEN DO WE WANT IT' => 'NOW',
    ];

    return [
        ['{"test":"test"', '{"test":"test"'],
        [$basicArray, json_encode($basicArray)],
        [null, ''],
    ];
});

test('decodeFromFile', function (): void {
    File::put(Aliases::get('@runtime/test.json'), '{"test":"test"}');

    expect(Json::decodeFromFile('@runtime/test.json'))->toEqualCanonicalizing(['test' => 'test']);

    File::delete(Aliases::get('@runtime/test.json'));
});

test('detectIndent', function (string $expected, string $json): void {
    expect(Json::detectIndent($json))->toBe($expected);
})->with([
    [' ', "{\n \"foo\": true\n}"],
    ["\t", "{\n\t\"foo\": true\n}"],
    ['  ', '{}'],
]);
