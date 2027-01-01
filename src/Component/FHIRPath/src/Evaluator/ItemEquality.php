<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Evaluator;

use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathDecimal;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathTemporalTypeInterface;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRTypedScalar;
use Ardenexal\FHIRTools\Component\Metadata\Contract\FHIRTemporalValue;

/**
 * What FHIRPath `=` means for two items, and so for every operation the specification defines by it.
 *
 * A raw array and the model deserialised from it give the same answer, except where only a type could
 * tell: an array does not say that text is a code and not a date, or which type a set of elements has.
 *  - Primitives compare by value. Their id and extensions do not count, because an operator converts a
 *    FHIR primitive to its System type first. A primitive without a value has nothing to convert, so it
 *    compares as a complex value.
 *  - Quantities compare after unit conversion; see {@see ComparisonService::comparableQuantity()}.
 *  - Other complex values are equal when they have the same type and the same children, recursively and
 *    in any key order. A primitive's id and extensions are children there, so they do count.
 *
 * @author Ardenexal <https://github.com/Ardenexal>
 */
final class ItemEquality
{
    private const array TEMPORAL_TYPES = ['date', 'dateTime', 'instant', 'time'];

    /** What a string starts with when it could also be read as a date, a time or a number. */
    private const string AMBIGUOUS_START = " \t\n\r\v\f0123456789+-.@T";

    /**
     * The pairs of objects being compared, so that a cyclic object graph terminates.
     *
     * @var array<string, true>
     */
    private array $comparing = [];

    public function __construct(
        private readonly FHIRPathEvaluator $evaluator,
        private readonly ComparisonService $comparison,
    ) {
    }

    /**
     * @return bool|null null when the two cannot be compared, such as dates of different precision: `=`
     *                   returns empty for them, and an operation on sets keeps both
     */
    public function equals(mixed $a, mixed $b): ?bool
    {
        return $a === $b ? true : $this->valuesEqual($a, $this->unwrap($a), $b, $this->unwrap($b));
    }

    /**
     * @param mixed $a the first item, which knows its type
     * @param mixed $x its value
     * @param mixed $b the second item
     * @param mixed $y its value
     */
    private function valuesEqual(mixed $a, mixed $x, mixed $b, mixed $y): ?bool
    {
        // Nearly every comparison an invariant makes is between two codes, so settle those first
        if (is_string($x) && is_string($y)) {
            if ($x === $y) {
                return true;
            }

            if (strspn($x, self::AMBIGUOUS_START, 0, 1) === 0 || strspn($y, self::AMBIGUOUS_START, 0, 1) === 0) {
                return false;
            }
        }

        if (self::isComplex($x) && self::isComplex($y)) {
            return $this->complexEqual($x, $y);
        }

        if (self::isComplex($x) || self::isComplex($y)) {
            // A number converts to a quantity with the unit '1'
            $left  = $this->isNumber($a, $x) ? ComparisonService::numberAsQuantity($x) : $this->comparison->comparableQuantity($x);
            $right = $this->isNumber($b, $y) ? ComparisonService::numberAsQuantity($y) : $this->comparison->comparableQuantity($y);

            return $left === null || $right === null ? false : $this->comparison->quantitiesEqual($left, $right);
        }

        return $this->primitivesEqual($a, $x, $b, $y);
    }

    /**
     * Compare two lists item by item, in order.
     *
     * @param array<mixed> $left
     * @param array<mixed> $right
     */
    public function listsEqual(array $left, array $right): ?bool
    {
        return self::allEqual(array_values($left), array_values($right), $this->equals(...));
    }

    /**
     * A key that equal items share, so that only the items under one key have to be compared.
     *
     * Items that share a key need not be equal: a key reads text that looks like a number or a date as
     * one, and a complex value only to a depth.
     *
     * @param int $depth how many levels of a complex value the key reads
     */
    public function key(mixed $item, int $depth): string
    {
        $value = is_scalar($item) ? $item : $this->unwrap($item);

        if ($value instanceof FHIRPathDecimal || $value instanceof FHIRPathTemporalTypeInterface) {
            $value = $value instanceof FHIRPathDecimal ? $value->value : $value->getValue();
        }

        return match (true) {
            is_string($value)                     => $this->stringKey($value),
            is_array($value) || is_object($value) => $this->complexKey($value, $depth),
            is_bool($value)                       => 'b' . (int) $value,
            default                               => $this->numberKey($value),
        };
    }

    private function stringKey(string $value): string
    {
        if (strspn($value, self::AMBIGUOUS_START, 0, 1) === 0) {
            return 's' . $value;
        }

        if (is_numeric(ltrim($value, '@'))) {
            return $this->numberKey(ltrim($value, '@'));
        }

        $temporal = self::asLiteral($value);

        return $this->comparison->getDateTimePrecision($temporal) === null ? 's' . $value : 't' . $this->comparison->canonicalDateTime($temporal);
    }

    /** A number equals the quantity it converts to, so the two share a key. */
    private function numberKey(mixed $value): string
    {
        $quantity = ComparisonService::numberAsQuantity($value);

        return $quantity === null ? 'n' : 'q' . $this->comparison->canonicalQuantity($quantity);
    }

    /**
     * @param array<array-key, mixed>|object $value
     */
    private function complexKey(array|object $value, int $depth): string
    {
        $quantity = $this->comparison->comparableQuantity($value);
        if ($quantity !== null) {
            return 'q' . $this->comparison->canonicalQuantity($quantity);
        }

        if ($depth === 0) {
            return 'c';
        }

        // Added up, because the elements of a raw array come in whatever order the JSON had them
        $sum = 0;
        foreach (self::presentChildren($value) as $name => $child) {
            if (!is_array($child) || !array_is_list($child)) {
                $sum += crc32($name . $this->key($child, $depth - 1));

                continue;
            }

            // The first level only counts a list, which is enough to tell most values apart
            $sum += crc32($name . count($child));
            foreach ($depth > 1 ? $child : [] as $index => $listed) {
                $sum += crc32($name . $index . $this->key($listed, $depth - 1));
            }
        }

        return 'c' . $sum;
    }

    /**
     * @param mixed $a the first item, which knows its type
     * @param mixed $x its value
     * @param mixed $b the second item
     * @param mixed $y its value
     */
    private function primitivesEqual(mixed $a, mixed $x, mixed $b, mixed $y): ?bool
    {
        $x = $x instanceof FHIRPathTemporalTypeInterface ? $x->getValue() : $x;
        $y = $y instanceof FHIRPathTemporalTypeInterface ? $y->getValue() : $y;

        if (is_string($x) && is_string($y) && $this->areTemporal($a, $x, $b, $y)) {
            return $this->comparison->compareDateTimeEquality(self::asLiteral($x), self::asLiteral($y), false);
        }

        if ($this->isNumber($a, $x) && $this->isNumber($b, $y)) {
            return ComparisonService::numbersEqual($x, $y);
        }

        return $x === $y;
    }

    /**
     * Whether two strings are dates or times, rather than text that looks like one.
     *
     * A literal or a model says which it is. In a raw array nothing does, so two plain strings are dates
     * when both read as one, and a plain string is one when it reads as one and the other side is known
     * to be.
     */
    private function areTemporal(mixed $a, string $x, mixed $b, string $y): bool
    {
        $aIsTemporal = $this->isTemporal($a);
        $bIsTemporal = $this->isTemporal($b);

        if ($aIsTemporal === true || $bIsTemporal === true) {
            return ($aIsTemporal === true || $this->comparison->getDateTimePrecision(self::asLiteral($x)) !== null)
                && ($bIsTemporal === true || $this->comparison->getDateTimePrecision(self::asLiteral($y)) !== null);
        }

        return $aIsTemporal === null
            && $bIsTemporal === null
            && $this->comparison->isDateTimeString($x)
            && $this->comparison->isDateTimeString($y);
    }

    /** FHIR writes a time without the `T` that FHIRPath starts one with. */
    private static function asLiteral(string $temporal): string
    {
        return preg_match('/^\d{2}:/', $temporal) === 1 ? 'T' . $temporal : $temporal;
    }

    /** Null for a plain string, whose type nothing records. */
    private function isTemporal(mixed $item): ?bool
    {
        if ($item instanceof FHIRPathTemporalTypeInterface) {
            return true;
        }

        $type = $this->declaredType($item);

        return $type === null ? null : in_array($type, self::TEMPORAL_TYPES, true);
    }

    /** A model keeps a decimal as a string, so only its type says that `1.50` is a number and not text. */
    private function isNumber(mixed $item, mixed $value): bool
    {
        return is_int($value)
            || is_float($value)
            || $value instanceof FHIRPathDecimal
            || (is_string($value) && $this->declaredType($item) === 'decimal');
    }

    /** The FHIR type that a model or a typed scalar gives its value, or null when nothing does. */
    private function declaredType(mixed $item): ?string
    {
        if ($item instanceof FHIRTypedScalar) {
            return $item->fhirType;
        }

        return is_object($item) ? $this->evaluator->fhirTypeOf($item) : null;
    }

    /**
     * @param array<array-key, mixed>|object $x
     * @param array<array-key, mixed>|object $y
     */
    private function complexEqual(array|object $x, array|object $y): ?bool
    {
        $left  = $this->comparison->comparableQuantity($x);
        $right = $left === null ? null : $this->comparison->comparableQuantity($y);
        if ($left !== null && $right !== null) {
            return $this->comparison->quantitiesEqual($left, $right);
        }

        if (!is_object($x) || !is_object($y)) {
            return self::allEqual($this->childrenOf($x), $this->childrenOf($y), $this->childEqual(...));
        }

        // Without a FHIR type, only the class says what an object is
        if ($x::class !== $y::class) {
            $type = $this->evaluator->fhirTypeOf($x);
            if ($type === null || $type !== $this->evaluator->fhirTypeOf($y)) {
                return false;
            }
        }

        $left  = $this->childrenOf($x);
        $right = $this->childrenOf($y);

        // An object that keeps its contents to itself, such as a \DateTimeImmutable, equals only itself
        if ($left === [] && $right === [] && !$x instanceof \stdClass && $this->evaluator->fhirTypeOf($x) === null) {
            return false;
        }

        // Meeting the pair again inside itself adds nothing: the comparison further up decides
        $pair = spl_object_id($x) . ':' . spl_object_id($y);
        if (isset($this->comparing[$pair])) {
            return true;
        }

        $this->comparing[$pair] = true;
        try {
            return self::allEqual($left, $right, $this->childEqual(...));
        } finally {
            unset($this->comparing[$pair]);
        }
    }

    private function childEqual(mixed $a, mixed $b): ?bool
    {
        if ($a === $b) {
            return true;
        }

        if (is_array($a) && is_array($b) && array_is_list($a) && array_is_list($b)) {
            return self::allEqual($a, $b, $this->childEqual(...));
        }

        // `valueCode` and `valueString` are different elements, though a model holds both in `value`
        if (!is_object($a) || !is_object($b) || $a::class !== $b::class || $a instanceof FHIRTypedScalar) {
            $type = $this->declaredType($a);
            if ($type !== null && $type !== ($this->declaredType($b) ?? $type)) {
                return false;
            }
        }

        $x     = $this->unwrap($a);
        $equal = $this->valuesEqual($a, $x, $b, $this->unwrap($b));
        if ($equal === false || (self::isComplex($x) && $this->comparison->comparableQuantity($x) === null)) {
            return $equal;
        }

        if (is_scalar($a) && is_scalar($b)) {
            return $equal;
        }

        // Comparing a primitive or a quantity by value left out its id and extensions
        $left  = self::metadataOf($a);
        $right = self::metadataOf($b);
        if ($left === [] && $right === []) {
            return $equal;
        }

        $metadata = self::allEqual($left, $right, $this->childEqual(...));

        return $metadata === true ? $equal : $metadata;
    }

    /**
     * The id and extensions of an element.
     *
     * @return array<string, mixed>
     */
    private static function metadataOf(mixed $element): array
    {
        if (!is_array($element) && !is_object($element)) {
            return [];
        }

        $metadata = [];
        foreach (['id', 'extension'] as $name) {
            $child = is_array($element) ? ($element[$name] ?? null) : ($element->$name ?? null);
            if ($child !== null && $child !== []) {
                $metadata[$name] = $child;
            }
        }

        return $metadata;
    }

    /**
     * The elements a complex value holds, by name, with the type of each decimal the model keeps as text.
     *
     * @param array<array-key, mixed>|object $value
     *
     * @return array<string, mixed>
     */
    private function childrenOf(array|object $value): array
    {
        $children = self::presentChildren($value);
        if (!is_object($value)) {
            return $children;
        }

        foreach ($children as $name => $child) {
            // A decimal choice is a bare string in the model, and only the property says it is a number
            $type = is_string($child) && is_numeric($child) ? $this->evaluator->scalarPropertyType($value, $name) : null;
            if ($type !== null) {
                $children[$name] = new FHIRTypedScalar($child, $type);
            }
        }

        return $children;
    }

    /**
     * The elements a complex value holds, by name, leaving out the absent ones.
     *
     * @param array<array-key, mixed>|object $value
     *
     * @return array<string, mixed>
     */
    private static function presentChildren(array|object $value): array
    {
        $children = [];
        foreach (is_object($value) ? get_object_vars($value) : $value as $name => $child) {
            if ($child !== null && $child !== []) {
                $children[(string) $name] = $child;
            }
        }

        return is_object($value) ? self::withoutValueAliases($children) : $children;
    }

    /**
     * A generated extension class holds its value twice, as `valueCode` and as the inherited `value`.
     *
     * @param array<string, mixed> $children
     *
     * @return array<string, mixed>
     */
    private static function withoutValueAliases(array $children): array
    {
        if (!isset($children['value'], $children['url'])) {
            return $children;
        }

        foreach (array_keys($children) as $name) {
            if ($name !== 'value' && str_starts_with($name, 'value')) {
                unset($children[$name]);
            }
        }

        return $children;
    }

    /**
     * Whether two lists or two sets of children hold equal items under the same keys. One unequal pair
     * settles it, however many cannot be compared.
     *
     * @param array<array-key, mixed>       $left
     * @param array<array-key, mixed>       $right
     * @param callable(mixed, mixed): ?bool $equal
     */
    private static function allEqual(array $left, array $right, callable $equal): ?bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        $result = true;
        foreach ($left as $key => $item) {
            $itemEqual = array_key_exists($key, $right) ? $equal($item, $right[$key]) : false;
            if ($itemEqual === false) {
                return false;
            }

            $result = $itemEqual === null ? null : $result;
        }

        return $result;
    }

    /** An item's value; a primitive that has none stays as it is, with its id and extensions. */
    private function unwrap(mixed $item): mixed
    {
        $value = $this->evaluator->normalizeValue($item) ?? $item;

        return match (true) {
            $value instanceof \BackedEnum        => $value->value,
            $value instanceof FHIRTemporalValue  => (string) $value,
            default                              => $value,
        };
    }

    /**
     * @phpstan-assert-if-true array<array-key, mixed>|object $value
     */
    private static function isComplex(mixed $value): bool
    {
        return is_array($value)
            || (is_object($value) && !$value instanceof FHIRPathDecimal && !$value instanceof FHIRPathTemporalTypeInterface);
    }
}
