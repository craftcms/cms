<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Enums;

use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Field\Contracts\MaskableFieldInterface;
use CraftCms\Cms\Support\Facades\Security;

use function CraftCms\Cms\t;

/**
 * How an export masks a column's values. Columns marked as sensitive data are removed unless a plan says otherwise.
 *
 * @since 6.0.0
 */
enum ExportMask: string
{
    /** The values are exported as they are. */
    case None = 'none';

    /** The values are left out, so the column stays, empty. */
    case Remove = 'remove';

    /**
     * Each value is replaced with {@see ExportMask::REDACTED}, or a custom field's value with what its
     * {@see MaskableFieldInterface::redactValue()} returns.
     */
    case Redact = 'redact';

    /**
     * Each value is replaced with its {@see Security::exportHash()}, or a custom field's value with what its
     * {@see MaskableFieldInterface::hashValue()} returns. The same value hashes the same in every export, so masked
     * rows can still be joined, until the app key changes.
     */
    case Hash = 'hash';

    /** What redacted values are replaced with, as text fields redact theirs. */
    public const string REDACTED = '[REDACTED]';

    public function label(): string
    {
        return match ($this) {
            self::None => t('Don’t mask'),
            self::Remove => t('Remove'),
            self::Redact => t('Redact'),
            self::Hash => t('Hash'),
        };
    }

    /**
     * Returns how each column is masked, keyed by column key: the mask chosen for it, or else its default mask for a
     * column marked as sensitive data and None for any other. A mask the column doesn’t offer is ignored.
     *
     * A mask that isn’t one of these cases is a field type’s own, such as Addresses’ `keepRegion`, and is returned as
     * its string value.
     *
     * @param  list<ExportColumn>  $columns
     * @param  array<string, self|string>  $masks  The masks chosen, keyed by column key.
     * @param  bool  $allowUnmasked  Whether sensitive data can be exported unmasked. When it can't, a sensitive column
     *                               chosen to be exported unmasked gets its default mask.
     * @return array<string, self|string>
     */
    public static function resolve(array $columns, array $masks = [], bool $allowUnmasked = true): array
    {
        $resolved = [];

        foreach ($columns as $column) {
            $mask = $masks[$column->key] ?? null;
            $mask = $mask instanceof self ? $mask->value : $mask;

            if (! is_string($mask) || ! $column->allowsMask($mask)) {
                $mask = $column->sensitive ? $column->defaultMask : self::None->value;
            }

            if ($mask === self::None->value && $column->sensitive && ! $allowUnmasked) {
                $mask = $column->defaultMask;
            }

            $resolved[$column->key] = self::tryFrom($mask) ?? $mask;
        }

        return $resolved;
    }

    /**
     * Returns a masked value. Empty values stay empty, as they hold nothing to mask.
     */
    public function apply(mixed $value): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return $value;
        }

        return match ($this) {
            self::None => $value,
            self::Remove => null,
            self::Redact => self::REDACTED,
            self::Hash => Security::exportHash($value),
        };
    }
}
