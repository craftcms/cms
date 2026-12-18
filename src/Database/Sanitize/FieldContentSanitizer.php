<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use CraftCms\Cms\Database\Sanitize\Contracts\SanitizerInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Json;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Override;

/**
 * Removes the values of fields that hold sensitive data.
 *
 * A field holds sensitive data where a field layout marks it so, or, where the layout doesn’t say, when the field
 * has “This field contains sensitive data” turned on. Values are removed from every element, draft, revision, and
 * nested element. Values are found by the layout elements that use the fields now, and those recorded in
 * `changedfields` for sensitive fields. A value stored under a layout element that was removed before change
 * tracking recorded it isn’t found. Relation fields also lose their links in the `relations` table, except for
 * elements whose field layouts use them only unmarked. Fields that store their values anywhere else aren’t affected.
 *
 * @since 6.0.0
 */
class FieldContentSanitizer implements SanitizerInterface
{
    #[Override]
    public static function displayName(): string
    {
        return 'Custom fields';
    }

    #[Override]
    public function operations(SanitizeContext $context): array
    {
        $fields = $this->fieldRows($context);
        $handles = array_unique(array_values(array_intersect_key(
            array_column($fields, 'handle', 'uid'),
            array_flip(array_values($this->layoutElementUids($context, $fields))),
        )));
        sort($handles);

        return array_map(fn (string $handle): string => "Remove the values of the $handle field", $handles);
    }

    #[Override]
    public function sanitize(SanitizeContext $context): void
    {
        $fields = $this->fieldRows($context);
        $uids = $this->layoutElementUids($context, $fields);

        foreach (array_keys($uids) as $uid) {
            $context->connection->table(Table::ELEMENTS_SITES)
                ->whereJsonContainsKey("content->$uid")
                ->update(['content' => $this->contentWithoutKey($context, $uid)]);
        }

        if ($uids === [] || ! $context->hasTable(Table::RELATIONS)) {
            return;
        }

        // Links don’t record their layout element, so they’re kept by their source elements’ field layouts
        $unmarkedLayoutIds = $this->unmarkedLayoutIds($context, $fields);

        foreach (array_unique(array_values($uids)) as $fieldUid) {
            $context->connection->table(Table::RELATIONS)
                ->where('fieldId', $fields[$fieldUid]['id'])
                ->when(isset($unmarkedLayoutIds[$fieldUid]), fn (Builder $query): Builder => $query->whereNotIn(
                    'sourceId',
                    fn (Builder $query): Builder => $query->select('id')
                        ->from(Table::ELEMENTS)
                        ->whereIn('fieldLayoutId', $unmarkedLayoutIds[$fieldUid]),
                ))
                ->delete();
        }
    }

    /**
     * Returns every field, indexed by UID, with whether it’s sensitive.
     *
     * Soft-deleted fields are included, since their values can still be in element content.
     *
     * @return array<string, array{id: int, uid: string, handle: string, sensitive: bool}>
     */
    private function fieldRows(SanitizeContext $context): array
    {
        if (! $context->connection->getSchemaBuilder()->hasColumn(Table::FIELDS, 'sensitive')) {
            return [];
        }

        return $context->connection->table(Table::FIELDS)
            ->get(['id', 'uid', 'handle', 'sensitive'])
            ->mapWithKeys(fn (object $row): array => [(string) $row->uid => [
                'id' => (int) $row->id,
                'uid' => (string) $row->uid,
                'handle' => (string) $row->handle,
                'sensitive' => (bool) $row->sensitive,
            ]])
            ->all();
    }

    /**
     * Returns the UIDs of the layout elements whose values should be removed, which key their values in element
     * content, mapped to their fields’ UIDs.
     *
     * Layout elements that sensitive fields were removed from are found through `changedfields`, since element
     * content keeps their values until the element is saved again.
     *
     * @param  array<string, array{id: int, uid: string, handle: string, sensitive: bool}>  $fields
     * @return array<string, string>
     */
    private function layoutElementUids(SanitizeContext $context, array $fields): array
    {
        if ($fields === []) {
            return [];
        }

        /** @var array<string, array{fieldUid: string, sensitive: bool}> $layoutElements */
        $layoutElements = [];

        foreach ($context->connection->table(Table::FIELDLAYOUTS)->pluck('config') as $config) {
            $this->collectLayoutElements(Json::decode($config), $fields, $layoutElements);
        }

        $uids = array_map(
            fn (array $layoutElement): string => $layoutElement['fieldUid'],
            array_filter($layoutElements, fn (array $layoutElement): bool => $layoutElement['sensitive']),
        );

        $sensitiveFields = array_filter($fields, fn (array $field): bool => $field['sensitive']);

        if ($sensitiveFields !== [] && $context->hasTable(Table::CHANGEDFIELDS)) {
            $fieldUidsById = array_column($sensitiveFields, 'uid', 'id');
            $changed = $context->connection->table(Table::CHANGEDFIELDS)
                ->whereIn('fieldId', array_keys($fieldUidsById))
                ->distinct()
                ->get(['fieldId', 'layoutElementUid']);

            foreach ($changed as $row) {
                $uid = $row->layoutElementUid;

                // a layout that still has the element decides for itself
                if (is_string($uid) && $uid !== '0' && ! isset($layoutElements[$uid])) {
                    $uids[$uid] = $fieldUidsById[(int) $row->fieldId];
                }
            }
        }

        return $uids;
    }

    /**
     * Returns the IDs of the field layouts that use each field only unmarked, indexed by the fields’ UIDs.
     *
     * @param  array<string, array{id: int, uid: string, handle: string, sensitive: bool}>  $fields
     * @return array<string, int[]>
     */
    private function unmarkedLayoutIds(SanitizeContext $context, array $fields): array
    {
        $layoutIds = [];

        foreach ($context->connection->table(Table::FIELDLAYOUTS)->get(['id', 'config']) as $layout) {
            $layoutElements = [];
            $this->collectLayoutElements(Json::decode($layout->config), $fields, $layoutElements);
            $sensitive = [];

            foreach ($layoutElements as $layoutElement) {
                $sensitive[$layoutElement['fieldUid']] = ($sensitive[$layoutElement['fieldUid']] ?? false) || $layoutElement['sensitive'];
            }

            foreach (array_keys(array_filter($sensitive, fn (bool $isSensitive): bool => ! $isSensitive)) as $fieldUid) {
                $layoutIds[$fieldUid][] = (int) $layout->id;
            }
        }

        return $layoutIds;
    }

    /**
     * @param  array<string, array{id: int, uid: string, handle: string, sensitive: bool}>  $fields
     * @param  array<string, array{fieldUid: string, sensitive: bool}>  $layoutElements
     */
    private function collectLayoutElements(mixed $config, array $fields, array &$layoutElements): void
    {
        if (! is_array($config)) {
            return;
        }

        if (
            isset($config['fieldUid'], $config['uid']) &&
            is_string($config['uid']) &&
            is_string($config['fieldUid']) &&
            isset($fields[$config['fieldUid']])
        ) {
            $layoutElements[$config['uid']] = [
                'fieldUid' => $config['fieldUid'],
                'sensitive' => is_bool($config['sensitive'] ?? null)
                    ? $config['sensitive']
                    : $fields[$config['fieldUid']]['sensitive'],
            ];
        }

        foreach ($config as $value) {
            $this->collectLayoutElements($value, $fields, $layoutElements);
        }
    }

    private function contentWithoutKey(SanitizeContext $context, string $key): ExpressionContract
    {
        $connection = $context->connection;
        $grammar = $connection->getQueryGrammar();
        $column = $grammar->wrap('content');

        if ($connection->isPgsql()) {
            return new Expression(sprintf('%s - %s', $column, $grammar->quoteString($key)));
        }

        $path = $grammar->quoteString(sprintf('$."%s"', $key));

        return new Expression($connection->isMysql()
            ? "JSON_REMOVE($column, $path)"
            : "json_remove($column, $path)");
    }
}
