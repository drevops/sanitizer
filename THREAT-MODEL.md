# Threat model: Sanitizer
<!-- threat-model-format: 1 -->

## System

Sanitizer is a PHP command-line app that makes a sanitized copy of a site's database and files. It ships as a PHAR attached to each GitHub release and runs inside a hosting environment, next to the real data. The person or job that runs it is its operator. `export db` reads a database, applies the rules and writes a sanitized dump. `check db` checks the rules in the same way and writes no dump. `check files` lists the files of a directory with the action that the rules give each one, and writes no copy. It reads the names and types of files, but not their content. `export files` writes a sanitized copy of a files directory to another directory, or as a tar archive to standard output. With `--in-place`, it replaces and deletes the files in the source directory itself, which is meant to be a copy already. The files in `tests/`, `spec/`, `playground/` and `.github/` do not ship in the PHAR. The scripts in `playground/` run only in development and CI, on invented data: files that they create in `playground/output/`, and a MySQL server that listens on 127.0.0.1.

## Principals

- P1 Pull request author: anyone who opens a pull request from a fork. Controls: the code and workflow files in the pull request. Trusted for: nothing.
- P2 Dependency publisher: the maintainers of the Composer packages, GitHub Actions and container images that the project uses. Controls: the content of new versions. Trusted for: the pinned versions only.
- P3 Operator: the person or job that runs the app. Controls: the command line and the environment. Trusted for: everything that their own system account can do (assumed).
- P4 Maintainer: a person with write access to the repository. Controls: `main`, version tags and the release approval. Trusted for: releases.
- P5 Site user: a person or site component that can upload a file to the operator's site or write data into its database. Controls: the name and content of the files that the app reads, and the content of columns. Trusted for: nothing.
- P6 Dump recipient: a person who gets a finished dump. Controls: nothing. Trusted for: everything that the rules leave in the dump, but not the real values that a rule replaces (assumed).
- P7 Network attacker: a party between the app and a remote database server. Controls: the traffic between them. Trusted for: nothing.
- P8 Host user: another user account on the machine that runs the app. Controls: files in directories that this account can write to. Trusted for: nothing.

## Assets

- A1 Release assets: a changed PHAR runs inside hosting environments that hold real personal data.
- A2 Release signing key and the `release` environment: they let an attacker publish an asset that passes verification.
- A3 Personal data and credentials of the operator's site: `export db` and `export files` read them, and `check db` reads the credentials.

## Wanted

- W1 A way for P1 or P2 to change what a release publishes, or to read the signing key. Where: S2. Why: a release runs next to real data (assumed).
- W2 A dependency that can change without a change to `composer.json` or `composer.lock`. Where: S3. Why: the PHAR contains every dependency (assumed).
- W3 An unbuilt command that reports success. Where: S1. Why: a caller could treat a missing copy as a sanitized one (assumed).
- W4 A dump that has real values although the profile has a rule for them, from a run that exits with code 0. Where: S1. Why: P6 gets data that the operator believes is replaced (assumed).

- W5 The real content of a file in a copy although no `keep` line matches the file, or content from outside the source. Where: S1. Why: the copy goes to people who must not see it (assumed).

## Not wanted

## Validation

- V1 A finding names the principal, the input that they control and the path from that input to the asset (assumed).
- V2 `composer test` runs the tests, and `composer build` followed by `php dist/sanitizer.phar` shows the behavior of the shipped app.

## Surfaces

### S1 Command line

- paths: `bin/**`, `src/**`, except `src/Dummy/**`, and `resources/presets/**`
- reached by: P3, P5, P7
- input: command-line arguments and options. `export db` and `check db` read the configuration file, the CA certificate that `--ssl-ca` names, the variables `SANITIZER_CONFIG`, `SANITIZER_PROFILE` and `SANITIZER_DB_*`, the output of the project's own `vendor/bin/drush sql:conf`, or `vendor/bin/dr sql:connect` with Drush 15, when no part of the connection is set, the variables `DRUSH_OPTIONS_URI`, `DRUPAL_URI` and `DRUPAL_DEV_SITE_PATH`, and the schema of the source database. `export db` also reads its content. `check files` reads the configuration file, the variables `SANITIZER_CONFIG`, `SANITIZER_PROFILE` and `SANITIZER_FILES_EXCLUDE`, and the names and types of the files in the source directory. `export files` reads the same, the content of the files, the option `--cache-dir` and the variables `SANITIZER_FILES_IN_PLACE`, `SANITIZER_CACHE_DIR`, `XDG_CACHE_HOME` and `HOME`. The operator is responsible for the content of the configuration file (assumed)
- invariants:
  - I1 Only 2 adjacent arguments that exactly spell a registered command name are joined, and the result goes only to Symfony Console's command lookup. Enforced: `src/Application.php` `joinCommandName`.
  - I2 (retired)
  - I9 An error from loading a profile names the key that is wrong, and never contains a value from the rules or the YAML parser's own message. The name of a table, column, replacement or formatter can be in it. Enforced: `src/Config/ProfileLoader.php` `read`, `getMap`, and `src/Database/Rule/RuleParser.php`.
  - I10 The rules in `tables` of every profile are checked when the file is loaded, and the ones of the chosen profile are checked against the database before the first row is read. The content of `map` is checked by the command that uses it. A rule for a table that does not exist is ignored, so 1 profile works for sites with different modules. Enforced: `src/Database/Rule/RuleParser.php` `parse` and `src/Database/Rule/PlanBuilder.php` `build` for `tables`, and `src/Files/FilesMap.php` `create` and `src/Files/Pattern.php` for `map`, before the source is read.
  - I15 A message from `export db` or `check db` never contains a value from the database. A server error in a `where`, or while the rows of a table with one are read, is shown only as its number and a fixed text. Control characters in every other message of the server are escaped. Enforced: `src/Database/Dump/Connection.php` `findError`, `src/Database/Dump/RowReader.php` `read`, and `src/Database/Rule/ColumnReplacer.php` `replace`.
  - I16 A replacement gets the bytes of a binary value, never its hexadecimal text, so it can find what it replaces. Enforced: `src/Database/Dump/RowReader.php` `read`, and `src/Database/Dump/SqlWriter.php` `writeRows`, which writes the hexadecimal text after the rules.
  - I17 (retired)
  - I18 (retired)
  - I19 `drush` and `dr` are run only from `vendor/bin` in the directory of the configuration file or in the current directory, never from a parent directory, and without a shell. Enforced: `src/Database/DrushConnection.php` `find`, `read`, `run`.
  - I20 No message has any of Drush's output, because the password is in it. Enforced: `src/Database/DrushConnection.php` `createException`.
  - I52 `dr` is run only after `drush` fails with the message of Drush 15, and its connection is refused when `DRUSH_OPTIONS_URI` or `DRUPAL_URI` selects a site of a multisite without `DRUPAL_DEV_SITE_PATH`, because `dr` then returns the default site. Enforced: `src/Database/DrushConnection.php` `read`, `checkSite`.
  - I29 `drush` is run with `--all`, because without it Drush runs the `mysql` client with the password as an argument, which every user of the machine can see. `dr sql:connect --format=json` starts no client. Enforced: `src/Database/DrushConnection.php` `read`.
  - I21 A connection from Drush is never mixed with values from the options or the variables, so the site's password does not go to another server. Enforced: `src/Database/DatabaseExporter.php` `connect`.
  - I22 The TLS options of a connection from Drush are passed on, so the export is not less protected than the site. The options have only numbers, which depend on the build of PHP, so an option that the app does not know or that has a value of the wrong type ends the run. Enforced: `src/Database/DrushConnection.php` `parseTlsOptions`, and `src/Database/Dump/Connection.php` `__construct`.
  - I23 A dump to a regular file or a new path gets its name only when it is complete. Until then, it is in a temporary file with mode 0600 and a random name, created without following links and after the process that removes it ignores signals. Standard output, devices and pipes are written directly, so a failed run can leave a part of the dump there. Every incomplete write ends the run with a non-zero code. In a directory that others can write to, a link or a pipe at the path of the file is refused, unless it belongs to the user of the run or the owner of the directory. Enforced: `src/Database/DumpTarget.php` `open`, `checkOwner`, `createTemporary`, `commit`, `src/Process/CleanupProcess.php` `start`, and `src/Database/Dump/SqlWriter.php` `write`.
  - I24 The rules of a preset apply to every column that the profile does not override, and an empty key is refused. A database without the main table of the preset is refused. 2 patterns with different rules for the same table or column are refused, unless an entry with the exact name decides. The case of a column name does not count, as on the server. The `drupal` preset leaves out the rows of `queue`, `batch`, `key_value_expire` and `config_snapshot`, and replaces the private key and the cron key in `key_value`. Enforced: `resources/presets/drupal.yml`, `src/Database/DatabaseExporter.php` `createBuilder`, `src/Config/ProfileLoader.php` `getMap`, and `src/Database/Rule/PlanBuilder.php` `getColumnRules`, `resolve`.
  - I25 The report of a complete dump or check has only names of tables and columns, table patterns and paths from the rules, and their numbers. It never has a value from the database or any other part of a rule, or any part of the connection. Control characters in names are escaped, because names come from the database. Enforced: `src/Database/DatabaseExporter.php` `createReport`, `check`, and `src/Report/Report.php` `escapeControls`.
  - I26 `--structure-tables` and `--exclude-tables` only remove data from the dump. A rule in the profile never turns them off for a table that they match. Enforced: `src/Database/Rule/PlanBuilder.php` `getMode`.
  - I27 `check db` reads no rows of the source database. The server prepares the SQL of `where`, but does not run it. Enforced: `src/Database/Rule/PlanBuilder.php` `checkCondition`, and `src/Database/Dump/Connection.php` `findError`.
  - I31 The export quotes values under the SQL mode, character set and time zone that its dump sets, from the same constants. A value in a numeric column is written without quotes only when it is a number, and names are quoted and never written in a comment. A trigger is created under its own SQL mode, and no value is written before the mode of the dump is restored. Enforced: `src/Database/Dump/Connection.php` `SESSION_STATEMENTS`, and `src/Database/Dump/SqlWriter.php` `writeHeader`, `writeRows`, `writeTrigger`.
  - I34 A file that no line of `map` matches gets a dummy, and so does a file that an expression cannot be compared with. An `--exclude` path that cannot be compared leaves the file out. A path with wildcards is compared without the case of any letter, also when other bytes of the name are not valid UTF-8. The `drupal` preset keeps the real content of every `.htaccess` file. Enforced: `src/Files/FilesMap.php` `decide`, `src/Files/Pattern.php` `matches`, `toUtf8`, and `resources/presets/drupal-files.yml`.
  - I35 Links, sockets, pipes and devices below the source are left out and counted. The type is checked before a directory is opened, so P5 can replace a directory with a link between the 2 steps. A kept file is opened first. Its path must then resolve to itself, and on Linux the kernel must name that path for the open file. On other systems only the paths are compared, so a link that is swapped in for a moment can go unnoticed. A kept file with more than 1 name can have the content of a file outside the source, if the kernel lets P5 create the hard link. It is kept, because every file of a backup can have more than 1 name. The report counts these files, and a warning asks P3 to check them. Enforced: `src/Files/FileWalker.php` `walkDirectory`, `src/Files/FilesCounts.php` `add`, `createReport`, and `src/Files/FilesExporter.php` `openOriginal`, `isOpenedFrom`.
  - I36 Control characters in the name of a directory that cannot be read are escaped in the error, because P5 controls the name. Enforced: `src/Files/FileWalker.php` `walkDirectory`.
  - I37 The output of `check files` has only paths, patterns from the rules, actions and numbers. It never has the text or the replacement path of a line. Control characters in paths are escaped, because P5 controls the names. Enforced: `src/Command/CheckFilesCommand.php` `executeMap`, and `src/Report/Report.php` `escapeControls`.
  - I38 With a target directory, `export files` writes only to a directory that is empty or new and outside the source. Files are created without replacing or following anything that exists, with the permissions of the original, limited by the umask. Permissions that a new file can't have, such as for an executable file, are set on the open file, and by path after a comparison on systems without `/proc/self/fd`. A target that the run creates is open only to its owner until the copy is complete, and then gets the permissions of the source from inside the directory. Before each file, the run stops if the target or a directory in it was replaced. A user who can write to an existing target can still replace a directory between this check and the write, so the operator has to choose a target that others cannot write to. For the archive, the shell of the operator picks the place, and nothing checks that it is outside the source. Enforced: `src/Files/FilesTarget.php` `open`, `resolve`, `write`, `checkDirectory`, `runInTarget`, `commit`, `src/Files/OpenFileTrait.php` `setOpenFilePermissions`, and `src/Files/DirectoryPath.php` `isInside`.
  - I39 An incomplete copy in a directory has a marker file with a random name. Everything in the target directory is removed when the run ends while its marker is there, and never otherwise. The content is removed from inside the directory, after a check that it has the marker and is the one that the run opened. The process that removes it after a crash starts inside that directory and stays there. A link in place of the target therefore removes nothing. The marker is created only in an empty directory. Enforced: `src/Files/FilesTarget.php` `open`, `commit`, `close`, `removeContent`, `runInTarget`, `CLEANUP_SCRIPT`.
  - I40 The report and the errors of `export files` have numbers, paths and patterns, and never the content of a file. Control characters in paths from the source are escaped. Enforced: `src/Files/FilesExporter.php` `export`, and `src/Files/FileCallTrait.php` `call`.
  - I41 The content of each entry in the archive of `export files` has exactly the size in its header, also when P5 changes the file while it is read, so the content of a file is never read as a header. Names come from the directory listing, so an entry is never a link, an absolute path or outside the archive. Permissions have no setuid, setgid or sticky bit. Enforced: `src/Files/TarTarget.php` `write`, `writeHeader`.
  - I42 The archive of a failed run has no end marker, and the run exits with a non-zero code. Enforced: `src/Files/FilesExporter.php` `export`, and `src/Files/TarTarget.php` `commit`.
  - I45 `--in-place` changes only files in the directories that it listed, also when P5 replaces a directory or the temporary file with a link. Each change is made from inside the directory, after its path is compared with the listed one, and uses relative names. The owner, group and permissions are set on the open file through `/proc/self/fd`. On other systems the permissions are set by path after a comparison, and the owner and group are not set. A thread-safe build of PHP resolves relative names to paths, so there a swap can go unnoticed. Enforced: `src/Files/InPlaceTarget.php` `callIn`, `replace`, `delete`, `copyAccess`.
  - I46 A run with `--in-place` that exits with code 0 has processed every name that it listed. The names of a directory are read before its first file changes. A listed name that is gone, has another type or cannot be read, and a file that cannot be replaced or deleted, end the run. A file that P5 adds or moves to a directory after it was listed can go unnoticed, so the source has to be a copy that nothing else changes. Links stay, and what they point to is not sanitized. Enforced: `src/Files/FileWalker.php` `walkDirectory`, `storeNames`, and `src/Files/FilesExporter.php` `exportInPlace`.
  - I47 `--in-place` is refused together with a target directory, and when the configuration file or a replacement file is inside the source or has no path on the disk, such as a URL. Enforced: `src/Command/ExportFilesCommand.php` `executeMap`, `checkInputFiles`.
  - I48 A rule never leaves the real value because it cannot read it. Unreadable JSON or serialized PHP becomes an empty structure, which the report counts. So does a structure with a single value where a path of a rule leads further. A new value that does not fit its column ends the run. Enforced: `src/Database/Replacement/StructuredData.php` `replace`, and `src/Database/Rule/ColumnReplacer.php` `replace`.
  - I49 Serialized PHP from the database never creates an object, and a value that has the same item in 2 places that the rules change is emptied. The new values in 1 structure are counted, and the run ends when they are larger than the column. Enforced: `src/Database/Replacement/SerializedData.php` `decode`, and `src/Database/Replacement/StructuredData.php` `replaceIn`, `checkReference`, `addSize`.
  - I50 A rule can call only the formatters of Faker that return a text or a number, and none that reads or writes a file or runs a callback. The configuration cannot run other PHP code. Enforced: `src/Database/Replacement/FakerValue.php` `REFUSED`, `__construct`.
  - I51 With `--ssl-ca`, the connection uses TLS and the certificate of the server is checked, or the connection fails. Without TLS options, the connection is not encrypted and the server is not checked. Both database commands then print a warning, unless the connection is a socket, `localhost` or a loopback address. `--quiet` hides the warning. It has no part of the connection. Enforced: `src/Command/DatabaseCommand.php` `getConnection`, `src/Database/DatabaseExporter.php` `connect`, and `src/Database/Dump/Connection.php` `isExposed`.
  - I53 The trace of an error has no arguments of calls, because they can be values from the database or its password. Enforced: `bin/sanitizer`.
- sinks: running the project's Drush, SQL on the source database, SQL of `where` from the configuration, which runs there in a read-only transaction, SQL in the database where the dump is loaded, the dump file or standard output, the tar archive on standard output, standard error for messages and the names in the report, calls of Faker formatters that the configuration names, `unserialize()` of column values without classes in the `serializedData` replacement, the target directory of `export files`, the source directory with `--in-place`, and `sh`, which runs a fixed cleanup script with the path of the temporary file or the target directory as an argument and only `PATH` in its environment

### S2 Build and release pipeline

- paths: `.github/workflows/**`, `box.json`
- reached by: P1, P2, P4
- input: pull request code, the pushed tag name and downloaded build tools. The job that compares the performance also runs `cp` and the `mysqldump` of the runner, on invented data
- invariants:
  - I3 A release is built only from a tag that matches the version format and is on the default branch. Enforced: `.github/workflows/release-php.yml` `Check release tag`.
  - I4 The job that reads the signing key uses the `release` environment. Enforced: `.github/workflows/release-php.yml` `publish`.
  - I5 The tag must still point to the built commit when the assets are attached and when the release is published. Enforced: `.github/workflows/release-php.yml` `Attach assets to the release`, `Publish the release`.
  - I6 Every workflow starts without token permissions, and each job lists the ones it needs. Enforced: `.github/workflows/test-php.yml`, `.github/workflows/audit.yml`, `.github/workflows/benchmark.yml`, `.github/workflows/compare-performance.yml` and `.github/workflows/release-php.yml` `permissions`.
  - I54 The jobs that run the code or the dependencies of a pull request have only `contents: read` and no secrets. The jobs that write the coverage comment or have the Codecov token run no code of the project, and they use the reports only as data. The version of the Codecov tool is fixed. Enforced: `.github/workflows/test-php.yml` `comment-coverage`, `upload-coverage`.
  - I31 The job that measures pull request code has only `contents: read`. The job that writes the comment or the issue runs no code of the project, and it uses the measured report only as text. Enforced: `.github/workflows/compare-performance.yml` `compare`, `report`.
  - I30 A release build does not read the Composer packages that the test jobs cache. The checksums in `composer.lock` are empty, so Composer would not detect a changed one. Enforced: `.github/workflows/release-php.yml`, which has no cache step.
  - I55 The PHP and the Composer that build a release come from an image that is pinned by digest, and Box from a lock file. Enforced: `.github/workflows/release-php.yml` `BUILD_IMAGE`, and `vendor-bin/box/composer.lock`.
  - I56 The drafted release notes have the titles of changes with their Markdown escaped, and as authors only the GitHub logins of pull requests, never a name from a Git commit. Enforced: `.github/release-drafter.yml` `change-title-escapes`, `pr-template`, `commit-template`.
- sinks: publishing a release, signing checksums, writing pull request comments and issue comments

### S3 Dependencies

- paths: `composer.json`, `composer.lock`, `vendor-bin/box/composer.json`, `vendor-bin/box/composer.lock`, `renovate.json`, `tests/phpunit/Fixtures/drupal/composer.json`, `tests/phpunit/Fixtures/drupal/composer.lock`
- reached by: P2
- input: package versions and their code. The packages of the Drupal test site run in CI, in a job with only `contents: read` and no secrets, and do not ship in the PHAR
- invariants:
  - I7 (retired)
  - I8 No update is merged automatically, so a person sees each new version of a package, an action or an image before it is on `main`. The ruleset of `main` requires no approval, so only `renovate.json` keeps this. Enforced: `renovate.json` `automerge`.
  - I28 A new version of a package is used only 3 days after its release, in every Composer project. Enforced: `composer.json`, `vendor-bin/box/composer.json` and `tests/phpunit/Fixtures/drupal/composer.json` `config.policy.cooldown`.
- sinks: code that ships in the PHAR

### S4 Dummy files

- paths: `src/Dummy/**`, `resources/dummies/**`
- reached by: P5, P8
- input: the path of an original file, the header of an original image, and the text of the dummy from the configuration. `export files` calls the generator. The entries of the cache directory, which P8 could try to write.
- invariants:
  - I11 A dummy holds nothing from the original except the width and height of an image. Enforced: `src/Dummy/SvgImage.php` `parseSize`, `src/Dummy/RasterImage.php` `create`.
  - I12 The declared size of an image is checked against a pixel limit and the available memory before the image is created. The AVIF encoder uses memory that PHP does not limit, so the check counts a measured estimate of it. The limits apply to each image, and nothing limits the total work of a run. Enforced: `src/Dummy/RasterImage.php` `measure`.
  - I13 The size of an image is read from an open regular file, never from a pipe that replaced it. `getimagesizefromstring()` gets only the first 64 KB of a file with the signature of a PNG, GIF, WebP or AVIF image. Only the first 64 KB of an SVG drawing are read, before and after it is decompressed. For a JPEG, the app skips the segments before the size, up to a fixed number. Enforced: `src/Dummy/OriginalFile.php` `open`, `src/Dummy/RasterImage.php` `readSize`, `readJpegSize`, `src/Dummy/SvgImage.php` `readStart`.
  - I14 A file extension selects a template only inside `resources/dummies`. Enforced: `src/Dummy/FileType.php` `fromPath`.
  - I32 The text of a dummy is plain text. It is escaped for the format of the dummy, so it cannot add markup or script. Enforced: `src/Dummy/DummyText.php` `toXml`, `src/Dummy/TextFile.php` `create`, `src/Dummy/PdfDocument.php` `create`.
  - I43 A cached dummy is used only when its file belongs to the user of the run, nobody else can write to it, and its checksum matches the key and the content. A cache directory that belongs to another user or that others can write to is not used. Enforced: `src/Dummy/DummyCache.php` `prepareDirectory`, `read`, `isPrivate`.
  - I44 The cache is never inside the source or the target. An entry has only the dummy and a checksum, under a name that is a hash of the type, text, image size and versions, so no name or path of an original is in it. The dummies of images with many sizes can fill the disk, and nothing limits this. Enforced: `src/Dummy/DummyCache.php` `open`, `getFile`, and `src/Dummy/DummyGenerator.php` `generate`.
  - I33 The ZIP reader does not check an archive, so it reads only the templates that ship with the app. Enforced: `src/Dummy/OfficeDocument.php` `create`, its only caller in the app. `playground/show-files.php` also calls it, only on files that the playground creates, and does not ship in the PHAR.
- sinks: GD with its image encoders, `getimagesizefromstring()`, zlib, the content of the sanitized copy, the cache directory

## Global invariants

- G1 Error messages and reports of the app's own commands go to standard error, so they never mix with a dump or an archive on standard output. Enforced: `src/Command/ErrorOutputTrait.php` `writeError`, `writeReport`.
