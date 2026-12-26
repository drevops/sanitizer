# Configuration

This page describes every key of `sanitizer.yml`, the configuration file of Sanitizer: profiles, rules for the database and rules for files.

Sanitizer reads `sanitizer.yml` in the current directory. To use another file, set [`--config`](commands.md#options-of-every-command). The file has no passwords, so you can keep it in the repository of the site. On this page, the dump is the result of `export db`, and the copy is the result of `export files`.

## Profiles

A profile is a named set of rules. The file can have several, and each run uses 1 of them:

```yaml
sanitizer:
  profile: site
profiles:
  site:
    preset: drupal
    db:
      tables:
        watchdog: keep
    files:
      map:
        'logo.svg': keep
      dummy:
        text: 'This file is not in the copy.'
  small:
    preset: drupal
    db:
      tables:
        legacy_*: exclude
```

These are all the keys:

| Key                 | Value                                                                                              |
|---------------------|----------------------------------------------------------------------------------------------------|
| `sanitizer.profile` | The profile to use when [`--profile`](commands.md#options-of-every-command) isn't set.             |
| `profiles.<name>`   | The rules, with a `db` section, a `files` section or both.                                         |
| `preset`            | A set of rules to start from. The only preset is [`drupal`](drupal-preset.md). Optional.           |
| `db.tables`         | The [rules for tables](#rules-for-tables). Without rules of your own, write `db: {}`.              |
| `files.map`         | The [rules for files](#rules-for-files). Without lines of your own, write `map: {}`.               |
| `files.dummy.text`  | The [text of generated dummies](#text-of-the-dummies). Optional.                                   |

Sanitizer checks the keys of every profile in each run. An unknown key is an error, and so is a key with nothing after it. `{}` is an empty value and is accepted.

## Rules for tables

Each entry in `tables` is for the table with that name. In a name, `*` stands for any characters, and upper and lower case differ. An entry is 1 of these words, or a map:

| Word        | In the dump                 |
|-------------|-----------------------------|
| `keep`      | The table with its rows.    |
| `structure` | The table without its rows. |
| `exclude`   | Nothing.                    |

A map can have these 3 keys:

| Key       | Value                                                                                    |
|-----------|------------------------------------------------------------------------------------------|
| `mode`    | `keep`, `structure` or `exclude`. Default: `keep`, or the mode of another matching entry. |
| `where`   | An SQL condition. Only the rows that match it are in the dump.                           |
| `columns` | A [rule for each column](#rules-for-columns). A column without one is exported as it is. |

This example uses all of them:

```yaml
tables:
  '*_log': structure
  old_backup_*: exclude
  payment:
    mode: keep
    where: "status <> 'failed'"
    columns:
      card_holder: {replace: setValue, value: Test Customer}
```

YAML needs quotes around a name that starts with `*`.

### Export only some tables

To leave out every table except the ones you name, exclude `*` and set `mode: keep` for each table:

```yaml
tables:
  '*': exclude
  customer:
    mode: keep
    columns:
      email: randomizeEmail
```

### When 2 entries match a table

All matching entries count, and their columns add up. Their order doesn't matter. When 2 of them set the same column, `mode` or `where`, these rules decide:

1. The profile wins over its preset.
2. An exact name wins over a pattern.
3. 2 patterns that disagree are an error. To solve it, add an entry with the exact name of the table.

In this example, `user__field_phone` gets both rules:

```yaml
tables:
  user__*:
    columns:
      langcode: {replace: setValue, value: en}
  user__field_phone:
    columns:
      field_phone_value: randomizeNumber
```

## Rules for columns

A replacement is a way to create the new value. A rule is the name of a replacement, or a map with the name in `replace` and its parameters beside it. This example uses each of the 10 replacements:

```yaml
tables:
  customer:
    columns:
      email: randomizeEmail
      phone: randomizeNumber
      nickname: randomizeText
      notes: setNull
      country: keep
      card_holder: {replace: setValue, value: Test Customer}
      username: {replace: template, text: 'user{id}'}
      born: {replace: faker, formatter: date, arguments: ['Y-m-d', '2005-12-31']}
      settings: {replace: jsonData, values: {contact.email: randomizeEmail}}
      profile: {replace: serializedData, values: {contact.phone: randomizeNumber}}
```

These are the replacements and their parameters:

| Replacement       | New value                                                                                                      | Parameters                              |
|-------------------|----------------------------------------------------------------------------------------------------------------|-----------------------------------------|
| `keep`            | The real value.                                                                                                | None                                    |
| `setNull`         | `NULL`. The column has to accept `NULL`.                                                                       | None                                    |
| `setValue`        | The same text or number in every row.                                                                          | `value`                                 |
| `template`        | A text with values of other columns, such as `{id}`.                                                           | `text`                                  |
| `randomizeText`   | Random lowercase letters and digits, as many as the real value has characters, but at least 3.                 | None                                    |
| `randomizeNumber` | A random digit for each digit. Everything else stays, such as spaces.                                          | None                                    |
| `randomizeEmail`  | A random name at `example.com`, `example.net` or `example.org`.                                                | None                                    |
| `faker`           | A made-up value from a [formatter of Faker](https://fakerphp.org/formatters/), in US English.                  | `formatter`, and `arguments` (optional) |
| `jsonData`        | The same JSON with [new values at some paths](#values-inside-json-and-serialized-php).                         | `values`                                |
| `serializedData`  | The same serialized PHP with [new values at some paths](#values-inside-json-and-serialized-php).               | `values`                                |

Follow these rules when you choose a replacement:

- `NULL` stays `NULL`. An empty text stays empty with the 3 `randomize` replacements, `jsonData` and `serializedData`.
- For a column with a unique index, use `template` with the ID of the row. Random and made-up values can repeat, and a dump with a repeated value fails to load.
- `randomizeText`, `randomizeEmail` and `serializedData` need a text or binary column. `randomizeNumber` also works on numbers, and `jsonData` on `JSON` columns.
- A spatial or vector column takes only `setNull` and `keep`.
- A generated column can't have a rule. Write the rule for the columns that the server fills it from.
- A new value that doesn't fit its column ends the run with an error.

### Write a template

In `text`, `{column}` stands for the value of that column in the same row. To write a brace, double it:

```yaml
columns:
  label: {replace: template, text: 'Customer {id} of {{shop}}'}
```

The value of `label` for row 7 is `Customer 7 of {shop}`.

`{column}` writes the real value, so use only columns without personal data. A column that has a rule of its own is an error there.

### Use Faker

`formatter` is the name of the formatter, and `arguments` is a list for it. Quote each date:

```yaml
columns:
  name: {replace: faker, formatter: name}
  born: {replace: faker, formatter: date, arguments: ['Y-m-d', '2005-12-31']}
```

Sanitizer refuses the formatters that copy, download or create files or run a function, such as `file` and `image`. It also refuses the ones that don't return a text or a number, such as `dateTime`.

`faker` is the slowest replacement. [Time and memory](../README.md#time-and-memory) has the numbers.

### Use another rule for some rows

A column can have a list of rules. Each row gets the first one that fits. `when` names columns and the values that they need to have:

```yaml
columns:
  mail:
    - {replace: keep, when: {uid: 0}}
    - {replace: template, text: 'user+{uid}@localhost.localdomain'}
  name:
    - {replace: keep, when: {status: [staff, bot], blocked: 0}}
    - {replace: faker, formatter: name}
```

Follow these rules for a list:

- Write `when` in every rule except the last one, which is for all other rows.
- To accept any of several values, write a list, such as `[staff, bot]`.
- With several columns in `when`, a row has to match all of them.
- To match `NULL`, write `null`.

`when` compares the real values. Text has to match exactly, with upper and lower case.

### Values inside JSON and serialized PHP

`jsonData` and `serializedData` replace values inside a structure. In `values`, a path is the keys on the way to the value, with dots between them. This example replaces the addresses that Drupal notifies about updates:

```yaml
tables:
  config:
    columns:
      data:
        - replace: serializedData
          when: {name: update.settings}
          values:
            notification.emails: {replace: setValue, value: admin@example.com}
        - keep
```

These rules apply to `values`:

- A value at a path that you don't name stays real.
- A path to a list or a map replaces every value in it, at any depth. The keys stay.
- The longest path wins, in any order of the lines.
- A key with a dot in its name can't be reached. Use the path above it.
- Each rule can be any replacement except `jsonData` and `serializedData`. It can't have `when`.

If Sanitizer can't read a value, the dump has an empty structure in its place. The report counts these values, and it lists the paths that no row had.

## Rules for files

Each line of `files.map` has a pattern and an action. The last line that matches a file wins, so write general lines first and exceptions after them. A file that no line matches gets a generated dummy:

```yaml
map:
  '**': keep
  'private/**': dummy
  'private/logo.svg': keep
  'pages/*.html': {dummy: 'A dummy page.'}
  'forms/*.pdf': {file: dummies/form.pdf}
  '/invoice-\d+/i': dummy
  'tmp/**': exclude
```

The lines of a preset go before yours, so yours win.

These are the actions:

| Action            | In the copy                                                                         |
|-------------------|-------------------------------------------------------------------------------------|
| `keep`            | The real content.                                                                   |
| `dummy`           | A generated file of the same type.                                                  |
| `{dummy: <text>}` | A generated file with this text.                                                    |
| `{file: <path>}`  | The content of your own file. The path starts from the directory of `sanitizer.yml`. |
| `exclude`         | Nothing. The file is left out.                                                      |

A file from `file` replaces only files of its own type. With `'forms/**': {file: dummies/form.pdf}`, `forms/leave.docx` gets a generated dummy.

### Patterns

Sanitizer compares a pattern with the path of the file inside the source directory, such as `forms/2024/leave.pdf`:

| Pattern         | Matches                                                | Doesn't match          |
|-----------------|--------------------------------------------------------|------------------------|
| `logo.svg`      | `logo.svg`                                             | `uploads/logo.svg`     |
| `icons/*`       | `icons/home.svg`                                       | `icons/social/x.svg`   |
| `icons/**`      | `icons/home.svg`, `icons/social/x.svg`                 | `old/icons/home.svg`   |
| `**/*.pdf`      | `report.pdf`, `2024/report.pdf`, `2024/SCAN.PDF`       | `2024/report.pdf.txt`  |
| `**/private/**` | `private/a.txt`, `2024/private/b/a.txt`                | `private.txt`          |

`*` stands for any characters except `/`. `**` stands for any number of directories, and has to be a whole part of the path. At the end of a pattern, it stands for every file below. Upper and lower case are the same.

A pattern that starts with `/` is a regular expression of PHP. It can match any part of the path, so `/invoice-\d+/i` matches `2024/Invoice-7.pdf`. To match only at the start, begin with `^`. Without `i` at the end, upper and lower case differ.

### Text of the dummies

A generated dummy shows the first of these texts that is set:

1. The text in the line, such as `{dummy: 'A dummy page.'}`
2. `files.dummy.text` of the profile
3. `This is a dummy file.`

This example sets the text for the whole profile:

```yaml
files:
  map: {}
  dummy:
    text: 'This file is not in the copy.'
```

The type of the file decides if the dummy can show the text:

| Type                                                                                     | Dummy                                                       |
|------------------------------------------------------------------------------------------|-------------------------------------------------------------|
| `txt`, `html`, `csv`, `json`, `xml`, `yml`, `pdf`, `rtf`                                 | A small file with the text.                                 |
| Office files such as `docx`, `xlsx` and `odt`                                            | A document with the text.                                   |
| `zip`, `tar`, `gz`, `tar.gz`                                                             | An archive with the text in it.                             |
| `png`, `jpg`, `gif`, `webp`, `avif`                                                      | An image of the same size, with the text if it fits. Without the `gd` extension, a small image. |
| `svg`, `svgz`                                                                            | A drawing of the same size, with the text.                  |
| `doc`, `xls`, `ppt`, `7z`, `rar`, `xz`, `bz2`, `tar.xz`, `tar.bz2`                       | A valid file that always says `This is a dummy file.`       |
| Audio and video, such as `mp3` and `mp4`                                                 | A short valid file without a text.                          |
| Any other type                                                                           | An empty file.                                              |

The text is plain text, so `<b>` in an HTML dummy shows as those 3 characters.

## What's next

- To check the rules, run [`check db`](export-database.md#check-the-rules) and [`check files`](export-files.md#check-the-rules).
- To review a change to the rules, read [Review a configuration change](review-configuration.md).
