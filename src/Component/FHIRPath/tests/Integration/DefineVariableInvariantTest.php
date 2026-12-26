<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Integration;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Function\DefineVariableFunction;
use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The FHIR R6 ballot invariants that use defineVariable(), run on R5 models.
 *
 * There are no R6 models yet, and the elements these read are the same in R5. Each runs on the node
 * it is declared on, with `%resource` bound to the resource around it, as validation runs it.
 */
#[CoversClass(DefineVariableFunction::class)]
final class DefineVariableInvariantTest extends TestCase
{
    private const QUE_18A = "answerOption.value.exists() implies defineVariable('type', type).trace('type', %type).answerOption.value.type().name.distinct().select(iif(\$this='simplequantity', 'quantity', \$this.lower())).where(%type!=\$this and (%type='text' and \$this='string').not() and (%type='url' and \$this='uri').not()).trace('Unmatched answerOption type(s)').empty()";

    private const QUE_18B = "initial.value.exists() implies defineVariable('type', type).trace('type', %type).initial.value.type().name.distinct().select(iif(\$this='simplequantity', 'quantity', \$this.lower())).where(%type!=\$this and (%type='text' and \$this='string').not() and (%type='url' and \$this='uri').not()).trace('Unmatched initial value type(s)').empty()";

    private const CSD_6 = "defineVariable('sc', code).property.all((code = 'alternateCode') implies defineVariable('ac', value).%resource.repeat(concept).where(code = %ac).exists(property.where(code = 'alternateCode').value = %sc))";

    /**
     * @param array<string, mixed> $item
     */
    #[DataProvider('provideQuestionnaireItems')]
    public function testQuestionnaireValuesMustMatchTheItemType(string $invariant, array $item, bool $expected): void
    {
        $questionnaire = ['resourceType' => 'Questionnaire', 'status' => 'draft', 'item' => [['linkId' => '1'] + $item]];

        self::assertSame([$expected], $this->evaluateOn($invariant, $questionnaire, 'item'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool}>
     */
    public static function provideQuestionnaireItems(): iterable
    {
        yield 'option type matches' => [self::QUE_18A, ['type' => 'coding', 'answerOption' => [['valueCoding' => ['code' => 'a']]]], true];
        yield 'option type differs' => [self::QUE_18A, ['type' => 'coding', 'answerOption' => [['valueString' => 'a']]], false];
        yield 'initial type matches' => [self::QUE_18B, ['type' => 'quantity', 'initial' => [['valueQuantity' => ['value' => 1]]]], true];
        yield 'initial string for a text item' => [self::QUE_18B, ['type' => 'text', 'initial' => [['valueString' => 'a']]], true];
        yield 'initial type differs' => [self::QUE_18B, ['type' => 'string', 'initial' => [['valueInteger' => 1]]], false];
    }

    #[DataProvider('provideAlternateCodes')]
    public function testAlternateCodesMustPointBack(string $alternateOfB, bool $expected): void
    {
        $codeSystem = ['resourceType' => 'CodeSystem', 'status' => 'draft', 'content' => 'complete', 'concept' => [
            ['code' => 'a', 'property' => [['code' => 'alternateCode', 'valueCode' => 'b']]],
            ['code' => 'b', 'property' => [['code' => 'alternateCode', 'valueCode' => $alternateOfB]]],
        ]];

        self::assertSame([$expected], $this->evaluateOn(self::CSD_6, $codeSystem, 'concept'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideAlternateCodes(): iterable
    {
        yield 'reciprocal' => ['a', true];
        yield 'one way' => ['other', false];
    }

    /**
     * A variable keeps the FHIR primitive itself, so what hangs off it can still be reached.
     */
    public function testVariableKeepsAPrimitivesExtensions(): void
    {
        $patient = ['resourceType' => 'Patient', 'birthDate' => '1974-12-25', '_birthDate' => ['extension' => [['url' => 'http://example.org/time', 'valueString' => 'noon']]]];

        $serializer = FHIRSerializationService::createDefault(FhirVersion::R5);
        $resource   = $serializer->deserialize(json_encode($patient, JSON_THROW_ON_ERROR));

        self::assertSame(
            ['http://example.org/time'],
            (new FHIRPathService())->evaluate("defineVariable('b', birthDate).select(%b.extension.url)", $resource, fhirVersion: 'R5')->toArray(),
        );
    }

    /**
     * Evaluate an invariant on the first element of a repeating property, within its resource.
     *
     * @param array<string, mixed> $resource
     *
     * @return array<int, mixed>
     */
    private function evaluateOn(string $invariant, array $resource, string $property): array
    {
        $model = FHIRSerializationService::createDefault(FhirVersion::R5)->deserialize(json_encode($resource, JSON_THROW_ON_ERROR));
        $node  = get_object_vars($model)[$property][0];

        return (new FHIRPathService())->evaluate($invariant, $node, new EvaluationContext($model), 'R5')->toArray();
    }
}
