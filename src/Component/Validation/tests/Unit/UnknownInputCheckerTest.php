<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Validation\Tests\Unit;

use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Validation\FHIRValidationViolation;
use Ardenexal\FHIRTools\Component\Validation\FHIRValidationServiceBuilder;
use Ardenexal\FHIRTools\Component\Validation\UnknownInputChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Message texts here are copied from the reference outcomes under
 * vendor/fhir/fhir-test-cases/validator/outcomes/java/, so drifting from that wording fails a test
 * instead of silently producing a finding the reference validator cannot be matched against.
 *
 * These read through the serialization service rather than building a model directly: the checker
 * reports what deserialization recorded, and a constructed object carries none of it.
 */
final class UnknownInputCheckerTest extends TestCase
{
    public function testUnknownJsonPropertyIsReportedWithTheReferenceWording(): void
    {
        self::assertSame(
            ["Unrecognized property 'other'"],
            $this->messagesFor('{"resourceType":"List","id":"val1","other":"nothing","status":"current","mode":"changes"}'),
        );
    }

    /**
     * The JSON type discriminator is not unknown input.
     *
     * It is consumed to choose the class and no model declares it, so it reaches the same
     * unknown-property path a typo does. Left there it reports once for every JSON resource ever
     * validated, which is the widest false positive this rule can produce.
     */
    public function testResourceTypeIsNotReportedAsUnknownInput(): void
    {
        self::assertSame([], $this->messagesFor('{"resourceType":"List","status":"current","mode":"changes"}'));
    }

    public function testUndefinedXmlElementNamesTheElementThatCarriedIt(): void
    {
        self::assertSame(
            ["Undefined element 'mode1' at /f:List"],
            $this->messagesFor(
                '<List xmlns="http://hl7.org/fhir"><id value="val1"/><status value="current"/>'
                . '<mode value="changes"/><mode1 value="changes"/></List>',
            ),
        );
    }

    /**
     * An element FHIR removed is undefined in the version that removed it.
     *
     * `Organization.address` is valid R4 and gone in R5, so the same bytes are clean under R4. The
     * document is not malformed; the version decides.
     */
    public function testAnElementRemovedByTheVersionIsUndefined(): void
    {
        $xml = '<Organization xmlns="http://hl7.org/fhir"><id value="org-2"/><name value="Test organization"/>'
            . '<address><use value="home"/><text value="Org address"/></address></Organization>';

        self::assertSame(["Undefined element 'address' at /f:Organization"], $this->messagesFor($xml));
        self::assertSame([], $this->messagesFor($xml, FhirVersion::R4));
    }

    /**
     * A surviving prefix means wrong namespace, which is a different rule from undefined element.
     *
     * `XmlNamespacePrefixResolver` leaves non-FHIR namespaces prefixed so one is never blessed as
     * valid FHIR. The reference validator calls this a namespace error, so reporting an undefined
     * element instead would produce a finding it cannot be matched against.
     */
    public function testAForeignNamespaceIsReportedAsWrongNamespaceNotAsUndefinedElement(): void
    {
        self::assertSame(
            ["Wrong namespace - expected 'http://hl7.org/fhir'"],
            $this->messagesFor(
                '<f:List xmlns:f="http://hl7.org/fhir"><f1:id xmlns:f1="http://hl7.org/fhir1" value="val1"/>'
                . '<f:status value="current"/><f:mode value="changes"/></f:List>',
            ),
        );
    }

    /**
     * A prefix bound to the FHIR namespace is resolved, so the element is found and nothing is said.
     */
    public function testACorrectlyPrefixedElementIsNotReported(): void
    {
        self::assertSame(
            [],
            $this->messagesFor(
                '<f:List xmlns:f="http://hl7.org/fhir"><f:id value="val1"/><f:status value="current"/>'
                . '<f:mode value="changes"/></f:List>',
            ),
        );
    }

    /**
     * Input is reported wherever it was dropped, not only at the top level of a resource.
     *
     * Messages and the elements they name are those the reference validator's own JSON and XML parsers
     * gave for the same documents.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function unknownInputBelowTheResource(): iterable
    {
        $json = static fn (string $content): string => '{"resourceType":"Patient",' . $content . '}';
        $xml  = static fn (string $content): string => '<Patient xmlns="http://hl7.org/fhir">' . $content . '</Patient>';

        yield 'JSON data type' => [$json('"name":[{"famly":"x"}]'), 'name[0]', "Unrecognized property 'famly'"];
        yield 'JSON backbone element' => [$json('"contact":[{"bogus":1}]'), 'contact[0]', "Unrecognized property 'bogus'"];
        yield 'JSON extension' => [$json('"extension":[{"url":"http://example.org/x","valueBogus":1}]'), 'extension[0]', "Unrecognized property 'valueBogus'"];
        // #279: an extension has no modifierExtension
        yield 'JSON modifierExtension on an extension' => [
            $json('"extension":[{"url":"http://example.org/x","valueString":"y","modifierExtension":["x"]}]'),
            'extension[0]',
            "Unrecognized property 'modifierExtension'",
        ];
        yield 'JSON typed complex extension' => [
            $json('"extension":[{"url":"http://hl7.org/fhir/StructureDefinition/patient-animal","bogus":1,"extension":[{"url":"species","valueCodeableConcept":{"text":"dog"}}]}]'),
            'extension[0]',
            "Unrecognized property 'bogus'",
        ];
        yield 'JSON contained resource' => [$json('"contained":[{"resourceType":"Patient","name":[{"bogus":1}]}]'), 'contained[0].name[0]', "Unrecognized property 'bogus'"];
        // The `_x` half of a primitive
        yield 'JSON _x naming nothing' => [$json('"_brithDate":{"id":"a"}'), '', "Unrecognized property '_brithDate'"];
        yield 'JSON _x naming a complex element' => [$json('"_name":[{"id":"a"}]'), '', "Unrecognized property '_name'"];
        yield 'JSON inside _x' => [$json('"birthDate":"2000-01-01","_birthDate":{"bogus":1}'), 'birthDate', "Unrecognized property 'bogus'"];
        yield 'JSON inside a repeating _x' => [$json('"name":[{"given":["a"],"_given":[{"bogus":1}]}]'), 'name[0].given[0]', "Unrecognized property 'bogus'"];
        yield 'JSON inside the _x of a choice' => [$json('"deceasedDateTime":"2000","_deceasedDateTime":{"bogus":1}'), 'deceased', "Unrecognized property 'bogus'"];
        // A bare boolean cannot hold a record, so its owner does.
        yield 'JSON inside the _x of a boolean' => [$json('"active":true,"_active":{"bogus":1}'), '', "Unrecognized property 'bogus'"];

        yield 'XML data type' => [$xml('<name><famly value="x"/></name>'), 'name[0]', "Undefined element 'famly' at /f:Patient/f:name"];
        yield 'XML backbone element' => [$xml('<contact><bogus value="x"/></contact>'), 'contact[0]', "Undefined element 'bogus' at /f:Patient/f:contact"];
        yield 'XML extension' => [$xml('<extension url="http://example.org/x"><bogus value="x"/></extension>'), 'extension[0]', "Undefined element 'bogus' at /f:Patient/f:extension"];
        yield 'XML typed complex extension' => [
            $xml('<extension url="http://hl7.org/fhir/StructureDefinition/patient-animal"><extension url="species"><valueCodeableConcept><text value="dog"/></valueCodeableConcept></extension><bogus value="x"/></extension>'),
            'extension[0]',
            "Undefined element 'bogus' at /f:Patient/f:extension",
        ];
        yield 'XML primitive' => [$xml('<birthDate value="2000-01-01"><bogus value="x"/></birthDate>'), 'birthDate', "Undefined element 'bogus' at /f:Patient/f:birthDate"];
        yield 'XML choice' => [
            $xml('<extension url="http://example.org/x"><valuePeriod><bogus value="x"/></valuePeriod></extension>'),
            'extension[0].value',
            "Undefined element 'bogus' at /f:Patient/f:extension/f:valuePeriod",
        ];
        // A code is also a string in the model classes; the path must name the type that was written.
        yield 'XML choice, narrowest type' => [
            $xml('<extension url="http://example.org/x"><valueCode value="a"><bogus value="x"/></valueCode></extension>'),
            'extension[0].value',
            "Undefined element 'bogus' at /f:Patient/f:extension/f:valueCode",
        ];
        yield 'XML contained resource' => [
            $xml('<contained><Patient><name><bogus value="x"/></name></Patient></contained>'),
            'contained[0].name[0]',
            "Undefined element 'bogus' at Patient/f:name",
        ];
    }

    #[DataProvider('unknownInputBelowTheResource')]
    public function testUnknownInputIsReportedBelowTheResource(string $document, string $path, string $message): void
    {
        foreach ([FhirVersion::R4, FhirVersion::R5] as $version) {
            $resource = FHIRSerializationService::createDefault($version)->deserialize($document);

            self::assertIsObject($resource);

            self::assertSame(
                [[$path, $message]],
                array_map(
                    static fn (FHIRValidationViolation $violation): array => [$violation->path, $violation->message],
                    (new UnknownInputChecker())->check($resource),
                ),
            );
        }
    }

    /**
     * Keys that are consumed without a property of their own, or that only a typed class lacks.
     *
     * @return iterable<string, array{string}>
     */
    public static function inputThatIsKnown(): iterable
    {
        yield 'an id and extension on each kind of primitive' => [
            '{"resourceType":"Patient","id":"a","_id":{"id":"b"},"active":true,"_active":{"id":"c"},"_birthDate":{"extension":[{"url":"http://example.org/x","_url":{"id":"d"},"valueString":"y"}]}}',
        ];
        // patient-mothersMaidenName allows only valueString. The type is wrong, the property is not unknown.
        yield 'a value type the typed extension does not allow' => [
            '{"resourceType":"Patient","extension":[{"url":"http://hl7.org/fhir/StructureDefinition/patient-mothersMaidenName","valueInteger":1}]}',
        ];
        yield 'XML extensions inside a primitive' => [
            '<Patient xmlns="http://hl7.org/fhir"><birthDate id="a" value="2000-01-01"><!-- c --><extension url="http://example.org/x"><valueCoding><system value="http://example.org/s"/><code value="c"/></valueCoding></extension></birthDate></Patient>',
        ];
    }

    #[DataProvider('inputThatIsKnown')]
    public function testKnownInputIsNotReported(string $document): void
    {
        self::assertSame([], $this->messagesFor($document, FhirVersion::R4));
    }

    /**
     * An element that holds only unknown input is not empty, so it gets one finding and not `ele-1` too.
     */
    #[DataProvider('elementsHoldingOnlyUnknownInput')]
    public function testAnElementHoldingOnlyUnknownInputIsNotAlsoReportedAsEmpty(string $document, string $message): void
    {
        $patient = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($document);

        self::assertSame([$message], $this->messages(FHIRValidationServiceBuilder::create()->build()->validate($patient)->errors()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function elementsHoldingOnlyUnknownInput(): iterable
    {
        yield 'data type' => ['{"resourceType":"Patient","name":[{"bogus":1}]}', "Unrecognized property 'bogus'"];
        yield 'primitive' => ['{"resourceType":"Patient","_birthDate":{"id":"a","bogus":1}}', "Unrecognized property 'bogus'"];
        yield 'XML data type' => [
            '<Patient xmlns="http://hl7.org/fhir"><name><bogus value="x"/></name></Patient>',
            "Undefined element 'bogus' at /f:Patient/f:name",
        ];
    }

    /**
     * Findings belong to the document they were read from, not to whatever was read last.
     *
     * Records are keyed on the model object rather than accumulated in a shared bucket, so a
     * document read after one carrying unknown input must come back clean. A shared bucket would
     * pass every test above and still report the previous document's findings against this one.
     */
    public function testFindingsDoNotLeakFromOneDocumentToTheNext(): void
    {
        $serialization = FHIRSerializationService::createDefault(FhirVersion::R5);
        $checker       = new UnknownInputChecker();

        $dirty = $serialization->deserialize('{"resourceType":"List","other":"nothing","status":"current","mode":"changes"}');
        $clean = $serialization->deserialize('{"resourceType":"List","status":"current","mode":"changes"}');

        self::assertSame(["Unrecognized property 'other'"], $this->messages($checker->check($dirty)));
        self::assertSame([], $this->messages($checker->check($clean)));
    }

    /**
     * A document that cannot be read leaves nothing behind for the next one.
     *
     * The conformance corpus throws on several cases every run, so this is the ordinary path rather
     * than an edge case.
     */
    public function testAThrowingDocumentDoesNotContaminateTheNextRead(): void
    {
        $serialization = FHIRSerializationService::createDefault(FhirVersion::R5);

        try {
            $serialization->deserialize('{"resourceType":"List","other":"nothing","status":');
        } catch (\Throwable) {
            // The point is what the next read sees, not how this one failed.
        }

        self::assertSame([], $this->messagesFor('{"resourceType":"List","status":"current","mode":"changes"}'));
    }

    /**
     * @param string      $document the raw FHIR document to read
     * @param FhirVersion $version  the version to read it as, which decides what is defined
     *
     * @return list<string> the checker's messages, in the order it reported them
     */
    private function messagesFor(string $document, FhirVersion $version = FhirVersion::R5): array
    {
        $resource = FHIRSerializationService::createDefault($version)->deserialize($document);

        self::assertIsObject($resource);

        return $this->messages((new UnknownInputChecker())->check($resource));
    }

    /**
     * @param list<FHIRValidationViolation> $violations the checker's output
     *
     * @return list<string> just the messages, which is what pairs against the reference outcomes
     */
    private function messages(array $violations): array
    {
        return array_map(static fn (FHIRValidationViolation $v): string => $v->message, $violations);
    }
}
