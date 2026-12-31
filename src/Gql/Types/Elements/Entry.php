<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Elements;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Gql\Gql as GqlService;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Interfaces\Elements\Entry as EntryInterface;
use CraftCms\Cms\Gql\Resolvers\Elements\Entry as EntryResolver;
use CraftCms\Cms\JsonLd\SchemaGraphResolver;
use CraftCms\Cms\OpenGraph\Rendering\OpenGraphTags;
use CraftCms\Cms\PageMeta\Breadcrumbs;
use CraftCms\Cms\PageMeta\PageMetaAccess;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Facades\Gate;
use Override;

/**
 * @since 6.0.0
 */
class Entry extends Element
{
    public function __construct(array $config)
    {
        $config['interfaces'] = [
            EntryInterface::getType(),
        ];

        parent::__construct($config);
    }

    #[Override]
    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        /** @var EntryElement $source */
        $fieldName = $resolveInfo->fieldName;

        $value = match ($fieldName) {
            'sectionId' => $source->sectionId,
            'fieldId' => $source->fieldId,
            'ownerId' => $source->ownerId,
            'sortOrder' => $source->sortOrder,
            'typeId' => $source->getTypeId(),
            'sourceId' => $source->getCanonicalId(),
            'sourceUid' => $source->getCanonicalUid(),
            'section' => $source->getSection(),
            'type' => $source->getType(),
            'sectionHandle' => $source->getSection()?->handle,
            'fieldHandle' => $source->getField()?->handle,
            'typeHandle' => $source->getType()->handle,
            'draftName', 'draftNotes' => $source->getIsDraft() ? $source->{$fieldName} : null,
            'draftCreator' => $source->getIsDraft() ? $source->getDraftCreator() : null,
            'revisionCreator' => $source->getIsRevision() ? $source->getRevisionCreator() : null,
            'jsonLd', 'breadcrumbs', 'openGraph' => self::pageMeta($source, $fieldName),
            'drafts', 'revisions' => $resolveInfo->operation->operation === 'mutation'
                && Type::getNamedType($resolveInfo->returnType) === EntryInterface::getType()
                && ! $source->hasEagerLoadedElements($fieldName)
                ? EntryResolver::resolveHistory($source, $arguments, $context, $resolveInfo)
                : parent::resolve($source, $arguments, $context, $resolveInfo),
            default => parent::resolve($source, $arguments, $context, $resolveInfo),
        };

        // Related entries that are eager-loaded via the entry’s own eager-loading map don’t go through the entry
        // resolver, so limit them to what an authenticated user can view here
        if (
            in_array($fieldName, ['parent', 'ancestors', 'children', 'descendants', 'currentRevision', 'drafts', 'revisions'], true) &&
            ($user = GqlHelper::getSchemaUser())
        ) {
            $gate = Gate::forUser($user);

            if ($value instanceof ElementInterface) {
                return $gate->allows('view', $value) ? $value : null;
            }

            if (is_iterable($value)) {
                $viewable = [];

                foreach ($value as $element) {
                    if ($gate->allows('view', $element)) {
                        $viewable[] = $element;
                    }
                }

                return $viewable;
            }
        }

        return $value;
    }

    /**
     * Resolves the `jsonLd`, `breadcrumbs` and `openGraph` fields, limited to the elements and fields the schema can
     * query.
     */
    private static function pageMeta(EntryElement $entry, string $fieldName): mixed
    {
        // Without a URL, the page’s URL would be the GraphQL endpoint’s
        if ($entry->getUrl() === null) {
            return $fieldName === 'jsonLd' ? null : [];
        }

        return app(PageMetaAccess::class)->forSchema(app(GqlService::class)->getActiveSchema(), fn (): mixed => match ($fieldName) {
            'jsonLd' => app(SchemaGraphResolver::class)->resolve($entry->getSite(), $entry)->toJson(),
            'breadcrumbs' => app(Breadcrumbs::class)->forElement($entry->getSite(), $entry),
            default => OpenGraphTags::forElement($entry),
        });
    }

    /**
     * {@inheritdoc}
     */
    protected static function elementResolverClass(): ?string
    {
        return EntryResolver::class;
    }
}
