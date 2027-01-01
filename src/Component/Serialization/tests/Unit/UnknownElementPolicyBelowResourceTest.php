<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Unit;

use Ardenexal\FHIRTools\Component\Metadata\UnknownInputRecorder;
use Ardenexal\FHIRTools\Component\CdaModels\ClinicalClass\ClinicalDocument;
use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationContext;
use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRSerializationException;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Tests\Utilities\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The unknown-element policy applies to data types, backbone elements, extensions and primitives.
 *
 * It used to apply only to the properties of a resource.
 */
final class UnknownElementPolicyBelowResourceTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function documentsWithUnknownInput(): iterable
    {
        yield 'JSON data type' => ['{"resourceType":"Patient","name":[{"bogus":1}]}'];
        yield 'JSON backbone element' => ['{"resourceType":"Patient","contact":[{"bogus":1}]}'];
        yield 'JSON extension' => ['{"resourceType":"Patient","extension":[{"url":"http://example.org/x","bogus":1}]}'];
        yield 'JSON primitive' => ['{"resourceType":"Patient","_birthDate":{"bogus":1}}'];
        yield 'XML data type' => ['<Patient xmlns="http://hl7.org/fhir"><name><bogus value="1"/></name></Patient>'];
        yield 'XML backbone element' => ['<Patient xmlns="http://hl7.org/fhir"><contact><bogus value="1"/></contact></Patient>'];
        yield 'XML primitive' => ['<Patient xmlns="http://hl7.org/fhir"><birthDate value="2000"><bogus value="1"/></birthDate></Patient>'];
    }

    #[DataProvider('documentsWithUnknownInput')]
    public function testTheErrorPolicyRejectsUnknownInput(string $document): void
    {
        $this->expectException(FHIRSerializationException::class);
        $this->expectExceptionMessage('bogus');

        FHIRSerializationService::createDefault(FhirVersion::R4)
            ->deserialize($document, null, ['fhir_unknown_element_policy' => FHIRSerializationContext::UNKNOWN_POLICY_ERROR]);
    }

    /** `value` inside `_birthDate` is unknown input, and must not replace the date itself. */
    public function testThePreservePolicyKeepsThePrimitivesOwnValue(): void
    {
        $service = FHIRSerializationService::createDefault(FhirVersion::R4);
        $patient = $service->deserialize(
            '{"resourceType":"Patient","birthDate":"2000-01-01","_birthDate":{"value":1}}',
            null,
            ['fhir_unknown_element_policy' => FHIRSerializationContext::UNKNOWN_POLICY_PRESERVE],
        );

        self::assertJsonStringEqualsJsonString('{"resourceType":"Patient","birthDate":"2000-01-01"}', $service->serializeToJson($patient));
    }

    /** A CDA class still skips what it does not declare, whatever the policy. */
    public function testCdaIsLeftOut(): void
    {
        $document = FHIRSerializationService::createWithIG(version: FhirVersion::R5)->deserializeFromXml(
            '<ClinicalDocument xmlns="urn:hl7-org:v3"><id root="1.2.3"/><bogus/></ClinicalDocument>',
            ClinicalDocument::class,
            ['fhir_unknown_element_policy' => FHIRSerializationContext::UNKNOWN_POLICY_ERROR],
        );

        self::assertSame([], UnknownInputRecorder::forObject($document));
    }
}
