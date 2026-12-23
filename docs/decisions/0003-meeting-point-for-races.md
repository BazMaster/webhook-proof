# 3. Processes wait for each other before writes

**Problem.** Four processes that start together still miss a race most of the time, because each one needs only a few milliseconds.

**Options.**

1. Repeat many times and hope. Slow, and the result changes from run to run.
2. Sleep before each write. Better, but fails when a process is slower than the pause.
3. Hold each process before write N until the others reach write N, finish, or two seconds pass.

**Choice.** Option 3, and a second round, because the first one hides an error: when all processes also *read* the balance together, `balance = balance + 20` gives the right total by accident.

- Together: before write N each process waits for the others. All have asked "is this event new?" before any of them writes.
- One by one: two processes stop before their first write, the others one and two reads earlier. Then they finish in turn. The later ones act on old answers, but read a fresh balance.

A handler with a correct lock is not blamed: the others wait for the lock, the time ends, and the first process goes on. The processes see each other through small files in a temporary folder.

**Cost.** Several seconds for a handler with a lock. More than 4 processes or a dangerous moment much earlier than the first write can still be missed.
