<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Integration;

use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathDate;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathDateTime;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathTemporalTypeInterface;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathTime;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Date arithmetic on the elements of a resource, whose type decides what they take. The sums themselves
 * are covered by TemporalArithmeticTest and by HL7's cases in FHIRPathSpecificationTest.
 */
final class DateArithmeticTest extends TestCase
{
    private const OBSERVATION = '{"resourceType": "Observation", "status": "final", "code": {"text": "x"},'
        . ' "effectivePeriod": {"start": "2014", "end": "2014-06-15"}, "issued": "2020-01-01T00:00:00.500000Z", "valueTime": "10:30:00",'
        . ' "component": [{"code": {"text": "year as text"}, "valueString": "2014"}, {"code": {"text": "time as text"}, "valueString": "10:30"}]}';

    private const PATIENT = '{"resourceType": "Patient", "birthDate": "1974-01-31"}';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function sumsOnElements(): iterable
    {
        yield 'date' => [self::PATIENT, 'birthDate + 1 month', '1974-02-28'];
        yield 'dateTime with only a year' => [self::OBSERVATION, 'effective.start + 24 months', '2016'];
        yield 'dateTime with only a year takes hours' => [self::OBSERVATION, 'effective.start + 8760 hours', '2015'];
        yield 'dateTime with only a day takes hours' => [self::OBSERVATION, 'effective.end + 36 hours', '2014-06-16'];
        yield 'instant' => [self::OBSERVATION, 'issued + 1.5 seconds', '2020-01-01T00:00:02.000000Z'];
        yield 'time' => [self::OBSERVATION, 'value + 14 hours', 'T00:30:00'];
    }

    #[DataProvider('sumsOnElements')]
    public function testSumsOnElements(string $json, string $expression, string $expected): void
    {
        foreach ($this->arrayAndModel($json) as $form => $resource) {
            self::assertSame([$expected], array_map(strval(...), (new FHIRPathService())->evaluate($expression, $resource)->toArray()), $form);
        }
    }

    /**
     * @return iterable<string, array{string, string, FHIRPathTemporalTypeInterface}>
     */
    public static function resultTypes(): iterable
    {
        yield 'date' => [self::PATIENT, 'birthDate + 1 month', new FHIRPathDate('1974-02-28')];
        yield 'dateTime with only a year' => [self::OBSERVATION, 'effective.start + 1 year', new FHIRPathDateTime('2015')];
        yield 'instant' => [self::OBSERVATION, 'issued + 1 second', new FHIRPathDateTime('2020-01-01T00:00:01.500000Z')];
        yield 'time' => [self::OBSERVATION, 'value + 1 hour', new FHIRPathTime('11:30:00')];
        yield 'date literal' => [self::PATIENT, '@2014 + 1 year', new FHIRPathDate('2015')];
        yield 'dateTime literal with only a year' => [self::PATIENT, '@2014T + 1 year', new FHIRPathDateTime('2015T')];
    }

    #[DataProvider('resultTypes')]
    public function testTheResultHasTheTypeOfTheValue(string $json, string $expression, FHIRPathTemporalTypeInterface $expected): void
    {
        self::assertEquals([$expected], (new FHIRPathService())->evaluate($expression, $this->arrayAndModel($json)['model'])->toArray());
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function functionsOnDates(): iterable
    {
        yield 'type()' => ['(@2014 + 1 year).type().name', ['Date']];
        yield 'toString() of a time' => ['(@T10:30 + 1 hour).toString()', ['11:30']];
        yield 'toDateTime()' => ['(@2014-06-15 + 1 day).toDateTime()', ['2014-06-16']];
        yield 'toDate()' => ['(@2014-06-15T10:00:00 + 1 day).toDate()', ['2014-06-16']];
        yield 'toTime()' => ['(@T10:30 + 1 hour).toTime()', ['T11:30']];
        yield 'toDate() on an element' => ['birthDate.toDate()', ['1974-01-31']];
        yield 'convertsToDate()' => ['(today() + 1 day).convertsToDate()', [true]];
        yield 'convertsToDateTime() on an element' => ['birthDate.convertsToDateTime()', [true]];
        yield 'convertsToTime()' => ['@T10:30.convertsToTime()', [true]];
        yield 'another sum' => ['@2014 + 1 year + 1 year = @2016', [true]];
        yield 'comparison with text' => ["(@2014-06-15 + 1 day) = '2014-06-16'", [true]];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('functionsOnDates')]
    public function testFunctionsTakeDateObjects(string $expression, array $expected): void
    {
        self::assertSame($expected, (new FHIRPathService())->evaluate($expression, $this->arrayAndModel(self::PATIENT)['model'])->toArray());
    }

    public function testADateElementRefusesHours(): void
    {
        ['array' => $array, 'model' => $model] = $this->arrayAndModel(self::PATIENT);

        // A raw array cannot tell a date from a dateTime without a time
        self::assertSame('1974-01-31', (string) (new FHIRPathService())->evaluate('birthDate + 12 hours', $array)->first());

        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage("A date takes years, months, weeks or days, not 'hour'");

        (new FHIRPathService())->evaluate('birthDate + 12 hours', $model);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textThatIsNotADate(): iterable
    {
        yield 'year' => ['component[0].value + 1 year'];
        yield 'time of day' => ['component[1].value + 1 hour'];
    }

    #[DataProvider('textThatIsNotADate')]
    public function testAStringElementIsNotReadAsAYearOrATime(string $expression): void
    {
        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage('Arithmetic operators require numeric operands');

        (new FHIRPathService())->evaluate($expression, $this->arrayAndModel(self::OBSERVATION)['model']);
    }

    /**
     * @return array{array: array<string, mixed>, model: object}
     */
    private function arrayAndModel(string $json): array
    {
        /** @var array<string, mixed> $array */
        $array = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return ['array' => $array, 'model' => FHIRSerializationService::createDefault()->deserialize($json)];
    }
}
