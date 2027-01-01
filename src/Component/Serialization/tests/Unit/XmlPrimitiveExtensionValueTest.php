<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Tests\Unit;

use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Tests\Utilities\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An extension on a primitive keeps its value when read from XML.
 *
 * The primitive's reader took the `@` off every attribute below it, not only its own. A boolean,
 * integer or decimal is read from `@value`, so inside such an extension it came back as `0`, as an
 * empty value, or not at all.
 */
final class XmlPrimitiveExtensionValueTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function extensions(): iterable
    {
        yield 'integer' => ['<extension url="http://example.org/x"><valueInteger value="3"/></extension>'];
        yield 'decimal' => ['<extension url="http://example.org/x"><valueDecimal value="3.10"/></extension>'];
        yield 'boolean' => ['<extension url="http://example.org/x"><valueBoolean value="true"/></extension>'];
        yield 'string' => ['<extension url="http://example.org/x"><valueString value="y"/></extension>'];
        yield 'coding' => ['<extension url="http://example.org/x"><valueCoding><system value="http://example.org/s"/><code value="c"/></valueCoding></extension>'];
        yield 'nested' => ['<extension url="http://example.org/x"><extension url="a"><valueInteger value="3"/></extension></extension>'];
        // A typed extension class, which refused the document
        yield 'typed boolean' => ['<extension url="http://hl7.org/fhir/StructureDefinition/elementdefinition-type-must-support"><valueBoolean value="true"/></extension>'];
    }

    #[DataProvider('extensions')]
    public function testTheValueSurvivesARoundTrip(string $extension): void
    {
        $service = FHIRSerializationService::createDefault(FhirVersion::R4);
        $xml     = '<Patient xmlns="http://hl7.org/fhir"><active value="true">' . $extension . '</active>'
            . '<birthDate id="a" value="2000-01-01">' . $extension . '</birthDate></Patient>';

        self::assertXmlStringEqualsXmlString($xml, $service->serializeToXml($service->deserialize($xml)));
    }
}
