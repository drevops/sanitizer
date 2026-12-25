# Playground

Use the playground to watch Sanitizer change the data of a small database. Each scenario fills a database with invented data, exports it with the real `sanitizer` command and loads the dump into a second database. Then it shows the original rows beside the sanitized ones.

## Before you begin

- Install [Docker](https://docs.docker.com/get-started/get-docker/) with Docker Compose 2, and start it. The database server runs there.
- Install PHP 8.4 or later with the `pdo_mysql` extension, and [Composer](https://getcomposer.org).
- Run `composer install` in the project root.

## Run a scenario

Run the scenario's script from the project root:

```bash
php playground/drupal-preset/run.php
```

The script prints every command before it runs it. After each step, it waits until you press <kbd>Enter</kbd>. You can run a scenario as often as you like: each run replaces the databases of the previous one.

Every scenario has these options:

| Option             | Result                                                                                |
|--------------------|---------------------------------------------------------------------------------------|
| `--no-interaction` | Runs all the steps without a pause.                                                   |
| `--phar`           | Runs `dist/sanitizer.phar` in place of `bin/sanitizer`. Build it with `composer build`. |

## Scenarios

The last step of each scenario is a table with the columns **Before** and **After**. In a terminal with colors, the values that changed are green. Look for these results:

| Script                  | What it shows                                              | What to look for                                                                                                                                                                         |
|-------------------------|------------------------------------------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `drupal-preset/run.php` | The `drupal` preset on users, comments and sessions        | Email addresses have the user ID in them, such as `user+1@localhost.localdomain`. The visitor who commented is `Anonymous`. The sessions are gone. User names and comment subjects stay. |
| `own-rules/run.php`     | A project's own rules on the tables of a web shop          | Each customer has a different made-up email address and phone number. The notes are `NULL`. Payment 2 is gone, because a rule leaves out failed payments. The cities and amounts stay.     |
| `two-profiles/run.php`  | 1 configuration file with 2 profiles, run on 2 databases   | `--profile` chooses the rules. The `newsletter` profile changes email addresses, and the `helpdesk` profile changes names and messages.                                                  |
| `skip-tables/run.php`   | The `--structure-tables` and `--exclude-tables` options    | The log and cache tables have no rows. The `legacy_member` table doesn't exist in the copy.                                                                                              |
| `check-rules/run.php`   | `check db` with good rules, then with a mistake in them    | The first check lists `appointment`, a rule that matches no table. The second check names the wrong column and ends with exit code 2.                                                    |

## Look at the result

The databases and the dumps stay in place after a run. The dumps are in `playground/output/`. The name of each copy ends in `_sanitized`, such as `drupal_sanitized`.

To open the databases in the `mysql` client, run:

```bash
docker compose --file playground/compose.yml exec --env MYSQL_PWD=root database mysql
```

## Remove everything

To remove the server, its databases and the dumps, run:

```bash
php playground/clean.php
```

## Add a scenario

1. Create a directory in `playground/` with a `sanitizer.yml` and a `run.php`. Copy the `run.php` of another scenario to start from.
2. Give each database a name that no other scenario uses.
3. Add the scenario to the table in this file.
4. Add its results to `dataProviderScenario()` in `tests/phpunit/Functional/PlaygroundTest.php`. The test fails for a scenario that isn't there.
