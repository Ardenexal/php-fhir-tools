<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Function;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\BundleEntryScope;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\Collection;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\EvaluationContext;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemSet;
use Ardenexal\FHIRTools\Component\FHIRPath\Exception\EvaluationException;
use Ardenexal\FHIRTools\Component\FHIRPath\Expression\ExpressionNode;

/**
 * repeat(projection: expression) : collection
 *
 * Applies the projection expression to each item in the collection and unions
 * the results with the current collection. This process repeats on the newly
 * added items until no more new items appear (fixed-point / transitive closure).
 *
 * An item equal (FHIRPath `=`) to one already found is not added or projected again,
 * so circular structures terminate.
 *
 * Spec reference: FHIRPath §5.3.13 (N1 draft) / §5.8 (some editions).
 *
 * @author FHIR Tools Contributors
 */
final class RepeatFunction extends AbstractFunction
{
    public function __construct()
    {
        parent::__construct('repeat');
    }

    /**
     * Execute the repeat function on the input collection.
     *
     * Applies the projection expression recursively to discover all reachable items
     * through transitive closure.
     *
     * @param Collection        $input      The input collection to start from
     * @param array<int, mixed> $parameters [0] = projection expression to apply recursively
     * @param EvaluationContext $context    The evaluation context
     *
     * @return Collection All items reachable through repeated application of the projection
     *
     * @throws EvaluationException If evaluator is not available or projection is not an expression
     */
    public function execute(Collection $input, array $parameters, EvaluationContext $context): Collection
    {
        // Expects exactly 1 parameter (the projection expression)
        $this->validateParameterCount($parameters, 1);
        if ($input->isEmpty()) {
            return Collection::empty();
        }

        $projection = $parameters[0];
        if (!$projection instanceof ExpressionNode) {
            throw new EvaluationException('repeat() requires an expression argument', 0, 0);
        }

        $evaluator = $context->getEvaluator();
        if ($evaluator === null) {
            throw new EvaluationException('Evaluator not available in context', 0, 0);
        }

        // Per spec: repeat(expr) returns only items produced by applying the projection,
        // NOT the original input. Start with empty result and use input as the first frontier.
        //
        // Output is deduplicated by value, as the spec requires. Traversal also tells origins apart:
        // two equal references in different Bundle entries can lead to different resources.
        $found    = new ItemSet($this->getItemEquality($context));
        $visited  = [];
        $origins  = [];
        $tracked  = false;
        $frontier = [];

        foreach ($input as $index => $item) {
            $frontier[] = [$item, $input->scopeAt($index)];
        }

        while ($frontier !== []) {
            $nextFrontier = [];

            foreach ($frontier as [$item, $scope]) {
                $itemContext = $context->withCurrentNode($item)->withBundleEntryScope($scope)->withVariable('this', $item);
                $projected   = $evaluator->evaluateWithContext($projection, $itemContext);

                foreach ($projected as $index => $projectedItem) {
                    $projectedScope = $projected->scopeAt($index);
                    $position       = $found->add($projectedItem);
                    $visit          = $position . $this->originKey($projectedScope);

                    $origins[$position][] = $projectedScope;
                    $tracked              = $tracked || $projectedScope !== null;

                    if (!isset($visited[$visit])) {
                        $visited[$visit] = true;
                        $nextFrontier[]  = [$projectedItem, $projectedScope];
                    }
                }
            }

            $frontier = $nextFrontier;
        }

        return Collection::from($found->items())->withScopes($tracked ? Collection::mergeOrigins($origins) : []);
    }

    /**
     * Key a Bundle entry by its position rather than its scope object. A projection that navigates
     * into `Bundle.entry` makes new scopes on each pass, so keying on those would never terminate.
     */
    private function originKey(?BundleEntryScope $scope): string
    {
        return $scope === null ? '' : '|' . $scope->path;
    }
}
