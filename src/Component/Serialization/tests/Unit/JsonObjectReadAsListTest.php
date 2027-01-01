<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Unit;

use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRConformanceViolationException;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\Json\FHIRJsonEncoder;
use Ardenexal\FHIRTools\Tests\Utilities\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * `{}` and `{"0": …}` are JSON objects, though PHP decodes both to a list (#279).
 */
final class JsonObjectReadAsListTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function objectsInsteadOfArrays(): iterable
    {
        yield 'extension, empty' => ['"extension":{}', 'The property extension must be a JSON Array, not an Object (at Patient)'];
        yield 'extension, first key "0"' => [
            '"extension":{"0":{"url":"http://example.org/x","valueString":"y"}}',
            'The property extension must be a JSON Array, not an Object (at Patient)',
        ];
        yield 'first key "0", escaped' => [
            '"extension": { "\u0030" : {"url":"http://example.org/x","valueString":"y"}}',
            'The property extension must be a JSON Array, not an Object (at Patient)',
        ];
        yield 'empty with whitespace' => ["\"extension\": {\n }", 'The property extension must be a JSON Array, not an Object (at Patient)'];
        yield 'complex' => ['"name":{}', 'The property name must be a JSON Array, not an Object (at Patient)'];
        yield 'backbone' => ['"contact":{}', 'The property contact must be a JSON Array, not an Object (at Patient)'];
        yield 'contained' => ['"contained":{}', 'The property contained must be a JSON Array, not an Object (at Patient)'];
        yield 'inside a data type' => ['"name":[{"given":{}}]', 'The property given must be a JSON Array, not an Object (at HumanName)'];
        yield 'inside a backbone element' => ['"contact":[{"telecom":{}}]', 'The property telecom must be a JSON Array, not an Object (at Patient.contact)'];
        yield 'primitive extension' => ['"_birthDate":{"extension":{}}', 'The property extension must be a JSON Array, not an Object (at date)'];
        // Already refused, but called an array.
        yield 'simple value' => ['"birthDate":{}', 'The property birthDate must be a simple value, not an Object (at Patient)'];
    }

    #[DataProvider('objectsInsteadOfArrays')]
    public function testAnObjectInsteadOfAnArrayIsRefused(string $content, string $message): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage($message);

        FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize('{"resourceType":"Patient",' . $content . '}');
    }

    /**
     * An empty object where an object belongs still loads, and the marker never reaches the output.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function objectsWhereAnObjectBelongs(): iterable
    {
        // The writer leaves out an element with nothing in it.
        yield 'single complex' => ['"maritalStatus":{}', ''];
        yield 'complex item' => ['"name":[{}]', ''];
        yield 'backbone item' => ['"contact":[{}]', ''];
        yield 'primitive element data' => ['"birthDate":"2000-01-01","_birthDate":{}', ',"birthDate":"2000-01-01"'];
        yield 'braces in a string' => ['"name":[{"text":"{} {\"0\":1}"}]', ',"name":[{"text":"{} {\"0\":1}"}]'];
        // With no resourceType to choose a class by, a contained resource stays a raw array.
        yield 'contained, unresolved' => ['"contained":[{"id":"a","text":{}}]', ',"contained":[{"id":"a","text":[]}]'];
    }

    #[DataProvider('objectsWhereAnObjectBelongs')]
    public function testAnEmptyObjectWhereAnObjectBelongsStillLoads(string $content, string $expected): void
    {
        $service = FHIRSerializationService::createDefault(FhirVersion::R4);
        $output  = $service->serializeToJson($service->deserialize('{"resourceType":"Patient",' . $content . '}'));

        self::assertEquals(
            json_decode('{"resourceType":"Patient"' . $expected . '}', true),
            json_decode($output, true),
        );
    }

    /** A numeric key failed with a PHP error about `str_starts_with()`. */
    public function testANumericKeyIsReadAsAProperty(): void
    {
        $service = FHIRSerializationService::createDefault(FhirVersion::R4);

        foreach (['{"resourceType":"Patient","1":"x"}', '{"resourceType":"Patient","maritalStatus":{"1":"x"}}'] as $json) {
            self::assertStringNotContainsString('"x"', $service->serializeToJson($service->deserialize($json)));
        }
    }

    /**
     * Only an object that decodes to a list is marked. Everything else decodes as Symfony decodes it.
     */
    public function testTheEncoderMarksOnlyObjectsThatDecodeToAList(): void
    {
        $encoder = new FHIRJsonEncoder();
        $marker  = [FHIRJsonEncoder::OBJECT_MARKER => true];

        self::assertSame(
            ['a' => $marker, 'b' => [], 'c' => ['x', ...$marker], 'd' => [['e' => $marker]], 'f' => ['1' => 'x'], 'g' => 1.5],
            $encoder->decode('{"a":{},"b":[],"c":{"0":"x"},"d":[{"e":{}}],"f":{"1":"x"},"g":1.5}', 'json'),
        );

        $plain = '{"a":[],"b":[{"c":1}],"d":"e","f":null}';
        self::assertSame((new JsonEncoder())->decode($plain, 'json'), $encoder->decode($plain, 'json'));

        self::assertSame(['a' => [], 'd' => [['e' => []]]], FHIRJsonEncoder::withoutMarkers(['a' => $marker, 'd' => [['e' => $marker]]]));
    }
}
