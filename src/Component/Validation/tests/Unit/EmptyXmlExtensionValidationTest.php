<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Validation\Tests\Unit;

use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Validation\FHIRValidationServiceBuilder;
use Ardenexal\FHIRTools\Component\Validation\FHIRValidationViolation;
use Ardenexal\FHIRTools\Tests\Utilities\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Validating a document with an empty XML extension reports it, rather than failing with a `TypeError`.
 */
final class EmptyXmlExtensionValidationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function emptyExtensions(): iterable
    {
        yield 'resource' => ['<extension/>', 'extension[0]'];
        yield 'second of two' => ['<extension url="http://example.org/x"><valueString value="y"/></extension><extension/>', 'extension[1]'];
        yield 'data type' => ['<name><extension/></name>', 'name[0].extension[0]'];
        yield 'backbone element' => ['<contact><extension/></contact>', 'contact[0].extension[0]'];
        yield 'date' => ['<birthDate value="2000-01-01"><extension/></birthDate>', 'birthDate.extension[0]'];
        yield 'nested extension' => ['<extension url="http://example.org/x"><extension/></extension>', 'extension[0].extension[0]'];
        yield 'typed complex extension' => [
            '<extension url="http://hl7.org/fhir/StructureDefinition/patient-animal"><extension/></extension>',
            'extension[0].extension[0]',
        ];
    }

    #[DataProvider('emptyExtensions')]
    public function testAnEmptyExtensionIsReportedWhereItStands(string $content, string $path): void
    {
        $patient = FHIRSerializationService::createDefault(FhirVersion::R4)
            ->deserialize('<Patient xmlns="http://hl7.org/fhir">' . $content . '</Patient>');

        $paths = array_map(
            static fn (FHIRValidationViolation $violation): string => $violation->path,
            FHIRValidationServiceBuilder::create()->build()->validate($patient)->errors(),
        );

        self::assertContains($path, $paths);
    }
}
