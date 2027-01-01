<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\Collection;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemSet;
use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use Ardenexal\FHIRTools\Component\FHIRPath\Expression\ExpressionNode;

/**
 * subsetOf(other: collection) : Boolean
 *
 * Returns true if every item in the input collection also exists in `other`.
 * Returns true if the input is empty (vacuous truth). Returns false if `other`
 * is empty and the input is not.
 *
 * Items are the same when FHIRPath `=` holds for them.
 *
 * @author FHIR Tools Contributors
 */
final class SubsetOfFunction extends AbstractFunction
{
    public function __construct()
    {
        parent::__construct('subsetOf');
    }

    /**
     * Execute the subsetOf check to test if input is a subset of another collection.
     *
     * Returns true if every item in the input collection exists in the other collection.
     *
     * @param Collection        $input      The input collection to check
     * @param array<int, mixed> $parameters [0] = expression evaluating to the other collection
     * @param EvaluationContext $context    The evaluation context
     *
     * @return Collection Single-item collection with boolean result (true if subset, false otherwise)
     *
     * @throws EvaluationException If evaluator is not set in context
     */
    public function execute(Collection $input, array $parameters, EvaluationContext $context): Collection
    {
        // Expects exactly 1 parameter (the other collection to compare against)
        $this->validateParameterCount($parameters, 1);

        /** @var ExpressionNode $otherExpr */
        $otherExpr = $parameters[0];
        $evaluator = $context->getEvaluator();
        if ($evaluator === null) {
            // Error codes: 0 = line number (unknown), 0 = column number (unknown)
            throw new EvaluationException('Evaluator not set in context', 0, 0);
        }

        $other = $evaluator->evaluateWithContext($otherExpr, $context);

        // Empty input is a subset of any collection (vacuous truth)
        // "All zero items are contained in other" is always true
        if ($input->isEmpty()) {
            return Collection::single(true);
        }

        // Non-empty input cannot be a subset of an empty collection
        // If input has items but other is empty, those items can't be in other
        if ($other->isEmpty()) {
            return Collection::single(false);
        }

        $held = new ItemSet($this->getItemEquality($context));
        foreach ($other as $item) {
            $held->add($item);
        }

        foreach ($input as $item) {
            if ($held->find($item) === null) {
                return Collection::single(false);
            }
        }

        return Collection::single(true);
    }
}
