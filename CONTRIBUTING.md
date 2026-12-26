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

These tests run the built PHAR on a real Drupal site. They search the dump for personal data and credentials, and check that the pages of the sanitized site show the dummy images. They need the `gd` extension, and they install the site in a temporary directory. To run them:

1. Start a database server, as in [Run the database tests](#run-the-database-tests).
2. Build the PHAR:

   ```bash
   composer build
   ```

3. Run the tests:

   ```bash
   SANITIZER_TEST_DB_HOST=127.0.0.1 SANITIZER_TEST_DB_PORT=33060 SANITIZER_TEST_DB_PASSWORD=root composer test-functional
   ```

### Try the playground

To see what a change does to rows or files, run a scenario of the [playground](playground/README.md):

```bash
playground/drupal-preset.sh
```

The `Playground` CI job runs every scenario and fails if one of them ends with an error.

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

### Compare the performance of a change

The `Compare performance` workflow shows whether a pull request makes `export db` or `check db` faster or slower. It runs when a pull request changes the code, the presets, the dependencies or the benchmarks.

The workflow measures the base and the pull request in turns, on the same machine and the same databases. It measures both with the PHPBench benchmarks of the pull request. The table is in the summary of the run and in a comment on the pull request. A pull request from a fork gets only the summary.

The job fails when a benchmark is more than 10% slower or uses more than 5% more memory. To read a row of the table:

- **Time** is the median of 10 rounds. If only 1 row is slower and your change doesn't explain it, run the job again.
- **Peak memory** is almost the same in every run, so even a small change is real.
- **`new`** means that the benchmark has no result on the base, for example because the base doesn't have the code that it measures.
- **Small** shows the fixed cost of a run, **medium** an ordinary site and **large** the cost per row.

If you accept a regression, merge the pull request. The next one is compared with the new `main`.

After each merge, the workflow adds the numbers of `main` to the `Performance benchmarks` issue. Those numbers come from different machines, so use them only as a trend.

To compare 2 other revisions, open **Actions > Compare performance**, click **Run workflow** and enter a branch, a tag or a commit for each.

To compare your change with `main` on your own machine:

1. Start the database server:

   ```bash
   docker compose --file tests/benchmark/compose.yml up --detach --wait database
   ```

   The server uses port 33470. To use another port, set `BENCHMARK_PORT`.

2. Set the connection:

   ```bash
   export SANITIZER_DB_HOST=127.0.0.1 SANITIZER_DB_PORT=33470 SANITIZER_DB_USER=root SANITIZER_DB_PASSWORD=root
   ```

3. Create databases of 10 MB, 200 MB and 1 GB:

   ```bash
   php tests/benchmark/benchmark.php prepare
   ```

   For a quick trial, add `--scale=0.1` to make each one 10 times smaller.

4. Check out `main` next to your clone and install its dependencies:

   ```bash
   git worktree add --detach ../sanitizer-base main
   composer install --working-dir=../sanitizer-base
   ```

5. Compare the 2 directories:

   ```bash
   php tests/benchmark/benchmark.php compare --base=../sanitizer-base
   ```

   To run only some benchmarks, add a part of their class or method name, such as `--filter=ConverterBench`. The converters need no database.

6. Remove the checkout and the databases:

   ```bash
   git worktree remove ../sanitizer-base
   docker compose --file tests/benchmark/compose.yml down --volumes
   ```

To measure only your own code, run `composer benchmark` after step 3.

## Submit a change

Follow these rules for every pull request:

- Open the pull request against `main`.
- Add tests with every feature and every bug fix. A test for a bug fix fails without the fix.
- Make every check on the pull request pass. The `main` branch ruleset blocks the merge until they do.

The checks come from these workflows:

- `Test PHP`
- `Audit`, which scans the code with CodeQL
- `Compare performance`, which runs when a change can affect the speed of the database commands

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
