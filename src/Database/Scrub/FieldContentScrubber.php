<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub;

use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Json;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Query\Expression;
use Override;

/**
 * Removes the values of fields that have “Scrub this field’s values” turned on.
 *
 * Values are removed from every element, draft, revision, and nested element. Values are found by
 * the layout elements that use the fields now, and those recorded in `changedfields`. A value stored
 * under a layout element that was removed before change tracking recorded it isn’t found. Fields
 * that store their values outside `elements_sites.content` aren’t affected.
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
        $handles = $this->scrubbedFields($context);

        if ($handles === []) {
            return [];
        }

        return array_map(fn (string $handle): string => "Remove the values of the $handle field", array_values($handles));
    }

    #[Override]
    public function scrub(ScrubContext $context): void
    {
        $fields = $this->scrubbedFieldRows($context);

        if ($fields === []) {
            return;
        }

        foreach ($this->layoutElementUids($context, $fields) as $uid) {
            $context->connection->table(Table::ELEMENTS_SITES)
                ->whereJsonContainsKey("content->$uid")
                ->update(['content' => $this->contentWithoutKey($context, $uid)]);
        }
    }

    /**
     * Returns the handles of fields that should be scrubbed, indexed by UID.
     *
     * Soft-deleted fields are included, since their values can still be in element content.
     *
     * @return array<string, string>
     */
    private function scrubbedFields(ScrubContext $context): array
    {
        return array_column($this->scrubbedFieldRows($context), 'handle', 'uid');
    }

    /**
     * @return list<array{id: int, uid: string, handle: string}>
     */
    private function scrubbedFieldRows(ScrubContext $context): array
    {
        if (! $context->connection->getSchemaBuilder()->hasColumn(Table::FIELDS, 'scrub')) {
            return [];
        }

        return $context->connection->table(Table::FIELDS)
            ->where('scrub', true)
            ->orderBy('handle')
            ->get(['id', 'uid', 'handle'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'uid' => (string) $row->uid, 'handle' => (string) $row->handle])
            ->all();
    }

    /**
     * Returns the UIDs of the layout elements that use the given fields, which key their values in element content.
     *
     * Layout elements the fields were removed from are found through `changedfields`, since element
     * content keeps their values until the element is saved again.
     *
     * @param  list<array{id: int, uid: string, handle: string}>  $fields
     * @return list<string>
     */
    private function layoutElementUids(ScrubContext $context, array $fields): array
    {
        $fieldUids = array_column($fields, 'uid');
        $uids = [];

        foreach ($context->connection->table(Table::FIELDLAYOUTS)->pluck('config') as $config) {
            $this->collectLayoutElementUids(Json::decode($config), $fieldUids, $uids);
        }

        if ($context->hasTable(Table::CHANGEDFIELDS)) {
            $changedUids = $context->connection->table(Table::CHANGEDFIELDS)
                ->whereIn('fieldId', array_column($fields, 'id'))
                ->distinct()
                ->pluck('layoutElementUid');

            foreach ($changedUids as $uid) {
                if (is_string($uid) && $uid !== '0') {
                    $uids[$uid] = true;
                }
            }
        }

        return array_keys($uids);
    }

    /**
     * @param  list<string>  $fieldUids
     * @param  array<string, true>  $uids
     */
    private function collectLayoutElementUids(mixed $config, array $fieldUids, array &$uids): void
    {
        if (! is_array($config)) {
            return;
        }

        if (
            isset($config['fieldUid'], $config['uid']) &&
            is_string($config['uid']) &&
            in_array($config['fieldUid'], $fieldUids, true)
        ) {
            $uids[$config['uid']] = true;
        }

        foreach ($config as $value) {
            $this->collectLayoutElementUids($value, $fieldUids, $uids);
        }
    }

    private function contentWithoutKey(ScrubContext $context, string $key): ExpressionContract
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
