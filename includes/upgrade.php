<?php
/**
 * One-time upgrades, run on the first request after the plugin's files change version.
 *
 * Version 1.7.0 gave every stored name the short honeill_ul_ prefix: options, user meta, scheduled events and
 * tables saved under the earlier honeill_update_log_ names are moved across once per site.
 *
 * Shared across the HONeill plugins: each copy differs only in the prefix and the names in honeill_ul_renamed().
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Old name => new name. A table's new name comes with the option that records it as installed.
 *
 * @return array{options: array<string,string>, site_options?: array<string,string>, user_meta: array<string,string>, cron: array<string,string>, tables: array<string,array{0:string,1:string}>}
 */
function honeill_ul_renamed() {
    return array(
        'options' => array(
            'honeill_update_log_db_version' => 'honeill_ul_db_version',
            'honeill_update_log_retention_days' => 'honeill_ul_retention_days',
            'honeill_update_log_max_rows' => 'honeill_ul_max_rows',
            'honeill_update_log_notify' => 'honeill_ul_notify',
            'honeill_update_log_notify_emails' => 'honeill_ul_notify_emails',
            'honeill_update_log_notify_webhook' => 'honeill_ul_notify_webhook',
            'honeill_update_log_weekly' => 'honeill_ul_weekly',
            'honeill_update_log_log_db' => 'honeill_ul_log_db',
            'honeill_update_log_log_level' => 'honeill_ul_log_level',
            'honeill_update_log_telemetry' => 'honeill_ul_telemetry',
            'honeill_update_log_telemetry_counts' => 'honeill_ul_telemetry_counts',
            'honeill_update_log_telemetry_forget' => 'honeill_ul_telemetry_forget',
            'honeill_update_log_install_id' => 'honeill_ul_install_id',
        ),
        'user_meta' => array(
            'honeill_update_log_telemetry_later' => 'honeill_ul_telemetry_later',
        ),
        'cron' => array(
            'honeill_update_log_prune' => 'honeill_ul_prune',
            'honeill_update_log_send_alert' => 'honeill_ul_send_alert',
            'honeill_update_log_weekly_summary' => 'honeill_ul_weekly_summary',
            'honeill_update_log_telemetry_send' => 'honeill_ul_telemetry_send',
            'honeill_update_log_telemetry_forget' => 'honeill_ul_telemetry_forget',
        ),
        'tables' => array(
            'honeill_update_log_log' => array('honeill_ul_log', 'honeill_ul_log_db'),
        ),
    );
}

function honeill_ul_upgrade() {
    $from = get_option('honeill_ul_version');
    if ($from === HONEILL_UL_VERSION) {
        return;
    }
    if ($from === false) {
        honeill_ul_move_names(honeill_ul_renamed());
    }

    // The day a name from before 1.7.0 was last used is looked at whenever one is, so it has to exist and load with the other options.
    add_option('honeill_ul_old_names_day', '', '', true);

    // The log itself is renamed like everything else. If the database refuses, the table stays where it
    // is and goes on being used under its old name (Honeill_UL::table() checks honeill_ul_old_table).
    if ($from === false) {
        global $wpdb;
        $old = $wpdb->prefix . 'honeill_update_log';
        $new = $wpdb->prefix . 'honeill_ul_entries';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from $wpdb->prefix and fixed strings
        $has = static function ($table) use ($wpdb) {
            return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))); // not compared: a Windows server answers in lower case
        };
        if ($has($old) && !$has($new)) {
            $shown = $wpdb->suppress_errors();
            $wpdb->query("ALTER TABLE `{$old}` RENAME TO `{$new}`");
            $wpdb->suppress_errors($shown);
            if ($has($old)) {
                update_option('honeill_ul_old_table', '1', true);
            }
        }
        // phpcs:enable
        delete_option('honeill_update_log_versions'); // the pre-1.1.1 snapshot, no longer used
    }

    // Which list of feature counts the site agreed to (includes/telemetry.php). A plugin asks before noting a
    // count on a visitor request, so it has to exist and load with the other options. A yes from before the
    // lists were numbered covers the first.
    add_option('honeill_ul_telemetry_counts_list', get_option('honeill_ul_telemetry_counts') === 'yes' ? 1 : 0, '', true);

    // The log level is read on every log call, so it has to exist and load with the other options.
    $level = get_option('honeill_ul_log_level', array('level' => 2));
    delete_option('honeill_ul_log_level');
    add_option('honeill_ul_log_level', $level, '', true);

    update_option('honeill_ul_version', HONEILL_UL_VERSION, true);
}

/**
 * Moves everything saved under an old name to its new one. Every step looks before it acts, so a
 * second run, or two requests arriving together, changes nothing.
 *
 * @param array<string,array<string,mixed>> $names As honeill_ul_renamed() returns them.
 */
function honeill_ul_move_names(array $names) {
    global $wpdb;

    $missing = new stdClass();
    $autoloaded = wp_load_alloptions();
    foreach ($names['options'] as $old => $new) {
        $value = get_option($old, $missing);
        if ($value === $missing) {
            continue;
        }
        add_option($new, $value, '', isset($autoloaded[$old])); // never over a value already saved under the new name
        delete_option($old);
    }

    // Settings a network-activated plugin shares across the whole network.
    if (is_multisite() && !empty($names['site_options'])) {
        foreach ($names['site_options'] as $old => $new) {
            $value = get_site_option($old, $missing);
            if ($value === $missing) {
                continue;
            }
            add_site_option($new, $value);
            delete_site_option($old);
        }
    }

    foreach ($names['user_meta'] as $old => $new) {
        // Straight in the table: this runs while plugins are still loading, and WordPress's user functions need
        // get_user_by(), which it only loads after them. Calling one here stops the whole site.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once per site
        $wpdb->update($wpdb->usermeta, array('meta_key' => $new), array('meta_key' => $old));
    }

    // Events keep their time, schedule and arguments.
    foreach ((array) _get_cron_array() as $time => $hooks) {
        foreach (array_intersect_key((array) $hooks, $names['cron']) as $old => $events) {
            foreach ((array) $events as $event) {
                $args = isset($event['args']) ? (array) $event['args'] : array();
                wp_unschedule_event((int) $time, $old, $args);
                if (wp_next_scheduled($names['cron'][$old], $args)) {
                    continue;
                }
                if (empty($event['schedule'])) {
                    wp_schedule_single_event((int) $time, $names['cron'][$old], $args);
                } else {
                    wp_schedule_event((int) $time, $event['schedule'], $names['cron'][$old], $args);
                }
            }
        }
    }

    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from $wpdb->prefix and fixed strings
    $exists = static function ($table) use ($wpdb) {
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))); // not compared: a Windows server answers in lower case
    };
    foreach ($names['tables'] as $old => $to) {
        list($new, $installed) = $to;
        $old = $wpdb->prefix . $old;
        $new = $wpdb->prefix . $new;
        if ($exists($old) && !$exists($new)) {
            $shown = $wpdb->suppress_errors();
            $wpdb->query("ALTER TABLE `{$old}` RENAME TO `{$new}`");
            $wpdb->suppress_errors($shown);
        }
        if (!$exists($new)) {
            delete_option($installed); // not moved (or never made): the installer makes it on the next admin page
        }
    }
    // phpcs:enable
}
