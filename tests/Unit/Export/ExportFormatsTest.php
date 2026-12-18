<?php

declare(strict_types=1);

use CraftCms\Cms\Export\Formats\Csv;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Formats\Json;
use CraftCms\Cms\Export\Formats\Xlsx;
use CraftCms\Cms\Export\Formats\Xml;
use CraftCms\Cms\Export\Formats\Yaml;
use CraftCms\Cms\Support\File;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Yaml\Yaml as SymfonyYaml;

function writeExport(string $format, iterable $rows, array $headers = [], array $settings = []): string
{
    $stream = fopen('php://memory', 'w+b');
    $format::write($rows, $headers, $stream, $settings);
    rewind($stream);

    return stream_get_contents($stream);
}

function generatedRows(array $rows): Generator
{
    yield from $rows;
}

it('writes csv cells by header key and guards cells a spreadsheet would read as formulas', function () {
    $csv = writeExport(Csv::class, generatedRows([
        ['title' => '=SUM(A1:A2)', 'price' => '-5', 'tags' => ['news', 'sport'], 'meta' => ['a' => 1], 'extra' => 'dropped'],
        ['title' => "Line\nbreak, \"quoted\"", 'price' => null, 'tags' => [], 'meta' => null],
    ]), ['title' => 'Title', 'price' => 'Price', 'tags' => 'Tags', 'meta' => 'Meta'], ['delimiter' => 'semicolon', 'listSeparator' => '|']);

    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $csv);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, separator: ';', escape: '')) !== false) {
        $rows[] = $row;
    }

    expect($rows)->toBe([
        ['Title', 'Price', 'Tags', 'Meta'],
        ["\t=SUM(A1:A2)", '-5', 'news|sport', '{"a":1}'],
        ["Line\nbreak, \"quoted\"", '', '', ''],
    ]);
});

it('writes csv lists as json when no list separator is set', function () {
    expect(writeExport(Csv::class, [['tags' => ['a', 'b']]], ['tags' => 'Tags']))
        ->toBe("Tags\n\"[\"\"a\"\",\"\"b\"\"]\"\n");
});

it('writes json, xml and yaml rows that parse back to the same data', function () {
    $rows = [
        ['id' => 1, 'title' => 'Fish & <chips>', 'tags' => ['a', 'b'], 'empty' => [], 'none' => null, 'nested' => ['type' => 'text', 'fields' => ['body' => 'Hi']]],
        ['id' => 2, 'title' => 'Ünïcödé', 'tags' => ['c'], 'empty' => [], 'none' => null, 'nested' => null],
    ];

    $json = json_decode(writeExport(Json::class, generatedRows($rows)), true, flags: JSON_THROW_ON_ERROR);
    $yaml = SymfonyYaml::parse(writeExport(Yaml::class, generatedRows($rows)));
    $xml = simplexml_load_string(writeExport(Xml::class, generatedRows($rows), settings: ['rootTag' => 'entries']));

    expect($json)->toBe($rows)
        ->and($yaml)->toBe($rows)
        ->and($xml->getName())->toBe('entries')
        ->and($xml->item)->toHaveCount(2)
        ->and((string) $xml->item[0]->title)->toBe('Fish & <chips>')
        ->and(array_map(strval(...), iterator_to_array($xml->item[0]->tags, false)))->toBe(['a', 'b'])
        ->and((string) $xml->item[0]->nested->fields->body)->toBe('Hi')
        ->and((string) $xml->item[1]->title)->toBe('Ünïcödé');
});

it('writes an empty list when there are no rows', function (string $format, mixed $expected) {
    $output = writeExport($format, [], ['id' => 'ID']);

    expect($format === Json::class ? json_decode($output, true) : SymfonyYaml::parse($output))->toBe($expected);
})->with([
    'json' => [Json::class, []],
    'yaml' => [Yaml::class, []],
]);

it('names xml elements that keys can’t name by their key', function () {
    $xml = simplexml_load_string(writeExport(Xml::class, [['1st value' => 'x']], settings: ['rootTag' => 'entries']));

    expect((string) $xml->item[0]->item['key'])->toBe('1st value')
        ->and((string) $xml->item[0]->item)->toBe('x');
});

it('writes xlsx rows under a header row', function () {
    $path = tempnam(sys_get_temp_dir(), 'xlsx-test');
    file_put_contents($path, writeExport(Xlsx::class, generatedRows([
        ['title' => 'First', 'tags' => ['a', 'b']],
        ['title' => '=1+1', 'tags' => []],
    ]), ['title' => 'Title', 'tags' => 'Tags']));

    try {
        $rows = IOFactory::load($path)->getActiveSheet()->toArray();
    } finally {
        File::delete($path);
    }

    expect($rows)->toBe([
        ['Title', 'Tags'],
        ['First', '["a","b"]'],
        ["\t=1+1", '[]'],
    ]);
});

it('writes xlsx workbooks with more rows than web responses may hold', function () {
    $path = tempnam(sys_get_temp_dir(), 'xlsx-test');
    $rows = (function () {
        for ($i = 1; $i <= Xlsx::ROW_LIMIT + 1; $i++) {
            yield ['id' => $i];
        }
    })();
    file_put_contents($path, writeExport(Xlsx::class, $rows, ['id' => 'ID']));

    try {
        $sheet = IOFactory::load($path)->getActiveSheet();
    } finally {
        File::delete($path);
    }

    expect($sheet->getHighestDataRow())->toBe(Xlsx::ROW_LIMIT + 2)
        ->and($sheet->getCell('A'.(Xlsx::ROW_LIMIT + 2))->getValue())->toBe(Xlsx::ROW_LIMIT + 1);
});

it('registers formats by extension and lets plugins replace them', function () {
    $formats = new ExportFormats;
    $ods = new class extends Csv
    {
        public static function extension(): string
        {
            return 'ods';
        }
    };
    $formats->register($ods::class);
    $formats->remove(Yaml::class);

    expect($formats->extensions())->toBe(['csv', 'xlsx', 'json', 'xml', 'craft.json', 'ods'])
        ->and($formats->get('ODS'))->toBe($ods::class)
        ->and($formats->get('yaml'))->toBeNull();
});
