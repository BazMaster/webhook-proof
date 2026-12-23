# AGENTS.md

Instructions for every AI agent working in this repository. `CLAUDE.md` only imports this file, so edit the rules here.

## Project

Webhook Proof is a Laravel package that checks with one command whether a webhook handler can charge or credit a customer twice. It replays events as duplicates, out of order, after a failure and at the same time, then compares the database.

**Stack:** PHP 8.3+, Laravel 12 and 13, Orchestra Testbench, MySQL and PostgreSQL in Docker.

**Out of scope for v0.1.0:** a dashboard, a cloud service, payment providers other than Stripe.

## Start of every session

1. If `.local/PROMPT.md` exists, read it. It holds the owner's goal, permissions and limits, and it wins over this file if they conflict.
2. Read `docs/PROGRESS.md` and `docs/PLAN.md` if they exist, then check `git status` and the last commits.
3. Continue from the next unfinished step. Do not restart finished work.

## Commands

PHP and Composer run in Docker, not on the host. Keep this table correct.

| Task | Command |
|---|---|
| Start the project | `docker compose up -d --build`, then `docker compose exec php composer update` |
| Run all tests | `docker compose exec php vendor/bin/phpunit` (PostgreSQL: add `-e DB_CONNECTION=pgsql -e DB_HOST=pgsql` before `php`) |
| Run one test | `docker compose exec php vendor/bin/phpunit --filter=name_of_test` |
| Static analysis and types | `docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G` |
| Code style | `docker compose exec php vendor/bin/pint` |
| Run the command | `docker compose exec php vendor/bin/testbench migrate:fresh`, then `... vendor/bin/testbench webhook:proof broken` |

Host ports: use only 8130-8139.

## Rules specific to this project

- The command changes data. It must run only in the `testing` and `local` environments and refuse any database that may be a production one. This refusal must be tested.
- Never use live keys and never send requests to external services.
- Test simultaneous events with separate processes and a real database, not in-memory SQLite.
- A new row is not always a bug. Let users exclude log tables, and report unclear cases as "check this", not as a failure.
- Keep two handlers in `workbench/`: a broken one that must fail and a correct one that must pass.
- Every failure message links to a page that explains the fix.
- Say in the README that a green result does not prove full safety.
- Run third-party projects only in isolated containers.
- Never publish a bug found in someone else's project, including in issues, docs and commits here.

## Code

- Write simple, readable code. A person must be able to explain every part of it.
- Use strict types in PHP and strict mode in TypeScript.
- Check library APIs in the official documentation for the installed version, not from memory.
- Add a dependency only when the project is clearly worse without it.
- Record important choices in `docs/decisions/`: problem, options, choice, cost. Keep each under 30 lines.

## Tests

- Test behaviour, not implementation details. Make sure an important test fails when the code is broken.
- Tests must not call live external services.
- Never weaken a test, a type or a static analysis rule only to get a green result.
- Before calling a task done, run the tests, static analysis and code style, and try the change in the running project.

## Working with several agents

- One lead agent owns the plan, the architecture, merging and the final check.
- Run at most three agents at once, only on independent tasks. Two agents never edit the same files. For parallel code use separate worktrees in `.local/worktrees/`.
- Give each agent a goal, its files, its limits, acceptance criteria and a check command.
- An agent's report is not proof. Review the diff and run the checks before merging.
- Code is reviewed by an agent that did not write it.

## Git

- Work in branches. Merge to `main` only when every CI check is green.
- Keep commits small, with messages that explain why.
- Never rewrite history that has been pushed.
- Commit with the author already configured in this repository. Do not change it.

## This repository is public

- Never commit `.env` files, keys, tokens, personal data, real customer data or anything from `.local/`.
- Check the staged diff for secrets before every commit.
- Use invented names and data only.
- Put a number in the README only if it can be reproduced: give the command, the conditions and the date.
- State limitations honestly. Never invent users, reviews or statistics.

## Keep these files current

| File | Purpose |
|---|---|
| `docs/PLAN.md` | Scope, architecture, stages, tasks and acceptance criteria |
| `docs/PROGRESS.md` | Done and verified, in progress, next step. Update after every task |
| `docs/ROADMAP.md` | What comes after the prototype |
| `CHANGELOG.md` | Changes that users will notice |

Documentation, code and commits are in simple English.
