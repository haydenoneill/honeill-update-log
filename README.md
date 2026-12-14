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

View the log under **Tools → Honeill Update Log**. Filter by event, type, person and date range, search, page through results, and export what the filters show to CSV (streamed in pages, so large logs don't run out of memory; formula injection is neutralised). There's a Dashboard widget with the latest five changes, a network admin view on multisite, and WP-CLI (`wp honeill-update-log list`, `wp honeill-update-log prune`). By default the newest 5,000 entries are kept and anything older than a year is pruned daily; both limits can be changed.

## Alerts

Settings tab → **Alerts**: off, failed changes only, or every change, by email (comma-separated list, or the site admin email) and/or a webhook (Slack, Discord or any https address that accepts JSON; the body carries both `text` and `content`). Entries logged in the same request are batched into one message on `shutdown`, so a bulk update sends one alert. The message is queued as a single WP-Cron event (`honeill_update_log_send_alert`, with `spawn_cron()` so it goes within seconds) instead of being sent during the request. A channel that fails is retried on its own after 5 minutes, 30 minutes and 2 hours, then given up and recorded as an error. Switching alerts off drops anything still queued. Two cases send straight away: inside cron (automatic updates are already in the background) and changes to Update Log itself, because a deactivated plugin can't run its queue. Site Health flags alerts more than an hour overdue (WP-Cron not running). Messages start with "[Honeill Update Log]", Slack text is escaped and Discord messages can't ping anyone. The webhook field is write-only: the saved address is never shown again, leaving it blank keeps it, and "Remove the saved webhook" clears it. Optional weekly summary every Monday at 08:00 in the site's time zone (`honeill_update_log_weekly_summary`, booked one week at a time so it stays at 08:00 across clock changes), covering exactly the past seven days and skipped when nothing changed. Code: `includes/notifications.php`.

## Diagnostics

Diagnostics tab: the shared Honeill logger (`includes/logger.php`, table `{prefix}honeill_update_log_log`) records the plugin's own problems and activity: failed writes to the log (with the database error), the log table not being created, alerts sent or refused, pruning. The default level is errors and warnings; debug records every change captured and switches itself off after 24 hours. Webhook addresses are treated as secrets and never recorded. Site Health warns when the table is missing, alerts are stuck, or there were errors in the last 24 hours. A failed alert that will be retried is a warning; only the last failed try is an error.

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

The log records administrators' names and user IDs, so it works with WordPress's privacy tools: suggested policy text (which also covers alerts), personal data export, and erasure (the name becomes "Deleted user"; the entry is kept). Erasure works for people who still have an account; once an account is deleted, its name stays on older entries until they reach the end of the retention period.

## Hardening

- Only administrators can view and export the log. Clearing it is limited to administrators (super admins on multisite), asks for confirmation, and is itself logged.
- Disable clearing entirely with:

  ```php
  add_filter( 'honeill_update_log_can_clear', '__return_false' );
  ```

## Usage statistics (opt-in)

Off by default, and nothing is sent until an administrator says yes. Then, once a week, the plugin sends its author basic site information: the plugin version, a random ID for the site, the site address, WordPress/PHP/database versions, language, whether it's a multisite, user/post/page/media counts, the web server's name (without its version), the theme name and the PHP memory limit. The site address can identify a person or business, so it's treated as personal data. Counts of what the plugin itself has done are a separate question with their own yes, and never include content. Opting out or deleting the plugin asks for the site's data to be erased, retrying for up to a day; anything left is deleted after 12 months without a report. Full details: the External services section of `readme.txt` and <https://plugin-telemetry.haydenoneill.co.uk/privacy>. The code is in `includes/telemetry.php`.

## Development

Logic and Public API contract checks that don't need WordPress run with `php tests/run.php` (CI runs them too). Git is the source of truth. Releasing: bump `Version:` in the plugin header, `Stable tag:` and the changelog in `readme.txt`, push to `main`, then run `wp-release`. It pushes a signed tag, and the release workflow verifies it, runs Plugin Check and deploys to [WordPress.org](https://plugins.svn.wordpress.org/honeill-update-log/). There is no build step.

```
honeill-update-log.php   main plugin file
includes/notifications.php  email/webhook alerts and the weekly summary
includes/logger.php      Diagnostics (shared Honeill logger)
includes/telemetry.php   opt-in usage statistics
uninstall.php            drops the table and options (every site on multisite)
readme.txt               WordPress.org readme (changelog lives here)
tests/run.php            logic checks (not shipped)
```

## Licence

GPLv2 or later. See [LICENSE](LICENSE).
