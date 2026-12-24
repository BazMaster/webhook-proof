# Roadmap

## 0.2

- More example events, and a way to load an event saved by the Stripe CLI.
- Compare several database connections.
- Stop a process for real (kill it) in addition to the exception.
- Report an event in "out of order" that finds no row and changes nothing.
- Forget a signed-in user between two deliveries, and put the session of the user's own test back after a check.
- Output as JSON for CI.
- Concurrent delivery of *different* events, such as `paid` and `refunded` at once.

## 1.0

- A stable API and a list of supported Laravel versions.
- Other payment services, starting with the most requested one.
- A real queue between the request and the job.

## To decide from feedback

- Is the pause before writes long enough for real handlers?
- Which table names should be treated as logs?
- Should "check this" fail in CI by default?
- Is `given()` easy to write for a big application, or is a recorded database state better?

## Not planned

A dashboard and a cloud service.
