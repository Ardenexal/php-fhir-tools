<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Unit;

use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRConformanceViolationException;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Tests\Utilities\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A bare JSON value where FHIR JSON requires an array is refused with a shape error (#263).
 *
 * A repeating element is always a JSON array, even with one item. `"given": "b"` used to reach the
 * model as a string and fail with an opaque "Cannot assign string to property … of type array". The
 * reference validator reports "The property … must be a JSON Array, not a Primitive property", and
 * the reader already refuses an object in the same place with the matching "not an Object" wording.
 */
final class JsonBareValueInRepeatingElementTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bareValuesInRepeatingElements(): iterable
    {
        // The issue's case: a repeating primitive on a complex type.
        yield 'complex type repeating string' => [
            '{"resourceType":"Patient","name":[{"given":"b"}]}',
            'The property given must be a JSON Array, not a Primitive property (at HumanName)',
        ];
        // The reference validator's own case (R4.cs-meta-profile-base).
        yield 'meta profile' => [
            '{"resourceType":"Patient","meta":{"profile":"http://example.org/StructureDefinition/p"}}',
            'The property profile must be a JSON Array, not a Primitive property (at Meta)',
        ];
        // Numbers and booleans are primitives in JSON too.
        yield 'complex type repeating number' => [
            '{"resourceType":"Patient","name":[{"given":1}]}',
            'The property given must be a JSON Array, not a Primitive property (at HumanName)',
        ];
        yield 'resource repeating code' => [
            '{"resourceType":"AllergyIntolerance","patient":{"reference":"Patient/1"},"category":"food"}',
            'The property category must be a JSON Array, not a Primitive property (at AllergyIntolerance)',
        ];
        yield 'backbone element repeating code' => [
            '{"resourceType":"Location","hoursOfOperation":[{"daysOfWeek":"mon"}]}',
            'The property daysOfWeek must be a JSON Array, not a Primitive property (at Location.hoursOfOperation)',
        ];
        // A scalar where a repeating complex element belongs.
        yield 'resource repeating complex' => [
            '{"resourceType":"Patient","identifier":"x"}',
            'The property identifier must be a JSON Array, not a Primitive property (at Patient)',
        ];
        yield 'complex type repeating complex' => [
            '{"resourceType":"Patient","maritalStatus":{"coding":"x"}}',
            'The property coding must be a JSON Array, not a Primitive property (at CodeableConcept)',
        ];
        yield 'backbone element repeating complex' => [
            '{"resourceType":"Patient","contact":[{"telecom":true}]}',
            'The property telecom must be a JSON Array, not a Primitive property (at Patient.contact)',
        ];
        yield 'resource extension' => [
            '{"resourceType":"Patient","extension":"x"}',
            'The property extension must be a JSON Array, not a Primitive property (at Patient)',
        ];
    }

    #[DataProvider('bareValuesInRepeatingElements')]
    public function testABareValueInARepeatingElementIsRefused(string $json, string $message): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage($message);

        FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
    }

    /**
     * An object where an array belongs is refused with the "not an Object" wording at every level.
     *
     * Backbone elements and complex types used to fail with "no supporting normalizer found", and an
     * object in `extension` was read as a list of its field values: `{"url": "u", "valueString": "y"}`
     * came back out as `["u", "y"]`.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function objectsInRepeatingElements(): iterable
    {
        yield 'backbone element repeating complex' => [
            '{"resourceType":"Patient","contact":[{"telecom":{"value":"x"}}]}',
            'The property telecom must be a JSON Array, not an Object (at Patient.contact)',
        ];
        yield 'resource extension' => [
            '{"resourceType":"Patient","extension":{"url":"http://example.org/x","valueString":"y"}}',
            'The property extension must be a JSON Array, not an Object (at Patient)',
        ];
        yield 'complex type extension' => [
            '{"resourceType":"Patient","name":[{"extension":{"url":"http://example.org/x","valueString":"y"}}]}',
            'The property extension must be a JSON Array, not an Object (at HumanName)',
        ];
        // A typed complex extension reads its sub-extensions before the property loop, so that read
        // needs its own guard (#269). Each value of this object is a string or a plain object.
        yield 'typed complex extension sub-extensions' => [
            '{"resourceType":"Patient","extension":[{"url":"http://hl7.org/fhir/StructureDefinition/patient-animal",'
                . '"extension":{"url":"species","valueCodeableConcept":{"text":"Dog"}}}]}',
            'The property extension must be a JSON Array, not an Object (at Extension)',
        ];
        // Each value of this object is a valid sub-extension, so without the guard the typed
        // extension builds and nothing reports the object.
        yield 'typed complex extension keyed sub-extensions' => [
            '{"resourceType":"Patient","extension":[{"url":"http://hl7.org/fhir/StructureDefinition/patient-animal",'
                . '"extension":{"species":{"url":"species","valueCodeableConcept":{"text":"Dog"}}}}]}',
            'The property extension must be a JSON Array, not an Object (at Extension)',
        ];
    }

    #[DataProvider('objectsInRepeatingElements')]
    public function testAnObjectInARepeatingElementIsRefused(string $json, string $message): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage($message);

        FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
    }

    /**
     * A `null` for the whole repeating element is refused with the "not a Null" wording (#268).
     *
     * It used to reach the model's `array` property and fail with "Cannot assign null to property …
     * of type array". A `null` *item* inside a primitive array stays legal; see
     * {@see testANullItemInARepeatingPrimitiveIsKept()}.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function nullsForRepeatingElements(): iterable
    {
        // The issue's case.
        yield 'complex type repeating primitive' => [
            '{"resourceType":"Patient","name":[{"given":null}]}',
            'The property given must be a JSON Array, not a Null (at HumanName)',
        ];
        yield 'resource repeating code' => [
            '{"resourceType":"AllergyIntolerance","patient":{"reference":"Patient/1"},"category":null}',
            'The property category must be a JSON Array, not a Null (at AllergyIntolerance)',
        ];
        yield 'backbone element repeating code' => [
            '{"resourceType":"Location","hoursOfOperation":[{"daysOfWeek":null}]}',
            'The property daysOfWeek must be a JSON Array, not a Null (at Location.hoursOfOperation)',
        ];
        yield 'resource repeating complex' => [
            '{"resourceType":"Patient","identifier":null}',
            'The property identifier must be a JSON Array, not a Null (at Patient)',
        ];
        yield 'complex type repeating complex' => [
            '{"resourceType":"Patient","maritalStatus":{"coding":null}}',
            'The property coding must be a JSON Array, not a Null (at CodeableConcept)',
        ];
        yield 'backbone element repeating complex' => [
            '{"resourceType":"Patient","contact":[{"telecom":null}]}',
            'The property telecom must be a JSON Array, not a Null (at Patient.contact)',
        ];
        yield 'resource extension' => [
            '{"resourceType":"Patient","extension":null}',
            'The property extension must be a JSON Array, not a Null (at Patient)',
        ];
        yield 'complex type extension' => [
            '{"resourceType":"Patient","name":[{"extension":null}]}',
            'The property extension must be a JSON Array, not a Null (at HumanName)',
        ];
        yield 'backbone element modifierExtension' => [
            '{"resourceType":"Patient","contact":[{"modifierExtension":null}]}',
            'The property modifierExtension must be a JSON Array, not a Null (at Patient.contact)',
        ];
        // A typed extension class reads its own `extension` through the same guard.
        yield 'typed extension extension' => [
            '{"resourceType":"Patient","extension":[{"url":"http://hl7.org/fhir/StructureDefinition/patient-mothersMaidenName","extension":null}]}',
            'The property extension must be a JSON Array, not a Null (at Extension)',
        ];
        // The `_given` sibling does not make a whole-element null legal.
        yield 'null beside its extension array' => [
            '{"resourceType":"Patient","name":[{"given":null,"_given":[{"id":"a"}]}]}',
            'The property given must be a JSON Array, not a Null (at HumanName)',
        ];
    }

    #[DataProvider('nullsForRepeatingElements')]
    public function testANullForARepeatingElementIsRefused(string $json, string $message): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage($message);

        FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
    }

    /**
     * The guard does not depend on the FHIR version.
     */
    public function testANullForARepeatingElementIsRefusedInR5(): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage('The property identifier must be a JSON Array, not a Null (at Patient)');

        FHIRSerializationService::createDefault(FhirVersion::R5)->deserialize('{"resourceType":"Patient","identifier":null}');
    }

    /**
     * A `null` item inside a repeating primitive lines it up with its `_x` array, and still reads.
     */
    public function testANullItemInARepeatingPrimitiveIsKept(): void
    {
        $json = '{"resourceType":"Patient","name":[{"given":["a",null],"_given":[null,{"extension":[{"url":"http://example.org/x","valueString":"y"}]}]}]}';

        $service = FHIRSerializationService::createDefault(FhirVersion::R4);

        self::assertJsonStringEqualsJsonString($json, $service->serializeToJson($service->deserialize($json)));
    }
}
