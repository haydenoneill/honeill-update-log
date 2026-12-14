<?php
/**
 * Runs when the plugin is deleted. Drops the log and diagnostics tables and removes options and schedules — on every site of a multisite network.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function honeill_update_log_uninstall_site()
{
    global $wpdb;
    $table = $wpdb->prefix . 'honeill_update_log';

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping this plugin's own table on uninstall
    $wpdb->query("DROP TABLE IF EXISTS {$table}");

    // If this site opted in to usage statistics, ask for its data to be erased.
    $install_id = (string) get_option('honeill_update_log_install_id', '');
    if ($install_id !== '' && get_option('honeill_update_log_telemetry') === 'yes') {
        wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
            'timeout' => 5,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array('install_id' => $install_id, 'plugin' => 'honeill-update-log')),
        ));
    }
    // An erase request that hadn't been confirmed yet is sent once more.
    $honeill_pending = get_option('honeill_update_log_telemetry_forget', array());
    if (is_array($honeill_pending) && !empty($honeill_pending['id']) && $honeill_pending['id'] !== $install_id) {
        wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
            'timeout' => 5,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array('install_id' => (string) $honeill_pending['id'], 'plugin' => 'honeill-update-log')),
        ));
    }
    delete_option('honeill_update_log_telemetry_forget');
    wp_clear_scheduled_hook('honeill_update_log_telemetry_forget');

    delete_option('honeill_update_log_db_version');
    delete_option('honeill_update_log_versions');
    delete_option('honeill_update_log_telemetry');
    delete_option('honeill_update_log_install_id');
    delete_option('honeill_update_log_retention_days');
    delete_option('honeill_update_log_max_rows');
    foreach (array('notify', 'notify_emails', 'notify_webhook', 'weekly', 'log_level', 'log_db') as $honeill_update_log_option) {
        delete_option('honeill_update_log_' . $honeill_update_log_option);
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping this plugin's own diagnostics table on uninstall
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}honeill_update_log_log");
    delete_metadata('user', 0, 'honeill_update_log_telemetry_later', '', true);
    delete_option('honeill_update_log_telemetry_counts');
    // The shared "don't ask" choice belongs to every Honeill plugin: only the last one removes it.
    if (count((array) glob(WP_PLUGIN_DIR . '/honeill-*', GLOB_ONLYDIR)) <= 1) {
        delete_option('honeill_plugins_telemetry_declined');
        delete_metadata('user', 0, 'honeill_plugins_telemetry_later', '', true);
    }
    wp_clear_scheduled_hook('honeill_update_log_prune');
    wp_clear_scheduled_hook('honeill_update_log_telemetry_send');
    wp_clear_scheduled_hook('honeill_update_log_weekly_summary');
    wp_unschedule_hook('honeill_update_log_send_alert');
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $honeill_update_log_site_id) {
        switch_to_blog((int) $honeill_update_log_site_id);
        honeill_update_log_uninstall_site();
        restore_current_blog();
    }
} else {
    honeill_update_log_uninstall_site();
}
