<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Unit;

use Ardenexal\FHIRTools\Component\Metadata\MalformedPrimitive;
use Ardenexal\FHIRTools\Component\Metadata\MalformedPrimitiveRecorder;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `boolean` and `integer` text the model cannot hold is recorded, and the coerced value is unchanged.
 *
 * Shapes are from `R5.primitive-bad`, `R5.group-choice-bad3` and `R4.Observation-ex-pain.xml`.
 *
 * @author Ardenexal
 */
final class MalformedScalarRecordingTest extends TestCase
{
    protected function setUp(): void
    {
        MalformedPrimitiveRecorder::reset();
    }

    protected function tearDown(): void
    {
        MalformedPrimitiveRecorder::reset();
    }

    public function testXmlBooleanTextOtherThanTrueOrFalseIsRecordedOnTheChoiceProperty(): void
    {
        $parameter = $this->xmlParameter('<valueBoolean value="TRUE"/>');

        self::assertEquals(
            [new MalformedPrimitive('value', MalformedPrimitive::KIND_BOOLEAN, 'TRUE')],
            MalformedPrimitiveRecorder::forObject($parameter),
        );
        // Recording changes nothing about the value the reader writes.
        self::assertFalse($parameter->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedIntegers(): iterable
    {
        yield 'beyond 32 bits' => ['34534536346345345345'];
        yield 'not a number'   => ['$0'];
        yield 'exponent'       => ['1e4'];
        yield 'leading zero'   => ['007'];
        yield 'one past max'   => ['2147483648'];
    }

    #[DataProvider('malformedIntegers')]
    public function testXmlIntegerTextThatIsNotA32BitIntegerIsRecorded(string $lexeme): void
    {
        $parameter = $this->xmlParameter('<valueInteger value="' . $lexeme . '"/>');

        self::assertEquals(
            [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, $lexeme)],
            MalformedPrimitiveRecorder::forObject($parameter),
        );
    }

    public function testWellFormedBooleansAndIntegersAreNotRecorded(): void
    {
        foreach (['<valueBoolean value="true"/>', '<valueBoolean value="false"/>', '<valueInteger value="0"/>', '<valueInteger value="-2147483648"/>', '<valueInteger value="+12"/>'] as $element) {
            self::assertSame([], MalformedPrimitiveRecorder::forObject($this->xmlParameter($element)), $element);
        }
    }

    /** `<valueInteger><extension …/></valueInteger>` is legal: the extension stands in for the value. */
    public function testExtensionOnlyElementIsNotRecorded(): void
    {
        $parameter = $this->xmlParameter(
            '<valueInteger><extension url="http://hl7.org/fhir/StructureDefinition/data-absent-reason"><valueCode value="unknown"/></extension></valueInteger>',
        );

        self::assertSame([], MalformedPrimitiveRecorder::forObject($parameter));
    }

    public function testXmlElementWithNeitherValueNorExtensionIsRecorded(): void
    {
        $observation = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '<Observation xmlns="http://hl7.org/fhir"><status value="final"/><code><text value="x"/></code>'
            . '<valueInteger><value value="0"/></valueInteger></Observation>',
        );

        self::assertIsObject($observation);
        self::assertEquals(
            [new MalformedPrimitive('value', MalformedPrimitive::KIND_NO_VALUE, null)],
            MalformedPrimitiveRecorder::forObject($observation),
        );
    }

    /**
     * A bare `<valueInteger/>` decodes to an empty string rather than an array, and is an element with
     * nothing in it; an explicit `value=""` is text, and judged as text.
     */
    public function testBareEmptyElementIsRecordedAsHavingNoValue(): void
    {
        self::assertEquals(
            [new MalformedPrimitive('value', MalformedPrimitive::KIND_NO_VALUE, null)],
            MalformedPrimitiveRecorder::forObject($this->xmlParameter('<valueInteger/>')),
        );
        self::assertEquals(
            [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '')],
            MalformedPrimitiveRecorder::forObject($this->xmlParameter('<valueInteger value=""/>')),
        );
    }

    /** A non-choice boolean property goes through a different branch of the reader. */
    public function testXmlBooleanOnAPlainPropertyIsRecorded(): void
    {
        $patient = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '<Patient xmlns="http://hl7.org/fhir"><active value="yes"/></Patient>',
        );

        self::assertIsObject($patient);
        self::assertEquals(
            [new MalformedPrimitive('active', MalformedPrimitive::KIND_BOOLEAN, 'yes')],
            MalformedPrimitiveRecorder::forObject($patient),
        );
    }

    /** JSON types its own booleans, so a number where one belongs is recorded as JSON text. */
    public function testJsonBooleanWrittenAsANumberIsRecorded(): void
    {
        $parameters = FHIRSerializationService::createDefault(FhirVersion::R5)->deserialize(
            '{"resourceType":"Parameters","parameter":[{"name":"b","valueBoolean":1},{"name":"c","valueBoolean":true}]}',
        );

        self::assertIsObject($parameters);
        self::assertEquals(
            [new MalformedPrimitive('value', MalformedPrimitive::KIND_BOOLEAN, '1')],
            MalformedPrimitiveRecorder::forObject($parameters->parameter[0]),
        );
        self::assertSame([], MalformedPrimitiveRecorder::forObject($parameters->parameter[1]));
    }

    /**
     * A choice tells its scalar variants apart by PHP type, so a JSON `valueBoolean` that is not a
     * boolean is still stored as a `bool`, as the XML reader stores one, and is written back as a
     * `valueBoolean`. Held as decoded, `"abc"` would read as the decimal variant and `1` as the
     * integer variant (#231).
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function malformedJsonBooleans(): iterable
    {
        yield 'string'        => ['"abc"', '"abc"', false];
        yield 'quoted true'   => ['"true"', '"true"', true];
        yield 'number'        => ['1', '1', true];
    }

    #[DataProvider('malformedJsonBooleans')]
    public function testMalformedJsonBooleanStaysTheBooleanVariant(string $json, string $recorded, bool $stored): void
    {
        $service    = FHIRSerializationService::createDefault(FhirVersion::R4);
        $parameters = $service->deserialize(
            '{"resourceType":"Parameters","parameter":[{"name":"b","valueBoolean":' . $json . '}]}',
        );

        self::assertIsObject($parameters);
        self::assertEquals(
            [new MalformedPrimitive('value', MalformedPrimitive::KIND_BOOLEAN, $recorded)],
            MalformedPrimitiveRecorder::forObject($parameters->parameter[0]),
        );
        self::assertSame($stored, $parameters->parameter[0]->value);
        self::assertSame(
            '{"resourceType":"Parameters","parameter":[{"name":"b","valueBoolean":' . ($stored ? 'true' : 'false') . '}]}',
            $service->serializeToJson($parameters),
        );
    }

    /**
     * The same holds for a choice directly on a resource and on a data type. Each is read by its own
     * normalizer, not the backbone-element one that `Parameters.parameter` goes through.
     */
    public function testMalformedJsonBooleanOnAResourceOrDataTypeChoiceIsABoolean(): void
    {
        $patient = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Patient","deceasedBoolean":"abc","extension":[{"url":"http://example.org/x","valueBoolean":1}]}',
        );

        self::assertIsObject($patient);
        self::assertFalse($patient->deceased);
        self::assertTrue($patient->extension[0]->value);
    }

    /**
     * A JSON `valueInteger` that is not a JSON integer is recorded and stored as an `int`, as the XML
     * reader stores one, so it stays the integer variant and is written back as `valueInteger`. Held
     * as decoded, `"abc"` and `"5"` read as the decimal variant and `true` as the boolean one (#262).
     *
     * A string or boolean is recorded as not a JSON number, as the reference validator reports it, and
     * its text is recorded as well when it is not an integer either. A JSON number only has its text
     * judged, by the rule XML text gets.
     *
     * @return iterable<string, array{string, list<MalformedPrimitive>, int}>
     */
    public static function malformedJsonIntegers(): iterable
    {
        $notANumber = static fn (string $json): MalformedPrimitive => new MalformedPrimitive('value', MalformedPrimitive::KIND_NOT_JSON_NUMBER, $json);

        yield 'string'         => ['"abc"', [$notANumber('"abc"'), new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, 'abc')], 0];
        yield 'numeric string' => ['"5"', [$notANumber('"5"')], 5];
        yield 'boolean'        => ['true', [$notANumber('true'), new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, 'true')], 1];
        yield 'fraction'       => ['1.5', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '1.5')], 1];
        yield 'zero fraction'  => ['1.0', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '1.0')], 1];
        yield 'exponent'       => ['1e2', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '100.0')], 100];
        yield 'beyond 32 bits' => ['2147483648', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '2147483648')], 2147483648];
        // `(int)` would wrap these around; they saturate as the XML reader's do
        yield 'beyond 64 bits'          => ['1e20', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '1.0e+20')], PHP_INT_MAX];
        yield 'beyond 64 bits negative' => ['-1e19', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '-1.0e+19')], PHP_INT_MIN];
    }

    /**
     * @param list<MalformedPrimitive> $recorded
     */
    #[DataProvider('malformedJsonIntegers')]
    public function testMalformedJsonIntegerIsRecordedAndStaysTheIntegerVariant(string $json, array $recorded, int $stored): void
    {
        $service    = FHIRSerializationService::createDefault(FhirVersion::R4);
        $parameters = $service->deserialize(
            '{"resourceType":"Parameters","parameter":[{"name":"i","valueInteger":' . $json . '}]}',
        );

        self::assertIsObject($parameters);
        self::assertEquals($recorded, MalformedPrimitiveRecorder::forObject($parameters->parameter[0]));
        self::assertSame($stored, $parameters->parameter[0]->value);
        self::assertSame(
            '{"resourceType":"Parameters","parameter":[{"name":"i","valueInteger":' . $stored . '}]}',
            $service->serializeToJson($parameters),
        );
    }

    public function testWellFormedJsonIntegersAreNotRecorded(): void
    {
        $parameters = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Parameters","parameter":[{"name":"a","valueInteger":0},{"name":"b","valueInteger":-2147483648},'
                . '{"name":"c","valueInteger":2147483647}]}',
        );

        self::assertIsObject($parameters);
        foreach ($parameters->parameter as $parameter) {
            self::assertSame([], MalformedPrimitiveRecorder::forObject($parameter));
        }
    }

    /**
     * A choice directly on a resource and on a data type is read by its own normalizer, not the
     * backbone-element one that `Parameters.parameter` goes through.
     */
    public function testMalformedJsonIntegerOnAResourceOrDataTypeChoiceIsAnInteger(): void
    {
        $patient = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Patient","multipleBirthInteger":"2","extension":[{"url":"http://example.org/x","valueInteger":"abc"}]}',
        );

        self::assertIsObject($patient);
        self::assertSame(2, $patient->multipleBirth);
        self::assertSame(0, $patient->extension[0]->value);
    }

    /**
     * A JSON `valuePositiveInt` or `valueUnsignedInt` is held in its primitive wrapper, not as an `int`,
     * but its value is read the way a `valueInteger` is (#271). Held as decoded, `"abc"` and `true`
     * fail the whole document, `"5"` passes without a finding, and `1e20` wraps around on the cast.
     *
     * @return iterable<string, array{string, string, list<MalformedPrimitive>, int}>
     */
    public static function malformedJsonWrappedIntegers(): iterable
    {
        $notANumber = static fn (string $json): MalformedPrimitive => new MalformedPrimitive('value', MalformedPrimitive::KIND_NOT_JSON_NUMBER, $json);

        foreach (['valuePositiveInt', 'valueUnsignedInt'] as $key) {
            yield $key . ' string'         => [$key, '"abc"', [$notANumber('"abc"'), new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, 'abc')], 0];
            yield $key . ' numeric string' => [$key, '"5"', [$notANumber('"5"')], 5];
            yield $key . ' boolean'        => [$key, 'true', [$notANumber('true'), new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, 'true')], 1];
            yield $key . ' fraction'       => [$key, '1.5', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '1.5')], 1];
            yield $key . ' zero fraction'  => [$key, '1.0', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '1.0')], 1];
            yield $key . ' beyond 64 bits' => [$key, '1e20', [new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, '1.0e+20')], PHP_INT_MAX];
        }
    }

    /**
     * @param list<MalformedPrimitive> $recorded
     */
    #[DataProvider('malformedJsonWrappedIntegers')]
    public function testMalformedJsonPositiveOrUnsignedIntIsRecordedAndStaysInItsWrapper(string $key, string $json, array $recorded, int $stored): void
    {
        $service    = FHIRSerializationService::createDefault(FhirVersion::R4);
        $parameters = $service->deserialize(
            '{"resourceType":"Parameters","parameter":[{"name":"i","' . $key . '":' . $json . '}]}',
        );

        self::assertIsObject($parameters);
        self::assertEquals($recorded, MalformedPrimitiveRecorder::forObject($parameters->parameter[0]));
        self::assertSame($stored, $parameters->parameter[0]->value->value);
        self::assertSame(
            '{"resourceType":"Parameters","parameter":[{"name":"i","' . $key . '":' . $stored . '}]}',
            $service->serializeToJson($parameters),
        );
    }

    public function testWellFormedJsonPositiveAndUnsignedIntsAreNotRecorded(): void
    {
        $parameters = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Parameters","parameter":[{"name":"a","valuePositiveInt":1},{"name":"b","valueUnsignedInt":0},'
                . '{"name":"c","valuePositiveInt":2147483647}]}',
        );

        self::assertIsObject($parameters);
        foreach ($parameters->parameter as $parameter) {
            self::assertSame([], MalformedPrimitiveRecorder::forObject($parameter));
        }
    }

    /** A resource's own choice is read by the resource normalizer, not the backbone-element one. */
    public function testMalformedJsonPositiveIntOnAResourceChoiceIsRecorded(): void
    {
        $evaluation = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"ImmunizationEvaluation","status":"completed","doseNumberPositiveInt":"2"}',
        );

        self::assertIsObject($evaluation);
        self::assertSame(2, $evaluation->doseNumber->value);
        self::assertEquals(
            [new MalformedPrimitive('doseNumber', MalformedPrimitive::KIND_NOT_JSON_NUMBER, '"2"')],
            MalformedPrimitiveRecorder::forObject($evaluation),
        );
    }

    /** A data type's choice is read by the complex-type normalizer, not the backbone-element one. */
    public function testMalformedJsonUnsignedIntOnADataTypeChoiceIsRecorded(): void
    {
        $patient = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Patient","extension":[{"url":"http://example.org/x","valueUnsignedInt":"abc"}]}',
        );

        self::assertIsObject($patient);
        self::assertSame(0, $patient->extension[0]->value->value);
        self::assertEquals(
            [
                new MalformedPrimitive('value', MalformedPrimitive::KIND_NOT_JSON_NUMBER, '"abc"'),
                new MalformedPrimitive('value', MalformedPrimitive::KIND_INTEGER, 'abc'),
            ],
            MalformedPrimitiveRecorder::forObject($patient->extension[0]),
        );
    }

    private function xmlParameter(string $valueElement): object
    {
        $parameters = FHIRSerializationService::createDefault(FhirVersion::R5)->deserialize(
            '<Parameters xmlns="http://hl7.org/fhir"><parameter><name value="p"/>' . $valueElement . '</parameter></Parameters>',
        );

        self::assertIsObject($parameters);

        return $parameters->parameter[0];
    }
}
