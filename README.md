# Honeill Update Log

A focused audit log of plugin and theme installs, updates, activations, deactivations and deletions, and WordPress core updates. It records who did it, when, the from/to version, and whether it worked.

[![WordPress.org](https://img.shields.io/wordpress/plugin/v/honeill-update-log?label=WordPress.org)](https://wordpress.org/plugins/honeill-update-log/)
![Requires WordPress 5.8+](https://img.shields.io/badge/WordPress-5.8%2B-21759b)
![Requires PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License GPLv2+](https://img.shields.io/badge/license-GPLv2%2B-blue)

**Install it from WordPress.org:** <https://wordpress.org/plugins/honeill-update-log/>

## What it logs

For every plugin, theme and core event:

- date and time (stored in UTC, shown in the site's time zone)
- plugin or theme name and folder/file (or WordPress for core updates)
- event: installed, updated, activated, deactivated, deleted, or log cleared
- version, plus the from → to version for updates. This includes bulk and automatic updates, and uploads that replace an installed plugin.
- whether it succeeded, judged per plugin even in bulk updates
- who did it, or "Auto-update / system" for unattended runs

View the log under **Tools → Honeill Update Log**. Filter by event, type, person and date range, search, page through results, and export what the filters show to CSV (formula injection is neutralised). There's a Dashboard widget with the latest five changes, a network admin view on multisite, and WP-CLI (`wp honeill-update-log list`, `wp honeill-update-log prune`). By default the newest 5,000 entries are kept and anything older than a year is pruned daily; both limits can be changed.

## Alerts

Settings tab → **Alerts**: off, failed changes only, or every change, by email (comma-separated list, or the site admin email) and/or a webhook (Slack, Discord or any https address that accepts JSON; the body carries both `text` and `content`). Entries logged in the same request are batched into one message on `shutdown`, so a bulk update sends one alert. Optional weekly summary every Monday (`honeill_update_log_weekly_summary` cron), skipped when nothing changed. Code: `includes/notifications.php`.

## Diagnostics

Diagnostics tab: the shared Honeill logger (`includes/logger.php`, table `{prefix}honeill_update_log_log`) records the plugin's own problems and activity: failed writes to the log (with the database error), the log table not being created, alerts sent or refused, pruning. The default level is errors and warnings; debug records every change captured and switches itself off after 24 hours. Webhook addresses are treated as secrets and never recorded. Site Health warns when the table is missing or there were errors in the last 24 hours.

## Public API

Never renamed or removed in a minor release; `tests/run.php` fails if one changes ([plugin standard](https://github.com/haydenoneill/personal-workspace/blob/main/docs/wordpress-plugin-standard.md) §1).

| Kind | Name | Returns / does |
|---|---|---|
| Action | `honeill_update_log_logged` | Fires after each entry is written, with an array of its columns (`logged_at`, `event`, `item_type`, `item_name`, `item_slug`, `version_from`, `version_to`, `success`, `user_id`, `user_name`, `id`) |
| Filter | `honeill_update_log_can_clear` | Return `false` to stop anyone clearing the log |
| Method | `Honeill_Update_Log::query( $filters, $limit, $offset )` | `[ 'rows' => [...], 'total' => n ]`, newest first |
| Method | `Honeill_Update_Log::clean_filters( $raw )` | Validated filters: `event`, `type`, `user`, `from`, `to`, `search` |
| Method | `Honeill_Update_Log::events()` / `types()` | Event keys (`install`, `update`, `activate`, `deactivate`, `delete`, `cleared`) / type keys (`plugin`, `theme`, `core`) with labels |
| Method | `Honeill_Update_Log::version_label( $from, $to )` | `'1.2 → 1.3'` |
| Method | `Honeill_Update_Log::prune()` | Apply the retention settings now |
| WP-CLI | `wp honeill-update-log list \| prune \| diagnostics [clear]` | |

## Privacy

The log stays in one custom table (`{prefix}honeill_update_log`) in your own database. It only leaves your site if you turn on alerts, and then only to the addresses and webhook you choose. The other outside connection is the opt-in usage statistics below.

The log records administrators' names and user IDs, so it works with WordPress's privacy tools: suggested policy text, personal data export, and erasure (the name becomes "Deleted user"; the entry is kept).

## Hardening

- Only administrators can view and export the log. Clearing it is limited to administrators (super admins on multisite), asks for confirmation, and is itself logged.
- Disable clearing entirely with:

  ```php
  add_filter( 'honeill_update_log_can_clear', '__return_false' );
  ```

## Usage statistics (opt-in)

The plugin can send basic, non-personal site information (site address, WordPress/PHP/database versions, language, theme, web server, memory limit, and user/post/page/media counts) to its author once a week, **only if an administrator opts in**. It's off by default, can be turned off at any time in the plugin settings, and opting out or deleting the plugin erases the site's data. Details: <https://plugin-telemetry.haydenoneill.co.uk/privacy>. The code is in `includes/telemetry.php`.

## Development

Logic and Public API contract checks that don't need WordPress run with `php tests/run.php` (CI runs them too). Git is the source of truth. Releasing: bump `Version:` in the plugin header, `Stable tag:` and the changelog in `readme.txt`, push to `main`, then run `wp-release`. It pushes a signed tag, and the release workflow verifies it, runs Plugin Check and deploys to [WordPress.org](https://plugins.svn.wordpress.org/honeill-update-log/). There is no build step.

```
honeill-update-log.php   main plugin file
includes/telemetry.php   opt-in usage statistics
uninstall.php            drops the table and options (every site on multisite)
readme.txt               WordPress.org readme (changelog lives here)
tests/run.php            logic checks (not shipped)
```

## Licence

GPLv2 or later. See [LICENSE](LICENSE).
