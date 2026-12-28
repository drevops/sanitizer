# AGENTS.md

This file provides guidance to AI agents when working with
code in this repository.


## Project Overview

Sanitizer is a PHP command-line application that makes a sanitized copy of a
site's database and files. It is built on Symfony Console and distributed as a
PHAR attached to each GitHub release. `spec/spec-sanitizer.html` is the
technical specification.


## PHP Application Architecture


### Symfony Console Application

Multi-command CLI application structure:

- **Entry point:** `bin/sanitizer`
- **Application:** `src/Application.php` registers the commands and joins the 2
  words of a command name, such as `export db`, before Symfony Console reads it.
  It also turns every input error of Symfony Console into exit code 2
- **Commands:** `src/Command/` directory

### Database export and check

`DatabaseCommand` reads the connection for `ExportDbCommand` and `CheckDbCommand`.
`src/Database/DatabaseExporter.php` does the work of both. `check()` and `export()`
build the same plan in the same way, so they can't disagree. `check()` stops there:

- It asks `DrushConnection` for the connection only when no part of one is set.
  It never mixes values of the 2 sources. The messages never have any of Drush's
  output, because the password is in it.
- `DrushConnection` supports Drush 13, 14 and 15. It runs the project's
  `vendor/bin/drush sql:conf --all` as a separate process. Keep `--all`: without
  it, Drush runs the `mysql` client with the password as an argument. The `drush`
  of Drush 15 always fails with a message to call `dr`, and only then
  `vendor/bin/dr sql:connect` runs.
  `dr` ignores the address of a site and returns the default site, so
  `checkSite()` refuses an address on a multisite.
- An error before the dump is a `ConfigException` (exit code 2), unless the
  connection failed. An error after it is an `ExportException` (exit code 1).

Only the dump goes to standard output.

`Connection::isExposed()` tells if a connection goes to another machine without TLS.
`DatabaseExporter` then gives a warning, for `check db` too. It names no part of the
connection.

`export()` returns a `Report`, which `ErrorOutputTrait::writeReport()` prints to
standard error. The `Report` of `check()` is the result of `check db`, so it goes
to standard output. `src/Report/Report.php` holds names and counts for any command.
Never add a value from the database, the files or the configuration to it.

### Database rules

Section 5 of the specification defines the format of the rules. The classes in
`src/Database/Rule/` turn it into a plan:

- `RuleParser` checks everything that needs no database: the keys, the names and
  the parameters. `ProfileLoader` runs it on every profile of the file.
- `PlanBuilder` combines the profile, the preset in `resources/presets/<name>.yml`
  and the table options, and checks them against the `Schema`. The server prepares
  each `where`, but doesn't run it.
- `ReplacementFactory` checks each rule against its column and creates a
  `ColumnReplacer`, which picks the first rule that fits a row.
- `ValueChecker` tells if a value fits a column. It runs on a fixed value before the
  dump, and on every new value during the dump.

The replacements are in `src/Database/Replacement/`. Each one gets the real value
and the real row, needs no database and has unit tests. To add one:

1. Create a class that implements `ReplacementInterface`.
2. Add its name and its parameters to `ReplacementName`.
3. Read its parameters in `RuleParser::parseParameters()`, and create it in
   `ReplacementFactory::createReplacement()`.
4. Add the types of columns that it works on to `ReplacementFactory::checkType()`.
5. Describe it in section 5 of the specification and in `docs/configuration.md`.

Keep these rules when you change them:

- A replacement never returns the real value because it can't read it.
  `StructuredData` returns an empty structure and counts the value.
- Never create an object from serialized data.
- Compare the names of columns with `Column::isSameName()`, because the server ignores
  their case.
- No message has a value from the database or from the rules.
- A preset that protects less is a breaking change.

### Dump output

`src/Database/DumpTarget.php` is where the dump goes. A file gets its name only
in `commit()`, after the whole dump is on the disk. A small `sh` process removes
the temporary file when the app ends, however it ends. A PHP signal handler can't
do that: it waits for a blocked query, and many PHP builds have no `pcntl`. The file
is created only after that process ignores signals. PHP opens a path by its name, so
check the open file with `fstat()` too: another user can replace the path at any time.

`src/Database/Dump/` is the streaming export. Each class has 1 job:

- `Connection` prepares the session and starts 1 read-only transaction with a
  consistent snapshot. The transaction lasts as long as the object.
- `Schema` reads the tables, columns, foreign keys, views and triggers.
- `Plan` says for each table whether to copy it, write only its structure or leave
  it out, which rows to read and which columns to change.
- `RowReader` yields the rows of 1 table from an unbuffered query. The connection
  can't run another query until the last row is read.
- `RowTransformer` changes the columns that have rules. It gets the real values, so
  a binary value is its bytes and not hexadecimal text.
- `SqlWriter` writes the structure and the rows. It works without a server, so test
  how a value or a statement is written in `SqlWriterTest`. It fails on an
  incomplete write.
- `Dumper` runs a plan and writes to a `DumpTarget`.

Keep these rules when you change it:

- The SQL mode, character set and time zone of the connection and the dump come
  from the same constants in `Connection`. With different ones, a value could run as
  SQL when the dump is loaded.
- Never write a name from the database in an SQL comment. A line break in the name
  would end the comment.
- The loop in `SqlWriter::writeRows()` runs for every value. Run the benchmark
  after you change it.
- To add a column type that isn't text, add it to `ColumnType`.

`FaithfulTestCase` has the tests of a copy without rules. `ExportDbFaithfulTest`
runs them with `export db`, and `DumperDatabaseTest` with the classes alone. To cover
another column type, add it to `createTables()` there. `ExportDbRulesDatabaseTest`
tests what each rule writes.

### Build a command

To build a command:

1. Create a class in `src/Command/`, such as `ExportDbCommand.php`, that extends
   `ProfileCommand`, `DatabaseCommand` if it needs the database, or `FilesCommand`
   if it needs the files rules. Give it the same command name. If it overrides
   `configure()`, it calls the parent method first.
2. Put the work in `executeProfile()`. It gets the `Profile` of the run:
   `getTables()` and `getFilesMap()` return the rules, and `$directory` is where
   relative paths in them start. `ProfileCommand` turns a `ConfigException` into
   an error message and exit code 2. `DatabaseCommand` and `FilesCommand` have this
   method already: put the work in `executeRules()` or `executeMap()` there.
3. Add each option that takes a value as a `VariableOption`, which names its
   environment variable. Read it with `resolve()`, so the command line wins. An
   option without a value is a `VariableFlag`.
4. Add your class to `Application::getDefaultCommands()`.
5. Add a test in `tests/phpunit/Integration/`.


### Files rules

`src/Files/` decides what happens to each file. `ExportFilesCommand` and
`CheckFilesCommand` extend `FilesCommand`, so both get the same decisions:

- `FilesMap::create()` checks every line of the map and every `--exclude` path. An
  error is a `ConfigException` (exit code 2), before the source is read.
- `FilesMap::decide()` returns a `Decision`: the action, the line that decided and
  the dummy text or the replacement file. It compares every line with every path,
  because an expression that PHP can't compare always gives a dummy.
- `Pattern` is 1 path with wildcards or 1 regular expression. A path ignores the case of
  all letters. Its expression reads UTF-8, so `toUtf8()` replaces every other byte.
- `FileWalker` yields the paths 1 at a time and counts what it leaves out. Never
  collect them in a list. A directory it can't read is a `FilesException` (exit
  code 1).
- `resources/presets/<name>-files.yml` has the lines of a preset. Every preset needs
  this file.

An error message names the pattern of a line, but never its value.

`check files` prints each decision as it's made, then a `Report`. All of it is the
result, so it goes to standard output. Never collect the decisions, because a
directory can have millions of files. To list the lines that match no file, the
command starts with `FilesMap::getRules()` and removes each rule at its first match.
Escape every path with `Report::escapeControls()`, so a file name can't add a column
or a line.

### Files export

`FilesExporter` copies the files 1 by 1. `FilesCounts` creates the `Report` for it
and for `check files`, so both have the same labels:

- It opens a kept file and then checks that no link was on the way, because the site
  can replace a directory with a link at any time. On Linux, `/proc/self/fd` names
  the open file.
- It skips a file that is no longer there.
- It keeps a file with more than 1 name (a hard link), because every file of a backup can
  be one. `FilesCounts` counts the kept ones, and the `Report` has a warning.

`TargetInterface` is where the copy goes. `FilesTarget` is a directory and `TarTarget`
is a tar archive on standard output. `FilesExporter` makes the same decisions for both.

`FilesTarget`:

- It has a marker file, `.sanitizer-*.tmp`, from the start of the run to the end.
  While the marker is there, everything in the directory is removed when the run
  ends. `commit()` deletes the marker, and nothing is removed after that.
- A target that the run creates is open only to its owner until `commit()`, which
  gives it the permissions of the source.
- Another process can replace a directory of the target with a link. Call
  `checkDirectory()` before each change in a directory, and set permissions with
  `OpenFileTrait`, never by path after the file is closed. `write()` creates a file
  with its permissions, because `OpenFileTrait` is slow for every file.
- `FileCallTrait` turns PHP's warnings into a `FilesException`. A read that fails in
  the middle of a file gives only a warning.

`TarTarget`:

- It writes the size of a file before the content, so it cuts or fills the content to
  that size. The site can change the file at any time.
- It writes each directory before its files, and holds only the last directory in
  memory. This needs the order of `FileWalker`, which finishes a directory before it
  leaves it.
- It applies the umask itself, because the root user unpacks permissions as they are.
- `commit()` writes the 2 empty blocks at the end. Never write them after an error.

`src/Tar/TarHeader.php` creates the headers for `TarTarget` and for the dummy archives.
It writes the GNU format, because the pax format can't store every name.

With `--in-place`, `FilesExporter::exportInPlace()` changes the source itself:

- `InPlaceTarget` writes a temporary file beside the original and renames it. It
  has no cleanup process, because the next run deletes the temporary file.
- Use `FileWalker::walkForChanges()` there. A directory that changes while it's read
  can skip a name, and that file would keep its real content.
- A file that can't be replaced, or is no longer there, ends the run. Never skip it,
  for the same reason.
- `InPlaceTarget` works from inside the directory of the file, with relative names.
  With an absolute path, a directory that is replaced with a link would redirect the
  change. For the same reason, it never sets an owner by path.
- `ExportFilesCommand` refuses a source that has the configuration file or a
  replacement file in it.

`src/Process/CleanupProcess.php` runs a script when the app ends, for `FilesTarget`
and `DumpTarget`. The script runs after a complete run too, so it has to check that
there is something to remove.

### File operations

Use `AlexSkrypnyk\File\File` from `alexskrypnyk/file` for file operations in
`src/` too. `FileWalker` reads directories with PHP's own functions, because the
library returns a whole list of files.

### Dummy files

`src/Dummy/DummyGenerator.php` returns the dummy content for an original file, with
the text that it gets. It picks the type by extension and opens the original only
to read an image's size, always with `OriginalFile::open()`:

- `TextFile` writes `txt`, `html`, `csv`, `json`, `xml`, `yml` and `rtf`.
- `PdfDocument` writes `pdf`.
- `ZipFile` and `TarFile` write the archives. `gz` needs only zlib.
- `RasterImage` draws `png`, `jpg`, `gif`, `webp` and `avif` with GD.
- `SvgImage` writes `svg` and `svgz`.
- `OfficeDocument` puts the text into the template of an Office file that is XML
  or an OpenDocument file.
- Every other type is a template, `resources/dummies/dummy.<extension>`, and
  ignores the text. The small images for a PHP without GD are templates too.

`DummyCache` keeps the generated dummies in a directory of the host. `generate()`
measures an image before it reads the cache, because the size is in the key:

- The key has everything that changes the content. If you add something else that
  does, add it to the key in `generate()`. The code and the templates are in it as
  a hash, so a change in `src/Dummy/` or `src/Tar/` needs no other step. If a dummy
  uses code from another directory, add it to `getFingerprint()`.
- Never put a name, a path or an unknown extension in the key. Templates aren't
  cached.
- A cache that can't be used gives a warning and never fails the run. Only a
  directory inside the source or the target is a `ConfigException`.
- Set the cache directory in every test that runs `export files`, because the
  default is in the home directory. A test that starts a process passes
  `--cache-dir`: Symfony Process doesn't pass on a variable that the test sets.

`DummyText` cleans the text and escapes it for XML. Every other format escapes it
in its own class. A template for `OfficeDocument` has `DummyText::DEFAULT` in it
exactly 1 time, because that is what the text replaces.

To add a type, write it with a small class and add it to `GENERATED_TYPES`, or add
its template. Add a test that opens it with a real parser. If it has a text, add it
to `dataProviderCustomText()`.
If not, add it to `dataProviderTypeWithoutText()` and to section 7 of the
specification. To share a dummy, add the extension to `FileType::ALIASES`. The files
map then treats both as the same type. Keep templates small and free of personal
metadata and preview pictures, because each one is copied many times.

### Namespace Structure

- Source code: `DrevOps\Sanitizer\`
- Tests: `DrevOps\Sanitizer\Tests\`
- Autoloading: PSR-4 through Composer

## Commands

### Code Quality

```bash
# Run all linters (PHPCS, PHPStan, Rector)
composer lint

# Auto-fix code style issues
composer lint-fix

# Individual tools
./vendor/bin/phpcs # Check coding standards
./vendor/bin/phpcbf # Fix coding standards
./vendor/bin/phpstan # Static analysis (level 9)
./vendor/bin/rector --dry-run # Check Rector suggestions
```

### Testing

```bash
# Run the unit suite (fast, no coverage)
composer test

# Run the functional suite, which needs the PHAR and a database server
composer build
composer test-functional

# Run with coverage reports
composer test-coverage
# Coverage reports: .logs/.coverage-html/index.html, .logs/cobertura.xml

# Run specific test file
./vendor/bin/phpunit tests/phpunit/Integration/ApplicationTest.php

# Run specific test method
./vendor/bin/phpunit --filter testMethodName
```


### Building


```bash
# Build PHAR executable into dist/ (installs Box first)
composer build

# Update Box
composer bin box update
```

Box compiles the same `bin/` launcher that Composer links into `vendor/bin`.
The `dist/` directory is git-ignored; the PHAR ships only as a release asset.
`vendor-bin/box/` has the lock file of Box. The release workflow builds in a Composer
image that is pinned by digest, so it uses no PHP or Composer of the runner.


```bash
# Clean and reinstall dependencies
composer reset # removes installed dependencies and composer.lock
composer install
```

## Code Quality Standards

### Three-Layer Quality Stack

1. **PHP_CodeSniffer** - Drupal coding standards + strict types requirement
  - Config: `phpcs.xml`
  - Rules: Drupal standard, DrevOps standard, Generic.PHP.RequireStrictTypes
  - Relaxed rules in test files (long arrays, missing function docs)

2. **PHPStan** - Level 9 static analysis
  - Config: `phpstan.neon`
  - Ignores: Untyped iterables in tests/data providers

3. **Rector** - PHP 8.4 modernization + code quality
  - Config: `rector.php`
  - Sets: PHP 8.4, dead code, code quality, coding style, type declarations
    and PHPUnit

### Coding Conventions

- All PHP files must declare `strict_types=1`
- Use single quotes for strings (double quotes if containing single quote)
- All files must end with a newline character
- Local variables/method arguments: `snake_case`
- Method names/class properties: `camelCase`

## Testing Patterns

### PHPUnit Structure

- `tests/phpunit/Unit/` - Unit tests with mocks, no I/O
- `tests/phpunit/Integration/` - Tests with real files, processes and databases
- `tests/phpunit/Functional/` - Tests that run the built PHAR on a real site
- `tests/phpunit/Traits/` - Shared test utilities
- `tests/phpunit/Fixtures/` - Sites that the tests install, 1 directory each,
  such as `drupal/`. The linters and Composer's class map skip it

The `unit` suite has the `Unit` and `Integration` directories, and is the default.
The `functional` suite has the `Functional` directory.

### Test groups

- `gd` - needs the GD extension.
- `parser` - opens the dummy files with FFmpeg, LibreOffice, Poppler and bsdtar.
  A test is skipped if its program isn't installed.
- `database` - needs a MySQL or MariaDB server, through `DatabaseTrait`. A test is
  skipped if `SANITIZER_TEST_DB_HOST` isn't set. `CONTRIBUTING.md` describes how
  to run them.
- `database-tls` - needs a server with TLS, on top of the `database` group. CI
  leaves it out on MariaDB 10.6 and 10.11, which have no TLS by default.

### Functional tests

`FunctionalTestCase` runs `dist/sanitizer.phar`, so build it again after each
change in `src/`. `createSite()` copies a site from the fixtures to a temporary
directory and installs its Composer packages there. To test another kind of site,
add its directory to the fixtures, extend `FunctionalTestCase` and add the test to
the matrix of the `test-functional` CI job.

`DrupalSiteTest` puts a mark in every place that has a rule and searches for the
marks. When you add a rule to the preset, add its column or table to the
constants there, or `testEveryPresetRuleHasMark()` fails. If Drupal doesn't save
a value there on its own, add it to `tests/phpunit/Fixtures/drupal/seed.php`.

It also serves the site with sanitized files from PHP's web server, and checks that
an article shows the dummy images.

### Documentation

`README.md` has examples, the limits, the installation and the quick start. The pages in `docs/`
have everything else for users, with each fact in 1 place:

- `DocumentationDatabaseTest` runs every `yaml` block of `README.md` and `docs/`, and
  every example of section 5 and 8 of the specification, against a database. An example
  can be a part of a profile. Add each new table or column of an example to
  `createTables()` there.
- `DocumentationTest` checks the options, variables, replacements, presets and links.
- `DrupalSiteTest::testQuickStart()` runs the commands of the quick start with the PHAR.

### Leak test of the files

`FilesLeakTest` does the same for `export files`, with a mark in the name, the
content and the metadata of every kind of file. The kinds come from
`DummyGenerator`, `FileType` and the templates, so a new type is tested without a
change:

- `createOriginal()` stores the marks uncompressed, so the search can find them.
  Every kind also has a `keep` rule, and the test fails if its marks aren't found.
- `testOriginalsDoNotChangeResult()` finds what a search can't, such as a hash of a
  name. It compares the copies and the caches of 2 sources that differ only in
  their marks.

### Code coverage

The `upload-coverage` job uploads the coverage of every `Unit tests` CI job to
Codecov, which combines them. Its matrix has the names of these jobs, so change both
together. The `comment-coverage` job posts the coverage of the `MySQL 9.7` job as a
comment on the pull request. Neither job runs code of the project, and the jobs that
do have no secrets and only `contents: read`. Keep it that way.

GitHub gives no secrets to a pull request from a fork, so its coverage is uploaded
without a token. A failed upload fails the job, because the required Codecov checks
then never report. The test results are uploaded only with a token.

The `MySQL 9.7` job fails if the coverage is below 90%. To change the limit, set the
`CI_CODE_COVERAGE_THRESHOLD` variable of the GitHub repository.

PHPUnit measures only its own process, so a test that runs `bin/sanitizer` adds no
coverage. `DatabaseCommandInProcessTest` runs the database commands in the process
of the test. The functional tests add no coverage.

### Playground

`playground/` has 1 Bash file for each scenario, for a person to run and read. It
holds the whole scenario: the configuration, the SQL or the files, and the steps.
Only shared helpers go in other files. `playground/README.md` lists the scenarios.

- A database scenario sources `playground/helper.sh`.
- A files scenario sources `playground/files-helper.sh`, which sources `helper.sh`.
  It needs no Docker. `create-file.php` creates the photos and documents, and
  `show-files.php` prints the files and their text.

The `Playground` CI job runs the scenarios that it names, so add a new one to
`.github/workflows/test-php.yml`. It checks the exit codes, not the values.

### Benchmark

`tests/benchmark/` measures `export db` and `mysqldump` on a 10 GB database, and
`export files` and `cp -R` on 10,000 files. `CONTRIBUTING.md` describes how to run
it. `BenchmarkDatabaseTest` and `BenchmarkFilesTest` run every profile of the
benchmark on very little data. To measure another rule, add a profile to
`tests/benchmark/sanitizer.yml` and its name to `MeasureCommand::DUMPS`, or to
`files.yml` and `MeasureCommand::COPIES`.

The `*Bench.php` classes there are PHPBench benchmarks. `CompareCommand` runs
them on 2 revisions in turns and fails on a regression. The
`compare-performance.yml` workflow runs it on pull requests:

- The benchmarks of the current checkout measure both revisions. The PHPBench
  bootstrap file loads the code of the revision, so a benchmark can't autoload
  other classes from `tests/benchmark/`. It loads a trait with `require_once`.
- `DatabaseBench` and `FilesBench` use only the command line, so they can measure a
  revision with other classes or dependencies.
- `CompareCommand` runs the benchmarks of 2 groups. `revision` measures the code of
  a revision. `reference` copies the same data without Sanitizer, 1 time in each
  round, and never fails the comparison. Give each new benchmark 1 of these groups,
  and add a new reference to `Comparison::REFERENCES`. The exports there copy every
  row or file. The `drupal` preset doesn't, because it empties some tables.
- The thresholds are in `Comparison`. They are above the difference between 2
  measurements of the same code on a GitHub runner.
- Only the `report` job can write to GitHub, and it runs no code of the project.

### Writing Tests

Every test uses these 2 packages in place of its own helpers:

- `alexskrypnyk/phpunit-helpers`: extend `UnitTestCase` in unit tests. Its
  `ProcessTrait` and `ApplicationTrait` run commands and check their output.
- `alexskrypnyk/file`: create, read and list files with `File`, and check them
  with `FileAssertionsTrait` and `DirectoryAssertionsTrait`.

Extend `IntegrationTestCase` in integration tests. It includes the process and
file traits, and `runSanitizer()` runs `bin/sanitizer`. To test a command with a
real database, extend `DatabaseTestCase`.

Tests should use PHPUnit 12 features:

- Coverage attributes: `#[CoversClass(ClassName::class)]`
- Test attributes: `#[Test]` (optional, using `test` prefix is also fine)
- Data providers: `#[DataProvider('providerMethodName')]`


## CI/CD

GitHub Actions workflows test across:

- PHP versions: 8.4
- `Lint`: validates `composer.json` and runs the linters
- `Unit tests`: the `unit` suite, 1 job for the current and the previous version of
  each database server. The older versions are commented out in the matrix. The job
  without GD also installs the programs of the `parser` group, and the other jobs
  leave that group out. A skipped test fails the job. When you change the versions,
  update the table in `README.md`
- `Build PHAR`: builds the PHAR and shares it with the functional tests
- `Functional tests`: the `functional` suite, 1 job for each kind of site

Key workflows:

- `.github/workflows/test-php.yml` - PHP testing
- `.github/workflows/compare-performance.yml` - Compares the time and memory of a
  pull request with its base
- `.github/workflows/release-php.yml` - Runs on a pushed version tag: checks it, then attaches the asset, its checksum with a signature and its provenance attestation to the draft release before publishing it
  - Builds the PHAR to attach

The `main` branch ruleset requires these checks by name:

- `Lint`
- `Unit tests, MySQL 8.4`
- `Unit tests, MySQL 9.7`
- `Unit tests, MariaDB 11.8`
- `Unit tests, MariaDB 12.3`
- `Unit tests, MySQL 9.7 without GD`
- `Build PHAR`
- `Functional tests, Drupal`
- `codecov/project` and `codecov/patch`, which the Codecov app reports

Renovate opens the pull requests for updates, and a person merges each one. An update can
change what a release contains or run in a job that can write to the repository. Keep
`automerge` off in `renovate.json`, because the ruleset asks for no approval.

A renamed or removed check never reports, so it blocks every merge. Before you
change one of these job names or its `test-php.yml` matrix values, update the
ruleset. To test another database version, add it to the matrix of the `test-php` job and to
the one of the `upload-coverage` job.

## Dogfood

This project is a command-line application with no web interface. Skip browser
testing. Build the PHAR with `composer build`, then run each command the change
affects with `php dist/sanitizer.phar` and check its output and exit code.

## Releasing

`RELEASING.md` describes how to release the project: where a release starts,
what each release workflow publishes and the setup it needs. When asked to
release a version, follow it. Update it in the same change as any release
workflow.

Every job that publishes a release uses the `release` environment, which only
version tags can deploy to and a reviewer must approve. Keep it that way in any
new or changed release workflow.



## Security audit

`.github/workflows/audit.yml` runs OpenSSF Scorecard, CodeQL and, on PHP
projects, Semgrep. The results appear under **Security > Code scanning** in the
GitHub repository. Both of its jobs are disabled with `if: false`. To enable a
job, replace its `false` with the condition in the comment above it. The ruleset
does not require the `Security` check.


## Updating from the template

This project was generated from a template and can pull the template's latest
infrastructure (CI workflows, linting and test configuration)
at any time. When you are asked to "update scaffold", fetch the updater skill
from the template repository into the local `.claude/skills/` directory, then
invoke it:

1. Create the target directory if it doesn't exist:

   ```bash
   mkdir -p .claude/skills/update-consumer-scaffold
   ```

2. Find the tag of the latest template release:

   ```bash
   gh release view --repo AlexSkrypnyk/scaffold --json tagName --jq .tagName
   ```

3. Download the skill of that release, with `TAG` replaced by the tag from
   step 2. A published release can't change, so the skill is the one that
   release shipped:

   ```bash
   curl -fsSL https://raw.githubusercontent.com/AlexSkrypnyk/scaffold/refs/tags/TAG/.scaffold/skills/update-consumer-scaffold/SKILL.md -o .claude/skills/update-consumer-scaffold/SKILL.md
   ```

4. Invoke the `update-consumer-scaffold` skill and follow its steps.

The skill directory is fetched on demand and is git-ignored, so it isn't
committed to the project.

## Configure the GitHub repository

When you are asked to configure the project's GitHub repository (settings,
labels or branch protection), run the following commands in the project root:

```bash
curl -fsSLO https://github.com/AlexSkrypnyk/scaffold/releases/download/1.10.0/install.sh
echo "c5cee5d855850188eecb44fbc69e8195bf0b899ef4bda76928483647f3def809  install.sh" | shasum -a 256 --check && bash install.sh github
```

The second command runs the script only if it matches the checksum. Delete
`install.sh` afterward. The script needs GitHub CLI (`gh`) and a token in
`SCAFFOLD_GITHUB_TOKEN`; it never uses the logged-in `gh` account. It leaves the
project files untouched. Add `--dry-run` to print the changes without making
them, and run with `--help` for the section options.
