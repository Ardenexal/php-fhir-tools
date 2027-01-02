<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Evaluator;

use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;

/**
 * Adds a duration to an ISO 8601 date, dateTime or time, on the calendar and clock it is written in.
 *
 * No time zone takes part: an offset is set aside and put back as written, because FHIRPath adds to the
 * components of the value. See https://hl7.org/fhirpath/#datetime-arithmetic.
 *
 * @internal
 */
final class TemporalArithmetic
{
    private const PATTERN = '/^(?:(?<year>\d{4})(?:-(?<month>\d{2})(?:-(?<day>\d{2}))?)?)?'
        . '(?<clock>T(?:(?<hour>[01]\d|2[0-4])(?::(?<minute>[0-5]\d)(?::(?<second>[0-5]\d|60)(?:\.(?<fraction>\d+))?)?)?)?)?'
        . '(?<offset>Z|[+-]\d{2}:\d{2})?$/';

    /** Microseconds in each unit that a time takes. */
    private const MICROSECONDS = [
        'hour'        => 3_600_000_000,
        'minute'      => 60_000_000,
        'second'      => 1_000_000,
        'millisecond' => 1_000,
    ];

    private const DAY = 86_400_000_000;

    /**
     * Microseconds in each component, for an amount that is finer than the value. FHIRPath fixes a year
     * at 365 days and a month at 30, whichever year or month the value names.
     */
    private const CONVERSION = [
        'year'  => 365 * self::DAY,
        'month' => 30  * self::DAY,
        'week'  => 7   * self::DAY,
        'day'   => self::DAY,
    ] + self::MICROSECONDS;

    /** No sum with more days than this can end between the years 0001 and 9999. */
    private const MAX_DAYS = 3_660_000;

    private const MAX_MONTHS = 120_000;

    /**
     * @param string $value  A date, dateTime or time; a time begins with `T`
     * @param float  $amount Negative to subtract. Only seconds and milliseconds use the decimal part
     * @param string $unit   One of year, month, week, day, hour, minute, second and millisecond
     * @param bool   $isDate Whether the value is known to be a date. A dateTime without a time looks the same
     *
     * @return string|null The sum at the precision of the value, or null outside the years 0001 to 9999
     *
     * @throws EvaluationException When the value does not take the unit, or has an impossible month or day
     */
    public static function add(string $value, float $amount, string $unit, bool $isDate = false): ?string
    {
        if (preg_match(self::PATTERN, $value, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        if ((int) ($parts['month'] ?? 1) < 1 || (int) ($parts['month'] ?? 1) > 12 || (int) ($parts['day'] ?? 1) < 1 || (int) ($parts['day'] ?? 1) > 31) {
            throw new EvaluationException("'{$value}' is not a date", 0, 0);
        }

        $isTime = $parts['year'] === null;

        if ($isTime && !isset(self::MICROSECONDS[$unit])) {
            throw new EvaluationException("A time takes hours, minutes, seconds or milliseconds, not '{$unit}'", 0, 0);
        }

        if ($isDate && isset(self::MICROSECONDS[$unit])) {
            throw new EvaluationException("A date takes years, months, weeks or days, not '{$unit}'", 0, 0);
        }

        if ($unit !== 'second' && $unit !== 'millisecond') {
            $amount = self::truncate($amount);
        }

        [$amount, $unit] = self::toPrecision($amount, $unit, $parts);

        $microseconds = round($amount * (self::MICROSECONDS[$unit] ?? 0));
        $days         = $amount * match ($unit) {
            'week'  => 7,
            'day'   => 1,
            default => 0,
        };
        $months = $amount * match ($unit) {
            'year'  => 12,
            'month' => 1,
            default => 0,
        };

        if ($isTime) {
            // A time wraps at midnight, so whole days make no difference
            $microseconds = fmod($microseconds, self::DAY);
        }

        // Also keeps the casts below within PHP's integers
        if (abs($days) + abs($microseconds) / self::DAY > self::MAX_DAYS || abs($months) > self::MAX_MONTHS) {
            return null;
        }

        $clock = self::clockOf($parts) + (int) $microseconds;
        $carry = (int) floor($clock / self::DAY);
        $clock = self::formatClock($clock - $carry * self::DAY, $parts);

        if ($isTime) {
            return $clock . $parts['offset'];
        }

        $date = self::addToDate($parts, (int) $months, (int) $days + $carry);

        return $date === null ? null : $date . $clock . $parts['offset'];
    }

    /**
     * Converts an amount that is finer than the value to the value's last component, and drops the rest.
     *
     * @param array<array-key, string|null> $parts
     *
     * @return array{float, string}
     */
    private static function toPrecision(float $amount, string $unit, array $parts): array
    {
        $last = match (true) {
            $parts['second'] !== null => 'millisecond',
            $parts['minute'] !== null => 'minute',
            $parts['hour']   !== null => 'hour',
            $parts['day']    !== null => 'day',
            $parts['month']  !== null => 'month',
            default                   => 'year',
        };

        if (self::CONVERSION[$unit] >= self::CONVERSION[$last]) {
            return [$amount, $unit];
        }

        // 12 months are a year, although 12 times 30 days are not
        $converted = $unit === 'month' ? $amount / 12 : $amount * self::CONVERSION[$unit] / self::CONVERSION[$last];

        return [self::truncate($converted), $last];
    }

    /**
     * @param array<array-key, string|null> $parts
     */
    private static function addToDate(array $parts, int $months, int $days): ?string
    {
        // Months since the year 0000, so that December carries into the next year
        $month = (int) $parts['year'] * 12 + (int) ($parts['month'] ?? 1) - 1 + $months;
        if ($month < 12 || $month >= 120_000) {
            return null;
        }

        $year  = intdiv($month, 12);
        $month = $month % 12 + 1;
        $day   = (int) ($parts['day'] ?? 1);
        $first = (new \DateTimeImmutable('@0'))->setDate($year, $month, 1);

        if ($months !== 0) {
            // The last day of the month stands in for a day the month does not have
            $day = min($day, (int) $first->format('t'));
        }

        $date = $first->setDate($year, $month, $day + $days);
        $year = (int) $date->format('Y');

        if ($year < 1 || $year > 9999) {
            return null;
        }

        return $date->format(match (true) {
            $parts['month'] === null => 'Y',
            $parts['day']   === null => 'Y-m',
            default                  => 'Y-m-d',
        });
    }

    /**
     * Microseconds since midnight.
     *
     * @param array<array-key, string|null> $parts
     */
    private static function clockOf(array $parts): int
    {
        return (int) $parts['hour']  * self::MICROSECONDS['hour']
            + (int) $parts['minute'] * self::MICROSECONDS['minute']
            + (int) $parts['second'] * self::MICROSECONDS['second']
            + (int) substr(str_pad($parts['fraction'] ?? '', 6, '0'), 0, 6);
    }

    /**
     * Writes the clock at the precision of the value.
     *
     * Seconds and milliseconds are one precision, so a fraction shows when there is one. It keeps the
     * number of digits it was written with, and has at least three.
     *
     * @param array<array-key, string|null> $parts
     */
    private static function formatClock(int $clock, array $parts): string
    {
        if ($parts['clock'] === null) {
            return '';
        }

        $time = 'T' . gmdate('H:i:s', intdiv($clock, 1_000_000));

        if ($parts['second'] === null) {
            return substr($time, 0, strlen($parts['clock']));
        }

        $microseconds = $clock % 1_000_000;
        $written      = $parts['fraction'] ?? '';
        $digits       = $microseconds % 1_000 === 0 ? 3 : 6;

        if ($written === '' && $microseconds === 0) {
            return $time;
        }

        // Digits past the microsecond cannot change, so they are carried over
        $fraction = sprintf('%06d', $microseconds) . substr($written, 6);

        return $time . '.' . substr($fraction, 0, max($digits, strlen($written)));
    }

    private static function truncate(float $value): float
    {
        return $value < 0 ? ceil($value) : floor($value);
    }
}
