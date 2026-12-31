<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd;

use CraftCms\Cms\Support\CmsAssets;
use Illuminate\Container\Attributes\Singleton;

/**
 * The schema.org vocabulary: its types, each type’s parent types, and the properties each type can have.
 *
 * `composer generate-schema-org` builds it from a schema.org release, and `craftcms/cms-assets` ships it. It includes
 * schema.org’s pending and extension types. It leaves out data types, such as `Text`, and the types and properties
 * schema.org has superseded.
 *
 * @since 6.0.0
 */
#[Singleton]
class Vocabulary
{
    /**
     * @var array<string, array{0: list<string>, 1: list<string>}>|null Parent types and own properties, by type
     */
    private ?array $types = null;

    /**
     * @var array<string, list<string>> Every type each type is a subtype of, including itself
     */
    private array $ancestors = [];

    /**
     * Returns every type’s name, alphabetically.
     *
     * @return list<string>
     */
    public function types(): array
    {
        return array_keys($this->load());
    }

    public function hasType(string $type): bool
    {
        return isset($this->load()[$type]);
    }

    /**
     * Returns whether a type is the given type or one of its subtypes, at any depth. `LocalBusiness` is an
     * `Organization`, for example, and `BlogPosting` is an `Article`.
     */
    public function isA(string $type, string $ancestor): bool
    {
        return in_array($ancestor, $this->ancestors($type), true);
    }

    /**
     * Returns the type and every type it’s a subtype of, nearest first, or none if it isn’t in the vocabulary.
     *
     * @return list<string>
     */
    public function ancestors(string $type): array
    {
        if (isset($this->ancestors[$type])) {
            return $this->ancestors[$type];
        }

        $types = $this->load();

        if (! isset($types[$type])) {
            return [];
        }

        $ancestors = [$type];

        // Search breadth first so nearer types come first. Types such as `LocalBusiness` have several parents
        for ($i = 0; $i < count($ancestors); $i++) {
            foreach ($types[$ancestors[$i]][0] as $parent) {
                if (! in_array($parent, $ancestors, true)) {
                    $ancestors[] = $parent;
                }
            }
        }

        return $this->ancestors[$type] = $ancestors;
    }

    /**
     * Returns the properties a type can have, including those of the types it’s a subtype of, alphabetically.
     *
     * @return list<string>
     */
    public function properties(string $type): array
    {
        $types = $this->load();
        $properties = [];

        foreach ($this->ancestors($type) as $ancestor) {
            array_push($properties, ...$types[$ancestor][1]);
        }

        $properties = array_values(array_unique($properties));
        sort($properties);

        return $properties;
    }

    /**
     * Returns whether a type can have a property, directly or through a type it’s a subtype of.
     */
    public function hasProperty(string $type, string $property): bool
    {
        $types = $this->load();

        return array_any($this->ancestors($type), fn (string $ancestor): bool => in_array($property, $types[$ancestor][1], true));
    }

    /**
     * @return array<string, array{0: list<string>, 1: list<string>}>
     */
    private function load(): array
    {
        if ($this->types === null) {
            /** @var array{version: string, types: array<string, array{0: list<string>, 1: list<string>}>} $vocabulary */
            $vocabulary = require CmsAssets::resourcesPath('schema-org/vocabulary.php');
            $this->types = $vocabulary['types'];
        }

        return $this->types;
    }
}
