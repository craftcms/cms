<?php

declare(strict_types=1);

use craft\helpers\App;
use craft\web\Application;
use craft\web\AssetManager;
use craft\web\Response;
use CraftCms\Cms\Database\Table;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Support\Facades\DB;

uses(DatabaseTestCase::class);

beforeEach(function (): void {
    $this->originalState = Craft::$app->state;
    DB::table(Table::RESOURCEPATHS)->delete();

    $this->createAssetManager = fn (array $config = []): AssetManager => Craft::createObject($config + [
        'basePath' => storage_path('runtime/asset-manager-test'),
    ] + App::assetManagerConfig());

    // Publishes the given paths within a single request
    $this->publish = function (array $paths, array $config = []): void {
        $assetManager = ($this->createAssetManager)($config);
        foreach ($paths as $path) {
            $assetManager->getPublishedUrl($path);
        }
        Craft::$app->trigger(Application::EVENT_AFTER_REQUEST);
    };

    $this->storedPaths = fn (): array => DB::table(Table::RESOURCEPATHS)->pluck('path', 'hash')->all();

    $this->recordStatements = function (callable $callback): array {
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            if (str_contains($query->sql, 'resourcepaths')) {
                $statements[] = strtolower($query->sql);
            }
        });
        $callback();

        return [
            'selects' => array_values(array_filter($statements, fn ($sql): bool => str_starts_with($sql, 'select'))),
            'writes' => array_values(array_filter($statements, fn ($sql): bool => str_starts_with($sql, 'insert'))),
        ];
    };
});

afterEach(function (): void {
    Craft::$app->state = $this->originalState;
});

it('stores source paths with one query and writes nothing once they are stored', function (): void {
    $statements = ($this->recordStatements)(fn () => ($this->publish)(['@app/base', '@app/db', '@app/helpers', '@app/base']));

    expect($statements['selects'])->toHaveCount(1)
        ->and($statements['writes'])->toHaveCount(3)
        ->and(array_values(($this->storedPaths)()))->toEqualCanonicalizing(['@app/base', '@app/db', '@app/helpers']);

    $statements = ($this->recordStatements)(fn () => ($this->publish)(['@app/base', '@app/db', '@app/helpers']));

    expect($statements['selects'])->toHaveCount(1)
        ->and($statements['writes'])->toBe([]);
});

it('restores deleted and outdated source paths', function (): void {
    ($this->publish)(['@app/base', '@app/db']);
    $expected = ($this->storedPaths)();
    expect($expected)->toHaveCount(2);

    DB::table(Table::RESOURCEPATHS)->where('hash', (string)array_search('@app/base', $expected, true))->delete();
    DB::table(Table::RESOURCEPATHS)->where('hash', (string)array_search('@app/db', $expected, true))->update(['path' => '@app/outdated']);

    ($this->publish)(['@app/base', '@app/db']);

    expect(($this->storedPaths)())->toEqualCanonicalizing($expected);
});

it('stores source paths published while and after preparing the response', function (): void {
    $assetManager = ($this->createAssetManager)();
    $response = new Response();
    Craft::$app->state = Application::STATE_SENDING_RESPONSE;

    foreach (['@app/base', '@app/db', '@app/helpers'] as $path) {
        $assetManager->getPublishedUrl($path);
    }
    expect(($this->storedPaths)())->toBe([]);

    $statements = ($this->recordStatements)(fn () => $response->trigger(Response::EVENT_AFTER_PREPARE));

    expect($statements['selects'])->toHaveCount(1)
        ->and(($this->storedPaths)())->toHaveCount(3);

    $assetManager->getPublishedUrl('@app/web');
    expect(($this->storedPaths)())->toHaveCount(3);

    $response->trigger(Response::EVENT_AFTER_SEND);
    expect(($this->storedPaths)())->toHaveCount(4);
});

it('stores source paths with a hash callback', function (string $hash): void {
    $config = ['hashCallback' => fn (string $path): string => $hash];

    ($this->publish)(['@app/base'], $config);
    expect(($this->storedPaths)())->toBe([$hash => '@app/base']);

    $statements = ($this->recordStatements)(fn () => ($this->publish)(['@app/base'], $config));
    expect($statements['writes'])->toBe([]);
})->with([
    'custom',
    // PHP turns these into integers when they’re used as array keys
    '12345678',
]);

it('does not store source paths when disabled', function (): void {
    ($this->publish)(['@app/base'], ['cacheSourcePaths' => false]);

    expect(($this->storedPaths)())->toBe([]);
});
