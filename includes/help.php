<?php
/**
 * The Help tab: getting started, each setting in plain English, troubleshooting, privacy, everything for
 * developers, and where to get help. The other screens stay for site owners; code samples live here.
 *
 * Shared across the HONeill plugins: everything above honeill_ul_help_sections() is the same in each copy
 * apart from the prefix and text domain; honeill_ul_help_sections() is this plugin's own content.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** The Help tab's address, optionally at one section: start, settings, troubleshooting, privacy, developers or support. */
function honeill_ul_help_url($section = '') {
    return Honeill_UL::page_url(array('tab' => 'help')) . ($section === '' ? '' : '#honeill-ul-help-' . $section);
}

function honeill_ul_help_tab() {
    $sections = honeill_ul_help_sections();
    echo '<div class="honeill-ul-help"><nav class="honeill-ul-help__nav" aria-label="' . esc_attr__('Help topics', 'honeill-update-log') . '"><ul>';
    foreach ($sections as $id => $section) {
        echo '<li><a href="#honeill-ul-help-' . esc_attr($id) . '">' . esc_html($section['title']) . '</a></li>';
    }
    echo '</ul></nav>';
    foreach ($sections as $id => $section) {
        echo '<section id="honeill-ul-help-' . esc_attr($id) . '" aria-labelledby="honeill-ul-help-' . esc_attr($id) . '-title">';
        echo '<h2 id="honeill-ul-help-' . esc_attr($id) . '-title">' . esc_html($section['title']) . '</h2>';
        echo wp_kses_post($section['html']);
        if (isset($section['after']) && is_callable($section['after'])) {
            call_user_func($section['after']); // a form, which wp_kses_post() would strip
        }
        echo '</section>';
    }
    echo '</div>';
}

/** @param string[] $steps Plain text, in order. */
function honeill_ul_help_steps(array $steps) {
    return '<ol><li>' . implode('</li><li>', array_map('esc_html', $steps)) . '</li></ol>';
}

/**
 * @param array<string,string> $terms Name => explanation, both plain text.
 * @param bool                 $code  Whether the names are code (hooks, functions, commands).
 */
function honeill_ul_help_terms(array $terms, $code = false) {
    $html = '<dl>';
    foreach ($terms as $term => $text) {
        $html .= '<dt>' . ($code ? '<code>' . esc_html($term) . '</code>' : esc_html($term)) . '</dt><dd>' . esc_html($text) . '</dd>';
    }
    return $html . '</dl>';
}

function honeill_ul_help_code($code) {
    return '<pre><code>' . esc_html($code) . '</code></pre>';
}

/** The usage statistics paragraph of "Privacy and your data": the same promise in every HONeill plugin. */
function honeill_ul_help_statistics() {
    return '<p>' . esc_html__('Usage statistics are off unless an administrator turns them on. When they are on, the plugin sends its author, Hayden O\'Neill, a short technical report once a week: a random ID for the site, the plugin, WordPress, PHP and database versions, language, web server type, memory limit, whether it is a multisite network or a test site, and how many posts and media items it has. Your site\'s address, its content and anything about an individual visitor are not sent. Where the plugin can also send feature counts (a few figures about how it is used), that is a separate question, and they are only sent with their own yes. Turning statistics off, or deleting the plugin, asks for what was sent to be erased.', 'honeill-update-log')
        . ' <a href="' . esc_url(Honeill_UL_Telemetry::PRIVACY_URL) . '" rel="noreferrer">' . esc_html__('What is sent and why', 'honeill-update-log') . '</a></p>';
}

/** The "Get help" section, the same in every HONeill plugin. */
function honeill_ul_help_support($diagnostics_url) {
    return '<p>' . esc_html__('If something isn\'t working and Troubleshooting above doesn\'t cover it:', 'honeill-update-log') . '</p><ol>'
        . '<li>' . sprintf(
            /* translators: %s: link to the Diagnostics tab. */
            esc_html__('Open %s and copy the text under "Copy for support". Passwords, keys and IP addresses are already removed from it.', 'honeill-update-log'),
            '<a href="' . esc_url($diagnostics_url) . '">' . esc_html__('Diagnostics', 'honeill-update-log') . '</a>'
        ) . '</li>'
        . '<li>' . sprintf(
            /* translators: %s: link to the support forum. */
            esc_html__('Post it, with what you expected to happen, on the %s. It\'s free, and the plugin\'s author answers there.', 'honeill-update-log'),
            '<a href="https://wordpress.org/support/plugin/honeill-update-log/">' . esc_html__('plugin\'s support forum on WordPress.org', 'honeill-update-log') . '</a>'
        ) . '</li></ol>'
        . '<p>' . sprintf(
            /* translators: %s: link to GitHub. */
            esc_html__('Found a bug, or want to see how something works? The code and its issue list are on %s. Please report security problems privately, through the Security tab there, not on the forum.', 'honeill-update-log'),
            '<a href="https://github.com/haydenoneill/honeill-update-log">GitHub</a>'
        ) . '</p>';
}

/** @return array<string,array{title:string,html:string}> */
function honeill_ul_help_sections() {
    $settings = Honeill_UL::page_url(array('tab' => 'settings'));
    $sections = array();

    $sections['start'] = array(
        'title' => __('Getting started', 'honeill-update-log'),
        'html' => '<p>' . esc_html__('There is nothing to set up. From the moment the plugin is active it records every plugin and theme that is installed, updated, activated, deactivated or deleted, every theme switch and every WordPress update: what changed, from which version to which, who did it, and whether it worked. When something breaks, the log tells you what changed just before.', 'honeill-update-log') . '</p>'
            . honeill_ul_help_steps(array(
                __('Open the Log tab. Changes appear here from now on, newest first; nothing from before the plugin was activated can be shown.', 'honeill-update-log'),
                __('To find something, use the filters above the table: the kind of change, plugins or themes or WordPress, who made it, a date range, or part of a name.', 'honeill-update-log'),
                __('To be told when an update fails, go to Settings → Alerts, choose "Failed updates and installs only", and click "Save and send a test" to check the email arrives.', 'honeill-update-log'),
                __('To keep a copy, click "Export CSV" on the Log tab. It opens in Excel, Numbers or Google Sheets.', 'honeill-update-log'),
            ))
            . '<p>' . esc_html__('The latest changes are also on your Dashboard, in the "Recent plugin and theme changes" box.', 'honeill-update-log') . '</p>',
    );

    $sections['settings'] = array(
        'title' => __('Settings explained', 'honeill-update-log'),
        'html' => '<h3>' . esc_html__('Keeping entries', 'honeill-update-log') . '</h3>'
            . honeill_ul_help_terms(array(
                __('Delete entries older than … days', 'honeill-update-log') => __('How far back the log goes: 365 days unless you change it. The log names the person who made each change, so keep it no longer than you have a use for.', 'honeill-update-log'),
                __('Keep at most … entries', 'honeill-update-log') => __('A ceiling on the log\'s size, 5,000 entries unless you change it. When it is reached, the oldest entries go first. Raise it on a site with a lot of plugins and automatic updates.', 'honeill-update-log'),
            ))
            . '<h3>' . esc_html__('Alerts', 'honeill-update-log') . '</h3>'
            . honeill_ul_help_terms(array(
                __('Send an alert for', 'honeill-update-log') => __('"Nothing (off)" sends no alerts. "Failed updates and installs only" tells you when something goes wrong, which suits most sites. "Every change" also tells you about every successful one; changes made together, such as a bulk update, arrive as one message.', 'honeill-update-log'),
                __('Email to', 'honeill-update-log') => __('Who gets the alerts. Separate several addresses with commas, or leave it empty to use the site\'s admin email.', 'honeill-update-log'),
                __('Webhook (optional)', 'honeill-update-log') => __('For a message in Slack, Discord or a similar app instead of, or as well as, email: paste the "incoming webhook" address the app gives you. Treat it like a password. Once saved, only its host name and last four characters are shown.', 'honeill-update-log'),
                __('Weekly summary', 'honeill-update-log') => __('One email every Monday at 8am, site time, listing the week\'s changes. Nothing is sent in a week with no changes.', 'honeill-update-log'),
                __('Save and send a test', 'honeill-update-log') => __('Saves everything on the tab and sends a test message straight away, so you know alerts will reach you before you need one.', 'honeill-update-log'),
            ))
            . '<h3>' . esc_html__('Elsewhere', 'honeill-update-log') . '</h3>'
            . honeill_ul_help_terms(array(
                __('Usage statistics', 'honeill-update-log') => __('Whether this site sends the plugin\'s author basic technical details once a week. Off unless you turn it on. See Privacy and your data below.', 'honeill-update-log'),
                __('What to record (Diagnostics tab)', 'honeill-update-log') => __('How much the plugin writes about its own work: problems saving to the log, alerts sent or refused. "Errors and warnings" is right for everyday use. This is separate from the log of changes to your site.', 'honeill-update-log'),
                __('Clear log', 'honeill-update-log') => __('Empties the whole log, and can\'t be undone. The log then starts again with one entry saying who cleared it and when. On a multisite network only network administrators can do this.', 'honeill-update-log'),
            )),
    );

    $sections['troubleshooting'] = array(
        'title' => __('Troubleshooting', 'honeill-update-log'),
        'html' => honeill_ul_help_terms(array(
            __('A change isn\'t in the log', 'honeill-update-log') => __('Only changes made through WordPress can be seen. Files replaced directly, by FTP, your host\'s file manager or a deployment tool, never pass through WordPress, and nothing from before the plugin was activated is recorded. Also check the filters above the table aren\'t hiding it.', 'honeill-update-log'),
            __('Alerts aren\'t arriving', 'honeill-update-log') => __('Click "Save and send a test" on the Settings tab, then open Diagnostics: it says what was sent and why anything was refused. If the test email doesn\'t arrive either, the site itself may not be able to send email (try WordPress\'s password reset email), which an SMTP plugin usually fixes. Alerts are sent by WordPress\'s scheduled tasks, so Tools → Site Health also warns if those have stopped running.', 'honeill-update-log'),
            __('"That webhook address wasn\'t saved"', 'honeill-update-log') => __('The address must start with https:// and belong to a public service, like the ones Slack and Discord give you. Addresses on your own network are refused for safety. Everything else on the form was saved.', 'honeill-update-log'),
            __('"The test alert went out on some channels but not all"', 'honeill-update-log') => __('Usually the email was sent but the webhook refused the message. Diagnostics shows the reply the webhook gave. Check the address is still valid in Slack or Discord and paste it again.', 'honeill-update-log'),
            __('The weekly summary didn\'t come', 'honeill-update-log') => __('It is skipped in a week with no changes. Otherwise it is sent on Monday at 8am by the site\'s clock: check your time zone under Settings → General.', 'honeill-update-log'),
            __('Older entries have disappeared', 'honeill-update-log') => __('The log tidies itself once a day using the two "Keeping entries" settings. Raise them if you need to look further back; entries already removed can\'t be brought back.', 'honeill-update-log'),
            __('An update shows as "Failed"', 'honeill-update-log') => __('WordPress reported that the update didn\'t complete. The plugin or theme is usually still on its old version. Try the update again from the Updates screen, and if it keeps failing, your host can tell you why from the server\'s error log.', 'honeill-update-log'),
            __('The person shown isn\'t who I expected', 'honeill-update-log') => __('Changes with nobody signed in, such as automatic updates and some command-line or management tools, are shown as "Auto-update / system". Changes made through a management dashboard that signs in are recorded against the account it uses.', 'honeill-update-log'),
            __('"The log table couldn\'t be created"', 'honeill-update-log') => __('The site\'s database user isn\'t allowed to create tables. Diagnostics shows the exact database error; send it to your host and ask them to allow it.', 'honeill-update-log'),
        )),
    );

    $sections['privacy'] = array(
        'title' => __('Privacy and your data', 'honeill-update-log') ,
        'html' => '<p>' . esc_html__('The log is kept in your own site\'s database and nowhere else. It records the name and user ID of whoever made each change, which is personal data, so it works with WordPress\'s own tools: Tools → Export Personal Data includes a person\'s entries, and Tools → Erase Personal Data replaces their name with "Deleted user" while keeping the record of what changed.', 'honeill-update-log') . '</p>'
            . '<p>' . esc_html__('Entries only leave your site if you turn on alerts or the weekly summary, and then only to the email addresses and webhook you chose. Suggested wording for your privacy policy is under Settings → Privacy → Policy Guide.', 'honeill-update-log') . '</p>'
            . honeill_ul_help_statistics()
            . '<p>' . esc_html__('Deleting the plugin removes the log, its settings and its diagnostics from this site. Export the log first if you need to keep it.', 'honeill-update-log') . '</p>',
    );

    $sections['developers'] = array(
        'title' => __('For developers', 'honeill-update-log'),
        'html' => '<h3>' . esc_html__('Hooks', 'honeill-update-log') . '</h3>'
            . honeill_ul_help_terms(array(
                'honeill_ul_logged' => __('Action: runs after each entry is written, with the entry as an array (logged_at, event, item_type, item_name, item_slug, version_from, version_to, success, user_id, user_name, id).', 'honeill-update-log'),
                'honeill_ul_can_clear' => __('Filter: return false to stop anyone clearing the log.', 'honeill-update-log'),
                'honeill_ul_log_days, honeill_ul_log_max_rows' => __('Filters: how long diagnostics are kept (30 days) and how many (1,000).', 'honeill-update-log'),
            ), true)
            . honeill_ul_help_code("add_action( 'honeill_ul_logged', function ( \$entry ) {\n    if ( ! \$entry['success'] ) {\n        // an update or install failed: \$entry['item_name'], \$entry['version_to']\n    }\n} );")
            . '<h3>' . esc_html__('Reading the log', 'honeill-update-log') . '</h3>'
            . honeill_ul_help_code("\$result = Honeill_UL::query( Honeill_UL::clean_filters( array( 'event' => 'update', 'type' => 'plugin' ) ), 20 );\n// array( 'rows' => array( … ), 'total' => 57 ), newest first")
            . '<p>' . esc_html__('The names used before version 1.7.0 (the Honeill_Update_Log class, the honeill_update_log_logged action and the honeill_update_log_can_clear filter) still work, but are deprecated: move to the new names when you next touch the code.', 'honeill-update-log') . '</p>'
            . '<h3>WP-CLI</h3>'
            . honeill_ul_help_code("wp honeill-update-log list\nwp honeill-update-log list --event=update --type=plugin --format=csv\nwp honeill-update-log prune\nwp honeill-update-log diagnostics\nwp honeill-update-log diagnostics clear")
            . '<p>' . sprintf(
                /* translators: %s: link to the developer documentation. */
                esc_html__('The full reference is in the %s.', 'honeill-update-log'),
                '<a href="https://github.com/haydenoneill/honeill-update-log#readme">' . esc_html__('developer documentation on GitHub', 'honeill-update-log') . '</a>'
            ) . '</p>',
    );

    $sections['support'] = array(
        'title' => __('Get help', 'honeill-update-log'),
        'html' => honeill_ul_help_support(Honeill_UL::page_url(array('tab' => 'diagnostics'))),
    );

    return $sections;
}
