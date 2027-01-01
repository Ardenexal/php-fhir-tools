<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\Collection;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemSet;

/**
 * Returns the collection with each item once, by FHIRPath `=`.
 *
 * @author FHIR Tools Contributors
 */
class DistinctFunction extends AbstractFunction
{
    public function __construct()
    {
        parent::__construct('distinct');
    }

    public function execute(Collection $input, array $parameters, EvaluationContext $context): Collection
    {
        $this->validateParameterCount($parameters, 0);

        if ($input->isEmpty()) {
            return Collection::empty();
        }

        $distinct = new ItemSet($this->getItemEquality($context));
        $origins  = [];
        $tracked  = $input->getScopes() !== [];

        foreach ($input as $index => $item) {
            $position = $distinct->add($item);
            if ($tracked) {
                $origins[$position][] = $input->scopeAt($index);
            }
        }

        return Collection::from($distinct->items())->withScopes(Collection::mergeOrigins($origins));
    }
}
