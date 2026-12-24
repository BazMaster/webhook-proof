# Contributing

Bug reports, questions and small pull requests are welcome. For a bigger change, please open an issue first.

## Set up

You need only Docker. PHP, Composer, MySQL and PostgreSQL run in containers, and no ports are opened.

```bash
docker compose up -d --build
docker compose exec php composer update
docker compose exec php composer check
```

`composer check` runs the code style check, static analysis and all tests on MySQL. On PostgreSQL:

```bash
docker compose exec -e DB_CONNECTION=pgsql -e DB_HOST=pgsql php composer test
```

Another PHP version: `PHP_VERSION=8.5 docker compose up -d --build`.

## Try the command

`workbench/` is a small application with handlers that are wrong on purpose (`naive`, `broken`) and handlers that are right (`correct`, `cashier`, `spatie`, `plain`).

```bash
docker compose exec php vendor/bin/testbench migrate:fresh
docker compose exec php vendor/bin/testbench webhook:proof broken
docker compose exec php vendor/bin/testbench webhook:proof correct
```

## Rules

- A change of behaviour needs a test that fails without it.
- A wrong handler must fail, and a correct one must pass. If you add a scenario, show both.
- Never weaken a test or a rule to make it green.
- Use invented names and data only. No keys, not even test ones.
- Add a line to `CHANGELOG.md` if users will notice the change.
- Did you find an error in someone else's project with this tool? Tell its authors in private, not here.
