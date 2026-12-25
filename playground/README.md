# Playground

Use the playground to watch Sanitizer change the data of a small database. Each scenario is 1 Bash file that you can read from top to bottom. It writes a configuration, fills a database with invented data, exports it with the real `sanitizer` command and loads the dump into a second database. Then it shows the original values beside the sanitized ones.

## Before you begin

- Install [Docker](https://docs.docker.com/get-started/get-docker/) with Docker Compose 2, and start it. The database server runs there.
- Install PHP 8.4 or later with the `pdo_mysql` extension, and [Composer](https://getcomposer.org).
- Run `composer install` in the project root.

## Run a scenario

Run the scenario's script:

```bash
playground/drupal-preset.sh
```

Before each step, the script waits until you press <kbd>Enter</kbd>. To run all the steps without a pause, add `--no-pause`. Each run replaces the databases of the previous one.

To run the PHAR in place of `bin/sanitizer`, build it with `composer build` and set `SANITIZER`:

```bash
SANITIZER=dist/sanitizer.phar playground/drupal-preset.sh
```

## Scenarios

In the last step, each column is followed by its sanitized copy, such as `mail` and `mail_after`. Look for these results:

| Script             | What it shows                                            | What to look for                                                                                                                                                |
|--------------------|----------------------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `drupal-preset.sh` | The `drupal` preset on users, comments and sessions      | Email addresses have the user ID in them, such as `user+1@localhost.localdomain`. The visitor who commented is `Anonymous`. The sessions are gone.              |
| `own-rules.sh`     | A project's own rules on the tables of a web shop        | Names, phone numbers and card holders change. The notes are `NULL`. Payment 2 is gone, because a rule leaves out failed payments. The cities and amounts stay. |
| `two-profiles.sh`  | 1 configuration file with 2 profiles, run on 2 databases | The `newsletter` profile changes email addresses. The `helpdesk` profile changes names and messages.                                                            |
| `skip-tables.sh`   | The `--structure-tables` and `--exclude-tables` options  | The log and cache tables have no rows. The `legacy_member` table isn't in the copy.                                                                             |
| `check-rules.sh`   | `check db` with good rules, then with a mistake in them  | The first check lists `appointment`, a rule that matches no table. The second check names the wrong column and ends with exit code 2.                           |

## Look at the result

The databases stay in place after a run. The configurations and the dumps are in `playground/output/`. The name of each copy ends in `_sanitized`, such as `drupal_sanitized`.

To open the databases in the `mysql` client, run:

```bash
docker compose --file playground/compose.yml exec --env MYSQL_PWD=root database mysql
```

## Remove everything

To remove the server, its databases and `playground/output/`, run:

```bash
playground/clean.sh
```
