# Commands

This page lists every option, variable and exit code of the 4 commands. To learn how to use them, read [Export a database](export-database.md) and [Export files](export-files.md).

An option on the command line wins over its variable. An empty variable counts as not set, and an empty option, such as `--host=`, is an error. An unknown command name, an unknown option or a missing argument ends the run with exit code 2, before anything is written.

## Options of every command

All 4 commands have these options:

| Option                 | Variable            | Value                                                                                 |
|------------------------|---------------------|---------------------------------------------------------------------------------------|
| `--config`             | `SANITIZER_CONFIG`  | The configuration file. Default: `sanitizer.yml` in the current directory.            |
| `--profile`            | `SANITIZER_PROFILE` | The profile to use. Default: `sanitizer.profile` in the configuration file.           |
| `--quiet`              | None                | Shows only errors. Hides the report, the warnings and the result of a check.          |
| `--silent`             | None                | Hides errors too, so only the exit code shows the result.                             |
| `--verbose`            | None                | Adds technical details to some errors, such as the one for an unknown option.         |
| `--ansi`, `--no-ansi`  | None                | Turns the colors of messages on or off. Default: on if the terminal supports them.    |
| `--no-interaction`     | None                | Has no effect, because the commands ask no questions.                                 |
| `--help`               | None                | Shows the arguments and options of the command.                                       |
| `--version`            | None                | Shows the version of Sanitizer.                                                       |

## `export db` and `check db`

```text
sanitizer.phar export db [options] [<file>]
sanitizer.phar check db [options]
```

`export db` writes the dump to `<file>`. Without a file, it writes the dump to standard output. `check db` checks the rules and writes no dump. Both commands have the same options:

| Option               | Variable                        | Value                                                                                       |
|----------------------|---------------------------------|---------------------------------------------------------------------------------------------|
| `--host`             | `SANITIZER_DB_HOST`             | The host of the server.                                                                     |
| `--port`             | `SANITIZER_DB_PORT`             | The port of the server.                                                                     |
| `--socket`           | `SANITIZER_DB_SOCKET`           | The path of a Unix socket, in place of a host and a port.                                   |
| `--user`             | `SANITIZER_DB_USER`             | The database user.                                                                          |
| None                 | `SANITIZER_DB_PASSWORD`         | The password.                                                                               |
| `--database`         | `SANITIZER_DB_DATABASE`         | The name of the database. Required if you set any other part of the connection.             |
| `--ssl-ca`           | `SANITIZER_DB_SSL_CA`           | The path of a CA certificate. Without it, Sanitizer warns about a server on another machine. |
| `--structure-tables` | `SANITIZER_DB_STRUCTURE_TABLES` | More tables to write without their rows. A comma-separated list of names, `*` allowed.      |
| `--exclude-tables`   | `SANITIZER_DB_EXCLUDE_TABLES`   | More tables to leave out completely. A comma-separated list of names, `*` allowed.          |

When no part of the connection is set, Sanitizer [asks Drush for the connection](export-database.md#connect-to-a-drupal-site).

The exit code of `export db` shows the result:

| Exit code | Meaning                                                                    |
|-----------|----------------------------------------------------------------------------|
| 0         | The dump is complete.                                                      |
| 1         | Drush, the connection, the disk or the export failed.                      |
| 2         | The command line or the configuration is wrong. Nothing was written.        |
| Over 128  | A signal stopped the run, such as 130 for <kbd>Ctrl-C</kbd>.               |

`check db` has these exit codes:

| Exit code | Meaning                                               |
|-----------|-------------------------------------------------------|
| 0         | The rules are valid.                                  |
| 1         | Drush or the connection failed.                       |
| 2         | The command line or the configuration is wrong.        |

## `export files`

```text
sanitizer.phar export files [options] <source> [<directory>]
```

`export files` writes the copy of `<source>` to `<directory>`, which has to be empty or new. With neither `<directory>` nor `--in-place`, it writes a tar archive to standard output. It has these options:

| Option        | Variable                   | Value                                                                                                     |
|---------------|----------------------------|-----------------------------------------------------------------------------------------------------------|
| `--exclude`   | `SANITIZER_FILES_EXCLUDE`  | More paths to leave out. A comma-separated list, `*` and `**` allowed.                                    |
| `--cache-dir` | `SANITIZER_CACHE_DIR`      | The directory for generated dummies. Default: `$XDG_CACHE_HOME/sanitizer`, or `~/.cache/sanitizer` without that variable.        |
| `--in-place`  | `SANITIZER_FILES_IN_PLACE` | Replaces the files in `<source>` itself. The variable is `1` or `0`. `--no-in-place` wins over it. |

The exit code shows the result:

| Exit code | Meaning                                                                              |
|-----------|--------------------------------------------------------------------------------------|
| 0         | The copy is complete.                                                                |
| 1         | A file or a directory can't be read or written.                                      |
| 2         | The command line, configuration, target or cache is wrong. Nothing was written.      |
| Over 128  | A signal stopped the run, such as 130 for <kbd>Ctrl-C</kbd>.                         |

After any code except 0, a directory that `--in-place` changed can still have files with their real content.

## `check files`

```text
sanitizer.phar check files [options] <source>
```

`check files` shows the action for each file in `<source>` and writes nothing. It has 1 option of its own:

| Option      | Variable                  | Value                                                                  |
|-------------|---------------------------|------------------------------------------------------------------------|
| `--exclude` | `SANITIZER_FILES_EXCLUDE` | More paths to leave out. A comma-separated list, `*` and `**` allowed. |

The exit code shows the result:

| Exit code | Meaning                                                                     |
|-----------|-----------------------------------------------------------------------------|
| 0         | The check is complete.                                                      |
| 1         | The directory or a directory in it can't be read. The output has no totals. |
| 2         | The command line or the configuration is wrong. No file was checked.         |
