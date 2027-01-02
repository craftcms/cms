<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\Gate;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    Edition::set(Edition::Pro);
});

describe('Safe attribute validation', function (): void {
    test('placeInStructure is a safe attribute', function (bool $value): void {
        $entry = EntryModel::factory()->createElement();
        $entry->placeInStructure = $value;

        $entry->validate(['placeInStructure']);

        expect($entry->errors()->has('placeInStructure'))->toBeFalse();
    })->with([
        'true' => [true],
        'false' => [false],
    ]);
});

describe('Required field validation', function (): void {
    test('sectionId is required when fieldId is not set', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->sectionId = null;
        $entry->fieldId = null;

        $entry->validate(['sectionId']);

        expect($entry->errors()->has('sectionId'))->toBeTrue();
    });

    test('sectionId is not required when fieldId is set', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->sectionId = null;
        $entry->fieldId = 1;

        $entry->validate(['sectionId']);

        expect($entry->errors()->has('sectionId'))->toBeFalse();
    });

    test('fieldId and sectionId cannot both be set', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->fieldId = 1;

        $entry->validate(['fieldId']);

        expect($entry->errors()->has('fieldId'))->toBeTrue();
        expect($entry->errors()->first('fieldId'))->toContain('sectionId');
        expect($entry->errors()->first('fieldId'))->toContain('fieldId');
    });

    test('custom fields are only validated when listed by name', function (): void {
        $field = Field::factory()->create(['handle' => 'requiredSummary', 'type' => PlainText::class]);
        $entryType = EntryType::factory()->withField($field, required: true)->create();
        Fields::refreshFields();
        EntryTypes::refreshEntryTypes();
        $entry = EntryModel::factory()->forEntryType($entryType)->createElement(['title' => 'Summary pending']);
        $entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);

        expect($entry->validate(['title']))->toBeTrue()
            ->and($entry->validate(['field:requiredSummary']))->toBeFalse()
            ->and($entry->errors()->has('requiredSummary'))->toBeTrue();
    });

    test('typeId is required and cannot be empty', function (): void {
        $entry = EntryModel::factory()->createElement();

        $entry->validate(['typeId']);

        expect($entry->errors()->has('typeId'))->toBeFalse();
    });
});

describe('Entry type validation', function (): void {
    test('typeId must be in available entry types', function (): void {
        $entry = EntryModel::factory()->createElement();

        $entry->validate(['typeId']);

        expect($entry->errors()->has('typeId'))->toBeFalse();
    });

    test('typeId rejects entry type not in section', function (): void {
        $entry = EntryModel::factory()->createElement();
        $otherEntryType = EntryType::factory()->create();

        $entry->typeId = $otherEntryType->id;
        $entry->validate(['typeId']);

        expect($entry->errors()->has('typeId'))->toBeTrue();
    });
});

describe('DateTime validation', function (): void {
    test('date fields accept valid values', function (string $field, mixed $value): void {
        $entry = EntryModel::factory()->createElement();
        $entry->{$field} = $value;

        $entry->validate([$field]);

        expect($entry->errors()->has($field))->toBeFalse();
    })->with([
        'postDate accepts null' => ['postDate', null],
        'expiryDate accepts null' => ['expiryDate', null],
    ]);
});

describe('Date comparison validation', function (): void {
    test('date comparison validation on SCENARIO_LIVE', function (
        ?DateTime $postDate,
        ?DateTime $expiryDate,
        bool $expectError
    ): void {
        $entry = EntryModel::factory()->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $entry->postDate = $postDate;
        $entry->expiryDate = $expiryDate;

        $entry->validate(['postDate']);

        expect($entry->errors()->has('postDate'))->toBe($expectError);
    })->with([
        'postDate after expiryDate is invalid' => [new DateTime('2025-01-01'), new DateTime('2024-01-01'), true],
        'postDate before expiryDate is valid' => [new DateTime('2024-01-01'), new DateTime('2025-01-01'), false],
        'only postDate set is valid' => [new DateTime('2025-01-01'), null, false],
        'only expiryDate set is valid' => [null, new DateTime('2025-01-01'), false],
    ]);

    test('date comparison does not apply on default scenario', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->postDate = new DateTime('2025-01-01');
        $entry->expiryDate = new DateTime('2024-01-01');

        $entry->validate(['postDate']);

        expect($entry->errors()->has('postDate'))->toBeFalse();
    });
});

describe('Author required validation', function (): void {
    test('authorIds requirement varies by section type and scenario', function (
        SectionType $sectionType,
        bool $isLiveScenario,
        int $maxAuthors,
        bool $expectError
    ): void {
        $entryType = EntryType::factory()->create();
        $section = Section::factory()
            ->withEntryTypes($entryType)
            ->create([
                'type' => $sectionType,
                'minAuthors' => $maxAuthors,
                'maxAuthors' => $maxAuthors,
            ]);

        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();

        if ($isLiveScenario) {
            $entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        }

        $entry->setAuthorIds([]);
        $entry->validate(['authorIds']);

        expect($entry->errors()->has('authorIds'))->toBe($expectError);
    })->with([
        'Channel with SCENARIO_LIVE requires authors' => [SectionType::Channel, true, 1, true],
        'Structure with SCENARIO_LIVE requires authors' => [SectionType::Structure, true, 1, true],
        'Single sections do not require authors' => [SectionType::Single, true, 1, false],
        'Channel with maxAuthors 0 does not require authors' => [SectionType::Channel, true, 0, false],
        'Channel on default scenario does not require authors' => [SectionType::Channel, false, 1, false],
    ]);
});

describe('Author max count validation', function (): void {
    test('authorIds validates author count against maxAuthors', function (
        int $maxAuthors,
        int $authorCount,
        bool $expectError,
        ?string $errorContains = null
    ): void {
        $entryType = EntryType::factory()->create();
        $section = Section::factory()
            ->withEntryTypes($entryType)
            ->create([
                'type' => SectionType::Channel,
                'maxAuthors' => $maxAuthors,
            ]);

        $users = [];
        for ($i = 0; $i < $authorCount; $i++) {
            $users[] = User::factory()->create(['admin' => true]);
        }

        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();
        $entry->setAuthorIds(array_map(fn ($u) => $u->id, $users));

        $entry->validate(['authorIds']);

        expect($entry->errors()->has('authorIds'))->toBe($expectError);

        if ($errorContains !== null) {
            expect($entry->errors()->first('authorIds'))->toContain($errorContains);
        }
    })->with([
        'rejects more authors than maxAuthors allows (singular)' => [1, 2, true, 'Only one author'],
        'accepts authors within maxAuthors limit' => [2, 2, false],
        'error message uses plural for multiple allowed authors' => [3, 5, true, 'authors are'],
    ]);
});

describe('Author permission validation', function (): void {
    test('author must have viewEntries permission for the section', function (): void {
        $entryType = EntryType::factory()->create();
        $section = Section::factory()
            ->withEntryTypes($entryType)
            ->create([
                'type' => SectionType::Channel,
                'maxAuthors' => 1,
            ]);

        $initialAuthor = User::factory()->create(['admin' => true]);
        $user = User::factory()->create(['admin' => false]);

        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();
        $entry->setAuthorIds([$initialAuthor->id]);
        Elements::saveElement($entry);

        $entry->setAuthorIds([$user->id]);

        expect($entry->validate(['authorIds']))->toBeFalse();

        expect($entry->errors()->has('authorIds'))->toBeTrue();
        expect($entry->errors()->first('authorIds'))->toContain('permission');
    });

    test('author with viewEntries permission is valid', function (): void {
        $entryType = EntryType::factory()->create();
        $section = Section::factory()
            ->withEntryTypes($entryType)
            ->create([
                'type' => SectionType::Channel,
                'maxAuthors' => 1,
            ]);

        $initialAuthor = User::factory()->create(['admin' => true]);
        $user = User::factory()->create(['admin' => false]);

        Gate::before(function ($authUser, string $ability) use ($user, $section): ?true {
            if ($authUser->id === $user->id && $ability === "viewEntries:{$section->uid}") {
                return true;
            }

            return null;
        });

        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();
        $entry->setAuthorIds([$initialAuthor->id]);
        Elements::saveElement($entry);

        $entry->setAuthorIds([$user->id]);

        $entry->validate(['authorIds']);

        expect($entry->errors()->has('authorIds'))->toBeFalse();
    });

    test('admin user can be author without explicit permission', function (): void {
        $entryType = EntryType::factory()->create();
        $section = Section::factory()
            ->withEntryTypes($entryType)
            ->create([
                'type' => SectionType::Channel,
                'maxAuthors' => 1,
            ]);

        $initialAuthor = User::factory()->create(['admin' => true]);
        $adminUser = User::factory()->create(['admin' => true]);

        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();
        $entry->setAuthorIds([$initialAuthor->id]);
        Elements::saveElement($entry);

        $entry->setAuthorIds([$adminUser->id]);

        $entry->validate(['authorIds']);

        expect($entry->errors()->has('authorIds'))->toBeFalse();
    });
});

describe('Scenario-specific validation', function (): void {
    test('SCENARIO_LIVE validates date comparison', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $entry->postDate = new DateTime('2025-01-01');
        $entry->expiryDate = new DateTime('2024-01-01');

        $entry->validate(['postDate']);

        expect($entry->errors()->has('postDate'))->toBeTrue();
    });

    test('default scenario skips date comparison validation', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->postDate = new DateTime('2025-01-01');
        $entry->expiryDate = new DateTime('2024-01-01');

        $entry->validate(['postDate']);

        expect($entry->errors()->has('postDate'))->toBeFalse();
    });

    test('SCENARIO_LIVE validates author requirement', function (): void {
        $entryType = EntryType::factory()->create();
        $section = Section::factory()
            ->withEntryTypes($entryType)
            ->create([
                'type' => SectionType::Channel,
                'maxAuthors' => 1,
            ]);

        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $entry->setAuthorIds([]);

        $entry->validate(['authorIds']);

        expect($entry->errors()->has('authorIds'))->toBeTrue();
    });

    test('default scenario skips author requirement validation', function (): void {
        $entryType = EntryType::factory()->create();
        $section = Section::factory()
            ->withEntryTypes($entryType)
            ->create([
                'type' => SectionType::Channel,
                'maxAuthors' => 1,
            ]);

        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();
        $entry->setAuthorIds([]);

        $entry->validate(['authorIds']);

        expect($entry->errors()->has('authorIds'))->toBeFalse();
    });
});

describe('Title validation', function (): void {
    test('a required title is only validated when its tab is shown to the user', function (bool $admin, bool $expected): void {
        $entryType = EntryType::factory()
            ->withFieldLayout(FieldLayout::factory()->withContentTab([new EntryTitleField(['required' => true])]))
            ->create();
        EntryTypes::refreshEntryTypes();

        $condition = UserElement::createCondition();
        $condition->addConditionRule(new AdminConditionRule(['value' => true]));
        $fieldLayout = EntryTypes::getEntryTypeById($entryType->id)->getFieldLayout();
        $fieldLayout->getTabs()[0]->setUserCondition($condition);

        actingAs(User::factory()->createElement(['admin' => $admin]));

        $entry = EntryModel::factory()->forEntryType($entryType)->createElement();
        $entry->title = '';

        expect($entry->validate(['title']))->toBe($expected);
    })->with([
        'admin' => [true, false],
        'non-admin' => [false, true],
    ]);
});

describe('Edge cases', function (): void {
    test('multiple validation errors can be collected', function (): void {
        $entry = EntryModel::factory()->createElement();
        $entry->sectionId = null;
        $entry->fieldId = null;

        $entry->validate(['sectionId']);

        expect($entry->errors()->has('sectionId'))->toBeTrue();
    });

    test('factory creates valid entry by default', function (): void {
        $entry = EntryModel::factory()->createElement();

        $entry->validate();

        expect($entry->errors()->isEmpty())->toBeTrue();
    });
});
