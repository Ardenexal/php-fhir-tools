<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\Collection;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemSet;
use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use Ardenexal\FHIRTools\Component\FHIRPath\Expression\ExpressionNode;

/**
 * Returns items in this collection that the other collection does not hold, by FHIRPath `=`.
 *
 * @author FHIR Tools Contributors
 */
class ExcludeFunction extends AbstractFunction
{
    public function __construct()
    {
        parent::__construct('exclude');
    }

    public function execute(Collection $input, array $parameters, EvaluationContext $context): Collection
    {
        $this->validateParameterCount($parameters, 1);

        /** @var ExpressionNode $otherExpr */
        $otherExpr = $parameters[0];
        $evaluator = $context->getEvaluator();
        if ($evaluator === null) {
            throw new EvaluationException('Evaluator not available in context');
        }

        $otherResult = $evaluator->evaluateWithContext($otherExpr, $context);

        if ($input->isEmpty()) {
            return Collection::empty();
        }

        if ($otherResult->isEmpty()) {
            return $input;
        }

        $excluded = new ItemSet($this->getItemEquality($context));
        foreach ($otherResult as $item) {
            $excluded->add($item);
        }

        $indexes = [];
        foreach ($input as $index => $item) {
            if ($excluded->find($item) === null) {
                $indexes[] = $index;
            }
        }

        return $input->only($indexes);
    }
}
