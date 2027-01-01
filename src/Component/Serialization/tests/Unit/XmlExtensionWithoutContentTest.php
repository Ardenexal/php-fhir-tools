<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Unit;

use Ardenexal\FHIRTools\Component\Models\R4\DataType\Extension;
use Ardenexal\FHIRTools\Component\Models\R4\Resource\PatientResource;
use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRConformanceViolationException;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Tests\Utilities\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An XML extension with nothing in it reads as an empty Extension, and one holding only text is refused.
 *
 * XmlEncoder decodes both to a PHP string. That string used to reach the model's extension list, and
 * validating the model failed with a PHP `TypeError`.
 */
final class XmlExtensionWithoutContentTest extends TestCase
{
    /**
     * Each place that reads an extension list its own way.
     *
     * @return array<string, array{string, string}> template and the path the refusal names
     */
    private static function places(): array
    {
        return [
            'resource'                   => ['%s', 'Patient.extension'],
            'data type'                  => ['<name>%s</name>', 'HumanName.extension'],
            'backbone element'           => ['<contact>%s</contact>', 'Patient.contact.extension'],
            'date'                       => ['<birthDate value="2000-01-01">%s</birthDate>', 'date.extension'],
            'boolean'                    => ['<active value="true">%s</active>', 'boolean.extension'],
            'nested extension'           => ['<extension url="http://example.org/x">%s</extension>', 'Extension.extension'],
            'typed complex extension'    => ['<extension url="http://hl7.org/fhir/StructureDefinition/patient-animal">%s</extension>', 'Extension.extension'],
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function extensionsHoldingOnlyText(): iterable
    {
        foreach (self::places() as $place => [$template, $path]) {
            yield $place => [sprintf($template, '<extension>note</extension>'), $path];
            yield "{$place}, repeated" => [sprintf($template, '<extension/><extension>note</extension>'), $path];
        }

        yield 'modifierExtension' => ['<modifierExtension>note</modifierExtension>', 'Patient.modifierExtension'];
    }

    #[DataProvider('extensionsHoldingOnlyText')]
    public function testAnExtensionHoldingOnlyTextIsRefused(string $content, string $path): void
    {
        $this->expectException(FHIRConformanceViolationException::class);
        $this->expectExceptionMessage(sprintf("Text should not be present ('note') (at %s)", $path));

        self::readPatient($content);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function emptyExtensions(): iterable
    {
        yield 'self-closing' => ['<extension/>', 1];
        yield 'whitespace' => ["<extension>\n</extension>", 1];
        yield 'comment' => ['<extension><!-- c --></extension>', 1];
        yield 'repeated' => ['<extension/><extension/>', 2];
    }

    #[DataProvider('emptyExtensions')]
    public function testAnEmptyExtensionIsKeptAsAnEmptyExtension(string $content, int $count): void
    {
        $extensions = self::readPatient($content)->extension;

        self::assertCount($count, $extensions);
        self::assertContainsOnlyInstancesOf(Extension::class, $extensions);
    }

    private static function readPatient(string $content): PatientResource
    {
        $patient = FHIRSerializationService::createDefault(FhirVersion::R4)
            ->deserialize('<Patient xmlns="http://hl7.org/fhir">' . $content . '</Patient>');

        self::assertInstanceOf(PatientResource::class, $patient);

        return $patient;
    }
}
