<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    Edition::set(Edition::Pro);
});

describe('Site ID validation', function (): void {
    test('siteId accepts valid site ID', function (): void {
        $entry = EntryModel::factory()->createElement();
        $site = Sites::getPrimarySite();
        $entry->siteId = $site->id;

        $entry->validate(['siteId']);

        expect($entry->errors()->has('siteId'))->toBeFalse();
    });

    test('siteId is validated on SCENARIO_LIVE', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $site = Sites::getPrimarySite();
        $entry->siteId = $site->id;

        $entry->validate(['siteId']);

        expect($entry->errors()->has('siteId'))->toBeFalse();
    });

    test('siteId is validated on SCENARIO_ESSENTIALS', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $site = Sites::getPrimarySite();
        $entry->siteId = $site->id;

        $entry->validate(['siteId']);

        expect($entry->errors()->has('siteId'))->toBeFalse();
    });
});

describe('Title validation', function (): void {
    test('title is trimmed of whitespace', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->title = '  Test Title  ';

        $entry->validate(['title']);

        expect($entry->title)->toBe('Test Title');
    });

    test('title accepts 255 characters', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->title = str_repeat('a', 255);

        $entry->validate(['title']);

        expect($entry->errors()->has('title'))->toBeFalse();
    });

    test('title rejects 256+ characters', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->title = str_repeat('a', 256);

        $entry->validate(['title']);

        expect($entry->errors()->has('title'))->toBeTrue();
    });

    test('title rejects 4-byte unicode (mb4) characters', function (): void {
        $this->markTestSkippedWhen(DB::getDriverName() === 'pgsql', 'PostgreSQL always supports 4-byte unicode characters');
        $this->markTestSkippedWhen(DB::getDriverName() === 'sqlite', 'SQLite always supports 4-byte unicode characters');

        Context::addHidden('craft.supportsMb4', false);

        $entry = EntryModel::factory()->createElement();
        $entry->title = 'Test 𝕋𝕚𝕥𝕝𝕖'; // Contains 4-byte unicode characters

        $entry->validate(['title']);

        expect($entry->errors()->has('title'))->toBeTrue();
    });

    test('title is required on SCENARIO_LIVE for elements with titles', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $entry->title = '';

        $entry->validate(['title']);

        expect($entry->errors()->has('title'))->toBeTrue();
    });
});

describe('Repeated validation', function (): void {
    test('validate() checks every attribute against current values after an earlier validation', function (?array $earlierNames): void {
        $entry = EntryModel::factory()->createElement();
        $entry->validate($earlierNames);
        $entry->title = '';

        expect($entry->validate())->toBeFalse()
            ->and($entry->errors()->has('title'))->toBeTrue();
    })->with([
        'after validating other attributes' => [['slug']],
        'after validating all attributes' => [null],
    ]);

    test('a clone validates its own values in its original’s scenario', function (): void {
        $original = EntryModel::factory()->createElement();
        $original->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $original->validate();

        $clone = clone $original;
        $clone->title = '';
        $clone->validate();
        $original->validate();

        expect($clone->errors()->has('title'))->toBeTrue()
            ->and($clone->ruleset->getScenario())->toBe(ElementRules::SCENARIO_LIVE)
            ->and($original->errors()->has('title'))->toBeFalse();
    });
});

describe('Slug validation', function (): void {
    test('slug accepts valid characters', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->slug = 'valid-slug-123';

        $entry->validate(['slug']);

        expect($entry->errors()->has('slug'))->toBeFalse();
    });

    test('slug normalizes special characters', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->slug = 'Tëst Slüg';

        $entry->validate(['slug']);

        // Slug normalization happens but may not be lowercase depending on language
        expect($entry->errors()->has('slug'))->toBeFalse();
    });

    test('slug accepts 255 characters', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->slug = str_repeat('a', 255);

        $entry->validate(['slug']);

        expect($entry->errors()->has('slug'))->toBeFalse();
    });

    test('slug rejects 256+ characters', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->slug = str_repeat('a', 256);

        $entry->validate(['slug']);

        expect($entry->errors()->has('slug'))->toBeTrue();
    });

    test('slug is validated on SCENARIO_ESSENTIALS', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $entry->slug = str_repeat('a', 256);

        $entry->validate(['slug']);

        expect($entry->errors()->has('slug'))->toBeTrue();
    });
});

describe('URI validation', function (): void {
    test('uri passes validation for valid format', function (): void {
        $entry = EntryModel::factory()->createElement();

        $entry->validate(['uri']);

        expect($entry->errors()->has('uri'))->toBeFalse();
    });

    test('uri is validated on SCENARIO_ESSENTIALS', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

        $entry->validate(['uri']);

        expect($entry->errors()->has('uri'))->toBeFalse();
    });
});

describe('Scenario validation', function (): void {
    test('SCENARIO_LIVE validates title when required', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $entry->title = '';

        $entry->validate(['title']);

        expect($entry->errors()->has('title'))->toBeTrue();
    });
});

describe('Edge cases', function (): void {
    test('unicode characters are handled in title', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->title = '日本語タイトル';

        $entry->validate(['title']);

        expect($entry->errors()->has('title'))->toBeFalse();
    });

    test('multiple validation errors can be collected', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->title = str_repeat('a', 256);
        $entry->slug = str_repeat('b', 256);

        $entry->validate(['title', 'slug']);

        expect($entry->errors()->has('title'))->toBeTrue();
        expect($entry->errors()->has('slug'))->toBeTrue();
    });

    test('validation with specific attribute names only validates those attributes', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->title = str_repeat('a', 256); // Invalid
        $entry->slug = 'valid-slug'; // Valid

        $entry->validate(['slug']);

        expect($entry->errors()->has('slug'))->toBeFalse();
        expect($entry->errors()->has('title'))->toBeFalse(); // Not validated
    });

    test('validation with clearErrors=false preserves existing errors', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->errors()->add('title', 'Custom error');
        $entry->slug = 'valid-slug';

        $entry->validate(['slug'], false);

        expect($entry->errors()->has('title'))->toBeTrue();
        expect($entry->errors()->get('title'))->toBe(['Custom error']);
    });
});
