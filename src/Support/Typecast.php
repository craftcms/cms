<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support;

use BackedEnum;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use CraftCms\Cms\Component\Component;
use DateTime;
use DateTimeInterface;
use InvalidArgumentException;
use PropertyHookType;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionUnionType;
use RuntimeException;
use Throwable;

/**
 * @since 6.0.0
 */
class Typecast
{
    private const string TYPE_BOOL = 'bool';

    private const string TYPE_FLOAT = 'float';

    private const string TYPE_INT = 'int';

    private const string TYPE_INT_FLOAT = 'int|float';

    private const string TYPE_INT_FALSE = 'int|false';

    private const string TYPE_INT_STRING = 'int|string';

    private const string TYPE_STRING = 'string';

    private const string TYPE_ARRAY = 'array';

    private const string TYPE_NULL = 'null';

    private const string TYPE_CARBON = Carbon::class;

    private const string TYPE_CARBONINTERFACE = CarbonInterface::class;

    private const string TYPE_DATETIME = DateTime::class;

    private const string TYPE_DATETIMEINTERFACE = DateTimeInterface::class;

    /** @var array<class-string, array<string, array{string, bool}|false>> */
    private static array $types = [];

    /** @var array<class-string, array<string, array{string, bool}|false|null>> */
    private static array $setterTypes = [];

    /** @var array<class-string, array<string, string>> */
    private static array $setters = [];

    /** @var array<class-string, array<string, bool>> */
    private static array $assignableProperties = [];

    /**
     * Each property's type, as {@see self::resolvePropertyType()} resolves it from the class's declarations.
     *
     * @var array<class-string, array<string, array{string, bool}|false>>
     */
    private static array $propertyTypes = [];

    /**
     * Configures a component with the initial property values.
     *
     * @template T of object
     *
     * @param  T  $object  the object to be configured
     * @param  array<string, mixed>  $properties  the property initial values given in terms of name-value pairs.
     * @return T the object itself
     */
    final public static function configure(object $object, array $properties = []): object
    {
        if ($properties === []) {
            return $object;
        }

        $class = $object::class;

        self::properties($class, $properties);
        $assignableProperties = self::$assignableProperties[$class];

        foreach ($properties as $name => $value) {
            $assignable = $assignableProperties[$name] ?? null;

            if ($assignable === false) {
                $setter = self::$setters[$class][$name] ?? null;
                if ($setter !== null) {
                    $object->{$setter}($value);
                }

                continue;
            }

            // Declared, assignable properties can always be set
            if ($assignable === null && $object instanceof Component && ! $object->canSetProperty($name)) {
                continue;
            }

            try {
                $object->{$name} = $value;
            } catch (Throwable $error) {
                match (true) {
                    str_contains($error->getMessage(), 'Cannot modify private(set)') => true,
                    str_contains($error->getMessage(), 'Cannot modify protected(set)') => true,
                    str_contains($error->getMessage(), 'is read-only') => true,
                    default => throw $error,
                };
            }
        }

        return $object;
    }

    /**
     * Typecasts the given property values based on their type declarations.
     *
     * @param  class-string  $class  The class name
     * @param  array<string, mixed>  $properties  The property values
     */
    public static function properties(string $class, array &$properties): void
    {
        foreach ($properties as $name => &$value) {
            $type = self::$propertyTypes[$class][$name] ??= self::resolvePropertyType($class, $name);
            if ($type === false) {
                continue;
            }

            [$typeName, $allowsNull] = $type;
            if ($allowsNull && ($value === null || $value === '')) {
                $value = null;
            } elseif (get_debug_type($value) !== $typeName) {
                self::castValue($typeName, $allowsNull, $value);
            }
        }
    }

    public static function isDateTimeProperty(string $class, string $property): bool
    {
        $type = self::$propertyTypes[$class][$property] ??= self::resolvePropertyType($class, $property);

        if ($type === false) {
            return false;
        }

        [$typeName] = $type;

        return is_a($typeName, DateTimeInterface::class, true);
    }

    public static function isInt(float|int|string $value): bool
    {
        if (! is_numeric($value)) {
            throw new RuntimeException('Only numeric values can be typecast to an integer or float.');
        }

        if (is_int(+$value)) {
            return true;
        }

        $float = (float) $value;

        // Casting a float outside the integer range to an int loses the value.
        if (! is_finite($float) || $float >= PHP_INT_MAX || $float < PHP_INT_MIN) {
            return false;
        }

        return (float) (int) $value === $float;
    }

    public static function isIntOrFloat(mixed $value): bool
    {
        return
            is_int($value) ||
            is_float($value) ||
            (is_string($value) && preg_match('/^([1-9]\d*|0|([1-9]\d*|0)?\.\d+)$/', $value));
    }

    public static function toIntOrFloat(float|int|string $value): float|int
    {
        return self::isInt($value) ? (int) $value : (float) $value;
    }

    private static function castValue(string $typeName, bool $allowsNull, mixed &$value): void
    {
        switch ($typeName) {
            case self::TYPE_BOOL:
                if ($value === null || is_scalar($value)) {
                    $value = Env::normalizeBooleanValue($value);

                    if ($value === null && ! $allowsNull) {
                        $value = false;
                    }
                }

                return;
            case self::TYPE_INT_FALSE:
                if (is_string($value) && is_numeric($value)) {
                    $value = (int) $value;
                } elseif ($value === '' || (! is_int($value) && Env::normalizeBooleanValue($value) === false)) {
                    $value = false;
                }

                return;
            case self::TYPE_INT_FLOAT:
                // Leave values that aren’t numbers for the class to normalize or reject
                if ($value === null || is_numeric($value)) {
                    $value = self::toIntOrFloat($value ?? 0);
                }

                return;
            case self::TYPE_FLOAT:
            case self::TYPE_INT:
            case self::TYPE_INT_STRING:
            case self::TYPE_STRING:
                if ($value === null || is_scalar($value)) {
                    /** @phpstan-var self::TYPE_FLOAT|self::TYPE_INT|self::TYPE_INT_STRING|self::TYPE_STRING $typeName */
                    $value = match ($typeName) {
                        self::TYPE_FLOAT => (float) $value,
                        self::TYPE_INT => (int) $value,
                        self::TYPE_INT_STRING => is_int($value) || ($value === (string) (int) $value) ? (int) $value : $value,
                        self::TYPE_STRING => (string) $value,
                    };
                }

                return;
            case self::TYPE_ARRAY:
                $value ??= [];
                if (is_array($value)) {
                    return;
                }
                if (is_string($value)) {
                    try {
                        $decoded = Json::decode($value) ?? [];
                        if (is_array($decoded)) {
                            $value = $decoded;
                        }
                    } catch (InvalidArgumentException) {
                        $value = str($value)->explode(',')->all();
                    }

                    return;
                }
                if (is_iterable($value)) {
                    $value = iterator_to_array($value);
                }

                return;
            case self::TYPE_CARBON:
            case self::TYPE_CARBONINTERFACE:
            case self::TYPE_DATETIME:
            case self::TYPE_DATETIMEINTERFACE:
                if ($value instanceof $typeName) {
                    return;
                }

                $date = DateTimeHelper::toDateTime($value);

                if ($date || $allowsNull) {
                    $value = $date ?: null;
                }

                return;
            default:
                if (
                    is_scalar($value) &&
                    is_subclass_of($typeName, BackedEnum::class)
                ) {
                    $value = $typeName::from($value);
                }
        }
    }

    /** @return array{string, bool}|false */
    private static function resolvePropertyType(string $class, string $property): array|false
    {
        if (! isset(self::$types[$class])) {
            self::resolveClassTypes($class);
        }

        if (
            array_key_exists($property, self::$types[$class]) &&
            (self::$assignableProperties[$class][$property] ?? false)
        ) {
            return self::$types[$class][$property];
        }

        if (array_key_exists($property, self::$setterTypes[$class])) {
            $setterType = self::$setterTypes[$class][$property];

            if ($setterType !== null) {
                return $setterType;
            }
        }

        if (array_key_exists($property, self::$types[$class])) {
            return self::$types[$class][$property];
        }

        return self::$types[$class]['_'.lcfirst($property)] // Underscore prefixed private
            ?? false;
    }

    private static function resolveClassTypes(string $class): void
    {
        self::$types[$class] = [];
        self::$setterTypes[$class] = [];
        self::$setters[$class] = [];
        self::$assignableProperties[$class] = [];

        $className = $class;
        $class = new ReflectionClass($className);

        // Element classes have hundreds of public methods, only a few of which are setters.
        foreach (get_class_methods($className) as $method) {
            if (! str_starts_with($method, 'set') || $method === 'set') {
                continue;
            }

            $ref = $class->getMethod($method);
            if ($ref->isStatic() || $ref->getNumberOfParameters() === 0 || $ref->getNumberOfRequiredParameters() > 1) {
                continue;
            }

            $property = lcfirst(substr($method, 3));
            self::$setterTypes[$className][$property] = self::resolveParameterType($ref->getParameters()[0]);
            self::$setters[$className][$property] = $method;
        }

        foreach ($class->getProperties() as $ref) {
            if ($ref->isStatic()) {
                continue;
            }

            self::$assignableProperties[$className][$ref->getName()] = self::reflectionPropertyIsAssignable($ref);

            // Cast to the type a set hook accepts, so the hook gets values it can validate or convert itself
            $type = $ref->hasHook(PropertyHookType::Set) ? $ref->getSettableType() : $ref->getType();

            if ($type instanceof ReflectionNamedType) {
                self::$types[$className][$ref->getName()] = [$type->getName(), $type->allowsNull()];
            } elseif ($type instanceof ReflectionUnionType) {
                $resolved = self::resolveUnionType($type);

                // A set hook that accepts a union Typecast can't cast to converts values itself, so leave them as
                // they are, rather than falling back to the type of a private property with the same name. If
                // `string` is its only scalar type, cast scalars to a string, which leaves arrays and objects alone.
                if ($resolved === false && $ref->hasHook(PropertyHookType::Set)) {
                    $resolved = self::resolveHookStringType($type);
                }

                if ($resolved !== false || $ref->hasHook(PropertyHookType::Set)) {
                    self::$types[$className][$ref->getName()] = $resolved;
                }
            }
        }
    }

    private static function reflectionPropertyIsAssignable(ReflectionProperty $property): bool
    {
        if (! $property->isPublic()) {
            return false;
        }

        if ($property->isPrivateSet() || $property->isProtectedSet() || $property->isReadOnly()) {
            return false;
        }

        if ($property->isVirtual()) {
            return $property->hasHook(PropertyHookType::Set);
        }

        return true;
    }

    /** @return array{string, bool}|false|null */
    private static function resolveParameterType(ReflectionParameter $parameter): array|false|null
    {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType) {
            if ($type->getName() === 'mixed') {
                return false;
            }

            return [$type->getName(), $type->allowsNull()];
        }

        if ($type instanceof ReflectionUnionType) {
            return self::resolveUnionType($type);
        }

        return null;
    }

    /**
     * Returns the string type for a union whose only scalar type is `string`, such as `string|array`.
     *
     * @return array{string, bool}|false
     */
    private static function resolveHookStringType(ReflectionUnionType $type): array|false
    {
        $names = array_map(fn (ReflectionNamedType $t): string => $t->getName(), $type->getTypes());

        if (! in_array(self::TYPE_STRING, $names, true) || array_intersect($names, [self::TYPE_BOOL, 'false', 'true', self::TYPE_INT, self::TYPE_FLOAT]) !== []) {
            return false;
        }

        return [self::TYPE_STRING, in_array(self::TYPE_NULL, $names, true)];
    }

    /** @return array{string, bool}|false */
    private static function resolveUnionType(ReflectionUnionType $type): array|false
    {
        $names = array_map(fn (ReflectionNamedType $t): string => $t->getName(), $type->getTypes());

        sort($names);

        $allowsNull = in_array(self::TYPE_NULL, $names);

        // Special case for int|float
        if ($names === [self::TYPE_FLOAT, self::TYPE_INT] || $names === [self::TYPE_FLOAT, self::TYPE_INT, self::TYPE_NULL]) {
            return [self::TYPE_INT_FLOAT, $allowsNull];
        }

        // Special case for int|false
        if ($names === ['false', self::TYPE_INT] || $names === ['false', self::TYPE_INT, self::TYPE_NULL]) {
            return [self::TYPE_INT_FALSE, $allowsNull];
        }

        // Special case for int|string
        if ($names === [self::TYPE_INT, self::TYPE_STRING] || $names === [self::TYPE_INT, self::TYPE_NULL, self::TYPE_STRING]) {
            return [self::TYPE_INT_STRING, $allowsNull];
        }

        return false;
    }
}
