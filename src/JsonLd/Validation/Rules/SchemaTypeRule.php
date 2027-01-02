<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd\Validation\Rules;

use Closure;
use CraftCms\Cms\JsonLd\Vocabulary;
use CraftCms\Cms\Support\Arr;
use Illuminate\Contracts\Validation\ValidationRule;

use function CraftCms\Cms\t;

/**
 * Validates that a value is a type in the schema.org vocabulary, such as `Article` or `Recipe`.
 *
 * @since 6.0.0
 */
class SchemaTypeRule implements ValidationRule
{
    /**
     * @param  list<string>  $within  Types the value must be, or be a subtype of, such as `['Organization', 'Person']`.
     *                                Any type is allowed when this is empty.
     */
    public function __construct(
        public array $within = [],
    ) {}

    #[\Override]
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $vocabulary = app(Vocabulary::class);
        $type = is_scalar($value) ? (string) $value : '';

        if ($this->within === []) {
            if (! $vocabulary->hasType($type)) {
                $fail(t('{type} isn’t a schema.org type.', ['type' => $type]));
            }

            return;
        }

        if (! array_any($this->within, fn (string $within) => $vocabulary->isA($type, $within))) {
            $fail(t('{type} isn’t a schema.org {types} type.', [
                'type' => $type,
                'types' => Arr::join($this->within, ', ', ' '.t('or').' '),
            ]));
        }
    }
}
