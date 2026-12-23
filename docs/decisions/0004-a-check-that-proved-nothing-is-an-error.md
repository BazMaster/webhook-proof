# 4. A check that proved nothing is an error

**Problem.** A handler that does not find its customer usually answers 200 and does nothing. All scenarios would then be green.

**Options.**

1. Report a pass with a warning. Warnings are not read in CI.
2. Stop with an error and explain what is missing.

**Choice.** Option 2. Exit code 2 is used when the event is refused, nothing changes, the Stripe API is needed, or the concurrent scenario cannot run. In a test, `assertSafe()` fails, and the user can accept the gap with `withoutConcurrency()`.

Cases that only a person can judge, such as a second row in a log table, are "check this" and do not fail unless `strict()` is used.

**Cost.** The first run often ends with a message instead of a result, because the user must first create rows in `given()`.
