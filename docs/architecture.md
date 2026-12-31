# HONeill Update Log: architecture

- **Last updated:** 2026-12-31 (version 1.8.5)
- **Standard:** workspace `docs/wordpress-plugin-standard.md` (naming, layout and help: §8 and workspace ADR 0013)
- **Public API:** [`README.md`](../README.md)

## Overview

```
 WordPress's own hooks                         Honeill_UL (one request)
 ─────────────────────                         ────────────────────────
 upgrader_pre_install, _source_selection  ──▶  remember the version each item has now
 upgrader_install_package_result          ──▶  remember whether its package installed
 upgrader_process_complete                ──▶  one entry per item: update or install, from → to, ok?
 activated_plugin, deactivated_plugin,
 delete_plugin / deleted_plugin,
 switch_theme, delete_theme / deleted_theme,
 _core_updated_successfully,
 automatic_updates_complete               ──▶  one entry each
                                                   │
                                                   ▼
                                  {prefix}honeill_ul_entries  ──▶  honeill_ul_logged (action)
                                                   │                      │
            Tools → HONeill Update Log, CSV, WP-CLI, dashboard widget     ▼
                                                        Honeill_UL_Notifications: queued to cron,
                                                        email and webhook, retried per channel
```

## Files

```
honeill-update-log.php      header, version constant, requires, boot
includes/upgrade.php        one-time moves of names saved by earlier versions (shared file)
includes/core.php           final class Honeill_UL: constants, per-request state, boot(), activation, table()
includes/capture.php        trait Honeill_UL_Capture: the hooks above, insert()
includes/query.php          trait Honeill_UL_Query: events(), types(), clean_filters(), build_where(), query(), prune()
includes/privacy.php        trait Honeill_UL_Privacy: policy text, exporter, eraser
includes/admin.php          trait Honeill_UL_Admin: menu, screen, the Settings tab (one form), Diagnostics tab, dashboard widget
includes/health.php         trait Honeill_UL_Health: Site Health test
includes/export.php         trait Honeill_UL_Export: CSV export, Clear log
includes/notifications.php  final class Honeill_UL_Notifications: alerts, retries, weekly summary
includes/help.php           the Help tab (shared renderer, this plugin's sections)
includes/deprecated.php     names from before 1.7.0
includes/cli.php            wp honeill-update-log (loaded under WP-CLI only)
includes/logger.php, telemetry.php, uninstall.php   shared files (prefixed); the last is for uninstall.php only
assets/admin.css, admin.js  the screen and the dashboard widget
uninstall.php               removes everything, under current and earlier names
tests/run.php, upgrade.php, telemetry.php, logger.php, uninstall.php  logic, Public API, upgrade, consent, Diagnostics and uninstall checks
tests/check.sh              every check in one command (the ones CI runs)
tests/guards.sh, package.sh, ships.txt   what the repository may hold, and exactly what ships
tests/tools/                PHP_CodeSniffer and PHPStan, pinned with Composer
tests/e2e/                  browser tests on a throwaway WordPress (Playwright)
```

`Honeill_UL` stays one class because its hooks share state within a request: the version an item had before an update, whether its package installed, what a folder held before an upload overwrote it. Its methods are grouped into traits by area so no file is long; the constants and static properties stay in the class (PHP 7.4 has no trait constants). The split in 1.7.0 moved code without changing it.

## What is stored

| Where | Name | Notes |
|---|---|---|
| Table | `{prefix}honeill_ul_entries` | The log: when, event, type, name, slug, versions, success, user ID and name. Pruned daily by age and row count. Made on activation or an admin page load, or by the first change on a site that has had neither (on a network) |
| Table | `{prefix}honeill_ul_log` | Diagnostics (the shared logger), 30 days and 1,000 rows |
| Option | `honeill_ul_db_version`, `_retention_days`, `_max_rows` | Schema version; how long and how many entries are kept |
| Option | `honeill_ul_notify`, `_notify_emails`, `_notify_webhook`, `_weekly`, `_weekly_since` | Alerts: off, failures or all; recipients; the webhook (a secret, never shown again or logged); weekly summary, and up to when the last one went |
| Option | `honeill_ul_version`, `_old_table` | The version the one-time upgrade last ran for; set only where the database refused to rename the log's table |
| Option | `honeill_ul_log_level`, `_log_db`, `_telemetry`, `_telemetry_counts`, `_telemetry_counts_list`, `_telemetry_counts_asked`, `_telemetry_forget`, `_install_id` | The shared logger and telemetry (`_counts_list` is which list of feature counts the site agreed to, `_counts_asked` the newest list it has answered about) |
| Transient | `honeill_ul_log_refused` | Set for an hour when the database refuses the log's table, so it isn't asked for on every request |
| Option | `honeill_ul_old_names_day` | The day (a date, nothing else) an action or filter under a name from before 1.7.0 last ran with something attached to it. Written only on a site that shares that feature count |
| Cron | `honeill_ul_prune` (daily), `_send_alert` (once, with the job as its argument), `_weekly_summary` (once, rebooked each week), `_telemetry_send`, `_telemetry_forget` | |

The log names administrators, never visitors. It leaves the site only through alerts the owner switched on.

## Alerts

`honeill_ul_logged` hands each entry to `Honeill_UL_Notifications`, which batches the request's entries and books one cron event to send them, so an update never waits for a mail server or webhook. A channel that fails is retried after 5 minutes, 30 minutes and 2 hours, on that channel only. Webhooks must be https and resolve to a public address. The weekly summary is a single event booked for the next Monday 08:00 site time and rebooked after each run, so it stays at 08:00 across clock changes.

## Names and upgrades

Every code name uses the `honeill_ul_` prefix (`Honeill_UL…` / `HONEILL_UL_` for classes and constants, `honeill-ul-` for CSS, HTML ids and handles), as workspace ADR 0013 and standard §8.1 set out. Until 1.7.0 the prefix was the full slug.

`honeill_ul_upgrade()` runs at the top of the main file on every request, costs one autoloaded option read once it has run, and on the first request after an update:

1. moves each old option to its new name (keeping its autoload setting, never over a value already saved under the new name), user meta, and scheduled events with their time, schedule and arguments, so alerts waiting to be sent still go;
2. renames the diagnostics table, or clears its "installed" flag if the database refuses, so the logger creates it;
3. renames the log's own table to `{prefix}honeill_ul_entries`. If the database refuses, nothing is lost: `honeill_ul_old_table` is set and `Honeill_UL::table()` goes on using `{prefix}honeill_update_log`;
4. makes sure the log level option and the day an old name was last used (`honeill_ul_old_names_day`) exist and are autoloaded;
5. records the running version in `honeill_ul_version`.

Every step checks before it acts, so two requests arriving together, or a second run, change nothing. The routine and `tests/upgrade.php` are shared by every HONeill plugin; only `honeill_ul_renamed()` and the plugin's own step differ.

`includes/deprecated.php` keeps the old public names working: `Honeill_Update_Log` is a `class_alias` of `Honeill_UL`, and callbacks on the old action and filters are run through `do_action_deprecated()` / `apply_filters_deprecated()`.

## Feature counts

Sent with the weekly report only when the site shares feature counts (`Honeill_UL_Telemetry::shares_counts()`). The counts are numbered lists in the main file's `boot()` call, in the order they were added. A site's yes covers the lists it was shown: when a version adds one, the site is asked once more and `shares_list( n )` stays false for the new list until it agrees (standard §8.1).

| List | Count | How it is worked out |
|---|---|---|
| 1 | `entries_7d`, `failures_7d`, `alerts`, `webhook`, `weekly_summary`, `retention_days` | `Honeill_UL::telemetry_metrics()` in `includes/core.php` |
| 2 (1.8.0) | `old_names` | Yes when an action or filter under a name from before 1.7.0 ran in the last 30 days with a callback attached (`honeill_ul_old_names_day`, a date) |

Nothing is written for a count the site hasn't agreed to. `includes/deprecated.php` notes old names without touching how they are answered: WordPress's `deprecated_hook_run` action fires each time an old action or filter is run for a callback still attached to it, and the count is added to the report by a filter on `honeill_ul_telemetry_metrics`.

**Known limit:** the class's earlier name, `Honeill_Update_Log`, is a `class_alias`, and a call through an alias leaves no trace, so `old_names` says nothing about it. Keep the alias until a major release whatever the count says.

## Help

**Tools → HONeill Update Log → Help** has six sections: Getting started, Settings explained, Troubleshooting, Privacy and your data, For developers and Get help. Code samples, hooks and WP-CLI are shown there and in `README.md`, not on the site-owner tabs.

The shared telemetry and logger files keep their few layout styles and one-line scripts inline, so they stay self-contained and identical across plugins. Everything else is in `assets/`.

## Testing

- `tests/check.sh`: everything below in one command, stopping at the first failure; `--quick` leaves the browser tests out, and a check's name runs it alone. CI runs the same checks, one a job.
- `tests/run.php`: filters and the WHERE clause, version labels, capture of installs, updates and deletions, alert batching, retries and the weekly summary's timing, CSV safety, the Public API under both sets of names, the table fallback, and a change on a site that has no table yet.
- `tests/upgrade.php`: the one-time upgrade, with its own WordPress stand-ins.
- `tests/telemetry.php`: the shared consent steps for usage statistics, with their own WordPress stand-ins: what is shared after each answer, and that a count added later waits for its own yes, and what the page says after an answer.
- `tests/logger.php`: the shared Diagnostics tab: what it shows, saving the level, clearing, `diagnostics` in WP-CLI and the part of Site Health, with their own WordPress stand-ins.
- `tests/uninstall.php`: the shared part of deleting the plugin: everything the log and the usage statistics store goes, on every site of a network, and the erase request is sent when it should be.
- `tests/old-names.php`: the old-names feature count, with hooks that behave as WordPress's do: nothing is noted or sent before the site agrees, an old action or filter with a callback attached notes the day (and only the day), and a name nothing is attached to notes nothing.
- Coding standards and static analysis, with the tools pinned in `tests/tools` (`composer.lock`): PHPCompatibilityWP from the plugin's `Requires PHP` up, WordPress's checks as `.phpcs.xml.dist` selects them, and PHPStan as `phpstan.neon.dist` sets it (level 5, read as the oldest PHP in `tests/e2e/plugin.json`, with the WordPress and WP-CLI stubs; `phpstan-baseline.neon` holds the findings known and not fixed yet).
- `tests/guards.sh`: no file is named like a confidential document, an environment file, a database export or a private key, none names a staging host, and the package is exactly the files in `tests/ships.txt`. `tests/package.sh` builds the package from this folder the way `git archive` does, through the `export-ignore` rules in `.gitattributes`.
- `tests/e2e`: Playwright in Chromium against a throwaway WordPress. `boot.sh` builds the site with the plugin installed from its package, and a must-use plugin (`test-site.php`) answers every request to another host itself and sends no email. `plugin.json` lists the plugin's screens and admin-post actions with who may use them. The specs check that the plugin activates with nothing in the debug log; the journeys of this plugin (`specs/02-journeys.spec.js`: retention settings, the diagnostics log, the CSV export, a webhook address); that every screen opens with no error and no axe violation of WCAG 2.0, 2.1 or 2.2 at levels A and AA, each of the plugin's own with one `h1`, and every control reachable with Tab and showing its focus; that visitors, subscribers and editors are turned away from every screen and action, and an administrator without a valid nonce from every action; that the code registers no action or route `plugin.json` doesn't list; and that uninstalling removes everything the plugin stored (options, transients, meta, posts, tables, scheduled events, files in uploads), with no PHP error in the whole run and no request sent to another site.
- CI (`.github/workflows/ci.yml`), on every pull request and push to `main`, once a week, and before a release: PHP syntax and the tests on PHP 7.4 and 8.4, coding standards, static analysis, the guards, WordPress Plugin Check on the packaged build, and the browser tests on the latest WordPress. The weekly run also tries WordPress nightly.
- Before raising `Tested up to`, or after changing a screen, a form or `uninstall.php`: `tests/check.sh`. A new screen, admin-post or AJAX action or REST route is added to `tests/e2e/plugin.json` in the same change, and a new shipped file to `tests/ships.txt`.
- The staging site before each minor release: update over the previous version with entries in the log, check they are all still there, every handler rejects a missing nonce, and a test alert arrives.
