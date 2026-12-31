<?php

declare(strict_types=1);

namespace Tremula;

use Tremula\Attribute\TremulaArray;
use Tremula\Attribute\TremulaField;

/**
 * Zero-dependency PHP 8.2+ reflection-based object mapper for Tremula CBOR values.
 *
 * Supports readonly constructor-promoted DTOs, mutable property-based DTOs,
 * BackedEnum/UnitEnum, DateTimeInterface/DateTimeImmutable, Bytes, TremulaSet,
 * nested DTOs, and #[TremulaField] / #[TremulaArray] attributes.
 */
final class TremulaMapper
{
    /**
     * Recursively converts a PHP value (including DTOs, enums, dates, sets, and arrays)
     * into a CBOR-encodable Tremula wire value.
     */
    public static function toValue(mixed $value): mixed
    {
        $visiting = [];

        return self::toValueInternal($value, $visiting);
    }

    /**
     * Hydrates a raw Tremula wire value into an instance of $className.
     *
     * @template T of object
     * @param class-string<T> $className
     * @return T
     */
    public static function fromValue(mixed $raw, string $className): object
    {
        $normalized = ltrim($className, '\\');
        if (!class_exists($normalized) && !enum_exists($normalized)) {
            throw new \InvalidArgumentException("Target class {$className} does not exist");
        }

        // Direct hydration for value wrappers, dates, enums, and stdClass
        if ($normalized === Bytes::class) {
            /** @var T */
            return self::hydrateBytes($raw, $className);
        }

        if ($normalized === \DateTimeImmutable::class) {
            /** @var T */
            return self::hydrateDateTimeImmutable($raw, $className);
        }

        if ($normalized === \DateTime::class) {
            /** @var T */
            return \DateTime::createFromImmutable(self::hydrateDateTimeImmutable($raw, $className));
        }

        if ($normalized === TremulaSet::class) {
            /** @var T */
            return self::hydrateSet($raw, null, $className);
        }

        if (is_subclass_of($normalized, \BackedEnum::class)) {
            /** @var T */
            return self::hydrateBackedEnum($raw, $normalized, $className);
        }

        if (is_subclass_of($normalized, \UnitEnum::class)) {
            /** @var T */
            return self::hydrateUnitEnum($raw, $normalized, $className);
        }

        if ($raw instanceof \stdClass) {
            $raw = get_object_vars($raw);
        }

        if (!is_array($raw)) {
            throw new \InvalidArgumentException(
                sprintf('Expected map array to hydrate %s, got %s', $className, get_debug_type($raw)),
            );
        }

        if ($raw !== [] && array_is_list($raw)) {
            throw new \InvalidArgumentException(
                sprintf('Expected associative map to hydrate %s, got list array', $className),
            );
        }

        if ($normalized === \stdClass::class) {
            /** @var T */
            return (object) $raw;
        }

        /** @var \ReflectionClass<T> $ref */
        $ref = new \ReflectionClass($normalized);
        if (!$ref->isInstantiable()) {
            throw new \InvalidArgumentException("Target class {$className} is not instantiable");
        }

        $ctor = $ref->getConstructor();
        $hydratedProps = [];

        if ($ctor !== null && $ctor->getNumberOfParameters() > 0) {
            $args = [];
            foreach ($ctor->getParameters() as $param) {
                $paramName = $param->getName();
                $prop = $ref->hasProperty($paramName) ? $ref->getProperty($paramName) : null;
                $fieldAttr = self::getFieldAttribute($param, $prop);
                $arrayAttr = self::getArrayAttribute($param, $prop);

                if ($prop !== null) {
                    $hydratedProps[$paramName] = true;
                }

                if ($fieldAttr !== null && $fieldAttr->ignore) {
                    if ($param->isDefaultValueAvailable()) {
                        $args[] = $param->getDefaultValue();
                        continue;
                    }
                    if ($param->allowsNull()) {
                        $args[] = null;
                        continue;
                    }
                    throw new \InvalidArgumentException(
                        "Ignored parameter \${$paramName} on {$className} must have a default value or allow null",
                    );
                }

                $wireKey = $fieldAttr?->name ?? $paramName;
                $context = "{$className}::\${$paramName}";

                if (array_key_exists($wireKey, $raw)) {
                    $args[] = self::hydrateForReflectionType($raw[$wireKey], $param->getType(), $arrayAttr, $context);
                } elseif ($param->isDefaultValueAvailable()) {
                    $args[] = $param->getDefaultValue();
                } elseif ($param->allowsNull()) {
                    $args[] = null;
                } else {
                    throw new \InvalidArgumentException("Missing required field '{$wireKey}' for {$context}");
                }
            }

            $instance = $ref->newInstanceArgs($args);
        } else {
            $instance = $ref->newInstance();
        }

        // Hydrate any non-constructor properties (mutable DTOs or hybrid classes)
        $isCtorOnly = $ctor !== null && $ctor->getNumberOfParameters() > 0;
        foreach (self::getAllInstanceProperties($ref) as $prop) {
            $propName = $prop->getName();
            if (isset($hydratedProps[$propName])) {
                continue;
            }

            $fieldAttr = self::getFieldAttribute(null, $prop);
            if ($fieldAttr !== null && $fieldAttr->ignore) {
                continue;
            }

            // Do not attempt to overwrite an already-initialized readonly property
            if ($prop->isReadOnly() && $prop->isInitialized($instance)) {
                continue;
            }

            $wireKey = $fieldAttr?->name ?? $propName;
            $context = "{$className}::\${$propName}";
            $arrayAttr = self::getArrayAttribute(null, $prop);

            if (array_key_exists($wireKey, $raw)) {
                $value = self::hydrateForReflectionType($raw[$wireKey], $prop->getType(), $arrayAttr, $context);
                $prop->setValue($instance, $value);
            } elseif (!$prop->isInitialized($instance)) {
                $propType = $prop->getType();
                if ($propType === null || $propType->allowsNull()) {
                    if (!$prop->isReadOnly() || !$isCtorOnly) {
                        $prop->setValue($instance, null);
                    }
                } else {
                    throw new \InvalidArgumentException("Missing required field '{$wireKey}' for {$context}");
                }
            }
        }

        return $instance;
    }

    /**
     * @param array<int, true> $visiting
     */
    private static function toValueInternal(mixed $value, array &$visiting): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof Bytes) {
            return $value;
        }

        if ($value instanceof \DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if ($value instanceof TremulaSet) {
            $mapped = [];
            foreach ($value->toArray() as $item) {
                $mapped[] = self::toValueInternal($item, $visiting);
            }

            return new TremulaSet($mapped);
        }

        if (is_array($value)) {
            if ($value === []) {
                return [];
            }

            if (array_is_list($value)) {
                $out = [];
                foreach ($value as $item) {
                    $out[] = self::toValueInternal($item, $visiting);
                }

                return $out;
            }

            $out = [];
            foreach ($value as $k => $v) {
                $out[(string) $k] = self::toValueInternal($v, $visiting);
            }

            return $out;
        }

        if (is_resource($value)) {
            throw new \InvalidArgumentException('Cannot map PHP resource to a Tremula value');
        }

        if ($value instanceof \Closure) {
            throw new \InvalidArgumentException('Cannot map Closure to a Tremula value');
        }

        if (is_object($value)) {
            $objId = spl_object_id($value);
            if (isset($visiting[$objId])) {
                throw new \InvalidArgumentException(
                    sprintf('Circular object reference detected while mapping %s', $value::class),
                );
            }

            $visiting[$objId] = true;
            try {
                if ($value instanceof \stdClass) {
                    $out = [];
                    foreach (get_object_vars($value) as $k => $v) {
                        $out[(string) $k] = self::toValueInternal($v, $visiting);
                    }

                    return $out;
                }

                $ref = new \ReflectionClass($value);
                $ctorParams = self::indexConstructorParameters($ref);
                $out = [];

                foreach (self::getAllInstanceProperties($ref) as $prop) {
                    $propName = $prop->getName();
                    $param = $ctorParams[$propName] ?? null;
                    $fieldAttr = self::getFieldAttribute($param, $prop);

                    if ($fieldAttr !== null && $fieldAttr->ignore) {
                        continue;
                    }

                    if (!$prop->isInitialized($value)) {
                        continue;
                    }

                    $wireKey = $fieldAttr?->name ?? $propName;
                    $out[$wireKey] = self::toValueInternal($prop->getValue($value), $visiting);
                }

                return $out;
            } finally {
                unset($visiting[$objId]);
            }
        }

        throw new \InvalidArgumentException('Unsupported value type for Tremula mapping: ' . get_debug_type($value));
    }

    private static function hydrateForReflectionType(
        mixed $raw,
        ?\ReflectionType $type,
        ?TremulaArray $arrayAttr,
        string $context,
    ): mixed {
        if ($raw === null) {
            if ($type === null || $type->allowsNull()) {
                return null;
            }
            throw new \InvalidArgumentException("Field {$context} does not allow null");
        }

        if ($type === null) {
            if ($arrayAttr !== null) {
                if ($raw instanceof TremulaSet) {
                    return self::hydrateSet($raw, $arrayAttr, $context);
                }
                if (is_array($raw)) {
                    return self::hydrateArray($raw, $arrayAttr, $context);
                }
                throw new \InvalidArgumentException(
                    sprintf('Expected array or TremulaSet for %s, got %s', $context, get_debug_type($raw)),
                );
            }

            return $raw;
        }

        if ($type instanceof \ReflectionNamedType) {
            return self::hydrateForTypeName($raw, $type->getName(), $arrayAttr, $context);
        }

        if ($type instanceof \ReflectionUnionType) {
            return self::hydrateForUnionType($raw, $type, $arrayAttr, $context);
        }

        throw new \InvalidArgumentException("Unsupported reflection type for {$context}");
    }

    private static function hydrateForUnionType(
        mixed $raw,
        \ReflectionUnionType $union,
        ?TremulaArray $arrayAttr,
        string $context,
    ): mixed {
        $members = [];
        $hasSpecialFromScalar = false;
        foreach ($union->getTypes() as $member) {
            if (!$member instanceof \ReflectionNamedType) {
                continue;
            }
            $name = $member->getName();
            if ($name === 'null') {
                continue;
            }
            $members[] = $member;
            if (
                is_subclass_of($name, \UnitEnum::class)
                || $name === \DateTimeImmutable::class
                || $name === \DateTime::class
                || $name === \DateTimeInterface::class
                || $name === Bytes::class
            ) {
                $hasSpecialFromScalar = true;
            }
        }

        // Exact object match first
        if (is_object($raw)) {
            foreach ($members as $member) {
                $name = $member->getName();
                if ($name === 'object' || ($raw instanceof $name)) {
                    if ($name === TremulaSet::class && $arrayAttr !== null) {
                        return self::hydrateSet($raw, $arrayAttr, $context);
                    }

                    return $raw;
                }
            }
        }

        // Exact primitive match when no special scalar-convertible type (enum/date/Bytes) competes
        if (!$hasSpecialFromScalar) {
            foreach ($members as $member) {
                $name = $member->getName();
                if (
                    ($name === 'int' && is_int($raw))
                    || ($name === 'float' && is_float($raw))
                    || ($name === 'string' && is_string($raw))
                    || ($name === 'bool' && is_bool($raw))
                    || ($name === 'true' && $raw === true)
                    || ($name === 'false' && $raw === false)
                ) {
                    return $raw;
                }
            }
        }

        $lastError = null;
        foreach ($members as $member) {
            try {
                return self::hydrateForTypeName($raw, $member->getName(), $arrayAttr, $context);
            } catch (\InvalidArgumentException $e) {
                $lastError = $e;
            }
        }

        throw new \InvalidArgumentException(
            sprintf(
                'Cannot hydrate %s from %s%s',
                $context,
                get_debug_type($raw),
                $lastError !== null ? ': ' . $lastError->getMessage() : '',
            ),
            0,
            $lastError,
        );
    }

    private static function hydrateForTypeName(
        mixed $raw,
        string $typeName,
        ?TremulaArray $arrayAttr,
        string $context,
    ): mixed {
        $normalized = ltrim($typeName, '\\');

        return match ($normalized) {
            'mixed' => $arrayAttr !== null && ($raw instanceof TremulaSet || is_array($raw))
                ? ($raw instanceof TremulaSet
                    ? self::hydrateSet($raw, $arrayAttr, $context)
                    : self::hydrateArray($raw, $arrayAttr, $context))
                : $raw,
            'int' => self::coerceInt($raw, $context),
            'float' => self::coerceFloat($raw, $context),
            'bool' => self::coerceBool($raw, $context),
            'true' => self::coerceLiteralBool($raw, true, $context),
            'false' => self::coerceLiteralBool($raw, false, $context),
            'string' => self::coerceString($raw, $context),
            'array' => self::hydrateArray($raw, $arrayAttr, $context),
            'object' => is_object($raw)
                ? $raw
                : (is_array($raw)
                    ? (object) $raw
                    : throw new \InvalidArgumentException(
                        sprintf('Expected object or array for %s, got %s', $context, get_debug_type($raw)),
                    )),
            Bytes::class => self::hydrateBytes($raw, $context),
            TremulaSet::class => self::hydrateSet($raw, $arrayAttr, $context),
            \DateTimeImmutable::class, \DateTimeInterface::class => self::hydrateDateTimeImmutable($raw, $context),
            \DateTime::class => \DateTime::createFromImmutable(self::hydrateDateTimeImmutable($raw, $context)),
            default => self::hydrateClassOrEnum($raw, $normalized, $context),
        };
    }

    private static function hydrateClassOrEnum(mixed $raw, string $typeName, string $context): object
    {
        if ($raw instanceof $typeName) {
            return $raw;
        }

        if (is_subclass_of($typeName, \BackedEnum::class)) {
            return self::hydrateBackedEnum($raw, $typeName, $context);
        }

        if (is_subclass_of($typeName, \UnitEnum::class)) {
            return self::hydrateUnitEnum($raw, $typeName, $context);
        }

        if (class_exists($typeName)) {
            return self::fromValue($raw, $typeName);
        }

        throw new \InvalidArgumentException("Unsupported target type '{$typeName}' for {$context}");
    }

    private static function hydrateElement(mixed $item, string $elementType, string $context): mixed
    {
        $nullable = false;
        if (str_starts_with($elementType, '?')) {
            $nullable = true;
            $elementType = substr($elementType, 1);
        }

        if ($item === null) {
            if ($nullable || $elementType === 'mixed' || $elementType === 'null') {
                return null;
            }
            throw new \InvalidArgumentException("Element {$context} does not allow null");
        }

        return self::hydrateForTypeName($item, $elementType, null, $context);
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function hydrateArray(mixed $raw, ?TremulaArray $arrayAttr, string $context): array
    {
        if ($raw instanceof TremulaSet) {
            $raw = $raw->toArray();
        }

        if (!is_array($raw)) {
            throw new \InvalidArgumentException(
                sprintf('Expected array for %s, got %s', $context, get_debug_type($raw)),
            );
        }

        if ($arrayAttr === null) {
            return $raw;
        }

        $out = [];
        foreach ($raw as $key => $item) {
            $out[$key] = self::hydrateElement($item, $arrayAttr->elementType, "{$context}[{$key}]");
        }

        return $out;
    }

    private static function hydrateSet(mixed $raw, ?TremulaArray $arrayAttr, string $context): TremulaSet
    {
        if ($raw instanceof TremulaSet) {
            if ($arrayAttr === null) {
                return $raw;
            }
            $items = $raw->toArray();
        } elseif (is_array($raw)) {
            $items = array_values($raw);
        } else {
            throw new \InvalidArgumentException(
                sprintf('Expected TremulaSet or array for %s, got %s', $context, get_debug_type($raw)),
            );
        }

        if ($arrayAttr === null) {
            return new TremulaSet($items);
        }

        $hydrated = [];
        foreach ($items as $idx => $item) {
            $hydrated[] = self::hydrateElement($item, $arrayAttr->elementType, "{$context}[{$idx}]");
        }

        return new TremulaSet($hydrated);
    }

    private static function hydrateBytes(mixed $raw, string $context): Bytes
    {
        if ($raw instanceof Bytes) {
            return $raw;
        }

        if (is_string($raw)) {
            return new Bytes($raw);
        }

        throw new \InvalidArgumentException(
            sprintf('Expected Bytes or string for %s, got %s', $context, get_debug_type($raw)),
        );
    }

    private static function hydrateDateTimeImmutable(mixed $raw, string $context): \DateTimeImmutable
    {
        if ($raw instanceof \DateTimeImmutable) {
            return $raw;
        }

        if ($raw instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($raw);
        }

        if (is_string($raw)) {
            try {
                return new \DateTimeImmutable($raw);
            } catch (\Throwable $e) {
                throw new \InvalidArgumentException("Invalid datetime string for {$context}: {$raw}", 0, $e);
            }
        }

        if (is_int($raw)) {
            return (new \DateTimeImmutable('@' . $raw))->setTimezone(new \DateTimeZone('UTC'));
        }

        if (is_float($raw) && is_finite($raw)) {
            $sec = (int) floor($raw);
            $usec = (int) round(($raw - $sec) * 1_000_000);
            if ($usec >= 1_000_000) {
                $sec++;
                $usec -= 1_000_000;
            } elseif ($usec < 0) {
                $sec--;
                $usec += 1_000_000;
            }
            $dt = \DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', $sec, $usec), new \DateTimeZone('UTC'));
            if ($dt !== false) {
                return $dt->setTimezone(new \DateTimeZone('UTC'));
            }
        }

        throw new \InvalidArgumentException(
            sprintf('Expected DateTimeInterface, string, or epoch timestamp for %s, got %s', $context, get_debug_type($raw)),
        );
    }

    /**
     * @template E of \BackedEnum
     * @param class-string<E> $enumClass
     * @return E
     */
    private static function hydrateBackedEnum(mixed $raw, string $enumClass, string $context): \BackedEnum
    {
        if ($raw instanceof $enumClass) {
            return $raw;
        }

        $refEnum = new \ReflectionEnum($enumClass);
        $backingType = $refEnum->getBackingType()?->getName();

        $coerced = match ($backingType) {
            'int' => self::coerceInt($raw, $context),
            'string' => self::coerceString($raw, $context),
            default => $raw,
        };

        if (!is_int($coerced) && !is_string($coerced)) {
            throw new \InvalidArgumentException(
                sprintf('Expected int or string for backed enum %s at %s, got %s', $enumClass, $context, get_debug_type($raw)),
            );
        }

        $case = $enumClass::tryFrom($coerced);
        if ($case === null) {
            throw new \InvalidArgumentException(
                sprintf("Invalid value '%s' for backed enum %s at %s", (string) $coerced, $enumClass, $context),
            );
        }

        return $case;
    }

    /**
     * @template E of \UnitEnum
     * @param class-string<E> $enumClass
     * @return E
     */
    private static function hydrateUnitEnum(mixed $raw, string $enumClass, string $context): \UnitEnum
    {
        if ($raw instanceof $enumClass) {
            return $raw;
        }

        if (is_string($raw)) {
            $refEnum = new \ReflectionEnum($enumClass);
            if ($refEnum->hasCase($raw)) {
                /** @var E */
                return $refEnum->getCase($raw)->getValue();
            }
        }

        throw new \InvalidArgumentException(
            sprintf('Invalid value for enum %s at %s: %s', $enumClass, $context, is_scalar($raw) ? (string) $raw : get_debug_type($raw)),
        );
    }

    private static function coerceInt(mixed $raw, string $context): int
    {
        if (is_int($raw)) {
            return $raw;
        }

        if (is_float($raw) && is_finite($raw) && (float) (int) $raw === $raw) {
            return (int) $raw;
        }

        if (is_string($raw) && preg_match('/^[+-]?\d+$/', $raw) === 1) {
            $val = filter_var($raw, FILTER_VALIDATE_INT);
            if ($val !== false) {
                return $val;
            }
        }

        throw new \InvalidArgumentException(
            sprintf('Expected int for %s, got %s', $context, get_debug_type($raw)),
        );
    }

    private static function coerceFloat(mixed $raw, string $context): float
    {
        if (is_float($raw)) {
            return $raw;
        }

        if (is_int($raw)) {
            return (float) $raw;
        }

        if (is_string($raw) && is_numeric($raw)) {
            return (float) $raw;
        }

        throw new \InvalidArgumentException(
            sprintf('Expected float for %s, got %s', $context, get_debug_type($raw)),
        );
    }

    private static function coerceBool(mixed $raw, string $context): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        if (is_int($raw) && ($raw === 0 || $raw === 1)) {
            return $raw === 1;
        }

        if (is_string($raw)) {
            $lower = strtolower($raw);
            if ($lower === 'true' || $lower === '1') {
                return true;
            }
            if ($lower === 'false' || $lower === '0') {
                return false;
            }
        }

        throw new \InvalidArgumentException(
            sprintf('Expected bool for %s, got %s', $context, get_debug_type($raw)),
        );
    }

    private static function coerceLiteralBool(mixed $raw, bool $expected, string $context): bool
    {
        $val = self::coerceBool($raw, $context);
        if ($val !== $expected) {
            throw new \InvalidArgumentException(
                sprintf('Expected %s for %s, got %s', $expected ? 'true' : 'false', $context, $val ? 'true' : 'false'),
            );
        }

        return $val;
    }

    private static function coerceString(mixed $raw, string $context): string
    {
        if (is_string($raw)) {
            return $raw;
        }

        if (is_int($raw) || is_float($raw)) {
            return (string) $raw;
        }

        throw new \InvalidArgumentException(
            sprintf('Expected string for %s, got %s', $context, get_debug_type($raw)),
        );
    }

    /**
     * Collects all non-static properties of a class including private properties from ancestors.
     *
     * @param \ReflectionClass<object> $ref
     * @return list<\ReflectionProperty>
     */
    private static function getAllInstanceProperties(\ReflectionClass $ref): array
    {
        $props = [];
        $seen = [];
        $current = $ref;

        while ($current !== false) {
            foreach ($current->getProperties() as $prop) {
                if ($prop->isStatic()) {
                    continue;
                }
                $name = $prop->getName();
                if (!isset($seen[$name])) {
                    $seen[$name] = true;
                    $props[] = $prop;
                }
            }
            $current = $current->getParentClass();
        }

        return $props;
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @return array<string, \ReflectionParameter>
     */
    private static function indexConstructorParameters(\ReflectionClass $ref): array
    {
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            return [];
        }

        $params = [];
        foreach ($ctor->getParameters() as $param) {
            $params[$param->getName()] = $param;
        }

        return $params;
    }

    private static function getFieldAttribute(?\ReflectionParameter $param, ?\ReflectionProperty $prop): ?TremulaField
    {
        if ($param !== null) {
            $attrs = $param->getAttributes(TremulaField::class);
            if ($attrs !== []) {
                return $attrs[0]->newInstance();
            }
        }

        if ($prop !== null) {
            $attrs = $prop->getAttributes(TremulaField::class);
            if ($attrs !== []) {
                return $attrs[0]->newInstance();
            }
        }

        return null;
    }

    private static function getArrayAttribute(?\ReflectionParameter $param, ?\ReflectionProperty $prop): ?TremulaArray
    {
        if ($param !== null) {
            $attrs = $param->getAttributes(TremulaArray::class);
            if ($attrs !== []) {
                return $attrs[0]->newInstance();
            }
        }

        if ($prop !== null) {
            $attrs = $prop->getAttributes(TremulaArray::class);
            if ($attrs !== []) {
                return $attrs[0]->newInstance();
            }
        }

        return null;
    }
}
