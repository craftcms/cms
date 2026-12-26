<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\conditions;

use Craft;
use craft\base\conditions\BaseCondition;
use craft\base\conditions\BaseTextConditionRule;
use craft\elements\conditions\SlugConditionRule;
use craft\elements\Entry;
use craft\events\RegisterConditionRulesEvent;
use craft\test\TestCase;
use yii\base\Event;
use yii\base\InvalidArgumentException;

/**
 * Unit tests for validating the rules that conditions are configured with.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.9
 */
class BaseConditionTest extends TestCase
{
    protected function _before(): void
    {
        parent::_before();
        TestConditionRule::$created = [];
    }

    protected function _after(): void
    {
        Event::off(TestCondition::class, BaseCondition::EVENT_REGISTER_CONDITION_RULES);
        Craft::$container->clear(UsedConditionRule::class);
        parent::_after();
    }

    public function testSettingRulesOnlyCreatesSelectableRulesOfTheSameClass(): void
    {
        $unusedTypes = array_map(
            fn (int $i) => ['class' => UnusedConditionRule::class, 'key' => "unused$i"],
            range(1, 100),
        );

        $condition = $this->createCondition([...$unusedTypes, UsedConditionRule::class], [
            ['class' => UsedConditionRule::class, 'value' => 'foo'],
        ]);

        self::assertCount(1, $condition->getConditionRules());
        self::assertSame(0, TestConditionRule::$created[UnusedConditionRule::class] ?? 0);

        // The condition builder still gets every selectable rule
        self::assertCount(101, $condition->getSelectableConditionRules());
    }

    public function testSettingRulesStillRemovesRulesThatAreNotSelectable(): void
    {
        $condition = $this->createCondition([UsedConditionRule::class], [
            ['class' => UnusedConditionRule::class],
            ['class' => UnselectableConditionRule::class],
        ]);
        self::assertSame([], $condition->getConditionRules());

        // A subclass of a selectable rule type isn't selectable itself
        $condition = $this->createCondition([UsedConditionRule::class], [
            ['class' => ReplacementConditionRule::class],
        ]);
        self::assertSame([], $condition->getConditionRules());

        $condition = $this->createCondition([ProjectConfigUnsupportedConditionRule::class], [
            ['class' => ProjectConfigUnsupportedConditionRule::class],
        ], ['forProjectConfig' => true]);
        self::assertSame([], $condition->getConditionRules());
    }

    public function testSettingRulesAcceptsRuleTypesRegisteredByEvents(): void
    {
        Event::on(TestCondition::class, BaseCondition::EVENT_REGISTER_CONDITION_RULES, function (RegisterConditionRulesEvent $event) {
            $event->conditionRules[] = UsedConditionRule::class;
        });

        $condition = $this->createCondition([], [
            ['class' => UsedConditionRule::class],
        ]);

        self::assertCount(1, $condition->getConditionRules());
    }

    public function testSettingRulesAcceptsRuleTypesReplacedInTheContainer(): void
    {
        Craft::$container->set(UsedConditionRule::class, ReplacementConditionRule::class);

        $condition = $this->createCondition([UsedConditionRule::class], [
            ['class' => UsedConditionRule::class],
        ]);

        self::assertCount(1, $condition->getConditionRules());
        self::assertInstanceOf(ReplacementConditionRule::class, $condition->getConditionRules()[0]);
    }

    public function testSettingRulesAcceptsRuleTypesReplacedInTheContainerByOtherClasses(): void
    {
        Craft::$container->set(UsedConditionRule::class, UnusedConditionRule::class);

        $condition = $this->createCondition([UsedConditionRule::class], [
            ['class' => UsedConditionRule::class],
        ]);

        self::assertCount(1, $condition->getConditionRules());
        self::assertInstanceOf(UnusedConditionRule::class, $condition->getConditionRules()[0]);
    }

    public function testRulesForTheSameQueryParamCanStillBeSetTogether(): void
    {
        $condition = Craft::$app->getConditions()->createCondition([
            'class' => Entry::createCondition()::class,
            'conditionRules' => [
                ['class' => SlugConditionRule::class, 'value' => 'foo'],
                ['class' => SlugConditionRule::class, 'value' => 'bar'],
            ],
        ]);

        self::assertCount(2, $condition->getConditionRules());
    }

    public function testAddingARuleForTheSameQueryParamIsStillRejected(): void
    {
        $condition = Entry::createCondition();
        $condition->addConditionRule($condition->createConditionRule(SlugConditionRule::class));

        $this->expectException(InvalidArgumentException::class);
        $condition->addConditionRule($condition->createConditionRule(SlugConditionRule::class));
    }

    private function createCondition(array $ruleTypes, array $rules, array $config = []): TestCondition
    {
        /** @var TestCondition */
        return Craft::$app->getConditions()->createCondition([
            'class' => TestCondition::class,
            'ruleTypes' => $ruleTypes,
            'conditionRules' => $rules,
        ] + $config);
    }
}

class TestCondition extends BaseCondition
{
    public array $ruleTypes = [];

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['ruleTypes', 'forProjectConfig'], 'safe'];
        return $rules;
    }

    protected function selectableConditionRules(): array
    {
        return $this->ruleTypes;
    }
}

abstract class TestConditionRule extends BaseTextConditionRule
{
    /**
     * @var array<string,int> The number of rules created, by class
     */
    public static array $created = [];

    public ?string $key = null;

    public function init(): void
    {
        parent::init();
        self::$created[static::class] = (self::$created[static::class] ?? 0) + 1;
    }

    public function getLabel(): string
    {
        return static::class;
    }
}

class UsedConditionRule extends TestConditionRule
{
}

class UnusedConditionRule extends TestConditionRule
{
}

class ReplacementConditionRule extends UsedConditionRule
{
}

class UnselectableConditionRule extends TestConditionRule
{
    public static function isSelectable(): bool
    {
        return false;
    }
}

class ProjectConfigUnsupportedConditionRule extends TestConditionRule
{
    public static function supportsProjectConfig(): bool
    {
        return false;
    }
}
