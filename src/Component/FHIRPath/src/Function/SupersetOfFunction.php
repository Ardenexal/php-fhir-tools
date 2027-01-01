<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\Collection;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemSet;
use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use Ardenexal\FHIRTools\Component\FHIRPath\Expression\ExpressionNode;

/**
 * supersetOf(other: collection) : Boolean
 *
 * Returns true if every item in `other` also exists in the input collection.
 * Returns true if `other` is empty (vacuous truth). Returns false if the input
 * is empty and `other` is not.
 *
 * Items are the same when FHIRPath `=` holds for them.
 *
 * @author FHIR Tools Contributors
 */
final class SupersetOfFunction extends AbstractFunction
{
    public function __construct()
    {
        parent::__construct('supersetOf');
    }

    /**
     * Execute the supersetOf check to test if input is a superset of another collection.
     *
     * Returns true if every item in the other collection exists in the input collection.
     *
     * @param Collection        $input      The input collection to check
     * @param array<int, mixed> $parameters [0] = expression evaluating to the other collection
     * @param EvaluationContext $context    The evaluation context
     *
     * @return Collection Single-item collection with boolean result (true if superset, false otherwise)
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

        // Any collection is a superset of an empty collection (vacuous truth)
        // "All zero items from other are in input" is always true
        if ($other->isEmpty()) {
            return Collection::single(true);
        }

        // Empty input cannot be a superset of a non-empty collection
        // If other has items but input is empty, those items can't be in input
        if ($input->isEmpty()) {
            return Collection::single(false);
        }

        $held = new ItemSet($this->getItemEquality($context));
        foreach ($input as $item) {
            $held->add($item);
        }

        foreach ($other as $item) {
            if ($held->find($item) === null) {
                return Collection::single(false);
            }
        }

        return Collection::single(true);
    }
}
