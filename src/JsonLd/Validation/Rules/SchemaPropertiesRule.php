<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd\Validation\Rules;

use Closure;
use CraftCms\Cms\JsonLd\Vocabulary;
use CraftCms\Cms\PageMeta\Data\EntryTypeSchema;
use Illuminate\Contracts\Validation\ValidationRule;

use function CraftCms\Cms\t;

/**
 * Validates the keys of a property mapping: each one must be a schema.org property name that the given type has.
 *
 * @since 6.0.0
 */
class SchemaPropertiesRule implements ValidationRule
{
    /**
     * @param  string  $type  The schema.org type the properties belong to. An unknown type only gets its property names
     *                        checked, since `SchemaTypeRule` reports the type itself.
     */
    public function __construct(
        public string $type,
    ) {}

    #[\Override]
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $vocabulary = app(Vocabulary::class);

        foreach (array_keys((array) $value) as $property) {
            if (! is_string($property) || ! EntryTypeSchema::isValidProperty($property)) {
                $fail(t('{property} isn’t a schema.org property name.', ['property' => $property]));
            } elseif ($vocabulary->hasType($this->type) && ! $vocabulary->hasProperty($this->type, $property)) {
                $fail(t('{type} doesn’t have a {property} property.', ['type' => $this->type, 'property' => $property]));
            }
        }
    }
}
