# 2. Restore rows instead of rolling back a transaction

**Problem.** Every scenario must start from the same data, and the user's data must survive.

**Options.**

1. Run each scenario inside a transaction and roll it back. Fast, but other processes cannot see the rows, and `afterCommit` code behaves differently.
2. `migrate:fresh` before each scenario. Clean, but slow, and it destroys the local data.
3. Create a separate database. Clean, but needs rights that local users often do not have, for example in Laravel Sail.
4. Read all rows before, and write back the ones that changed.

**Choice.** Option 4. It works the same for one process and for many. Foreign keys are handled by repeating the pass until nothing is left. The result is compared with the original, and a difference is an error.

**Cost.** All rows are read many times, so tables are limited to 10 000 rows. Changes made by other programs during the check are undone. If the process is killed, test rows stay.
