<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\Collection;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemSet;

/**
 * isDistinct() : Boolean
 *
 * Returns true if all items in the collection are distinct (no duplicates).
 * Returns true for empty collections and single-item collections.
 *
 * Items are duplicates when FHIRPath `=` holds for them, as in distinct().
 *
 * @author FHIR Tools Contributors
 */
final class IsDistinctFunction extends AbstractFunction
{
    public function __construct()
    {
        parent::__construct('isDistinct');
    }

    /**
     * Execute the isDistinct check on the input collection.
     *
     * Checks if all items in the collection are unique (no duplicates). Returns true
     * for empty or single-item collections.
     *
     * @param Collection        $input      The input collection to check
     * @param array<int, mixed> $parameters No parameters expected (empty array)
     * @param EvaluationContext $context    The evaluation context
     *
     * @return Collection Single-item collection with boolean result (true if distinct, false otherwise)
     */
    public function execute(Collection $input, array $parameters, EvaluationContext $context): Collection
    {
        // Expects 0 parameters (no parameters for isDistinct)
        $this->validateParameterCount($parameters, 0);

        // Empty or single-item collections are trivially distinct
        // (You can't have duplicates if there's 0 or 1 items)
        if ($input->isEmpty() || $input->isSingle()) {
            return Collection::single(true);
        }

        $seen = new ItemSet($this->getItemEquality($context));

        foreach ($input as $item) {
            if ($seen->find($item) !== null) {
                return Collection::single(false);
            }

            $seen->add($item);
        }

        return Collection::single(true);
    }
}
