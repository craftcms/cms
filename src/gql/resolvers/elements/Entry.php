<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\resolvers\elements;

use Craft;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\elements\ElementCollection;
use craft\elements\Entry as EntryElement;
use craft\gql\base\ElementResolver;
use craft\helpers\ElementHelper;
use craft\helpers\Gql as GqlHelper;
use GraphQL\Type\Definition\ResolveInfo;
use yii\base\UnknownMethodException;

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

            if (isset($pairs['sections'])) {
                $entriesService = Craft::$app->getEntries();
                $sectionIds = array_filter(array_map(
                    fn (string $uid) => $entriesService->getSectionByUid($uid)?->id,
                    $pairs['sections'],
                ));
                if ($sectionIds !== []) {
                    $condition[] = ['in', 'entries.sectionId', $sectionIds];
                }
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

        foreach ($arguments as $key => $value) {
            try {
                $query->$key($value);
            } catch (UnknownMethodException $e) {
                if ($value !== null) {
                    throw $e;
                }
            }
        }

        // Limit authenticated queries to entries the user can view. Nested entries (except at the root level) are
        // left alone, as their visibility is determined by their owners.
        if (GqlHelper::getSchemaUser() && $query instanceof EntryQuery && ($source === null || !$query->fieldId)) {
            $query->editable();
        }

        return $query;
    }
}
