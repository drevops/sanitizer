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

Sanitizer is a command-line app that makes a sanitized copy of a site's database and files. The [specification](spec/spec-sanitizer.html) describes how it works.

## Installation

Sanitizer needs PHP 8.4 or later with the `pdo_mysql`, `phar` and `zlib` extensions. The `gd` extension is optional: with it, a dummy image has the same width and height as the original and shows a text.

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

Sanitizer has 4 commands of its own:

| Command        | Description                                         |
|----------------|-----------------------------------------------------|
| `export db`    | Writes a sanitized database dump.                   |
| `export files` | Sanitizes a files directory, as a copy or in place. |
| `check db`     | Checks the rules against the database.              |
| `check files`  | Shows which files would be kept or replaced.        |

### Export a database

`export db` reads the database, applies the rules in `sanitizer.yml` and writes the dump. The database user needs only the `SELECT` and `SHOW VIEW` privileges. To copy triggers too, grant it `TRIGGER`. Without that privilege, the server hides the triggers, and the dump leaves them out without an error.

To export a database:

1. Create `sanitizer.yml` in the current directory. This profile replaces the email addresses of customers and leaves out the rows of the `log` table:

   ```yaml
   sanitizer:
     profile: site
   profiles:
     site:
       db:
         tables:
           customer:
             columns:
               email: randomizeEmail
           log: structure
   ```

   For the other rules, see [Write the rules](#write-the-rules).
2. Set the password in the `SANITIZER_DB_PASSWORD` variable. It has no option, because other users of the machine can see the options of a running command.
3. Write the dump to a file:

   ```bash
   ./sanitizer.phar export db --host=127.0.0.1 --user=reader --database=site dump.sql
   ```

4. Confirm that the exit code is 0. `dump.sql` then has a complete dump that only its owner can read.

Sanitizer writes the dump to a temporary file in the same directory and renames it when the dump is complete. A failed or interrupted run removes the temporary file and leaves an existing `dump.sql` unchanged. If PHP can't start `sh`, an interrupted run leaves the temporary file, named `.sanitizer-*.tmp`.

After a complete dump, `export db` prints a report to standard error. It lists the tables written without data, then the tables and columns that have rules:

```text
Tables without data: 2
  sessions
  watchdog
Tables with rules: 1
  customer: email, name
```

The report has only names and numbers. A column that isn't in it is exported as it is, unless its table is written without data or left out of the dump. To hide the report, use `--quiet`.

Without a filename, the dump goes to standard output:

```bash
./sanitizer.phar export db | gzip > dump.sql.gz
```

A failed run can leave an incomplete dump there. Before you use it, check the exit code of `export db`. In Bash, run `set -o pipefail` first, so the pipeline returns that code.

Each connection value comes from the option, or from the variable if the option isn't used:

| Option       | Variable                | Value                                                    |
|--------------|-------------------------|----------------------------------------------------------|
| `--host`     | `SANITIZER_DB_HOST`     | The host of the server.                                  |
| `--port`     | `SANITIZER_DB_PORT`     | The port of the server.                                  |
| `--socket`   | `SANITIZER_DB_SOCKET`   | The path of a Unix socket, in place of a host and a port. |
| `--user`     | `SANITIZER_DB_USER`     | The database user.                                       |
| None         | `SANITIZER_DB_PASSWORD` | The password.                                            |
| `--database` | `SANITIZER_DB_DATABASE` | The name of the database.                                |
| `--ssl-ca`   | `SANITIZER_DB_SSL_CA`   | The path of a CA certificate.                            |

With `--ssl-ca`, the connection uses TLS or fails. The certificate must sign the server's certificate, which must name the host that you connect to.

For a Drupal site, you can leave out the whole connection. When no option or variable in the table is set, `export db` runs `drush sql:conf` to get the connection that Drupal uses, by host or by socket, with its TLS options. It looks for `vendor/bin/drush` in the directory of `sanitizer.yml`, then in the current directory:

```bash
./sanitizer.phar export db dump.sql
```

If you set only a part of the connection, Drush isn't used, so the site's password never goes to another server. On a multisite, set `DRUSH_OPTIONS_URI` to choose the site.

To skip more tables than the profile does in 1 run, use these options. Both add to the rules of the profile and its preset:

| Option               | Variable                        | Result                                                        |
|----------------------|---------------------------------|---------------------------------------------------------------|
| `--structure-tables` | `SANITIZER_DB_STRUCTURE_TABLES` | The dump has the tables without their data (`structure`).     |
| `--exclude-tables`   | `SANITIZER_DB_EXCLUDE_TABLES`   | The dump doesn't have the tables at all (`exclude`).          |

Each one takes a comma-separated list of table names. In a name, `*` stands for any characters. Quote the list, so the shell doesn't expand `*`:

```bash
./sanitizer.phar export db --structure-tables='log,cache_*' --exclude-tables='legacy_*' dump.sql
```

Check the spelling of each name, because a name that matches no table is ignored. To list these names, run `check db` with the same options.

Skipped rows and tables can leave gaps in the dump:

- Rows of other tables can point to a skipped row with a foreign key. The dump loads, but these rows point to nothing. `check db` lists the tables.
- A view or trigger that uses an excluded table stays in the dump, so the dump fails to load. Use `--structure-tables` for such a table, or exclude the view too.

The exit code shows the result:

| Exit code | Meaning                                                                    |
|-----------|----------------------------------------------------------------------------|
| 0         | The dump is complete.                                                      |
| 1         | Drush, the connection, the disk or the export failed.                      |
| 2         | The configuration or the value of an option is wrong. Nothing was written. |
| Over 128  | A signal stopped the run, such as 130 for <kbd>Ctrl-C</kbd>.               |

### Write the rules

Each entry in `tables` is for the table with that name. In a name, `*` stands for any characters. An entry is 1 of these words, or a map:

| Word        | In the dump                  |
|-------------|------------------------------|
| `keep`      | The table with its rows.     |
| `structure` | The table without its rows.  |
| `exclude`   | Nothing.                     |

This map uses each of its 3 keys, `mode`, `where` and `columns`:

```yaml
tables:
  customer:
    mode: keep
    where: status <> 'deleted'
    columns:
      email: {replace: template, text: 'user+{id}@example.com'}
      phone: randomizeNumber
      settings: {replace: jsonData, values: {contact.name: setNull}}
      name:
        - {replace: keep, when: {type: company}}
        - {replace: faker, formatter: name}
```

- `where` is an SQL condition. Only the rows that match it are in the dump.
- `columns` has a replacement for each column. A column can also have a list of rules with `when`, as `name` does. The first rule that fits the row is used, and the last one has no `when`.

These are all the replacements:

| Replacement       | New value                                                     | Parameters                          |
|-------------------|---------------------------------------------------------------|-------------------------------------|
| `keep`            | The real value.                                               | None                                |
| `setNull`         | `NULL`.                                                       | None                                |
| `setValue`        | The value in the rule.                                        | `value`                             |
| `template`        | The text in the rule, with `{id}` as the row's value of `id`. | `text`                              |
| `randomizeText`   | Random letters and digits.                                    | None                                |
| `randomizeNumber` | The same text with random digits.                             | None                                |
| `randomizeEmail`  | A random address, such as at `example.com`.                   | None                                |
| `faker`           | A made-up value from [Faker](https://fakerphp.org/formatters/). | `formatter`, optional `arguments` |
| `jsonData`        | The JSON with new values at the paths in the rule.            | `values`                            |
| `serializedData`  | The serialized PHP with new values at the paths in the rule.  | `values`                            |

`NULL` values stay `NULL`. If `jsonData` or `serializedData` can't read a value, the dump has empty data in its place, and the report counts it.

[Section 5 of the specification](spec/spec-sanitizer.html) has every detail of the format, such as which entry wins when 2 of them match a table.

### Start from the Drupal preset

A preset is a set of rules that ships with Sanitizer. The `drupal` preset protects users, comments and sessions on Drupal 8 or later. To use it, set `preset` in the profile:

```yaml
sanitizer:
  profile: site
profiles:
  site:
    preset: drupal
    db: {}
```

The preset has these rules:

| Data                                        | In the dump                                                             |
|---------------------------------------------|-------------------------------------------------------------------------|
| `users_field_data`: `mail`, `init`          | `user+<uid>@localhost.localdomain`. User 0 is unchanged.                |
| `users_field_data`: `pass`                  | Random text, so nobody can log in with a password.                      |
| `comment_field_data`: `name`                | `User<uid>`, or `Anonymous` for user 0.                                 |
| `comment_field_data`: `mail`                | `user+<uid>@localhost.localdomain`, or an empty value for user 0.       |
| `comment_field_data`: `homepage`            | `http://example.com`                                                    |
| `comment_entity_statistics`: `last_comment_name` | `Anonymous`                                                        |
| `sessions`, `cache_*`, `flood`, `watchdog`  | The table without its rows.                                             |
| `search_dataset`, `search_index`, `search_total` | The table without its rows. Drupal fills the index again on cron.  |

`NULL` values stay `NULL`. A rule for a table that the site doesn't have is ignored, so the preset works without the comment module. A database without a `users_field_data` table is an error. To export a Drupal 7 site or a site with a table prefix, write all the rules in `tables` and leave `preset` out.

The rules in `tables` win over the preset, column by column. This example replaces the rule for `mail`, switches off the rule for `init` and keeps the rows of `watchdog`:

```yaml
tables:
  users_field_data:
    columns:
      mail: randomizeEmail
      init: keep
  watchdog: keep
```

A pattern in the profile, such as `users_*`, also wins over the preset. An empty key, such as `users_field_data:` with nothing under it, is an error.

#### Add rules for the rest of the personal data

The preset leaves this data unchanged. Add a rule to `tables` for each item that your site has:

- Fields added to users, such as a phone number in `user__field_phone`
- User names, in `users_field_data`
- Webform submissions
- Page text, comment text and every other field with personal data
- IP addresses of comment authors, in the `hostname` column of `comment_field_data`
- API keys and other secrets in the `config` table
- Email addresses in the `config` table, such as the ones that get notifications about updates. Drupal copies the address of the first user there
- Search indexes of other modules, such as the `search_api_db_*` tables

### Export a files directory

`export files` copies a directory and replaces the content of every file that no rule keeps. Each file stays under its own name, so pages keep working. The source changes only with the [`--in-place` option](#sanitize-a-files-directory-in-place).

To export a files directory:

1. Create `sanitizer.yml` in the current directory. Under `map`, write a line for each group of files. The last line that matches a file wins:

   ```yaml
   sanitizer:
     profile: site
   profiles:
     site:
       files:
         map:
           "logo.svg": keep
           "icons/**": keep
           "**/*.html": {dummy: "A dummy page."}
           "forms/*.pdf": {file: dummies/form.pdf}
           "tmp/**": exclude
   ```

2. [Check the rules](#check-the-files-rules) to see what happens to each file.
3. Write the copy to a directory that is empty or doesn't exist yet. It has to be outside the source:

   ```bash
   ./sanitizer.phar export files sites/default/files files-copy
   ```

4. Confirm that the exit code is 0.

Each line has 1 of these actions:

| Action            | In the copy                                                       |
|-------------------|-------------------------------------------------------------------|
| `keep`            | The real content.                                                 |
| `dummy`           | A generated file of the same type.                                |
| `{dummy: <text>}` | A generated file with this text.                                  |
| `{file: <path>}`  | The content of your own file. The path starts from the directory of `sanitizer.yml`. |
| `exclude`         | Nothing. The file is left out.                                    |

A file that no line matches gets a generated dummy. The [specification](spec/spec-sanitizer.html) lists the dummy of each file type and the rules for wildcards and regular expressions.

To leave out more files in 1 run, use `--exclude` or the `SANITIZER_FILES_EXCLUDE` variable. It wins over every line of `map`:

```bash
./sanitizer.phar export files --exclude='styles/**,**/*.zip' sites/default/files files-copy
```

Without a target directory, `export files` writes a tar archive to standard output, so you can compress it or send it to another machine without saving a copy first:

```bash
./sanitizer.phar export files sites/default/files | gzip > files.tar.gz
```

Save the archive outside the source, so the site can't serve it to visitors. A failed run can leave an incomplete archive. Before you use it, check the exit code of `export files`. In Bash, run `set -o pipefail` first, so the pipeline returns that code. To unpack the archive, use GNU tar or BSD tar.

After a complete copy, `export files` prints a report to standard error:

```text
Files kept: 12
Files replaced with a dummy: 338
Files replaced with a file of the project: 2
Files left out: 25
Links left out: 1
Sockets, pipes and devices left out: 0
```

For an archive, the report also counts the files that got shorter while Sanitizer read them. The archive has zero bytes in place of the missing content.

The copy has no empty directories. Files and directories keep their permissions, limited by the umask.

Until the copy is complete, the target directory has a file named `.sanitizer-*.tmp`. A failed or interrupted run removes everything it wrote. If that file is still there after a run, the copy is incomplete, so delete it.

#### Keep generated dummies for later runs

`export files` saves each dummy that it generates in a cache directory on the host. Files of the same type, text and image size share 1 saved dummy, in the same run and in later ones. The cache holds no names, paths or content of your files.

The default directory is `~/.cache/sanitizer`, or `$XDG_CACHE_HOME/sanitizer` if that variable is set. To use another directory, set `--cache-dir` or the `SANITIZER_CACHE_DIR` variable:

```bash
./sanitizer.phar export files --cache-dir=/var/cache/sanitizer sites/default/files files-copy
```

The directory has to be outside the source and the target. Sanitizer creates it with access for your user only.

If Sanitizer can't write to the directory, or other users can, it prints a warning and generates the dummies without the cache. The copy is still complete.

Sanitizer never deletes saved dummies. To clear the cache, delete the directory:

```bash
rm -r ~/.cache/sanitizer
```

#### Exit codes of `export files`

The exit code shows the result:

| Exit code | Meaning                                                                              |
|-----------|--------------------------------------------------------------------------------------|
| 0         | The copy is complete.                                                                |
| 1         | A file or a directory can't be read or written.                                      |
| 2         | The configuration, an option, the target or the cache is wrong. Nothing was written. |
| Over 128  | A signal stopped the run, such as 130 for <kbd>Ctrl-C</kbd>.                         |

### Sanitize a files directory in place

With `--in-place`, `export files` replaces the files in the source itself. Use it on a copy that you've already made, because the real files can't be restored.

To sanitize a copy in place:

1. Keep `sanitizer.yml` and your replacement files outside the copy. The run refuses a copy that has them in it.
2. [Check the rules](#check-the-files-rules) for the copy, and make sure that nothing else changes it during the run.
3. Replace the files:

   ```bash
   ./sanitizer.phar export files --in-place files-copy
   ```

4. Confirm that the exit code is 0. After any other code, the copy can still have real files.

These things differ from a copy to another directory:

- A file that `exclude` or `--exclude` leaves out is deleted.
- Links, sockets, pipes, devices and empty directories stay. Sanitizer doesn't follow links, so the files that they point to can be real.
- Each file keeps its exact permissions. On Linux, it keeps its owner and group if your account can set them.

If a run stops halfway, run the same command again. It finishes the work and deletes the `.sanitizer-*.tmp` files that the stopped run left.

You can set `SANITIZER_FILES_IN_PLACE=1` in place of the option. To write a copy or an archive while the variable is set, use `--no-in-place`.

### Check the rules

`check db` checks the rules against the database in seconds and writes no dump. Run it after you change the rules or the database. It takes the same options and variables as `export db`, except the filename:

```bash
./sanitizer.phar check db --host=127.0.0.1 --user=reader --database=site
```

`export db` runs the same checks before it writes a dump, so it refuses every rule that `check db` refuses. The checks find:

- Rules for columns that don't exist
- Unknown keys and replacements, and wrong or missing parameters
- Replacements that don't fit their column, such as a text for a number column
- Errors in the SQL of `where`
- Patterns that give different rules to the same table or column

`check db` reads the names and types of tables and columns, but no rows. An error that depends on a value, such as a `template` that gets too long for the column, appears only during the export.

A rule for a table that doesn't exist isn't an error, so 1 profile can serve sites with different modules. `check db` lists these rules, including the ones from a preset:

```text
The rules are valid.
Rules that match no table: 1
  legacy_import_*
Tables with foreign keys to rows that are left out: 1
  customer_address: customer
```

The last part lists each table with a foreign key to a table that the rules leave out, completely or in part.

The exit code shows the result:

| Exit code | Meaning                                                 |
|-----------|---------------------------------------------------------|
| 0         | The rules are valid.                                    |
| 1         | Drush or the connection failed.                         |
| 2         | The configuration or the value of an option is wrong.   |

### Check the files rules

`check files` shows what the rules in `files.map` do with each file of a directory. It writes nothing, so run it after you change the rules.

To check the rules for a files directory:

1. Add a `files` section to a profile in `sanitizer.yml`. Each line of `map` has a path and an action, and the last line that matches a file wins:

   ```yaml
   sanitizer:
     profile: site
   profiles:
     site:
       files:
         map:
           'logo.svg': keep
           'forms/*.pdf': {file: dummies/form.pdf}
           'tmp/**': exclude
           'icnos/**': keep
   ```

   The path of a replacement file, such as `dummies/form.pdf`, starts from the directory of `sanitizer.yml`. The [specification](spec/spec-sanitizer.html) describes every kind of path and action.

2. Run the check with the path of the directory:

   ```bash
   ./sanitizer.phar check files sites/default/files
   ```

   The output has the action, the path and the line that decided it, with a tab between them. The totals are at the end:

   ```text
   keep	logo.svg	logo.svg
   dummy	photos/team.jpg	(no line)
   file	forms/leave.pdf	forms/*.pdf
   exclude	tmp/users.csv	tmp/**

   Files kept: 1
   Files replaced with a dummy: 1
   Files replaced with a file of the project: 1
   Files left out: 1
   Links left out: 0
   Sockets, pipes and devices left out: 0
   Lines that match no file: 1
     icnos/**
   ```

3. Look for typos under `Lines that match no file`, such as `icnos/**` in this example. The list includes the lines of a preset.

A file that no line matches gets a dummy. To leave out more files in 1 run, set `--exclude` or the `SANITIZER_FILES_EXCLUDE` variable to a comma-separated list of paths:

```bash
./sanitizer.phar check files --exclude='private/**,**/*.zip' sites/default/files
```

The exit code shows the result:

| Exit code | Meaning                                                                      |
|-----------|------------------------------------------------------------------------------|
| 0         | The check is complete.                                                       |
| 1         | The directory or a directory in it can't be read. The output has no totals.  |
| 2         | The configuration or the value of an option is wrong. No file was checked.   |

### Supported database servers

CI exports a database without rules from each of these servers, loads the dump into the same version and compares the copy with the original:

| Server  | Versions                      |
|---------|-------------------------------|
| MySQL   | 8.0, 8.4, 9.7                 |
| MariaDB | 10.6, 10.11, 11.4, 11.8, 12.3 |

A copy differs from the original in these ways:

- Procedures, functions and events are left out.
- MariaDB sequences and system-versioned tables are left out.
- A `FLOAT` value keeps the 6 digits that the server prints, the same as with `mysqldump`. A `DOUBLE` or `DECIMAL` value is exact.
- Views and triggers have no `DEFINER`, so they belong to the user that loads the dump.

### Time and memory

The following table shows the median of 3 runs on a 10 GB database with made-up Drupal data:

| Dump                                 | Time | Peak memory | Dump size |
|--------------------------------------|------|-------------|-----------|
| `mysqldump`                          | 48 s | 14 MB       | 7.8 GB    |
| `export db` without rules            | 55 s | 42 MB       | 7.8 GB    |
| `export db` with the `drupal` preset | 41 s | 39 MB       | 5.0 GB    |

The server was MySQL 8.4. It ran with both programs on 1 GitHub-hosted runner that has 4 CPUs and 16 GB of memory. To measure on your own machine, follow [Run the benchmark](CONTRIBUTING.md#run-the-benchmark).

The `unique` parameter of a converter keeps every value in memory. These are the results for 1 table with 5 million rows and 1 replaced column:

| Rule for the column                       | Time | Peak memory |
|-------------------------------------------|------|-------------|
| `randomizeEmail`                          | 10 s | 38 MB       |
| `randomizeEmail` with `unique: true`      | 13 s | 660 MB      |
| `chain` that puts the row ID in the value | 9 s  | 38 MB       |

For a large table, build the value from the row ID, as the `drupal` preset does for `mail`. Each row then gets its own value without `unique`. If you need `unique`, set the PHP `memory_limit` higher than the memory it uses:

```bash
php -d memory_limit=2G sanitizer.phar export db dump.sql
```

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

## Credits

The work of these people inspired the way Sanitizer streams a database into a dump. Thank you to:

- [Smile](https://github.com/Smile-SA) and the contributors of [gdpr-dump](https://github.com/Smile-SA/gdpr-dump)
- [Druid.fi](https://github.com/druidfi), [Diego Torres](https://github.com/ifsnop) and the contributors of [mysqldump-php](https://github.com/druidfi/mysqldump-php)

---
_This repository was created using the [Scaffold](https://getscaffold.dev/) project template_
