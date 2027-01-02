<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Unit\Evaluator;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\TemporalArithmetic;
use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What HL7's date arithmetic cases, which FHIRPathSpecificationTest runs, leave open.
 */
final class TemporalArithmeticTest extends TestCase
{
    /**
     * @return iterable<string, array{string, float, string, string|null}>
     */
    public static function sums(): iterable
    {
        // Month ends (#287)
        yield 'month end in a leap year' => ['2024-01-31', 1, 'month', '2024-02-29'];
        yield 'month end, subtracting' => ['2024-05-31', -1, 'month', '2024-04-30'];
        yield 'month end, across a year' => ['2023-12-31', 2, 'month', '2024-02-29'];
        yield 'leap day plus 12 months' => ['2024-02-29', 12, 'month', '2025-02-28'];
        yield 'leap day minus a year' => ['2024-02-29', -1, 'year', '2023-02-28'];
        yield 'leap day plus four years' => ['2024-02-29', 4, 'year', '2028-02-29'];
        yield 'month end that exists' => ['2026-01-31', 2, 'month', '2026-03-31'];
        yield 'month end of a dateTime' => ['2026-01-31T23:30:00+10:00', 1, 'month', '2026-02-28T23:30:00+10:00'];
        yield 'January minus a month' => ['2026-01-15', -1, 'month', '2025-12-15'];
        yield 'days still roll over' => ['2026-01-31', 1, 'day', '2026-02-01'];

        // Fractions as written (#289)
        yield 'one digit is written as three' => ['2020-01-01T00:00:00.5Z', 1, 'second', '2020-01-01T00:00:01.500Z'];
        yield 'six digits' => ['2020-01-01T00:00:00.500000Z', 1, 'second', '2020-01-01T00:00:01.500000Z'];
        yield 'six digits that used to round up' => ['2020-01-01T00:00:00.999600Z', 1, 'second', '2020-01-01T00:00:01.999600Z'];
        yield 'nine digits' => ['2020-01-01T00:00:00.123456789Z', 1, 'day', '2020-01-02T00:00:00.123456789Z'];
        yield 'zeros are kept' => ['2020-01-01T00:00:00.000Z', 1, 'hour', '2020-01-01T01:00:00.000Z'];

        // Decimal seconds (#290)
        yield 'half a second back over midnight' => ['2020-01-01T00:00:00', -0.5, 'second', '2019-12-31T23:59:59.500'];
        yield 'fractions that add up to a second' => ['2020-01-01T00:00:00.500', 0.5, 'second', '2020-01-01T00:00:01.000'];
        yield 'less than a millisecond' => ['2020-01-01T00:00:00', 1.5, 'millisecond', '2020-01-01T00:00:00.001500'];

        // Times (#288)
        yield 'time past midnight' => ['T23:00:00', 2, 'hour', 'T01:00:00'];
        yield 'time before midnight' => ['T00:00', -1, 'minute', 'T23:59'];
        yield 'time minus more than a day' => ['T12:00:00', -25, 'hour', 'T11:00:00'];
        yield 'time plus more seconds than a date can take' => ['T12:00:00', 1e12, 'second', 'T13:46:40'];

        // Offsets are put back as written
        yield 'zero offset' => ['2020-01-01T10:00:00+00:00', 1, 'hour', '2020-01-01T11:00:00+00:00'];
        yield 'negative zero offset' => ['2020-01-01T10:00:00-00:00', 1, 'hour', '2020-01-01T11:00:00-00:00'];

        yield 'no such hour' => ['2020-01-01T25:00:00', 1, 'day', null];

        // The years 0001 to 9999
        yield 'last day there is' => ['9999-12-30', 1, 'day', '9999-12-31'];
        yield 'time past the last day' => ['9999-12-31T23:59:59Z', 1, 'second', null];
        yield 'month past the last year' => ['9999-12-01', 1, 'month', null];
        yield 'first day there is' => ['0001-01-02', -1, 'day', '0001-01-01'];
        yield 'month before the first year' => ['0001-01-31', -1, 'month', null];
        yield 'more days than PHP can hold' => ['2020-01-01', 1e20, 'day', null];
        yield 'more months than PHP can hold' => ['2020-01-01', -1e20, 'month', null];
    }

    #[DataProvider('sums')]
    public function testAdd(string $value, float $amount, string $unit, ?string $expected): void
    {
        self::assertSame($expected, TemporalArithmetic::add($value, $amount, $unit));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unitsATimeDoesNotTake(): iterable
    {
        foreach (['year', 'month', 'week', 'day'] as $unit) {
            yield $unit => [$unit];
        }
    }

    #[DataProvider('unitsATimeDoesNotTake')]
    public function testATimeRefusesADayOrLonger(string $unit): void
    {
        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage("A time takes hours, minutes, seconds or milliseconds, not '{$unit}'");

        TemporalArithmetic::add('T10:00:00', 1, $unit);
    }

    public function testTheDefaultTimeZoneTakesNoPart(): void
    {
        $zone = date_default_timezone_get();

        try {
            // Clocks in Melbourne went from 02:00 to 03:00 that night
            date_default_timezone_set('Australia/Melbourne');

            self::assertSame('2020-10-04T02:30:00', TemporalArithmetic::add('2020-10-04T01:30:00', 1, 'hour'));
        } finally {
            date_default_timezone_set($zone);
        }
    }
}
