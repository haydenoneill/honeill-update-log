<?php
/**
 * Runs when the plugin is deleted. Drops the log and diagnostics tables and removes options and
 * schedules, on every site of a multisite network.
 *
 * Names from before 1.7.0 (honeill_update_log_…) are removed too, in case the plugin is deleted
 * before its one-time upgrade has run on a site, or the database refused to rename the log's table.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/uninstall.php'; // the diagnostics, the usage statistics and each site of a network

honeill_ul_uninstall(array('honeill_ul', 'honeill_update_log'), static function () {
    global $wpdb;

    foreach (array('honeill_ul', 'honeill_update_log') as $prefix) {
        foreach (array('version', 'db_version', 'versions', 'old_table', 'retention_days', 'max_rows', 'notify', 'notify_emails', 'notify_webhook', 'weekly', 'weekly_since', 'old_names_day') as $option) {
            delete_option($prefix . '_' . $option);
        }
        foreach (array('prune', 'send_alert', 'weekly_summary') as $hook) {
            wp_unschedule_hook($prefix . '_' . $hook);
        }
    }
    // The log, under its current and earlier names.
    foreach (array('honeill_ul_entries', 'honeill_update_log') as $table) {
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $table); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- dropping the plugin's own tables on uninstall
    }
});

// WP-CLI can deactivate, uninstall and delete a plugin in one request, with this plugin's code still loaded. Logging its own deletion would make its table again.
$GLOBALS['honeill_ul_uninstalled'] = true;
