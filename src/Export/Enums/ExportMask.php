<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Enums;

use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Support\Json;
use Illuminate\Contracts\Encryption\Encrypter;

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

    /** Each value is replaced with {@see ExportMask::REDACTED}. */
    case Redact = 'redact';

    /**
     * Each value is replaced with an HMAC-SHA256 of it, whose key is derived from the app key. The same value hashes
     * the same in every export, so masked rows can still be joined, until the app key changes.
     */
    case Hash = 'hash';

    /** What redacted values are replaced with. */
    public const string REDACTED = '[redacted]';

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
     * Returns how each column is masked, keyed by column key: the mask chosen for it, or else Remove for a column
     * marked as sensitive data and None for any other.
     *
     * @param  list<ExportColumn>  $columns
     * @param  array<string, self|string>  $masks  The masks chosen, keyed by column key.
     * @param  bool  $allowUnmasked  Whether sensitive data can be exported unmasked. When it can't, a sensitive column
     *                               chosen to be exported unmasked is removed.
     * @return array<string, self>
     */
    public static function resolve(array $columns, array $masks = [], bool $allowUnmasked = true): array
    {
        $resolved = [];

        foreach ($columns as $column) {
            $mask = $masks[$column->key] ?? null;
            $mask = $mask instanceof self ? $mask : self::tryFrom((string) $mask);
            $mask ??= $column->sensitive ? self::Remove : self::None;

            if ($mask === self::None && $column->sensitive && ! $allowUnmasked) {
                $mask = self::Remove;
            }

            $resolved[$column->key] = $mask;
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
            self::Hash => hash_hmac('sha256', is_scalar($value) ? (string) $value : (string) Json::encode($value), self::hashKey()),
        };
    }

    /**
     * The hash key, derived from the app key for masking only, so a masked value never matches a signature Craft
     * makes with the app key elsewhere.
     */
    private static function hashKey(): string
    {
        $appKey = app(Encrypter::class)->getKey();

        return hash_hkdf('sha256', $appKey, strlen($appKey), 'craft-export-mask');
    }
}
