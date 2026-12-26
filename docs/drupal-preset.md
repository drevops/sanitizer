# Drupal preset

This page lists what the `drupal` preset does with the data of a Drupal 8 or later site, what it leaves unchanged and how to change its rules.

A preset is a set of rules that ships with Sanitizer. To use it, set `preset` in the profile:

```yaml
sanitizer:
  profile: site
profiles:
  site:
    preset: drupal
    db: {}
    files:
      map: {}
```

## Rules for the database

The preset has these rules:

| Data                                             | In the dump                                                       |
|--------------------------------------------------|-------------------------------------------------------------------|
| `users_field_data`: `mail`, `init`               | `user+<uid>@localhost.localdomain`. User 0 is unchanged.          |
| `users_field_data`: `pass`                       | Random text, so nobody can log in with a password.                |
| `comment_field_data`: `name`                     | `User<uid>`, or `Anonymous` for user 0.                           |
| `comment_field_data`: `mail`                     | `user+<uid>@localhost.localdomain`, or an empty value for user 0. |
| `comment_field_data`: `homepage`                 | `http://example.com`                                              |
| `comment_entity_statistics`: `last_comment_name` | `Anonymous`                                                       |
| `sessions`, `cache_*`, `flood`, `watchdog`       | The table without its rows.                                       |
| `search_dataset`, `search_index`, `search_total` | The table without its rows. Drupal fills the index again on cron. |

`NULL` values stay `NULL`. A rule for a table that the site doesn't have is ignored, so the preset works without the comment module.

A database without a `users_field_data` table is an error. To export a Drupal 7 site or a site with a table prefix, leave `preset` out and write all the rules in `tables`.

## Rules for files

The preset has these lines for the public files directory:

| Files                              | In the copy                                         |
|------------------------------------|-----------------------------------------------------|
| `css/css_*`, `js/js_*`, `php/**`   | Nothing. Drupal makes these files again.            |
| `**/.htaccess`                     | The real file, because it protects the directory.   |

Every other file gets a dummy, unless a line in your `map` says something else.

## Add rules for the rest of the personal data

The preset leaves this data unchanged. Add a rule to `tables` for each item that your site has:

- User names, in `users_field_data`
- Fields added to users, such as a phone number in `user__field_phone`
- Webform submissions
- Page text, comment text and every other field with personal data
- IP addresses of commenters, in the `hostname` column of `comment_field_data`
- API keys and other secrets in the `config` table
- Email addresses in the `config` table, such as the one of the site in `system.site` and the ones in `update.settings`. Drupal copies the address of the first user there
- Search indexes of other modules, such as the `search_api_db_*` tables

The [quick start](../README.md#export-the-site) has rules for user names, IP addresses and the 2 email addresses. This example covers a user field, webform submissions and a search index:

```yaml
tables:
  user__field_phone:
    columns:
      field_phone_value: randomizeNumber
  webform_submission*: structure
  search_api_db_*: structure
```

Drupal keeps the old versions of a field in another table, such as `node_revision__field_phone`. Write a rule for that table too.

## Change a rule of the preset

The rules in `tables` win over the preset, column by column. This example replaces the rule for `mail`, switches off the rule for `init` and keeps the rows of `watchdog`:

```yaml
tables:
  users_field_data:
    columns:
      mail: randomizeEmail
      init: keep
  watchdog: keep
```

A pattern in the profile, such as `users_*`, also wins over the preset. An empty key, such as `users_field_data:` with nothing under it, is an error.

## What's next

- To write more rules, read [Configuration](configuration.md).
- To check what a change exposes, read [Review a configuration change](review-configuration.md).
