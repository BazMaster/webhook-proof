# 1. Compare with a learned result

**Problem.** The tool must know what the right database state is, without assertions written by the user.

**Options.**

1. Count new rows after a duplicate. Simple, but misses `balance + 100`, and every log row looks like an error.
2. Let the user write the expected state. Exact, but nobody writes it for all scenarios.
3. Deliver the event normally, and use that state as the expected one.

**Choice.** Option 3. The event is delivered twice from the same start, the second time with a new id and a clock one day ahead. What differs between the two runs is noise and is not compared. Columns with times are compared with a tolerance of 36 hours, so a subscription that is extended twice is still found.

**Cost.** One more delivery and one second of waiting for each check. Errors in columns with random values are not found. If a single normal delivery is already wrong, the tool cannot know.
