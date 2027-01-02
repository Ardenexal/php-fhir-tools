<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Sdc\Populate;

use Ardenexal\FHIRTools\Component\Models\R4\Enum\IssueSeverity;
use Ardenexal\FHIRTools\Component\Models\R4\Enum\IssueType;
use Ardenexal\FHIRTools\Component\Sdc\FHIRQuestionnairePopulateService;

/**
 * Coerces an expression result to the FHIR datatype an answer of a given `Questionnaire.item.type`
 * requires, emitting an `OperationOutcome` issue (via the supplied {@see PopulateModelFactory}) for every
 * empty, mismatched, or unsupported case rather than dropping a value silently.
 *
 * Strict-by-source-datatype for complex items (`quantity`/`reference`/`attachment`): the expression must
 * already resolve to the target datatype object; a bare scalar is a mismatch, never a silent coercion.
 *
 * `choice`/`open-choice` gets one narrow, deterministic exception: a bare scalar (e.g. a FHIR `code`
 * element such as `Patient.gender`) is promoted to the matching `Coding` when it equals the `code` of one
 * of the item's own declared `answerOption` entries. This is not "guessing" a datatype — it is an exact
 * match against a value the Questionnaire author already enumerated — so it does not weaken strictness
 * for `answerValueSet`-bound items (no fixed option list to match against) or for the other complex
 * types. Extracted from {@see FHIRQuestionnairePopulateService}; behaviour otherwise unchanged.
 *
 * @internal implementation detail of the `Sdc` population path; not part of the public API
 */
final class AnswerValueCoercer
{
    /**
     * @param FhirPrimitiveReader $primitives reads primitive-wrapper-or-scalar values off deserializer-origin
     *                                        models; shared with the populate service so both read primitives identically
     */
    public function __construct(
        private readonly FhirPrimitiveReader $primitives = new FhirPrimitiveReader(),
    ) {
    }

    /**
     * Coerce an evaluated expression result to the answer value for an item of type `$itemType`, or null
     * (with an issue recorded) when the value is empty, mismatched, or the type is unsupported.
     *
     * @param list<object> $issues
     * @param list<object> $answerOptions the item's own declared `answerOption` list (each a version's
     *                                    `QuestionnaireItemAnswerOption`; empty for `answerValueSet`-bound
     *                                    or non-choice items); used only to promote a bare
     *                                    `choice`/`open-choice` scalar to its matching `Coding`
     */
    public function coerce(?string $itemType, mixed $value, string $linkId, PopulateModelFactory $factory, array &$issues, array $answerOptions = []): mixed
    {
        $scalar = $this->primitives->stringify($value);

        // An item with no declared type has no coercion target; handling it here also narrows $itemType to a
        // non-null string for every case below (so the temporal branch can pass it as a plain string).
        if ($itemType === null) {
            return $this->unsupportedTypeIssue(null, $linkId, $factory, $issues);
        }

        switch ($itemType) {
            case 'string':
            case 'text':
                if ($this->primitives->isEmptyString($value)) {
                    // A FHIR `string` must be non-empty (min length 1), so an empty-string result is not a
                    // type mismatch — it is simply "not answered". Emit an information issue (parity with the
                    // empty-`initialExpression` branch), never a misleading incompatible-type warning.
                    $issues[] = $factory->issue(
                        IssueSeverity::information->value,
                        IssueType::informationalnote->value,
                        \sprintf("initialExpression for item '%s' produced an empty string; item left unanswered.", $linkId),
                    );

                    return null;
                }

                return $scalar !== null ? $factory->stringValue($scalar) : $this->mismatch($itemType, $linkId, $factory, $issues);
            case 'url':
                return $scalar !== null ? $factory->uriValue($scalar) : $this->mismatch($itemType, $linkId, $factory, $issues);
            case 'boolean':
                return \is_bool($value) ? $value : $this->mismatch($itemType, $linkId, $factory, $issues);
            case 'integer':
                if (\is_int($value)) {
                    return $value;
                }

                return \is_string($scalar) && $this->primitives->isIntegerString($scalar) ? (int) $scalar : $this->mismatch($itemType, $linkId, $factory, $issues);
            case 'decimal':
                // The `decimal` answer variant is a raw string (→ `valueDecimal`), distinct from the
                // `StringPrimitive` `string` variant (→ `valueString`).
                return $scalar !== null && is_numeric($scalar) ? $scalar : $this->mismatch($itemType, $linkId, $factory, $issues);
            case 'date':
            case 'dateTime':
            case 'time':
                return $scalar !== null
                    ? $this->coerceTemporal($itemType, $scalar, $linkId, $factory, $issues)
                    : $this->mismatch($itemType, $linkId, $factory, $issues);
            case 'choice':
            case 'open-choice':
            case 'coding':
                if (\is_object($value)) {
                    return $this->complexAnswer($value, 'Coding', $itemType, $linkId, $factory, $issues);
                }

                // `coding` is the R5 name for the R4 `choice`/`open-choice` types.
                $promoted = $this->promoteToOptionCoding($value, $answerOptions);

                return $promoted ?? $this->mismatch($itemType, $linkId, $factory, $issues);
            case 'quantity':
                return $this->complexAnswer($value, 'Quantity', $itemType, $linkId, $factory, $issues);
            case 'reference':
                return $this->complexAnswer($value, 'Reference', $itemType, $linkId, $factory, $issues);
            case 'attachment':
                // Strict-by-source-datatype (matching the reference engine): the expression must already
                // resolve to the right FHIR datatype OBJECT (`Quantity`/`Reference`/`Attachment`). The
                // answer choice normalizer maps the object's class to the correct `value[x]` key, so the
                // object is passed through intact. A bare scalar, or an object of another datatype, is a
                // mismatch (the engine rejects it), never silently coerced. There is no fixed, per-item
                // option list to match a bare scalar against for these types (unlike `choice`'s
                // `answerOption`), so no promotion path exists here.
                return $this->complexAnswer($value, 'Attachment', $itemType, $linkId, $factory, $issues);
            default:
                return $this->unsupportedTypeIssue($itemType, $linkId, $factory, $issues);
        }
    }

    /**
     * The item's own declared `answerOption` list, filtered to actual option objects — the shape
     * {@see self::coerce()}'s `$answerOptions` parameter expects. Empty for `answerValueSet`-bound or
     * non-choice items (or one with no/malformed `answerOption` property). Shared by every caller that
     * builds `$answerOptions` for `coerce()` (`FHIRQuestionnairePopulateService`, `ObservationSelector`)
     * so the same filtering can't drift between them.
     *
     * @return list<object>
     */
    public static function answerOptionsFrom(object $item): array
    {
        $answerOptions = [];
        foreach (\is_array($item->answerOption ?? null) ? $item->answerOption : [] as $option) {
            if (\is_object($option)) {
                $answerOptions[] = $option;
            }
        }

        return $answerOptions;
    }

    /**
     * Promote a bare scalar (e.g. a FHIR `code` primitive like `Patient.gender`) to the `Coding` of the
     * `answerOption` entry whose `valueCoding.code` it exactly matches, or null when it matches none (or
     * there is nothing to match against — an `answerValueSet`-bound item has no `answerOption` list).
     *
     * Returns the option's own `Coding` instance directly: the Questionnaire author already declared its
     * `system`/`display`, so there is nothing to construct — only to select.
     *
     * @param list<object> $answerOptions
     */
    private function promoteToOptionCoding(mixed $value, array $answerOptions): ?object
    {
        $scalar = $this->primitives->stringify($value);
        if ($scalar === null) {
            return null;
        }

        foreach ($answerOptions as $option) {
            if (!property_exists($option, 'value')) {
                continue;
            }

            $optionValue = $option->value ?? null;
            if (!\is_object($optionValue) || !property_exists($optionValue, 'code')) {
                continue;
            }

            $code = $this->primitives->stringify($optionValue->code ?? null);
            if ($code !== null && $code === $scalar) {
                return $optionValue;
            }
        }

        return null;
    }

    /**
     * Pass a complex answer through when it is an object of the expected FHIR datatype, or record a
     * mismatch. The check is by class basename up the parent chain, so it is version-agnostic and accepts
     * datatype specialisations (`Age`, `Duration`, ... are `Quantity` subclasses).
     *
     * @param list<object> $issues
     */
    private function complexAnswer(mixed $value, string $expected, string $itemType, string $linkId, PopulateModelFactory $factory, array &$issues): ?object
    {
        if (\is_object($value)) {
            for ($class = $value::class; $class !== false; $class = get_parent_class($class)) {
                $pos = strrpos($class, '\\');
                if (($pos !== false ? substr($class, $pos + 1) : $class) === $expected) {
                    return $value;
                }
            }
        }

        return $this->mismatch($itemType, $linkId, $factory, $issues);
    }

    /**
     * Record that an item type has no answer coercion yet (or the item declares no type) as a warning, and
     * return null (no answer). Shared by the null-type guard and the switch default so both report the same
     * "not yet supported" message.
     *
     * @param list<object> $issues
     */
    private function unsupportedTypeIssue(?string $itemType, string $linkId, PopulateModelFactory $factory, array &$issues): null
    {
        $issues[] = $factory->issue(
            IssueSeverity::warning->value,
            IssueType::processingfailure->value,
            \sprintf(
                "initialExpression for item '%s' produced a value for item type '%s', whose answer "
                . 'coercion is not yet supported; the answer was skipped.',
                $linkId,
                $itemType ?? '(none)',
            ),
        );

        return null;
    }

    /**
     * Wrap a scalar into a temporal primitive (`date`/`dateTime`/`time`), reporting a mismatch when the
     * scalar cannot be parsed as that FHIR temporal type.
     *
     * @param list<object> $issues
     */
    private function coerceTemporal(string $itemType, string $scalar, string $linkId, PopulateModelFactory $factory, array &$issues): mixed
    {
        if ($itemType === 'time') {
            // FHIRPath writes a time with a leading T, which a FHIR time does not have
            $scalar = ltrim($scalar, 'T');

            // and allows one without seconds, which FHIR does not
            if (preg_match('/^\d{2}:\d{2}:\d{2}/', $scalar) !== 1) {
                return $this->mismatch($itemType, $linkId, $factory, $issues, \sprintf('value "%s" is not a valid time', $scalar));
            }
        }

        try {
            return match ($itemType) {
                'date'     => $factory->dateValue($scalar),
                'dateTime' => $factory->dateTimeValue($scalar),
                default    => $factory->timeValue($scalar),
            };
        } catch (\Throwable) {
            return $this->mismatch($itemType, $linkId, $factory, $issues, \sprintf('value "%s" is not a valid %s', $scalar, $itemType));
        }
    }

    /**
     * Record a coercion mismatch as a warning and return null (no answer). Centralises the
     * "observable, not silent" discipline for every failed coercion branch.
     *
     * @param list<object> $issues
     */
    private function mismatch(?string $itemType, string $linkId, PopulateModelFactory $factory, array &$issues, ?string $detail = null): null
    {
        $issues[] = $factory->issue(
            IssueSeverity::warning->value,
            IssueType::processingfailure->value,
            \sprintf(
                "initialExpression for item '%s' produced a value incompatible with item type '%s'%s; the answer was skipped.",
                $linkId,
                $itemType ?? '(none)',
                $detail !== null ? ' (' . $detail . ')' : '',
            ),
        );

        return null;
    }
}
