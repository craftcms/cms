<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\controllers;

use Craft;
use craft\base\conditions\BaseCondition;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\conditions\ConditionInterface;
use craft\base\conditions\ConditionRuleInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Component;
use craft\helpers\Json;
use craft\web\Controller;
use Illuminate\Support\Collection;
use Money\Exception\ParserException;
use Money\Exception\UnknownCurrencyException;
use TypeError;
use yii\base\InvalidArgumentException;
use yii\base\InvalidCallException;
use yii\base\InvalidConfigException;
use yii\base\UnknownPropertyException;
use yii\web\BadRequestHttpException;

/**
 * The ConditionsController class is a controller that handles various condition related actions including managing
 * rendering of the condition, and adding and removing rules, and returning the result.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class ConditionsController extends Controller
{
    private ConditionInterface $_condition;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();

        $conditionsService = Craft::$app->getConditions();
        try {
            $baseConfig = Component::cleanseConfig(Json::decodeIfJson($this->request->getBodyParam('config')));
            if (!is_string($baseConfig['name'] ?? null) || $baseConfig['name'] === '') {
                throw new BadRequestHttpException('Invalid condition configuration.');
            }

            $config = Component::cleanseConfig($this->request->getBodyParam($baseConfig['name']));

            // Stored conditions skip unknown rules, but a malformed submission shouldn't silently lose a rule.
            $rules = $config['conditionRules'] ?? [];
            if (!array_key_exists('conditionRules', $config) && isset($config['config']) && Json::isJsonObject($config['config'])) {
                $rules = Json::decode($config['config'])['conditionRules'] ?? [];
            }
            $this->_validateRules($rules);
            $this->_validateRules($baseConfig['conditionRules'] ?? []);

            $newRuleType = ArrayHelper::remove($config, 'new-rule-type');
            $this->_condition = $conditionsService->createCondition($config);
            Craft::configure($this->_condition, $baseConfig);

            if ($newRuleType) {
                $newRuleType = Json::decodeIfJson($newRuleType);
                $rule = $this->_condition->createConditionRule($newRuleType);
                $rule->setAutofocus();
                $this->_condition->addConditionRule($rule);
            }

            foreach ($this->_condition->getConditionRules() as $rule) {
                if ($rule instanceof BaseMultiSelectConditionRule && array_filter($rule->getValues(), is_array(...))) {
                    throw new BadRequestHttpException('Invalid multi-select condition values.');
                }
            }
        } catch (InvalidArgumentException|InvalidCallException|InvalidConfigException|ParserException|TypeError|UnknownCurrencyException|UnknownPropertyException $e) {
            throw new BadRequestHttpException('Invalid condition configuration.', previous: $e);
        }

        // Outside of project config conditions, element select rules render their element IDs as templates
        if (!$this->_condition instanceof BaseCondition || !$this->_condition->forProjectConfig) {
            try {
                $conditionsService->requireNoElementIdTemplates($this->_condition);
            } catch (InvalidArgumentException $e) {
                throw new BadRequestHttpException($e->getMessage(), previous: $e);
            }
        }

        return true;
    }

    private function _validateRules(array $rules): void
    {
        foreach ($rules as $ruleConfig) {
            $type = isset($ruleConfig['type']) ? Json::decodeIfJson($ruleConfig['type']) : $ruleConfig;
            $class = is_array($type) ? ($type['class'] ?? null) : $type;
            if (!is_string($class) || trim($class) === '') {
                throw new BadRequestHttpException('Invalid condition rule class.');
            }
            $typeChanged = isset($ruleConfig['type']) && $class !== ($ruleConfig['class'] ?? null);
            if (($typeChanged || class_exists($class)) && !is_subclass_of($class, ConditionRuleInterface::class)) {
                throw new BadRequestHttpException('Invalid condition rule class.');
            }
        }
    }

    public function actionRender(): string
    {
        return $this->_condition->getBuilderInnerHtml();
    }

    /**
     * @deprecated in 4.1.0
     */
    public function actionAddRule(): string
    {
        /** @var ConditionRuleInterface|null $rule */
        $rule = Collection::make($this->_condition->getSelectableConditionRules())
            ->sortBy(fn (ConditionRuleInterface $rule): string => $rule->getLabel())
            ->first();

        if ($rule) {
            $rule->setAutofocus();
            $this->_condition->addConditionRule($rule);
        }

        return $this->_condition->getBuilderInnerHtml();
    }

    public function actionRemoveRule(): string
    {
        $ruleUid = $this->request->getRequiredBodyParam('uid');
        $conditionRules = Collection::make($this->_condition->getConditionRules())
            ->filter(fn (ConditionRuleInterface $rule): bool => $rule->uid !== $ruleUid)
            ->all();
        $this->_condition->setConditionRules($conditionRules);
        return $this->_condition->getBuilderInnerHtml(true);
    }
}
