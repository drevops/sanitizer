<p align="center">
  <a href="" rel="noopener">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="logo-dark.svg">
    <img width=200px height=200px src="logo.svg" alt="sanitizer logo">
  </picture></a>
</p>

<h1 align="center">Sanitizer</h1>

<div align="center">

[![GitHub Issues](https://img.shields.io/github/issues/drevops/sanitizer.svg)](https://github.com/drevops/sanitizer/issues)
[![GitHub Pull Requests](https://img.shields.io/github/issues-pr/drevops/sanitizer.svg)](https://github.com/drevops/sanitizer/pulls)
[![Test PHP](https://github.com/drevops/sanitizer/actions/workflows/test-php.yml/badge.svg)](https://github.com/drevops/sanitizer/actions/workflows/test-php.yml)
[![codecov](https://codecov.io/gh/drevops/sanitizer/graph/badge.svg)](https://codecov.io/gh/drevops/sanitizer)
![GitHub release (latest by date)](https://img.shields.io/github/v/release/drevops/sanitizer)
![LICENSE](https://img.shields.io/github/license/drevops/sanitizer)
![Renovate](https://img.shields.io/badge/renovate-enabled-green?logo=renovatebot)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/drevops/sanitizer/badge)](https://scorecard.dev/viewer/?uri=github.com/drevops/sanitizer)
<!-- To show the OpenSSF Best Practices badge, register the project at https://www.bestpractices.dev, replace PROJECT_ID with its ID and move the badge out of this comment.
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/PROJECT_ID/badge)](https://www.bestpractices.dev/projects/PROJECT_ID)
-->

</div>

---

Sanitizer is a command-line app that makes a sanitized copy of a site's database and files. `export db` is the first command that works. The [specification](spec/spec-sanitizer.html) describes the others.

## Installation

Sanitizer needs PHP 8.4 or later with the `pdo_mysql`, `phar` and `zlib` extensions. The `gd` extension is optional: with it, a dummy image has the same width and height as the original.

1. Download `sanitizer.phar` from the [latest release](https://github.com/drevops/sanitizer/releases/latest).
2. Make the file executable:

   ```bash
   chmod +x sanitizer.phar
   ```

3. Confirm that it runs:

   ```bash
   ./sanitizer.phar --version
   ```

To verify the download, follow [`SECURITY.md`](SECURITY.md).

## Usage

To list the available commands, run:

```bash
./sanitizer.phar list
```

Sanitizer has 4 commands of its own. Until a command is built, it prints an error and exits with code 1:

| Command        | Description                                     |
|----------------|-------------------------------------------------|
| `export db`    | Writes a sanitized database dump.               |
| `export files` | Writes a sanitized copy of a files directory.   |
| `check db`     | Checks the rules against the database.          |
| `check files`  | Shows which files would be kept or replaced.    |

### Export a database

`export db` runs [gdpr-dump](https://github.com/Smile-SA/gdpr-dump) with the rules in `sanitizer.yml`. The database user needs only the `SELECT` and `SHOW VIEW` privileges.

To export a database:

1. Create `sanitizer.yml` in the current directory. Under `gdpr_dump`, write an ordinary gdpr-dump configuration:

   ```yaml
   sanitizer:
     profile: site
   profiles:
     site:
       db:
         gdpr_dump:
           tables:
             customer:
               converters:
                 email:
                   converter: randomizeEmail
   ```

2. Set the password in the `SANITIZER_DB_PASSWORD` variable. It has no option, because other users of the machine can see the options of a running command.
3. Write the dump to a file:

   ```bash
   ./sanitizer.phar export db --host=127.0.0.1 --user=reader --database=site dump.sql
   ```

4. Confirm that the exit code is 0. `dump.sql` then has a complete dump that only its owner can read.

Sanitizer writes the dump to a temporary file in the same directory and renames it when the dump is complete. A failed or interrupted run removes the temporary file and leaves an existing `dump.sql` unchanged. If PHP can't start `sh`, an interrupted run leaves the temporary file, named `.sanitizer-*.tmp`.

Without a filename, the dump goes to standard output:

```bash
./sanitizer.phar export db | gzip > dump.sql.gz
```

A failed run can leave an incomplete dump there. Before you use it, check the exit code of `export db`. In Bash, run `set -o pipefail` first, so the pipeline returns that code.

Each connection value comes from the option, then the variable, then `database` in `gdpr_dump`:

| Option       | Variable                | Key in `database` |
|--------------|-------------------------|-------------------|
| `--host`     | `SANITIZER_DB_HOST`     | `host`            |
| `--port`     | `SANITIZER_DB_PORT`     | `port`            |
| `--user`     | `SANITIZER_DB_USER`     | `user`            |
| `--database` | `SANITIZER_DB_DATABASE` | `name`            |
| None         | `SANITIZER_DB_PASSWORD` | `password`        |

For a Drupal site, you can leave out the whole connection. When no option, variable or key in the table is set, `export db` runs `drush sql:conf` to get the connection that Drupal uses, by host or by socket, with its TLS options. It looks for `vendor/bin/drush` in the directory of `sanitizer.yml`, then in the current directory:

```bash
./sanitizer.phar export db dump.sql
```

If you set only a part of the connection, Drush isn't used, so the site's password never goes to another server. On a multisite, set `DRUSH_OPTIONS_URI` to choose the site.

Sanitizer sets these values in the gdpr-dump `dump` settings. A value in `gdpr_dump` wins over them:

| Setting                 | Value     |
|-------------------------|-----------|
| `default_character_set` | `utf8mb4` |
| `hex_blob`              | `true`    |
| `single_transaction`    | `true`    |
| `skip_definer`          | `true`    |

`export db` refuses a profile that has a `preset`, because the preset rules aren't built yet.

When 2 table patterns match the same table, put all its converters under 1 of them. `export db` refuses a rule that gdpr-dump would ignore.

A rule for a binary column, such as a `BLOB`, works only with `hex_blob: false`. The `setNull` converter works with both values.

The exit code shows the result:

| Exit code | Meaning                                                                    |
|-----------|----------------------------------------------------------------------------|
| 0         | The dump is complete.                                                      |
| 1         | Drush, the connection, the disk or the export failed.                      |
| 2         | The configuration or the value of an option is wrong. Nothing was written. |
| Over 128  | A signal stopped the run, such as 130 for <kbd>Ctrl-C</kbd>.               |

## Build the PHAR

To build `dist/sanitizer.phar` from the source code, run the following commands in the project root:

```bash
composer install
composer build
```

## Contribute

[`CONTRIBUTING.md`](CONTRIBUTING.md) lists the commands that install the dependencies and run the linters and tests. [`RELEASING.md`](RELEASING.md) lists the steps to release a version.

## Security

To report a vulnerability privately, follow [`SECURITY.md`](SECURITY.md). It also lists the versions that get security fixes.

---
_This repository was created using the [Scaffold](https://getscaffold.dev/) project template_
