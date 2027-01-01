---
description: Tree navigation and utility functions.
icon: sitemap
---

# Tree Navigation & Utility

## Tree navigation

| Function | Description | Example |
|----------|-------------|---------|
| `children()` | Returns all direct child nodes of each input item. | `Patient.children()` |
| `descendants()` | Returns all descendant nodes recursively (like `repeat(children())`, but it keeps equal nodes). | `Patient.descendants()` |
| `repeat(projection)` | Applies the projection repeatedly, adding results until no new items appear (transitive closure). An item equal to one already found is not added again, so cycles end. | `Questionnaire.repeat(item)` |

## Utility

| Function | Description | Example |
|----------|-------------|---------|
| `trace(name [, projection])` | Logs diagnostic output and returns the input unchanged. | `Patient.name.trace('names').given` |
| `defineVariable(name [, projection])` | Binds `%name` to the projection, or to the input when there is none, and returns the input unchanged. | `name.defineVariable('n', first()).select(%n.family)` |
| `aggregate(aggregator [, init])` | Reduces a collection to a single value; exposes `$this`, `$index`, and `$total`. | `value.aggregate($this + $total, 0)` |
| `iif(condition, ifTrue [, ifFalse])` | Conditional expression; returns `ifTrue` when the condition is true, otherwise `ifFalse`. | `iif(active, 'yes', 'no')` |
| `sort([key, ...])` | Sorts by natural order, or by one or more projection keys (use unary `-` for descending). | `name.given.sort()` / `item.sort(-priority)` |

### Variables

`defineVariable()` comes from FHIRPath 3.0, where it is for trial use. It works for every FHIR version.
Use it to reach an outer element from inside a nested `select()`:

```
group.select(
  defineVariable('grp').element.select(
    %grp.source & '#' & code
  )
)
```

* The variable can be read in the rest of the chain, including inside later function arguments.
* It ends with the operand, index or function argument it was defined in, so
  `defineVariable('a', 1) | %a` fails. The left side of `is` and `as` is the exception: a variable
  defined there stays readable, as it does after `.is()` and `.as()`.
* The projection starts from the whole input collection, so `first()` is the first input item. `$this`
  and `$index` keep the caller's values, and so do arguments of functions inside the projection: in
  `name.defineVariable('n', given.combine(id))`, `id` is the patient's.
* A name cannot be defined again while it is still visible. Doing so, or using the name of a built-in
  such as `%resource` or of a constant you supplied, throws an `EvaluationException`. Separate operands
  and arguments can each define the same name.

{% hint style="warning" %}
A variable defined inside parentheses stays readable after them, as in
`(defineVariable('a', 'x')).select(%a)`. The specification does not settle this, and the HL7 Java
validator rejects it, so avoid it in invariants you publish.
{% endhint %}

{% hint style="info" %}
`trace()` writes to a PSR-3 logger when one is configured via
`FHIRPathEvaluator::setLogger()`, otherwise it falls back to PHP's `error_log()`.
{% endhint %}
