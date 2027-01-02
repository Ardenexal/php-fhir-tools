---
description: Date and time functions.
icon: clock
---

# Date & Time

Functions that provide the current date/time or convert a quantity to a time unit, and arithmetic on dates
and times.

| Function | Description | Example |
|----------|-------------|---------|
| `now()` | Returns the current date and time as a DateTime. | `now()` |
| `today()` | Returns the current date as a Date. | `Patient.birthDate < today()` |
| `timeOfDay()` | Returns the current time of day as a Time. | `timeOfDay()` |
| `toMilliseconds()` | Converts a time-valued quantity to milliseconds. | `(1 's').toMilliseconds()` → `1000` |
| `toSeconds()` | Converts a time-valued quantity to seconds. | `(2 'min').toSeconds()` → `120` |

## Date arithmetic

Add a duration to a date, dateTime or time with `+`, or subtract one with `-`. The result has the
precision of the value and keeps its time zone offset.

| Value | Units it takes | Example |
|-------|----------------|---------|
| Date | years, months, weeks, days | `@2026-01-31 + 1 month` → `2026-02-28` |
| DateTime | any of these, and hours, minutes, seconds, milliseconds | `@2026-01-01T13:00:00 + 30 minutes` → `2026-01-01T13:30:00` |
| Time | hours, minutes, seconds, milliseconds | `@T23:30:00 + 1 hour` → `T00:30:00` |

* The result is a Date, DateTime or Time. In PHP it is a `FHIRPathDate`, `FHIRPathDateTime` or `FHIRPathTime`,
  and `getValue()` returns its text.
* Any other unit throws an `EvaluationException`.
* Only seconds and milliseconds use their decimal part: `7.9 days` counts as 7.
* An amount finer than the value is converted to its precision first, with 365 days to a year and 30 days
  to a month, and the rest is dropped: `@2014 + 24 months` → `2016`, `@2026-02 + 4 weeks` → `2026-02`.
* A result outside the years 0001 to 9999 is empty.
* A date in a raw array, or the text that `toDate()` returns, has no type, so hours added to it are ignored
  instead of refused.

{% hint style="info" %}
Conversion functions for parsing strings into dates and times — `toDate()`,
`toDateTime()`, `toTime()` and their `convertsTo*()` companions — live under
[Type Conversion & Checking](types.md).
{% endhint %}
