# Export files

Follow this page to make a sanitized copy of a site's files directory, or to sanitize a copy that you already have.

`export files` applies the rules in `sanitizer.yml` to each file. A file without a rule gets a dummy, which is a small generated file of the same type. The names of files don't change, so pages keep working. A name can have personal data in it.

## Copy a directory

To export a files directory:

1. Create `sanitizer.yml` in the current directory. Under `map`, write a rule for each group of files that needs something other than a dummy. Name the files, then what to do with them:

   ```yaml
   sanitizer:
     profile: site
   profiles:
     site:
       files:
         map:
           'logo.svg': keep
           'icons/*.svg': keep
           '**/*.html':
             dummy: 'A dummy page.'
           'forms/*.pdf':
             file: dummies/form.pdf
           'tmp/**': exclude
   ```

   This profile keeps the logo and the SVG files in `icons`, and replaces every HTML file outside `tmp` with a dummy that has a text of its own. It puts your own empty form in place of each PDF in `forms`, and leaves out everything in `tmp`. For every pattern and action, see [Rules for files](configuration.md#rules-for-files).

2. [Check the rules](#check-the-rules) to see what happens to each file.
3. Write the copy to a directory that is empty or doesn't exist yet. It has to be outside the source:

   ```bash
   ./sanitizer.phar export files sites/default/files files-copy
   ```

4. Confirm that the exit code is 0.

After a complete copy, `export files` prints a report to standard error:

```text
Files kept: 12
Files replaced with a dummy: 338
Files replaced with a file of the project: 2
Files left out: 25
Links left out: 1
Sockets, pipes and devices left out: 0
Kept files with more than 1 name (hard links): 0
```

The copy has no empty directories. Files and directories keep their permissions, limited by the umask. Until the copy is complete, only you can open a target that Sanitizer creates. An existing target keeps its permissions, so use one that other users can't write to.

Until the copy is complete, the target directory has a file named `.sanitizer-*.tmp`. A failed or interrupted run normally removes everything it wrote. If that file is still there after a run, the copy is incomplete, so delete the copy.

## Check the rules

`check files` shows what the rules do with each file of a directory. It writes nothing, so run it after you change the rules.

1. Run the check with the path of the directory:

   ```bash
   ./sanitizer.phar check files sites/default/files
   ```

   Each line has the action, the path and the pattern that decided it, with a tab between them. `(no line)` means that no pattern matched, so the file gets a dummy. The totals are at the end:

   ```text
   keep	logo.svg	logo.svg
   dummy	photos/team.jpg	(no line)
   file	forms/leave.pdf	forms/*.pdf
   exclude	tmp/users.csv	tmp/**

   Files kept: 1
   Files replaced with a dummy: 1
   Files replaced with a file of the project: 1
   Files left out: 1
   Links left out: 0
   Sockets, pipes and devices left out: 0
   Kept files with more than 1 name (hard links): 0
   Lines that match no file: 1
     icnos/**
   ```

2. Look for typos under `Lines that match no file`, such as `icnos/**` in this example. The list includes the lines of the profile's preset.

## Check files with more than 1 name

A hard link gives a file a second name, which can be in another directory. If someone can write to the source, they can add a hard link to a file from outside it. When a `keep` line matches the new name, the copy gets the real content of that file.

Backups also use hard links, often for every file, so Sanitizer keeps these files. It counts the kept ones in the report and prints a warning. If you didn't expect any, list them before you share the copy:

```bash
find sites/default/files -type f -links +1
```

Then add an `exclude` line for each file that doesn't belong there. Files that get a dummy aren't counted, because their content isn't in the copy.

## Leave out more files in 1 run

To leave out more files than the profile does, use `--exclude`. It wins over every rule in `sanitizer.yml`:

```bash
./sanitizer.phar export files --exclude='styles/**,**/*.zip' sites/default/files files-copy
```

For a regular expression, or a path with a comma in it, write an `exclude` rule in `sanitizer.yml`.

## Write an archive

Without a target directory, `export files` writes a tar archive to standard output. Use it to compress the copy or send it to another machine:

```bash
./sanitizer.phar export files sites/default/files | gzip > files.tar.gz
```

Save the archive outside the source, so the site can't serve it to visitors. To unpack it, use GNU tar or BSD tar.

A failed run can leave an incomplete archive. Before you use it, check the exit code of `export files`. In Bash, run `set -o pipefail` first, so the pipeline returns that code.

The report also counts the files that got shorter while Sanitizer read them. The archive has zero bytes in place of the missing content.

## Sanitize a directory in place

With `--in-place`, `export files` replaces the files in the source itself.

**Caution:** Use it only on a copy that you've already made. The real files can't be restored.

To sanitize a copy in place:

1. Keep `sanitizer.yml` and your replacement files outside the copy. The run refuses a copy that has them in it.
2. [Check the rules](#check-the-rules) for the copy, and make sure that nothing else changes it during the run.
3. Replace the files:

   ```bash
   ./sanitizer.phar export files --in-place files-copy
   ```

4. Confirm that the exit code is 0. After any other code, the copy can still have real files.

These things differ from a copy to another directory:

- A file that `exclude` or `--exclude` leaves out is deleted.
- Links, sockets, pipes, devices and empty directories stay. Sanitizer doesn't follow links, so the files that they point to can be real.
- Each file keeps its exact permissions. On Linux, it keeps its owner and group if your account can set them.

If a run stops halfway, run the same command again. It finishes the work and deletes the `.sanitizer-*.tmp` files that the stopped run left.

## Keep generated dummies for later runs

`export files` saves each dummy that it generates in a cache directory on the host. Dummies of the same type, with the same text and image size, share 1 saved file, in the same run and in later ones. The cache holds no names, paths or content of your files.

The default directory is `~/.cache/sanitizer`, or `$XDG_CACHE_HOME/sanitizer` if that variable is set. To use another directory, set `--cache-dir`:

```bash
./sanitizer.phar export files --cache-dir=/var/cache/sanitizer sites/default/files files-copy
```

The directory has to be outside the source and the target. Sanitizer creates it with access for your user only.

If Sanitizer can't write to the directory, or other users can, it prints a warning and generates the dummies without the cache. The copy is still complete.

Sanitizer never deletes saved dummies. To clear the cache, delete the directory:

```bash
rm -r ~/.cache/sanitizer
```

## What's next

- To write rules for files, read [Rules for files](configuration.md#rules-for-files).
- For the options, variables and exit codes, read [Commands](commands.md#export-files).
