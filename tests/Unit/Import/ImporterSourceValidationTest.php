<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Import\DataTypes\DataTypes;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Tests\Support\Import\TestDataType;
use CraftCms\Cms\Tests\Support\Import\TestImporter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->originalRoot = Aliases::get('@root');
    $this->packageRoot = dirname(__DIR__, 3);
    Aliases::set('@root', $this->packageRoot);

    $this->importer = new TestImporter;

    $this->importer::$resolvedIps = ['93.184.216.34'];
    $this->importer::$lookups = 0;

    $this->sourceError = fn (?string $value): ?string => $this->importer::sourceError($value);
});

afterEach(function () {
    Aliases::set('@root', $this->originalRoot);
});

it('accepts a valid local file', function (string $file) {
    expect(($this->sourceError)($file))->toBeNull()
        ->and($this->importer::sourceError($file, resolveHost: false))->toBeNull();
})->with([
    'tests/Fixtures/Import/entries.csv',
    'tests/Fixtures/Import/entries-plain-text.json',
    'tests/Fixtures/Import/entries.xml',
    'tests/Fixtures/Import/entries.txt',
    'tests/Fixtures/Import/entries.tsv',
    '@root/tests/Fixtures/Import/entries.csv',
]);

it('rejects an invalid local file', function (?string $file, string $message) {
    expect(($this->sourceError)($file))->toContain($message)
        ->and($this->importer::sourceError($file, resolveHost: false))->not->toBeNull();
})->with([
    'empty' => [null, 'Source must be provided.'],
    'absolute path' => ['/etc/passwd', 'File paths must be relative to the project root or start with an alias.'],
    'missing file' => ['tests/Fixtures/Import/missing.csv', 'File “missing.csv” does not exist.'],
    'directory' => ['tests/Fixtures/Import', 'does not exist.'],
    'dotfile' => ['tests/Fixtures/Import/.hidden.csv', 'Access to this file (.hidden.csv) is not permitted.'],
    'unsupported type' => ['tests/Fixtures/Import/unsupported.md', 'Only files of these types are allowed'],
    'contents not matching the extension' => ['tests/Fixtures/Import/json-content.csv', 'don’t match its type (csv).'],
    'stream wrapper' => ['data:text/plain,a', 'Access to this file (data:text/plain,a) is not permitted.'],
]);

it('rejects a path that traverses into a restricted directory', function () {
    expect(($this->sourceError)('../../../../../../../../../../etc/passwd'))->toContain('is not permitted.')
        ->and($this->importer::sourceError('../../../../../../../../../../etc/passwd', resolveHost: false))->not->toBeNull();
})->skipOnWindows();

it('rejects a URL with a scheme other than http or https', function (string $url) {
    expect(($this->sourceError)($url))->toBe("URL “{$url}” is not permitted.")
        ->and($this->importer::sourceError($url, resolveHost: false))->not->toBeNull();
})->with([
    'file:///etc/passwd',
    'php://filter/resource=/etc/passwd',
    'glob://*.csv',
]);

it('rejects a disallowed hostname without resolving it', function (string $url) {
    expect(($this->sourceError)($url))->toBe("URL “{$url}” is not permitted.")
        ->and($this->importer::$lookups)->toBe(0);
})->with([
    'https://169.254.169.254/data.json',
    'http://metadata.google.internal/data.json',
]);

it('accepts a URL that resolves to a public IP', function () {
    expect(($this->sourceError)('https://example.com/data.json'))->toBeNull()
        ->and($this->importer::$lookups)->toBe(1);
});

it('accepts a URL regardless of its extension', function (string $url) {
    expect(($this->sourceError)($url))->toBeNull()
        ->and($this->importer::sourceError($url, resolveHost: false))->toBeNull();
})->with([
    'https://example.com/data.json?token=x',
    'https://example.com/api/entries',
    'https://example.com/export.php?format=json',
]);

it('rejects a URL that resolves to a disallowed IP', function (array $ips) {
    $this->importer::$resolvedIps = $ips;

    expect(($this->sourceError)('https://example.com/data.json'))->toBe('URL “https://example.com/data.json” is not permitted.');
})->with([
    'loopback' => [['127.0.0.1']],
    'cloud metadata' => [['169.254.169.254']],
    'unresolvable' => [[]],
]);

it('checks a URL without resolving it when asked to', function () {
    $this->importer::$resolvedIps = ['127.0.0.1'];

    expect($this->importer::sourceError('https://example.com/data.json', resolveHost: false))->toBeNull()
        ->and($this->importer::$lookups)->toBe(0)
        ->and(($this->sourceError)('https://example.com/data.json'))->not->toBeNull();
});

it('rejects an unknown alias', function () {
    expect(($this->sourceError)('@nope/data.csv'))->toBe('The alias in “@nope/data.csv” isn’t defined.')
        ->and($this->importer::sourceError('@nope/data.csv', resolveHost: false))->not->toBeNull();
});

it('skips resolving a URL’s hostname when the rules ask it to', function () {
    $this->importer::$resolvedIps = ['127.0.0.1'];

    expect(Validator::make(['source' => 'https://example.com/data.json'], ['source' => TestImporter::getRules(resolveHost: false)['source']])->passes())->toBeTrue()
        ->and($this->importer::$lookups)->toBe(0)
        ->and(Validator::make(['source' => 'https://example.com/data.json'], ['source' => TestImporter::getRules()['source']])->passes())->toBeFalse();
});

it('resolves relative paths against @root and leaves URLs and aliases as they are', function () {
    expect(BaseImporter::resolvedSourcePath('tests/Fixtures/Import/entries.csv'))->toBe("{$this->packageRoot}/tests/Fixtures/Import/entries.csv")
        ->and(BaseImporter::resolvedSourcePath('@root/data.csv'))->toBe("{$this->packageRoot}/data.csv")
        ->and(BaseImporter::resolvedSourcePath('https://example.com/data.json'))->toBe('https://example.com/data.json')
        ->and(BaseImporter::resolvedSourcePath(null))->toBeNull();
});

it('stores the source as given and leaves checking it to validate()', function () {
    expect($this->importer->source('https://example.com/data.json')->source)->toBe('https://example.com/data.json')
        ->and($this->importer->source('tests/Fixtures/Import/missing.csv')->source)->toBe('tests/Fixtures/Import/missing.csv')
        ->and(fn () => $this->importer->validate())->toThrow(ValidationException::class, 'does not exist.');
});

it('requires a data type for a file whose contents match more than one claiming its extension', function () {
    app(DataTypes::class)->register(TestDataType::class);

    $sourceError = fn (string $source, ?string $dataType = null) => Validator::make(
        ['source' => $source, 'settings' => ['dataType' => $dataType]],
        ['source' => TestImporter::getRules(resolveHost: false)['source']],
    )->errors()->first('source');

    expect($sourceError('tests/Fixtures/Import/lines.txt'))->toBe('The file could be read as CSV, Lines. Choose which data type to read it as.')
        ->and($sourceError('tests/Fixtures/Import/lines.txt', TestDataType::class))->toBe('')
        ->and($sourceError('tests/Fixtures/Import/entries.txt'))->toBe('')
        ->and($sourceError('tests/Fixtures/Import/entries.txt', TestDataType::class))->toBe('The file can’t be read as Lines.');
});

it('validates the settings of the data type a source is definitely read as', function () {
    app(DataTypes::class)->register(TestDataType::class);

    $errors = fn (string $source, ?string $dataType, array $dataTypeSettings) => Validator::make(
        ['source' => $source, 'settings' => ['dataType' => $dataType, 'dataTypeSettings' => $dataTypeSettings]],
        ['settings.dataTypeSettings' => TestImporter::getSettingsRules()['settings.dataTypeSettings']],
    )->errors()->toArray();

    expect($errors('tests/Fixtures/Import/entries.csv', null, ['delimiter' => 'colon']))
        ->toBe(['settings.dataTypeSettings.delimiter' => ['The selected delimiter is invalid.']])
        // made for another data type, so ignored
        ->and($errors('tests/Fixtures/Import/entries.csv', null, ['type' => TestDataType::class, 'delimiter' => 'colon']))->toBe([])
        // the data type is still to be chosen
        ->and($errors('tests/Fixtures/Import/lines.txt', null, ['delimiter' => 'colon']))->toBe([])
        ->and($errors('tests/Fixtures/Import/lines.txt', TestDataType::class, ['column' => str_repeat('x', 21)]))
        ->toBe(['settings.dataTypeSettings.column' => ['The column field must not be greater than 20 characters.']]);
});
