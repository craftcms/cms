<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Resolvers\Elements;

use BadMethodCallException;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Resolvers\ElementResolver;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Database\Query\Builder;

/**
 * @since 6.0.0
 */
class Entry extends ElementResolver
{
    /**
     * @internal
     *
     * @param  array<string, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    public static function resolveHistory(EntryElement $entry, array $arguments, mixed $context, ResolveInfo $info): array
    {
        if (empty($arguments['site']) && empty($arguments['siteId'])) {
            $arguments['siteId'] = $entry->siteId;
        }
        $arguments[$info->fieldName === 'drafts' ? 'draftOf' : 'revisionOf'] = $entry->id;

        $query = self::prepareElementQuery(null, $arguments, $context, $info);
        if ($entry->fieldId && $query instanceof EntryQuery) {
            $query->editable(null);
        }

        return $query->all();
    }

    /** @param array<string, mixed> $arguments */
    public static function prepareQuery(mixed $source, array $arguments, ?string $fieldName = null): mixed
    {
        // If this is the beginning of a resolver chain, start fresh
        if ($source === null) {
            $query = EntryElement::find();
            $pairs = GqlHelper::extractAllowedEntitiesFromSchema('read');

            if (! isset($pairs['sections']) && ! isset($pairs['nestedentryfields'])) {
                return ElementCollection::empty();
            }

            $query->where(function (Builder $query) use ($pairs): void {
                if (isset($pairs['sections'])) {
                    $sectionIds = collect($pairs['sections'])
                        ->map(fn (string $uid) => Sections::getSectionByUid($uid)?->id)
                        ->filter()
                        ->all();

                    if (! empty($sectionIds)) {
                        $query->orWhereIn('entries.sectionId', $sectionIds);
                    }
                }

                if (isset($pairs['nestedentryfields'])) {
                    $types = Fields::getNestedEntryFieldTypes()->flip();
                    $fieldIds = collect($pairs['nestedentryfields'])
                        ->map(function (string $uid) use ($types) {
                            $field = Fields::getFieldByUid($uid);

                            return $field && $types->has($field::class) ? $field->id : null;
                        })
                        ->filter()
                        ->all();

                    if (! empty($fieldIds)) {
                        // Only nested entries with an owner the schema could query
                        $query->orWhere(fn (Builder $query) => $query
                            ->whereIn('entries.fieldId', $fieldIds)
                            ->whereExists(ElementHelper::publicOwnerQuery(
                                'elements.id',
                                GqlHelper::canQueryDrafts(),
                                GqlHelper::canQueryRevisions(),
                                GqlHelper::canQueryInactiveElements(),
                            )));
                    }
                }
            });
            // If not, get the prepared element query
        } else {
            $query = $source->{$fieldName};
        }

        // If it's preloaded, it's preloaded.
        if (! $query instanceof ElementQueryInterface) {
            return $query;
        }

        foreach ($arguments as $key => $value) {
            try {
                $query->{$key}($value);
            } catch (BadMethodCallException $e) {
                if ($value !== null) {
                    throw $e;
                }
            }
        }

        // Limit authenticated queries to entries the user can view. Nested entries (except at the root level) are
        // left alone, as their visibility is determined by their owners.
        if (GqlHelper::getSchemaUser() && $query instanceof EntryQuery && ($source === null || ! $query->fieldId)) {
            $query->editable();
        }

        return $query;
    }
}
