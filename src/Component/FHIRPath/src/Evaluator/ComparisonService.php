<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Evaluator;

use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\DecimalNotation;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathDecimal;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathTemporalTypeInterface;
use Ardenexal\FHIRTools\Component\Metadata\Ucum\UcumConverter;

/**
 * Handles FHIRPath comparison operations with collection semantics and precision-aware temporal comparisons.
 *
 * Implements FHIRPath specification requirements:
 * - Collection equality uses set semantics (order-independent)
 * - Empty collections in comparisons return empty results
 * - DateTime values with different precisions are incomparable (return empty)
 * - Equivalence (~) applies type normalization, equality (=) preserves types
 */
final class ComparisonService
{
    private const UCUM_SYSTEM_URL = 'http://unitsofmeasure.org';

    private const FLOAT_TOLERANCE = 1.0E-9;

    /** Below this, what is left of subtracting two equal quantities counts as zero. */
    private const ZERO_TOLERANCE = 1.0E-15;

    private const YEAR_MONTH_CONVERSION = [
        'year'   => 12.0,
        'years'  => 12.0,
        'month'  => 1.0,
        'months' => 1.0,
    ];

    private const CALENDAR_DURATION_SECONDS = [
        'year'         => 365   * 24 * 60 * 60,
        'years'        => 365   * 24 * 60 * 60,
        'month'        => 30    * 24 * 60 * 60,
        'months'       => 30    * 24 * 60 * 60,
        'week'         => 7     * 24 * 60 * 60,
        'weeks'        => 7     * 24 * 60 * 60,
        'day'          => 24    * 60 * 60,
        'days'         => 24    * 60 * 60,
        'hour'         => 60    * 60,
        'hours'        => 60    * 60,
        'minute'       => 60,
        'minutes'      => 60,
        'second'       => 1,
        'seconds'      => 1,
        'millisecond'  => 0.001,
        'milliseconds' => 0.001,
    ];

    private const DURATION_ABOVE_WEEK = [
        'year'   => true,
        'years'  => true,
        'month'  => true,
        'months' => true,
    ];

    private const CALENDAR_TO_UCUM = [
        'year'         => 'a',
        'years'        => 'a',
        'month'        => 'mo',
        'months'       => 'mo',
        'week'         => 'wk',
        'weeks'        => 'wk',
        'day'          => 'd',
        'days'         => 'd',
        'hour'         => 'h',
        'hours'        => 'h',
        'minute'       => 'min',
        'minutes'      => 'min',
        'second'       => 's',
        'seconds'      => 's',
        'millisecond'  => 'ms',
        'milliseconds' => 'ms',
    ];

    private readonly ItemEquality $itemEquality;

    /** @var array<class-string, bool> Whether a model class is a FHIR Quantity, or a type derived from it. */
    private array $quantityClasses = [];

    public function __construct(
        private readonly FHIRPathEvaluator $evaluator,
        private readonly UcumConverter $ucum = new UcumConverter(),
    ) {
        $this->itemEquality = new ItemEquality($evaluator, $this);
    }

    /**
     * What `=` means for two items, for every operation the specification defines by it.
     */
    public function getItemEquality(): ItemEquality
    {
        return $this->itemEquality;
    }

    /**
     * Determine whether two quantities are of the same physical dimension and
     * can therefore be compared using ordering operators.
     *
     * Returns true when both units can be converted to a common base unit
     * (i.e. they are commensurable). Returns false when the units belong to
     * different physical dimensions or are not recognised.
     *
     * @param array{value: float, code: string, unit: string, system: string|null} $left
     * @param array{value: float, code: string, unit: string, system: string|null} $right
     */
    public function quantitiesAreComparable(array $left, array $right): bool
    {
        return $this->compareQuantityValues($left, $right) !== null;
    }

    /**
     * Check if a value is a quantity and extract its components.
     *
     * Returns extracted quantity array or null if not a quantity.
     *
     * @return array{value: float, code: string, unit: string, system: string|null}|null
     */
    public function tryExtractQuantity(mixed $value): ?array
    {
        [$quantity] = $this->extractQuantity($value);

        return $quantity;
    }

    /**
     * The value as a System.Quantity, or null when it is not one.
     *
     * FHIR maps a Quantity to System.Quantity only when it has a UCUM code. A Quantity without one is an
     * ordinary complex value, and so is one with a comparator: `<10 mg` is not `10 mg`, and
     * System.Quantity cannot say so.
     *
     * @return array{value: float, code: string, unit: string, system: string|null}|null
     */
    public function comparableQuantity(mixed $value): ?array
    {
        if (is_array($value)) {
            return isset($value['comparator']) ? null : $this->tryExtractQuantity($value);
        }

        if (!is_object($value)) {
            return null;
        }

        // A model says what it is. Identifier and ContactPoint have a value and a system as well.
        $class = $value::class;
        if (!($this->quantityClasses[$class] ??= $this->evaluator->fhirTypeOf($value) === null || $this->evaluator->getTypeResolver()->isOfType($value, 'Quantity'))) {
            return null;
        }

        return $this->readObjectProperty($value, 'comparator') === null ? $this->tryExtractQuantity($value) : null;
    }

    /**
     * A number as the quantity it implicitly converts to, which has the unit '1'.
     *
     * @return array{value: float, code: string, unit: string, system: string|null}|null
     */
    public static function numberAsQuantity(mixed $number): ?array
    {
        $text = self::numericText($number);

        return $text === null ? null : ['value' => (float) $text, 'code' => '1', 'unit' => '1', 'system' => null];
    }

    /**
     * Whether two quantities are equal once converted to a common unit, or null when they have none.
     *
     * @param array{value: float, code: string, unit: string, system: string|null} $left
     * @param array{value: float, code: string, unit: string, system: string|null} $right
     */
    public function quantitiesEqual(array $left, array $right): ?bool
    {
        return $this->compareQuantityValues($left, $right) === null
            ? null
            : $this->canonicalQuantity($left) === $this->canonicalQuantity($right);
    }

    /**
     * The unit a quantity converts to and its value there, the same text for equal quantities.
     *
     * Twelve significant digits leave out the error that converting a float adds.
     *
     * @param array{value: float, code: string, unit: string, system: string|null} $quantity
     */
    public function canonicalQuantity(array $quantity): string
    {
        $code      = self::CALENDAR_TO_UCUM[$quantity['code']]      ?? $quantity['code'];
        $converted = $this->ucum->toBase($code, $quantity['value']) ?? ['base' => $code, 'value' => $quantity['value']];
        $value     = abs($converted['value']) < self::ZERO_TOLERANCE ? 0.0 : $converted['value'];

        return sprintf('%.11e %s', $value, $converted['base']);
    }

    /**
     * Evaluate equality/equivalence comparison operators.
     *
     * Operators: =, !=, ~, !~
     *
     * FHIRPath semantics:
     * - Empty collections return empty result
     * - Single-item collections compared by value
     * - Multi-item collections: = is positional (order-dependent), ~ is set-based (order-independent)
     * - DateTime values with different precisions are incomparable (return empty)
     *
     * @param string $operator One of: '=', '!=', '~', '!~'
     */
    public function compareEquality(Collection $left, Collection $right, string $operator): Collection
    {
        $useEquivalence = in_array($operator, ['~', '!~'], true);
        $isNegated      = in_array($operator, ['!=', '!~'], true);

        // Equivalence operators (~, !~) do not propagate empty per FHIRPath spec.
        // Instead: {} ~ {} → true, {} ~ x → false, x ~ {} → false.
        // Equality operators (=, !=) always propagate empty.
        if ($useEquivalence) {
            if ($left->isEmpty() && $right->isEmpty()) {
                // Two empty collections are equivalent
                return Collection::single(!$isNegated);
            }

            if ($left->isEmpty() || $right->isEmpty()) {
                // One empty and one non-empty are not equivalent
                return Collection::single($isNegated);
            }
        } elseif ($left->isEmpty() || $right->isEmpty()) {
            return Collection::empty();
        }

        // Get items from collections
        $leftItems  = $left->toArray();
        $rightItems = $right->toArray();

        // Compare collections
        $areEqual = $useEquivalence
            ? $this->collectionsEquivalent($leftItems, $rightItems)
            : $this->itemEquality->listsEqual($leftItems, $rightItems);

        // Handle incomparable case (null result from precision mismatch)
        if ($areEqual === null) {
            return Collection::empty();
        }

        // Apply negation if needed
        $result = $isNegated ? !$areEqual : $areEqual;

        return Collection::single($result);
    }

    /**
     * Evaluate ordering comparison operators.
     *
     * Operators: <, >, <=, >=
     *
     * FHIRPath semantics:
     * - Empty collections return empty result
     * - Multi-item collections return empty (ordering requires single values)
     * - Single values compared with precision awareness for DateTime
     *
     * @param callable(mixed, mixed): bool $operation
     */
    public function compareOrdering(Collection $left, Collection $right, callable $operation): Collection
    {
        if ($left->isEmpty() || $right->isEmpty()) {
            return Collection::empty();
        }

        if (!$left->isSingle() || !$right->isSingle()) {
            return Collection::empty();
        }

        // Normalize values to handle FHIR primitives and enums
        $leftValue  = $this->evaluator->normalizeValue($left->first());
        $rightValue = $this->evaluator->normalizeValue($right->first());

        // Unwrap FHIRPath date/time literal wrappers to plain strings for ordering
        if ($leftValue instanceof FHIRPathTemporalTypeInterface) {
            $leftValue = $leftValue->getValue();
        }

        if ($rightValue instanceof FHIRPathTemporalTypeInterface) {
            $rightValue = $rightValue->getValue();
        }

        // FHIRPathDecimal ordering: use bccomp for precision-safe comparison
        $leftIsDecimal  = $leftValue instanceof FHIRPathDecimal;
        $rightIsDecimal = $rightValue instanceof FHIRPathDecimal;

        if ($leftIsDecimal || $rightIsDecimal) {
            $leftStr  = $leftIsDecimal ? $leftValue->value : (is_numeric($leftValue) ? (string) $leftValue : null);
            $rightStr = $rightIsDecimal ? $rightValue->value : (is_numeric($rightValue) ? (string) $rightValue : null);

            if ($leftStr === null || $rightStr === null) {
                return Collection::empty();
            }

            $cmp = self::compareDecimals($leftStr, $rightStr);

            return Collection::single($operation($cmp, 0));
        }

        [$leftQuantity, $leftIsQuantity]   = $this->extractQuantity($leftValue);
        [$rightQuantity, $rightIsQuantity] = $this->extractQuantity($rightValue);

        if ($leftIsQuantity || $rightIsQuantity) {
            if (!$leftIsQuantity || !$rightIsQuantity || $leftQuantity === null || $rightQuantity === null) {
                return Collection::empty();
            }

            $comparison = $this->compareQuantityValues($leftQuantity, $rightQuantity);
            if ($comparison === null) {
                return Collection::empty();
            }

            return Collection::single($operation($comparison, 0));
        }

        // DateTime: precision/timezone-aware ordering
        if ($this->isDateTimeString($leftValue) && $this->isDateTimeString($rightValue)) {
            $leftNorm  = $this->normalizeDateTimeString($leftValue);
            $rightNorm = $this->normalizeDateTimeString($rightValue);

            $leftPrecision  = $this->getDateTimePrecision($leftNorm);
            $rightPrecision = $this->getDateTimePrecision($rightNorm);

            if ($leftPrecision !== $rightPrecision) {
                $leftIsTimeOnly  = str_starts_with($leftNorm, 'T');
                $rightIsTimeOnly = str_starts_with($rightNorm, 'T');

                // Date/datetime vs time-only: incomparable types → empty
                if ($leftIsTimeOnly !== $rightIsTimeOnly) {
                    return Collection::empty();
                }

                $leftHasTime  = $this->hasTimeComponent($leftNorm);
                $rightHasTime = $this->hasTimeComponent($rightNorm);

                // Both have time components with different precision.
                // If both carry timezone info we can convert to UTC and compare precisely
                // (absolute timestamps are never ambiguous regardless of fractional precision).
                // Without timezone the comparison is ambiguous → empty.
                if ($leftHasTime && $rightHasTime) {
                    $leftHasTzEarly  = $this->hasTimezone($leftNorm);
                    $rightHasTzEarly = $this->hasTimezone($rightNorm);

                    if ($leftHasTzEarly && $rightHasTzEarly) {
                        $leftUtcEarly  = $this->toUtcTimestamp($leftNorm);
                        $rightUtcEarly = $this->toUtcTimestamp($rightNorm);

                        if ($leftUtcEarly === null || $rightUtcEarly === null) {
                            return Collection::empty();
                        }

                        return Collection::single($operation($leftUtcEarly, $rightUtcEarly));
                    }

                    return Collection::empty();
                }

                // One is date-only, the other is datetime: truncate to date precision.
                // If equal at that precision the comparison is ambiguous → empty.
                // If clearly ordered at that precision the result is definitive.
                if ($leftPrecision === null || $rightPrecision === null) {
                    return Collection::empty();
                }

                $minPrecision = min($leftPrecision, $rightPrecision);
                $leftTrunc    = $this->truncateToMinPrecision($leftNorm, $minPrecision);
                $rightTrunc   = $this->truncateToMinPrecision($rightNorm, $minPrecision);

                if ($leftTrunc === $rightTrunc) {
                    return Collection::empty();
                }

                return Collection::single($operation($leftTrunc, $rightTrunc));
            }

            $leftHasTz  = $this->hasTimezone($leftNorm);
            $rightHasTz = $this->hasTimezone($rightNorm);

            if ($leftHasTz !== $rightHasTz) {
                return Collection::empty();
            }

            if ($leftHasTz) {
                // Both have timezone: compare as UTC timestamps
                $leftUtc  = $this->toUtcTimestamp($leftNorm);
                $rightUtc = $this->toUtcTimestamp($rightNorm);

                if ($leftUtc === null || $rightUtc === null) {
                    return Collection::empty();
                }

                return Collection::single($operation($leftUtc, $rightUtc));
            }

            $leftValue  = $leftNorm;
            $rightValue = $rightNorm;
        }

        // Operands must be the same primitive type; mixed-type ordering is an error
        if (is_numeric($leftValue) !== is_numeric($rightValue)) {
            throw new EvaluationException('Ordering comparison requires operands of the same type');
        }

        $result = $operation($leftValue, $rightValue);

        return Collection::single($result);
    }

    /**
     * Compare two collections for equivalence (`~`): order-independent matching, after removing
     * equivalent duplicates, so Integer 1 matches Decimal 1.0.
     *
     * @param array<mixed> $left
     * @param array<mixed> $right
     *
     * @return bool|null True if equivalent, false if not, null if incomparable
     */
    private function collectionsEquivalent(array $left, array $right): ?bool
    {
        $left  = $this->normalizeCollectionEquivalence($left);
        $right = $this->normalizeCollectionEquivalence($right);

        // Different sizes cannot be equivalent
        if (count($left) !== count($right)) {
            return false;
        }

        // Track which right items have been matched to prevent double-matching.
        $matchedIndices = [];

        foreach ($left as $leftItem) {
            $foundMatch = false;

            foreach ($right as $rightIndex => $rightItem) {
                if (in_array($rightIndex, $matchedIndices, true)) {
                    continue;
                }

                $isEqual = $this->valuesEquivalent($leftItem, $rightItem);

                if ($isEqual === null) {
                    return null;
                }

                if ($isEqual === true) {
                    $matchedIndices[] = $rightIndex;
                    $foundMatch       = true;
                    break;
                }
            }

            if (!$foundMatch) {
                return false;
            }
        }

        return true;
    }

    /**
     * Normalize a collection by removing equivalent duplicates.
     *
     * In equivalence mode, values like 1 and 1.0 are considered the same,
     * so [1, 1.0, 2] becomes [1, 2].
     *
     * @param array<mixed> $items
     *
     * @return array<mixed>
     */
    private function normalizeCollectionEquivalence(array $items): array
    {
        $normalized = [];

        foreach ($items as $item) {
            $isDuplicate = false;

            foreach ($normalized as $existing) {
                $isEqual = $this->valuesEquivalent($item, $existing);

                // If equivalent, it's a duplicate
                if ($isEqual === true) {
                    $isDuplicate = true;
                    break;
                }
            }

            if (!$isDuplicate) {
                $normalized[] = $item;
            }
        }

        return $normalized;
    }

    /**
     * Compare two values for equivalence.
     *
     * @return bool|null True if equivalent, false if not, null if incomparable
     */
    private function valuesEquivalent(mixed $a, mixed $b): ?bool
    {
        // Normalize FHIR primitives and enums to PHP scalars
        $a = $this->evaluator->normalizeValue($a);
        $b = $this->evaluator->normalizeValue($b);

        // Unwrap FHIRPath date/time literal wrappers to plain strings for comparison
        if ($a instanceof FHIRPathTemporalTypeInterface) {
            $a = $a->getValue();
        }

        if ($b instanceof FHIRPathTemporalTypeInterface) {
            $b = $b->getValue();
        }

        // A number compares with a quantity as one with the unit '1'
        $leftQuantity  = $this->comparableQuantity($a);
        $rightQuantity = $this->comparableQuantity($b);
        if ($leftQuantity === null xor $rightQuantity === null) {
            $leftQuantity  ??= is_string($a) ? null : self::numberAsQuantity($a);
            $rightQuantity ??= is_string($b) ? null : self::numberAsQuantity($b);
        }

        if ($leftQuantity !== null && $rightQuantity !== null) {
            $comparison = $this->compareQuantityValues($leftQuantity, $rightQuantity);
            if ($comparison === null) {
                return null;
            }

            // Relative tolerance (~10% per FHIRPath spec), or absolute tolerance around zero
            $maxValue = max(abs($leftQuantity['value']), abs($rightQuantity['value']));

            return abs($comparison) <= ($maxValue > 0.0 ? $maxValue * 0.10 : self::FLOAT_TOLERANCE);
        }

        if ($leftQuantity !== null xor $rightQuantity !== null) {
            return false;
        }

        if ($a instanceof FHIRPathDecimal || $b instanceof FHIRPathDecimal) {
            $aStr = self::numericText($a);
            $bStr = self::numericText($b);

            if ($aStr === null || $bStr === null) {
                return false;
            }

            // Round both values to the least-precise operand's scale.
            // bcadd with a lower scale truncates; we need half-up rounding instead.
            $minPrec = min(self::fractionDigits($aStr), self::fractionDigits($bStr));

            return bccomp($this->bcRoundHalfUp($aStr, $minPrec), $this->bcRoundHalfUp($bStr, $minPrec), $minPrec) === 0;
        }

        // DateTime precision-aware comparison
        if (is_string($a) && is_string($b) && $this->isDateTimeString($a) && $this->isDateTimeString($b)) {
            return $this->compareDateTimeEquality($a, $b, true);
        }

        // String equivalence: case-insensitive per FHIRPath spec
        if (is_string($a) && is_string($b)) {
            return strcasecmp($a, $b) === 0;
        }

        // PHP would convert an object to a number to compare the two
        if (is_scalar($a) xor is_scalar($b)) {
            return false;
        }

        // Loose comparison for the rest, so that 1 ~ 1.0
        return $a == $b;
    }

    /**
     * Whether two values are the same number, whatever their trailing zeros or notation. A value that is
     * not a number equals none.
     */
    public static function numbersEqual(mixed $a, mixed $b): bool
    {
        $a = self::numericText($a);
        $b = self::numericText($b);

        return $a !== null && $b !== null && self::compareDecimals($a, $b) === 0;
    }

    private static function compareDecimals(string $a, string $b): int
    {
        $a = self::plainDecimal($a);
        $b = self::plainDecimal($b);

        return bccomp($a, $b, max(self::fractionDigits($a), self::fractionDigits($b)));
    }

    /**
     * A number's text in the plain notation bcmath reads, or null when the value is not a number.
     *
     * @return numeric-string|null
     */
    private static function numericText(mixed $value): ?string
    {
        return match (true) {
            $value instanceof FHIRPathDecimal       => self::plainDecimal($value->value),
            is_int($value), is_float($value)        => self::plainDecimal((string) $value),
            is_string($value) && is_numeric($value) => self::plainDecimal($value),
            default                                 => null,
        };
    }

    /**
     * @return numeric-string
     */
    private static function plainDecimal(string $number): string
    {
        $plain = DecimalNotation::plain(trim($number));

        if (!is_numeric($plain)) {
            throw new EvaluationException(sprintf("'%s' is not a decimal number", $number));
        }

        return $plain;
    }

    private static function fractionDigits(string $decimal): int
    {
        $point = strpos($decimal, '.');

        return $point === false ? 0 : strlen($decimal) - $point - 1;
    }

    /**
     * Round a bcmath numeric string to $scale decimal places using half-up rounding.
     *
     * bcadd($x, '0', $scale) truncates (floors toward zero), which produces incorrect
     * results for equivalence comparisons. This method adds half-a-ULP at the target
     * scale before truncating to get true half-up rounding.
     *
     * @param numeric-string $value
     *
     * @return numeric-string
     */
    private function bcRoundHalfUp(string $value, int $scale): string
    {
        if ($scale < 0) {
            return bcadd($value, '0', 0);
        }

        // half-a-unit at the target scale: "0.005" for scale=2, "0.05" for scale=1, etc.
        $half = '0.' . str_repeat('0', $scale) . '5';
        assert(is_numeric($half));

        if (str_starts_with(ltrim($value), '-')) {
            return bcsub($value, $half, $scale);
        }

        return bcadd($value, $half, $scale);
    }

    /**
     * Compare two date/time strings with precision and timezone awareness.
     *
     * FHIRPath spec rules for equality (=):
     * - Date-only vs DateTime (no T vs has T) → null (incomparable/unknown)
     * - DateTime vs DateTime with different sub-precision → false (definitively not equal)
     * - One has TZ, other doesn't → null (incomparable)
     * - Both have TZ → normalize to UTC for comparison
     *
     * For equivalence (~): any precision difference → false (never returns null)
     *
     * @return bool|null true=equal, false=not equal, null=incomparable
     */
    public function compareDateTimeEquality(string $a, string $b, bool $useEquivalence): ?bool
    {
        // Normalize zero-only fractional seconds before precision check
        $aNorm = $this->normalizeDateTimeString($a);
        $bNorm = $this->normalizeDateTimeString($b);

        $aPrecision = $this->getDateTimePrecision($aNorm);
        $bPrecision = $this->getDateTimePrecision($bNorm);

        if ($aPrecision === null || $bPrecision === null) {
            return $useEquivalence ? false : null;
        }

        if ($aPrecision !== $bPrecision) {
            if ($useEquivalence) {
                // Equivalence: any precision mismatch → not equivalent
                return false;
            }

            // Detect time-only strings (start with T, e.g. "T10:30:00")
            $aIsTimeOnly = str_starts_with($aNorm, 'T');
            $bIsTimeOnly = str_starts_with($bNorm, 'T');

            // Date/datetime vs time-only: fundamentally different types → not equal
            if ($aIsTimeOnly !== $bIsTimeOnly) {
                return false;
            }

            // Both time-only with different precision → incomparable (unknown)
            if ($aIsTimeOnly) {
                return null;
            }

            // Date-only vs datetime (one has T, other doesn't) → incomparable
            $aHasTime = $this->hasTimeComponent($aNorm);
            $bHasTime = $this->hasTimeComponent($bNorm);

            if ($aHasTime !== $bHasTime) {
                return null;
            }

            // Both date-only with different date precision → incomparable
            if (!$aHasTime) {
                return null;
            }

            // Both full datetimes (date+time): return false ONLY for seconds vs milliseconds
            // (precision 6 vs 7). The millisecond value is explicit and makes them definitively
            // unequal. All other datetime precision differences are incomparable.
            $minPrec = min($aPrecision, $bPrecision);
            $maxPrec = max($aPrecision, $bPrecision);

            if ($minPrec === 6 && $maxPrec === 7) {
                return false;
            }

            // Other datetime precision mismatches (e.g. hours vs minutes) → incomparable
            return null;
        }

        // Same precision: check timezone compatibility
        $aHasTz = $this->hasTimezone($aNorm);
        $bHasTz = $this->hasTimezone($bNorm);

        if ($aHasTz !== $bHasTz) {
            // One has explicit TZ, other doesn't → unknown what offset the other uses
            return $useEquivalence ? false : null;
        }

        if ($aHasTz) {
            // Both have timezone: normalize to UTC for comparison
            $aUtc = $this->utcMicroseconds($aNorm);
            $bUtc = $this->utcMicroseconds($bNorm);

            if ($aUtc === null || $bUtc === null) {
                return $useEquivalence ? false : null;
            }

            return $aUtc === $bUtc;
        }

        // Same precision, no timezone: compare normalized strings
        return $aNorm === $bNorm;
    }

    /**
     * Detect whether a date/time string has an explicit timezone offset.
     *
     * Matches trailing Z (UTC) or +/-HH:MM offset.
     */
    private function hasTimezone(string $value): bool
    {
        return preg_match('/([+-]\d{2}:\d{2}|Z)$/', $value) === 1;
    }

    /**
     * Detect whether a date/time string has a time component (contains T).
     */
    private function hasTimeComponent(string $value): bool
    {
        return str_contains($value, 'T');
    }

    /**
     * The same text for dates and times that are equal, whatever timezone they are written in.
     */
    public function canonicalDateTime(string $value): string
    {
        $value = $this->normalizeDateTimeString($value);

        return (string) ($this->hasTimezone($value) ? $this->utcMicroseconds($value) ?? $value : $value);
    }

    /**
     * A date and time with a timezone as microseconds since the Unix epoch, or null when it is not one.
     */
    private function utcMicroseconds(string $value): ?int
    {
        try {
            $dateTime = new \DateTimeImmutable(ltrim($value, '@'));
        } catch (\Exception) {
            return null;
        }

        return $dateTime->getTimestamp() * 1_000_000 + (int) $dateTime->format('u');
    }

    /**
     * Convert a datetime string with timezone info to a UTC floating-point timestamp.
     *
     * Returns null if the string cannot be parsed or has no timezone info.
     */
    private function toUtcTimestamp(string $value): ?float
    {
        // Strip any legacy @ prefix
        $value = ltrim($value, '@');

        try {
            $dt = new \DateTimeImmutable($value);

            return (float) $dt->format('U') + ((float) $dt->format('u')) / 1_000_000.0;
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Normalize a DateTime string for comparison.
     *
     * Strips @ prefix and normalizes zero-only fractional seconds.
     * Preserves timezone information.
     * E.g., "@T10:30:00.0" becomes "T10:30:00"
     * E.g., "@2018-03-01T10:30:00.000Z" becomes "2018-03-01T10:30:00Z"
     */
    private function normalizeDateTimeString(string $value): string
    {
        // Strip @ prefix
        $normalized = ltrim($value, '@');

        // Strip zero-only fractional seconds (.0, .00, .000)
        // Must preserve timezone, so we need to be careful
        // Pattern: fractional seconds are between the time part and optional timezone
        $normalized = preg_replace('/\.0+(?=([+-]\d{2}:\d{2}|Z)?$)/', '', $normalized) ?? $normalized;

        return $normalized;
    }

    /**
     * Detect if a value is a date/datetime/time string.
     *
     * The whole string has to be an ISO date, dateTime or time, not only its start: a code such as the
     * LOINC `8480-6` begins like a date and is not one. A date needs at least year and month, because a
     * bare year is indistinguishable from an integer. A leading `@` is accepted.
     */
    public function isDateTimeString(mixed $value): bool
    {
        // FHIRPath literal wrappers are always date/time values
        if ($value instanceof FHIRPathTemporalTypeInterface) {
            return true;
        }

        // The prefix check comes first because it is cheap and rules out nearly every string. It also
        // rules out a code such as `2012-99`, which has the shape of a date but no such month.
        return is_string($value)
            && preg_match('/^@?(\d{4}-(0[1-9]|1[0-2])(?!-(00|3[2-9]|[4-9]\d))|T([01]\d|2[0-4]))/', $value) === 1
            && $this->getDateTimePrecision($value)        !== null;
    }

    /**
     * Extract precision level from a DateTime string.
     *
     * Precision levels (per FHIRPath spec):
     * 1 = year
     * 2 = month
     * 3 = day
     * 4 = hour
     * 5 = minute
     * 6 = second
     * 7 = millisecond
     *
     * @return int|null Precision level 1-7, or null if not a valid DateTime
     */
    public function getDateTimePrecision(string $value): ?int
    {
        // Strip @ prefix
        $value = ltrim($value, '@');

        // Main DateTime pattern with optional timezone
        $pattern = '/^\d{4}(-\d{2}(-\d{2}(T\d{2}(:\d{2}(:\d{2}(\.\d+)?)?)?)?)?)?([+-]\d{2}:\d{2}|Z)?$/';

        // Time-only pattern (e.g., @T10:30:00)
        $timePattern = '/^T\d{2}(:\d{2}(:\d{2}(\.\d+)?)?)?([+-]\d{2}:\d{2}|Z)?$/';

        if (!preg_match($pattern, $value) && !preg_match($timePattern, $value)) {
            return null;
        }

        // Strip timezone suffix for length analysis
        $stripped = preg_replace('/([+-]\d{2}:\d{2}|Z)$/', '', $value) ?? $value;

        // Check for non-zero fractional seconds
        // .0, .00, .000 are normalized to second precision (6)
        // .001, .123, etc. are millisecond precision (7)
        $hasNonZeroFractionalSeconds = false;
        if (str_contains($stripped, '.')) {
            if (preg_match('/\.(\d+)/', $stripped, $matches)) {
                // Check if fractional part contains any non-zero digit
                $hasNonZeroFractionalSeconds = !preg_match('/^0+$/', $matches[1]);

                // If all zeros, strip them from $stripped for subsequent pattern matching
                if (!$hasNonZeroFractionalSeconds) {
                    $stripped = preg_replace('/\.0+$/', '', $stripped) ?? $stripped;
                }
            }
        }

        return match (true) {
            $hasNonZeroFractionalSeconds                                     => 7,
            preg_match('/T\d{2}:\d{2}:\d{2}$/', $stripped) === 1             => 6,
            preg_match('/T\d{2}:\d{2}$/', $stripped)       === 1             => 5,
            preg_match('/T\d{2}$/', $stripped)             === 1             => 4,
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $stripped) === 1             => 3,
            preg_match('/^\d{4}-\d{2}$/', $stripped)       === 1             => 2,
            preg_match('/^\d{4}$/', $stripped)             === 1             => 1,
            default                                                          => null,
        };
    }

    /**
     * @return array{0: array{value: float, code: string, unit: string, system: string|null}|null, 1: bool}
     */
    private function extractQuantity(mixed $value): array
    {
        $value = $this->evaluator->normalizeValue($value);

        if (is_array($value)) {
            $isQuantity = array_key_exists('value', $value)
                && (array_key_exists('code', $value) || array_key_exists('unit', $value) || array_key_exists('system', $value));

            if (!$isQuantity) {
                return [null, false];
            }

            if (!is_numeric($value['value'])) {
                return [null, true];
            }

            $code   = is_string($value['code'] ?? null) ? $value['code'] : null;
            $unit   = is_string($value['unit'] ?? null) ? $value['unit'] : $code;
            $system = is_string($value['system'] ?? null) ? $value['system'] : null;

            if ($code === null || $code == '') {
                return [null, true];
            }

            if ($system !== null && $system !== self::UCUM_SYSTEM_URL) {
                return [null, true];
            }

            return [[
                'value'  => (float) $value['value'],
                'code'   => $code,
                'unit'   => $unit,
                'system' => $system,
            ], true];
        }

        if (!is_object($value)) {
            return [null, false];
        }

        $hasValue  = $this->readObjectProperty($value, 'value', true);
        $hasCode   = $this->readObjectProperty($value, 'code', true);
        $hasUnit   = $this->readObjectProperty($value, 'unit', true);
        $hasSystem = $this->readObjectProperty($value, 'system', true);

        if (!$hasValue || (!$hasCode && !$hasUnit && !$hasSystem)) {
            return [null, false];
        }

        $rawValue = $this->readObjectProperty($value, 'value');
        if (!is_numeric($rawValue)) {
            return [null, true];
        }

        $codeValue   = $this->readObjectProperty($value, 'code');
        $unitValue   = $this->readObjectProperty($value, 'unit');
        $systemValue = $this->readObjectProperty($value, 'system');

        $code   = is_string($codeValue) ? $codeValue : null;
        $unit   = is_string($unitValue) ? $unitValue : $code;
        $system = is_string($systemValue) ? $systemValue : null;

        if ($code === null || $code == '') {
            return [null, true];
        }

        if ($system !== null && $system !== self::UCUM_SYSTEM_URL) {
            return [null, true];
        }

        return [[
            'value'  => (float) $rawValue,
            'code'   => $code,
            'unit'   => $unit,
            'system' => $system,
        ], true];
    }

    private function readObjectProperty(object $value, string $property, bool $existsOnly = false): mixed
    {
        if (property_exists($value, $property) && self::isDirectlyReadable($value, $property)) {
            if ($existsOnly) {
                return true;
            }

            return $this->evaluator->normalizeValue($value->$property);
        }

        $getter = 'get' . ucfirst($property);
        if (method_exists($value, $getter)) {
            if ($existsOnly) {
                return true;
            }

            return $this->evaluator->normalizeValue($value->$getter());
        }

        return $existsOnly ? false : null;
    }

    /**
     * Whether a declared property can actually be read off this instance.
     *
     * `property_exists()` answers "is it declared", not "can it be read". A typed property with no
     * default that was never assigned is declared but **uninitialized**, and reading it raises
     * `Error: Typed property ... must not be accessed before initialization` rather than returning
     * null. Generated resources are full of these: `ObservationResource::$value` backs a `value[x]`
     * choice and stays uninitialized whenever the instance carries no value, so probing an
     * Observation for a Quantity shape used to kill the whole validation run.
     *
     * Returning false here falls through to the getter path, which is strictly better than throwing,
     * and finally to "absent" — the correct answer for a property that holds nothing.
     *
     * Initialized-but-null is deliberately still "readable", so a property explicitly set to null
     * keeps its existing meaning; only never-assigned properties change behaviour.
     */
    private static function isDirectlyReadable(object $value, string $property): bool
    {
        try {
            $reflection = new \ReflectionProperty($value, $property);
        } catch (\ReflectionException) {
            // property_exists() was true, so this is a dynamic property — always readable.
            return true;
        }

        if (!$reflection->isPublic() || $reflection->isStatic()) {
            return false;
        }

        return $reflection->isInitialized($value);
    }

    /**
     * @param array{value: float, code: string, unit: string, system: string|null} $left
     * @param array{value: float, code: string, unit: string, system: string|null} $right
     */
    private function compareQuantityValues(array $left, array $right): ?float
    {
        $leftOriginal  = $left['code'];
        $rightOriginal = $right['code'];

        // Normalize calendar duration keywords to UCUM codes
        $leftUnit  = self::CALENDAR_TO_UCUM[$leftOriginal]  ?? $leftOriginal;
        $rightUnit = self::CALENDAR_TO_UCUM[$rightOriginal] ?? $rightOriginal;

        if ($leftUnit === $rightUnit) {
            // UCUM codes 'mo' (month) and 'a' (year) are context-dependent calendar
            // approximations. A UCUM quantity with code 'mo'/'a' and a calendar duration
            // keyword ('month'/'year') normalise to the same UCUM code but are NOT
            // interchangeable per the FHIRPath spec — the comparison is incomparable.
            if ($leftOriginal !== $rightOriginal) {
                $ucumCalendarCodes = ['mo' => true, 'a' => true];
                if (isset($ucumCalendarCodes[$leftUnit])) {
                    $leftIsKeyword  = isset(self::CALENDAR_TO_UCUM[$leftOriginal]);
                    $rightIsKeyword = isset(self::CALENDAR_TO_UCUM[$rightOriginal]);
                    if ($leftIsKeyword !== $rightIsKeyword) {
                        return null;
                    }
                }
            }

            return $left['value'] - $right['value'];
        }

        if ($this->hasIncomparableDurationMix($leftUnit, $rightUnit)) {
            return null;
        }

        $leftYearMonth  = self::YEAR_MONTH_CONVERSION[$leftUnit]  ?? null;
        $rightYearMonth = self::YEAR_MONTH_CONVERSION[$rightUnit] ?? null;
        if ($leftYearMonth !== null && $rightYearMonth !== null) {
            return $left['value'] * $leftYearMonth - $right['value'] * $rightYearMonth;
        }

        $leftSeconds  = self::CALENDAR_DURATION_SECONDS[$leftUnit]  ?? null;
        $rightSeconds = self::CALENDAR_DURATION_SECONDS[$rightUnit] ?? null;
        if ($leftSeconds !== null && $rightSeconds !== null) {
            return $left['value'] * $leftSeconds - $right['value'] * $rightSeconds;
        }

        $leftConverted  = $this->ucum->toBase($leftUnit, $left['value']);
        $rightConverted = $this->ucum->toBase($rightUnit, $right['value']);

        if ($leftConverted === null || $rightConverted === null) {
            return null;
        }

        if ($leftConverted['base'] !== $rightConverted['base']) {
            return null;
        }

        return $leftConverted['value'] - $rightConverted['value'];
    }

    /**
     * Truncate a normalized date/time string to the given precision level.
     *
     * Strips the timezone suffix then takes the leading characters that correspond
     * to the requested precision. Used for ordering comparisons between a date-only
     * value and a datetime value (one has time components, the other does not).
     *
     * Precision levels: 1=year, 2=month, 3=day, 4=hour, 5=minute, 6=second
     */
    private function truncateToMinPrecision(string $value, int $precision): string
    {
        // Strip timezone suffix
        $stripped = (string) preg_replace('/([+-]\d{2}:\d{2}|Z)$/', '', $value);

        // Time-only strings (T-prefixed) use shorter character positions
        if (str_starts_with($stripped, 'T')) {
            return match (true) {
                $precision >= 6 => substr($stripped, 0, 9), // "THH:MM:SS"
                $precision >= 5 => substr($stripped, 0, 6), // "THH:MM"
                default         => substr($stripped, 0, 3), // "THH"
            };
        }

        return match (true) {
            $precision >= 6 => substr($stripped, 0, 19), // "YYYY-MM-DDTHH:MM:SS"
            $precision >= 5 => substr($stripped, 0, 16), // "YYYY-MM-DDTHH:MM"
            $precision >= 4 => substr($stripped, 0, 13), // "YYYY-MM-DDTHH"
            $precision >= 3 => substr($stripped, 0, 10), // "YYYY-MM-DD"
            $precision >= 2 => substr($stripped, 0, 7),  // "YYYY-MM"
            default         => substr($stripped, 0, 4),  // "YYYY"
        };
    }

    private function hasIncomparableDurationMix(string $leftUnit, string $rightUnit): bool
    {
        $leftIsCalendar  = array_key_exists($leftUnit, self::CALENDAR_DURATION_SECONDS);
        $rightIsCalendar = array_key_exists($rightUnit, self::CALENDAR_DURATION_SECONDS);

        if ($leftIsCalendar === $rightIsCalendar) {
            return false;
        }

        return array_key_exists($leftUnit, self::DURATION_ABOVE_WEEK)
            || array_key_exists($rightUnit, self::DURATION_ABOVE_WEEK);
    }
}
