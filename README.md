# HONeill Update Log

A focused audit log of plugin and theme installs, updates, activations, deactivations and deletions, and WordPress core updates. It records who did it, when, the from/to version, and whether it worked.

[![WordPress.org](https://img.shields.io/wordpress/plugin/v/honeill-update-log?label=WordPress.org)](https://wordpress.org/plugins/honeill-update-log/)
![Requires WordPress 5.8+](https://img.shields.io/badge/WordPress-5.8%2B-21759b)
![Requires PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License GPLv2+](https://img.shields.io/badge/license-GPLv2%2B-blue)

**Install it from WordPress.org:** <https://wordpress.org/plugins/honeill-update-log/>

This file is for developers. Site owners: the WordPress.org description and FAQs are in [`readme.txt`](readme.txt), and the plugin has a **Help** tab under **Tools → HONeill Update Log**. How the plugin is put together is in [`docs/architecture.md`](docs/architecture.md).

## What it does

For every plugin, theme and core event:

- date and time (stored in UTC, shown in the site's time zone)
- plugin or theme name and folder/file (or WordPress for core updates)
- event: installed, updated, activated, deactivated, deleted, or log cleared
- version, plus the from → to version for updates. This includes bulk and automatic updates, and uploads that replace an installed plugin.
- whether it succeeded, judged per plugin even in bulk updates
- who did it, or "Auto-update / system" for unattended runs

## Using it

View the log under **Tools → HONeill Update Log**. Filter by event, type, person and date range, search, page through results, and export what the filters show to CSV (streamed in pages, so large logs don't run out of memory; formula injection is neutralised). There's a Dashboard widget with the latest five changes, a network admin view on multisite, and WP-CLI (`wp honeill-update-log list`, `wp honeill-update-log prune`). By default the newest 5,000 entries are kept and anything older than a year is pruned daily; both limits can be changed.

From code, act on each entry as it is written (the full list is under Public API):

```php
add_action( 'honeill_ul_logged', function ( $entry ) {
    if ( ! $entry['success'] ) {
        // an update or install failed: $entry['item_name'], $entry['version_to']
    }
} );
```

## Alerts

Settings tab → **Alerts**: off, failed changes only, or every change, by email (comma-separated list, or the site admin email) and/or a webhook (Slack, Discord or any https address that accepts JSON; the body carries both `text` and `content`). Entries logged in the same request are batched into one message on `shutdown`, so a bulk update sends one alert. The message is queued as a single WP-Cron event (`honeill_ul_send_alert`, with `spawn_cron()` so it goes within seconds) instead of being sent during the request. A channel that fails is retried on its own after 5 minutes, 30 minutes and 2 hours, then given up and recorded as an error. Switching alerts off drops anything still queued. Two cases send straight away: inside cron (automatic updates are already in the background) and changes to Update Log itself, because a deactivated plugin can't run its queue. Site Health flags alerts more than an hour overdue (WP-Cron not running). Messages start with "[HONeill Update Log]", Slack text is escaped and Discord messages can't ping anyone. The webhook field is write-only: the saved address is never shown again, leaving it blank keeps it, and "Remove the saved webhook" clears it. Optional weekly summary every Monday at 08:00 in the site's time zone (`honeill_ul_weekly_summary`, booked one week at a time so it stays at 08:00 across clock changes), starting where the last one stopped (the first covers seven days) and skipped when nothing changed. Code: `includes/notifications.php`.

## Hardening

- Only administrators can view and export the log. Clearing it is limited to administrators (super admins on multisite), asks for confirmation, and is itself logged.
- Disable clearing entirely with:

  ```php
  add_filter( 'honeill_ul_can_clear', '__return_false' );
  ```

## Public API

Never removed in a minor release (the names used before 1.7.0 still work: see below); `tests/run.php` fails if one changes (plugin standard §1).

| Kind | Name | Returns / does |
|---|---|---|
| Action | `honeill_ul_logged` | Fires after each entry is written, with an array of its columns (`logged_at`, `event`, `item_type`, `item_name`, `item_slug`, `version_from`, `version_to`, `success`, `user_id`, `user_name`, `id`) |
| Filter | `honeill_ul_can_clear` | Return `false` to stop anyone clearing the log |
| Filter | `honeill_ul_log_days`, `honeill_ul_log_max_rows`, `honeill_ul_telemetry_metrics` | Diagnostics retention (30 days, 1,000 rows); the feature counts sent with usage statistics, when shared |
| Method | `Honeill_UL::query( $filters, $limit, $offset )` | `[ 'rows' => [...], 'total' => n ]`, newest first |
| Method | `Honeill_UL::clean_filters( $raw )` | Validated filters: `event`, `type`, `user`, `from`, `to`, `search` |
| Method | `Honeill_UL::events()` / `types()` | Event keys (`install`, `update`, `activate`, `deactivate`, `delete`, `cleared`) / type keys (`plugin`, `theme`, `core`) with labels |
| Method | `Honeill_UL::version_label( $from, $to )` | `'1.2 → 1.3'` |
| Method | `Honeill_UL::prune()` | Apply the retention settings now |
| Method | `Honeill_UL::page_url( $args )` | The plugin screen's address (in the site or network admin) |
| Constant | `HONEILL_UL_VERSION` | The running version (also `Honeill_UL::VERSION`) |
| WP-CLI | `wp honeill-update-log list \| prune \| diagnostics [clear]` | |

### Names from before 1.7.0

Until 1.7.0 every name used the full slug as its prefix. Those names still work, so code written for them doesn't break, and they are **deprecated**: use the new names in new code. They will only be removed in a major release.

| Was | Now | While the old name is in use |
|---|---|---|
| `Honeill_Update_Log::query()`, `::clean_filters()`, `::events()`, `::types()`, `::version_label()`, `::prune()` | `Honeill_UL::…` | The old class name is an alias of the new one |
| `add_action( 'honeill_update_log_logged', … )` | `honeill_ul_logged` | Still runs; WordPress logs a deprecation notice when `WP_DEBUG` is on |
| `add_filter( 'honeill_update_log_can_clear', … )`, `…_log_days`, `…_log_max_rows`, `…_telemetry_metrics` | the same name with `honeill_ul_` | Still run, with the same notice |

Unchanged, because they are addresses or stored content: the screen (`tools.php?page=honeill-update-log`), the text domain and `wp honeill-update-log`.

Saved options, both tables, scheduled events (alerts waiting to be sent included) and user meta are moved to the new names by `includes/upgrade.php`, once per site, on the first request after updating. The log's table becomes `{prefix}honeill_ul_entries`; if the database refuses to rename it, it stays as `{prefix}honeill_update_log` and goes on being used.

## Naming and layout

Every HONeill plugin follows the same standard (workspace `docs/wordpress-plugin-standard.md` §8):

- **One prefix:** `honeill_ul_` for functions, options, transients, cron hooks, hooks, nonce and admin-post actions and both tables; `Honeill_UL…` / `HONEILL_UL_` for classes and constants; `honeill-ul-` for CSS classes, HTML ids and script and style handles. Names that are URLs or stored content keep the slug: the folder and main file, the text domain, the admin page slug (`honeill-update-log`) and the WP-CLI command.
- **Layout:** a short main file; `includes/core.php` is the `Honeill_UL` class, and its methods live in one trait per area; alerts are their own class in `includes/notifications.php`. Admin CSS and JS are in `assets/`. `includes/logger.php`, `includes/telemetry.php`, `includes/uninstall.php` and `includes/upgrade.php` are shared across the HONeill plugins and differ only in the prefix (and, for the upgrade, its list of names). `includes/help.php` shares its renderer; its sections are this plugin's own.
- **Stored names** from before the short prefix (`honeill_update_log_…`) are moved once per site by `includes/upgrade.php`, and `uninstall.php` removes both.

The file-by-file map is in [`docs/architecture.md`](docs/architecture.md).

## Diagnostics

Diagnostics tab: the shared HONeill logger (`includes/logger.php`, table `{prefix}honeill_ul_log`) records the plugin's own problems and activity: failed writes to the log (with the database error), the log table not being created, alerts sent or refused, pruning. The default level is errors and warnings; debug records every change captured and switches itself off after 24 hours. Webhook addresses are treated as secrets and never recorded. Site Health warns when the table is missing, alerts are stuck, or there were errors in the last 24 hours. A failed alert that will be retried is a warning; only the last failed try is an error.

## Privacy

The log stays in one custom table (`{prefix}honeill_ul_entries`) in your own database. It only leaves your site if you turn on alerts or the weekly summary, and then only to the addresses and webhook you choose. The other outside connection is the opt-in usage statistics below.

The log records administrators' names and user IDs, so it works with WordPress's privacy tools: suggested policy text (which also covers alerts), personal data export, and erasure (the name becomes "Deleted user"; the entry is kept). Erasure works for people who still have an account; once an account is deleted, its name stays on older entries until they reach the end of the retention period.

## Usage statistics (opt-in)

Off by default, and nothing is sent until an administrator says yes. Then, once a week, the plugin sends its author a short technical report: the plugin version, a random ID for the site, WordPress/PHP/database versions, language, whether it's a multisite or a test site, post and media counts, the web server's name (without its version) and the PHP memory limit. Neither the report nor the request's headers say which site it is. Counts of what the plugin itself has done are a separate question with their own yes, and never include content. When a version adds to those counts, a site that already agreed is asked again, with the addition named, and sends it only after a yes. Opting out asks for what was sent to be erased, retrying for up to a day; deleting the plugin asks once. Anything left is deleted after 12 months without a report. Full details: the External services section of `readme.txt`, the [privacy policy](https://plugin-telemetry.haydenoneill.co.uk/privacy?utm_source=honeill-update-log&utm_medium=github&utm_campaign=usage-statistics) and [terms](https://plugin-telemetry.haydenoneill.co.uk/terms?utm_source=honeill-update-log&utm_medium=github&utm_campaign=usage-statistics). The code is in `includes/telemetry.php`.

## Development

`tests/check.sh` runs every check CI runs except WordPress's Plugin Check, in one command, and stops at the first that fails:

- PHP syntax, and the logic and Public API contract checks that don't need WordPress (`php tests/run.php`).
- PHPCompatibility from PHP 7.4 up, WordPress's security, database, translation and API checks (`.phpcs.xml.dist`) and PHPStan (`phpstan.neon.dist`), with the tools pinned in `tests/tools`.
- Guards on what this repository holds and what the plugin ships: the package has to be exactly the files in `tests/ships.txt`, and the version the same everywhere (`tests/guards.sh`).
- Browser tests of the plugin as it ships, on a real WordPress (`tests/e2e`): activation, the main journeys, accessibility and keyboard use of every screen, also in a window 320 pixels wide, who may do what, and a clean uninstall.

`tests/check.sh --quick` leaves the browser tests out, and `tests/check.sh --help` lists the checks. It needs Git, PHP 7.4 or newer and Composer; the browser tests also need Node 22.12 or newer with pnpm, and a MySQL or MariaDB server that is running. They look for it at `127.0.0.1:3306` and sign in as `root` with no password unless `WP_DB_HOST`, `WP_DB_USER` and `WP_DB_PASSWORD` say otherwise, build a throwaway WordPress in `~/.cache/honeill-e2e`, and use a database of their own. The first run installs the pinned tools into `tests/tools/vendor` and `tests/e2e/node_modules`. None of this ships.

Git is the source of truth. Releasing: bump `Version:` in the plugin header, `Stable tag:` and the changelog in `readme.txt`, push to `main`, then run `wp-release`. It pushes a signed tag, and the release workflow verifies it, runs the same checks as CI and deploys to [WordPress.org](https://plugins.svn.wordpress.org/honeill-update-log/). There is no build step.

`Honeill_UL` is one class because its hooks share state within a request (the version an item had before an update, whether its package installed). Its methods are grouped by area into traits, one file each, so no file is long and nothing about how the class behaves changed when it was split.

## Security

Please report a vulnerability privately: see [SECURITY.md](SECURITY.md).

## Licence

GPLv2 or later. See [LICENSE](LICENSE).

You're free to change it and pass it on. If you publish a changed copy, please give it a name of its own, and take out the usage statistics (`includes/telemetry.php`) or point them at a service and a privacy policy of your own: as they are, they come to me.
