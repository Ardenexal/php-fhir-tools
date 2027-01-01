<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Validation\Tests\Integration;

use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Validation\FHIRValidationServiceBuilder;
use Ardenexal\FHIRTools\Component\Validation\FHIRValidationViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * obs-7: a component that repeats Observation.code must not be there beside Observation.value.
 *
 * Its expression intersects the two codings, so it can only fail when equal codings in two places of a
 * model count as the same item.
 */
final class ObservationComponentCodeInvariantTest extends TestCase
{
    /**
     * @return iterable<string, array{FhirVersion}>
     */
    public static function versions(): iterable
    {
        yield 'R4' => [FhirVersion::R4];
        yield 'R4B' => [FhirVersion::R4B];
        yield 'R5' => [FhirVersion::R5];
    }

    #[DataProvider('versions')]
    public function testAComponentThatRepeatsTheObservationCodeIsReported(FhirVersion $version): void
    {
        self::assertSame(['obs-7'], $this->errorsFor($version, '8480-6', '8480-6'));
    }

    #[DataProvider('versions')]
    public function testAComponentWithACodeOfItsOwnIsAccepted(FhirVersion $version): void
    {
        self::assertSame([], $this->errorsFor($version, '85354-9', '8480-6'));
    }

    /**
     * @return list<string|null> the invariant key of each error
     */
    private function errorsFor(FhirVersion $version, string $code, string $componentCode): array
    {
        $concept  = static fn (string $loinc): array => ['coding' => [['system' => 'http://loinc.org', 'code' => $loinc]]];
        $quantity = ['value' => 120, 'unit' => 'mmHg', 'system' => 'http://unitsofmeasure.org', 'code' => 'mm[Hg]'];

        $observation = FHIRSerializationService::createDefault($version)->deserialize((string) json_encode([
            'resourceType'  => 'Observation',
            'status'        => 'final',
            'code'          => $concept($code),
            'valueQuantity' => $quantity,
            'component'     => [['code' => $concept($componentCode), 'valueQuantity' => $quantity]],
        ]));
        self::assertIsObject($observation);

        $errors = array_filter(
            FHIRValidationServiceBuilder::create()->build()->validate($observation)->violations,
            static fn (FHIRValidationViolation $violation): bool => $violation->severity === 'error',
        );

        return array_values(array_map(static fn (FHIRValidationViolation $violation): ?string => $violation->invariantKey, $errors));
    }
}
