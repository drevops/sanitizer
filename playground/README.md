# Playground

Use the playground to watch Sanitizer change a small database or a small directory of files. Each scenario is 1 Bash file that you can read from top to bottom. It writes a configuration, creates invented data, runs the real `sanitizer` command and shows the original data beside the sanitized copy.

## Before you begin

- Install PHP 8.4 or later with the `pdo_mysql` extension, and [Composer](https://getcomposer.org).
- For the files scenarios, install the `gd` and `fileinfo` extensions of PHP.
- For the database scenarios, install [Docker](https://docs.docker.com/get-started/get-docker/) with Docker Compose 2, and start it. The database server runs there.
- Run `composer install` in the project root.

## Run a scenario

Run the scenario's script:

```bash
playground/drupal-preset.sh
```

Before each step, the script waits until you press <kbd>Enter</kbd>. To run all the steps without a pause, add `--no-pause`. Each run replaces the databases or the files of the previous one.

To run the PHAR in place of `bin/sanitizer`, build it with `composer build` and set `SANITIZER`:

```bash
SANITIZER=dist/sanitizer.phar playground/drupal-preset.sh
```

## Database scenarios

Each scenario loads the sanitized dump into a second database. In the last step, each column is followed by its sanitized copy, such as `mail` and `mail_after`. Look for these results:

| Script             | What it shows                                            | What to look for                                                                                                                                                |
|--------------------|----------------------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `drupal-preset.sh` | The `drupal` preset on users, comments and sessions      | Email addresses have the user ID in them, such as `user+1@localhost.localdomain`. The visitor who commented is `Anonymous`. The sessions are gone.              |
| `own-rules.sh`     | A project's own rules on the tables of a web shop        | Names, phone numbers and card holders change. The notes are `NULL`. Payment 2 is gone, because a rule leaves out failed payments. The cities and amounts stay. |
| `two-profiles.sh`  | 1 configuration file with 2 profiles, run on 2 databases | The `newsletter` profile changes email addresses. The `helpdesk` profile changes names and messages.                                                            |
| `skip-tables.sh`   | The `--structure-tables` and `--exclude-tables` options  | The log and cache tables have no rows. The `legacy_member` table isn't in the copy.                                                                             |
| `check-rules.sh`   | `check db` with good rules, then with a mistake in them  | The first check lists `appointment`, a rule that matches no table. The second check names the wrong column and ends with exit code 2.                           |

## Files scenarios

Each scenario shows 2 tables before and after the export. The first table has the type and size of each file. The second table has the text of each file, except for photos. Look for these results:

| Script           | What it shows                                                     | What to look for                                                                                                                                                                       |
|------------------|-------------------------------------------------------------------|----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `files-rules.sh` | `keep`, `dummy`, `exclude` and a replacement file in 1 configuration | The logo stays the same. The filled form becomes the project's empty form. The archive is left out. Every other file is a dummy, and the photo keeps its width and height.            |
| `dummy-text.sh`  | Dummies with the project's own text                               | The HTML page has a text of 2 lines, and the letters have another text. Every other dummy has the text of the profile.                                                                |
| `dummy-cache.sh` | 2 exports with the same cache                                     | The list after the second export names the run that saved each dummy. Only `photos/portrait.jpg` is new in that run, because no other photo has its size.                            |
| `check-files.sh` | `check files`, then `export files` with the same rules            | The check prints the action for each file and lists `phtos/**`, a line that matches no file. The export does the same with each file, and its totals are the same as in the check. |

## Look at the result

The configurations, the dumps and the files are in `playground/output/`. To see the photos and the documents, open the 2 directories that a files scenario prints in its last step.

The databases stay in place after a run. The name of each copy ends in `_sanitized`, such as `drupal_sanitized`. To open the databases in the `mysql` client, run:

```bash
docker compose --file playground/compose.yml exec --env MYSQL_PWD=root database mysql
```

## Remove everything

To remove `playground/output/`, the server and its databases, run:

```bash
playground/clean.sh
```

If you ran only the files scenarios, delete `playground/output/`. The script needs Docker to remove the server.
