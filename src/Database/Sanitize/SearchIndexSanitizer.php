<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use CraftCms\Cms\Database\Sanitize\Contracts\SanitizerInterface;
use CraftCms\Cms\Database\Table;
use Override;

/**
 * Empties the search index, which holds copies of element attributes and field values.
 *
 * @since 6.0.0
 */
class SearchIndexSanitizer implements SanitizerInterface
{
    private const array TABLES = [
        Table::SEARCHINDEXQUEUE_FIELDS,
        Table::SEARCHINDEXQUEUE,
        Table::SEARCHINDEX,
    ];

    #[Override]
    public static function displayName(): string
    {
        return 'Search index';
    }

    #[Override]
    public function operations(SanitizeContext $context): array
    {
        return $context->existingTables(...self::TABLES) ? ['Empty the search index'] : [];
    }

    #[Override]
    public function sanitize(SanitizeContext $context): void
    {
        $context->emptyTables(...self::TABLES);
    }
}
