<?php

declare(strict_types=1);

use CraftCms\Cms\Condition\BaseCondition;
use CraftCms\Cms\Condition\BaseConditionGroup;
use CraftCms\Cms\Condition\BaseConditionRule;
use CraftCms\Cms\Condition\Contracts\ConditionGroupInterface;
use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Condition\Events\ConditionRulesResolving;
use CraftCms\Cms\Element\Conditions\DateCreatedConditionRule;
use CraftCms\Cms\Element\Conditions\DateUpdatedConditionRule;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Conditions\IdConditionRule;
use CraftCms\Cms\Element\Conditions\SlugConditionRule;
use CraftCms\Cms\Element\Conditions\TitleConditionRule;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Conditions\ExpiryDateConditionRule;
use CraftCms\Cms\Entry\Conditions\PostDateConditionRule;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Conditions\TypeConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Support\Facades\Event;

class ValidationTestConditionGroup extends BaseConditionGroup {}

class ValidationTestCondition extends BaseCondition
{
    /** @var list<string|array{class: string}> */
    public array $ruleTypes = [];

    public static function createGroup(): ConditionGroupInterface
    {
        return new ValidationTestConditionGroup;
    }

    protected function selectableConditionRules(): array
    {
        return $this->ruleTypes;
    }
}

abstract class ValidationTestConditionRule extends BaseConditionRule
{
    /** @var array<string, int> The number of rules created, by class */
    public static array $created = [];

    public ?string $key = null;

    public function __construct(object|array $config = [])
    {
        parent::__construct($config);
        self::$created[static::class] = (self::$created[static::class] ?? 0) + 1;
    }

    public function getLabel(): string
    {
        return static::class;
    }
}

class UsedValidationTestConditionRule extends ValidationTestConditionRule {}

class UnusedValidationTestConditionRule extends ValidationTestConditionRule {}

class ReplacementValidationTestConditionRule extends UsedValidationTestConditionRule {}

class UnselectableValidationTestConditionRule extends ValidationTestConditionRule
{
    public static function isSelectable(): bool
    {
        return false;
    }
}

class ProjectConfigUnsupportedValidationTestConditionRule extends ValidationTestConditionRule
{
    public static function supportsProjectConfig(): bool
    {
        return false;
    }
}

/**
 * @param  list<string|array{class: string}>  $ruleTypes
 * @param  list<array<string, mixed>>  $rules
 */
function validationTestCondition(array $ruleTypes, array $rules, bool $forProjectConfig = false): ValidationTestCondition
{
    return new ValidationTestCondition([
        'ruleTypes' => $ruleTypes,
        'forProjectConfig' => $forProjectConfig,
        'conditionRules' => $rules,
    ]);
}

describe('rule validation', function (): void {
    beforeEach(function (): void {
        ValidationTestConditionRule::$created = [];
    });

    it('only creates selectable rules of the same class to validate a rule', function (): void {
        $unusedTypes = array_map(
            fn (int $i): array => ['class' => UnusedValidationTestConditionRule::class, 'key' => "unused$i"],
            range(1, 100),
        );

        $condition = validationTestCondition([...$unusedTypes, UsedValidationTestConditionRule::class], [
            ['class' => UsedValidationTestConditionRule::class],
        ]);

        expect($condition->getConditionRules()->getRules())->toHaveCount(1)
            ->and(ValidationTestConditionRule::$created[UnusedValidationTestConditionRule::class] ?? 0)->toBe(0)
            // The condition builder still gets every selectable rule
            ->and($condition->getSelectableConditionRules())->toHaveCount(101);
    });

    it('rejects rules that aren’t selectable', function (array $ruleTypes, string $ruleClass, bool $forProjectConfig): void {
        validationTestCondition($ruleTypes, [['class' => $ruleClass]], $forProjectConfig);
    })->with([
        'not offered' => [[UsedValidationTestConditionRule::class], UnusedValidationTestConditionRule::class, false],
        'not selectable' => [[UnselectableValidationTestConditionRule::class], UnselectableValidationTestConditionRule::class, false],
        'subclass of an offered type' => [[UsedValidationTestConditionRule::class], ReplacementValidationTestConditionRule::class, false],
        'no project config support' => [[ProjectConfigUnsupportedValidationTestConditionRule::class], ProjectConfigUnsupportedValidationTestConditionRule::class, true],
    ])->throws(InvalidArgumentException::class, 'Invalid condition rule');

    it('accepts rule types registered by events', function (): void {
        Event::listen(ConditionRulesResolving::class, function (ConditionRulesResolving $event): void {
            if ($event->condition instanceof ValidationTestCondition) {
                $event->conditionRules[] = UsedValidationTestConditionRule::class;
            }
        });

        $condition = validationTestCondition([], [
            ['class' => UsedValidationTestConditionRule::class],
        ]);

        expect($condition->getConditionRules()->getRules())->toHaveCount(1);
    });

    it('rejects rules whose type is replaced in the container', function (): void {
        app()->bind(UsedValidationTestConditionRule::class, UnusedValidationTestConditionRule::class);

        // The condition offers UnusedValidationTestConditionRule rules now, so a UsedValidationTestConditionRule
        // created without the container isn't valid
        validationTestCondition([UsedValidationTestConditionRule::class], [new UsedValidationTestConditionRule]);
    })->throws(InvalidArgumentException::class, 'Invalid condition rule');

    it('accepts rule types replaced in the container', function (string $replacement): void {
        app()->bind(UsedValidationTestConditionRule::class, $replacement);

        $condition = validationTestCondition([UsedValidationTestConditionRule::class], [
            ['class' => UsedValidationTestConditionRule::class],
        ]);

        expect($condition->getConditionRules()->getRules())->toHaveCount(1)
            ->and($condition->getConditionRules()->getRules()[0])->toBeInstanceOf($replacement);
    })->with([
        'by a subclass' => [ReplacementValidationTestConditionRule::class],
        'by another class' => [UnusedValidationTestConditionRule::class],
    ]);
});

describe('setConditionRules() from config arrays', function (): void {
    it('creates rules from array configs', function (): void {
        $condition = new ElementCondition(Entry::class);
        $condition->setConditionRules([
            ['class' => TitleConditionRule::class],
        ]);

        $rules = $condition->getConditionRules()->getRules();

        expect($rules)->toHaveCount(1);
        expect($rules[0])->toBeInstanceOf(TitleConditionRule::class);
    });

    it('creates multiple rules from array configs', function (): void {
        $condition = new ElementCondition(Entry::class);
        $condition->setConditionRules([
            ['class' => TitleConditionRule::class],
            ['class' => SlugConditionRule::class],
        ]);

        $rules = $condition->getConditionRules()->getRules();

        expect($rules)->toHaveCount(2);
        expect($rules[0])->toBeInstanceOf(TitleConditionRule::class);
        expect($rules[1])->toBeInstanceOf(SlugConditionRule::class);
    });

    it('sets the condition reference on each rule', function (): void {
        $condition = new ElementCondition(Entry::class);
        $condition->setConditionRules([
            ['class' => TitleConditionRule::class],
        ]);

        $rules = $condition->getConditionRules()->getRules();

        expect($rules[0]->getCondition())->toBe($condition);
    });

    it('skips invalid rule classes gracefully', function (): void {
        $condition = new ElementCondition(Entry::class);
        $condition->setConditionRules([
            ['class' => 'NonExistent\\ConditionRule'],
            ['class' => TitleConditionRule::class],
        ]);

        $rules = $condition->getConditionRules()->getRules();

        expect($rules)->toHaveCount(1);
        expect($rules[0])->toBeInstanceOf(TitleConditionRule::class);
    });

    it('replaces existing rules when called again', function (): void {
        $condition = new ElementCondition(Entry::class);
        $condition->setConditionRules([
            ['class' => TitleConditionRule::class],
            ['class' => SlugConditionRule::class],
        ]);

        $condition->setConditionRules([
            ['class' => IdConditionRule::class],
        ]);

        $rules = $condition->getConditionRules()->getRules();

        expect($rules)->toHaveCount(1);
        expect($rules[0])->toBeInstanceOf(IdConditionRule::class);
    });

    it('accepts rule instances directly', function (): void {
        $condition = new ElementCondition(Entry::class);
        $rule = $condition->createConditionRule(TitleConditionRule::class);
        $rule->operator = '=';
        $rule->value = 'Direct';

        $condition->setConditionRules([$rule]);

        $rules = $condition->getConditionRules()->getRules();

        expect($rules)->toHaveCount(1);
        expect($rules[0])->toBeInstanceOf(TitleConditionRule::class);
        expect($rules[0]->value)->toBe('Direct');
    });
});

describe('addConditionRule()', function (): void {
    it('adds a rule instance to the condition', function (): void {
        $condition = new ElementCondition(Entry::class);
        $rule = $condition->createConditionRule(TitleConditionRule::class);
        $rule->operator = '=';
        $rule->value = 'Test';

        $condition->addConditionRule($rule);

        $rules = $condition->getConditionRules()->getRules();

        expect($rules)->toHaveCount(1);
        expect($rules[0])->toBe($rule);
        expect($rules[0]->getCondition())->toBe($condition);
    });

    it('allows adding multiple different rules', function (): void {
        $condition = new ElementCondition(Entry::class);

        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = '=';
        $titleRule->value = 'Test';
        $condition->addConditionRule($titleRule);

        $slugRule = $condition->createConditionRule(SlugConditionRule::class);
        $slugRule->operator = '=';
        $slugRule->value = 'test';
        $condition->addConditionRule($slugRule);

        expect($condition->getConditionRules()->getRules())->toHaveCount(2);
    });

    it('throws InvalidArgumentException for a rule not in selectable rules', function (): void {
        $condition = new ElementCondition(Entry::class);

        // PostDateConditionRule is only selectable on EntryCondition, not ElementCondition
        $entryCondition = new EntryCondition(Entry::class);
        $rule = $entryCondition->createConditionRule(PostDateConditionRule::class);

        $condition->addConditionRule($rule);
    })->throws(InvalidArgumentException::class);
});

describe('getConfig() round-trip', function (): void {
    it('produces a config array with class and conditionRules for a rule', function (): void {
        $condition = new ElementCondition(Entry::class);
        $rule = $condition->createConditionRule(TitleConditionRule::class);
        $rule->operator = '=';
        $rule->value = 'Config Test';

        $config = $rule->getConfig();

        expect($config)->toHaveKey('class', TitleConditionRule::class);
        expect($config)->toHaveKey('operator', '=');
        expect($config)->toHaveKey('value', 'Config Test');
        expect($config)->toHaveKey('uid');
    });

    it('preserves rule UID through getConfig', function (): void {
        $condition = new ElementCondition(Entry::class);
        $rule = $condition->createConditionRule(TitleConditionRule::class);
        $rule->operator = '=';
        $rule->value = 'UID Test';

        $originalUid = $rule->uid;
        $config = $rule->getConfig();

        expect($config['uid'])->toBe($originalUid);
    });

    it('can recreate a rule from its config', function (): void {
        $condition = new ElementCondition(Entry::class);
        $rule = $condition->createConditionRule(TitleConditionRule::class);
        $rule->operator = 'bw';
        $rule->value = 'prefix';

        $config = $rule->getConfig();
        $restored = $condition->createConditionRule($config);

        expect($restored)->toBeInstanceOf(TitleConditionRule::class);
    });
});

describe('getSelectableConditionRules()', function (): void {
    it('returns expected rule types for ElementCondition', function (): void {
        $condition = new ElementCondition(Entry::class);
        $selectableRules = $condition->getSelectableConditionRules();

        $ruleClasses = array_map(fn (ConditionRuleInterface $rule) => $rule::class, $selectableRules);

        expect($ruleClasses)->toContain(TitleConditionRule::class);
        expect($ruleClasses)->toContain(SlugConditionRule::class);
        expect($ruleClasses)->toContain(IdConditionRule::class);
        expect($ruleClasses)->toContain(DateCreatedConditionRule::class);
        expect($ruleClasses)->toContain(DateUpdatedConditionRule::class);
    });

    it('returns entry-specific rules for EntryCondition', function (): void {
        $condition = new EntryCondition(Entry::class);
        $selectableRules = $condition->getSelectableConditionRules();

        $ruleClasses = array_map(fn (ConditionRuleInterface $rule) => $rule::class, $selectableRules);

        // EntryCondition should include parent rules
        expect($ruleClasses)->toContain(TitleConditionRule::class);
        expect($ruleClasses)->toContain(SlugConditionRule::class);

        // Plus entry-specific rules
        expect($ruleClasses)->toContain(PostDateConditionRule::class);
        expect($ruleClasses)->toContain(ExpiryDateConditionRule::class);
        expect($ruleClasses)->toContain(SectionConditionRule::class);
        expect($ruleClasses)->toContain(TypeConditionRule::class);
    });

    it('returns instances of ConditionRuleInterface', function (): void {
        $condition = new ElementCondition(Entry::class);
        $selectableRules = $condition->getSelectableConditionRules();

        foreach ($selectableRules as $rule) {
            expect($rule)->toBeInstanceOf(ConditionRuleInterface::class);
        }
    });
});

describe('forProjectConfig filtering', function (): void {
    it('excludes rules that do not support project config when forProjectConfig is true', function (): void {
        $condition = new ElementCondition(Entry::class);
        $condition->forProjectConfig = true;

        $selectableRules = $condition->getSelectableConditionRules();
        $ruleClasses = array_map(fn (ConditionRuleInterface $rule) => $rule::class, $selectableRules);

        // IdConditionRule returns false from supportsProjectConfig()
        expect($ruleClasses)->not->toContain(IdConditionRule::class);
    });

    it('includes rules that do not support project config when forProjectConfig is false', function (): void {
        $condition = new ElementCondition(Entry::class);
        $condition->forProjectConfig = false;

        $selectableRules = $condition->getSelectableConditionRules();
        $ruleClasses = array_map(fn (ConditionRuleInterface $rule) => $rule::class, $selectableRules);

        expect($ruleClasses)->toContain(IdConditionRule::class);
    });

    it('includes rules that support project config regardless of forProjectConfig', function (): void {
        $condition = new ElementCondition(Entry::class);
        $condition->forProjectConfig = true;

        $selectableRules = $condition->getSelectableConditionRules();
        $ruleClasses = array_map(fn (ConditionRuleInterface $rule) => $rule::class, $selectableRules);

        // TitleConditionRule supports project config (default true)
        expect($ruleClasses)->toContain(TitleConditionRule::class);
        expect($ruleClasses)->toContain(SlugConditionRule::class);
    });
});
