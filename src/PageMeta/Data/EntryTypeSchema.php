<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta\Data;

use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\JsonLd\Vocabulary;

/**
 * An entry type’s JSON-LD settings: the schema.org type of its entries, and the fields that fill the type’s
 * properties. Open Graph tags read the same field mapping.
 *
 * @since 6.0.0
 */
readonly class EntryTypeSchema
{
    public const string DEFAULT_TYPE = 'Article';

    /**
     * @param  string  $type  The schema.org type, such as `Article`, `Recipe` or `FAQPage`. `WebPage` describes entries
     *                        as pages only.
     * @param  array<string, string>  $properties  Field handles, indexed by the schema.org property their values fill,
     *                                             such as `['description' => 'summary', 'image' => 'heroImage']`
     * @param  bool  $authors  Whether to publish the names of entries’ authors. It’s off by default, so names only
     *                         become public when an admin turns it on.
     */
    public function __construct(
        public string $type = self::DEFAULT_TYPE,
        public array $properties = [],
        public bool $authors = false,
    ) {}

    public static function forEntryType(EntryType $entryType): self
    {
        return self::fromConfig($entryType->schema);
    }

    /**
     * Reads the settings from an entry type’s config. Invalid values fall back to the defaults.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $type = is_string($config['type'] ?? null) ? $config['type'] : null;
        $properties = [];

        foreach (is_array($config['properties'] ?? null) ? $config['properties'] : [] as $property => $handle) {
            if (is_string($property) && self::isValidProperty($property) && is_string($handle) && $handle !== '') {
                $properties[$property] = $handle;
            }
        }

        return new self(
            type: $type !== null && app(Vocabulary::class)->hasType($type) ? $type : self::DEFAULT_TYPE,
            properties: $properties,
            authors: ($config['authors'] ?? false) === true,
        );
    }

    /**
     * Returns whether a name can be a schema.org property, such as `description` or `recipeIngredient`.
     */
    public static function isValidProperty(string $property): bool
    {
        return (bool) preg_match('/^[a-z][A-Za-z0-9]*$/', $property);
    }
}
