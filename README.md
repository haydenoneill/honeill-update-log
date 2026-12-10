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

## Privacy

The log stays in one custom table (`{prefix}honeill_update_log`) in your own database and never leaves your site. The only outside connection is the opt-in usage statistics below.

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

Logic checks that don't need WordPress run with `php tests/run.php` (CI runs them too). Git is the source of truth. Releasing: bump `Version:` in the plugin header, `Stable tag:` and the changelog in `readme.txt`, push to `main`, then run `wp-release`. It pushes a signed tag, and the release workflow verifies it, runs Plugin Check and deploys to [WordPress.org](https://plugins.svn.wordpress.org/honeill-update-log/). There is no build step.

```
honeill-update-log.php   main plugin file
includes/telemetry.php   opt-in usage statistics
uninstall.php            drops the table and options (every site on multisite)
readme.txt               WordPress.org readme (changelog lives here)
tests/run.php            logic checks (not shipped)
```

## Licence

GPLv2 or later. See [LICENSE](LICENSE).
