<?php

declare(strict_types=1);

use CraftCms\Cms\Condition\Contracts\ConditionComponentInterface;
use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\DateCreatedConditionRule;
use CraftCms\Cms\Element\Conditions\DateUpdatedConditionRule;
use CraftCms\Cms\Element\Conditions\IdConditionRule;
use CraftCms\Cms\Element\Conditions\SlugConditionRule;
use CraftCms\Cms\Element\Conditions\StatusConditionRule;
use CraftCms\Cms\Element\Conditions\TitleConditionRule;
use CraftCms\Cms\Entry\Conditions\AuthorConditionRule;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Conditions\ExpiryDateConditionRule;
use CraftCms\Cms\Entry\Conditions\PostDateConditionRule;
use CraftCms\Cms\Entry\Conditions\SavableConditionRule;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Conditions\TypeConditionRule;
use CraftCms\Cms\Entry\Conditions\ViewableConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Shared\Enums\DateRangeType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());
});

describe('selectableConditionRules', function (): void {
    it('returns entry-specific condition rule types', function (): void {
        $condition = new EntryCondition(Entry::class);
        $selectableRules = $condition->getSelectableConditionRules();
        $ruleClasses = array_map(fn (ConditionRuleInterface $rule) => $rule::class, $selectableRules);

        expect($ruleClasses)
            ->toContain(AuthorConditionRule::class)
            ->toContain(ExpiryDateConditionRule::class)
            ->toContain(PostDateConditionRule::class)
            ->toContain(SavableConditionRule::class)
            ->toContain(SectionConditionRule::class)
            ->toContain(TypeConditionRule::class)
            ->toContain(ViewableConditionRule::class);
    });

    it('includes parent ElementCondition rules', function (): void {
        $condition = new EntryCondition(Entry::class);
        $selectableRules = $condition->getSelectableConditionRules();
        $ruleClasses = array_map(fn (ConditionRuleInterface $rule) => $rule::class, $selectableRules);

        expect($ruleClasses)
            ->toContain(TitleConditionRule::class)
            ->toContain(SlugConditionRule::class)
            ->toContain(IdConditionRule::class)
            ->toContain(DateCreatedConditionRule::class)
            ->toContain(DateUpdatedConditionRule::class)
            ->toContain(StatusConditionRule::class);
    });
});

describe('rule config', function (): void {
    it('rule getConfig includes class key', function (): void {
        $condition = new EntryCondition(Entry::class);

        $rule = $condition->createConditionRule(SectionConditionRule::class);
        $rule->operator = 'notempty';

        $config = $rule->getConfig();

        expect($config)
            ->toHaveKey('class', SectionConditionRule::class);
    });

    it('rule config preserves operator and values', function (): void {
        $section = Section::factory()->create(['type' => SectionType::Channel]);
        Sections::refreshSections();

        $condition = new EntryCondition(Entry::class);
        $rule = $condition->createConditionRule(SectionConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$section->uid];

        $config = $rule->getConfig();

        expect($config)
            ->toHaveKey('operator', 'in')
            ->toHaveKey('values', [$section->uid]);
    });
});

describe('config round-trip', function (): void {
    it('preserves rules when recreating via setConditionRules', function (): void {
        $condition = new EntryCondition(Entry::class);

        $sectionRule = $condition->createConditionRule(SectionConditionRule::class);
        $sectionRule->operator = 'notempty';
        $condition->addConditionRule($sectionRule);

        $postDateRule = $condition->createConditionRule(PostDateConditionRule::class);
        $postDateRule->rangeType = DateRangeType::Range->value;
        $postDateRule->startDate = '2025-01-01';
        $postDateRule->endDate = '2025-12-31';
        $condition->addConditionRule($postDateRule);

        $ruleConfigs = array_map(fn (ConditionComponentInterface $rule) => $rule->getConfig(), $condition->getConditionRules()->getRules());

        $restored = new EntryCondition(Entry::class);
        $restored->setConditionRules($ruleConfigs);

        $restoredRules = $restored->getConditionRules()->getRules();
        expect($restoredRules)->toHaveCount(2);

        expect($restoredRules[0])->toBeInstanceOf(SectionConditionRule::class);
        expect($restoredRules[0]->operator)->toBe('notempty');

        expect($restoredRules[1])->toBeInstanceOf(PostDateConditionRule::class);
        expect($restoredRules[1]->rangeType)->toBe(DateRangeType::Range->value);
        expect($restoredRules[1]->startDate)->not->toBeNull();
        expect($restoredRules[1]->endDate)->not->toBeNull();
    });
});

describe('modifyQuery', function (): void {
    it('filters by section rule with notempty operator', function (): void {
        $section = Section::factory()->create(['type' => SectionType::Channel]);
        Sections::refreshSections();

        EntryModel::factory()->forSection($section)->create();

        $condition = new EntryCondition(Entry::class);
        $condition->forQuery = true;
        $rule = $condition->createConditionRule(SectionConditionRule::class);
        $rule->operator = 'notempty';
        $condition->addConditionRule($rule);

        $query = Entry::find();
        $condition->modifyQuery($query);

        expect($query->count())->toBeGreaterThanOrEqual(1);
    });

    it('combines post date rule with section notempty rule', function (): void {
        $section = Section::factory()->create(['type' => SectionType::Channel]);
        Sections::refreshSections();

        EntryModel::factory()->forSection($section)->create([
            'postDate' => new DateTime('2025-06-15'),
        ]);
        EntryModel::factory()->forSection($section)->create([
            'postDate' => new DateTime('2025-01-15'),
        ]);

        $condition = new EntryCondition(Entry::class);
        $condition->forQuery = true;

        $sectionRule = $condition->createConditionRule(SectionConditionRule::class);
        $sectionRule->operator = 'notempty';
        $condition->addConditionRule($sectionRule);

        $postDateRule = $condition->createConditionRule(PostDateConditionRule::class);
        $postDateRule->rangeType = DateRangeType::Range->value;
        $postDateRule->startDate = '2025-06-01';
        $postDateRule->endDate = '2025-06-30';
        $condition->addConditionRule($postDateRule);

        $query = Entry::find()->status(null);
        $condition->modifyQuery($query);

        expect($query->count())->toBe(1);
    });
});

describe('matchElement', function (): void {
    it('returns true when all rules match', function (): void {
        $section = Section::factory()->create(['type' => SectionType::Channel]);
        Sections::refreshSections();

        $entry = EntryModel::factory()->forSection($section)->create([
            'postDate' => new DateTime('2025-06-15'),
        ]);

        $condition = new EntryCondition(Entry::class);

        $sectionRule = $condition->createConditionRule(SectionConditionRule::class);
        $sectionRule->operator = 'in';
        $sectionRule->values = [$section->uid];
        $condition->addConditionRule($sectionRule);

        $postDateRule = $condition->createConditionRule(PostDateConditionRule::class);
        $postDateRule->rangeType = DateRangeType::Range->value;
        $postDateRule->startDate = '2025-06-01';
        $postDateRule->endDate = '2025-06-30';
        $condition->addConditionRule($postDateRule);

        $element = Entry::find()->id($entry->id)->status(null)->one();

        expect($condition->matchElement($element))->toBeTrue();
    });

    it('returns false when any rule does not match (AND logic)', function (): void {
        $section1 = Section::factory()->create(['type' => SectionType::Channel]);
        $section2 = Section::factory()->create(['type' => SectionType::Channel]);
        Sections::refreshSections();

        $entry = EntryModel::factory()->forSection($section2)->create([
            'postDate' => new DateTime('2025-06-15'),
        ]);

        $condition = new EntryCondition(Entry::class);

        // Rule requires section1, but entry is in section2
        $sectionRule = $condition->createConditionRule(SectionConditionRule::class);
        $sectionRule->operator = 'in';
        $sectionRule->values = [$section1->uid];
        $condition->addConditionRule($sectionRule);

        $postDateRule = $condition->createConditionRule(PostDateConditionRule::class);
        $postDateRule->rangeType = DateRangeType::Range->value;
        $postDateRule->startDate = '2025-06-01';
        $postDateRule->endDate = '2025-06-30';
        $condition->addConditionRule($postDateRule);

        $element = Entry::find()->id($entry->id)->status(null)->one();

        expect($condition->matchElement($element))->toBeFalse();
    });

    it('matches with author rule combined with section rule', function (): void {
        $author = UserModel::factory()->create();
        $section = Section::factory()->create(['type' => SectionType::Channel]);
        Sections::refreshSections();

        $entry = EntryModel::factory()->forSection($section)->create();
        $element = Entry::find()->id($entry->id)->one();
        $element->setAuthorId($author->id);
        Elements::saveElement($element);

        $condition = new EntryCondition(Entry::class);

        $sectionRule = $condition->createConditionRule(SectionConditionRule::class);
        $sectionRule->operator = 'in';
        $sectionRule->values = [$section->uid];
        $condition->addConditionRule($sectionRule);

        $authorRule = $condition->createConditionRule(AuthorConditionRule::class);
        $authorRule->setElementIds([$author->id]);
        $condition->addConditionRule($authorRule);

        $element = Entry::find()->id($entry->id)->one();

        expect($condition->matchElement($element))->toBeTrue();
    });
});
