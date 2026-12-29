<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\conditions;

use Craft;
use craft\elements\conditions\entries\EntryCondition;
use craft\elements\conditions\SlugConditionRule;
use craft\elements\conditions\TitleConditionRule;
use craft\elements\conditions\users\AdminConditionRule;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\conditions\LightswitchFieldConditionRule;
use craft\fields\conditions\TextFieldConditionRule;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\test\TestCase;
use yii\base\InvalidArgumentException;

/**
 * Tests validating the rules that element conditions are configured with.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class ElementConditionTest extends TestCase
{
    public function testValidatingRulesThatAreNotForFieldsDoesNotLoadTheFieldLayouts(): void
    {
        $condition = $this->layoutCountingCondition();

        $condition->setConditionRules([
            ['class' => SlugConditionRule::class, 'operator' => '=', 'value' => 'alpha'],
        ]);
        $condition->addConditionRule($condition->createConditionRule(TitleConditionRule::class));

        self::assertCount(2, $condition->getConditionRules());
        self::assertSame(0, $condition->layoutLoads);
    }

    public function testRulesTheConditionDoesNotOfferAreRejected(): void
    {
        $condition = $this->layoutCountingCondition();

        $this->expectException(InvalidArgumentException::class);
        $condition->addConditionRule($condition->createConditionRule(AdminConditionRule::class));
    }

    public function testFieldRulesAreValidatedAgainstTheFieldLayouts(): void
    {
        $field = new PlainText(['name' => 'Rule Test Text', 'handle' => 'ruleTestText']);
        self::assertTrue(Craft::$app->getFields()->saveField($field));

        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([['name' => 'Content', 'elements' => [new CustomField($field)]]]);
        $layoutElementUid = $layout->getCustomFieldElements()[0]->uid;

        $condition = $this->layoutCountingCondition();
        $condition->setFieldLayouts([$layout]);
        $condition->setConditionRules([
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $field->uid, 'layoutElementUid' => $layoutElementUid, 'value' => 'foo'],
            // No field in the layouts offers a Lightswitch rule
            ['class' => LightswitchFieldConditionRule::class, 'fieldUid' => $field->uid, 'layoutElementUid' => $layoutElementUid],
        ]);

        self::assertCount(1, $condition->getConditionRules());
        self::assertInstanceOf(TextFieldConditionRule::class, $condition->getConditionRules()[0]);
    }

    public function testFieldRulesCreatedWithoutTheConditionAreValidated(): void
    {
        $field = new PlainText(['name' => 'Rule Test Text', 'handle' => 'ruleTestText']);
        self::assertTrue(Craft::$app->getFields()->saveField($field));

        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([['name' => 'Content', 'elements' => [new CustomField($field)]]]);
        $config = ['fieldUid' => $field->uid, 'layoutElementUid' => $layout->getCustomFieldElements()[0]->uid];

        $condition = $this->layoutCountingCondition();
        $condition->setFieldLayouts([$layout]);
        $condition->setConditionRules([new TextFieldConditionRule($config + ['value' => 'foo'])]);
        self::assertCount(1, $condition->getConditionRules());

        $condition = $this->layoutCountingCondition();
        $condition->setFieldLayouts([$layout]);
        $condition->addConditionRule(new TextFieldConditionRule($config + ['value' => 'foo']));
        self::assertCount(1, $condition->getConditionRules());
    }

    public function testFieldsMissingFromTheFieldLayoutsAreIgnored(): void
    {
        $field = new PlainText(['name' => 'Rule Test Text', 'handle' => 'ruleTestText']);
        self::assertTrue(Craft::$app->getFields()->saveField($field));
        $missingField = new PlainText(['name' => 'Missing Text', 'handle' => 'missingText']);
        self::assertTrue(Craft::$app->getFields()->saveField($missingField));

        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([['name' => 'Content', 'elements' => [new CustomField($field)]]]);

        $condition = $this->layoutCountingCondition();
        $condition->setFieldLayouts([$layout]);
        $condition->setConditionRules([
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $missingField->uid, 'layoutElementUid' => StringHelper::UUID(), 'value' => 'foo'],
        ]);

        // The rule is kept, but it ignores the missing field each time, rather than failing elements
        self::assertCount(1, $condition->getConditionRules());
        self::assertTrue($condition->matchElement(new Entry()));
        self::assertTrue($condition->matchElement(new Entry()));
    }

    public function testFieldRulesUseFieldLayoutsSetAfterTheirRules(): void
    {
        $field = new PlainText(['name' => 'Rule Test Text', 'handle' => 'ruleTestText']);
        self::assertTrue(Craft::$app->getFields()->saveField($field));

        $firstLayout = new FieldLayout(['type' => Entry::class]);
        $firstLayout->setTabs([['name' => 'Content', 'elements' => [new CustomField($field, ['label' => 'First'])]]]);
        $secondLayout = new FieldLayout(['type' => Entry::class]);
        $secondLayout->setTabs([['name' => 'Content', 'elements' => [new CustomField($field, ['label' => 'Second'])]]]);

        // Element indexes set the field layouts after creating the condition with its rules
        $condition = $this->layoutCountingCondition();
        $condition->setFieldLayouts([$firstLayout]);
        $condition->setConditionRules([
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $field->uid, 'layoutElementUid' => $secondLayout->getCustomFieldElements()[0]->uid, 'value' => 'foo'],
        ]);
        $condition->setFieldLayouts([$secondLayout]);

        self::assertCount(1, $condition->getConditionRules());
        self::assertSame('Second', $condition->getConditionRules()[0]->getLabel());
    }

    public function testRulesForTheSameQueryParamCanBeSetTogether(): void
    {
        $condition = $this->layoutCountingCondition();
        $condition->setConditionRules([
            ['class' => SlugConditionRule::class, 'value' => 'foo'],
            ['class' => SlugConditionRule::class, 'value' => 'bar'],
        ]);

        self::assertCount(2, $condition->getConditionRules());
    }

    public function testAddingARuleForTheSameQueryParamIsRejected(): void
    {
        $condition = $this->layoutCountingCondition();
        $condition->addConditionRule($condition->createConditionRule(SlugConditionRule::class));

        $this->expectException(InvalidArgumentException::class);
        $condition->addConditionRule($condition->createConditionRule(SlugConditionRule::class));
    }

    private function layoutCountingCondition(): LayoutCountingEntryCondition
    {
        return new LayoutCountingEntryCondition(Entry::class);
    }
}

/**
 * An entry condition that counts how often it loads its field layouts.
 */
class LayoutCountingEntryCondition extends EntryCondition
{
    public int $layoutLoads = 0;

    public function getFieldLayouts(): array
    {
        $this->layoutLoads++;
        return parent::getFieldLayouts();
    }
}
