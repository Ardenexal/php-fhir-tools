<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Integration;

use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An expression that compares values gives one answer, whether the resource is a raw array or a
 * deserialised model.
 */
final class ValueEqualityTest extends TestCase
{
    /**
     * Codes that begin like a date: LOINC's four-digit codes, and text that only starts like one.
     *
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function dateLikeCodes(): iterable
    {
        yield 'equals' => ["code.coding[0].code = '8480-6'", [true]];
        yield 'equals another code' => ["code.coding[0].code = '8462-4'", [false]];
        yield 'not equals' => ["code.coding[0].code != '8462-4'", [true]];
        yield 'equivalent' => ["code.coding[0].code ~ '8480-6'", [true]];
        yield 'where()' => ["code.coding.where(code = '8480-6').display", ['Systolic blood pressure']];
        yield 'ordering' => ["code.coding[0].code > '8462-4'", [true]];
        yield 'year and text' => ["'2012-ABC' = '2012-ABC'", [true]];
        yield 'time prefix and text' => ["'T12x' = 'T12x'", [true]];
        yield 'no such month' => ["'2012-99' = '2012-01-01'", [false]];
        yield 'no such day' => ["'2012-01-45' = '2012-01'", [false]];
        yield 'no such hour' => ["'T77' = 'T10:00'", [false]];
        yield 'dates as text stay incomparable' => ["'2012-01-31' = '2012-01'", []];
        yield 'a date is still a date' => ['effective = @2020-01-02T10:00:00+10:00', [true]];
        yield 'dates of different precision stay incomparable' => ['effective = @2020-01-02', []];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('dateLikeCodes')]
    public function testCodesThatBeginLikeADateCompareAsText(string $expression, array $expected): void
    {
        $this->assertSameOnArrayAndModel($expected, $expression, [
            'resourceType'      => 'Observation',
            'status'            => 'final',
            'effectiveDateTime' => '2020-01-02T00:00:00Z',
            'code'              => ['coding' => [
                ['system' => 'http://loinc.org', 'code' => '8480-6', 'display' => 'Systolic blood pressure'],
                ['system' => 'http://loinc.org', 'code' => '8462-4', 'display' => 'Diastolic blood pressure'],
            ]],
        ]);
    }

    /**
     * @param list<mixed>          $expected
     * @param array<string, mixed> $resource
     */
    private function assertSameOnArrayAndModel(array $expected, string $expression, array $resource): void
    {
        $service = new FHIRPathService();
        $model   = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize((string) json_encode($resource));

        foreach (['array' => $resource, 'model' => $model] as $shape => $input) {
            $items = array_map(self::plain(...), $service->evaluate($expression, $input)->toArray());

            self::assertSame($expected, $items, $expression . ' on the ' . $shape);
        }
    }

    /** A primitive's value, which a model holds in a wrapper. */
    private static function plain(mixed $item): mixed
    {
        return $item instanceof \Stringable ? (string) $item : $item;
    }
}
