<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Elements;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface as BaseElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Interfaces\Element as ElementInterface;
use CraftCms\Cms\Gql\Resolvers\ElementResolver;
use CraftCms\Cms\Gql\Types\ObjectType;
use CraftCms\Cms\Release\Models\Release;
use CraftCms\Cms\Release\Releases;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use CraftCms\Cms\User\Elements\User;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Support\Collection;
use Override;

/**
 * @since 6.0.0
 */
class Element extends ObjectType
{
    public function __construct(array $config)
    {
        if (! array_key_exists('interfaces', $config)) {
            $config['interfaces'] = [];
        }

        $config['interfaces'] = array_merge([ElementInterface::getType()], $config['interfaces']);

        parent::__construct($config);
    }

    #[Override]
    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        /** @var BaseElementInterface $source */
        $fieldName = $resolveInfo->fieldName;

        if ($fieldName === Gql::GRAPHQL_COUNT_FIELD && ! empty($arguments['field'])) {
            $linkField = self::countedLinkField($source, $arguments['field']);

            // Link fields hold one link, so count it from the field value, leaving out elements the schema can't query
            if ($linkField !== null) {
                $link = $source->getFieldValue((string) $linkField->handle);

                return $link instanceof LinkData && $link->getElement() !== null && Link::canQueryLinkedElementWithGql($link) ? 1 : 0;
            }

            return $source->getEagerLoadedElementCount($arguments['field']);
        }

        if (in_array($fieldName, ['prev', 'next'])) {
            // we need to prepare arguments for prev/next - otherwise registered argument handlers won't kick in for them
            /** @var ArgumentManager $argumentManager */
            $argumentManager = $context['argumentManager'] ?? new ArgumentManager;
            $arguments = $argumentManager->prepareArguments($arguments);

            // With no criteria, getPrev()/getNext() fall back to the cached sibling from the
            // (already-scoped) result set the element was populated from, so that's safe as-is.
            // Criteria rebuilds an entirely new query from scratch, so route that through this
            // type's own GQL resolver to keep it scoped to what the active schema can read.
            // Types that haven't declared a resolver keep the old, unscoped behavior.
            $resolverClass = empty($arguments) ? null : static::elementResolverClass();

            if ($resolverClass === null) {
                return $source->{'get'.ucfirst($fieldName)}(empty($arguments) ? false : $arguments);
            }

            // Match the query-building keys getPrev()/getNext() have always silently ignored
            // when given a plain criteria array (see Structurable::_getRelativeElement()), so this
            // doesn't newly enable arguments (like `orderBy`) that were previously no-ops here.
            $query = $resolverClass::prepareRootQuery(ElementHelper::cleanseQueryCriteria($arguments));

            if (! $query instanceof ElementQuery) {
                return null;
            }

            $query->siteId($source->siteId);

            return $source->{'get'.ucfirst($fieldName)}($query);
        }

        if ($fieldName === 'localized') {
            // Only return the elements for sites the schema can read, whether they were eager-loaded or not
            $allowedSiteIds = array_map(fn (Site $site): int => $site->id, GqlHelper::getAllowedSites());
            $localized = $source->{GqlHelper::getFieldNameWithAlias($resolveInfo, $source, $context)};

            // Scope a lazy query before it runs, so its elements’ prev/next siblings can’t be from other sites
            if ($localized instanceof ElementQueryInterface) {
                return $localized
                    ->siteId(array_values(array_diff($allowedSiteIds, [$source->siteId])))
                    ->all();
            }

            /** @var iterable<int, BaseElementInterface> $localized */
            $allowedSiteIds = array_flip($allowedSiteIds);

            return Collection::make($localized)
                ->filter(fn (BaseElementInterface $element): bool => isset($allowedSiteIds[$element->siteId]))
                ->values()
                ->all();
        }

        if ($fieldName === 'site') {
            return $source->getSite();
        }

        if ($fieldName === 'release') {
            if (! $source->draftId) {
                return null;
            }

            CacheDependencyCollector::addTags(Release::CACHE_TAG);

            return app(Releases::class)->releaseForDraft($source->draftId);
        }

        if ($fieldName === 'siteHandle') {
            return $source->getSite()->handle;
        }

        if ($fieldName === 'revisionNotes') {
            return $source->revisionNotes;
        }

        return parent::resolve($source, $arguments, $context, $resolveInfo);
    }

    /**
     * Returns the [[ElementResolver]] class that should be used to build a schema-scoped
     * element query for this type’s `prev` and `next` fields.
     *
     * Subclasses that add `prev`/`next` fields to their GraphQL interface (see
     * [[\CraftCms\Cms\Gql\Interfaces\Elements\Entry]] for an example) should override this to
     * return the [[ElementResolver]] class used to resolve their own top-level queries,
     * so element navigation stays scoped to what the active schema is allowed to read.
     *
     * Subclasses that don’t override this (the default) fall back to the unscoped
     * `getPrev()`/`getNext()` behavior, for backwards compatibility with element types
     * that predate this method.
     *
     * @return class-string<ElementResolver>|null
     */
    protected static function elementResolverClass(): ?string
    {
        return null;
    }

    /**
     * Returns the Link field a `_count` field counts on an element, if it counts one.
     *
     * Element types resolve their own handles, such as `drafts` or entries’ `authors`, before custom fields, unless
     * the handle has a provider prefix.
     */
    private static function countedLinkField(BaseElementInterface $source, string $handle): ?Link
    {
        if (str_contains($handle, ':')) {
            [$providerHandle, $fieldHandle] = explode(':', $handle, 2);
        } else {
            $providerHandle = null;
            $fieldHandle = $handle;

            $builtIn = match (true) {
                in_array($handle, ['descendants', 'children', 'ancestors', 'parent', 'localized', 'currentRevision', 'drafts', 'revisions', 'draftCreator', 'revisionCreator'], true) => true,
                in_array($handle, ['author', 'authors'], true) => $source instanceof Entry,
                in_array($handle, ['photo', 'addresses'], true) => $source instanceof User,
                $handle === 'uploader' => $source instanceof Asset,
                in_array($handle, ['owner', 'primaryOwner'], true) => $source instanceof NestedElementInterface,
                default => false,
            };

            if ($builtIn) {
                return null;
            }
        }

        $sourceLayout = $source->getFieldLayout();
        if ($sourceLayout === null) {
            return null;
        }

        // Match fields the way `eagerLoadingMap()` does: by handle (and provider) in any of the element type's layouts,
        // as long as the element's own layout has the same field
        foreach ($source::fieldLayouts(null) as $fieldLayout) {
            if ($providerHandle !== null && $fieldLayout->provider?->getHandle() !== $providerHandle) {
                continue;
            }

            $field = $fieldLayout->getFieldByHandle($fieldHandle);
            if (! $field instanceof Link) {
                continue;
            }

            $layoutField = $sourceLayout->getFieldByHandle((string) $field->handle);
            if ($layoutField instanceof Link && $layoutField->id === $field->id) {
                return $layoutField;
            }
        }

        return null;
    }
}
