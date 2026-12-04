<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Integration;

use Ardenexal\FHIRTools\Component\Models\R4\Primitive\BooleanPrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\DatePrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\DateTimePrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\StringPrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Resource\PatientResource;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\IntegerPrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Resource\TestScript\TestScriptMetadataCapability;
use Ardenexal\FHIRTools\Component\Models\R4\Resource\TestScriptResource;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRMetadataExtractor;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRSerializedTypeResolver;
use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRConformanceViolationException;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Common\AbstractFHIRNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIRResourceJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIRComplexTypeJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIRBackboneElementJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRResourceXmlNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRComplexTypeXmlNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRBackboneElementXmlNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRPrimitiveTypeXmlNormalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Serializer;

/**
 * A primitive's `id` travels in its JSON `_x` object next to its extensions, and in XML as an `id`
 * attribute; it must survive a read and a write in both. An element with only an `id` is a whole
 * element on its own (#276).
 */
#[CoversClass(FHIRSerializationService::class)]
#[CoversClass(AbstractFHIRNormalizer::class)]
#[CoversClass(FHIRResourceJsonNormalizer::class)]
#[CoversClass(FHIRComplexTypeJsonNormalizer::class)]
#[CoversClass(FHIRBackboneElementJsonNormalizer::class)]
#[CoversClass(FHIRResourceXmlNormalizer::class)]
#[CoversClass(FHIRComplexTypeXmlNormalizer::class)]
#[CoversClass(FHIRBackboneElementXmlNormalizer::class)]
#[CoversClass(FHIRPrimitiveTypeXmlNormalizer::class)]
#[CoversClass(FhirVersion::class)]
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
     * empty `<given/>`.
     */
    public function testXmlWriterCarriesIdAsAttribute(): void
    {
        $patient = $this->read('"name":[{"given":["a",null],"_given":[null,{"id":"g2"}]}],"birthDate":"2000-01-01","_birthDate":{"id":"b1"}');

        $xml = $this->service->serializeToXml($patient);

        self::assertStringContainsString('<name><given value="a"/><given id="g2"/></name>', $xml);
        self::assertStringContainsString('<birthDate id="b1" value="2000-01-01"/>', $xml);
    }

    /**
     * Each XML input reads to the JSON members shown, and writes back to the same XML.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function xmlProvider(): iterable
    {
        yield 'single-valued' => ['<birthDate id="b1" value="2000-01-01"/>', '"birthDate":"2000-01-01","_birthDate":{"id":"b1"}'];
        yield 'single-valued, id only' => ['<birthDate id="b1"/>', '"_birthDate":{"id":"b1"}'];
        yield 'scalar primitive' => ['<active id="a1" value="true"/>', '"active":true,"_active":{"id":"a1"}'];
        yield 'scalar primitive, id only' => ['<active id="a1"/>', '"_active":{"id":"a1"}'];
        yield 'scalar choice' => ['<deceasedBoolean id="d1" value="true"/>', '"deceasedBoolean":true,"_deceasedBoolean":{"id":"d1"}'];
        yield 'integer choice' => ['<multipleBirthInteger id="m1" value="2"/>', '"multipleBirthInteger":2,"_multipleBirthInteger":{"id":"m1"}'];
        yield 'choice, id only' => ['<deceasedDateTime id="d1"/>', '"_deceasedDateTime":{"id":"d1"}'];
        yield 'repeating' => ['<name><given value="a"/><given id="g2" value="b"/></name>', '"name":[{"given":["a","b"],"_given":[null,{"id":"g2"}]}]'];
        yield 'repeating, id only' => ['<name><given value="a"/><given id="g2"/></name>', '"name":[{"given":["a",null],"_given":[null,{"id":"g2"}]}]'];
        yield 'complex-type child, id only' => ['<name><family id="f1"/></name>', '"name":[{"_family":{"id":"f1"}}]'];
    }

    #[DataProvider('xmlProvider')]
    public function testXmlReadsAndWritesId(string $elements, string $jsonMembers): void
    {
        $xml     = '<Patient xmlns="http://hl7.org/fhir">' . $elements . '</Patient>';
        $patient = $this->service->deserialize($xml, PatientResource::class);
        self::assertInstanceOf(PatientResource::class, $patient);

        self::assertSame(
            json_decode('{"resourceType":"Patient",' . $jsonMembers . '}', true),
            json_decode($this->service->serializeToJson($patient), true),
        );
        self::assertStringContainsString($xml, $this->service->serializeToXml($patient));
    }

    /**
     * A repeating boolean/integer/decimal, such as `origin`, holds native scalars; an item with an
     * `id` or extension becomes its wrapper, in JSON and in XML.
     */
    public function testRepeatingScalarPrimitiveKeepsIdAndExtensions(): void
    {
        $json = '{"resourceType":"TestScript","url":"u","name":"n","status":"draft","metadata":{"capability":[{'
            . '"required":true,"validated":false,"origin":[1,2,null],'
            . '"_origin":[null,{"id":"o2"},{"extension":' . self::EXTENSION . '}],"capabilities":"c"}]}}';

        $script = $this->service->deserialize($json, TestScriptResource::class);
        self::assertInstanceOf(TestScriptResource::class, $script);
        self::assertSame(json_decode($json, true), json_decode($this->service->serializeToJson($script), true));

        $xml = $this->service->serializeToXml($script);
        self::assertStringContainsString('<origin value="1"/><origin id="o2" value="2"/><origin><extension url="http://example.org/x">', $xml);

        $fromXml = $this->service->deserialize($xml, TestScriptResource::class);
        self::assertSame(json_decode($json, true), json_decode($this->service->serializeToJson($fromXml), true));
    }

    /**
     * The backbone XML normalizer reads a repeating scalar the same way as the complex-type one.
     * The default service hands backbones to the complex-type normalizer, so this calls it directly.
     */
    public function testBackboneXmlNormalizerReadsRepeatingScalarIds(): void
    {
        $backbone   = new FHIRBackboneElementXmlNormalizer(new FHIRMetadataExtractor(), new FHIRSerializedTypeResolver());
        $serializer = new Serializer([
            $backbone,
            new FHIRPrimitiveTypeXmlNormalizer(new FHIRMetadataExtractor()),
        ], [new XmlEncoder()]);
        $data = (new XmlEncoder())->decode(
            '<capability><required value="true"/><validated value="false"/>'
            . '<origin value="1"/><origin id="o2" value="2"/><capabilities value="c"/></capability>',
            'xml',
        );

        $capability = $serializer->denormalize($data, TestScriptMetadataCapability::class, 'xml');

        self::assertInstanceOf(TestScriptMetadataCapability::class, $capability);
        self::assertSame(1, $capability->origin[0]);
        self::assertInstanceOf(IntegerPrimitive::class, $capability->origin[1]);
        self::assertSame('o2', $capability->origin[1]->id);
        self::assertSame(2, $capability->origin[1]->value);

        // A single occurrence decodes as a map, not a list; it used to abort with a TypeError.
        $single = $serializer->denormalize(
            (new XmlEncoder())->decode('<capability><origin id="o2" value="2"/></capability>', 'xml'),
            TestScriptMetadataCapability::class,
            'xml',
        );
        self::assertInstanceOf(TestScriptMetadataCapability::class, $single);
        self::assertCount(1, $single->origin);
        self::assertInstanceOf(IntegerPrimitive::class, $single->origin[0]);
        self::assertSame('o2', $single->origin[0]->id);
    }

    /**
     * With extensions excluded, an XML repeating item left with nothing to write is dropped, not
     * written as an empty element.
     */
    public function testXmlWithoutExtensionsDropsItemsLeftEmpty(): void
    {
        $patient = $this->read('"name":[{"given":["a",null],"_given":[null,{"extension":' . self::EXTENSION . '}]}]');

        $xml = $this->service->serializeToXml($patient, ['fhir_include_extensions' => false]);

        self::assertStringContainsString('<name><given value="a"/></name>', $xml);
    }

    /**
     * An `id` in `_x` is read as an element's `id` is elsewhere: a number or boolean as text, and an
     * object or array refused.
     */
    public function testNonStringIdIsCastToText(): void
    {
        $patient = $this->read('"birthDate":"2000-01-01","_birthDate":{"id":5}');

        self::assertInstanceOf(DatePrimitive::class, $patient->birthDate);
        self::assertSame('5', $patient->birthDate->id);
    }

    public function testObjectIdIsRefused(): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage('The property id must be a simple value, not an Object (at string)');

        $this->read('"name":[{"given":["a"],"_given":[{"id":{"x":1}}]}]');
    }

    /**
     * An `id` must not change how a malformed boolean/integer is read: it is stored leniently and
     * left for validation, as without the `id` (#262, #270), instead of aborting the document.
     */
    public function testMalformedScalarWithIdIsReadLeniently(): void
    {
        $patient = $this->service->deserialize(
            '<Patient xmlns="http://hl7.org/fhir"><active id="a1" value="TRUE"/><multipleBirthInteger id="m1" value="abc"/></Patient>',
            PatientResource::class,
        );
        self::assertInstanceOf(PatientResource::class, $patient);
        self::assertInstanceOf(BooleanPrimitive::class, $patient->active);
        self::assertFalse($patient->active->value);
        self::assertSame(
            ['resourceType' => 'Patient', 'active' => false, '_active' => ['id' => 'a1'], 'multipleBirthInteger' => 0, '_multipleBirthInteger' => ['id' => 'm1']],
            json_decode($this->service->serializeToJson($patient), true),
        );

        $script = $this->service->deserialize(
            '{"resourceType":"TestScript","url":"u","name":"n","status":"draft","metadata":{"capability":[{'
            . '"required":true,"validated":false,"origin":["abc",2],"_origin":[{"id":"o1"},null],"capabilities":"c"}]}}',
            TestScriptResource::class,
        );
        self::assertInstanceOf(TestScriptResource::class, $script);
        self::assertStringContainsString('"origin":[0,2],"_origin":[{"id":"o1"},null]', $this->service->serializeToJson($script));
    }

    private function read(string $members): PatientResource
    {
        $patient = $this->service->deserialize('{"resourceType":"Patient",' . $members . '}', PatientResource::class);
        self::assertInstanceOf(PatientResource::class, $patient);

        return $patient;
    }
}
