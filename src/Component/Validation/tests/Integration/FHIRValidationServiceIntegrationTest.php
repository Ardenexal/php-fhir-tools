<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Validation\Tests\Integration;

use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use Ardenexal\FHIRTools\Component\Metadata\Attribute\Validation\FHIRExtensionContext;
use Ardenexal\FHIRTools\Component\Metadata\Attribute\Validation\FHIRProfileConstraint;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Validation\ComplexExtensionChecker;
use Ardenexal\FHIRTools\Component\Validation\Tests\Integration\Oracle\OracleValidationServiceFactory;
use Ardenexal\FHIRTools\Component\Validation\FHIRValidationService;
use Ardenexal\FHIRTools\Component\Validation\Tests\Integration\Fixture\CountConstraintFixture;
use Ardenexal\FHIRTools\Component\Validation\Tests\Integration\Fixture\ProfileConstraintFixture;
use Ardenexal\FHIRTools\Component\Validation\Validator\FHIRProfileConstraintValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintValidatorFactoryInterface;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

final class FHIRValidationServiceIntegrationTest extends TestCase
{
    private FHIRValidationService $service;

    protected function setUp(): void
    {
        $propertyAccessor = PropertyAccess::createPropertyAccessor();
        $defaultFactory   = new ConstraintValidatorFactory();

        $factory = new class ($propertyAccessor, $defaultFactory) implements ConstraintValidatorFactoryInterface {
            public function __construct(
                private readonly PropertyAccessorInterface $accessor,
                private readonly ConstraintValidatorFactory $default,
            ) {
            }

            public function getInstance(Constraint $constraint): ConstraintValidatorInterface
            {
                if ($constraint instanceof FHIRProfileConstraint) {
                    return new FHIRProfileConstraintValidator($this->accessor);
                }

                return $this->default->getInstance($constraint);
            }
        };

        $validator     = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory($factory)
            ->getValidator();
        $this->service = new FHIRValidationService($validator, new FHIRPathService());
    }

    /**
     * An incomplete complex extension is read as plain Extension, which declares no contexts. Its
     * placement is still checked against the typed class it could not become, so a misplaced one
     * reports both the missing slice and the wrong context.
     */
    public function testIncompleteComplexExtensionIsStillCheckedAgainstItsContext(): void
    {
        $json = '{"resourceType":"Observation","status":"final","code":{"text":"x"},'
            . '"extension":[{"url":"http://hl7.org/fhir/StructureDefinition/patient-animal",'
            . '"extension":[{"url":"breed","valueCodeableConcept":{"text":"Poodle"}}]}]}';

        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
        $report   = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        $classes = array_map(static fn ($v): string => $v->constraintClass, $report->errors());

        self::assertContains(ComplexExtensionChecker::class, $classes);
        self::assertContains(FHIRExtensionContext::class, $classes);
    }

    /**
     * `humanname-mothers-family` may only sit on `HumanName.family`. On the name itself the context
     * names a child of the element's own type, which the element cannot be, so it is denied — as the
     * reference validator denies it in `maiden-name-extension`.
     */
    public function testDataTypeRootedContextIsDeniedOnAnElementOfThatType(): void
    {
        $json = '{"resourceType":"Patient","name":[{"family":"Family","extension":[{'
            . '"url":"http://hl7.org/fhir/StructureDefinition/humanname-mothers-family","valueString":"Mothers family"}]}]}';

        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
        $report   = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        $messages = array_map(static fn ($v): string => $v->message, $report->errors());

        self::assertSame(
            ['Extension "http://hl7.org/fhir/StructureDefinition/humanname-mothers-family" is not permitted on element "Patient.name".'],
            $messages,
        );
    }

    /**
     * The same extension in the place its context names is permitted.
     */
    public function testDataTypeRootedContextIsPermittedOnTheElementItNames(): void
    {
        $json = '{"resourceType":"Patient","name":[{"family":"Family","_family":{"extension":[{'
            . '"url":"http://hl7.org/fhir/StructureDefinition/humanname-mothers-family","valueString":"Mothers family"}]}}]}';

        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
        $report   = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        self::assertSame([], $report->errors());
    }

    /**
     * The value-type check `japanese-utf8-ok` expects, on a document we can read. That case's three
     * findings stay unmatched only because its bytes are not UTF-8 and the reader refuses the file.
     */
    public function testExtensionValueOfADisallowedTypeIsReportedOnAHumanName(): void
    {
        $json = '{"resourceType":"Patient","name":[{"family":"Family","extension":[{'
            . '"url":"http://hl7.org/fhir/StructureDefinition/iso21090-EN-representation","valueString":"SYL"}]}]}';

        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($json);
        $report   = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        $messages = array_map(static fn ($v): string => $v->message, $report->errors());

        self::assertContains(
            "The Extension 'http://hl7.org/fhir/StructureDefinition/iso21090-EN-representation' definition allows for the types [code] but found type string",
            $messages,
        );
    }

    /**
     * A `valueBoolean` that is not a boolean is reported once, as a boolean, from either format, and
     * not a second time as a malformed decimal (#231).
     *
     * @return iterable<string, array{string}>
     */
    public static function malformedValueBooleans(): iterable
    {
        yield 'JSON valueBoolean' => [
            '{"resourceType":"Parameters","parameter":[{"name":"patient-sms","valueBoolean":"abc"}]}',
        ];

        yield 'XML valueBoolean' => [
            '<Parameters xmlns="http://hl7.org/fhir"><parameter><name value="patient-sms"/>'
                . '<valueBoolean value="abc"/></parameter></Parameters>',
        ];
    }

    #[DataProvider('malformedValueBooleans')]
    public function testMalformedValueBooleanIsReportedOnlyAsABoolean(string $payload): void
    {
        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize($payload);
        $report   = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        $findings = array_map(static fn ($v): string => $v->path . ' — ' . $v->message, $report->errors());

        self::assertSame(["parameter[0].value — Boolean values must be 'true' or 'false'"], $findings);
    }

    /**
     * A JSON `valueInteger` that is not a JSON integer is reported as the reference validator reports
     * it, and never as a malformed decimal: a string or boolean is not a JSON number, and text that is
     * not an integer is reported as such (#262).
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function malformedJsonValueIntegers(): iterable
    {
        $notANumber = 'parameter[0].value — Error parsing JSON: the primitive value must be a number';

        yield 'string'         => ['"abc"', [$notANumber, "parameter[0].value — The value 'abc' is not a valid integer"]];
        yield 'numeric string' => ['"5"', [$notANumber]];
        yield 'boolean'        => ['true', [$notANumber, "parameter[0].value — The value 'true' is not a valid integer"]];
        yield 'fraction'       => ['1.5', ["parameter[0].value — The value '1.5' is not a valid integer"]];
        yield 'zero fraction'  => ['1.0', ["parameter[0].value — The value '1.0' is not a valid integer"]];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('malformedJsonValueIntegers')]
    public function testMalformedJsonValueIntegerIsReportedAsAnInteger(string $json, array $expected): void
    {
        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Parameters","parameter":[{"name":"count","valueInteger":' . $json . '}]}',
        );
        $report = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        $findings = array_map(static fn ($v): string => $v->path . ' — ' . $v->message, $report->errors());

        self::assertSame($expected, $findings);
    }

    /**
     * A `positiveInt` or `unsignedInt` choice gets the findings a `valueInteger` gets (#271).
     *
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function malformedJsonWrappedIntegers(): iterable
    {
        $notANumber = 'parameter[0].value — Error parsing JSON: the primitive value must be a number';

        yield 'positiveInt string'         => ['valuePositiveInt', '"abc"', [$notANumber, "parameter[0].value — The value 'abc' is not a valid integer"]];
        yield 'positiveInt numeric string' => ['valuePositiveInt', '"5"', [$notANumber]];
        yield 'unsignedInt boolean'        => ['valueUnsignedInt', 'true', [$notANumber, "parameter[0].value — The value 'true' is not a valid integer"]];
        yield 'unsignedInt beyond 64 bits' => ['valueUnsignedInt', '1e20', ["parameter[0].value — The value '1.0e+20' is not a valid integer"]];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('malformedJsonWrappedIntegers')]
    public function testMalformedJsonPositiveOrUnsignedIntIsReportedAsAnInteger(string $key, string $json, array $expected): void
    {
        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Parameters","parameter":[{"name":"count","' . $key . '":' . $json . '}]}',
        );
        $report = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        $findings = array_map(static fn ($v): string => $v->path . ' — ' . $v->message, $report->errors());

        self::assertSame($expected, $findings);
    }

    /**
     * A JSON `integer` element that is not a choice is reported the same way as a `valueInteger` (#270).
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function malformedJsonPlainIntegers(): iterable
    {
        $notANumber = 'item[0].maxLength — Error parsing JSON: the primitive value must be a number';

        yield 'string'         => ['"abc"', [$notANumber, "item[0].maxLength — The value 'abc' is not a valid integer"]];
        yield 'numeric string' => ['"5"', [$notANumber]];
        yield 'boolean'        => ['true', [$notANumber, "item[0].maxLength — The value 'true' is not a valid integer"]];
        yield 'fraction'       => ['1.5', ["item[0].maxLength — The value '1.5' is not a valid integer"]];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('malformedJsonPlainIntegers')]
    public function testMalformedJsonPlainIntegerIsReportedAsAnInteger(string $json, array $expected): void
    {
        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Questionnaire","status":"draft","item":[{"linkId":"a","type":"string","maxLength":' . $json . '}]}',
        );
        $report = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        $findings = array_map(static fn ($v): string => $v->path . ' — ' . $v->message, $report->errors());

        self::assertSame($expected, $findings);
    }

    /**
     * A JSON `boolean` element that is not a choice is reported the same way as a `valueBoolean` (#270).
     */
    public function testMalformedJsonPlainBooleanIsReportedAsABoolean(): void
    {
        $resource = FHIRSerializationService::createDefault(FhirVersion::R4)->deserialize(
            '{"resourceType":"Questionnaire","status":"draft","item":[{"linkId":"a","type":"string","required":"abc"}]}',
        );
        $report = OracleValidationServiceFactory::create(FhirVersion::R4)->validate($resource);

        $findings = array_map(static fn ($v): string => $v->path . ' — ' . $v->message, $report->errors());

        self::assertSame(["item[0].required — Boolean values must be 'true' or 'false'"], $findings);
    }

    public function testBuiltInCountViolationLandsInErrorBucket(): void
    {
        $fixture = new CountConstraintFixture(identifier: []);

        $report = $this->service->validate($fixture);

        self::assertFalse($report->isValid());
        self::assertCount(1, $report->errors());
        self::assertSame('identifier', $report->errors()[0]->path);
        self::assertCount(0, $report->warnings());
    }

    public function testBuiltInCountPassesWhenPropertyPopulated(): void
    {
        $fixture = new CountConstraintFixture(identifier: ['http://example.org']);

        $report = $this->service->validate($fixture);

        self::assertTrue($report->isValid());
        self::assertCount(0, $report->errors());
    }

    public function testProfileConstraintViolationNotRaisedWithoutProfileGroup(): void
    {
        $fixture = new ProfileConstraintFixture(identifier: []);

        $report = $this->service->validate($fixture); // no profile URL

        self::assertTrue($report->isValid(), 'Profile constraints must not fire without the profile group');
    }

    public function testProfileConstraintViolationRaisedWithProfileGroup(): void
    {
        $fixture = new ProfileConstraintFixture(identifier: []);

        $report = $this->service->validate($fixture, [ProfileConstraintFixture::PROFILE_URL]);

        self::assertFalse($report->isValid());
        self::assertCount(1, $report->errors());
        self::assertSame('identifier', $report->errors()[0]->path);
    }

    public function testProfileConstraintViolationCarriesProfileGroup(): void
    {
        $fixture = new ProfileConstraintFixture(identifier: []);

        $report = $this->service->validate($fixture, [ProfileConstraintFixture::PROFILE_URL]);

        self::assertSame(ProfileConstraintFixture::PROFILE_URL, $report->errors()[0]->profileGroup);
    }

    public function testProfileConstraintPassesWhenConstraintSatisfied(): void
    {
        $fixture = new ProfileConstraintFixture(identifier: ['http://example.org']);

        $report = $this->service->validate($fixture, [ProfileConstraintFixture::PROFILE_URL]);

        self::assertTrue($report->isValid());
    }
}
