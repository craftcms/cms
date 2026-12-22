<?php

declare(strict_types=1);

namespace CraftCms\Cms\Import\Enums;

use CraftCms\Cms\Import\Importers\BaseImporter;

use function CraftCms\Cms\t;

/**
 * How a row filter condition compares an item's value with its own.
 *
 * @since 6.0.0
 */
enum RowFilterOperator: string
{
    case Equals = '=';
    case NotEquals = '!=';
    case BeginsWith = 'bw';
    case EndsWith = 'ew';
    case Contains = '**';
    case NotEmpty = 'notempty';
    case Empty = 'empty';
    case In = 'in';
    case NotIn = 'ni';

    public function label(): string
    {
        return match ($this) {
            self::Equals => t('equals'),
            self::NotEquals => t('does not equal'),
            self::BeginsWith => t('begins with'),
            self::EndsWith => t('ends with'),
            self::Contains => t('contains'),
            self::NotEmpty => t('has a value'),
            self::Empty => t('is empty'),
            self::In => t('is one of'),
            self::NotIn => t('is not one of'),
        };
    }

    /** Whether it compares with any values, rather than only checking for one. */
    public function takesValues(): bool
    {
        return ! in_array($this, [self::Empty, self::NotEmpty], true);
    }

    public function takesMultipleValues(): bool
    {
        return in_array($this, [self::In, self::NotIn], true);
    }

    /**
     * Returns whether an item's value passes. Only scalar values equal or contain anything.
     *
     * @param  list<string>  $values
     */
    public function matches(mixed $value, array $values): bool
    {
        if ($this->takesValues() && $values === []) {
            return false;
        }

        $string = is_scalar($value) ? BaseImporter::rowFilterString($value) : null;

        return match ($this) {
            self::Equals, self::In => in_array($string, $values, true),
            self::NotEquals, self::NotIn => ! in_array($string, $values, true),
            self::BeginsWith => $string !== null && str_starts_with(mb_strtolower($string), mb_strtolower($values[0])),
            self::EndsWith => $string !== null && str_ends_with(mb_strtolower($string), mb_strtolower($values[0])),
            self::Contains => $string !== null && str_contains(mb_strtolower($string), mb_strtolower($values[0])),
            self::Empty => self::isEmpty($value),
            self::NotEmpty => ! self::isEmpty($value),
        };
    }

    /** `0` and `false` are values. */
    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }
}
