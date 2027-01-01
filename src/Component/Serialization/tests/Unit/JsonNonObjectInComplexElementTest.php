<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Unit;

use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRConformanceViolationException;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Tests\Utilities\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Anything but a JSON object where a complex element belongs is refused with a shape error (#279).
 *
 * `"extension": ["x"]` used to put the string on the model, and validating that model failed with a
 * PHP `TypeError`. Elsewhere the same mistake failed with an opaque "no supporting normalizer found",
 * or loaded with nothing for validation to report.
 */
final class JsonNonObjectInComplexElementTest extends TestCase
{
    private const string ANIMAL = 'http://hl7.org/fhir/StructureDefinition/patient-animal';

    private const string MAIDEN_NAME = 'http://hl7.org/fhir/StructureDefinition/patient-mothersMaidenName';

    /**
     * Every kind of bad item, in every place that reads a list of complex elements its own way.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function nonObjectItems(): iterable
    {
        $items = [
            'string'  => ['"x"', 'a Primitive property'],
            'number'  => ['1', 'a Primitive property'],
            'boolean' => ['true', 'a Primitive property'],
            'null'    => ['null', 'a Null'],
            'array'   => ['[{"url":"http://example.org/x","valueString":"y"}]', 'an Array'],
        ];

        $places = [
            'resource extension'               => ['{"resourceType":"Patient","extension":[%s]}', 'extension', 'Patient'],
            'resource modifierExtension'       => ['{"resourceType":"Patient","modifierExtension":[%s]}', 'modifierExtension', 'Patient'],
            'data type extension'              => ['{"resourceType":"Patient","name":[{"extension":[%s]}]}', 'extension', 'HumanName'],
            'backbone extension'               => ['{"resourceType":"Patient","contact":[{"extension":[%s]}]}', 'extension', 'Patient.contact'],
            'backbone modifierExtension'       => ['{"resourceType":"Patient","contact":[{"modifierExtension":[%s]}]}', 'modifierExtension', 'Patient.contact'],
            'nested extension'                 => ['{"resourceType":"Patient","extension":[{"url":"http://example.org/x","extension":[%s]}]}', 'extension', 'Extension'],
            'typed extension'                  => ['{"resourceType":"Patient","extension":[{"url":"' . self::MAIDEN_NAME . '","extension":[%s]}]}', 'extension', 'Extension'],
            'typed complex extension'          => ['{"resourceType":"Patient","extension":[{"url":"' . self::ANIMAL . '","extension":[%s]}]}', 'extension', 'Extension'],
            'primitive extension'              => ['{"resourceType":"Patient","_birthDate":{"extension":[%s]}}', 'extension', 'date'],
            'repeating primitive extension'    => ['{"resourceType":"Patient","name":[{"_given":[{"extension":[%s]}]}]}', 'extension', 'string'],
            'choice primitive extension'       => ['{"resourceType":"Patient","_deceasedDateTime":{"extension":[%s]}}', 'extension', 'dateTime'],
            'boolean extension'                => ['{"resourceType":"Patient","active":true,"_active":{"extension":[%s]}}', 'extension', 'boolean'],
            'resource repeating complex'       => ['{"resourceType":"Patient","identifier":[%s]}', 'identifier', 'Patient'],
            'data type repeating complex'      => ['{"resourceType":"Patient","maritalStatus":{"coding":[%s]}}', 'coding', 'CodeableConcept'],
            'backbone repeating complex'       => ['{"resourceType":"Patient","contact":[{"telecom":[%s]}]}', 'telecom', 'Patient.contact'],
            'repeating backbone'               => ['{"resourceType":"Patient","contact":[%s]}', 'contact', 'Patient'],
            'contained resource'               => ['{"resourceType":"Patient","contained":[%s]}', 'contained', 'Patient'],
        ];

        foreach ($places as $place => [$template, $element, $owner]) {
            foreach ($items as $kind => [$item, $found]) {
                yield "{$place}, {$kind}" => [
                    sprintf($template, $item),
                    sprintf('The property %1$s must be an Object, not %2$s (at %3$s.%1$s[0])', $element, $found, $owner),
                ];
            }
        }

        yield 'the message gives the position of the item' => [
            '{"resourceType":"Patient","extension":[{"url":"http://example.org/x","valueString":"y"},"x"]}',
            'The property extension must be an Object, not a Primitive property (at Patient.extension[1])',
        ];
    }

    #[DataProvider('nonObjectItems')]
    public function testANonObjectItemInARepeatingComplexElementIsRefused(string $json, string $message): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage($message);

        FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nonObjectsInSingleComplexElements(): iterable
    {
        yield 'resource, string' => [
            '{"resourceType":"Patient","maritalStatus":"x"}',
            'The property maritalStatus must be an Object, not a Primitive property (at Patient.maritalStatus)',
        ];
        yield 'resource, null' => [
            '{"resourceType":"Patient","maritalStatus":null}',
            'The property maritalStatus must be an Object, not a Null (at Patient.maritalStatus)',
        ];
        // A 0..1 element written as an array, with one item and with two.
        yield 'resource, array of one' => [
            '{"resourceType":"Patient","maritalStatus":[{"text":"a"}]}',
            'The property maritalStatus must be an Object, not an Array (at Patient.maritalStatus)',
        ];
        yield 'resource, array of two' => [
            '{"resourceType":"Patient","maritalStatus":[{"text":"a"},{"text":"b"}]}',
            'The property maritalStatus must be an Object, not an Array (at Patient.maritalStatus)',
        ];
        yield 'data type, null' => [
            '{"resourceType":"Patient","name":[{"period":null}]}',
            'The property period must be an Object, not a Null (at HumanName.period)',
        ];
        yield 'backbone, number' => [
            '{"resourceType":"Patient","contact":[{"name":1}]}',
            'The property name must be an Object, not a Primitive property (at Patient.contact.name)',
        ];
        yield 'bundled resource' => [
            '{"resourceType":"Bundle","type":"collection","entry":[{"resource":"x"}]}',
            'The property resource must be an Object, not a Primitive property (at Bundle.entry.resource)',
        ];
        // A complex choice variant, on a data type and on a resource.
        yield 'extension value' => [
            '{"resourceType":"Patient","extension":[{"url":"http://example.org/x","valuePeriod":"2000"}]}',
            'The property valuePeriod must be an Object, not a Primitive property (at Extension.valuePeriod)',
        ];
        yield 'resource choice' => [
            '{"resourceType":"Observation","status":"final","code":{"text":"c"},"valueQuantity":[{"value":1}]}',
            'The property valueQuantity must be an Object, not an Array (at Observation.valueQuantity)',
        ];
    }

    #[DataProvider('nonObjectsInSingleComplexElements')]
    public function testANonObjectInASingleComplexElementIsRefused(string $json, string $message): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage($message);

        FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
    }

    /**
     * A primitive's `extension` is checked like any other, wherever its `_x` object is read.
     *
     * An object there was read as a list of its values, so `{"url": "u", "valueString": "y"}` came
     * back out as `["u", "y"]`. Any other value was dropped without an error.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function primitiveExtensionsThatAreNotArrays(): iterable
    {
        $values = [
            'object' => ['{"url":"http://example.org/x","valueString":"y"}', 'an Object'],
            'string' => ['"x"', 'a Primitive property'],
            'null'   => ['null', 'a Null'],
        ];

        $places = [
            'single'    => ['{"resourceType":"Patient","birthDate":"2000-01-01","_birthDate":{"extension":%s}}', 'date'],
            'repeating' => ['{"resourceType":"Patient","name":[{"given":["a"],"_given":[{"extension":%s}]}]}', 'string'],
            'choice'    => ['{"resourceType":"Patient","deceasedDateTime":"2000-01-01","_deceasedDateTime":{"extension":%s}}', 'dateTime'],
            'boolean'   => ['{"resourceType":"Patient","active":true,"_active":{"extension":%s}}', 'boolean'],
        ];

        foreach ($places as $place => [$template, $owner]) {
            foreach ($values as $kind => [$value, $found]) {
                yield "{$place}, {$kind}" => [
                    sprintf($template, $value),
                    sprintf('The property extension must be a JSON Array, not %s (at %s)', $found, $owner),
                ];
            }
        }
    }

    #[DataProvider('primitiveExtensionsThatAreNotArrays')]
    public function testAPrimitiveExtensionThatIsNotAnArrayIsRefused(string $json, string $message): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage($message);

        FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
    }

    #[DataProvider('laterVersions')]
    public function testTheGuardDoesNotDependOnTheVersion(FhirVersion $version): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage('The property extension must be an Object, not a Primitive property (at Patient.extension[0])');

        FHIRSerializationService::createDefault($version)->deserialize('{"resourceType":"Patient","extension":["x"]}');
    }

    /**
     * @return iterable<string, array{FhirVersion}>
     */
    public static function laterVersions(): iterable
    {
        yield 'R4B' => [FhirVersion::R4B];
        yield 'R5' => [FhirVersion::R5];
    }

    /**
     * An incomplete typed complex extension hands its sub-extensions back to the generic read already
     * built, so the guard must let model objects through.
     */
    public function testAnIncompleteTypedComplexExtensionStillLoads(): void
    {
        $json    = '{"resourceType":"Patient","extension":[{"url":"' . self::ANIMAL . '","extension":[{"url":"breed","valueCodeableConcept":{"text":"Poodle"}}]}]}';
        $service = FHIRSerializationService::createDefault(FhirVersion::R4);

        self::assertJsonStringEqualsJsonString($json, $service->serializeToJson($service->deserialize($json)));
    }
}
