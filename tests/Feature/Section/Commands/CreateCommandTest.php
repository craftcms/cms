<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Tests\TestClasses\Route\ConfiguredEntryController;
use Illuminate\Database\UniqueConstraintViolationException;

it('uses supplied entry types without creation prompts', function (array $handles, array $expected): void {
    EntryType::factory()->create(['name' => 'Article', 'handle' => 'article']);
    EntryType::factory()->create(['name' => 'Page', 'handle' => 'page']);

    $this->artisan('craft:sections:create', [
        '--entryTypes' => $handles,
        '--uriFormat' => 'news/{slug}',
        '--template' => 'news/_entry',
    ])
        ->expectsQuestion('Section name', 'News')
        ->expectsQuestion('Section handle', 'news')
        ->expectsQuestion('Section type', 'channel')
        ->expectsConfirmation('Enable entry versioning for the section?', 'yes')
        ->assertSuccessful();

    $section = Sections::getSectionByHandle('news');
    expect(array_column($section->getEntryTypes(), 'handle'))->toBe($expected)
        ->and(EntryType::count())->toBe(2);

    foreach ($section->getSiteSettings() as $settings) {
        expect($settings->hasUrls)->toBeTrue()
            ->and($settings->uriFormat)->toBe('news/{slug}')
            ->and($settings->template)->toBe('news/_entry');
    }
})->with([
    'single' => [['article'], ['article']],
    'repeated options' => [['page', 'article'], ['page', 'article']],
    'comma separated' => [['page,article'], ['page', 'article']],
]);

it('routes entry URLs to a controller action', function (): void {
    EntryType::factory()->create(['name' => 'Article', 'handle' => 'article']);

    $this->artisan('craft:sections:create', [
        '--entryTypes' => ['article'],
        '--uriFormat' => 'news/{slug}',
        '--route' => ConfiguredEntryController::class.'::show',
    ])
        ->expectsQuestion('Section name', 'News')
        ->expectsQuestion('Section handle', 'news')
        ->expectsQuestion('Section type', 'channel')
        ->expectsConfirmation('Enable entry versioning for the section?', 'yes')
        ->assertSuccessful();

    foreach (Sections::getSectionByHandle('news')->getSiteSettings() as $settings) {
        expect($settings->route)->toBe(ConfiguredEntryController::class.'@show')
            ->and($settings->template)->toBeNull();
    }
});

it('resolves an interactive entry type before saving the section', function (bool $existing, bool $save): void {
    EntryType::factory()->create(['name' => 'Article', 'handle' => 'article']);
    if (! $save) {
        $this->partialMock(EntryTypes::class)
            ->shouldReceive('saveEntryType')->once()->andReturnFalse();
    }

    $command = $this->artisan('craft:sections:create')
        ->expectsQuestion('Section name', 'News')
        ->expectsQuestion('Section handle', 'news')
        ->expectsQuestion('Section type', 'channel')
        ->expectsConfirmation('Enable entry versioning for the section?', 'yes')
        ->expectsConfirmation('Have you already created an entry type for this section?', $existing ? 'yes' : 'no');

    if ($existing) {
        $command->expectsQuestion('Which entry type should be used?', 'article');
    } else {
        $command->expectsQuestion('Entry type name', 'Story')->expectsQuestion('Entry type handle', 'story');
    }

    if (! $save) {
        expect(fn () => $command->run())->toThrow(RuntimeException::class, 'Unable to save entry type: story');
        expect(Sections::getSectionByHandle('news'))->toBeNull();
    } else {
        $command->assertSuccessful()->run();
        expect(array_column(Sections::getSectionByHandle('news')->getEntryTypes(), 'handle'))
            ->toBe([$existing ? 'article' : 'story']);
    }
})->with([[true, true], [false, true], [false, false]]);

it('disables versioning only when --noVersioning is passed', function (string $option, bool $expected): void {
    EntryType::factory()->create(['handle' => 'article']);

    $exitCode = $this->withoutMockingConsoleOutput()->artisan(
        "craft:sections:create --name=News --handle=news --type=channel --entryTypes=article $option --no-interaction",
    );

    expect($exitCode)->toBe(0)
        ->and(Sections::getSectionByHandle('news')->enableVersioning)->toBe($expected);
})->with([
    'with the flag' => ['--noVersioning', false],
    'without the flag' => ['', true],
]);

it('rejects invalid entry type handles before creating a section', function (): void {
    $this->artisan('craft:sections:create', ['--entryTypes' => ['missing']])
        ->expectsOutputToContain('Invalid entry type handle: missing')
        ->assertFailed();

    expect(Sections::getAllSections())->toBeEmpty()
        ->and(EntryType::count())->toBe(0);
});

it('preserves rejection of duplicate entry type assignments', function (): void {
    EntryType::factory()->create(['handle' => 'article']);

    expect(fn () => $this->artisan('craft:sections:create', [
        '--entryTypes' => ['article,article'], '--uriFormat' => 'news/{slug}',
    ])->expectsQuestion('Section name', 'News')
        ->expectsQuestion('Section handle', 'news')
        ->expectsQuestion('Section type', 'channel')
        ->expectsConfirmation('Enable entry versioning for the section?', 'yes')
        ->run())->toThrow(UniqueConstraintViolationException::class);
});

it('creates a section when the read-only project config confirmation is accepted', function (): void {
    EntryType::factory()->create(['handle' => 'article']);
    app(ProjectConfig::class)->readOnly = true;

    $this->artisan('craft:sections:create', ['--entryTypes' => ['article']])
        ->expectsConfirmation('Are you sure you want to run this command?', 'yes')
        ->expectsQuestion('Section name', 'News')
        ->expectsQuestion('Section handle', 'news')
        ->expectsQuestion('Section type', 'channel')
        ->expectsConfirmation('Enable entry versioning for the section?', 'yes')
        ->assertSuccessful();

    expect(Sections::getSectionByHandle('news'))->not->toBeNull();
    expect(app(ProjectConfig::class)->readOnly)->toBeTrue();
});

it('skips the read-only project config confirmation when --force is passed', function (): void {
    EntryType::factory()->create(['handle' => 'article']);
    app(ProjectConfig::class)->readOnly = true;

    $this->artisan('craft:sections:create', ['--entryTypes' => ['article'], '--force' => true])
        ->expectsQuestion('Section name', 'News')
        ->expectsQuestion('Section handle', 'news')
        ->expectsQuestion('Section type', 'channel')
        ->expectsConfirmation('Enable entry versioning for the section?', 'yes')
        ->assertSuccessful();

    expect(Sections::getSectionByHandle('news'))->not->toBeNull()
        ->and(app(ProjectConfig::class)->readOnly)->toBeTrue();
});

it('fails when the section can’t be saved', function (): void {
    EntryType::factory()->create(['handle' => 'article']);
    Sections::partialMock()->shouldReceive('saveSection')->once()->andReturnFalse();

    $this->artisan('craft:sections:create', ['--entryTypes' => ['article']])
        ->expectsQuestion('Section name', 'News')
        ->expectsQuestion('Section handle', 'news')
        ->expectsQuestion('Section type', 'channel')
        ->expectsConfirmation('Enable entry versioning for the section?', 'yes')
        ->assertFailed();
});

it('stops when the read-only project config confirmation is declined', function (): void {
    EntryType::factory()->create(['handle' => 'article']);
    app(ProjectConfig::class)->readOnly = true;

    $this->artisan('craft:sections:create', ['--entryTypes' => ['article']])
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed();

    expect(Sections::getAllSections())->toBeEmpty();
});
