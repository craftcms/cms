<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Concerns;

use CraftCms\Cms\Support\Facades\I18N;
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
     * Values submitted with a locale ID are checked once they’re normalized for that locale.
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>  $names
     */
    private function extractInvalidNumberSettings(array &$config, array $names): void
    {
        foreach ($names as $name) {
            $value = $config[$name] ?? null;
            $number = isset($value['locale'])
                ? I18N::normalizeNumber($value['value'] ?? null, $value['locale'])
                : $value;

            if ($number === null || $number === '' || is_numeric($number)) {
                continue;
            }

            $this->invalidNumberSettings[$name] = $value;
            unset($config[$name]);
        }
    }

    /**
     * Returns the submitted number settings that aren’t numbers, leaving out settings that have been
     * reassigned since, which are validated as they are now.
     *
     * @return array<string, mixed>
     */
    private function invalidNumberSettings(): array
    {
        $defaults = get_class_vars(static::class);

        return array_filter(
            $this->invalidNumberSettings,
            fn (string $name): bool => $defaults[$name] === $this->{$name},
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Returns a `gte` rule against another number setting, which is skipped while that setting isn’t a number.
     */
    private function gteNumberSetting(string $name): ConditionalRules
    {
        return Rule::when(! array_key_exists($name, $this->invalidNumberSettings()), "gte:$name");
    }

    #[Override]
    public function validationData(): array
    {
        return [...parent::validationData(), ...$this->invalidNumberSettings()];
    }
}
