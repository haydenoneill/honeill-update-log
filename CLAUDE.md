# Honeill Update Log

Records every plugin, theme and WordPress install, update, activation, deactivation and deletion, with who did it and whether it worked, and can send email or webhook alerts. It is live on WordPress.org, so nothing public may break. One of five Honeill plugins built to the same standard (workspace `docs/wordpress-plugin-standard.md`; naming, layout and help are §8 and ADR 0013).

- Read first: `README.md` (Public API, and the table of names from before 1.7.0), `readme.txt`, `docs/architecture.md`.
- Documents: `README.md`, `readme.txt`, the Help tab, `docs/architecture.md` and this file keep the layout every Honeill plugin uses (standard §8.3 to §8.5). Update them in the same change as the code they describe.
- Names: `honeill_ul_` for every code name (options, hooks, nonce and admin-post actions, cron, tables), `Honeill_UL` / `Honeill_UL_…` / `HONEILL_UL_` for classes and constants, `honeill-ul-` for CSS, HTML ids and handles, `honeillUl` in JavaScript. The slug `honeill-update-log` stays for the text domain, the admin page and WP-CLI.
- Never remove or change anything in `includes/deprecated.php`, or the old names in `tests/run.php`, without Hayden saying so. A new public name needs a row in README's Public API and a contract test.
- Layout: a short main file; `includes/core.php` is the `Honeill_UL` class, and its methods live in one trait per area (`capture`, `query`, `privacy`, `admin`, `health`, `export`). Add a method to the trait for its area; attach its hook in `Honeill_UL::boot()`. The trait files must be required before `core.php`. Admin CSS and JS are in `assets/`; no inline CSS or JS beyond small data, and no file over about 800 lines. PHP 7.4: constants stay in the class, not in traits.
- Shared files: `includes/logger.php`, `includes/telemetry.php`, `includes/upgrade.php`, `tests/upgrade.php`, `tests/telemetry.php` and the renderer at the top of `includes/help.php` are the same in every Honeill plugin apart from the prefix. Change them in all five together, never here alone.
- The log's table is always reached through `Honeill_UL::table()`: on a site whose database refused the 1.7.0 rename it is still `{prefix}honeill_update_log`.
- Admin forms: capability check, `check_admin_referer()`, sanitise, act, notice, `wp_safe_redirect()`, exit. Print nonces with `self::nonce_field()` and give submit buttons a unique `honeill-ul-…` id (or an empty name), so ids never repeat on a screen.
- Help: anything a site owner could get stuck on gets an entry in `includes/help.php`; code samples and WP-CLI live on the Help tab only.
- Stored names: add an option, cron hook or table to `uninstall.php` when you add it. Renaming one needs an entry in `honeill_ul_renamed()` in `includes/upgrade.php`.
- Privacy: the log holds administrators' names; webhook addresses are secrets and never logged or shown again. Keep the exporter and eraser working when the table changes.
- Alerts are sent from cron, never during an update request, and retried per channel. Don't send from the request that made the change.
- Checks: `php tests/run.php` (CI also runs PHP 7.4 and 8.4 syntax, PHPCompatibility 7.4+ and Plugin Check). PHP 7.4 syntax only.
- Style: match the existing code and `.editorconfig` (4 spaces in PHP and CSS, tabs in JS, no `=` or `=>` lined up in columns), no comments that restate the code, British English in user-facing text, every string translatable with the `honeill-update-log` text domain.
- Releases: bump `Version:` and `HONEILL_UL_VERSION` in the main file, `Stable tag:` and the changelog in `readme.txt` in one PR; after merging, Hayden runs `wp-release`.
