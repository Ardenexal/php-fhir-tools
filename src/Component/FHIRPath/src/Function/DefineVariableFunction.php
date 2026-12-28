<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\Collection;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use Ardenexal\FHIRTools\Component\FHIRPath\Expression\ExpressionNode;

/**
 * defineVariable(name: String [, projection: collection]): collection
 *
 * Binds `%name` for the rest of the chain and returns the input unchanged. The value is the
 * projection when one is given, otherwise the input collection.
 *
 * Example: group.select(defineVariable('grp').element.select(%grp.source & '|' & code))
 *
 * The variable ends with the operand, index or function argument it was defined in. A name that is
 * still visible, or belongs to a constant such as `%resource`, cannot be defined again.
 *
 * The projection starts from the whole input collection; `$this` and `$index` stay the caller's.
 *
 * Spec reference: FHIRPath 3.0, Utility functions (STU)
 *
 * @author FHIR Tools Contributors
 */
final class DefineVariableFunction extends AbstractFunction
{
    public function __construct()
    {
        parent::__construct('defineVariable');
    }

    /**
     * @param Collection        $input      The input collection, returned unchanged
     * @param array<int, mixed> $parameters [0] = name expression, [1] = optional projection expression
     * @param EvaluationContext $context    The evaluation context
     *
     * @throws EvaluationException If the name is not a single non-empty string, or is already in use
     */
    public function execute(Collection $input, array $parameters, EvaluationContext $context): Collection
    {
        $this->validateParameterCount($parameters, 1, 2);

        $evaluator = $context->getEvaluator();
        if ($evaluator === null) {
            throw new EvaluationException('Evaluator not available in context');
        }

        $argumentContext = $context->withCollectionInput($input);

        /** @var ExpressionNode $nameExpr */
        $nameExpr   = $parameters[0];
        $nameResult = $this->evaluateParameter($nameExpr, $argumentContext);
        $name       = $nameResult->isSingle() ? $nameResult->first() : null;
        if (!is_string($name) || $name === '') {
            throw EvaluationException::invalidFunctionParameter('defineVariable', 'name', 'a single non-empty string');
        }

        // Not normalized: a later path from the variable needs the primitive's extensions and FHIR type
        $projection = $parameters[1] ?? null;
        $value      = $projection instanceof ExpressionNode
            ? $evaluator->evaluateWithContext($projection, $argumentContext)
            : $input;

        $evaluator->defineVariable($name, $value);

        return $input;
    }
}
