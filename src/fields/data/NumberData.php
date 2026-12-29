<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\fields\data;

use craft\base\Serializable;
use craft\enums\UnitType;
use craft\web\twig\AllowedInSandbox;
use Stringable;

/**
 * NumberData holds the value of a Number field that shows a unit.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
#[AllowedInSandbox]
readonly class NumberData implements Serializable, Stringable
{
    /**
     * @param int|float $value The number
     * @param string $unit The unit’s CLDR name, such as `kilometer`
     */
    public function __construct(
        #[AllowedInSandbox]
        public int|float $value,
        #[AllowedInSandbox]
        public string $unit,
    ) {
    }

    /**
     * Returns the number and unit formatted for the formatting locale, such as “1,234.5 km”.
     */
    public function __toString(): string
    {
        return $this->format();
    }

    /**
     * @return array{value: int|float, unit: string}
     */
    public function serialize(): array
    {
        return [
            'value' => $this->value,
            'unit' => $this->unit,
        ];
    }

    /**
     * Returns the unit’s short label, such as “km”.
     */
    #[AllowedInSandbox]
    public function getUnitLabel(): string
    {
        return UnitType::unitLabel($this->unit);
    }

    /**
     * Returns the unit’s name, such as “Kilometer”.
     */
    #[AllowedInSandbox]
    public function getUnitName(): string
    {
        return UnitType::unitName($this->unit);
    }

    /**
     * Returns the type of unit, such as Distance.
     */
    #[AllowedInSandbox]
    public function getUnitType(): ?UnitType
    {
        return UnitType::fromUnit($this->unit);
    }

    /**
     * Returns the number and unit formatted for the formatting locale, such as “1,234.5 km”.
     *
     * @param int|null $decimals The number of decimal places to show, from 0 to 16. All of them are shown by default.
     */
    #[AllowedInSandbox]
    public function format(?int $decimals = null): string
    {
        return UnitType::format($this->value, $this->unit, $decimals);
    }
}
