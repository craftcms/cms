<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\resolvers\elements;

use Craft;
use craft\db\QueryAbortedException;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\elements\ElementCollection;
use craft\elements\Entry as EntryElement;
use craft\gql\base\ElementResolver;
use craft\helpers\ElementHelper;
use craft\helpers\Gql as GqlHelper;
use GraphQL\Type\Definition\ResolveInfo;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
class Entry extends ElementResolver
{
    /**
     * @internal
     * @param array<string, mixed> $arguments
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

    public static function prepareQuery(mixed $source, array $arguments, ?string $fieldName = null): mixed
    {
        // If this is the beginning of a resolver chain, start fresh
        if ($source === null) {
            $query = EntryElement::find();
            $pairs = GqlHelper::extractAllowedEntitiesFromSchema('read');
            $condition = [];

            $sectionIds = self::sectionIds($pairs);
            if ($sectionIds !== []) {
                $condition[] = ['in', 'entries.sectionId', $sectionIds];
            }

            if (isset($pairs['nestedentryfields'])) {
                $fieldsService = Craft::$app->getFields();
                $types = array_flip($fieldsService->getNestedEntryFieldTypes());
                $fieldIds = array_filter(array_map(function (string $uid) use ($fieldsService, $types) {
                    $field = $fieldsService->getFieldByUid($uid);
                    return $field && isset($types[$field::class]) ? $field->id : null;
                }, $pairs['nestedentryfields']));
                if ($fieldIds !== []) {
                    // Only nested entries with an owner the schema could query
                    $condition[] = ['and', ['in', 'entries.fieldId', $fieldIds], ElementHelper::publicOwnerCondition(
                        'elements.id',
                        GqlHelper::canQueryDrafts(),
                        GqlHelper::canQueryRevisions(),
                        GqlHelper::canQueryInactiveElements(),
                    )];
                }
            }

            if (empty($condition)) {
                return ElementCollection::empty();
            }

            $query->andWhere(['or', ...$condition]);
        // If not, get the prepared element query
        } else {
            $query = $source->$fieldName;
        }

        // If it's preloaded, it's preloaded.
        if (!$query instanceof ElementQuery) {
            return $query;
        }

        // A field’s nested entries are left alone (except at the root level), as their visibility is determined by
        // their owners. `fieldId` is an argument too, so this is checked before the arguments are applied.
        $nested = $source !== null && $query instanceof EntryQuery && $query->fieldId;

        // Other fields’ entries are limited to the schema’s sections, like they are when they’re eager-loaded,
        // and to nested entries within entries in those sections, which their owners’ fields return anyway
        // (such as the entries within a CKEditor field’s content)
        if ($source !== null && !$nested && $query instanceof EntryQuery) {
            $sectionIds = self::sectionIds(GqlHelper::extractAllowedEntitiesFromSchema('read'));
            if ($sectionIds === []) {
                return ElementCollection::empty();
            }

            $query->andWhere(['or',
                ['in', 'entries.sectionId', $sectionIds],
                ['and', ['not', ['entries.fieldId' => null]], ElementHelper::publicOwnerCondition(
                    'elements.id',
                    GqlHelper::canQueryDrafts(),
                    GqlHelper::canQueryRevisions(),
                    GqlHelper::canQueryInactiveElements(),
                    sectionIds: $sectionIds,
                )],
            ]);
        }

        static::applyArguments($query, $arguments);

        // Limit authenticated queries to entries the user can view, and nested entries to those within them
        if (GqlHelper::getSchemaUser() && $query instanceof EntryQuery && !$nested) {
            $sectionIds = self::sectionIds(GqlHelper::extractAllowedEntitiesFromSchema('read'));
            if ($sectionIds === []) {
                return ElementCollection::empty();
            }

            try {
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
                    ->prepareSubquery()
                    ->select(['elements.id'])
                    ->orderBy(null)
                    ->limit(null)
                    ->offset(null);
            } catch (QueryAbortedException) {
                return ElementCollection::empty();
            }

            $query->andWhere(['or',
                ['in', 'elements.id', $viewableIds],
                ['and', ['not', ['entries.fieldId' => null]], ElementHelper::publicOwnerCondition(
                    'elements.id',
                    GqlHelper::canQueryDrafts(),
                    GqlHelper::canQueryRevisions(),
                    GqlHelper::canQueryInactiveElements(),
                    sectionIds: $sectionIds,
                    ownerIds: $viewableIds,
                )],
            ]);
        }

        return $query;
    }

    /**
     * Returns the IDs of the sections the schema allows.
     *
     * @param array<string,string[]> $pairs The entities the schema allows, indexed by type
     * @return int[]
     */
    private static function sectionIds(array $pairs): array
    {
        $entriesService = Craft::$app->getEntries();

        return array_values(array_filter(array_map(
            fn (string $uid) => $entriesService->getSectionByUid($uid)?->id,
            $pairs['sections'] ?? [],
        )));
    }
}
