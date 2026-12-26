# Drupal preset

This page lists the rules of the `drupal` preset for a Drupal 8 or later site, the personal data that has no rule and how to change the rules.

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
| `queue`, `batch`, `config_snapshot`              | The table without its rows.                                       |
| `key_value_expire`                               | The table without its rows.                                       |
| `key_value`: `value` of the private key          | An empty value. Drupal creates a new key.                         |
| `key_value`: `value` of the cron key             | A random key, so the address that runs cron is different.         |
| `search_dataset`, `search_index`, `search_total` | The table without its rows. Drupal fills the index again on cron. |

Without the rows of `queue` and `batch`, work that waits on the real site doesn't run on the copy, such as emails. `key_value_expire` has temporary data, such as forms that a visitor hasn't finished. `config_snapshot` is a copy of the configuration from the last import, and Drupal fills it again at the next one. Every other row of `key_value` stays, because the site needs it.

`NULL` values stay `NULL`. A rule of the preset or the profile is ignored if the site doesn't have its table, so the preset works without the comment module.

A database without a `users_field_data` table is an error. To export a Drupal 7 site or a site with a table prefix, leave `preset` out and write all the rules in `tables`.

## Rules for files

The preset has these rules for the public files directory:

| Files                              | In the copy                                         |
|------------------------------------|-----------------------------------------------------|
| `css/css_*`, `js/js_*`, `php/**`   | Nothing. Drupal makes these files again.            |
| `**/.htaccess`                     | The real file, because it protects the directory.   |

Every other file gets a dummy. To keep, replace or leave out some of them, write your own [rules for files](configuration.md#rules-for-files).

## Add rules for the rest of the personal data

The preset has no rules for this data. Add a rule to `tables` for each item that your site has:

- User names, in `users_field_data`
- Fields added to users, such as a phone number in `user__field_phone`
- Webform submissions
- Page text, comment text and personal data in other fields
- IP addresses of commenters, in the `hostname` column of `comment_field_data`
- API keys and other secrets in the `config` table
- Email addresses in `system.site` and `update.settings`, in the `config` table. Drupal copies the address of the first user to both
- Data that modules store about users, in `users_data`
- Blocked IP addresses, in `ban_ip`
- Secrets that modules keep in `key_value`, such as access tokens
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

For content with revisions, Drupal keeps the old values of a field in a second table. If `node__field_phone` needs a rule, `node_revision__field_phone` needs the same rule.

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
