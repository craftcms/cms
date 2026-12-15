<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types;

use CraftCms\Cms\Gql\Contracts\SingularTypeInterface;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Support\Money as MoneyHelper;
use GraphQL\Error\Error;
use GraphQL\Language\AST\FloatValueNode;
use GraphQL\Language\AST\IntValueNode;
use GraphQL\Language\AST\NullValueNode;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Type\Definition\ScalarType;
use Override;

/**
 * @since 6.0.0
 */
class Money extends ScalarType implements SingularTypeInterface
{
    #[Override]
    public string $name = 'Money';

    #[Override]
    public ?string $description = 'The `Money` scalar type represents a money value as a string. Arguments take a whole number of the currency’s minor unit, such as cents.';

    public static function getType(): Money
    {
        return GqlEntityRegistry::getOrCreate(static::getName(), fn (): self => new self);
    }

    public static function getName(): string
    {
        return 'Money';
    }

    public function serialize($value)
    {
        if (empty($value)) {
            return null;
        }

        if ($value instanceof \Money\Money) {
            return MoneyHelper::toString($value);
        }

        return $value;
    }

    public function parseValue($value): ?int
    {
        if (! is_int($value) && ! is_float($value) && ! is_null($value)) {
            throw new GqlException('Money must be either a float, an integer, or null.');
        }

        return $value === null ? null : $this->minorUnits($value);
    }

    public function parseLiteral($valueNode, ?array $variables = null): ?int
    {
        return match (true) {
            // Treat strings as numbers
            $valueNode instanceof StringValueNode, $valueNode instanceof FloatValueNode, $valueNode instanceof IntValueNode => $this->minorUnits($valueNode->value),
            $valueNode instanceof NullValueNode => null,
            default => throw new GqlException('Money must be either a float or an integer.'),
        };
    }

    /**
     * Returns an amount in the currency’s minor units, rejecting fractions rather than truncating them.
     *
     * @throws Error if the amount isn’t a whole number that fits in an integer.
     */
    private function minorUnits(int|float|string $value): int
    {
        if (is_string($value)) {
            $value = $this->integerString($value);
        }

        if (is_string($value)) {
            $value = filter_var($value, FILTER_VALIDATE_INT, ['flags' => FILTER_NULL_ON_FAILURE]);
        } elseif (is_float($value)) {
            $value = floor($value) === $value && $value >= PHP_INT_MIN && $value < PHP_INT_MAX ? (int) $value : null;
        }

        if ($value === null) {
            throw new Error('Money must be a whole number of the currency’s minor unit, such as cents.');
        }

        return $value;
    }

    /**
     * Returns a decimal or exponent literal as an integer string, read from its digits so no precision is lost, or
     * `null` if it isn’t a whole number.
     */
    private function integerString(string $value): ?string
    {
        if (! preg_match('/^(-?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/', $value, $match) || $match[2].($match[3] ?? '') === '') {
            return null;
        }

        $allDigits = $match[2].($match[3] ?? '');
        $digits = ltrim($allDigits, '0');

        if ($digits === '') {
            return '0';
        }

        // The number of digits before the decimal point, after applying the exponent and dropping leading zeros
        $point = strlen($match[2]) + (int) ($match[4] ?? 0) - (strlen($allDigits) - strlen($digits));

        // A fraction below 1, or more digits than an integer holds
        if ($point <= 0 || $point > 19) {
            return null;
        }

        $digits = str_pad($digits, $point, '0');

        if (trim(substr($digits, $point), '0') !== '') {
            return null;
        }

        return $match[1].substr($digits, 0, $point);
    }
}
