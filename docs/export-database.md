# Export a database

Follow this page to write a sanitized dump of a MySQL or MariaDB database. For a Drupal site, start with the [quick start](../README.md#quick-start-for-drupal).

`export db` reads the database, applies the rules in `sanitizer.yml` and writes the dump. A column without a rule is exported as it is.

## Before you begin

You need a database user with the `SELECT` and `SHOW VIEW` privileges. To copy triggers too, grant the user `TRIGGER`. Without that privilege, the server hides the triggers, and the dump leaves them out without an error.

## Write a dump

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

   For the other rules, see [Configuration](configuration.md#rules-for-tables).

2. Set the password in the `SANITIZER_DB_PASSWORD` variable. It has no option, because other users of the machine can see the options of a running command.
3. Check the rules:

   ```bash
   ./sanitizer.phar check db --host=127.0.0.1 --user=reader --database=site
   ```

4. Write the dump to a file:

   ```bash
   ./sanitizer.phar export db --host=127.0.0.1 --user=reader --database=site dump.sql
   ```

5. Confirm that the exit code is 0. `dump.sql` then has a complete dump that only its owner can read.

The dump doesn't delete existing tables, so load it into an empty database.

Sanitizer writes the dump to a temporary file in the same directory and renames it when the dump is complete. A failed or interrupted run removes the temporary file and leaves an existing `dump.sql` unchanged. If PHP can't start `sh`, an interrupted run leaves the temporary file, named `.sanitizer-*.tmp`.

`dump.sql` can also be a link to an existing file, or a named pipe. In a directory that other users can write to, Sanitizer refuses a link or a pipe that belongs to neither you nor the owner of the directory.

## Read the report

After a complete dump, `export db` prints a report to standard error. It lists the tables written without data, then the tables and columns that have rules:

```text
Tables without data: 2
  sessions
  watchdog
Tables with rules: 1
  customer: email, name
```

The report has only names and numbers. To find data that the rules miss, compare it with the columns of your database.

## Compress a dump

Without a filename, the dump goes to standard output:

```bash
./sanitizer.phar export db | gzip > dump.sql.gz
```

A failed run can leave an incomplete dump there. Before you use it, check the exit code of `export db`. In Bash, run `set -o pipefail` first, so the pipeline returns that code.

## Connect to a server

Set the connection with [options or variables](commands.md#export-db-and-check-db). Use `--host` and `--port`, or `--socket` for a Unix socket.

With `--ssl-ca`, the connection uses TLS or fails. The certificate of the server must be signed by that CA and must name the host that you connect to.

Without `--ssl-ca`, the connection isn't encrypted and nothing checks the server, so anyone on the network between them can read the real data. Use that only for a server on the same machine or a network that you trust.

`export db` and `check db` print a warning when a connection doesn't use TLS and the server isn't on the same machine. The run continues. A server is on the same machine when you connect by socket, to `localhost` or to a loopback address, such as `127.0.0.1`. Any other name gets the warning, also the name of a container on the same machine.

## Connect to a Drupal site

For a Drupal site with Drush 13, 14 or 15, set no part of the connection:

```bash
./sanitizer.phar export db dump.sql
```

Sanitizer then asks Drush for the connection that Drupal uses, by host or by socket, with its TLS options. The [warning about TLS](#connect-to-a-server) applies here too. If Sanitizer can't read a TLS option, it stops before it connects. It looks for `vendor/bin/drush` in the directory of `sanitizer.yml`, then in the current directory. Drush 15 runs its commands with Drupal's `vendor/bin/dr`, so Sanitizer runs that when `drush` says to use it.

If you set any part of the connection, Sanitizer doesn't ask Drush, so set the name of the database and all the other parts that the server needs. This way, the password of the site never goes to another server.

### Choose a site of a multisite

The variable depends on the version of Drush:

| Drush     | Variable               | Example                    |
|-----------|------------------------|----------------------------|
| 13 and 14 | `DRUSH_OPTIONS_URI`    | `https://example.com`      |
| 15        | `DRUPAL_DEV_SITE_PATH` | `sites/example.com`        |

`vendor/bin/dr` ignores the address of a site and returns the connection of the default site. With Drush 15, Sanitizer therefore refuses to export a multisite when `DRUSH_OPTIONS_URI` or `DRUPAL_URI` is set without `DRUPAL_DEV_SITE_PATH`.

## Skip more tables in 1 run

To skip more tables than the profile does, use these options. Both add to the rules of the profile and its preset:

| Option               | In the dump                    |
|----------------------|--------------------------------|
| `--structure-tables` | The tables without their rows. |
| `--exclude-tables`   | Nothing.                       |

Each one takes a comma-separated list of table names. In a name, `*` stands for any characters. Quote the list, so the shell doesn't expand `*`:

```bash
./sanitizer.phar export db --structure-tables='log,cache_*' --exclude-tables='legacy_*' dump.sql
```

Check the spelling of each name, because a name that matches no table is ignored. To list the names that match nothing, run `check db` with the same options.

Skipped rows and tables can leave gaps in the dump:

- Rows of other tables can point to a skipped row with a foreign key. The dump loads, but these rows point to nothing. `check db` lists the tables with these rows.
- A view that uses an excluded table stays in the dump, so the dump fails to load. A trigger that uses one loads, but fails when it runs. Use `--structure-tables` for such a table, or exclude the view too.

## Check the rules

`check db` checks the rules against the database in seconds and writes no dump. Run it after you change the rules or the database.

`export db` runs the same checks before it writes a dump, so it refuses every rule that `check db` refuses. The checks find:

- Rules for columns that don't exist
- Unknown keys and replacements
- Wrong or missing parameters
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

## What's next

- To write the rules, read [Configuration](configuration.md).
- For the options and exit codes, read [Commands](commands.md#export-db-and-check-db).
- For the files of the site, read [Export files](export-files.md).
