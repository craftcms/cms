<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\JsonLd\Data\SiteSchema;
use CraftCms\Cms\PageMeta\Data\EntryTypeSchema;
use CraftCms\Cms\PageMeta\Data\PageImage;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\User\Elements\User;

/**
 * The data Craft builds a page’s JSON-LD graph from, and the `@id`s its nodes use to reference each other.
 *
 * The `@id`s follow Yoast’s conventions, so other tools that use them can reference the same nodes:
 *
 * - `#organization`, `#website` and `#/schema/person/{uid}` on the site’s URL
 * - the page’s URL itself for its `WebPage`
 * - `#breadcrumb` and `#article` on the page’s URL
 *
 * @since 6.0.0
 */
readonly class SchemaContext
{
    /**
     * @param  ElementInterface|null  $element  The page’s element, or `null` for template routes
     * @param  string  $siteUrl  The site’s base URL, ending with a slash
     * @param  string  $pageUrl  The page’s URL
     * @param  EntryTypeSchema|null  $entrySchema  The JSON-LD settings of the entry’s type, or `null` when the
     *                                             page has no entry
     * @param  array<string, mixed>  $properties  The values of the fields the entry type maps to schema.org properties,
     *                                            indexed by property
     * @param  list<array{name: string, url: string}>  $breadcrumbs  The page’s breadcrumb trail, from the homepage to the page, or none
     */
    public function __construct(
        public Site $site,
        public ?ElementInterface $element,
        public string $siteUrl,
        public string $pageUrl,
        public SiteSchema $siteSchema,
        public ?EntryTypeSchema $entrySchema = null,
        public array $properties = [],
        public array $breadcrumbs = [],
    ) {}

    /**
     * Returns the schema.org type of the page’s entry, or `null` when the page has no entry.
     */
    public function schemaType(): ?string
    {
        return $this->entrySchema?->type;
    }

    /**
     * Returns whether the page’s entry has a schema type that’s the given type or one of its subtypes.
     */
    public function schemaTypeIs(string $type): bool
    {
        $schemaType = $this->schemaType();

        return $schemaType !== null && app(Vocabulary::class)->isA($schemaType, $type);
    }

    /**
     * Returns the value of a field mapped to a property, or `null` when no field is mapped to it or it has no value.
     */
    public function property(string $property): mixed
    {
        return $this->properties[$property] ?? null;
    }

    /**
     * Returns the `@id` of a node that’s the same on every page of the site, such as `website`.
     */
    public function siteNodeId(string $name): string
    {
        return "$this->siteUrl#$name";
    }

    /**
     * Returns the `@id` of a node that describes part of this page, such as `breadcrumb`.
     */
    public function pageNodeId(string $name): string
    {
        return "$this->pageUrl#$name";
    }

    /**
     * Returns the `@id` of the page’s `WebPage` node, which is the page’s URL.
     */
    public function webPageNodeId(): string
    {
        return $this->pageUrl;
    }

    /**
     * Returns the `@id` of the organization or person the site represents.
     */
    public function identityNodeId(): string
    {
        return $this->siteSchema->isPerson()
            ? $this->siteNodeId('/schema/person/identity')
            : $this->siteNodeId('organization');
    }

    /**
     * Returns the `@id` of a person node for a user, which uses their UID rather than their ID.
     */
    public function personNodeId(User $user): string
    {
        return $this->siteNodeId("/schema/person/$user->uid");
    }

    /**
     * Returns the page entry’s authors who have a name to publish. It returns none when the entry type doesn’t publish
     * authors.
     *
     * @return list<User>
     */
    public function authors(): array
    {
        if (! $this->element instanceof Entry || ! $this->entrySchema?->authors) {
            return [];
        }

        return array_values(array_filter($this->element->getAuthors(), fn (User $user): bool => self::authorName($user) !== null));
    }

    /**
     * Returns a user’s full name, or the name a `UserNameResolving` listener gives them. It never returns their
     * username, which can be their email address.
     */
    public static function authorName(User $user): ?string
    {
        $name = trim($user->getName());

        return $name !== '' && $name !== trim((string) $user->username) ? $name : null;
    }

    /**
     * Returns a property value that references another node.
     *
     * @return array{'@id': string}
     */
    public static function reference(string $id): array
    {
        return ['@id' => $id];
    }

    /**
     * Returns an image as an `ImageObject` node.
     *
     * @return array{'@type': 'ImageObject', url: string, width?: int, height?: int, caption?: string}
     */
    public static function image(PageImage $image): array
    {
        return array_filter([
            '@type' => 'ImageObject',
            'url' => $image->url,
            'width' => $image->width,
            'height' => $image->height,
            'caption' => $image->alt,
        ], fn (mixed $value): bool => $value !== null);
    }
}
