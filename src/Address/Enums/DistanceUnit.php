<?php

declare(strict_types=1);

namespace CraftCms\Cms\Address\Enums;

use InvalidArgumentException;

/**
 * Units that address distances can be given and returned in.
 *
 * @since 6.0.0
 */
enum DistanceUnit: string
{
    case Meters = 'm';
    case Kilometers = 'km';
    case Miles = 'mi';
    case Feet = 'ft';
    case Yards = 'yd';
    case NauticalMiles = 'nmi';

    /**
     * Returns the unit for an enum case or its abbreviation, such as `km` or `mi`.
     *
     * @throws InvalidArgumentException if the value isn't a unit
     */
    public static function fromValue(self|string $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return self::tryFrom($value) ?? throw new InvalidArgumentException(sprintf(
            'Invalid distance unit “%s”. Use %s.',
            $value,
            implode(', ', array_column(self::cases(), 'value')),
        ));
    }

    /**
     * Returns the number of meters in one of this unit.
     */
    public function meters(): float
    {
        return match ($this) {
            self::Meters => 1,
            self::Kilometers => 1000,
            self::Miles => 1609.344,
            self::Feet => 0.3048,
            self::Yards => 0.9144,
            self::NauticalMiles => 1852,
        };
    }
}
