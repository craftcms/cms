<?php

declare(strict_types=1);

namespace CraftCms\Cms\Condition;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Condition\Contracts\ConditionGroupInterface;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Encryption\MissingAppKeyException;
use InvalidArgumentException;
use ReflectionException;
use ReflectionProperty;

/**
 * @since 6.0.0
 */
#[Singleton]
readonly class Conditions
{
    /** @return array<string, list<string>> Errors indexed by rule UUID and attribute. */
    public function validate(ConditionInterface $condition): array
    {
        $errors = [];
        $groups = [$condition->getConditionRules()];

        while ($group = array_pop($groups)) {
            foreach ($group->getRules() as $rule) {
                if ($rule instanceof ConditionGroupInterface) {
                    $groups[] = $rule;

                    continue;
                }

                if ($rule instanceof ConditionRuleInterface && ! $rule->validate()) {
                    foreach ($rule->errors()->getMessages() as $attribute => $messages) {
                        $errors["{$rule->uid}.$attribute"] = $messages;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Creates a condition instance.
     *
     * @param  array<string, mixed>|class-string<ConditionInterface>  $config  The condition class or configuration array
     *
     * @throws InvalidArgumentException if the condition does not implement [[ConditionInterface]]
     */
    public function createCondition(array|string $config): ConditionInterface
    {
        if (is_string($config)) {
            $config = ['class' => $config];
        }

        $class = Arr::pull($config, 'class');

        if (! is_subclass_of($class, ConditionInterface::class)) {
            throw new InvalidArgumentException("Invalid condition class: $class");
        }

        // The base config will be JSON-encoded within a `config` key if this came from a condition builder
        if (
            isset($config['config']) &&
            Str::isJson($config['config']) &&
            is_array($baseConfig = Json::decode($config['config']))
        ) {
            unset($config['config']);
            $config = array_merge($baseConfig, $config);
        }

        // Set condition rules last, in case any available rules are dependent on the condition config
        $rules = Arr::pull($config, 'conditionRules', []);

        $condition = app()->make($class);
        Component::configure($condition, Arr::only($config, array_keys($condition->getRules())));
        $condition->setConditionRules($rules);

        return $condition;
    }

    /**
     * Returns a condition’s config for the browser to send back, such as an element selector’s selection condition.
     *
     * The config gets a signed copy of itself in `signedConfig`, which {@see createConditionFromRequest()} trusts.
     *
     * @return array<string, mixed>
     *
     * @since 6.0.0
     */
    public function configForRequest(ConditionInterface $condition): array
    {
        $config = $condition->getConfig();
        $json = Json::encode($config);

        return [...$config, 'signedConfig' => $this->signature($json).$json];
    }

    /**
     * Creates a condition from request data, such as a posted selection condition or filters.
     *
     * Element select condition rules can only have their element IDs set to a Twig template or environment variable
     * if the config came from {@see configForRequest()}, as those are evaluated.
     *
     * @param  array<string, mixed>|class-string<ConditionInterface>  $config
     *
     * @throws InvalidArgumentException if the condition is invalid, or an unsigned config sets element IDs to a template
     *
     * @since 6.0.0
     */
    public function createConditionFromRequest(array|string $config): ConditionInterface
    {
        if (is_array($config)) {
            if (($signedConfig = $this->verifiedConfig($config['signedConfig'] ?? null)) !== null) {
                return $this->createCondition($signedConfig);
            }

            unset($config['signedConfig']);
        }

        $condition = $this->createCondition($config);
        $this->requireNoElementIdTemplates($condition);

        return $condition;
    }

    /**
     * Ensures that a condition built from request data has no element select rules whose element IDs are set to a
     * Twig template or environment variable.
     *
     * @throws InvalidArgumentException if a rule sets its element IDs to a template or environment variable
     *
     * @since 6.0.0
     */
    public function requireNoElementIdTemplates(ConditionInterface $condition): void
    {
        $rules = $condition->getConditionRules()->findRules(
            fn (ConditionRuleInterface $rule) => $rule instanceof BaseElementSelectConditionRule && is_string($rule->getElementIds(false)),
        );

        if ($rules !== []) {
            throw new InvalidArgumentException('Element IDs can only be set to a template or environment variable in a signed condition config.');
        }
    }

    private function signature(string $json): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new MissingAppKeyException;
        }

        return hash_hmac('sha256', "craft-condition|$json", $key);
    }

    /** @return array<string, mixed>|null */
    private function verifiedConfig(mixed $signedConfig): ?array
    {
        if (! is_string($signedConfig) || strlen($signedConfig) <= 64) {
            return null;
        }

        $json = substr($signedConfig, 64);

        if (! hash_equals($this->signature($json), substr($signedConfig, 0, 64))) {
            return null;
        }

        $config = Json::decode($json);

        return is_array($config) ? $config : null;
    }

    /**
     * Creates a condition rule instance.
     *
     * @param  array|string  $config  The condition class or configuration array
     *
     * @phpstan-param array{class: string}|array{type:string}|string $config The condition class or configuration array
     *
     * @throws InvalidArgumentException if the condition rule does not implement [[ConditionRuleInterface]]
     */
    public function createConditionRule(array|string $config): ConditionRuleInterface
    {
        if (is_string($config)) {
            $config = ['class' => $config];
        }

        $class = Arr::pull($config, 'class');

        // Merge `type` in, if this is coming from a condition builder
        if (isset($config['type'])) {
            $newConfig = Json::decodeIfJson(Arr::pull($config, 'type'));

            if (is_string($newConfig)) {
                $newConfig = ['class' => $newConfig];
            }

            $newClass = Arr::pull($newConfig, 'class');

            // Make sure the condition is being passed to the condition rule when it's being constructed
            if (isset($config['condition'])) {
                $newConfig['condition'] = $config['condition'];
            }

            // Is the type changing?
            if ($class !== null && $newClass !== $class) {
                // Remove any config attributes that aren't defined by the same class between both types
                $config = array_filter($config, function ($attribute) use ($class, $newClass) {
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
            $config = [...$config, ...$newConfig];
        }

        if (! is_subclass_of($class, ConditionRuleInterface::class)) {
            throw new InvalidArgumentException("Invalid condition rule class: $class");
        }

        return app()->make($class, compact('config'));
    }
}
