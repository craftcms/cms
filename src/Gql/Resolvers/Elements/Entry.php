<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Resolvers\Elements;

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
                $sectionIds = self::sectionIds($pairs);

                if ($sectionIds !== []) {
                    $query->orWhereIn('entries.sectionId', $sectionIds);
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

        // A field’s nested entries are left alone (except at the root level), as their visibility is determined by
        // their owners. `fieldId` is an argument too, so this is checked before the arguments are applied.
        $nested = $source !== null && $query instanceof EntryQuery && $query->fieldId;

        // Other fields’ entries are limited to the schema’s sections, like they are when they’re eager-loaded,
        // and to nested entries within entries in those sections, which their owners’ fields return anyway
        // (such as the entries within a CKEditor field’s content)
        if ($source !== null && ! $nested && $query instanceof EntryQuery) {
            $sectionIds = self::sectionIds(GqlHelper::extractAllowedEntitiesFromSchema('read'));

            if ($sectionIds === []) {
                return ElementCollection::empty();
            }

            $query->where(fn (Builder $query) => $query
                ->whereIn('entries.sectionId', $sectionIds)
                ->orWhere(fn (Builder $query) => $query
                    ->whereNotNull('entries.fieldId')
                    ->whereExists(ElementHelper::publicOwnerQuery(
                        'elements.id',
                        GqlHelper::canQueryDrafts(),
                        GqlHelper::canQueryRevisions(),
                        GqlHelper::canQueryInactiveElements(),
                        sectionIds: $sectionIds,
                    ))));
        }

        static::applyArguments($query, $arguments);

        // Limit authenticated queries to entries the user can view, and nested entries to those within them
        if (GqlHelper::getSchemaUser() && $query instanceof EntryQuery && ! $nested) {
            $sectionIds = self::sectionIds(GqlHelper::extractAllowedEntitiesFromSchema('read'));

            if ($sectionIds === []) {
                return ElementCollection::empty();
            }

            $viewableIds = EntryElement::find()
                ->sectionId($sectionIds)
                ->editable()
                ->site('*')
                // Any status, including archived, which `status(null)` leaves out
                ->status([EntryElement::STATUS_ENABLED, EntryElement::STATUS_DISABLED, EntryElement::STATUS_ARCHIVED])
                ->drafts(null)
                ->provisionalDrafts(null)
                ->revisions(null)
                ->trashed(null)
                ->toBase()
                ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select', 'order'])
                ->select('elements.id');

            $query->where(fn (Builder $query) => $query
                ->whereIn('elements.id', $viewableIds)
                ->orWhere(fn (Builder $query) => $query
                    ->whereNotNull('entries.fieldId')
                    ->whereExists(ElementHelper::publicOwnerQuery(
                        'elements.id',
                        GqlHelper::canQueryDrafts(),
                        GqlHelper::canQueryRevisions(),
                        GqlHelper::canQueryInactiveElements(),
                        sectionIds: $sectionIds,
                        ownerIds: $viewableIds,
                    ))));
        }

        return $query;
    }

    /**
     * Returns the IDs of the sections the schema allows.
     *
     * @param  array<string, list<string>>  $pairs  The entities the schema allows, indexed by type
     * @return list<int>
     */
    private static function sectionIds(array $pairs): array
    {
        return collect($pairs['sections'] ?? [])
            ->map(fn (string $uid) => Sections::getSectionByUid($uid)?->id)
            ->filter()
            ->values()
            ->all();
    }
}
