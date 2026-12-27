# Review a configuration change

This page is for the person who reviews a change to `sanitizer.yml`. It lists what in a change can expose real data, and which parts of the file run as code.

A change of 1 word can put real data in every copy that's made later. Review it with the same care as a change to the permissions of the site.

## What runs as code

The rules in the file can't run PHP code of their own or a shell command. 2 keys still run something:

- **`where` is SQL.** The server runs it on the source database during `export db`, in a read-only transaction and with the privileges of the database user. It can read any table that the user can read. A slow condition or a function such as `SLEEP()` can put load on the production server.
- **`faker` calls a function of the Faker library by name.** Sanitizer refuses the ones that copy, download or create files or run another function.

`check db` sends each `where` to the server to check its syntax, but doesn't run it. A valid `where` can still select the wrong rows.

When no option or variable sets the connection, `export db` and `check db` also run the project's own `vendor/bin/drush` or `vendor/bin/dr`. A change to that code isn't visible in `sanitizer.yml`.

## Changes to the database rules

Look for these changes:

| Change                                                            | What it can expose                                                                      |
|-------------------------------------------------------------------|-----------------------------------------------------------------------------------------|
| A rule or a whole table entry is removed                          | The real values, unless the preset or a pattern still has a rule.                       |
| A rule becomes `keep`                                             | The real values. `keep` also switches off a rule of the preset.                         |
| `structure` or `exclude` becomes `keep`                           | Every row of the table.                                                                 |
| `preset` is removed                                               | Everything that only the preset protected.                                              |
| `where` is removed or changed                                     | Rows that the old condition left out.                                                   |
| A rule with `when` and `keep` is added or changed                 | The real values of the rows that match.                                                 |
| A `{column}` is added to a `template`                             | The real value of the column that it names.                                             |
| A path is removed from `values`                                   | The real value at that path.                                                            |
| `value`, `when` or `arguments` has a real name or address         | That value, to everyone who can read the repository.                                    |
| `sanitizer.profile` names another profile                         | Everything that the new profile doesn't protect.                                        |

A misspelled table name isn't an error, so the table that it was for gets no rule. `check db` lists these names under `Rules that match no table`.

## Changes to the files rules

Look for these changes:

| Change                                       | What it can expose                                                                                              |
|----------------------------------------------|-----------------------------------------------------------------------------------------------------------------|
| A `keep` rule is added                       | The real content of every file that it matches. `'**': keep` matches all of them.                               |
| A `keep` rule moves down                     | The real files that an earlier rule replaced or left out. The last matching rule wins.                          |
| A `dummy` or `exclude` rule is removed       | The real files, if a `keep` rule matches them too.                                                              |
| A rule with `file` is added                  | The content of that file. An absolute path can name any file that the user of the run can read.                 |
| A replacement file changes                   | Its content goes into every copy, so check that it has no personal data.                                        |

## Changes to the site

A column without a rule is exported with its real values, so a change to the site can expose data without a change to `sanitizer.yml`. Ask for new rules when a pull request adds one of these:

- A module that has tables of its own
- A field for personal data
- A column in a custom table
- A new name for a table that has a rule
- An API key or another secret in the `config` table

## Check the result

To review a change:

1. Run `check db`, and read the list under `Rules that match no table`.
2. Run `check files` before and after the change, and compare the lines that start with `keep`.
3. Export a dump, and compare the tables and columns in [its report](export-database.md#read-the-report) with the report of the old rules. If a column is missing from the new report, the dump has its real values.
4. Load the dump into an empty database, and search it for a name and an address that you know are in the source. A dump has `BLOB` columns such as `config.data` as hexadecimal text, so a search in the file itself misses them.
