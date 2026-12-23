# 3. Processes wait for each other before writes

**Problem.** Four processes that start together still miss a race most of the time, because each one needs only a few milliseconds.

**Options.**

1. Repeat many times and hope. Slow, and the result changes from run to run.
2. Sleep before each write. Better, but fails when a process is slower than the pause.
3. Hold each process before write N until the others reach write N, finish, or two seconds pass.

**Choice.** Option 3. All processes finish their reads ("is this event new?") before any of them writes, which is exactly the bad moment. A handler with a correct lock is not blamed: the others wait for the lock, the time ends, and the first process goes on.

The processes see each other through small files in a temporary folder. This works with every database and needs no extra service.

**Cost.** About two seconds for a correct handler. A race that needs another order, for example after the first write of only one process, can still be missed.
