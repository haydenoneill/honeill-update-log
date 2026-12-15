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

function honeill_ul_uninstall_site() {
    global $wpdb;

    foreach (array('honeill_ul', 'honeill_update_log') as $prefix) {
        // If this site opted in to usage statistics, ask for its data to be erased.
        $install_id = (string) get_option($prefix . '_install_id', '');
        $pending = get_option($prefix . '_telemetry_forget', array());
        $erase = array();
        if ($install_id !== '' && get_option($prefix . '_telemetry') === 'yes') {
            $erase[] = $install_id;
        }
        // An erase request that hadn't been confirmed yet is sent once more.
        if (is_array($pending) && !empty($pending['id']) && $pending['id'] !== $install_id) {
            $erase[] = (string) $pending['id'];
        }
        foreach ($erase as $id) {
            wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
                'timeout' => 5,
                'headers' => array('Content-Type' => 'application/json'),
                'body' => wp_json_encode(array('install_id' => $id, 'plugin' => 'honeill-update-log')),
            ));
        }

        foreach (array('version', 'db_version', 'versions', 'old_table', 'retention_days', 'max_rows', 'notify', 'notify_emails', 'notify_webhook', 'weekly', 'log_db', 'log_level', 'telemetry', 'telemetry_counts', 'telemetry_counts_list', 'telemetry_counts_asked', 'telemetry_forget', 'install_id', 'old_names_day') as $option) {
            delete_option($prefix . '_' . $option);
        }
        foreach (array('prune', 'send_alert', 'weekly_summary', 'telemetry_send', 'telemetry_forget') as $hook) {
            wp_unschedule_hook($prefix . '_' . $hook);
        }
        delete_metadata('user', 0, $prefix . '_telemetry_later', '', true);
    }

    // The log (under its current and earlier names) and the diagnostics.
    foreach (array('honeill_ul_entries', 'honeill_update_log', 'honeill_ul_log', 'honeill_update_log_log') as $table) {
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $table); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- dropping the plugin's own tables on uninstall
    }

    // The shared "don't ask" choice belongs to every Honeill plugin: only the last one removes it.
    if (count((array) glob(WP_PLUGIN_DIR . '/honeill-*', GLOB_ONLYDIR)) <= 1) {
        delete_option('honeill_plugins_telemetry_declined');
        delete_metadata('user', 0, 'honeill_plugins_telemetry_later', '', true);
    }
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $honeill_ul_site_id) {
        switch_to_blog((int) $honeill_ul_site_id);
        honeill_ul_uninstall_site();
        restore_current_blog();
    }
} else {
    honeill_ul_uninstall_site();
}
