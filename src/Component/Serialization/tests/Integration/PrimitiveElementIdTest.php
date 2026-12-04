<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Integration;

use Ardenexal\FHIRTools\Component\Models\R4\Primitive\BooleanPrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\DatePrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\DateTimePrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\StringPrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Resource\PatientResource;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A primitive's `id` travels in its JSON `_x` object, next to its extensions, and must survive a
 * read and a write. An `_x` object with only an `id` is a whole element on its own (#276).
 */
#[CoversClass(FHIRSerializationService::class)]
final class PrimitiveElementIdTest extends TestCase
{
    private const string EXTENSION = '[{"url":"http://example.org/x","valueString":"v"}]';

    private FHIRSerializationService $service;

    protected function setUp(): void
    {
        $this->service = FHIRSerializationService::createDefault(FhirVersion::R4);
    }

    public function testSingleValuedPrimitiveKeepsId(): void
    {
        $patient = $this->read('"birthDate":"2000-01-01","_birthDate":{"id":"b1"}');

        self::assertInstanceOf(DatePrimitive::class, $patient->birthDate);
        self::assertSame('b1', $patient->birthDate->id);
        self::assertSame('2000-01-01', (string) $patient->birthDate->value);
    }

    public function testIdOnlySingleValuedPrimitiveIsKept(): void
    {
        $patient = $this->read('"_birthDate":{"id":"b1"}');

        self::assertInstanceOf(DatePrimitive::class, $patient->birthDate);
        self::assertSame('b1', $patient->birthDate->id);
        self::assertNull($patient->birthDate->value);
    }

    /**
     * `active` is a native bool unless it carries element data, so the id must wrap it (#207).
     */
    public function testScalarPrimitiveIsWrappedToKeepId(): void
    {
        $patient = $this->read('"active":true,"_active":{"id":"a1"}');

        self::assertInstanceOf(BooleanPrimitive::class, $patient->active);
        self::assertSame('a1', $patient->active->id);
        self::assertTrue($patient->active->value);
    }

    public function testChoicePrimitiveKeepsId(): void
    {
        $patient = $this->read('"_deceasedDateTime":{"id":"d1"}');

        self::assertInstanceOf(DateTimePrimitive::class, $patient->deceased);
        self::assertSame('d1', $patient->deceased->id);
    }

    public function testIdIsReadAlongsideExtensions(): void
    {
        $patient = $this->read('"birthDate":"2000-01-01","_birthDate":{"id":"b1","extension":' . self::EXTENSION . '}');

        self::assertInstanceOf(DatePrimitive::class, $patient->birthDate);
        self::assertSame('b1', $patient->birthDate->id);
        self::assertCount(1, $patient->birthDate->extension);
    }

    public function testRepeatingPrimitiveKeepsIdOnItsItem(): void
    {
        $patient = $this->read('"name":[{"given":["a","b"],"_given":[null,{"id":"g2"}]}]');
        $given   = $patient->name[0]->given;

        self::assertCount(2, $given);
        self::assertInstanceOf(StringPrimitive::class, $given[1]);
        self::assertSame('g2', $given[1]->id);
        self::assertSame('b', $given[1]->value);
        self::assertInstanceOf(StringPrimitive::class, $given[0]);
        self::assertNull($given[0]->id);
    }

    public function testIdOnlyRepeatingItemIsKept(): void
    {
        $patient = $this->read('"name":[{"given":["a",null],"_given":[null,{"id":"g2"}]}]');
        $given   = $patient->name[0]->given;

        self::assertCount(2, $given);
        self::assertInstanceOf(StringPrimitive::class, $given[1]);
        self::assertSame('g2', $given[1]->id);
        self::assertNull($given[1]->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function roundTripProvider(): iterable
    {
        yield 'single-valued' => ['"birthDate":"2000-01-01","_birthDate":{"id":"b1"}'];
        yield 'single-valued, id only' => ['"_birthDate":{"id":"b1"}'];
        yield 'single-valued, id and extension' => ['"birthDate":"2000-01-01","_birthDate":{"id":"b1","extension":' . self::EXTENSION . '}'];
        yield 'scalar primitive' => ['"active":true,"_active":{"id":"a1"}'];
        yield 'choice' => ['"deceasedDateTime":"2020","_deceasedDateTime":{"id":"d1"}'];
        yield 'complex-type child' => ['"name":[{"family":"F","_family":{"id":"f1"}}]'];
        yield 'repeating' => ['"name":[{"given":["a","b"],"_given":[null,{"id":"g2"}]}]'];
        yield 'repeating, id only' => ['"name":[{"given":["a",null],"_given":[null,{"id":"g2"}]}]'];
        yield 'repeating, id and extension' => ['"name":[{"given":["a","b"],"_given":[null,{"id":"g2","extension":' . self::EXTENSION . '}]}]'];
        yield 'backbone child' => ['"contact":[{"gender":"male","_gender":{"id":"c1"}}]'];
    }

    #[DataProvider('roundTripProvider')]
    public function testIdSurvivesJsonRoundTrip(string $members): void
    {
        $json = '{"resourceType":"Patient",' . $members . '}';

        $written = $this->service->serializeToJson($this->service->deserialize($json, PatientResource::class));

        self::assertSame(json_decode($json, true), json_decode($written, true));
    }

    /**
     * Stripping extensions keeps the `id` of a primitive that has a value, but drops a primitive
     * left with only an `id`, which would break ele-1.
     */
    public function testWithoutExtensionsIdIsKeptOnlyBesideAValue(): void
    {
        $patient = $this->read(
            '"birthDate":"2000-01-01","_birthDate":{"id":"b1","extension":' . self::EXTENSION . '},'
            . '"_deceasedDateTime":{"id":"d1","extension":' . self::EXTENSION . '},'
            . '"name":[{"given":["a",null],"_given":[{"id":"g1"},{"id":"g2","extension":' . self::EXTENSION . '}]}]',
        );

        $written = json_decode($this->service->serializeToJson($patient, ['fhir_include_extensions' => false]), true);

        self::assertSame([
            'resourceType' => 'Patient',
            'name'         => [['given' => ['a'], '_given' => [['id' => 'g1']]]],
            'birthDate'    => '2000-01-01',
            '_birthDate'   => ['id' => 'b1'],
        ], $written);
    }

    /**
     * The XML writer carries the id as an attribute, so an id-only item is never written as an
     * empty `<given/>`. Reading the attribute back from XML is not supported yet.
     */
    public function testXmlWriterCarriesIdAsAttribute(): void
    {
        $patient = $this->read('"name":[{"given":["a",null],"_given":[null,{"id":"g2"}]}],"birthDate":"2000-01-01","_birthDate":{"id":"b1"}');

        $xml = $this->service->serializeToXml($patient);

        self::assertStringContainsString('<name><given value="a"/><given id="g2"/></name>', $xml);
        self::assertStringContainsString('<birthDate id="b1" value="2000-01-01"/>', $xml);
    }

    private function read(string $members): PatientResource
    {
        $patient = $this->service->deserialize('{"resourceType":"Patient",' . $members . '}', PatientResource::class);
        self::assertInstanceOf(PatientResource::class, $patient);

        return $patient;
    }
}
