<?php
/**
 * Tools → HONeill Update Log: the menu, the log table and its filters, and the Settings, Alerts and
 * Diagnostics tabs with their forms; plus the dashboard widget.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_UL_Admin
{
    public static function menu(): void
    {
        add_management_page(
            __('HONeill Update Log', 'honeill-update-log'),
            __('HONeill Update Log', 'honeill-update-log'),
            'manage_options',
            self::PAGE,
            array(__CLASS__, 'render')
        );
    }

    /**
     * On multisite, network-wide installs and updates are made from the network admin and logged
     * against the main site, so the network admin gets its own view of that log.
     */
    public static function network_menu(): void
    {
        add_submenu_page(
            'settings.php',
            __('HONeill Update Log', 'honeill-update-log'),
            __('HONeill Update Log', 'honeill-update-log'),
            'manage_network_options',
            self::PAGE,
            array(__CLASS__, 'render')
        );
    }

    private static function view_capability(): string
    {
        return is_network_admin() ? 'manage_network_options' : 'manage_options';
    }

    /** "Settings" on the Plugins screen, per site and in the network admin. */
    public static function action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::page_url(array('tab' => 'settings'))) . '">' . esc_html__('Settings', 'honeill-update-log') . '</a>');
        return $links;
    }

    /** A form's nonce without the id wp_nonce_field() gives it: a screen holds several forms, and an id must be unique. */
    private static function nonce_field(string $action): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
    }

    public static function page_url(array $args = array()): string
    {
        $base = is_network_admin() ? network_admin_url('settings.php') : admin_url('tools.php');
        return add_query_arg(array_merge(array('page' => self::PAGE), $args), $base);
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, 'page_' . self::PAGE) === false && $hook !== 'index.php') {
            return;
        }
        wp_enqueue_style('honeill-ul-admin', plugins_url('assets/admin.css', HONEILL_UL_FILE), array(), self::VERSION);

        if ($hook === 'index.php') {
            return;
        }
        wp_enqueue_script('honeill-ul-admin', plugins_url('assets/admin.js', HONEILL_UL_FILE), array(), self::VERSION, true);
    }

    /** A message is said once: WordPress takes these out of the address once the page is open, so a refresh doesn't repeat it. @param mixed $names An array, unless another plugin's filter forgot to return it. */
    public static function forget_notice($names): array
    {
        return array_merge((array) $names, array('honeill_ul_notice'));
    }

    /**
     * Who may clear the log and change how long entries are kept — deliberately stricter than
     * viewing: super admins on multisite, administrators on single sites. Return false from this
     * filter to disable clearing entirely, e.g. add_filter('honeill_ul_can_clear', '__return_false');
     */
    private static function can_clear(): bool
    {
        $cap = is_multisite() ? 'manage_network_options' : 'manage_options';
        return (bool) apply_filters('honeill_ul_can_clear', current_user_can($cap));
    }

    private static function can_change_settings(): bool
    {
        return current_user_can(is_multisite() ? 'manage_network_options' : 'manage_options');
    }

    /** @return array{event:string,type:string,user:int,from:string,to:string,search:string} */
    private static function request_filters(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters; not state-changing. Every value is sanitised by clean_filters().
        return self::clean_filters(wp_unslash($_GET));
    }

    /** What is said where there are no entries, unless the database refused the table: admin_init() has just asked for it. */
    private static function none(string $said): string
    {
        return get_option(self::OPT_DB_VERSION) === self::DB_VERSION ? $said : __('The log table couldn\'t be created, so changes aren\'t being recorded. Your database user may not be allowed to add tables; ask your host.', 'honeill-update-log');
    }

    /** @return array<int,string> user ID => name recorded for them */
    private static function logged_users(): array
    {
        global $wpdb;
        $table = self::table();
        $shown = $wpdb->hide_errors(); // as in query()
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; no user input
        $rows = $wpdb->get_results("SELECT user_id, MAX(user_name) AS user_name FROM {$table} WHERE user_id > 0 GROUP BY user_id ORDER BY user_name ASC LIMIT 200");
        $wpdb->show_errors($shown);
        $users = array();
        foreach ((array) $rows as $row) {
            $users[(int) $row->user_id] = (string) $row->user_name;
        }
        return $users;
    }

    public static function render(): void
    {
        if (!current_user_can(self::view_capability())) {
            wp_die(esc_html__('You do not have permission to access this page.', 'honeill-update-log'), '', array('response' => 403));
        }

        $events = self::events();
        $types = self::types();
        $filters = self::request_filters();
        $active = array_filter($filters);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination value
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $result = self::query($filters, self::PER_PAGE, ($paged - 1) * self::PER_PAGE);

        echo '<div class="wrap honeill-ul-page">';
        echo '<h1>' . esc_html__('HONeill Update Log', 'honeill-update-log') . '</h1>';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch, checked against the known tabs
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'log';
        $tabs = array(
            'log' => __('Log', 'honeill-update-log'),
            'settings' => __('Settings', 'honeill-update-log'),
            'diagnostics' => __('Diagnostics', 'honeill-update-log'),
            'help' => __('Help', 'honeill-update-log'),
        );
        if (!isset($tabs[$tab])) {
            $tab = 'log';
        }
        echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__('HONeill Update Log sections', 'honeill-update-log') . '">';
        foreach ($tabs as $slug => $label) {
            $current = $tab === $slug;
            echo '<a href="' . esc_url(self::page_url($slug === 'log' ? array() : array('tab' => $slug))) . '" class="nav-tab' . ($current ? ' nav-tab-active' : '') . '"' . ($current ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag
        $notice = isset($_GET['honeill_ul_notice']) ? sanitize_key(wp_unslash($_GET['honeill_ul_notice'])) : '';
        $messages = array(
            'cleared' => array('success', __('Log cleared.', 'honeill-update-log')),
            'saved' => array('success', __('Settings saved.', 'honeill-update-log')),
            'test_sent' => array('success', __('Test alert sent. If it doesn\'t arrive, the Diagnostics tab says why.', 'honeill-update-log')),
            'test_failed' => array('error', __('The test alert couldn\'t be sent. The Diagnostics tab says why.', 'honeill-update-log')),
            'test_partial' => array('warning', __('The test alert went out on some channels but not all (for example the email was sent but the webhook refused it). The Diagnostics tab says which and why.', 'honeill-update-log')),
            'test_none' => array('warning', __('Add an email address or a webhook first.', 'honeill-update-log')),
            'webhook_bad' => array('error', __('That webhook address wasn\'t saved: it must start with https:// and point to a public address, like the one Slack or Discord gives you. Everything else was saved.', 'honeill-update-log')),
            'emails_bad' => array('error', __('Not everything under "Email to" is an email address: see the note beside it. Everything else was saved.', 'honeill-update-log')),
            'diag_saved' => array('success', __('Logging level saved.', 'honeill-update-log')),
            'diag_clear' => array('success', __('Diagnostics cleared.', 'honeill-update-log')),
        );
        if (isset($messages[$notice])) {
            echo '<div class="notice notice-' . esc_attr($messages[$notice][0]) . ' is-dismissible"><p>' . esc_html($messages[$notice][1]) . '</p></div>';
        }

        if ($tab === 'help') {
            honeill_ul_help_tab();
            echo '</div>';
            return;
        }
        if (is_network_admin()) {
            echo '<p>' . esc_html__('This is the main site\'s log and its settings. What is installed, updated or deleted for the whole network is recorded there. Every other site has a log and settings of its own, under its Tools menu.', 'honeill-update-log') . '</p>';
        }
        if ($tab === 'settings') {
            self::render_settings();
            if (!is_network_admin()) {
                echo '<h2>' . esc_html__('Usage statistics', 'honeill-update-log') . '</h2>';
                Honeill_UL_Telemetry::render_setting();
            }
            echo '</div>';
            return;
        }
        if ($tab === 'diagnostics') {
            self::render_diagnostics();
            echo '</div>';
            return;
        }

        // Filters.
        echo '<form method="get" class="honeill-ul-filters" role="search" aria-label="' . esc_attr__('Filter the log', 'honeill-update-log') . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">';
        self::select_field('event', __('Event', 'honeill-update-log'), array('' => __('All events', 'honeill-update-log')) + $events, $filters['event']);
        self::select_field('type', __('Type', 'honeill-update-log'), array('' => __('Everything', 'honeill-update-log')) + $types, $filters['type']);
        $users = self::logged_users();
        if ($users) {
            self::select_field('user', __('By', 'honeill-update-log'), array('' => __('Anyone', 'honeill-update-log')) + $users, $filters['user'] ? (string) $filters['user'] : '');
        }
        echo '<label>' . esc_html__('From', 'honeill-update-log') . ' <input type="date" name="from" value="' . esc_attr($filters['from']) . '"></label>';
        echo '<label>' . esc_html__('To', 'honeill-update-log') . ' <input type="date" name="to" value="' . esc_attr($filters['to']) . '"></label>';
        echo '<label>' . esc_html__('Search', 'honeill-update-log') . ' <input type="search" name="search" value="' . esc_attr($filters['search']) . '" placeholder="' . esc_attr__('Name or folder', 'honeill-update-log') . '"></label>';
        submit_button(__('Filter', 'honeill-update-log'), 'secondary', '', false);
        if ($active) {
            echo ' <a href="' . esc_url(self::page_url()) . '">' . esc_html__('Clear filters', 'honeill-update-log') . '</a>';
        }
        echo '</form>';

        // Actions.
        echo '<div class="honeill-ul-actions">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_ul_export');
        echo '<input type="hidden" name="action" value="honeill_ul_export">';
        foreach ($active as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }
        submit_button($active ? __('Export these entries (CSV)', 'honeill-update-log') : __('Export CSV', 'honeill-update-log'), 'secondary', 'submit', false, array('id' => 'honeill-ul-export'));
        echo '</form>';

        if (self::can_clear()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr(self::clear_question()) . '">';
            self::nonce_field('honeill_ul_clear');
            echo '<input type="hidden" name="action" value="honeill_ul_clear">';
            echo '<input type="hidden" name="network" value="' . (is_network_admin() ? '1' : '0') . '">';
            submit_button(__('Clear log', 'honeill-update-log'), 'delete', 'submit', false, array('id' => 'honeill-ul-clear'));
            echo '</form>';
        }
        echo '</div>';

        /* translators: %s: number of log entries. */
        echo '<p>' . esc_html(sprintf(_n('%s entry', '%s entries', $result['total'], 'honeill-update-log'), number_format_i18n($result['total']))) . '</p>';

        // Table.
        echo '<div class="honeill-ul-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Log entries', 'honeill-update-log') . '"><table class="widefat striped honeill-ul-table"><caption class="screen-reader-text">' . esc_html__('Log entries, newest first', 'honeill-update-log') . '</caption><thead><tr>';
        foreach (array(
            __('When', 'honeill-update-log'),
            __('Event', 'honeill-update-log'),
            __('Item', 'honeill-update-log'),
            __('Version', 'honeill-update-log'),
            __('Result', 'honeill-update-log'),
            __('By', 'honeill-update-log'),
        ) as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';

        if (empty($result['rows'])) {
            echo '<tr><td colspan="6">' . esc_html(self::none($active ? __('No entries match these filters.', 'honeill-update-log') : __('No events logged yet.', 'honeill-update-log'))) . '</td></tr>';
        } else {
            $fmt = get_option('date_format') . ' ' . get_option('time_format');
            foreach ($result['rows'] as $row) {
                echo '<tr>';
                echo '<td>' . esc_html(wp_date($fmt, strtotime($row->logged_at . ' UTC'))) . '</td>';
                echo '<td>' . esc_html($events[$row->event] ?? $row->event) . '</td>';
                echo '<td>' . esc_html($row->item_name);
                if ($row->event !== 'cleared') {
                    echo ' <span class="honeill-ul-muted">(' . esc_html($types[$row->item_type] ?? $row->item_type) . ')</span>';
                }
                if ($row->item_slug !== '' && $row->item_type !== 'core') {
                    echo '<br><code class="honeill-ul-muted">' . esc_html($row->item_slug) . '</code>';
                }
                echo '</td>';
                echo '<td>' . esc_html(self::version_label($row->version_from, $row->version_to)) . '</td>';
                echo '<td>' . ($row->success ? '<span class="honeill-ul-ok">' . esc_html__('Success', 'honeill-update-log') . '</span>' : '<span class="honeill-ul-failed">' . esc_html__('Failed', 'honeill-update-log') . '</span>') . '</td>';
                echo '<td>' . esc_html($row->user_name) . '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table></div>';

        // Pagination.
        $pages = (int) ceil($result['total'] / self::PER_PAGE);
        if ($pages > 1) {
            $links = paginate_links(array(
                'base' => add_query_arg('paged', '%#%', self::page_url(array_map('rawurlencode', $active))), // a search with & or # must survive onto page 2
                'format' => '',
                'current' => $paged,
                'total' => $pages,
            ));
            echo '<nav class="tablenav" aria-label="' . esc_attr__('Log pages', 'honeill-update-log') . '"><div class="tablenav-pages">' . wp_kses_post((string) $links) . '</div></nav>';
        }

        echo '</div>';
    }

    /** @param array<string,string> $options */
    private static function select_field(string $name, string $label, array $options, string $selected): void
    {
        echo '<label>' . esc_html($label) . ' <select name="' . esc_attr($name) . '">';
        foreach ($options as $value => $text) {
            echo '<option value="' . esc_attr((string) $value) . '"' . selected($selected, (string) $value, false) . '>' . esc_html($text) . '</option>';
        }
        echo '</select></label>';
    }

    /** One form for both parts, so a change in either is saved whichever button is pressed. */
    private static function render_settings(): void
    {
        if (!self::can_change_settings()) {
            echo '<h2>' . esc_html__('Keeping entries', 'honeill-update-log') . '</h2>';
            /* translators: 1: number of entries kept, 2: days entries are kept. */
            echo '<p class="description">' . esc_html(sprintf(__('Keeps up to %1$s entries, pruned daily after %2$d days.', 'honeill-update-log'), number_format_i18n(self::max_rows()), self::retention_days())) . '</p>';
            echo '<h2>' . esc_html__('Alerts', 'honeill-update-log') . '</h2>';
            echo '<p class="description">' . esc_html__('A network administrator can set up email or webhook alerts here.', 'honeill-update-log') . '</p>';
            return;
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_ul_settings');
        echo '<input type="hidden" name="action" value="honeill_ul_settings">';
        echo '<input type="hidden" name="network" value="' . (is_network_admin() ? '1' : '0') . '">';
        self::render_keeping();
        self::render_alerts();
        echo '<div class="honeill-ul-buttons">';
        submit_button(__('Save settings', 'honeill-update-log'), 'primary', 'save', false, array('id' => 'honeill-ul-settings-save'));
        submit_button(__('Save and send a test', 'honeill-update-log'), 'secondary', 'test', false, array('id' => 'honeill-ul-alerts-test'));
        echo '</div></form>';
    }

    private static function render_keeping(): void
    {
        echo '<h2>' . esc_html__('Keeping entries', 'honeill-update-log') . '</h2>';
        echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="honeill-ul-days">' . esc_html__('Delete entries older than', 'honeill-update-log') . '</label></th><td>';
        echo '<input id="honeill-ul-days" type="number" min="30" max="3650" name="retention_days" value="' . esc_attr((string) self::retention_days()) . '" class="small-text" aria-describedby="honeill-ul-days-help"> ' . esc_html__('days', 'honeill-update-log');
        echo '<p class="description" id="honeill-ul-days-help">' . esc_html__('Between 30 days and 10 years. Keep it no longer than you need: the log records who made each change.', 'honeill-update-log') . '</p></td></tr>';
        echo '<tr><th scope="row"><label for="honeill-ul-rows">' . esc_html__('Keep at most', 'honeill-update-log') . '</label></th><td>';
        echo '<input id="honeill-ul-rows" type="number" min="500" max="100000" step="100" name="max_rows" value="' . esc_attr((string) self::max_rows()) . '" class="small-text"> ' . esc_html__('entries', 'honeill-update-log') . '</td></tr></table>';
    }

    private static function render_alerts(): void
    {
        $n = 'Honeill_UL_Notifications';
        echo '<h2>' . esc_html__('Alerts', 'honeill-update-log') . '</h2>';
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row"><label for="honeill-ul-notify">' . esc_html__('Send an alert for', 'honeill-update-log') . '</label></th><td><select id="honeill-ul-notify" name="notify" aria-describedby="honeill-ul-notify-help">';
        foreach (array('off' => __('Nothing (off)', 'honeill-update-log'), 'failures' => __('Failed updates and installs only', 'honeill-update-log'), 'all' => __('Every change', 'honeill-update-log')) as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($n::mode(), $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select><p class="description" id="honeill-ul-notify-help">' . esc_html__('Changes made together, like a bulk update, arrive as one message.', 'honeill-update-log') . '</p></td></tr>';
        $emails = (string) get_option($n::OPT_EMAILS, '');
        $refused = $n::refused_emails($emails);
        echo '<tr><th scope="row"><label for="honeill-ul-emails">' . esc_html__('Email to', 'honeill-update-log') . '</label></th><td><input id="honeill-ul-emails" name="emails" type="email" multiple class="honeill-ul-field" value="' . esc_attr($emails) . '" placeholder="' . esc_attr((string) get_option('admin_email')) . '" aria-describedby="' . ($refused ? 'honeill-ul-emails-refused ' : '') . 'honeill-ul-emails-help"' . ($refused ? ' aria-invalid="true"' : '') . '>';
        if ($refused) {
            /* translators: %s: what was typed, one or more, with commas between them. */
            echo '<p class="honeill-ul-failed" id="honeill-ul-emails-refused">' . esc_html(sprintf(__('Not an email address, so nothing is sent to it: %s', 'honeill-update-log'), implode(', ', $refused))) . '</p>';
        }
        echo '<p class="description" id="honeill-ul-emails-help">' . esc_html__('Separate addresses with commas. Leave empty to use the site\'s admin email.', 'honeill-update-log') . '</p></td></tr>';
        // Write-only, like a password: the saved address is never sent back to the browser.
        $saved_hook = (string) get_option($n::OPT_WEBHOOK, '');
        $hook_hint = $saved_hook !== '' ? (string) wp_parse_url($saved_hook, PHP_URL_HOST) . '/…' . substr($saved_hook, -4) : 'https://hooks.slack.com/services/…';
        echo '<tr><th scope="row"><label for="honeill-ul-webhook">' . esc_html__('Webhook (optional)', 'honeill-update-log') . '</label></th><td><input id="honeill-ul-webhook" name="webhook" type="url" class="honeill-ul-field" value="" autocomplete="off" placeholder="' . esc_attr($hook_hint) . '" aria-describedby="honeill-ul-webhook-help">';
        echo '<p class="description" id="honeill-ul-webhook-help">' . esc_html($saved_hook !== '' ? __('A webhook is saved. Leave this blank to keep it, or paste a new address to replace it. Keep it private: anyone with it can post to your channel.', 'honeill-update-log') : __('A Slack or Discord incoming webhook, or any https address that accepts JSON. Keep it private: anyone with it can post to your channel.', 'honeill-update-log')) . '</p>';
        if ($saved_hook !== '') {
            echo '<p><label><input type="checkbox" name="webhook_remove" value="1"> ' . esc_html__('Remove the saved webhook', 'honeill-update-log') . '</label></p>';
        }
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Weekly summary', 'honeill-update-log') . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__('Weekly summary', 'honeill-update-log') . '</legend><label><input type="checkbox" name="weekly" value="1"' . checked(get_option($n::OPT_WEEKLY), '1', false) . '> ' . esc_html__('Email a summary every Monday at 8am, site time (skipped when nothing changed)', 'honeill-update-log') . '</label>';
        $next_summary = get_option($n::OPT_WEEKLY) === '1' ? wp_next_scheduled($n::CRON_WEEKLY) : false;
        if ($next_summary) {
            /* translators: %s: date and time. */
            echo '<p class="description">' . esc_html(sprintf(__('Next summary: %s.', 'honeill-update-log'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next_summary))) . '</p>';
        }
        echo '</fieldset></td></tr>';
        echo '</table>';
    }

    public static function save_settings(): void
    {
        if (!self::can_change_settings()) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-update-log'), '', array('response' => 403));
        }
        check_admin_referer('honeill_ul_settings');
        $n = 'Honeill_UL_Notifications';

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
        $days = isset($_POST['retention_days']) ? absint($_POST['retention_days']) : self::RETENTION_DAYS;
        $rows = isset($_POST['max_rows']) ? absint($_POST['max_rows']) : self::MAX_ROWS;
        $mode = isset($_POST['notify']) ? sanitize_key(wp_unslash($_POST['notify'])) : 'off';
        $emails = isset($_POST['emails']) ? sanitize_text_field(wp_unslash($_POST['emails'])) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_webhook() does, and what it refuses is said, not dropped
        $raw = isset($_POST['webhook']) ? trim((string) wp_unslash($_POST['webhook'])) : '';
        $remove = !empty($_POST['webhook_remove']);
        // Blank keeps the saved webhook (it is never shown, so the field is always blank); "Remove" clears it.
        $webhook = $remove ? '' : ($raw === '' ? (string) get_option($n::OPT_WEBHOOK, '') : $n::clean_webhook($raw));
        $weekly = empty($_POST['weekly']) ? '' : '1';
        $test = isset($_POST['test']);
        $network = !empty($_POST['network']);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        update_option(self::OPT_RETENTION, max(30, min(3650, $days)), false);
        update_option(self::OPT_MAX_ROWS, max(500, min(100000, $rows)), false);
        self::prune();

        // A mistyped address stays in the field, with a note beside it; recipients() only ever takes the good ones.
        $refused = $n::refused_emails($emails);
        update_option($n::OPT_MODE, in_array($mode, array('off', 'failures', 'all'), true) ? $mode : 'off', false);
        update_option($n::OPT_EMAILS, $refused ? $emails : implode(', ', $n::parse_emails($emails)), false);
        if ($remove || $raw === '' || $webhook !== '') {
            update_option($n::OPT_WEBHOOK, $webhook, false); // a refused new address keeps the old one
        }
        update_option($n::OPT_WEEKLY, $weekly, false);
        if ($weekly === '') {
            delete_option($n::OPT_WEEKLY_SINCE); // switched on again, the first summary is of a week, not of all the time since
        }
        $n::sync_schedule();

        $notice = $raw !== '' && $webhook === '' ? 'webhook_bad' : ($refused ? 'emails_bad' : 'saved');
        if ($test && $notice === 'saved') {
            if (!$n::recipients() && $n::webhook() === '') {
                $notice = 'test_none';
            } else {
                $user = wp_get_current_user();
                /* translators: %s: name of the person who sent the test. */
                $test_line = sprintf(__('This is a test, sent by %s. Alerts are working.', 'honeill-update-log'), $user->display_name);
                $result = $n::send(__('Test alert from HONeill Update Log', 'honeill-update-log'), array($test_line));
                $notice = $result['failed'] === 0 ? 'test_sent' : ($result['sent'] > 0 ? 'test_partial' : 'test_failed');
            }
        }

        $base = $network ? network_admin_url('settings.php') : admin_url('tools.php');
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'tab' => 'settings', 'honeill_ul_notice' => $notice), $base));
        exit;
    }

    private static function render_diagnostics(): void
    {
        Honeill_UL_Logger::screen(array(
            'action' => 'honeill_ul_diagnostics',
            'about' => __('What HONeill Update Log itself has been doing: problems writing to the log, alerts sent or refused, and clean-ups. The changes to your site are on the Log tab.', 'honeill-update-log'),
            'never' => __('Webhook addresses are never recorded.', 'honeill-update-log'),
            'help' => honeill_ul_help_url('troubleshooting'),
            'manage' => self::can_change_settings(),
        ));
    }

    public static function save_diagnostics(): void
    {
        if (!self::can_change_settings()) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-update-log'), '', array('response' => 403));
        }
        check_admin_referer('honeill_ul_diagnostics');
        $cleared = isset($_POST['clear']);
        $base = empty($_POST['network']) ? admin_url('tools.php') : network_admin_url('settings.php');
        Honeill_UL_Logger::save();
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'tab' => 'diagnostics', 'honeill_ul_notice' => $cleared ? 'diag_clear' : 'diag_saved'), $base));
        exit;
    }

    public static function dashboard_widget(): void
    {
        if (current_user_can('manage_options')) {
            wp_add_dashboard_widget('honeill_ul_recent', __('Recent plugin and theme changes', 'honeill-update-log'), array(__CLASS__, 'render_dashboard_widget'));
        }
    }

    public static function render_dashboard_widget(): void
    {
        $result = self::query(self::clean_filters(array()), 5);
        if (empty($result['rows'])) {
            echo '<p>' . esc_html(self::none(__('No changes logged yet.', 'honeill-update-log'))) . '</p>';
        } else {
            $events = self::events();
            echo '<ul>';
            foreach ($result['rows'] as $row) {
                echo '<li><strong>' . esc_html($events[$row->event] ?? $row->event) . '</strong> ' . esc_html($row->item_name);
                if ($row->version_from !== '' || $row->version_to !== '') {
                    echo ' <span class="honeill-ul-muted">' . esc_html(self::version_label($row->version_from, $row->version_to)) . '</span>';
                }
                if (!$row->success) {
                    echo ' — <span class="honeill-ul-failed">' . esc_html__('failed', 'honeill-update-log') . '</span>';
                }
                /* translators: %s: how long ago, e.g. "3 hours". */
                echo '<br><span class="honeill-ul-muted">' . esc_html(sprintf(__('%s ago', 'honeill-update-log'), human_time_diff(strtotime($row->logged_at . ' UTC')))) . ' · ' . esc_html($row->user_name) . '</span></li>';
            }
            echo '</ul>';
        }
        echo '<p><a href="' . esc_url(admin_url('tools.php?page=' . self::PAGE)) . '">' . esc_html__('View the full log', 'honeill-update-log') . '</a></p>';
    }
}
