<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Enums;

use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Field\Contracts\MaskableFieldInterface;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\Support\Facades\Security;

use function CraftCms\Cms\t;

/**
 * How an export masks a column's values. Columns marked as sensitive data are removed unless a plan says otherwise.
 *
 * A column of nested elements, such as a Matrix field's entries, masks each nested field as that field's own settings
 * say, unless the export chooses not to mask it.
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
     * Each value is replaced with {@see ExportMask::REDACTED}, or a field's value with what its
     * {@see MaskableFieldInterface::redactValue()} or {@see BaseField::redactValue()} returns.
     */
    case Redact = 'redact';

    /**
     * Each value is replaced with its {@see Security::exportHash()}, or a field's value with what its
     * {@see MaskableFieldInterface::hashValue()} or {@see BaseField::hashValue()} returns. The same value hashes the
     * same in every export, so masked rows can still be joined, until the app key changes.
     */
    case Hash = 'hash';

    /**
     * The sensitive fields of nested elements are masked as each one's own settings say. Only columns of nested
     * elements offer it, and they mask their values as they build them.
     */
    case EachField = 'eachField';

    /** What redacted values are replaced with, as text fields redact theirs. */
    public const string REDACTED = '[REDACTED]';

    public function label(): string
    {
        return match ($this) {
            self::None => t('Don’t mask'),
            self::Remove => t('Remove'),
            self::Redact => t('Redact'),
            self::Hash => t('Hash'),
            self::EachField => t('Use each field’s setting'),
        };
    }

    /**
     * Returns how each column is masked, keyed by column key. A column marked as sensitive data gets the mask chosen
     * for it, or else its default mask (Each Field for a column of nested elements); a mask it doesn’t offer is
     * ignored. Any other column gets None, whatever mask is chosen for it.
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
            // only data marked as sensitive is masked
            if (! $column->sensitive) {
                $resolved[$column->key] = self::None;

                continue;
            }

            $mask = $masks[$column->key] ?? null;
            $mask = $mask instanceof self ? $mask->value : $mask;

            if (! is_string($mask) || ! $column->allowsMask($mask)) {
                $mask = $column->defaultMask;
            }

            if ($mask === self::None->value && ! $allowUnmasked) {
                $mask = $column->defaultMask;
            }

            $resolved[$column->key] = self::tryFrom($mask) ?? $mask;
        }

        return $resolved;
    }

    /**
     * Returns a masked value. Empty values stay empty, as they hold nothing to mask. Each Field leaves values as they
     * are, as columns of nested elements mask them as they build them.
     */
    public function apply(mixed $value): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return $value;
        }

        return match ($this) {
            self::None, self::EachField => $value,
            self::Remove => null,
            self::Redact => self::REDACTED,
            self::Hash => Security::exportHash($value),
        };
    }
}
