# 6. The JSON output has its own names and a version

**Problem.** CI jobs need a result that a program can read. Such a format is hard to change later.

**Options.**

1. A known format, such as JUnit XML. CI systems can show it, but it has no place for "check this" and "not checked".
2. Print the internal objects as they are. Every change of the code would change the format.
3. A small format of our own, written in one class, with a version number.

**Choice.** Option 3: `src/Console/JsonOutput.php`. All keys are always present, also when the check could not be done, so a script needs no special cases. The names of the statuses are written there and not taken from the enum.

Text from `echo` and `dump()` in the user's code is dropped, because it would break the JSON. A scenario that the user skipped has its own status, so CI can find an `only()` that was left in by mistake.

**Cost.** CI systems do not show this format by themselves. If the process is stopped in the middle, there is no JSON, so scripts must look at the exit code first.
