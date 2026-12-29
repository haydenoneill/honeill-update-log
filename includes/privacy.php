<?php
/**
 * WordPress's privacy tools: suggested policy text, and export and erasure of the names the log holds.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_UL_Privacy
{
    private static function privacy_policy_content(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $content = '<p class="privacy-policy-tutorial">' . esc_html__('HONeill Update Log keeps an audit log of changes to plugins, themes and WordPress itself. It records the display name and user ID of the logged-in user who made each change. It records nothing about visitors. If you turn on alerts or the weekly summary, those details are also sent to the email addresses and webhook you choose (for example a Slack channel), so mention that service if you use one.', 'honeill-update-log') . '</p>'
            . '<p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'honeill-update-log') . ' </strong>'
            /* translators: %d: number of days entries are kept. */
            . esc_html(sprintf(__('If you have an account on this site and install, update, activate, deactivate or delete a plugin or theme, or update WordPress, we record your name, your user ID, what changed and when, so we can keep the site secure and work out what caused a problem. These records stay on this site and are deleted after %d days. If alerts or the weekly summary are switched on, details of each change (including your name) are also emailed to the addresses the site chooses or posted to its chosen chat channel, where they are kept under those services\' own rules. You can ask for the records on this site to be exported, or for your name to be removed from them.', 'honeill-update-log'), self::retention_days())) . '</p>';
        wp_add_privacy_policy_content(__('HONeill Update Log', 'honeill-update-log'), wp_kses_post($content));
    }

    public static function register_exporter($exporters): array
    {
        $exporters = (array) $exporters; // another plugin's filter can have forgotten to return it
        $exporters['honeill-update-log'] = array(
            'exporter_friendly_name' => __('Plugin and theme change log', 'honeill-update-log'),
            'callback' => array(__CLASS__, 'export_personal_data'),
        );
        return $exporters;
    }

    public static function register_eraser($erasers): array
    {
        $erasers = (array) $erasers; // another plugin's filter can have forgotten to return it
        $erasers['honeill-update-log'] = array(
            'eraser_friendly_name' => __('Plugin and theme change log', 'honeill-update-log'),
            'callback' => array(__CLASS__, 'erase_personal_data'),
        );
        return $erasers;
    }

    /** @return array{data:array,done:bool} */
    public static function export_personal_data(string $email, int $page = 1): array
    {
        global $wpdb;
        $user = get_user_by('email', $email);
        if (!$user) {
            return array('data' => array(), 'done' => true);
        }

        $per_page = 100;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; values prepared
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d", $user->ID, $per_page, ($page - 1) * $per_page));

        $events = self::events();
        $types = self::types();
        $data = array();
        foreach ((array) $rows as $row) {
            $data[] = array(
                'group_id' => 'honeill-update-log',
                'group_label' => __('Plugin and theme change log', 'honeill-update-log'),
                'item_id' => 'honeill-update-log-' . (int) $row->id,
                'data' => array(
                    array('name' => __('When (UTC)', 'honeill-update-log'), 'value' => $row->logged_at),
                    array('name' => __('Event', 'honeill-update-log'), 'value' => $events[$row->event] ?? $row->event),
                    array('name' => __('Type', 'honeill-update-log'), 'value' => $types[$row->item_type] ?? $row->item_type),
                    array('name' => __('Item', 'honeill-update-log'), 'value' => $row->item_name),
                    array('name' => __('Version', 'honeill-update-log'), 'value' => self::version_label($row->version_from, $row->version_to)),
                    array('name' => __('Name recorded', 'honeill-update-log'), 'value' => $row->user_name),
                ),
            );
        }

        return array('data' => $data, 'done' => count((array) $rows) < $per_page);
    }

    /**
     * The audit entries themselves are kept (what changed and when is the site's record, not the
     * person's), but the person is removed from them: their name becomes "Deleted user" and the
     * user ID is cleared.
     *
     * @return array{items_removed:bool,items_retained:bool,messages:array,done:bool}
     */
    public static function erase_personal_data(string $email, int $page = 1): array
    {
        global $wpdb;
        $user = get_user_by('email', $email);
        if (!$user) {
            return array('items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
        $changed = (int) $wpdb->update(self::table(), array('user_id' => 0, 'user_name' => __('Deleted user', 'honeill-update-log')), array('user_id' => $user->ID), array('%d', '%s'), array('%d'));

        $messages = array();
        if ($changed > 0) {
            /* translators: %d: number of log entries. */
            $messages[] = sprintf(_n('Your name was removed from %d entry in the plugin and theme change log. The entry itself is kept as a record of what changed on the site.', 'Your name was removed from %d entries in the plugin and theme change log. The entries themselves are kept as a record of what changed on the site.', $changed, 'honeill-update-log'), $changed);
        }

        return array('items_removed' => $changed > 0, 'items_retained' => $changed > 0, 'messages' => $messages, 'done' => true);
    }
}
