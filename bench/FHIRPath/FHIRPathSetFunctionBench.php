<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Benchmarks\FHIRPath;

use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks the functions that compare every item with the others, on collections large enough for
 * the cost to turn quadratic if equal items were looked for one by one.
 */
#[Bench\Revs(1)]
#[Bench\Iterations(5)]
#[Bench\BeforeMethods(['setUp'])]
class FHIRPathSetFunctionBench
{
    private const ITEMS = 1000;

    private FHIRPathService $service;

    private object $observation;

    private object $valueSet;

    public function setUp(): void
    {
        $serializer    = FHIRSerializationService::createDefault(FhirVersion::R4);
        $this->service = new FHIRPathService();

        // The concepts differ only in a code two levels down
        $concepts = array_map(
            static fn (int $n): array => ['coding' => [['system' => 'http://loinc.org', 'code' => 'c' . $n]]],
            range(1, self::ITEMS),
        );
        $this->observation = $serializer->deserialize((string) json_encode([
            'resourceType' => 'Observation',
            'status'       => 'final',
            'code'         => ['text' => 'x'],
            'category'     => $concepts,
            'component'    => array_map(static fn (int $n): array => ['code' => ['text' => 'x'], ...$n % 2 === 0
                ? ['valueQuantity' => ['value' => $n, 'system' => 'http://unitsofmeasure.org', 'code' => 'mg']]
                : ['valueDateTime' => gmdate('Y-m-d\TH:i:s\Z', $n)],
            ], range(1, self::ITEMS)),
        ]));

        $contains = array_map(
            static fn (int $n): array => ['system' => 'urn:s', 'code' => 'p' . $n, 'contains' => array_map(
                static fn (int $m): array => ['system' => 'urn:s', 'code' => "c{$n}-{$m}"],
                range(1, 9),
            )],
            range(1, intdiv(self::ITEMS, 10)),
        );
        $this->valueSet = $serializer->deserialize((string) json_encode([
            'resourceType' => 'ValueSet',
            'status'       => 'active',
            'expansion'    => ['timestamp' => '2020-01-01T00:00:00Z', 'contains' => $contains],
        ]));
    }

    public function benchDistinct(): void
    {
        $this->service->evaluate('category.distinct()', $this->observation);
    }

    public function benchDistinctQuantitiesAndTimes(): void
    {
        $this->service->evaluate('component.value.distinct()', $this->observation);
    }

    public function benchUnion(): void
    {
        $this->service->evaluate('category | category', $this->observation);
    }

    public function benchRepeat(): void
    {
        $this->service->evaluate('expansion.repeat(contains)', $this->valueSet);
    }
}
