# Contributing

Thank you for considering a contribution to this project. Follow this guide to install the dependencies and run the same linters and tests that CI runs on your pull request. Run the section for each stack your change touches, from the repository root. To release a version, follow [`RELEASING.md`](RELEASING.md).

## PHP

Install the dependencies, then run the linters and the tests:

```bash
composer install
composer lint
composer test
```

To fix the PHP_CodeSniffer and Rector issues that the linters report, run `composer lint-fix`. To write a coverage report to `.logs/`, enable the PCOV or Xdebug extension and run `composer test-coverage`. Xdebug also needs `XDEBUG_MODE=coverage`.

### Run the database tests

The tests of `export db` and `check db` need a MySQL or MariaDB server, and are skipped without one. To run them:

1. Start a server:

   ```bash
   docker run --detach --name sanitizer-db --env MYSQL_ROOT_PASSWORD=root --publish 127.0.0.1:33060:3306 mysql:8.4
   ```

2. Run the tests as a user that can create databases and users:

   ```bash
   SANITIZER_TEST_DB_HOST=127.0.0.1 SANITIZER_TEST_DB_PORT=33060 SANITIZER_TEST_DB_PASSWORD=root composer test
   ```

3. Remove the server:

   ```bash
   docker rm --force sanitizer-db
   ```

`SANITIZER_TEST_DB_USER` sets the database user. Its default is `root`.

### Run the functional tests

These tests run the built PHAR on a real Drupal site and search the dump for personal data and credentials. They need the `gd` extension, and they install the site in a temporary directory. To run them:

1. Start a database server, as in [Run the database tests](#run-the-database-tests).
2. Build the PHAR:

   ```bash
   composer build
   ```

3. Run the tests:

   ```bash
   SANITIZER_TEST_DB_HOST=127.0.0.1 SANITIZER_TEST_DB_PORT=33060 SANITIZER_TEST_DB_PASSWORD=root composer test-functional
   ```

### Try the scenarios in the playground

To see what a change does to real rows, run a scenario of the [playground](playground/README.md). It fills a small database, exports it and shows the rows before and after:

```bash
php playground/drupal-preset/run.php
```

CI runs every scenario. To run the same tests, start Docker and run:

```bash
SANITIZER_TEST_PLAYGROUND=1 ./vendor/bin/phpunit --no-coverage --group playground
```

The tests use a server of their own, and remove it and `playground/output/` at the end.

### Run the benchmark

The benchmark compares the time and the peak memory of `export db`, `mysqldump` and the streaming export in `src/Database/Dump/` on a 10 GB database. It runs in Docker and needs about 25 GB of free disk space and 4 GB of free memory. Stop other programs first, because they change the times.

To run the benchmark:

1. Fill the database with made-up data. The data is the same every time:

   ```bash
   docker compose --file tests/benchmark/compose.yml run --rm benchmark fill
   ```

   For a quick trial, add `--size=0.5` to create about 0.5 GB.

2. Make each dump 3 times and print the median results as a table:

   ```bash
   docker compose --file tests/benchmark/compose.yml run --rm benchmark measure
   ```

3. Remove the database:

   ```bash
   docker compose --file tests/benchmark/compose.yml down --volumes
   ```

The `Benchmark` workflow runs `fill` and `measure` on a GitHub-hosted runner in about 15 minutes. It runs on every pull request that changes the benchmark. To start it yourself, open **Actions > Benchmark** and click **Run workflow**. The table is in the summary of the run.

When the numbers change, update them in `README.md` and in `spec/spec-sanitizer.html`.

## Submit a change

Follow these rules for every pull request:

- Open the pull request against `main`.
- Add tests with every feature and every bug fix. A test for a bug fix fails without the fix.
- Make every check on the pull request pass. The `main` branch ruleset blocks the merge until they do.

The checks come from these workflows:

- `Test PHP`
- `Audit`, which scans the code with CodeQL

To report a security issue, follow [`SECURITY.md`](SECURITY.md) instead of opening a pull request.

## Maintain the project

Only the project's maintainers need the steps in this section.

### Update gdpr-dump

`composer.json` pins `smile/gdpr-dump` to a commit on the `5.x` branch of [the fork](https://github.com/AlexSkrypnyk/gdpr-dump). Renovate doesn't update this pin. To move it to the latest commit, run the following command with `COMMIT` replaced by the full commit hash:

```bash
composer require "smile/gdpr-dump:5.x-dev#COMMIT" --with-all-dependencies
```

### Update from the template

To pull the latest infrastructure from the Scaffold template into this project, ask Claude Code to "update scaffold". Claude Code follows the instructions in [`AGENTS.md`](AGENTS.md).

### Configure the GitHub repository

To apply the Scaffold repository settings, labels, security settings and rulesets to this project's GitHub repository, run the following command in the project's root directory:

```bash
curl -fsSL https://getscaffold.dev/install.sh | bash -s -- github
```

The command needs [GitHub CLI](https://cli.github.com) and a GitHub token in `SCAFFOLD_GITHUB_TOKEN`. The [GitHub repository setup](https://getscaffold.dev/github) page lists the permissions the token needs.

After the repository is configured, follow [Harden your project](https://getscaffold.dev/harden) for the security steps that only the project's owner can take, such as earning the OpenSSF Best Practices badge.
