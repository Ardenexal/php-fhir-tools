<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Integration;

use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use Ardenexal\FHIRTools\Component\Models\R4\DataType\Address;
use Ardenexal\FHIRTools\Component\Models\R4\DataType\Extension;
use Ardenexal\FHIRTools\Component\Models\R4\Extension\PatBirthPlaceExtension;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\CodePrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\StringPrimitive;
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
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function equalities(): iterable
    {
        yield 'equal complex values' => ['category[0] = category[1]', [true]];
        yield 'children in another order' => ['code = category[0]', [true]];
        yield 'a different child' => ['category[0] = category[2]', [false]];
        yield 'not equals' => ['category[0] != category[2]', [true]];
        yield 'a missing child' => ['category[2].coding = category[3].coding', [false]];
        yield 'an element id' => ['category[0] = category[4]', [false]];
        yield 'a primitive as an operand ignores its extension' => ['category[0].coding.code = category[5].coding.code', [true]];
        yield 'a primitive inside a complex value does not' => ['category[0] = category[5]', [false]];
        yield 'another type' => ['category[0] = code.coding', [false]];
        yield 'a primitive and a complex value' => ["category[0] = 'laboratory'", [false]];
        yield 'choice elements of different types' => ['extension[0] = extension[1]', [false]];

        yield 'identifiers' => ['identifier[0] = identifier[1]', [true]];
        yield 'different identifiers' => ['identifier[0] = identifier[2]', [false]];
        yield 'different identifiers, not equals' => ['identifier[0] != identifier[2]', [true]];
        yield 'equivalent identifiers' => ['identifier[0] ~ identifier[1]', [true]];
        yield 'contact points' => ['contained.telecom[0] = contained.telecom[1]', [true]];

        yield 'quantities convert units' => ['component[0].value = component[1].value', [true]];
        yield 'quantities without a common unit' => ['component[0].value = component[2].value', []];
        yield 'a quantity with a comparator' => ['component[0].value = component[3].value', [false]];
        yield 'quantities without a code' => ['component[4].value = component[5].value', [true]];
        yield 'a quantity and a period' => ['component[0].value = component[6].value', [false]];
        yield 'a quantity literal' => ["component[0].value = 10 'mm'", [true]];
        yield 'a number is a quantity of 1' => ["1 = 1 '1'", [true]];
        yield 'a decimal is a quantity of 1' => ["1.5 '1' = 1.5", [true]];
        yield 'a number and a length' => ["1 'cm' = 1", []];
        yield 'a quantity and a string' => ["1 '1' = '1'", [false]];
        yield 'a quantity is not equivalent to a number' => ['component[0].value ~ 1', []];
        yield 'a quantity is not equivalent to a boolean' => ['component[0].value ~ true', [false]];
        yield 'a complex value is not equivalent to a number' => ['category[0] ~ 1', [false]];
        yield 'the error of converting a float' => ["0.3 'kg' = 300 'g'", [true]];
        yield 'what is left of subtracting' => ["(0.3 'kg' - 0.1 'kg' - 0.2 'kg') = 0 'kg'", [true]];
        yield 'small quantities that differ' => ["1 'mg' = 1.0005 'mg'", [false]];
        yield 'small quantities that differ, in another unit' => ["0.001 'g' = 1.0005 'mg'", [false]];
        yield 'a string is not a decimal' => ["'1' = 1.0", [false]];

        yield 'times' => ['component[7].value = component[8].value', [false]];
        yield 'a time literal' => ['component[7].value = @T10:00:00', [true]];
        yield 'instants in two timezones' => ['@2020-01-01T00:00:00Z = @2020-01-01T10:00:00+10:00', [true]];
        yield 'instants less than a millisecond apart' => ['@2020-01-01T00:00:00.1234Z = @2020-01-01T00:00:00.1238Z', [false]];

        yield 'quantities inside a component' => ['component[0] = component[1]', [true]];
        yield 'an unequal pair settles a list' => ['component[0].value.combine(code) = component[2].value.combine(category[2])', [false]];
        yield 'an incomparable pair leaves it open' => ['component[0].value.combine(code) = component[2].value.combine(category[0])', []];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('equalities')]
    public function testEqualityComparesValues(string $expression, array $expected): void
    {
        $coding   = ['system' => 'urn:s', 'code' => 'laboratory', 'display' => 'Laboratory'];
        $quantity = static fn (float|int $value, string $unit, array $more = []): array => [
            'code'          => ['text' => 'size'],
            'valueQuantity' => ['value' => $value, 'unit' => $unit, 'system' => 'http://unitsofmeasure.org', 'code' => $unit, ...$more],
        ];

        $this->assertSameOnArrayAndModel($expected, $expression, [
            'resourceType' => 'Observation',
            'status'       => 'final',
            'contained'    => [['resourceType' => 'Patient', 'telecom' => [
                ['system' => 'phone', 'value' => '1'],
                ['system' => 'phone', 'value' => '1'],
            ]]],
            'extension' => [
                ['url' => 'urn:x', 'valueCode' => 'a'],
                ['url' => 'urn:x', 'valueString' => 'a'],
            ],
            'identifier' => [
                ['system' => 'urn:e', 'value' => '12345'],
                ['system' => 'urn:e', 'value' => '12345'],
                ['system' => 'urn:e', 'value' => '999'],
            ],
            'code'     => ['coding' => [array_reverse($coding)]],
            'category' => [
                ['coding' => [$coding]],
                ['coding' => [$coding]],
                ['coding' => [['code' => 'vital-signs'] + $coding]],
                ['coding' => [['system' => 'urn:s', 'code' => 'vital-signs']]],
                ['id' => 'c4', 'coding' => [$coding]],
                ['coding' => [$coding + ['_code' => ['extension' => [['url' => 'urn:x', 'valueString' => 'a']]]]]],
            ],
            'component' => [
                $quantity(1.0, 'cm'),
                $quantity(10, 'mm'),
                $quantity(1, 's'),
                $quantity(1.0, 'cm', ['comparator' => '<']),
                ['code' => ['text' => 'size'], 'valueQuantity' => ['value' => 3, 'unit' => 'tablets']],
                ['code' => ['text' => 'size'], 'valueQuantity' => ['value' => 3, 'unit' => 'tablets']],
                ['code' => ['text' => 'size'], 'valuePeriod' => ['start' => '2020-01-01']],
                ['code' => ['text' => 'at'], 'valueTime' => '10:00:00'],
                ['code' => ['text' => 'at'], 'valueTime' => '11:00:00'],
            ],
        ]);
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function setFunctions(): iterable
    {
        yield 'union of primitives' => ['name.given.union(name.given).count()', [3]];
        yield 'union operator' => ['(name | name).count()', [2]];
        yield 'union within one side' => ['(name | {}).count()', [2]];
        yield 'intersect of primitives' => ['name[0].given.intersect(name[2].given).count()', [2]];
        yield 'intersect of complex values' => ['name[0].intersect(name[2]).count()', [1]];
        yield 'repeat of primitives' => ['name.repeat(given).count()', [3]];
        yield 'repeat keeps an item equal to the input' => ['name[0].repeat($this).count()', [1]];
        yield 'distinct' => ['name.distinct().count()', [2]];
        yield 'distinct keeps the first, in order' => ['name.distinct().given.first()', ['Peter']];
        yield 'isDistinct with a duplicate' => ['name.isDistinct()', [false]];
        yield 'isDistinct without one' => ['name.take(2).isDistinct()', [true]];
        yield 'exclude' => ['name[0].exclude(name[2]).count()', [0]];
        yield 'exclude keeps duplicates of the rest' => ['name.exclude(name[1]).count()', [2]];
        yield 'numbers of different types' => ['(2 | 2.0).count()', [1]];
        yield 'dates of different precision are both kept' => ['(birthDate | @1974).count()', [2]];
        yield 'many items' => ['(contact.name | contact.name).count()', [40]];
        yield 'many items, found again' => ['contact.name.take(40).intersect(contact.name.skip(70)).count()', [10]];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('setFunctions')]
    public function testSetFunctionsCompareValues(string $expression, array $expected): void
    {
        $name     = ['family' => 'Chalmers', 'given' => ['Peter', 'James']];
        $contacts = array_map(static fn (int $n): array => ['name' => ['given' => ['Kim'], 'family' => 'F' . $n]], range(1, 40));

        $this->assertSameOnArrayAndModel($expected, $expression, [
            'resourceType' => 'Patient',
            'name'         => [$name, ['given' => ['Jim']], array_reverse($name)],
            'birthDate'    => '1974-12-25',
            'contact'      => [...$contacts, ...$contacts],
        ]);
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function memberships(): iterable
    {
        yield 'equals, for comparison' => ["'01' = '1'", [false]];
        yield 'in: numeric strings are text' => ["'01' in ('1' | '2')", [false]];
        yield 'contains: numeric strings are text' => ["('1' | '2') contains '1.0'", [false]];
        yield 'in: an exponent is text' => ["'1e1' in ('10')", [false]];
        yield 'in: a string is not a number' => ["'1' in (1 | 2)", [false]];
        yield 'subsetOf: numeric strings are text' => ["('01').subsetOf('1' | '2')", [false]];
        yield 'supersetOf: numeric strings are text' => ["('1' | '2').supersetOf('01')", [false]];
        yield 'in: a string is not a decimal' => ["'1' in (1.0 | 2.0)", [false]];
        yield 'in: another number' => ['1 in (5.0)', [false]];
        yield 'in: an integer and a decimal' => ['2 in (2.0)', [true]];
        yield 'subsetOf: an integer and a decimal' => ['(2).subsetOf(2.0)', [true]];

        yield 'in: a code' => ["code.coding.code in ('8480-6' | '8462-4')", [true]];
        yield 'in: another code' => ["code.coding.code in ('8462-4')", [false]];
        yield 'in: a complex value' => ['code in category', [true]];
        yield 'contains: another complex value' => ['category.skip(1) contains code', [false]];
        yield 'subsetOf: complex values' => ['code.subsetOf(category)', [true]];
        yield 'supersetOf: complex values' => ['code.supersetOf(category)', [false]];
        yield 'in: a date' => ['effective in (@2020-01-02T10:00:00+10:00)', [true]];
        yield 'in: a date of another precision' => ['effective in (@2020-01-02)', [false]];
        yield 'in: a quantity in another unit' => ["10 'mm' in (1 'cm')", [true]];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('memberships')]
    public function testMembershipComparesValues(string $expression, array $expected): void
    {
        $coding = ['system' => 'http://loinc.org', 'code' => '8480-6'];

        $this->assertSameOnArrayAndModel($expected, $expression, [
            'resourceType'      => 'Observation',
            'status'            => 'final',
            'effectiveDateTime' => '2020-01-02T00:00:00Z',
            'code'              => ['coding' => [$coding]],
            'category'          => [
                ['coding' => [array_reverse($coding)]],
                ['coding' => [['code' => '8462-4'] + $coding]],
            ],
        ]);
    }

    /**
     * XML keeps a decimal's text, which JSON decoding does not.
     *
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function decimals(): iterable
    {
        yield 'trailing zero' => ['component[0].value = component[1].value', [true]];
        yield 'trailing zero, inside a complex value' => ['component[0] = component[1]', [true]];
        yield 'exponent' => ['component[2].value.value = component[3].value.value', [true]];
        yield 'exponent and a literal' => ['component[2].value.value = 1000.0', [true]];
        yield 'exponent and a literal, equivalent' => ['component[2].value.value ~ 1000.0', [true]];
        yield 'exponent and a literal, ordered' => ['component[2].value.value > 999.5', [true]];
        yield 'another number' => ['component[0].value.value = component[2].value.value', [false]];
        yield 'in an extension' => ['extension[0] = extension[1]', [true]];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('decimals')]
    public function testDecimalsCompareAsNumbers(string $expression, array $expected): void
    {
        $xml = '<Observation xmlns="http://hl7.org/fhir">';
        foreach (['1.50', '1.5'] as $value) {
            $xml .= '<extension url="urn:x"><valueDecimal value="' . $value . '"/></extension>';
        }
        $xml .= '<status value="final"/><code><text value="x"/></code>';
        foreach (['1.50', '1.5', '1E3', '1000'] as $value) {
            $xml .= '<component><code><text value="x"/></code><valueQuantity><value value="' . $value . '"/></valueQuantity></component>';
        }

        $model = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($xml . '</Observation>');

        self::assertSame($expected, (new FHIRPathService())->evaluate($expression, $model)->toArray());
    }

    /**
     * A choice element stores its decimal as plain text, which need not have a decimal point.
     *
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function choiceDecimals(): iterable
    {
        yield 'a decimal literal' => ['item[0].answer.value = 10.0', [true]];
        yield 'an integer literal' => ['item[0].answer.value = 10', [true]];
        yield 'another number' => ['item[0].answer.value = 11', [false]];
        yield 'in' => ['item[0].answer.value in (10.0)', [true]];
        yield 'distinct' => ['item.take(2).answer.value.distinct().count()', [1]];
        yield 'the type' => ['item[0].answer.value is decimal', [true]];
        yield 'text that looks like a number' => ['item[2].answer.value = 10', [false]];
        yield 'an exponent' => ['item[3].answer.value = 1000', [true]];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('choiceDecimals')]
    public function testDecimalsInAChoiceElementCompareAsNumbers(string $expression, array $expected): void
    {
        $xml = '<QuestionnaireResponse xmlns="http://hl7.org/fhir"><status value="completed"/>';
        foreach (['<valueDecimal value="10"/>', '<valueDecimal value="10.0"/>', '<valueString value="10"/>', '<valueDecimal value="1E3"/>'] as $index => $value) {
            $xml .= '<item><linkId value="' . $index . '"/><answer>' . $value . '</answer></item>';
        }

        $model = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($xml . '</QuestionnaireResponse>');

        self::assertSame($expected, (new FHIRPathService())->evaluate($expression, $model)->toArray());
    }

    /**
     * The generated models of each version describe their choice elements themselves.
     *
     * @return iterable<string, array{FhirVersion, string, string}>
     */
    public static function choiceElementsByVersion(): iterable
    {
        foreach ([FhirVersion::R4, FhirVersion::R4B, FhirVersion::R5] as $version) {
            yield "answer in {$version->name}" => [$version, '{"resourceType": "QuestionnaireResponse", "status": "completed", "item": [{"linkId": "1", "answer": [{"valueDecimal": 10}]}]}', 'item.answer.value'];
            yield "extension in {$version->name}" => [$version, '{"resourceType": "Patient", "extension": [{"url": "urn:x", "valueDecimal": 10}]}', 'extension.value'];
            yield "parameter in {$version->name}" => [$version, '{"resourceType": "Parameters", "parameter": [{"name": "x", "valueDecimal": 10}]}', 'parameter.value'];
        }
    }

    #[DataProvider('choiceElementsByVersion')]
    public function testAWholeNumberDecimalIsADecimalInEveryVersion(FhirVersion $version, string $json, string $path): void
    {
        $model = FHIRSerializationService::createDefault($version)->deserialize($json);

        self::assertSame([true], (new FHIRPathService())->evaluate("{$path} = 10.0 and {$path} is decimal", $model)->toArray());
    }

    public function testObjectsOfDifferentPhpClassesAreNotEqual(): void
    {
        $values = ['x' => [
            new class ('a') {
                public function __construct(public string $value)
                {
                }
            },
            new class ('a') {
                public function __construct(public string $value)
                {
                }
            },
        ]];

        self::assertSame([false], (new FHIRPathService())->evaluate('x[0] = x[1]', $values)->toArray());
    }

    /**
     * A generated extension class holds its value as `valueString` and as the inherited `value`.
     */
    public function testAGeneratedExtensionClassEqualsAPlainExtension(): void
    {
        $url     = 'http://hl7.org/fhir/StructureDefinition/patient-birthPlace';
        $address = static fn (): Address => new Address(city: new StringPrimitive(value: 'Melbourne'));
        $values  = ['x' => [
            new PatBirthPlaceExtension(valueAddress: $address()),
            new Extension(url: $url, value: $address()),
        ]];

        self::assertSame([true], (new FHIRPathService())->evaluate('x[0] = x[1]', $values)->toArray());
    }

    /**
     * An extension-only primitive has no value to compare, so its extensions decide.
     */
    public function testPrimitivesWithoutAValueCompareByTheirExtensions(): void
    {
        $absent = static fn (string $reason): StringPrimitive => new StringPrimitive(extension: [new Extension(url: 'urn:reason', value: new CodePrimitive(value: $reason))]);
        $values = ['x' => [$absent('masked'), $absent('masked'), $absent('unknown')]];
        $equal  = static fn (string $expression): array => (new FHIRPathService())->evaluate($expression, $values)->toArray();

        self::assertSame([true], $equal('x[0] = x[1]'));
        self::assertSame([false], $equal('x[0] = x[2]'));
    }

    /**
     * `.value` of a date primitive is an object without public properties.
     */
    public function testObjectsThatHideTheirContentsAreNotAllEqual(): void
    {
        $patient = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize((string) json_encode([
            'resourceType' => 'Patient',
            'contact'      => [
                ['period' => ['start' => '2001-01-01', 'end' => '2002-02-02']],
                ['period' => ['start' => '2001-01-01']],
            ],
        ]));
        $service = new FHIRPathService();

        self::assertSame([false], $service->evaluate('contact[0].period.start.value = contact[0].period.end.value', $patient)->toArray());
        self::assertSame([true], $service->evaluate('contact[0].period.start.value = contact[1].period.start.value', $patient)->toArray());

        $dates = ['x' => [new \DateTimeImmutable('2001-01-01'), new \DateTimeImmutable('2002-02-02')]];
        self::assertSame([false], $service->evaluate('x[0] = x[1]', $dates)->toArray());
    }

    public function testCyclicObjectsCanBeCompared(): void
    {
        $node = static function(string $name): \stdClass {
            $node       = new \stdClass();
            $node->name = $name;
            $node->self = $node;

            return $node;
        };
        $values = ['x' => [$node('a'), $node('a'), $node('b')]];

        self::assertSame([true], (new FHIRPathService())->evaluate('x[0] = x[1]', $values)->toArray());
        self::assertSame([false], (new FHIRPathService())->evaluate('x[0] = x[2]', $values)->toArray());
        self::assertSame([2], (new FHIRPathService())->evaluate('x.distinct().count()', $values)->toArray());
        self::assertSame([2], (new FHIRPathService())->evaluate('x.repeat(self).count()', $values)->toArray());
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
