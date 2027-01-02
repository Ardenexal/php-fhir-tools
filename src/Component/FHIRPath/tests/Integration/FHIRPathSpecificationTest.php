<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Integration;

use Ardenexal\FHIRTools\Component\FHIRPath\Exception\FHIRPathException;
use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRSerializationException;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\FHIRPathEvaluator;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathDecimal;

/**
 * Official FHIR FHIRPath specification conformance test.
 *
 * Test cases are driven entirely from the official fhir/fhir-test-cases XML files for R4 and R5
 * (vendor/fhir/fhir-test-cases/r4/fhirpath/tests-fhir-r4.xml and its R5 counterpart), so this
 * suite stays in sync with the FHIR specification automatically. The R5 file repeats most of the
 * R4 cases on R5 resources and adds cases for later FHIRPath functions. A group HL7 has merged but
 * not released is read from tests/Fixtures/fhir-test-cases until the pinned release has it.
 *
 * Resources are deserialized via FHIRSerializationService::createDefault() to
 * typed model objects, then evaluated through the full FHIRPath stack. This
 * exercises Plan 1's typed-model support end-to-end.
 *
 * Individual tests are skipped (not failed) when:
 * - The fhir/fhir-test-cases vendor directory is not installed
 * - An input file referenced by the test XML is not present on disk
 * - The expected output type is not yet supported (e.g. Quantity)
 * - The case is listed as a known gap and still does not pass
 */
#[CoversClass(FHIRPathService::class)]
#[CoversClass(FHIRPathEvaluator::class)]
final class FHIRPathSpecificationTest extends TestCase
{
    /**
     * R5 cases the engine does not pass yet, by test name, with the reason.
     *
     * Each still runs, and fails once it passes, so an entry cannot outlive the gap it describes.
     */
    private const R5_KNOWN_GAPS = [
        'testPlusDate19'          => 'adding 0.1 seconds to a dateTime leaves it unchanged',
        'testPlusTime1'           => self::TIME_BECOMES_DATE_TIME,
        'testPlusTime2'           => self::TIME_BECOMES_DATE_TIME,
        'testPlusTime3'           => self::TIME_BECOMES_DATE_TIME,
        'testMinus7'              => self::TIME_BECOMES_DATE_TIME,
        'testMinus8'              => self::TIME_BECOMES_DATE_TIME,
        'testLogEmpty3'           => 'log() with an empty base does not return empty',
        'testPolymorphicsC'       => 'lenient access to a choice variant such as valueQuantity is not supported',
        'testHasTemplateId1'      => self::NO_CDA_INPUT,
        'testHasTemplateId2'      => self::NO_CDA_INPUT,
        'testHasTemplateId3'      => self::NO_CDA_INPUT,
        'txTest01'                => self::NO_TERMINOLOGIES,
        'txTest02'                => self::NO_TERMINOLOGIES,
        'txTest03'                => self::NO_TERMINOLOGIES,
    ];

    private const TIME_BECOMES_DATE_TIME = 'time arithmetic returns a dateTime on the current date (#288)';

    private const NO_CDA_INPUT = 'hasTemplateIdOf() is not implemented, and this suite cannot load the CDA input file';

    private const NO_TERMINOLOGIES = '%terminologies is not implemented';

    /**
     * Cases from the copied date arithmetic group that the engine does not pass yet, as above.
     */
    private const UNRELEASED_KNOWN_GAPS = [
        'testDateTimeArithmeticSpec4'       => self::MONTH_END,
        'testDateTimeArithmeticSpec6'       => self::DECIMAL_SECONDS,
        'testDateTimeArithmeticSpec7'       => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticSpec8'       => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticSpec9'       => self::PARTIAL_DATE,
        'testDateTimeArithmeticSpec10'      => self::PARTIAL_DATE,
        'testDateTimeArithmeticSpec11'      => self::PARTIAL_DATE,
        'testDateTimeArithmeticSpec12'      => self::PARTIAL_DATE,
        'testDateTimeArithmeticSpec14'      => self::PARTIAL_DATE,
        'testDateTimeArithmeticSpec15'      => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticSpec16'      => self::PARTIAL_DATE,
        'testDateTimeArithmeticSpec18'      => self::PARTIAL_DATE,
        'testDateTimeArithmeticSpec19'      => self::PARTIAL_DATE,
        'testDateTimeArithmeticPrecision1'  => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticPrecision2'  => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticPrecision8'  => self::PARTIAL_DATE,
        'testDateTimeArithmeticPrecision9'  => self::PARTIAL_DATE,
        'testDateTimeArithmeticPrecision11' => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticPrecision12' => self::DECIMAL_SECONDS,
        'testDateTimeArithmeticPrecision13' => self::DECIMAL_SECONDS,
        'testDateTimeArithmeticPrecision14' => self::DECIMAL_SECONDS,
        'testDateTimeArithmeticPrecision16' => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticUnits1'      => self::DATE_TAKES_HOURS,
        'testDateTimeArithmeticUnits2'      => self::DATE_TAKES_HOURS,
        'testDateTimeArithmeticUnits3'      => self::DATE_TAKES_HOURS,
        'testDateTimeArithmeticUnits4'      => self::DATE_TAKES_HOURS,
        'testDateTimeArithmeticUnits6'      => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticUnits7'      => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticUnits8'      => self::TIME_BECOMES_DATE_TIME,
        'testDateTimeArithmeticEmpty1'      => self::YEAR_RANGE,
        'testDateTimeArithmeticEmpty2'      => self::YEAR_RANGE,
    ];

    private const MONTH_END = 'a month end rolls over into the next month (#287)';

    private const DECIMAL_SECONDS = 'fractions of a second are dropped (#290)';

    private const PARTIAL_DATE = 'the amount is not converted to the precision of the date (#291)';

    private const DATE_TAKES_HOURS = 'a date takes hours, minutes and seconds instead of refusing them';

    private const YEAR_RANGE = 'a result outside the years 0001 to 9999 is not empty';

    private FHIRPathService $service;

    protected function setUp(): void
    {
        $this->service = new FHIRPathService();
    }

    /**
     * The official R4 cases.
     *
     * @return iterable<string, array{FhirVersion, string, string|null, list<array{type: string, value: string}>, bool, bool, string, string|null}>
     */
    public static function provideR4TestCases(): iterable
    {
        return self::readTestCases(FhirVersion::R4);
    }

    /**
     * The official R5 cases, under keys that cannot clash with the R4 ones.
     *
     * @return iterable<string, array{FhirVersion, string, string|null, list<array{type: string, value: string}>, bool, bool, string, string|null}>
     */
    public static function provideR5TestCases(): iterable
    {
        foreach (self::readTestCases(FhirVersion::R5) as $key => $case) {
            $case[7] = self::R5_KNOWN_GAPS[$key] ?? null;

            yield 'r5-' . $key => $case;
        }
    }

    /**
     * Date arithmetic cases that HL7 has merged and not yet released.
     *
     * @return iterable<string, array{FhirVersion, string, string|null, list<array{type: string, value: string}>, bool, bool, string, string|null}>
     */
    public static function provideUnreleasedTestCases(): iterable
    {
        foreach (self::readTestCases(FhirVersion::R5, dirname(__DIR__) . '/Fixtures/fhir-test-cases/date-time-arithmetic.xml') as $key => $case) {
            $case[7] = self::UNRELEASED_KNOWN_GAPS[$key] ?? null;

            yield 'unreleased-' . $key => $case;
        }
    }

    /**
     * Build the data set from one release's official FHIRPath test XML.
     *
     * Each yielded row: [version, expression, inputFile|null, expectedOutputs[], isInvalid, isPredicate, mode, knownGap|null]
     *
     * When the vendor directory is not installed a single sentinel row is yielded
     * so PHPUnit does not treat the empty data set as an error. The test method
     * detects the sentinel and skips itself.
     *
     * @return iterable<string, array{FhirVersion, string, string|null, list<array{type: string, value: string}>, bool, bool, string, string|null}>
     */
    private static function readTestCases(FhirVersion $version, ?string $xmlFile = null): iterable
    {
        $release   = strtolower($version->value);
        $vendorDir = dirname(__DIR__, 5) . '/vendor';
        $xmlFile ??= $vendorDir . "/fhir/fhir-test-cases/{$release}/fhirpath/tests-fhir-{$release}.xml";

        if (!file_exists($xmlFile)) {
            // Yield a sentinel so PHPUnit sees a non-empty provider;
            // the test method detects the magic expression and skips.
            yield '__vendor_not_installed__' => [$version, '__skip__', null, [], false, false, '', null];

            return;
        }

        $xml = simplexml_load_file($xmlFile);
        if ($xml === false) {
            return;
        }

        // Track seen keys to handle duplicate test names in the XML
        /** @var array<string, int> $seenKeys */
        $seenKeys = [];

        foreach ($xml->group as $group) {
            foreach ($group->test as $test) {
                $name        = (string) $test['name'];
                $expression  = (string) $test->expression;
                $isInvalid   = isset($test->expression['invalid']);
                $inputFile   = (string) ($test['inputfile'] ?? '');
                $isPredicate = ((string) ($test['predicate'] ?? '')) === 'true';
                $mode        = (string) ($test['mode'] ?? '');

                /** @var list<array{type: string, value: string}> $outputs */
                $outputs = [];
                foreach ($test->output as $output) {
                    $outputs[] = ['type' => (string) $output['type'], 'value' => (string) $output];
                }

                // Make key unique when the same test name appears more than once
                if (isset($seenKeys[$name])) {
                    ++$seenKeys[$name];
                    $key = $name . '_' . $seenKeys[$name];
                } else {
                    $seenKeys[$name] = 0;
                    $key             = $name;
                }

                yield $key => [
                    $version,
                    $expression,
                    $inputFile !== '' ? $inputFile : null,
                    $outputs,
                    $isInvalid,
                    $isPredicate,
                    $mode,
                    null,
                ];
            }
        }
    }

    /**
     * @param list<array{type: string, value: string}> $expectedOutputs
     */
    #[DataProvider('provideR4TestCases')]
    #[DataProvider('provideR5TestCases')]
    #[DataProvider('provideUnreleasedTestCases')]
    public function testFHIRPathSpecificationCase(
        FhirVersion $version,
        string $expression,
        ?string $inputFile,
        array $expectedOutputs,
        bool $isInvalid,
        bool $isPredicate,
        string $mode,
        ?string $knownGap,
    ): void {
        if ($knownGap === null) {
            $this->assertSpecificationCase($version, $expression, $inputFile, $expectedOutputs, $isInvalid, $isPredicate, $mode);

            return;
        }

        try {
            $this->assertSpecificationCase($version, $expression, $inputFile, $expectedOutputs, $isInvalid, $isPredicate, $mode);
        } catch (SkippedTest $skipped) {
            throw $skipped;
        } catch (AssertionFailedError|FHIRPathException|FHIRSerializationException) {
            $this->markTestSkipped("Known gap: {$knownGap}");
        }

        self::fail('This case passes now. Remove it from the known gaps.');
    }

    /**
     * @param list<array{type: string, value: string}> $expectedOutputs
     */
    private function assertSpecificationCase(
        FhirVersion $version,
        string $expression,
        ?string $inputFile,
        array $expectedOutputs,
        bool $isInvalid,
        bool $isPredicate,
        string $mode,
    ): void {
        $vendorDir = dirname(__DIR__, 5) . '/vendor';

        // Sentinel yielded when the vendor directory is not installed
        if ($expression === '__skip__') {
            $this->markTestSkipped('fhir/fhir-test-cases not installed — run: composer update fhir/fhir-test-cases');
        }

        if (!is_dir($vendorDir . '/fhir/fhir-test-cases')) {
            $this->markTestSkipped('fhir/fhir-test-cases not installed — run: composer update fhir/fhir-test-cases');
        }

        // conformsTo() requires a profile validator that is not yet implemented.
        if (str_contains($expression, 'conformsTo(')) {
            $this->markTestSkipped('conformsTo() requires a profile validator — not yet implemented');
        }

        // Tests with invalid + no outputs: expect an exception from the evaluator.
        // Tests with invalid + outputs: throwing is also a valid outcome (e.g. testPrecedence3).
        // Tests with invalid + outputs: evaluating without throwing and returning the output is also valid.
        $expectsException   = $isInvalid && empty($expectedOutputs);
        $toleratesException = $isInvalid && !empty($expectedOutputs);

        $resource = $inputFile !== null
            ? $this->loadResourceFile($version, $vendorDir . '/fhir/fhir-test-cases/' . strtolower($version->value) . '/' . $inputFile)
            : new \stdClass();

        try {
            $result = $this->service->evaluate($expression, $resource, fhirVersion: $version->value, strictMode: $mode === 'strict');
        } catch (FHIRPathException $e) {
            if ($expectsException || $toleratesException) {
                // Throwing is a valid outcome when the expression is marked invalid.
                // Credit one assertion so PHPUnit does not flag this as a risky test.
                $this->addToAssertionCount(1);

                return;
            }

            throw $e;
        }

        if ($expectsException) {
            self::fail("Expected an error for expression: {$expression}");
        }

        if ($isPredicate) {
            // FHIRPath predicate coercion per spec:
            //   single boolean → use that value
            //   non-empty non-boolean collection → true
            //   empty collection → false
            $coerced = !$result->isEmpty()
                ? (($result->count() === 1 && is_bool($result->first())) ? $result->first() : true)
                : false;

            self::assertSame(
                $this->castOutputValue($expectedOutputs[0]['value'], $expectedOutputs[0]['type']),
                $coerced,
            );

            return;
        }

        if (empty($expectedOutputs)) {
            self::assertTrue($result->isEmpty(), "Expected empty result for expression: {$expression}");

            return;
        }

        self::assertCount(count($expectedOutputs), $result, "Result count mismatch for expression: {$expression}");

        foreach ($expectedOutputs as $i => $expected) {
            $actual = $result->toArray()[$i];
            if ($actual instanceof FHIRPathDecimal) {
                $actual = $actual->toFloat();
            }

            $expectedType  = $expected['type'];
            $expectedValue = $expected['value'];

            // Handle Quantity array output (e.g. from lowBoundary/highBoundary on a Quantity
            // input). A Quantity result is an array with 'value' (float) and 'unit' (string).
            // Expected format: "1.58650000 'cm'" — compare value and unit separately.
            if (is_array($actual) && array_key_exists('value', $actual) && array_key_exists('unit', $actual)) {
                if (preg_match("/^(-?[\d.]+(?:[eE][+-]?\d+)?)\s+'([^']+)'$/", $expectedValue, $m)) {
                    $qtyActualValue = $actual['value'];
                    self::assertSame(
                        (float) $m[1],
                        is_float($qtyActualValue) ? $qtyActualValue : (float) $qtyActualValue,
                        "Quantity value mismatch [{$i}] for expression: {$expression}",
                    );
                    self::assertSame(
                        $m[2],
                        (string) $actual['unit'],
                        "Quantity unit mismatch [{$i}] for expression: {$expression}",
                    );
                } else {
                    $this->markTestSkipped("Cannot compare Quantity output for expression: {$expression}");
                }
                continue;
            }

            // Infer expected type from the actual result type when the XML provides no type
            // attribute. This covers functions like lowBoundary, highBoundary, precision, and
            // comparable whose <output> elements omit the type attribute in the FHIR test XML.
            if ($expectedType === '') {
                if (is_bool($actual)) {
                    $expectedType = 'boolean';
                } elseif (is_float($actual)) {
                    $expectedType = 'decimal';
                } elseif (is_int($actual)) {
                    $expectedType = 'integer';
                } elseif (is_string($actual)) {
                    if (str_starts_with($expectedValue, '@T')) {
                        $expectedType = 'time';
                    } elseif (str_starts_with($expectedValue, '@')) {
                        $expectedType = 'dateTime'; // covers both date and dateTime (stripped identically)
                    } elseif (str_contains($expectedValue, "'")) {
                        // Quantity output (e.g. "1.58650000 'cm'") — not yet supported
                        $this->markTestSkipped("Quantity output not yet supported: {$expectedValue}");
                    } else {
                        $expectedType = 'string';
                    }
                } else {
                    $this->markTestSkipped("Cannot compare non-scalar output for expression: {$expression}");
                }
            }

            self::assertSame(
                $this->castOutputValue($expectedValue, $expectedType),
                $actual,
                "Result item [{$i}] mismatch for expression: {$expression}",
            );
        }
    }

    /**
     * Deserialize a FHIR resource file (JSON or XML) to a typed model object.
     * Skips the test when the file cannot be found.
     */
    private function loadResourceFile(FhirVersion $version, string $path): object
    {
        if (!file_exists($path)) {
            $this->markTestSkipped("Input file not found: {$path}");
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            self::fail("Could not read input file: {$path}");
        }

        return FHIRSerializationService::createDefault($version)->deserialize($contents);
    }

    /**
     * Cast an expected output value string to the appropriate PHP type.
     *
     * Unsupported types (e.g. Quantity) cause the test to be skipped rather than
     * failed, since the evaluator does not yet produce those types.
     *
     * @param string $value
     * @param string $type
     *
     * @return mixed
     */
    private function castOutputValue(string $value, string $type): mixed
    {
        return match ($type) {
            'boolean'                  => $value === 'true',
            'integer'                  => (int) $value,
            'decimal'                  => (float) $value,
            'string'                   => $value,
            'code'                     => $value,
            'id'                       => $value,
            'uri'                      => $value,
            'url'                      => $value,
            'canonical'                => $value,
            'uuid'                     => $value,
            'oid'                      => $value,
            'date', 'dateTime', 'time' => ltrim($value, '@'), // strip FHIRPath date/time literal prefix
            default                    => $this->markTestSkipped("Unsupported output type: {$type}"),
        };
    }
}
