<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Unit;

use Ardenexal\FHIRTools\Component\Models\R4\Resource\ParametersResource;
use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRConformanceViolationException;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Tests\Utilities\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A JSON object or array where FHIR JSON requires a primitive is refused, not read (#230).
 *
 * The reader used to take the value of a one-key object as the primitive, so `{"text": "x"}` became
 * `"x"` with nothing recorded for validation to report. The reference validator reports "The property
 * … must be a simple value, not an Object", and the reader already refuses the other JSON shape
 * errors the same way.
 */
final class JsonObjectInPrimitiveTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function misshapenPrimitives(): iterable
    {
        // The issue's case: a choice variant resolved to a primitive wrapper class.
        yield 'valueString object' => [
            '{"resourceType":"Parameters","parameter":[{"name":"n","valueString":{"text":"x"}}]}',
            'The property valueString must be a simple value, not an Object (at Parameters.parameter)',
        ];
        // `value` is the one key the reader recognised, but it is still an object in FHIR JSON.
        yield 'valueString object with a value key' => [
            '{"resourceType":"Parameters","parameter":[{"name":"n","valueString":{"value":"x"}}]}',
            'The property valueString must be a simple value, not an Object (at Parameters.parameter)',
        ];
        yield 'valueString array' => [
            '{"resourceType":"Parameters","parameter":[{"name":"n","valueString":["x"]}]}',
            'The property valueString must be a simple value, not an Array (at Parameters.parameter)',
        ];
        // A choice variant generated as a bare PHP `bool`; this used to surface as a type error.
        yield 'valueBoolean object' => [
            '{"resourceType":"Parameters","parameter":[{"name":"n","valueBoolean":{"a":true}}]}',
            'The property valueBoolean must be a simple value, not an Object (at Parameters.parameter)',
        ];
        // A single-valued primitive property on a resource.
        yield 'resource code' => [
            '{"resourceType":"Patient","gender":{"text":"male"}}',
            'The property gender must be a simple value, not an Object (at Patient)',
        ];
        // A single-valued bare `bool` property on a resource.
        yield 'resource boolean' => [
            '{"resourceType":"Patient","active":{"a":true}}',
            'The property active must be a simple value, not an Object (at Patient)',
        ];
        // One item of a repeating primitive on a complex type.
        yield 'repeating string item' => [
            '{"resourceType":"Patient","name":[{"given":[{"a":"b"}]}]}',
            'The property given must be a simple value, not an Object (at HumanName)',
        ];
        // A decimal choice variant, generated as a bare `string` holding the lexical form.
        yield 'valueDecimal object' => [
            '{"resourceType":"Parameters","parameter":[{"name":"n","valueDecimal":{"a":1.5}}]}',
            'The property valueDecimal must be a simple value, not an Object (at Parameters.parameter)',
        ];
        // An extension's value, read through the extension path rather than a property.
        yield 'extension valueString object' => [
            '{"resourceType":"Patient","extension":[{"url":"http://example.org/x","valueString":{"a":"b"}}]}',
            'The property valueString must be a simple value, not an Object (at Extension)',
        ];
        // A single-valued primitive property on a backbone element.
        yield 'backbone element string' => [
            '{"resourceType":"Parameters","parameter":[{"name":{"text":"n"}}]}',
            'The property name must be a simple value, not an Object (at Parameters.parameter)',
        ];
    }

    #[DataProvider('misshapenPrimitives')]
    public function testAJsonObjectOrArrayInAPrimitiveIsRefused(string $json, string $message): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage($message);

        FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
    }

    /**
     * The guard must not catch the shapes FHIR JSON does allow on a primitive: a bare value, a `null`
     * placeholder aligning a repeating primitive with its `_x` array, and an extension-only `_x`.
     */
    public function testWellFormedPrimitivesStillRead(): void
    {
        $service = FHIRSerializationService::createDefault(FhirVersion::R4);
        $json    = '{"resourceType":"Parameters","parameter":[{"name":"n","valueString":"x"},{"name":"m","valueBoolean":true}]}';

        $parameters = $service->deserialize($json);

        self::assertInstanceOf(ParametersResource::class, $parameters);
        self::assertJsonStringEqualsJsonString($json, $service->serializeToJson($parameters));

        // An extension-only `_valueString` sibling, with no value, is still legal.
        $extensionOnly = '{"resourceType":"Parameters","parameter":[{"name":"n","_valueString":{"extension":[{"url":"http://example.org/x","valueString":"y"}]}}]}';
        self::assertJsonStringEqualsJsonString($extensionOnly, $service->serializeToJson($service->deserialize($extensionOnly)));

        $patient = '{"resourceType":"Patient","name":[{"given":[null,"b"],"_given":[{"extension":[{"url":"http://example.org/x","valueString":"y"}]},null]}]}';
        self::assertJsonStringEqualsJsonString($patient, $service->serializeToJson($service->deserialize($patient)));
    }
}
