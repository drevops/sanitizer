# Threat model: Sanitizer
<!-- threat-model-format: 1 -->

## System

Sanitizer is a PHP command-line app that makes a sanitized copy of a site's database and files. It ships as a PHAR attached to each GitHub release and runs inside a hosting environment, next to the real data. The person or job that runs it is its operator. The 4 commands `export db`, `export files`, `check db` and `check files` are registered but not built: they ignore their input and fail. `spec/spec-sanitizer.html` describes how they will work. The files in `tests/`, `spec/` and `.github/` do not ship in the PHAR.

## Principals

- P1 Pull request author: anyone who opens a pull request from a fork. Controls: the code and workflow files in the pull request. Trusted for: nothing.
- P2 Dependency publisher: the maintainers of the Composer packages, GitHub Actions and container images that the project uses. Controls: the content of new versions. Trusted for: the pinned versions only.
- P3 Operator: the person or job that runs the app. Controls: the command line and the environment. Trusted for: everything that their own system account can do (assumed).
- P4 Maintainer: a person with write access to the repository. Controls: `main`, version tags and the release approval. Trusted for: releases.
- P5 Site user: anyone who can upload a file to the operator's site. Controls: the name and content of the files that the app reads. Trusted for: nothing.

## Assets

- A1 Release assets: a changed PHAR runs inside hosting environments that hold real personal data.
- A2 Release signing key and the `release` environment: they let an attacker publish an asset that passes verification.
- A3 Personal data and credentials of the operator's site: the built commands will read them.

## Wanted

- W1 A way for P1 or P2 to change what a release publishes, or to read the signing key. Where: S2. Why: a release runs next to real data (assumed).
- W2 A dependency that can change without a change to `composer.json` or `composer.lock`. Where: S3. Why: the PHAR contains every dependency (assumed).
- W3 An unbuilt command that reports success. Where: S1. Why: a caller could treat a missing copy as a sanitized one (assumed).

## Not wanted

## Validation

- V1 A finding names the principal, the input that they control and the path from that input to the asset (assumed).
- V2 `composer test` runs the tests, and `composer build` followed by `php dist/sanitizer.phar` shows the behavior of the shipped app.

## Surfaces

### S1 Command line

- paths: `bin/**`, `src/**`, except `src/Dummy/**`
- reached by: P3
- input: command-line arguments and options. `src/Command/ProfileCommand.php` adds the configuration file and the variables `SANITIZER_CONFIG` and `SANITIZER_PROFILE`, but no registered command extends it yet. The operator is responsible for the content of the configuration file (assumed)
- invariants:
  - I1 Only 2 adjacent arguments that exactly spell a registered command name are joined, and the result goes only to Symfony Console's command lookup. Enforced: `src/Application.php` `joinCommandName`.
  - I2 A command that is not built reads no data, and exits with a non-zero code whenever it runs. Symfony Console answers `--help` and `--version` without running it. Enforced: `src/Command/UnbuiltCommand.php` `execute`.
  - I9 An error about the configuration never contains values from inside `gdpr_dump` and `map`, or the YAML parser's own message, because the file can hold a password. Enforced: `src/Config/ProfileLoader.php` `read`, `getMap`.
  - I10 The content of `gdpr_dump` and `map` is not checked when a profile is loaded. The command that uses it checks it, including paths that start from the directory of the configuration file. Enforced: nowhere until the commands are built.
- sinks: none until the commands are built

### S2 Build and release pipeline

- paths: `.github/workflows/**`, `box.json`
- reached by: P1, P2, P4
- input: pull request code, the pushed tag name and downloaded build tools
- invariants:
  - I3 A release is built only from a tag that matches the version format and is on the default branch. Enforced: `.github/workflows/release-php.yml` `Check release tag`.
  - I4 The job that reads the signing key uses the `release` environment. Enforced: `.github/workflows/release-php.yml` `publish`.
  - I5 The tag must still point to the built commit when the assets are attached and when the release is published. Enforced: `.github/workflows/release-php.yml` `Attach assets to the release`, `Publish the release`.
  - I6 Every workflow starts without token permissions, and each job lists the ones it needs. Enforced: `.github/workflows/test-php.yml`, `.github/workflows/audit.yml` and `.github/workflows/release-php.yml` `permissions`.
- sinks: publishing a release, signing checksums, writing pull request comments

### S3 Dependencies

- paths: `composer.json`, `composer.lock`, `renovate.json`
- reached by: P2
- input: package versions and their code
- invariants:
  - I7 `smile/gdpr-dump` is pinned to a full commit hash of the project's fork. Enforced: `composer.json` `require`.
  - I8 Updates of runtime dependencies in `composer.json` are not merged automatically. Lock file maintenance is, and it can update packages that ship in the PHAR. Enforced: `renovate.json` `packageRules`.
- sinks: code that ships in the PHAR

### S4 Dummy files

- paths: `src/Dummy/**`, `resources/dummies/**`
- reached by: P5
- input: the path of an original file, and the header of an original image. No command calls the generator yet.
- invariants:
  - I11 A dummy holds nothing from the original except the width and height of an image. Enforced: `src/Dummy/SvgImage.php` `parseSize`, `src/Dummy/RasterImage.php` `create`.
  - I12 The declared size of an image is checked against a pixel limit and the available memory before the image is created. Enforced: `src/Dummy/RasterImage.php` `create`.
  - I13 `getimagesize()` reads only a file with the signature of a PNG, JPEG, GIF or WebP image, and only the first 64 KB of an SVG drawing are read. Enforced: `src/Dummy/RasterImage.php` `readSize`, `src/Dummy/SvgImage.php` `readSize`.
  - I14 A file extension selects a template only inside `resources/dummies`. Enforced: `src/Dummy/DummyGenerator.php` `getExtension`.
- sinks: GD, `getimagesize()`, the zlib stream, the content of the sanitized copy

## Global invariants

- G1 Error messages of the app's own commands go to standard error, so they never mix with a dump on standard output. Enforced: `src/Command/ErrorOutputTrait.php` `writeError`.
