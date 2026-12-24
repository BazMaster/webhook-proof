# 5. What research changed

**Problem.** Is the idea useful, and what is missing in tools that exist?

**Similar tools (studied on 2026-12-23).** `mykholy/laravel-failurelab` 1.2.0 was installed and tried: it replays a callback, and the user writes what must stay true. It has no HTTP requests, signatures or processes. `d4mie/webhook-torture-chamber` (Node, read only) has similar scenarios, but the application must add special endpoints. `teamtnt/php-stripe-webhook-tester` (read only) sends old example events without a signature and returns the response. The scenarios are therefore not new. New here is the combination: the real route, real processes and an automatic comparison, with no assertions to write.

**Five open Laravel projects with Stripe.** Four were run in isolated containers, one was only read. No double charge or double credit was found in the four. In three of them, a forced failure in the middle followed by a retry left a customer who paid and got nothing. The authors will be told in private, so no names are given here. Four projects are not a statistic.

**Choice.**

- The failure scenario is as important as the duplicate one, and "fewer than expected" is a failure like "more than expected".
- Values are compared, not only the number of rows.
- HTTP codes are not the verdict: one project answered 500 and was right, another answered 200 and lost the credits.
- The cache lives through all deliveries of one scenario, because one project kept its "done" mark there.
- Jobs run before the comparison, and calls to the Stripe API are blocked and explained.

**Cost.** The name of the package promises "twice", while the error that was found most often is "lost". The README says both.
