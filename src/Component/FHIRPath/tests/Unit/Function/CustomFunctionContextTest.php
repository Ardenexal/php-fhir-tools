<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Unit\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\Collection;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\FHIRPathEvaluator;
use Ardenexal\FHIRTools\Component\FHIRPath\Expression\ExpressionNode;
use Ardenexal\FHIRTools\Component\FHIRPath\Function\AbstractFunction;
use Ardenexal\FHIRTools\Component\FHIRPath\Function\FunctionRegistry;
use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A function an application registers may change the context it is given, most easily by passing it
 * on to evaluate(). Neither the calling expression nor the caller's context may see that change.
 */
#[CoversClass(FHIRPathEvaluator::class)]
final class CustomFunctionContextTest extends TestCase
{
    private const PATIENT = ['resourceType' => 'Patient', 'id' => 'p1', 'name' => [['family' => 'Chalmers']]];

    protected function setUp(): void
    {
        FunctionRegistry::reset();
        FunctionRegistry::getInstance()->register(new class ('evaluateOnInput') extends AbstractFunction {
            public function execute(Collection $input, array $parameters, EvaluationContext $context): Collection
            {
                $context->setExternalConstant('leaked', true);
                $expression = $parameters[0];
                $evaluator  = $context->getEvaluator();
                assert($expression instanceof ExpressionNode && $evaluator !== null);

                return $evaluator->evaluate($expression, $input->first(), $context);
            }
        });
    }

    protected function tearDown(): void
    {
        FunctionRegistry::reset();
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('provideExpressions')]
    public function testCallingExpressionKeepsItsContext(string $expression, array $expected): void
    {
        $context = new EvaluationContext();

        self::assertSame($expected, (new FHIRPathService())->evaluate($expression, self::PATIENT, $context)->toArray());
        self::assertFalse($context->hasExternalConstant('leaked'));
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function provideExpressions(): iterable
    {
        yield 'called on a path' => ['name.evaluateOnInput(family) & id', ['Chalmersp1']];
        yield 'called on a path in an argument' => ["iif(name.evaluateOnInput(family) = 'Chalmers', id, 'no')", ['p1']];
        yield 'called at the start' => ['evaluateOnInput(id) & id', ['p1p1']];
    }
}
