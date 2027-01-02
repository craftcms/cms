<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->basePath = storage_path('runtime/env-show-'.uniqid());
    $this->envPath = "$this->basePath/.env";
    $this->originalEnvironmentPath = app()->environmentPath();

    File::ensureDirectoryExists($this->basePath);
    File::put($this->envPath, 'EXISTING=1'.PHP_EOL);
    app()->useEnvironmentPath($this->basePath);
});

afterEach(function (): void {
    unset($_SERVER['CRAFT_TEST_FIXTURE']);
    app()->useEnvironmentPath($this->originalEnvironmentPath);
    File::deleteDirectory($this->basePath);
});

it('sets a variable when the name contains an assignment', function (): void {
    $this->artisan('craft:env:show', ['name' => 'CRAFT_TEST_FIXTURE=a=b', '--no-interaction' => true])
        ->assertExitCode(0);

    expect(Dotenv::parse(File::get($this->envPath)))->toBe([
        'EXISTING' => '1',
        'CRAFT_TEST_FIXTURE' => 'a=b',
    ]);
});

it('shows a variable without writing the environment file', function (): void {
    $_SERVER['CRAFT_TEST_FIXTURE'] = 'shown';

    $this->artisan('craft:env:show', ['name' => 'CRAFT_TEST_FIXTURE', '--no-interaction' => true])
        ->expectsOutputToContain("'shown'")
        ->assertExitCode(0);

    expect(File::get($this->envPath))->toBe('EXISTING=1'.PHP_EOL);
});
