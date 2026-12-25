<p align="center">
  <a href="" rel="noopener">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="logo-dark.svg">
    <img width=200px height=200px src="logo.svg" alt="sanitizer logo">
  </picture></a>
</p>

<h1 align="center">Sanitizer</h1>

<div align="center">

[![GitHub Issues](https://img.shields.io/github/issues/drevops/sanitizer.svg)](https://github.com/drevops/sanitizer/issues)
[![GitHub Pull Requests](https://img.shields.io/github/issues-pr/drevops/sanitizer.svg)](https://github.com/drevops/sanitizer/pulls)
[![Test PHP](https://github.com/drevops/sanitizer/actions/workflows/test-php.yml/badge.svg)](https://github.com/drevops/sanitizer/actions/workflows/test-php.yml)
[![codecov](https://codecov.io/gh/drevops/sanitizer/graph/badge.svg)](https://codecov.io/gh/drevops/sanitizer)
![GitHub release (latest by date)](https://img.shields.io/github/v/release/drevops/sanitizer)
![LICENSE](https://img.shields.io/github/license/drevops/sanitizer)
![Renovate](https://img.shields.io/badge/renovate-enabled-green?logo=renovatebot)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/drevops/sanitizer/badge)](https://scorecard.dev/viewer/?uri=github.com/drevops/sanitizer)
<!-- To show the OpenSSF Best Practices badge, register the project at https://www.bestpractices.dev, replace PROJECT_ID with its ID and move the badge out of this comment.
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/PROJECT_ID/badge)](https://www.bestpractices.dev/projects/PROJECT_ID)
-->

</div>

---

Sanitizer is a command-line app that makes a sanitized copy of a site's database and files. Its commands aren't built yet. The [specification](spec/spec-sanitizer.html) describes how they'll work.

## Installation

Sanitizer needs PHP 8.4 or later with the `pdo_mysql`, `phar` and `zlib` extensions. The `gd` extension is optional: with it, a dummy image has the same width and height as the original.

1. Download `sanitizer.phar` from the [latest release](https://github.com/drevops/sanitizer/releases/latest).
2. Make the file executable:

   ```bash
   chmod +x sanitizer.phar
   ```

3. Confirm that it runs:

   ```bash
   ./sanitizer.phar --version
   ```

To verify the download, follow [`SECURITY.md`](SECURITY.md).

## Usage

To list the available commands, run:

```bash
./sanitizer.phar list
```

Sanitizer has 4 commands of its own. Until a command is built, it prints an error and exits with code 1:

| Command        | Description                                     |
|----------------|-------------------------------------------------|
| `export db`    | Writes a sanitized database dump.               |
| `export files` | Writes a sanitized copy of a files directory.   |
| `check db`     | Checks the rules against the database.          |
| `check files`  | Shows which files would be kept or replaced.    |

## Build the PHAR

To build `dist/sanitizer.phar` from the source code, run the following commands in the project root:

```bash
composer install
composer build
```

## Contribute

[`CONTRIBUTING.md`](CONTRIBUTING.md) lists the commands that install the dependencies and run the linters and tests. [`RELEASING.md`](RELEASING.md) lists the steps to release a version.

## Security

To report a vulnerability privately, follow [`SECURITY.md`](SECURITY.md). It also lists the versions that get security fixes.

---
_This repository was created using the [Scaffold](https://getscaffold.dev/) project template_
