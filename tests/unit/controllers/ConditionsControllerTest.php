<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\controllers\ConditionsController;
use craft\elements\conditions\addresses\AddressCondition;
use craft\elements\conditions\addresses\AdministrativeAreaConditionRule;
use craft\elements\conditions\ElementCondition;
use craft\elements\conditions\entries\AuthorConditionRule;
use craft\elements\conditions\entries\EntryCondition;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\conditions\MoneyFieldConditionRule;
use craft\fields\Money;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\test\TestCase;
use yii\web\BadRequestHttpException;

/**
 * Unit tests for ConditionsController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class ConditionsControllerTest extends TestCase
{
    private ?string $originalRequestMethod = null;

    public static function invalidConfigurations(): array
    {
        return [
            ['config', 'null'],
            ['config', '{}'],
            ['config', '{"name":"condition","config":"invalid"}'],
            ['config', '{"name":"condition","unknownSetting":true}'],
            ['config', '{"name":"condition","conditionRules":[{"class":["bad"]}]}'],
            ['condition', 'invalid'],
            ['condition', []],
            ['condition', ['class' => ['bad']]],
            ['condition', ['class' => 'stdClass']],
            ['condition', ['class' => ElementCondition::class, 'elementType' => 'stdClass']],
            ['condition', ['class' => AddressCondition::class, 'conditionRules' => [
                ['class' => AdministrativeAreaConditionRule::class, 'values' => [['CA']]],
            ]]],
            ['condition', ['class' => EntryCondition::class, 'new-rule-type' => ['class' => ['bad']]]],
            ['condition', ['class' => EntryCondition::class, 'new-rule-type' => 'stdClass']],
            ['condition', ['class' => EntryCondition::class, 'conditionRules' => [['class' => ['bad']]]]],
            ['condition', ['class' => EntryCondition::class, 'conditionRules' => [['class' => 'stdClass']]]],
            ['condition', ['class' => EntryCondition::class, 'conditionRules' => ['']]],
            ['condition', ['class' => EntryCondition::class, 'conditionRules' => [
                ['class' => AuthorConditionRule::class, 'type' => 'MissingRule'],
            ]]],
            ['condition', ['class' => EntryCondition::class, 'config' => '{"conditionRules":[{"class":["bad"]}]}']],
            ['condition', ['class' => EntryCondition::class, 'conditionRules' => [['type' => '{"class":["bad"]}']]]],
            ['condition', ['class' => EntryCondition::class, 'conditionRules' => [
                ['class' => AuthorConditionRule::class, 'operator' => ['in']],
            ]]],
        ];
    }

    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfiguration(string $param, array|string $value): void
    {
        $this->assertInvalidConfiguration($param, $value);
    }

    private function assertInvalidConfiguration(string $param, array|string $value): void
    {
        $this->prepareRequest(false, [1]);
        $request = Craft::$app->getRequest();
        $request->setBodyParams([$param => $value] + $request->getBodyParams());
        $controller = $this->controller();

        $this->expectException(BadRequestHttpException::class);
        $controller->beforeAction($controller->createAction('render'));
        $controller->actionRender();
    }

    public static function invalidMoneyValues(): array
    {
        return [
            [['value' => 'invalid']],
            [['value' => '2', 'currency' => 'ZZZ']],
            [['value' => ['2']]],
        ];
    }

    #[DataProvider('invalidMoneyValues')]
    public function testInvalidMoneyRule(array $value): void
    {
        $field = new Money(['name' => 'Price', 'handle' => 'price', 'uid' => StringHelper::UUID()]);
        $layout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($layout);
        $tab->setElements([new CustomField($field, ['uid' => StringHelper::UUID()])]);
        $layout->setTabs([$tab]);

        $this->assertInvalidConfiguration('condition', [
            'class' => EntryCondition::class,
            'fieldLayouts' => [$layout],
            'conditionRules' => [
                ['class' => MoneyFieldConditionRule::class, 'fieldUid' => $field->uid, 'value' => $value],
            ],
        ]);
    }

    public function testUnsignedElementIdTemplateIsRejected(): void
    {
        $this->prepareRequest(false, '{{ currentUser.id }}');
        $controller = $this->controller();

        $this->expectException(BadRequestHttpException::class);
        $controller->beforeAction($controller->createAction('render'));
    }

    public function testLiteralElementIdsAreAllowed(): void
    {
        $this->prepareRequest(false, [1]);
        $request = Craft::$app->getRequest();
        $params = $request->getBodyParams();
        $params['condition']['config'] = '{"conditionRules":[{"class":["bad"]}]}';
        $request->setBodyParams($params);
        $controller = $this->controller();

        self::assertTrue($controller->beforeAction($controller->createAction('render')));
    }

    public function testProjectConfigConditionKeepsTemplates(): void
    {
        // Project config conditions show element IDs as text and never evaluate them in the builder
        $this->prepareRequest(true, '{{ object.authorId }}');
        $controller = $this->controller();

        self::assertTrue($controller->beforeAction($controller->createAction('render')));
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        Craft::$app->getUser()->logout(false);
        Craft::$app->getRequest()->setIsCpRequest(null);
        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }
        parent::_after();
    }

    private function prepareRequest(bool $forProjectConfig, array|string $elementIds): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams([
            'config' => Json::encode([
                'name' => 'condition',
                'forProjectConfig' => $forProjectConfig,
            ]),
            'condition' => [
                'class' => EntryCondition::class,
                'conditionRules' => [
                    [
                        'class' => AuthorConditionRule::class,
                        'operator' => 'in',
                        'elementIds' => $elementIds,
                    ],
                ],
            ],
        ]);
    }

    private function controller(): ConditionsController
    {
        $controller = new ConditionsController('conditions', Craft::$app);
        $controller->enableCsrfValidation = false;
        return $controller;
    }
}
