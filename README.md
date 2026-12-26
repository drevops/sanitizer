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

Sanitizer is a command-line tool that makes a sanitized copy of an app's database and files. Developers can work with the copy without the personal data of real people. It works with any app that has a MySQL or MariaDB database, a directory of files or both.

## What Sanitizer does

You write rules in a file named `sanitizer.yml`. Sanitizer reads the site, applies the rules and writes a copy. The next 2 examples show only the rules. For a complete `sanitizer.yml`, see the [quick start](#quick-start-for-drupal).

### Sanitize a database

Rules for the database go under `tables`. You name a table, then a column, then what to put in place of its values:

```yaml
tables:
  customer:
    columns:
      # A made-up name.
      full_name: {replace: faker, formatter: name}
      # An email address with the ID of the row in it.
      email: {replace: template, text: 'customer+{id}@example.com'}
      # A random digit for each digit.
      phone: randomizeNumber
      # No value at all.
      notes: setNull
  payment:
    # Leave out the failed payments.
    where: "status <> 'failed'"
  # Export the tables with a name that ends in "_log", but not their rows.
  '*_log': structure
```

This is 1 customer before and after the export:

| Column      | In the site        | In the copy              |
|-------------|--------------------|--------------------------|
| `id`        | `7`                | `7`                      |
| `full_name` | `Ava Lindstrom`    | `Anastacio Kirlin II`    |
| `email`     | `ava@mail.example` | `customer+7@example.com` |
| `phone`     | `+61 491 570 006`  | `+85 440 326 478`        |
| `notes`     | `Call after 5 pm`  | `NULL`                   |
| `country`   | `Australia`        | `Australia`              |

`id` and `country` have no rule, so their values are real.

The made-up name comes from [Faker](https://fakerphp.org), a library that ships with Sanitizer. `formatter` chooses the kind of value, such as `city`, `company` or `phoneNumber`. [Use Faker](docs/configuration.md#use-faker) lists common ones.

Sanitizer can also replace a value inside JSON or serialized PHP. For all the replacements, see [Rules for columns](docs/configuration.md#rules-for-columns).

### Sanitize files

Sanitizer replaces the content of every file with a dummy, unless you say otherwise. A dummy is a small generated file of the same type. The dummy keeps the name of the original, so pages and links keep working.

To treat some files differently, list them under `files.map`. Each line has the files on the left and what to do with them on the right. The paths on the left start from the directory that you export:

```yaml
files:
  map:
    # Copy the real logo.
    'logo.svg': keep
    # Replace each PDF in "forms" with a blank form that you made.
    'forms/*.pdf': {file: dummies/form.pdf}
    # Replace everything in "letters" with dummies that show this text.
    'letters/**': {dummy: 'A letter was here.'}
    # Leave out everything in "exports".
    'exports/**': exclude
```

With these lines, 5 files change like this:

| File                   | In the site                 | In the copy                                    |
|------------------------|-----------------------------|------------------------------------------------|
| `logo.svg`             | The logo                    | The same logo                                  |
| `forms/join-17.pdf`    | A form with a person's data | Your blank form, `dummies/form.pdf`            |
| `letters/warning.docx` | A letter to a person        | A Word document that says `A letter was here.` |
| `exports/members.zip`  | A list of members           | Nothing                                        |
| `photos/team.jpg`      | A photo of 640x400 pixels   | A gray image of 640x400 pixels                 |

`photos/team.jpg` isn't in the list, so it gets a dummy. In a path, `*` stands for any characters in a name, and `**` stands for everything in a directory and its subdirectories.

Sanitizer has dummies for text files, PDF and Office documents, images, archives, audio and video. A file of any other type becomes an empty file. For the details, see [Rules for files](docs/configuration.md#rules-for-files).

The copy can be a directory or a tar archive. If you already have a copy, you can [replace the files in it](docs/export-files.md#sanitize-a-directory-in-place).

### Start from a preset

A preset is a set of rules for 1 framework or content management system. Your own rules add to it and win over it. Sanitizer ships with 1 preset, [`drupal`](docs/drupal-preset.md), which has rules for the database and for files.

Do you use something else? Contribute a preset for it: [open an issue](https://github.com/drevops/sanitizer/issues) or [submit a change](CONTRIBUTING.md#submit-a-change).

## What Sanitizer doesn't protect

Sanitizer replaces data by the rules in a configuration file. Know these limits before you share a copy:

- **A database column without a rule is exported as it is.** That includes the columns that a new module adds later.
- **The names of files and directories don't change.** `cv-jane-citizen.pdf` keeps its name, and only its content is replaced.
- **Secrets in Drupal's `config` table stay**, such as API keys. The `drupal` preset has no rules for this table.
- **The `drupal` preset doesn't replace page text, user names or fields added to users.** [The preset page](docs/drupal-preset.md#add-rules-for-the-rest-of-the-personal-data) lists what to add rules for.

## Installation

Sanitizer needs PHP 8.4 or later with the `pdo_mysql`, `phar` and `zlib` extensions. The `gd` extension is optional. With it, a dummy image has the size of the original and shows a text.

1. Download the latest release:

   ```bash
   curl -fsSLO https://github.com/drevops/sanitizer/releases/latest/download/sanitizer.phar
   ```

2. Make the file executable:

   ```bash
   chmod +x sanitizer.phar
   ```

3. Confirm that it runs:

   ```bash
   ./sanitizer.phar --version
   ```

To verify the download, follow [`SECURITY.md`](SECURITY.md).

## Quick start for Drupal

Follow these steps to export a Drupal site and load the copy into a local site.

### Before you begin

You need:

- A Drupal site with Drush 13, 14 or 15 in its Composer project. Sanitizer asks Drush for the database connection. With another version, [set the connection yourself](docs/export-database.md#connect-to-a-server).
- A local site with the same code and a database that you can empty.
- `sanitizer.phar` in the root directory of the production project. That directory has the `composer.json` file.

The commands use `web` as the web root. If yours has another name, such as `docroot`, change the paths.

### Export the site

Run these steps in the root directory of the production project:

1. Create `sanitizer.yml`. This profile starts from the `drupal` preset. It adds rules for user names, the IP addresses of commenters and 2 email addresses in `config`:

   ```yaml
   sanitizer:
     profile: site
   profiles:
     site:
       preset: drupal
       db:
         tables:
           users_field_data:
             columns:
               name:
                 - {replace: keep, when: {uid: 0}}
                 - {replace: template, text: 'user{uid}'}
           comment_field_data:
             columns:
               hostname: {replace: setValue, value: 127.0.0.1}
           config:
             columns:
               data:
                 - replace: serializedData
                   when: {name: update.settings}
                   values:
                     notification.emails: {replace: setValue, value: admin@example.com}
                 - replace: serializedData
                   when: {name: system.site}
                   values:
                     mail: {replace: setValue, value: admin@example.com}
                 - keep
       files:
         map:
           'logo.svg': keep
   ```

2. Check the database rules:

   ```bash
   ./sanitizer.phar check db
   ```

   The first line of the output is `The rules are valid.` The list after it names tables that have a rule but aren't in your database, such as `comment_field_data` on a site without comments. You can leave these rules in the file.

3. Check what happens to each file:

   ```bash
   ./sanitizer.phar check files web/sites/default/files
   ```

   Each line has an action and a path. `keep` means that the copy has the real file.

4. Export the database:

   ```bash
   ./sanitizer.phar export db dump.sql
   ```

   The report lists the columns that have a rule. In the tables with data, every other column is real. This is the report of a site without comments:

   ```text
   Tables without data: 7
     cache_bootstrap
     cache_config
     cache_container
     cache_default
     cache_discovery
     cache_entity
     watchdog
   Tables with rules: 2
     config: data
     users_field_data: init, mail, name, pass
   Columns with values that could not be read and were emptied: 0
   Columns with paths that no row had: 0
   ```

5. Add rules to `sanitizer.yml` for the other personal data of your site, then export the database again. [The preset page](docs/drupal-preset.md#add-rules-for-the-rest-of-the-personal-data) lists where to look.

6. Export the public files:

   ```bash
   ./sanitizer.phar export files web/sites/default/files files-copy
   ```

   If the site has private files, run the command again with their directory and another target, such as `private-copy`.

### Load the copy

Copy `dump.sql` and `files-copy` to the root directory of the local project, then run these steps there. With Drush 15, use `vendor/bin/dr` in place of `vendor/bin/drush`.

1. Delete all tables of the local database:

   ```bash
   vendor/bin/drush sql:drop
   ```

   **Caution:** Run this step only in the local project. In the production project, it deletes the data of the site.

2. Load the dump:

   ```bash
   $(vendor/bin/drush sql:connect) < dump.sql
   ```

3. Copy the files. `-f` replaces the read-only `.htaccess` file:

   ```bash
   cp -Rf files-copy/. web/sites/default/files/
   ```

4. Rebuild the caches:

   ```bash
   vendor/bin/drush cache:rebuild
   ```

5. Open a login link for the first user. The passwords in the copy are random, so nobody can log in with their real one:

   ```bash
   vendor/bin/drush user:login
   ```

6. Confirm that the **People** page shows `user1` and addresses that end with `@localhost.localdomain`.

## Commands

Sanitizer has 4 commands of its own:

| Command        | Description                                         |
|----------------|-----------------------------------------------------|
| `export db`    | Writes a sanitized database dump.                   |
| `export files` | Sanitizes a files directory, as a copy or in place. |
| `check db`     | Checks the rules against the database.              |
| `check files`  | Shows which files would be kept or replaced.        |

## Documentation

These pages have the details:

- [Export a database](docs/export-database.md): the connection, Drush, the report and skipped tables
- [Export files](docs/export-files.md): copies, archives, changes in place and the cache
- [Configuration](docs/configuration.md): profiles, rules for tables and columns, every replacement, Faker and rules for files
- [Drupal preset](docs/drupal-preset.md): what the preset covers and what it leaves
- [Review a configuration change](docs/review-configuration.md): what can expose real data
- [Commands](docs/commands.md): every option, variable and exit code

The [specification](spec/spec-sanitizer.html) describes how Sanitizer works inside.

## Supported database servers

CI tests the current and the previous version of each server. It exports a database without rules, loads the dump into the same version and compares the copy with the original:

| Server  | Supported versions            | Tested in CI |
|---------|-------------------------------|--------------|
| MySQL   | 8.0, 8.4, 9.7                 | 8.4, 9.7     |
| MariaDB | 10.6, 10.11, 11.4, 11.8, 12.3 | 11.8, 12.3   |

A copy differs from the original in these ways:

- Procedures, functions and events are left out.
- MariaDB sequences and system-versioned tables are left out.
- A `FLOAT` value keeps the 6 digits that the server prints, the same as with `mysqldump`. A `DOUBLE` or `DECIMAL` value is exact.
- Views and triggers have no `DEFINER`, so they belong to the user that loads the dump.

## Time and memory

The following table shows the median of 3 runs on a 10 GB database with made-up Drupal data:

| Dump                                 | Time | Peak memory | Dump size |
|--------------------------------------|------|-------------|-----------|
| `mysqldump`                          | 92 s | 14 MB       | 7.8 GB    |
| `export db` without rules            | 95 s | 35 MB       | 7.8 GB    |
| `export db` with the `drupal` preset | 73 s | 35 MB       | 5.0 GB    |

The server was MySQL 8.4. It ran with both programs on 1 GitHub-hosted runner that has 4 CPUs and 16 GB of memory. To measure on your own machine, follow [Run the benchmark](CONTRIBUTING.md#run-the-benchmark).

The memory doesn't grow with the number of rows, but the replacement changes the time. These are the results for 1 table with 5 million rows and 1 replaced column:

| Replacement                   | Time | Peak memory |
|-------------------------------|------|-------------|
| `template` with the row ID    | 13 s | 34 MB       |
| `randomizeEmail`              | 14 s | 34 MB       |
| `faker` with an email address | 64 s | 34 MB       |

For a large table, use `faker` only when the values have to look real.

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
