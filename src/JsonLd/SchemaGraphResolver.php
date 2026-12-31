<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\JsonLd\Data\SiteSchema;
use CraftCms\Cms\JsonLd\Events\SchemaGraphResolving;
use CraftCms\Cms\PageMeta\Breadcrumbs;
use CraftCms\Cms\PageMeta\Data\EntryTypeSchema;
use CraftCms\Cms\PageMeta\Data\PageImage;
use CraftCms\Cms\PageMeta\MappedFields;
use CraftCms\Cms\PageMeta\PageContext;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;

/**
 * Builds a page’s JSON-LD graph. Changes from `SchemaGraphResolving` listeners apply next, then templates’ changes.
 *
 * Listeners and templates choose nodes by these keys:
 *
 * - `identity`: the organization or person the site represents
 * - `website`: the site
 * - `webpage`: the page
 * - `breadcrumb`: the page’s breadcrumb trail
 * - `article`, and `author:0`, `author:1` and so on: the entry and its authors, when its schema type is an `Article`
 * - `mainEntity`: the entry as its schema type, when that isn’t an `Article` and the entry type maps fields to it
 *
 * @since 6.0.0
 */
readonly class SchemaGraphResolver
{
    public function __construct(
        private Breadcrumbs $breadcrumbs,
    ) {}

    /**
     * @param  list<array{0: 'add'|'merge'|'remove'|'disable', 1: mixed}>  $changes  The calls templates made. They
     *                                                                               apply after listeners
     */
    public function resolve(Site $site, ?ElementInterface $element, array $changes = []): SchemaGraph
    {
        $context = $this->context($site, $element);
        $graph = new SchemaGraph;

        $graph->set('identity', self::identity($context));
        $graph->set('website', self::website($context));
        $graph->set('webpage', self::webPage($context));

        if (count($context->breadcrumbs) > 1) {
            $graph->set('breadcrumb', self::breadcrumb($context));
        }

        if ($context->element !== null && $context->schemaTypeIs('Article')) {
            $graph->set('article', self::article($context, $context->element));

            if (! array_key_exists('author', $context->properties)) {
                foreach ($context->authors() as $i => $user) {
                    $graph->set("author:$i", [
                        '@type' => 'Person',
                        '@id' => $context->personNodeId($user),
                        'name' => SchemaContext::authorName($user),
                        'url' => $user->getUrl(),
                    ]);
                }
            }
        } elseif (
            $context->element !== null &&
            $context->properties !== [] &&
            ($type = $context->schemaType()) !== null &&
            ! $context->schemaTypeIs('WebPage')
        ) {
            // Types such as `Product`, `Event` and `Recipe` have required properties core can’t fill, so only add the
            // main entity when the entry type maps fields to it
            $graph->set('mainEntity', [
                '@type' => $type,
                '@id' => $context->pageNodeId(strtolower($type)),
                'name' => (string) $context->element,
                'url' => $context->pageUrl,
                'mainEntityOfPage' => SchemaContext::reference($context->webPageNodeId()),
                ...$context->properties,
            ]);
        }

        event(new SchemaGraphResolving($graph, $context));

        foreach ($changes as [$change, $argument]) {
            match ($change) {
                'add' => $graph->add((array) $argument),
                'merge' => $graph->merge(...(array) $argument),
                'remove' => $graph->remove((string) $argument),
                'disable' => $graph->clear(),
            };
        }

        return $graph;
    }

    /**
     * Returns the context Craft builds the page’s graph from.
     */
    private function context(Site $site, ?ElementInterface $element): SchemaContext
    {
        $entrySchema = $element instanceof Entry ? EntryTypeSchema::forEntryType($element->getType()) : null;

        return new SchemaContext(
            site: $site,
            element: $element,
            siteUrl: rtrim(Url::siteUrl(siteId: $site->id), '/').'/',
            // Use the site’s URL rather than the request’s host, which a client controls
            pageUrl: app(PageContext::class)->url($site, $element),
            siteSchema: SiteSchema::forSite($site),
            entrySchema: $entrySchema,
            properties: $element !== null ? array_map(self::jsonLdValue(...), MappedFields::forElement($element)) : [],
            breadcrumbs: $this->breadcrumbs->forElement($site, $element),
        );
    }

    /**
     * The organization or person the site represents, from the site’s settings.
     *
     * @return array<string, mixed>
     */
    private static function identity(SchemaContext $context): array
    {
        $schema = $context->siteSchema;
        $asset = $schema->logo !== null ? Asset::find()->uid($schema->logo)->siteId($context->site->id)->one() : null;
        $logo = $asset !== null ? PageImage::fromAsset($asset) : null;

        return [
            '@type' => $schema->type,
            '@id' => $context->identityNodeId(),
            'name' => $schema->name ?? $context->site->getName(),
            'url' => $context->siteUrl,
            $schema->isPerson() ? 'image' : 'logo' => $logo !== null ? SchemaContext::image($logo) : null,
            'sameAs' => $schema->sameAs !== [] ? $schema->sameAs : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function website(SchemaContext $context): array
    {
        return [
            '@type' => 'WebSite',
            '@id' => $context->siteNodeId('website'),
            'url' => $context->siteUrl,
            'name' => $context->site->getName(),
            'inLanguage' => $context->site->getLanguage(),
            'publisher' => SchemaContext::reference($context->identityNodeId()),
        ];
    }

    /**
     * The page itself. When the entry type’s schema type is a kind of page, such as `FAQPage`, the node uses that type
     * and the entry type’s mapped fields fill its properties.
     *
     * @return array<string, mixed>
     */
    private static function webPage(SchemaContext $context): array
    {
        $isPageType = $context->schemaTypeIs('WebPage');
        $image = $context->property('image');

        return [
            '@type' => $isPageType ? $context->schemaType() : 'WebPage',
            '@id' => $context->webPageNodeId(),
            'url' => $context->pageUrl,
            'inLanguage' => $context->site->getLanguage(),
            'name' => $context->element !== null ? (string) $context->element : null,
            'isPartOf' => SchemaContext::reference($context->siteNodeId('website')),
            'primaryImageOfPage' => is_array($image) && ($image['@type'] ?? null) === 'ImageObject' ? $image : null,
            'datePublished' => $context->element instanceof Entry ? $context->element->postDate : null,
            'dateModified' => $context->element?->dateUpdated,
            'breadcrumb' => count($context->breadcrumbs) > 1
                ? SchemaContext::reference($context->pageNodeId('breadcrumb'))
                : null,
            ...($isPageType ? $context->properties : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function breadcrumb(SchemaContext $context): array
    {
        $items = [];

        foreach ($context->breadcrumbs as $i => $crumb) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $crumb['name'],
                'item' => $crumb['url'],
            ];
        }

        return [
            '@type' => 'BreadcrumbList',
            '@id' => $context->pageNodeId('breadcrumb'),
            'itemListElement' => $items,
        ];
    }

    /**
     * An article, for entries whose schema type is `Article` or a subtype. The entry type’s mapped fields fill its
     * properties, and a field mapped to `author` replaces the entry’s authors.
     *
     * @return array<string, mixed>
     */
    private static function article(SchemaContext $context, ElementInterface $element): array
    {
        $authors = array_map(fn (User $user): array => SchemaContext::reference($context->personNodeId($user)), $context->authors());

        return [
            '@type' => $context->schemaType(),
            '@id' => $context->pageNodeId('article'),
            'headline' => (string) $element,
            'datePublished' => $element instanceof Entry ? $element->postDate : $element->dateCreated,
            'dateModified' => $element->dateUpdated,
            'inLanguage' => $context->site->getLanguage(),
            'mainEntityOfPage' => SchemaContext::reference($context->webPageNodeId()),
            'publisher' => SchemaContext::reference($context->identityNodeId()),
            'author' => $authors !== [] ? $authors : null,
            ...$context->properties,
        ];
    }

    /**
     * Returns a mapped field’s value, with any images as `ImageObject` nodes.
     */
    private static function jsonLdValue(mixed $value): mixed
    {
        return match (true) {
            $value instanceof PageImage => SchemaContext::image($value),
            is_array($value) => array_map(self::jsonLdValue(...), $value),
            default => $value,
        };
    }
}
