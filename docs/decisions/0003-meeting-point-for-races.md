# 3. Processes wait for each other before writes

**Problem.** Four processes that start together still miss a race most of the time, because each one needs only a few milliseconds.

**Options.**

1. Repeat many times and hope. Slow, and the result changes from run to run.
2. Sleep before each write. Better, but fails when a process is slower than the pause.
3. Hold each process before write N until the others reach write N, finish, or two seconds pass.

**Choice.** Option 3, and more rounds, because the first one hides an error: when all processes also *read* the balance together, `balance = balance + 20` gives the right total by accident.

- Together: before write N each process waits for the others. All have asked "is this event new?" before any of them writes.
- One by one: one process is held before a query, another one does all of its work, and then the first goes on. This is repeated for up to 9 places, which is every place in a handler with 10 queries. Holding several processes at different places in one round was tried and is not reliable: they change the data before the others have read it.

A handler with a correct lock is not blamed: the others wait for the lock, the time ends, and the first process goes on. The processes see each other through small files in a temporary folder.

A process waits in vain only once, for at most two seconds, so that a short `Cache::lock()` does not expire because of the tool.

**Cost.** About one second for each place, and up to two more for a handler with a lock. In a handler with many queries some places are not tried.
