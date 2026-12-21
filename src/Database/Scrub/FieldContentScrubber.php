<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub;

use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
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
 * elements whose field layouts use them only unmarked. Scrubbed field instances also lose their `fieldreferences`
 * rows. Generated fields’ values are removed too, since their templates can copy sensitive values. Fields that store their values anywhere else aren’t affected.
 *
 * @since 6.0.0
 */
class FieldContentScrubber implements ScrubberInterface
{
    #[Override]
    public static function displayName(): string
    {
        return 'Custom fields';
    }

    #[Override]
    public function operations(ScrubContext $context): array
    {
        $fields = $this->fieldRows($context);
        $operations = [];

        foreach ($this->layoutElementUids($context, $fields) as ['fieldUid' => $fieldUid, 'handle' => $handle]) {
            $fieldHandle = $fields[$fieldUid]['handle'];
            $operations[] = $handle !== null && $handle !== $fieldHandle
                ? "Remove the values of the $fieldHandle field (as $handle)"
                : "Remove the values of the $fieldHandle field";
        }

        $operations = array_values(array_unique($operations));
        sort($operations);

        if ($this->generatedFieldUids($context) !== []) {
            $operations[] = 'Remove the values of generated fields, which can copy sensitive values';
        }

        return $operations;
    }

    #[Override]
    public function scrub(ScrubContext $context): void
    {
        $fields = $this->fieldRows($context);
        $uids = $this->layoutElementUids($context, $fields);

        // Generated fields' templates can copy any field's value, so they're all removed
        foreach ([...array_keys($uids), ...$this->generatedFieldUids($context)] as $uid) {
            $context->connection->table(Table::ELEMENTS_SITES)
                ->whereJsonContainsKey("content->$uid")
                ->update(['content' => $this->contentWithoutKey($context, $uid)]);
        }

        if ($uids !== [] && $context->hasTable(Table::FIELDREFERENCES)) {
            $context->connection->table(Table::FIELDREFERENCES)
                ->whereIn('fieldInstanceUid', array_keys($uids))
                ->delete();
        }

        if ($uids === [] || ! $context->hasTable(Table::RELATIONS)) {
            return;
        }

        // Links don’t record their layout element, so they’re kept by their source elements’ field layouts
        $unmarkedLayoutIds = $this->unmarkedLayoutIds($context, $fields);

        foreach (array_unique(array_column($uids, 'fieldUid')) as $fieldUid) {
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
    private function fieldRows(ScrubContext $context): array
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
     * Returns the layout elements whose values should be removed, indexed by their UIDs, which key their values in
     * element content, with their fields’ UIDs and the handles the layouts give the fields.
     *
     * Layout elements that sensitive fields were removed from are found through `changedfields`, since element
     * content keeps their values until the element is saved again. Their handles aren’t known. A layout element UID
     * that several layouts share, as merging entry types leaves behind, is removed if any of them marks it.
     *
     * @param  array<string, array{id: int, uid: string, handle: string, sensitive: bool}>  $fields
     * @return array<string, array{fieldUid: string, handle: string|null}>
     */
    private function layoutElementUids(ScrubContext $context, array $fields): array
    {
        if ($fields === []) {
            return [];
        }

        /** @var array<string, array{fieldUid: string, handle: string|null, sensitive: bool}> $layoutElements */
        $layoutElements = [];

        foreach ($context->connection->table(Table::FIELDLAYOUTS)->pluck('config') as $config) {
            $this->collectLayoutElements(Json::decode($config), $fields, $layoutElements);
        }

        $uids = array_map(
            fn (array $layoutElement): array => ['fieldUid' => $layoutElement['fieldUid'], 'handle' => $layoutElement['handle']],
            array_filter($layoutElements, fn (array $layoutElement): bool => $layoutElement['sensitive']),
        );

        // Fields marked sensitive only in some layouts are included too, since a removed element's mark isn't known
        $sensitiveFieldUids = array_column($uids, 'fieldUid', 'fieldUid');
        $sensitiveFields = array_filter($fields, fn (array $field): bool => $field['sensitive'] || isset($sensitiveFieldUids[$field['uid']]));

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
                    $uids[$uid] = ['fieldUid' => $fieldUidsById[(int) $row->fieldId], 'handle' => null];
                }
            }
        }

        return $uids;
    }

    /**
     * Returns the UIDs of every field layout's generated fields, which key their values in element content.
     *
     * @return list<string>
     */
    private function generatedFieldUids(ScrubContext $context): array
    {
        if (! $context->hasTable(Table::FIELDLAYOUTS)) {
            return [];
        }

        $uids = [];

        foreach ($context->connection->table(Table::FIELDLAYOUTS)->pluck('config') as $config) {
            foreach (Json::decode($config)['generatedFields'] ?? [] as $field) {
                if (is_string($field['uid'] ?? null)) {
                    $uids[$field['uid']] = true;
                }
            }
        }

        return array_keys($uids);
    }

    /**
     * Returns the IDs of the field layouts that use each field only unmarked, indexed by the fields’ UIDs.
     *
     * @param  array<string, array{id: int, uid: string, handle: string, sensitive: bool}>  $fields
     * @return array<string, int[]>
     */
    private function unmarkedLayoutIds(ScrubContext $context, array $fields): array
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
     * @param  array<string, array{fieldUid: string, handle: string|null, sensitive: bool}>  $layoutElements
     */
    private function collectLayoutElements(mixed $config, array $fields, array &$layoutElements): void
    {
        // Conditions are skipped, since their rules also record field UIDs.
        if (! is_array($config) || isset($config['class'])) {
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
                'handle' => is_string($config['handle'] ?? null) && $config['handle'] !== '' ? $config['handle'] : null,
                'sensitive' => ($layoutElements[$config['uid']]['sensitive'] ?? false) || (is_bool($config['sensitive'] ?? null)
                    ? $config['sensitive']
                    : $fields[$config['fieldUid']]['sensitive']),
            ];
        }

        foreach ($config as $value) {
            $this->collectLayoutElements($value, $fields, $layoutElements);
        }
    }

    private function contentWithoutKey(ScrubContext $context, string $key): ExpressionContract
    {
        $connection = $context->connection;
        $grammar = $connection->getQueryGrammar();
        $column = $grammar->wrap('content');

        if ($connection->isPgsql()) {
            return new Expression(sprintf('%s - %s', $column, $connection->escape($key)));
        }

        $path = $connection->escape(sprintf('$."%s"', $key));

        return new Expression($connection->isMysql()
            ? "JSON_REMOVE($column, $path)"
            : "json_remove($column, $path)");
    }
}
