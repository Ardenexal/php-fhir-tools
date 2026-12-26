<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Unit\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\FHIRPathEvaluator;
use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use Ardenexal\FHIRTools\Component\FHIRPath\Function\DefineVariableFunction;
use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a variable set by defineVariable() can be read, and what it holds.
 *
 * The official R5 cases cover the common uses. These cover the boundaries they leave open.
 */
#[CoversClass(DefineVariableFunction::class)]
#[CoversClass(FHIRPathEvaluator::class)]
final class DefineVariableFunctionTest extends TestCase
{
    private const PATIENT = [
        'resourceType' => 'Patient',
        'id'           => 'p1',
        'name'         => [
            ['family' => 'Chalmers', 'given' => ['Peter', 'James']],
            ['given' => ['Jim']],
        ],
        'contact' => [
            ['name' => ['family' => 'Smith']],
            ['name' => ['family' => 'Jones']],
        ],
    ];

    private FHIRPathService $service;

    protected function setUp(): void
    {
        $this->service = new FHIRPathService();
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('provideVisibleVariables')]
    #[DataProvider('provideValues')]
    public function testEvaluates(string $expression, array $expected): void
    {
        self::assertSame($expected, $this->service->evaluate($expression, self::PATIENT)->toArray());
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function provideVisibleVariables(): iterable
    {
        yield 'several steps later' => ["name.defineVariable('n').given.first().select(%n.count())", [2]];
        yield 'after an index' => ["name.defineVariable('n')[1].given.combine(%n.count())", ['Jim', 2]];
        yield 'inside an index' => ["name.defineVariable('i', 1)[%i].given", ['Jim']];
        yield 'as a function argument' => ["'abc'.defineVariable('from', 1).substring(%from)", ['bc']];
        yield 'inside nested arguments' => ["name.defineVariable('n').select(given.where(%n.count() = 2))", ['Peter', 'James', 'Jim']];
        yield 'when the chain becomes empty' => ["missing.defineVariable('v', 'x').combine(%v)", ['x']];
        yield 'after parentheses' => ["(defineVariable('a', 'x')).select(%a)", ['x']];
        yield 'after .as()' => ["defineVariable('a', 'x').as(Patient).select(%a)", ['x']];
        yield 'after the as operator' => ["(defineVariable('a', 'x').id as string).select(%a)", ['x']];
        yield 'fresh for each item' => ["name.select(defineVariable('g', given.first()).select(%g))", ['Peter', 'Jim']];
        yield 'same name in both operands' => ["defineVariable('a', 'x').select(%a) | defineVariable('a', 'y').select(%a)", ['x', 'y']];
        yield 'a delimited name' => ["defineVariable('my var', 'x').select(%`my var`)", ['x']];
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function provideValues(): iterable
    {
        yield 'a function takes the whole input' => ["name.defineVariable('c', count()).first().select(%c)", [2]];
        yield 'a path starts at every input item' => ["contact.defineVariable('f', name.family).first().select(%f)", ['Smith', 'Jones']];
        yield 'both operands see the whole input' => ["name.defineVariable('g', first().given | last().given).first().select(%g)", ['Peter', 'James', 'Jim']];
        yield 'arguments in the projection start at the caller\'s node' => ["name.defineVariable('g', given.combine(id)).first().select(%g)", ['Peter', 'James', 'Jim', 'p1']];
        yield 'an empty projection' => ["defineVariable('e', {}).select(%e.empty())", [true]];
        yield '$this stays the caller\'s' => ["name.defineVariable('t', \$this.id).first().select(%t)", ['p1']];
        yield '$index stays the caller\'s' => ["name.select(defineVariable('i', \$index).select(%i))", [0, 1]];
        yield 'a computed name' => ["defineVariable('a' + 'b', 'x').select(%ab)", ['x']];
        yield 'the input is returned unchanged' => ["name.given.defineVariable('v', 'x')", ['Peter', 'James', 'Jim']];
    }

    #[DataProvider('provideErrors')]
    public function testFails(string $expression, string $message): void
    {
        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage($message);

        $this->service->evaluate($expression, self::PATIENT);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideErrors(): iterable
    {
        $notFound = "External constant '%a' not found";
        yield 'read in the other operand' => ["defineVariable('a', 'x').id & %a", $notFound];
        yield 'defined in an operand, read after it' => ["(defineVariable('a', 'x').id | 'q').select(%a)", $notFound];
        yield 'defined in the right operand, read after it' => ["('q' | defineVariable('a', 'x').id).select(%a)", $notFound];
        yield 'defined in a collection literal, read after it' => ["{defineVariable('a', 'x').id}.select(%a)", $notFound];
        yield 'defined under a sign, read after it' => ["(-defineVariable('a', 1).select(%a)).select(%a)", $notFound];
        yield 'defined in an argument, read after it' => ["name.where(defineVariable('a', 'x').exists()).select(%a)", $notFound];
        yield 'defined in an index, read after it' => ["name[defineVariable('a', 1).select(%a)].select(%a)", $notFound];

        yield 'redefined in the chain' => ["defineVariable('a').defineVariable('a')", "Variable '%a' is already defined"];
        yield 'redefined in an argument' => ["defineVariable('a').select(defineVariable('a'))", "Variable '%a' is already defined"];
        yield 'redefined after an empty value' => ["defineVariable('a', {}).defineVariable('a', 'x')", "Variable '%a' is already defined"];
        yield 'named after a built-in' => ["defineVariable('resource', 'x')", "Variable '%resource' is already defined"];
        yield 'named after a value set' => ["defineVariable('vs-foo', 'x')", "Variable '%vs-foo' is already defined"];

        $badName = "parameter 'name' must be a single non-empty string";
        yield 'no name' => ["defineVariable({}, 'x')", $badName];
        yield 'an empty name' => ["defineVariable('', 'x')", $badName];
        yield 'a name that is not a string' => ["defineVariable(1, 'x')", $badName];
        yield 'two names' => ["defineVariable('a' | 'b', 'x')", $badName];
        yield 'no arguments' => ['defineVariable()', 'expects 1-2 parameter(s), 0 given'];
    }

    public function testNameOfAConstantTheCallerSuppliedIsRefused(): void
    {
        $context = (new EvaluationContext())->withExternalConstant('patient', 'p1');

        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage("Variable '%patient' is already defined");

        $this->service->evaluate("defineVariable('patient', 'x')", self::PATIENT, $context);
    }

    /**
     * Expressions are cached and callers reuse contexts, so nothing may carry over to the next run.
     */
    public function testVariablesDoNotOutliveTheEvaluation(): void
    {
        $context  = new EvaluationContext();
        $compiled = $this->service->compile("defineVariable('a', id).select(%a)");

        self::assertSame(['p1'], $compiled->evaluate(self::PATIENT, $context)->toArray());
        self::assertSame(['p1'], $compiled->evaluate(self::PATIENT, $context)->toArray());

        $this->expectException(EvaluationException::class);
        $this->service->evaluate('%a', self::PATIENT, $context);
    }
}
