<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\services;

use Craft;
use craft\base\conditions\BaseElementSelectConditionRule;
use craft\base\conditions\ConditionInterface;
use craft\base\conditions\ConditionRuleInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Component as ComponentHelper;
use craft\helpers\Json;
use ReflectionException;
use ReflectionProperty;
use yii\base\Component;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;

/**
 * The Conditions service provides APIs for managing conditions.
 *
 * An instance of the Conditions service is globally accessible in Craft via [[\craft\base\ApplicationTrait::getConditions()|`Craft::$app->getConditions()`]].
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class Conditions extends Component
{
    /**
     * Creates a condition instance.
     *
     * @template T of ConditionInterface
     * @param array{class:class-string<T>}|class-string<T> $config The condition class or configuration array
     * @return T
     * @throws InvalidArgumentException if the condition does not implement [[ConditionInterface]]
     * @throws InvalidConfigException
     */
    public function createCondition(array|string $config): ConditionInterface
    {
        if (is_string($config)) {
            $class = $config;
            $config = [];
        } else {
            $class = ArrayHelper::remove($config, 'class');
        }

        if (!is_string($class)) {
            throw new InvalidArgumentException('Expected a condition class name.');
        }
        if (!is_subclass_of($class, ConditionInterface::class)) {
            throw new InvalidArgumentException("Invalid condition class: $class");
        }

        // The base config will be JSON-encoded within a `config` key if this came from a condition builder
        if (isset($config['config']) && Json::isJsonObject($config['config'])) {
            $config = array_merge(
                ComponentHelper::cleanseConfig(Json::decode(ArrayHelper::remove($config, 'config'))),
                $config
            );
        }

        // Set condition rules last, in case any available rules are dependent on the condition config
        $rules = ArrayHelper::remove($config, 'conditionRules', []);

        /** @var ConditionInterface */
        return Craft::createObject([
            'class' => $class,
            'attributes' => $config,
            'conditionRules' => $rules,
        ]);
    }

    /**
     * Creates a condition from a request’s `condition` param.
     *
     * Element select inputs post their condition config signed with [[\craft\services\Security::hashData()]].
     * Element select condition rules can only have their element IDs set to a Twig template or environment
     * variable if the config is signed.
     *
     * @param array|string $config The signed condition config, or an unsigned condition class or configuration array
     * @throws InvalidArgumentException if the condition is invalid, or an unsigned config has element IDs set to a template
     * @since 5.12.7
     */
    public function createConditionFromRequest(array|string $config): ConditionInterface
    {
        $signed = false;
        if (is_string($config)) {
            $data = Craft::$app->getSecurity()->validateData($config);
            if ($data !== false) {
                $config = Json::decode($data);
                $signed = true;
            }
        }

        if (is_array($config)) {
            $config = ComponentHelper::cleanseConfig($config);
        }

        $condition = $this->createCondition($config);

        // Only templates that Craft rendered with the input may be evaluated
        if (!$signed) {
            $this->requireNoElementIdTemplates($condition);
        }

        return $condition;
    }

    /**
     * Ensures that a condition built from request data has no element select rules whose element IDs are set to a
     * Twig template or environment variable, which would be evaluated.
     *
     * @throws InvalidArgumentException if an element select rule has its element IDs set to a template
     * @since 5.12.7
     */
    public function requireNoElementIdTemplates(ConditionInterface $condition): void
    {
        foreach ($condition->getConditionRules() as $rule) {
            if ($rule instanceof BaseElementSelectConditionRule && is_string($rule->getElementIds(false))) {
                throw new InvalidArgumentException('Element IDs can only be set to a template or environment variable in a signed condition config.');
            }
        }
    }

    /**
     * Creates a condition rule instance.
     *
     * @param array{class: string}|array{type:string}|string $config The condition class or configuration array
     * @throws InvalidArgumentException if the condition rule does not implement [[ConditionRuleInterface]]
     */
    public function createConditionRule(array|string $config): ConditionRuleInterface
    {
        if (is_string($config)) {
            $class = $config;
            $config = [];
        } else {
            $class = ArrayHelper::remove($config, 'class');

            // Merge `type` in, if this is coming from a condition builder
            if (isset($config['type'])) {
                $newConfig = Json::decodeIfJson(ArrayHelper::remove($config, 'type'));
                if (is_string($newConfig)) {
                    $newClass = $newConfig;
                    $newConfig = [];
                } else {
                    $newConfig = ComponentHelper::cleanseConfig($newConfig);
                    $newClass = ArrayHelper::remove($newConfig, 'class');
                }

                // Make sure the condition is being passed to the condition rule when it's being constructed
                if (isset($config['condition'])) {
                    $newConfig['condition'] = $config['condition'];
                }

                // Is the type changing?
                if ($class !== null && $newClass !== $class) {
                    // Remove any config attributes that aren't defined by the same class between both types
                    $config = array_filter($config, function ($attribute) use ($class, $newClass): bool {
                        try {
                            $r1 = new ReflectionProperty($class, $attribute);
                            $r2 = new ReflectionProperty($newClass, $attribute);
                            return $r1->getDeclaringClass()->name === $r2->getDeclaringClass()->name;
                        } catch (ReflectionException) {
                            return false;
                        }
                    }, ARRAY_FILTER_USE_KEY);
                }

                $class = $newClass;
                $config += $newConfig;
            }
        }

        if (!is_string($class)) {
            throw new InvalidArgumentException('Expected a condition rule class name.');
        }
        if (!is_subclass_of($class, ConditionRuleInterface::class)) {
            throw new InvalidArgumentException("Invalid condition rule class: $class");
        }

        /** @var ConditionRuleInterface */
        return Craft::createObject([
            'class' => $class,
            'attributes' => $config,
        ]);
    }
}
