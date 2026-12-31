=== HONeill Update Log ===
Contributors: honeill
Tags: audit log, activity log, plugins, themes, update history
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.8.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A focused audit log of plugin and theme installs, updates, activations and deletions, and WordPress updates: who, when, from/to version, and success.

== Description ==

HONeill Update Log keeps a tidy record of everything that happens to the plugins and themes on your site, and of WordPress updates, so you always know what changed and when — invaluable when a site breaks right after an update, or when several people manage the same install.

For every event it records:

* the date and time,
* the plugin or theme name and folder/file (or WordPress itself for core updates),
* the event — installed, updated, activated, deactivated, or deleted,
* the version (and, for updates, the version it came **from** and went **to**),
* whether it succeeded,
* and who did it (or "Auto-update / system" for unattended updates).

View the log under **Tools → HONeill Update Log**. Filter it by event, type, person and date range, search it, page through it, and export what you're looking at to CSV. A "Recent plugin and theme changes" widget on the Dashboard shows the latest five. On multisite, the network admin has its own view under **Settings → HONeill Update Log**. Old entries are pruned automatically, after a period you choose.

**Alerts:** get an email, or a message in Slack, Discord or any webhook, when something changes or only when an update fails. Changes made together, like a bulk update, arrive as one message. Alerts are sent in the background, so updating never waits for your mail server or Slack, and if a message can't be delivered it's tried again over the next couple of hours. You can also get a weekly summary email every Monday at 8am in your site's time zone. Set it up on the Settings tab, and use "Save and send a test" to check it works. Once saved, only the webhook's host name and last four characters are shown, so it can't be copied from the page.

**Diagnostics:** if the plugin itself has a problem, such as a database write that failed or an alert that couldn't be sent, it's recorded on the Diagnostics tab and flagged in Site Health. You choose how much detail to record, and debug detail switches itself off after 24 hours.

Unlike the big all-in-one activity loggers, this does one thing: plugin, theme and core changes, lightweight and exportable.

**An example**

A shop's checkout stops working on a Tuesday morning. The log shows that three plugins updated themselves overnight, one of them a payment add-on that went from 4.2 to 5.0. The owner rolls that one back and the checkout works again, without guessing.

= Privacy =

Everything is stored in your own database. The log only leaves your site if you turn on alerts or the weekly summary, and then only to the email addresses and webhook you choose. The other outside connection is the optional usage statistics below, which are off unless you opt in.

The log records the display name (or login) and user ID of the logged-in user who made each change, so it holds personal data about your site's administrators (never about visitors). The plugin:

* adds suggested text to **Settings → Privacy → Policy Guide**,
* includes its entries in **Tools → Export Personal Data**,
* and supports **Tools → Erase Personal Data**: the person's name is replaced with "Deleted user" and their user ID is cleared, while the entry itself is kept as the site's record of what changed. This works for people who still have an account on the site; once an account has been deleted, its name stays on older entries until they reach the end of the period you keep entries for (Settings tab).

You can choose how long entries are kept (30 days to 10 years).

**Disclaimer:** This plugin is free software, provided as is and with no warranty, as its GPL licence says. Try it on a staging site first and keep current backups. To the extent the law allows, the author accepts no liability for any loss or damage from using it.

== How to use it ==

1. Activate the plugin. There is nothing to set up: logging starts straight away.
2. Go to **Tools → HONeill Update Log** to see what has changed, newest first. Use the filters to narrow it down, and **Export CSV** to keep a copy.
3. To be told when an update fails, open the **Settings** tab, choose **Failed updates and installs only** under Alerts, and click **Save and send a test**.

Every setting is explained on the plugin's **Help** tab, along with fixes for the common problems.

== For developers ==

There are `wp honeill-update-log` commands for WP-CLI, an action that runs after every entry is written (`honeill_ul_logged`), a filter to stop anyone clearing the log (`honeill_ul_can_clear`) and methods for reading the log from PHP. Examples are on the plugin's Help tab, and the full reference is in the [developer documentation on GitHub](https://github.com/haydenoneill/honeill-update-log#readme).

Names from before version 1.7.0 (`honeill_update_log_…` and the `Honeill_Update_Log` class) still work and are deprecated.

== External services ==

**Alert webhook (optional, off by default).** If you enter a webhook address on the Settings tab, the plugin sends a short JSON message to that address when a change matches your alert setting, and when you click "Save and send a test". The message holds the site name, what changed, the versions, the name of the person who made the change and a link to the log. The service is whichever one you choose (for example Slack: https://slack.com/terms-of-service and https://slack.com/trust/privacy/privacy-policy, or Discord: https://discord.com/terms and https://discord.com/privacy). Nothing is sent if the field is empty.

Optional usage statistics:

* **Service:** HONeill plugin usage statistics (`https://plugin-telemetry.haydenoneill.co.uk/api/v1/report` and `/api/v1/forget`), run by the plugin's author, Hayden O'Neill.
* **Only if you opt in.** HONeill Update Log sends nothing until an administrator clicks "Allow" on the one-time notice (or turns it on in the plugin settings). It is off by default and can be turned off at any time.
* **When it connects:** shortly after you opt in, again about an hour later, then once a week, and when you change what you share. When you opt out, it asks for what it sent about your site to be erased, and keeps asking for up to a day if the request fails; when you delete the plugin, it asks once. Anything not erased that way is deleted automatically after 12 months without a report.
* **What is sent:** the plugin name and version, a random ID created for your site, WordPress/PHP/database versions, site language, whether it is a multisite, whether it is a test site (a staging or local copy), the number of published posts and media items, the web server type (for example Apache or nginx, without its version) and the PHP memory limit. Your site's address is not sent, and neither is any content, password or information about your users or visitors. Like every request, it comes from your server's IP address, which is not stored with the report; the company that hosts the service may keep it in its request logs.
* **Feature counts, only with a separate yes (asked as its own question after you allow usage statistics):** how many changes and failed changes were logged in the past week, which alerts are switched on, whether a webhook and the weekly summary are set up, and how many days entries are kept. Never what changed, who changed it or the webhook address. From 1.8.0 there is one more: whether anything on the site still uses the names this plugin's action and filters had before 1.7.0 (yes or no, never which or how often), so the old names are only retired once nobody relies on them. Sites that agreed to usage statistics before feature counts existed are asked again, and send none unless they agree. Whenever a count is added, sites that already share feature counts are asked again with the new one named, and send it only if they agree.
* **Privacy policy:** https://plugin-telemetry.haydenoneill.co.uk/privacy?utm_source=honeill-update-log&utm_medium=wordpress-org&utm_campaign=usage-statistics
* **Terms of use:** https://plugin-telemetry.haydenoneill.co.uk/terms?utm_source=honeill-update-log&utm_medium=wordpress-org&utm_campaign=usage-statistics

== Installation ==

1. In your WordPress dashboard, go to **Plugins → Add New**, search for "HONeill Update Log", then click **Install Now** and **Activate**. Logging starts immediately.
2. View the log under **Tools → HONeill Update Log**.

== Frequently Asked Questions ==

= Will I get an alert if my site's scheduled tasks are switched off? =

Alerts are sent by WordPress's scheduled tasks (WP-Cron). Most sites run these automatically. If your host has switched them off without running them from a server cron job instead, alerts wait, and Site Health tells you so.

= What does it record? =

Every plugin and theme install, update, activation, deactivation and deletion, and every WordPress update (manual or automatic): when it happened, who did it, the version it went from and to, and whether it worked. Translation updates aren't recorded.

= Where do I find the log? =

Tools → HONeill Update Log (Network Admin → Settings on multisite). You can filter it, export it as CSV, and get an email or webhook alert when something changes or fails.

= Does it slow my site down? =

No. It only does anything when a plugin, theme or WordPress update happens, and the log screen is for administrators only. Alerts are sent in the background by WordPress's scheduled tasks, so updates never wait for an email or a Slack message to go out.

= How long are entries kept? =

By default, the most recent 5,000 entries and nothing older than a year. You can change both on the Settings tab, from 30 days to 10 years and from 500 to 100,000 entries. Older entries are removed once a day.

= Why is the "from" version blank on some entries? =

There was no earlier version to record: it was a brand-new install, or the plugin or theme was already there before Update Log was turned on.

= Can someone clear the log to hide what they did? =

Only administrators can clear it, and clearing always leaves a "Log cleared" entry saying who did it, so it can't be done quietly. A developer can also switch clearing off completely (see the note for developers above).

= Where is the log stored? =

In its own table in your site's database. Deleting the plugin removes the table, on every site of a multisite network.

= Where do I find help? =

On the Help tab under Tools → HONeill Update Log: getting started, every setting explained, and fixes for common problems. If you're still stuck, ask on the plugin's support forum on WordPress.org.

== Screenshots ==

1. The Log: every install, update, activation, deactivation and deletion, with who did it and whether it worked, and filters by event, type, person, date and name.
2. Settings: how long entries are kept, and alerts by email or webhook.
3. Diagnostics: what the plugin itself has been doing, such as an alert that could not be sent.
4. Help: getting started, every setting explained, troubleshooting, privacy and notes for developers.
5. The Dashboard box with the latest changes.

== Changelog ==

= 1.8.5 =
* Fixed: if the site's database refused to create the table for the Diagnostics tab, the plugin took it for made and never tried again. It now tries again after an hour, and the Diagnostics tab says so meanwhile.
* Fixed: on a Windows server, a database table prefix with capital letters made the plugin report that the log's table couldn't be created, although it was there and in use.
* Fixed: where the database had refused the log's table, the log only said that nothing had been logged yet. It now says what is wrong and whom to ask.
* Fixed: on such a site in debug mode, activating any plugin warned of "unexpected output".

= 1.8.4 =
* Fixed: a weekly summary switched on before 08:00 on a Monday was first booked for the week after. Thanks to trailwww-cell.
* Fixed: a weekly summary that went out late, because nobody had visited the site for a while, left out whatever was more than seven days old. Each one now starts where the last one stopped.
* Fixed: pressed before the page had finished loading, or with JavaScript off, "Clear log" and "Clear diagnostics" went ahead without asking. The question now comes whatever happens.
* Fixed: a webhook address the plugin can't use, such as one without https://, was left out without a word. The page now says so, and the address that was saved before stays.
* Fixed: refreshing the page after saving or clearing something no longer repeats its message.
* Fixed: beside another plugin that makes a certain mistake with WordPress's lists, every page of the admin stopped with a critical error in this one.
* On a multisite network, the screens in the network admin now say that they are about the main site's log.
* The plugin's name is now written HONeill. Nothing else about it changes: its address, settings and code names stay as they were.

= 1.8.3 =
* Fixed: updating from version 1.6.0 or earlier stopped the whole site with a critical error if an administrator had ever closed the usage statistics question with the X. The update now goes through, and a site it stopped works again as soon as this version is in place.
* Fixed: on a multisite network, a change made on a site whose dashboard had never been opened (by a script or another plugin, for example) was not recorded, because that site had no log table yet. The table is now made when the first change needs it. Single sites were never affected.
* Fixed: uninstalling with WP-CLI in one step (`wp plugin uninstall honeill-update-log --deactivate`) left one of the plugin's tables and a setting behind.
* Fixed: the Settings tab had two Save buttons, and each lost what had just been changed in the other half. There is now one for the whole tab.
* Fixed: a mistyped address under "Email to" was left out without a word. It now stays in the box, with a note beside it that names it.
* `wp honeill-update-log list` says so when a filter's value isn't one, instead of listing everything.
* Usage statistics (only if you allowed them) hold less: your site's address, the theme's name and the numbers of users and pages are no longer sent, and those already stored have been deleted. Instead of the address they say whether it is a test site. The question names the plugin's author, and opening "What is sent and why" no longer tells that page which site you came from.
* The readme, the Help tab and the suggested privacy text say that the weekly summary also sends names by email, and what is still shown of a saved webhook address.
* The Diagnostics tab is now the same in every HONeill plugin: entries can be filtered by level, and "Copy for support" is there before anything has been recorded.
* After you turn usage statistics on or off, the page says at the top what holds now, and screen readers hear it.

= 1.8.2 =
* The External services section now links to the terms of use as well as the privacy policy, and a short disclaimer is added to the description. Links to the usage statistics pages say which plugin they came from. No other changes.

= 1.8.1 =
* Tidier screens: text beside a button now sits level with it, buttons have room under the text above them, sections have room above their headings, and boxes have the same space inside at the top and the bottom.

= 1.8.0 =
* New, and only with its own yes: one more feature count, whether anything on the site still uses the code names from before 1.7.0 (yes or no only). It tells the author when the old names can safely be retired. Sites that already share feature counts are asked once more and send it only if they agree; nothing changes for anyone else.
* The plugin's page on WordPress.org now has screenshots.

= 1.7.0 =
* Faster: email and webhook alerts are sent in the background, so installing or updating no longer waits for your mail server or Slack. Deactivating or deleting HONeill Update Log itself still alerts straight away.
* More reliable: an alert that can't be delivered is tried again after 5 minutes, 30 minutes and 2 hours, and only on the channel that failed, so nobody gets the same email twice. Each try is recorded on the Diagnostics tab. Switching alerts off also cancels any still waiting.
* Site Health now warns if alerts are stuck because WordPress's scheduled tasks aren't running.
* Fixed: the weekly summary stays at 8am site time after the clocks change, and covers exactly the past seven days. The Settings tab shows when the next one goes.
* Accessibility: every form field on the plugin's screens has its own ID, and the weekly summary option is grouped with its label for screen readers.
* Accessibility: the plugin or theme folder shown under each entry is darker, so it is easier to read.
* Phones and narrow windows: the log table scrolls sideways on its own (and can be scrolled with the keyboard) instead of making the whole screen scroll.
* New: a Help tab with getting started, every setting explained, troubleshooting, privacy and everything for developers in one place.
* For developers: every code name now starts `honeill_ul_` (the `honeill_ul_logged` action, the `honeill_ul_can_clear` filter) and the main class is `Honeill_UL`. The earlier `honeill_update_log_…` names and the `Honeill_Update_Log` class keep working and are deprecated.
* Your log, settings, alerts waiting to be sent and scheduled tasks move to the new names by themselves the first time the site loads after updating. Nothing needs doing.
* The plugin's code is split into smaller files by area, and its styles and script load from files instead of the page.

= 1.6.0 =
* Security: the saved webhook address is never shown again after saving, like a password. Leave the field blank to keep it, paste a new one to replace it, or tick "Remove the saved webhook".
* Security: plugin, theme and user names in alerts can no longer ping a whole Slack or Discord channel.
* Privacy: the suggested privacy policy text now mentions that alerts send details to the chosen email addresses or chat channel.
* Fixed: the weekly summary goes out on Monday at 8am in the site's own time zone, and covers the right days.
* Fixed: exporting a very large log no longer risks running out of memory.
* Fixed: searches containing "&" or "#" keep working on the second page of results.
* Names: Site Health, Diagnostics and alert emails use the full "HONeill Update Log" name.
* Usage statistics (opt-in only): the question now says plainly that your site address is sent, feature counts are asked as a question of their own, only the web server's name is sent (not its version), the PHP memory limit is reported correctly, a request to erase your data is retried until the server confirms it, and only one HONeill question shows per screen.

= 1.5.1 =
* Clearer FAQs, written for site owners.
* The screen's title is now "HONeill Update Log", matching its menu item and the other HONeill plugins.

= 1.5.0 =
* New: optional feature counts in usage statistics, with their own separate yes. Sites that already share usage statistics are asked once whether to add them; nothing extra is sent unless they agree. See "External services" for exactly what is counted.
* Changed: turning usage statistics on from the settings screen now turns on the basic statistics only; feature counts have their own button.

= 1.4.2 =
* Improved: tidier settings screens — code examples scroll instead of being cut off, buttons and fields line up, consistent spacing.
* Improved: "No thanks" to usage statistics in any HONeill plugin now stops all of them asking.

= 1.4.1 =
* New: a Settings link on the Plugins screen, including the network admin.

= 1.4.0 =
* New: alerts by email and/or webhook (Slack, Discord or any service that accepts JSON) for every change or only for failed updates, batched so a bulk update sends one message, with a "Save and send a test" button.
* New: weekly summary email, every Monday, skipped when nothing changed.
* New: Diagnostics tab recording the plugin's own problems and activity (failed database writes, alerts sent or refused, clean-ups), with adjustable detail, debug that switches itself off after 24 hours, "Copy for support" and `wp honeill-update-log diagnostics`. Webhook addresses are never recorded.
* New: Site Health check that warns if changes can't be recorded or alerts are failing.
* New: the log screen is now split into Log, Settings and Diagnostics tabs.
* Developers: the `honeill_update_log_logged` action fires with each new entry. The functions other code can rely on are listed in the README and checked by automated tests.

= 1.3.0 =
* New: themes and WordPress core are logged too: theme installs, updates, switches and deletions, and core updates (manual and automatic, including failed automatic ones).
* New: filter the log by event, type, person and date range, and search by name or folder. "Export CSV" exports what the filters show.
* New: choose how long entries are kept (30 days to 10 years) and how many (500 to 100,000).
* New: a "Recent plugin and theme changes" Dashboard widget.
* New: on multisite, the network admin has its own view of the log, where network-wide installs and updates are recorded.
* New: WP-CLI commands: `wp honeill-update-log list` (with the same filters, in table, CSV, JSON or YAML) and `wp honeill-update-log prune`.
* Privacy: the log holds administrators' names, so it now works with WordPress's privacy tools: suggested privacy policy text, personal data export, and erasure (the name is replaced with "Deleted user"; the entry is kept).
* Accessibility: the event filter no longer reloads the page as soon as it changes (it has a Filter button), table headers are marked up for screen readers, and pages are labelled.
* Changed: the usage statistics question only appears on the plugin's own page, and can be dismissed.
* Changed: requires WordPress 5.8 or later (for theme deletion logging).
* Fixed: the readme pointed to "Tools → Update Log"; the menu item is "Tools → HONeill Update Log".

= 1.2.1 =
* Tested with WordPress 7.2.
* Changed: usage statistics now go to plugin-telemetry.haydenoneill.co.uk (same service and privacy policy, new address).

= 1.2.0 =
* New: optional, opt-in usage statistics (off by default). A one-time notice asks administrators whether to share basic, non-personal site information weekly; it can be changed under Tools → HONeill Update Log. Opting out or deleting the plugin erases this site's data. See "External services".

= 1.1.1 =
* Fixed: plugin installs were not being logged. Uploading a ZIP that replaces an installed plugin is now logged as an update, with the version it came from.
* Security: a plugin with a very long name or version could avoid being logged at all. Values are now trimmed to fit instead.
* Fixed: failed updates (download, unpack or install errors) could be recorded as successful. Bulk updates now record each plugin's own result, and capture the "from" version too.
* Fixed: deleted plugins' name and version are read just before deletion. The log no longer re-reads every plugin's header on each admin page load.
* Security: the CSV export neutralises spreadsheet formulas in every text cell (including tab and carriage-return prefixes) and writes standard RFC 4180 CSV without PHP 8.4 deprecation notices.
* "Clear log" now asks for confirmation.
* Uninstall now cleans up every site on a multisite network.

= 1.1.0 =
* Hardened "Clear log": administrators only (super admins on multisite), the clear is itself logged so it can't be done silently, and it can be disabled via the honeill_update_log_can_clear filter.
* Added a "Log cleared" event type, shown in the log and the events filter.
* Branded the admin menu label (Tools → HONeill Update Log), tidied the plugin description, and resolved Plugin Check warnings on the plugin's own custom-table queries.

= 1.0.0 =
* Initial release: logs plugin install, update (from/to version), activate, deactivate and delete, with user, timestamp and success. Tools screen with filtering, pagination, CSV export and daily auto-prune.

== Upgrade Notice ==

= 1.8.5 =
For sites whose database refused the plugin a table, or that run on a Windows server with capital letters in the table prefix. Nothing changes for others.

= 1.8.4 =
The weekly summary now starts in the right week, and clearing the log always asks first. Nothing needs doing.

= 1.8.3 =
On a multisite network, changes are now recorded on sites whose dashboard has never been opened. Nothing needs doing.

= 1.8.2 =
Readme and link updates only. Nothing else changes.

= 1.8.1 =
Tidier spacing on the plugin's screens. Nothing else changes.

= 1.8.0 =
One optional addition to the usage statistics, asked as its own question: whether code names from before 1.7.0 are still in use. Nothing changes unless you say yes.

= 1.7.0 =
Alerts are sent in the background and retried. Adds a Help tab. For developers, code names now start honeill_ul_; the old names keep working, and your log and settings move across automatically.

= 1.5.1 =
Clearer help text and consistent naming. No changes to how the plugin works.

= 1.5.0 =
Adds optional feature counts to usage statistics, with their own separate consent.

= 1.4.2 =
Tidier settings screen; one "No thanks" now covers every HONeill plugin.

= 1.4.1 =
Adds a Settings link on the Plugins screen.

= 1.4.0 =
Adds email and webhook alerts (including failed-update alerts and a weekly summary), a Diagnostics tab and a Site Health check.

= 1.3.0 =
Now logs themes and WordPress core updates, adds filters, search, a Dashboard widget and WP-CLI, and works with WordPress's privacy export and erase tools.

= 1.2.1 =
WordPress 7.2 compatibility and a new address for the optional usage statistics.

= 1.2.0 =
Adds optional, opt-in usage statistics. Nothing is sent unless an administrator chooses to allow it.

= 1.1.1 =
Installs are now logged, failed updates are recorded correctly, and a plugin can no longer slip past the log with an over-long version string.
