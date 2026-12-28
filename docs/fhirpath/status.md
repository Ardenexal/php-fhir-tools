---
description: Implementation status, conformance test coverage, and known issues.
icon: list-check
---

# Implementation Status & Known Issues

The FHIRPath component implements the core of the FHIRPath 2.0 language — a complete
lexer, parser, and evaluator — plus a large library of built-in functions and the FHIR R4
FHIRPath extensions. It is a partial implementation: most everyday navigation, filtering,
and conversion expressions work, while a small number of spec edge cases remain open.

## What's implemented

* **Operators** — arithmetic, comparison, equivalence (`~` / `!~`), logical, string
  concatenation, union, membership, and type (`is` / `as`). See
  [Expressions & Operators](expressions.md).
* **Functions** — a broad library spanning existence, filtering, subsetting, string, math,
  date/time, type, tree navigation, utility, combining, type conversion, FHIR-specific, and
  precision/boundary categories. The full, code-verified list is in the
  [Function Reference](functions/README.md).
* **Language features** — path navigation, indexing, function calls, literals (including
  date/time and quantity), collection literals `{}`, external constants (`%context` …),
  reserved identifiers (`$this`, `$index`, `$total`), and expression compilation/caching.

{% hint style="info" %}
Treat the [Function Reference](functions/README.md) as the authoritative inventory of registered
functions rather than a fixed count.
{% endhint %}

## Known issues

{% hint style="warning" %}
* **Semantic validation** — the parser does not reject every ambiguous expression that the spec
  requires parentheses for (e.g. constructs like `1 > 2 is Boolean`).
{% endhint %}

{% hint style="info" %}
The `FunctionRegistry` is a singleton, which historically caused intermittent static-state
leakage between test suites. The registry now exposes a `reset()` method (used in test teardown)
to clear that state, mitigating the previously reported flakiness.
{% endhint %}

## Specification conformance

The component runs the official FHIR FHIRPath specification test cases for R4 and R5, loaded from the
`fhir/fhir-test-cases` package. The `conformsTo()` cases of both releases are skipped, because the suite
sets up no profile validator. The other R4 cases pass. The other R5 cases that do not pass yet are
listed, with the reason for each, in `R5_KNOWN_GAPS` in `FHIRPathSpecificationTest`.

{% hint style="info" %}
Exact pass/fail/skip counts shift as work continues, so they are intentionally not quoted here.
Run the spec suite locally to get current numbers.
{% endhint %}
