<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Concerns;

use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;
use Override;

/**
 * Lets a field reject number settings that aren’t numbers with a validation error.
 *
 * Number settings are typed `int|float`, so a value such as `'abc'` can’t be assigned to them.
 *
 * @since 6.0.0
 */
trait ValidatesNumberSettings
{
    /**
     * @var array<string, mixed> Submitted number settings that aren’t numbers, by setting name
     */
    private array $invalidNumberSettings = [];

    /**
     * Removes number settings that aren’t numbers from a config, so the settings keep their defaults
     * and validation reports the submitted values.
     *
     * Values submitted with a locale ID are left for the field to normalize.
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>  $names
     */
    private function extractInvalidNumberSettings(array &$config, array $names): void
    {
        foreach ($names as $name) {
            $value = $config[$name] ?? null;

            if ($value === null || $value === '' || is_numeric($value) || isset($value['locale'])) {
                continue;
            }

            $this->invalidNumberSettings[$name] = $value;
            unset($config[$name]);
        }
    }

    /**
     * Returns a `gte` rule against another number setting, which is skipped while that setting isn’t a number.
     */
    private function gteNumberSetting(string $name): ConditionalRules
    {
        return Rule::when(! isset($this->invalidNumberSettings[$name]), "gte:$name");
    }

    #[Override]
    public function validationData(): array
    {
        return [...parent::validationData(), ...$this->invalidNumberSettings];
    }
}
