# Configuration

This page describes every key of `sanitizer.yml`, the configuration file of Sanitizer: profiles, rules for the database and rules for files.

Sanitizer reads `sanitizer.yml` in the current directory. To use another file, set [`--config`](commands.md#options-of-every-command). The file has no passwords, so you can keep it in the repository of the site. On this page, the dump is the result of `export db`. The copy is the site that you make from the dump and from the result of `export files`.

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
| `db.tables`         | The [rules for tables](#rules-for-tables). To export the database without rules of your own, write `db: {}`. |
| `files.map`         | The [rules for files](#rules-for-files). To export files without rules of your own, write `map: {}`. |
| `files.dummy.text`  | The [text of generated dummies](#text-of-the-dummies). Optional.                                   |

Sanitizer checks the keys of every profile in each run. An unknown key is an error. A key with nothing after it is an error too, so write `{}` for an empty section.

## Rules for tables

Each entry in `tables` is for the table with that name. In a name, `*` stands for any characters, and upper and lower case differ. In the name of a column, case doesn't matter. An entry is 1 of these words, or a group of keys:

| Word        | In the dump                 |
|-------------|-----------------------------|
| `keep`      | The table with its rows.    |
| `structure` | The table without its rows. |
| `exclude`   | Nothing.                    |

These are the 3 keys of a group:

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
      card_holder:
        replace: setValue
        value: 'Test Customer'
```

YAML needs quotes around a name that starts with `*`.

A view has no rows of its own, so it can only have `keep` or `exclude`. Anything else under its exact name is an error, such as `structure` or `columns`. A name with `*` that matches a view leaves it in the dump, unless its word or `mode` is `exclude`.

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

All matching entries count, and their columns add up. Their order doesn't matter, unlike the order of [rules for files](#when-2-rules-match-a-file). When 2 of them set the same column, `mode` or `where`, these rules decide:

1. The profile wins over its preset.
2. An exact name wins over a pattern.
3. 2 patterns that disagree are an error. To solve it, add an entry with the exact name of the table.

In this example, `user__field_phone` gets both rules:

```yaml
tables:
  user__*:
    columns:
      langcode:
        replace: setValue
        value: en
  user__field_phone:
    columns:
      field_phone_value: randomizeNumber
```

## Rules for columns

A rule for a column names a replacement, which is the way to create the new value. You can write the rule in 2 ways:

- For a replacement without parameters, write its name: `phone: randomizeNumber`.
- For a replacement with parameters, write its name after `replace`, and each parameter on a line of its own under it.

This example uses each of the 10 replacements:

```yaml
tables:
  customer:
    columns:
      email: randomizeEmail
      phone: randomizeNumber
      nickname: randomizeText
      notes: setNull
      country: keep
      card_holder:
        replace: setValue
        value: 'Test Customer'
      username:
        replace: template
        text: 'user{id}'
      born:
        replace: faker
        formatter: date
        arguments:
          - Y-m-d
          - '2005-12-31'
      settings:
        replace: jsonData
        values:
          contact.email: randomizeEmail
      profile:
        replace: serializedData
        values:
          contact.phone: randomizeNumber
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
| `faker`           | A made-up value that looks real, such as a name. See [Use Faker](#use-faker).                                  | `formatter`, and `arguments` (optional) |
| `jsonData`        | The same JSON with [new values at some paths](#values-inside-json-and-serialized-php).                         | `values`                                |
| `serializedData`  | The same serialized PHP with [new values at some paths](#values-inside-json-and-serialized-php).               | `values`                                |

Follow these rules when you choose a replacement:

- A value that is `NULL` in the site stays `NULL`, whatever the replacement. An empty text stays empty with the 3 `randomize` replacements, `jsonData` and `serializedData`.
- For a column with a unique index, use `template` with the ID of the row. Random and made-up values can repeat, and a dump with a repeated value fails to load.
- The 3 `randomize` replacements, `jsonData` and `serializedData` work on text and binary columns. `randomizeNumber` also works on number columns, and `jsonData` on `JSON` columns.
- A spatial or vector column takes only `setNull` and `keep`.
- A generated column can't have a rule. Write the rule for the columns that the server fills it from.
- A new value that doesn't fit its column ends the run with an error.

### Write a template

In `text`, `{column}` stands for the value of that column in the same row. To write a brace, double it:

```yaml
columns:
  label:
    replace: template
    text: 'Customer {id} of {{shop}}'
```

The value of `label` for row 7 is `Customer 7 of {shop}`.

`{column}` writes the real value, so use only columns without personal data. A binary column, a generated column or a column with a rule other than `keep` is an error there.

### Use Faker

[Faker](https://fakerphp.org) is a PHP library that makes up values that look real, such as names, addresses and dates. It ships with Sanitizer. Use it when people who work with the copy need realistic data on the screen.

A formatter is a function of Faker that makes up 1 kind of value. Name it in `formatter`:

```yaml
columns:
  name:
    replace: faker
    formatter: name
  mail:
    replace: faker
    formatter: safeEmail
```

For each row, Sanitizer calls the formatter and writes the result in place of the real value:

| Column | In the site        | In the copy           |
|--------|--------------------|-----------------------|
| `name` | `Ava Lindstrom`    | `Travis Abbott DVM`   |
| `mail` | `ava@mail.example` | `jonas90@example.com` |

These formatters fit common columns. The [Faker documentation](https://fakerphp.org/formatters/) lists the others:

| Formatter       | Example of a value                          |
|-----------------|---------------------------------------------|
| `name`          | `Travis Abbott DVM`                         |
| `firstName`     | `Abigail`                                   |
| `lastName`      | `Hilpert`                                   |
| `safeEmail`     | `jonas90@example.com`                       |
| `userName`      | `wehner.georgiana`                          |
| `phoneNumber`   | `(817) 706-3795`                            |
| `streetAddress` | `9186 Crist Brooks`                         |
| `city`          | `Bergstromshire`                            |
| `company`       | `Reinger-Johnston`                          |
| `jobTitle`      | `Carpet Installer`                          |
| `sentence`      | `Rem et cum veniam officiis nihil.`         |
| `date`          | `1970-12-07`                                |
| `numberBetween` | `74`, with the arguments `18` and `90`      |

Some formatters take arguments, which limit or format the value. Write them as a list in `arguments`, in the order that the Faker documentation gives. For example, `numberBetween` takes the lowest and the highest number. `date` takes a format and the latest date:

```yaml
columns:
  born:
    replace: faker
    formatter: date
    arguments:
      - Y-m-d
      - '2005-12-31'
```

The values of `born` are then dates up to the end of 2005. Quote each date, because YAML turns a date without quotes into a number.

Know these limits before you use Faker:

- **Every value is random.** It has no link to the real value, and the next export has other values. A person who is in 2 tables gets a separate made-up name in each.
- **Values can repeat.** For a column with a unique index, use [`template`](#write-a-template).
- **Names, addresses and phone numbers are in the US style.** `sentence` and other texts are made-up Latin.
- **`email` can make up an address that exists.** Use `safeEmail`, which writes only addresses at `example.com`, `example.net` and `example.org`.
- **It's the slowest replacement.** [Time and memory](../README.md#time-and-memory) has the numbers.

Sanitizer refuses the formatters that copy, download or create files or run a function, such as `file` and `image`. It also refuses the ones that don't return a text or a number, such as `dateTime`.

### Use another rule for some rows

A column can have a list of rules. Each row gets the first one that fits. `when` names columns and the values that they need to have:

```yaml
columns:
  mail:
    - replace: keep
      when:
        uid: 0
    - replace: template
      text: 'user+{uid}@localhost.localdomain'
  name:
    - replace: keep
      when:
        status:
          - staff
          - bot
        blocked: 0
    - replace: faker
      formatter: name
```

Follow these rules for a list:

- Write `when` in every rule except the last one, which is for all other rows.
- To accept any of several values, write a list, such as the one under `status`.
- With several columns in `when`, a row has to match all of them.
- To match `NULL`, write `null`.

`when` compares the real values. Text has to match exactly, with upper and lower case. A binary or generated column in `when` is an error.

### Values inside JSON and serialized PHP

`jsonData` and `serializedData` replace values inside a structure. In `values`, a path is the keys on the way to the value, with dots between them. This example replaces the addresses that Drupal notifies about updates:

```yaml
tables:
  config:
    columns:
      data:
        - replace: serializedData
          when:
            name: update.settings
          values:
            notification.emails:
              replace: setValue
              value: admin@example.com
        - keep
```

These rules apply to `values`:

- A value at a path that you don't name stays real.
- A path to a value that holds other values replaces all of them, at any depth. The keys stay.
- When 2 paths lead to the same value, the longer one wins, in any order of the lines.
- A key with a dot in its name can't be reached. Use the path of the key that holds it, which replaces everything in that key.
- Each rule can be any replacement except `jsonData` and `serializedData`. It can't have `when`.

If Sanitizer can't read the JSON or the serialized PHP of a row, the dump has `{}` or `a:0:{}` in its place. The same happens when a path leads into a PHP object or a single value, such as `contact.email` in a row where `contact` is a text. The report that `export db` prints counts these rows, and it lists the paths that no row had.

## Rules for files

Sanitizer replaces the content of every file with a dummy, which is a small generated file of the same type. To treat some files differently, write rules for them under `files.map`.

`map` connects files to actions. Each entry in it is 1 rule with 2 parts:

- Before the colon, a pattern says which files the rule is for, such as `'forms/*.pdf'`.
- After the colon, an action says what the copy gets in place of those files, such as `exclude`. `file` needs a path and `dummy` can have a text, each on the next line.

This example uses the 4 actions, and `dummy` both with and without a text:

```yaml
files:
  map:
    'logo.svg': keep
    'photos/**': dummy
    'pages/*.html':
      dummy: 'A dummy page.'
    'forms/*.pdf':
      file: dummies/form.pdf
    'tmp/**': exclude
```

The rules have these results:

| Pattern          | Action                | Files                     | In the copy                                       |
|------------------|-----------------------|---------------------------|---------------------------------------------------|
| `'logo.svg'`     | `keep`                | `logo.svg`                | The real file.                                    |
| `'photos/**'`    | `dummy`               | Everything in `photos`    | A dummy of the same type.                         |
| `'pages/*.html'` | `dummy` with a text   | The HTML files in `pages` | A dummy that says `A dummy page.`                 |
| `'forms/*.pdf'`  | `file` with a path    | The PDF files in `forms`  | The content of your own file, `dummies/form.pdf`. |
| `'tmp/**'`       | `exclude`             | Everything in `tmp`       | Nothing. The files are left out.                  |

The path of your own file starts from the directory of `sanitizer.yml`. Create this file yourself. It replaces only files of its [own type](#extensions-that-share-a-type). With the pattern `'forms/**'` and the same PDF, `forms/leave.docx` gets a dummy.

### When 2 rules match a file

The last rule that matches a file wins. Write the general rule first and the exception after it:

```yaml
files:
  map:
    'photos/**': keep
    'photos/staff/**': dummy
```

These rules have the following results:

| File                   | Rules that match                    | In the copy   |
|------------------------|-------------------------------------|---------------|
| `photos/beach.jpg`     | `photos/**`                         | The real file |
| `photos/staff/ava.jpg` | `photos/**`, then `photos/staff/**` | A dummy       |
| `cv.pdf`               | None                                | A dummy       |

In the opposite order, `photos/**` would win for both photos, and the copy would have the real photo of Ava.

A preset has rules of its own, which can keep or leave out files. The [`drupal` preset](drupal-preset.md#rules-for-files) does both. Its rules go before yours, so yours win.

### Patterns

A pattern is compared with the path of each file inside the directory that you export. For `export files sites/default/files`, the pattern for `sites/default/files/icons/home.svg` is `icons/home.svg`. These are examples of patterns:

| Pattern         | Matches                                                | Doesn't match          |
|-----------------|--------------------------------------------------------|------------------------|
| `logo.svg`      | `logo.svg`                                             | `uploads/logo.svg`     |
| `icons/*`       | `icons/home.svg`                                       | `icons/social/x.svg`   |
| `icons/**`      | `icons/home.svg`, `icons/social/x.svg`                 | `old/icons/home.svg`   |
| `**/*.pdf`      | `report.pdf`, `2024/report.pdf`, `2024/SCAN.PDF`       | `2024/report.pdf.txt`  |
| `**/private/**` | `private/a.txt`, `2024/private/b/a.txt`                | `private.txt`          |

`*` stands for any characters except `/`. `**` stands for any number of directories, and has to be a whole part of the path. At the end of a pattern, it stands for every file below. Upper and lower case are the same for all letters, so `É.pdf` also matches `é.pdf`.

A pattern that starts with `/` is a regular expression of PHP. It can match any part of the path, so `/invoice-\d+/i` matches `2024/Invoice-7.pdf`. To match only at the start of the path, write `^` after the first `/`. Without `i` at the end, upper and lower case differ. `i` alone covers only the letters `A` to `Z`. For all letters, use `iu`. This rule leaves out every file with `invoice-` and a number in its path:

```yaml
map:
  '/invoice-\d+/i': exclude
```

### Text of the dummies

A generated dummy shows the first of these texts that is set:

1. The text in the rule for the file, after `dummy`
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
| `docx`, `docm`, `dotx`, `xlsx`, `xlsm`, `xltx`, `pptx`, `pptm`, `potx`, `ppsx`           | An Office document with the text.                           |
| `odt`, `ods`, `odp`, `odg`, `fodt`, `fods`, `fodp`, `fodg`                               | An OpenDocument file with the text.                         |
| `zip`, `tar`, `gz`, `tar.gz`                                                             | An archive with the text in it.                             |
| `png`, `jpg`, `gif`, `webp`, `avif`                                                      | An image of the same size, with the text if it fits. If PHP has no `gd` extension, a small image. |
| `svg`, `svgz`                                                                            | A drawing of the same size, with the text.                  |
| `doc`, `xls`, `ppt`, `7z`, `rar`, `xz`, `bz2`, `tar.xz`, `tar.bz2`                       | A valid file that always says `This is a dummy file.`       |
| `aac`, `flac`, `m4a`, `mp3`, `ogg`, `opus`, `wav`, `wma`                                 | A short valid audio file without a text.                    |
| `3gp`, `avi`, `flv`, `mkv`, `mov`, `mp4`, `mpg`, `ogv`, `webm`, `wmv`                    | A short valid video without a text.                         |
| Any other type                                                                           | An empty file.                                              |

The text is plain text, so `<b>` in an HTML dummy shows as those 3 characters.

### Extensions that share a type

The type of a file comes from its extension, in upper or lower case. These extensions count as another type:

| Extension              | Type      |
|------------------------|-----------|
| `log`, `md`, `text`    | `txt`     |
| `htm`                  | `html`    |
| `tsv`                  | `csv`     |
| `yaml`                 | `yml`     |
| `jpeg`, `jpe`, `jfif`  | `jpg`     |
| `jar`                  | `zip`     |
| `tgz`                  | `tar.gz`  |
| `tbz`, `tbz2`          | `tar.bz2` |
| `txz`                  | `tar.xz`  |
| `oga`                  | `ogg`     |
| `m4v`                  | `mp4`     |
| `mpeg`                 | `mpg`     |

## What's next

- To check the rules, run [`check db`](export-database.md#check-the-rules) and [`check files`](export-files.md#check-the-rules).
- To review a change to the rules, read [Review a configuration change](review-configuration.md).
