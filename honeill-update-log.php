<?php
/**
 * Plugin Name: Honeill Update Log
 * Description: Know exactly what changed and when. Logs every plugin and theme install, update, activation, deactivation and deletion, and WordPress core updates — with who did it, the from/to version, and whether it worked — all viewable, filterable and exportable under Tools.
 * Version: 1.7.0
 * Author: Hayden O'Neill
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: honeill-update-log
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * Honeill Update Log is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License, version 2 or (at your option) any later version.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_Update_Log
{
    const VERSION        = '1.7.0';
    const TABLE          = 'honeill_update_log';
    const OPT_DB_VERSION = 'honeill_update_log_db_version';
    const OPT_SNAPSHOT   = 'honeill_update_log_versions';
    const OPT_RETENTION  = 'honeill_update_log_retention_days';
    const OPT_MAX_ROWS   = 'honeill_update_log_max_rows';
    const CRON_PRUNE     = 'honeill_update_log_prune';
    const DB_VERSION     = '3';
    const RETENTION_DAYS = 365;
    const MAX_ROWS       = 5000;
    const PER_PAGE       = 50;
    const PAGE           = 'honeill-update-log';

    /** @var array<string,string> "type:item" => version captured just before an update */
    private static $pre = array();

    /** @var array<string,bool> "type:item" => whether its package installed without error */
    private static $results = array();

    /** @var array<string,array<string,string>> "type:folder" => (item => version) present before an install/upload overwrote it */
    private static $pre_install = array();

    /** @var array<string,array<string,string>> "type:item" => name/version captured just before deletion */
    private static $pre_delete = array();

    /** @var string WordPress version when this request started (the "from" of a core update). */
    private static $core_from = '';

    public static function boot(): void
    {
        self::$core_from = (string) get_bloginfo('version');

        add_filter('upgrader_pre_install', array(__CLASS__, 'capture_pre'), 10, 2);
        add_filter('upgrader_source_selection', array(__CLASS__, 'capture_pre_install'), 10, 4);
        add_filter('upgrader_install_package_result', array(__CLASS__, 'capture_result'), 10, 2);
        add_action('upgrader_process_complete', array(__CLASS__, 'on_upgrade'), 10, 2);
        add_action('activated_plugin', array(__CLASS__, 'on_activate'), 10, 2);
        add_action('deactivated_plugin', array(__CLASS__, 'on_deactivate'), 10, 2);
        add_action('delete_plugin', array(__CLASS__, 'capture_pre_delete'));
        add_action('deleted_plugin', array(__CLASS__, 'on_delete'), 10, 2);
        add_action('switch_theme', array(__CLASS__, 'on_switch_theme'), 10, 3);
        add_action('delete_theme', array(__CLASS__, 'capture_pre_delete_theme'));
        add_action('deleted_theme', array(__CLASS__, 'on_delete_theme'), 10, 2);
        add_action('_core_updated_successfully', array(__CLASS__, 'on_core_updated'));
        add_action('automatic_updates_complete', array(__CLASS__, 'on_automatic_updates'));

        add_action('admin_init', array(__CLASS__, 'admin_init'));
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('network_admin_menu', array(__CLASS__, 'network_menu'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        add_action('wp_dashboard_setup', array(__CLASS__, 'dashboard_widget'));
        add_action('admin_post_honeill_update_log_export', array(__CLASS__, 'export'));
        add_action('admin_post_honeill_update_log_clear', array(__CLASS__, 'clear'));
        add_action('admin_post_honeill_update_log_settings', array(__CLASS__, 'save_settings'));
        add_action(self::CRON_PRUNE, array(__CLASS__, 'prune'));
        add_action(self::CRON_PRUNE, array('Honeill_Update_Log_Logger', 'prune'));
        add_action('admin_post_honeill_update_log_notifications', array(__CLASS__, 'save_notifications'));
        add_action('admin_post_honeill_update_log_diagnostics', array(__CLASS__, 'save_diagnostics'));
        add_filter('site_status_tests', array(__CLASS__, 'site_health_tests'));

        add_filter('wp_privacy_personal_data_exporters', array(__CLASS__, 'register_exporter'));
        add_filter('wp_privacy_personal_data_erasers', array(__CLASS__, 'register_eraser'));

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('honeill-update-log', 'Honeill_Update_Log_CLI');
        }
    }

    /* -----------------------------------------------------------------------
     * Activation / housekeeping
     * --------------------------------------------------------------------- */

    public static function activate(): void
    {
        Honeill_Update_Log_Logger::maybe_install();
        self::create_table();
        if (!wp_next_scheduled(self::CRON_PRUNE)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', self::CRON_PRUNE);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_PRUNE);
        wp_clear_scheduled_hook(Honeill_Update_Log_Notifications::CRON_WEEKLY);
    }

    public static function admin_init(): void
    {
        // Self-heal if the table is missing or older (e.g. plugin updated without re-activation).
        if (get_option(self::OPT_DB_VERSION) !== self::DB_VERSION) {
            self::create_table();
            // The pre-1.1.1 per-request plugin snapshot is no longer used.
            delete_option(self::OPT_SNAPSHOT);
        }
        if (!wp_next_scheduled(self::CRON_PRUNE)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', self::CRON_PRUNE);
        }
        self::privacy_policy_content();
    }

    /**
     * The feature counts sent with usage statistics, only when the site agreed to share them. Counts
     * and settings only: never what changed, who changed it or the webhook address.
     *
     * @param array<string,mixed> $metrics
     * @return array<string,mixed>
     */
    public static function telemetry_metrics($metrics): array
    {
        global $wpdb;
        $table = self::table();
        $since = gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- weekly count from the plugin's own table
        $row = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS total, SUM(success = 0) AS failed FROM {$table} WHERE logged_at >= %s", $since));
        $mode = (string) get_option(Honeill_Update_Log_Notifications::OPT_MODE, 'off');

        return array_merge((array) $metrics, array(
            'entries_7d' => $row ? (int) $row->total : 0,
            'failures_7d' => $row ? (int) $row->failed : 0,
            'alerts' => in_array($mode, array('off', 'failures', 'all'), true) ? $mode : 'off',
            'webhook' => (string) get_option(Honeill_Update_Log_Notifications::OPT_WEBHOOK, '') !== '',
            'weekly_summary' => get_option(Honeill_Update_Log_Notifications::OPT_WEEKLY) === '1',
            'retention_days' => self::retention_days(),
        ));
    }

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    private static function create_table(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table   = self::table();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            logged_at datetime NOT NULL,
            event varchar(20) NOT NULL,
            item_type varchar(20) NOT NULL DEFAULT 'plugin',
            item_name varchar(191) NOT NULL DEFAULT '',
            item_slug varchar(191) NOT NULL DEFAULT '',
            version_from varchar(32) NOT NULL DEFAULT '',
            version_to varchar(32) NOT NULL DEFAULT '',
            success tinyint(1) NOT NULL DEFAULT 1,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            user_name varchar(191) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY logged_at (logged_at),
            KEY event (event),
            KEY item_type (item_type),
            KEY user_id (user_id)
        ) {$charset};";

        dbDelta($sql);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checking this plugin's own table exists
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            Honeill_Update_Log_Logger::error('table_missing', __('The log table couldn\'t be created, so changes aren\'t being recorded. Your database user may not be allowed to add tables; ask your host.', 'honeill-update-log'), array('db_error' => $wpdb->last_error));
            return; // try again on the next admin page load
        }
        update_option(self::OPT_DB_VERSION, self::DB_VERSION, false);
    }

    private static function retention_days(): int
    {
        return max(30, min(3650, (int) get_option(self::OPT_RETENTION, self::RETENTION_DAYS)));
    }

    private static function max_rows(): int
    {
        return max(500, min(100000, (int) get_option(self::OPT_MAX_ROWS, self::MAX_ROWS)));
    }

    /* -----------------------------------------------------------------------
     * Plugin and theme metadata helpers
     * --------------------------------------------------------------------- */

    /** @return array|null header data for one plugin file, or null if it's gone */
    private static function plugin_data(string $file): ?array
    {
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $path = WP_PLUGIN_DIR . '/' . $file;
        if (!is_readable($path)) {
            return null;
        }
        $data = get_plugin_data($path, false, false);
        return !empty($data['Name']) ? $data : null;
    }

    /** @return array{Name:string,Version:string}|null for one theme stylesheet (folder), or null if it's gone */
    private static function theme_data(string $stylesheet): ?array
    {
        if ($stylesheet === '') {
            return null;
        }
        $theme = wp_get_theme($stylesheet);
        if (!$theme->exists()) {
            return null;
        }
        return array('Name' => (string) $theme->get('Name'), 'Version' => (string) $theme->get('Version'));
    }

    /** @return array|null header data for a plugin file or theme stylesheet */
    private static function item_data(string $type, string $item): ?array
    {
        return $type === 'theme' ? self::theme_data($item) : self::plugin_data($item);
    }

    /** Plugin files or theme stylesheets referenced by an upgrader $hook_extra (bulk or single). */
    public static function extract_items(array $hook_extra, string $type): array
    {
        $plural = $type . 's';
        if (!empty($hook_extra[$plural]) && is_array($hook_extra[$plural])) {
            return array_values(array_map('strval', $hook_extra[$plural]));
        }
        if (!empty($hook_extra[$type])) {
            return array((string) $hook_extra[$type]);
        }
        return array();
    }

    /** Which kind of item an upgrader $hook_extra is about: 'plugin', 'theme', or '' for anything else. */
    public static function hook_type(array $hook_extra): string
    {
        $type = (string) ($hook_extra['type'] ?? '');
        if ($type === 'plugin' || $type === 'theme') {
            return $type;
        }
        // Bulk updates pass only the item, not the type.
        if (isset($hook_extra['plugin'])) {
            return 'plugin';
        }
        if (isset($hook_extra['theme'])) {
            return 'theme';
        }
        return '';
    }

    /* -----------------------------------------------------------------------
     * Event capture
     * --------------------------------------------------------------------- */

    /** Filter: record each item's version BEFORE it is overwritten by an update. Must return $response. */
    public static function capture_pre($response, $hook_extra)
    {
        if (is_array($hook_extra)) {
            $type = self::hook_type($hook_extra);
            if ($type !== '') {
                foreach (self::extract_items($hook_extra, $type) as $item) {
                    $data = self::item_data($type, $item);
                    if ($data) {
                        self::$pre[$type . ':' . $item] = isset($data['Version']) ? (string) $data['Version'] : '';
                    }
                }
            }
        }
        return $response;
    }

    /**
     * Filter: before an install (or an uploaded ZIP replacing an existing plugin or theme) is copied
     * into place, note whatever already lives in the destination folder, so a replacement is logged
     * as an update with the version it came from. Must return $source.
     */
    public static function capture_pre_install($source, $remote_source = '', $upgrader = null, $hook_extra = array())
    {
        if (!is_array($hook_extra) || ($hook_extra['action'] ?? '') !== 'install' || !is_string($source)) {
            return $source;
        }
        $type   = (string) ($hook_extra['type'] ?? '');
        $folder = basename(untrailingslashit($source));
        if ($folder === '' || $folder === '.') {
            return $source;
        }

        if ($type === 'plugin' && is_dir(WP_PLUGIN_DIR . '/' . $folder)) {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $existing = array();
            foreach (get_plugins('/' . $folder) as $file => $data) {
                $existing[$folder . '/' . $file] = isset($data['Version']) ? (string) $data['Version'] : '';
            }
            self::$pre_install['plugin:' . $folder] = $existing;
        } elseif ($type === 'theme') {
            $data = self::theme_data($folder);
            if ($data) {
                self::$pre_install['theme:' . $folder] = array($folder => $data['Version']);
            }
        }
        return $source;
    }

    /** Filter: remember whether each package installed cleanly (per item, so bulk updates are accurate). */
    public static function capture_result($result, $hook_extra)
    {
        if (is_array($hook_extra)) {
            foreach (array('plugin', 'theme') as $type) {
                if (!empty($hook_extra[$type])) {
                    self::$results[$type . ':' . (string) $hook_extra[$type]] = !is_wp_error($result);
                }
            }
        }
        return $result;
    }

    public static function on_upgrade($upgrader, $hook_extra): void
    {
        if (!is_array($hook_extra)) {
            return;
        }
        $type = (string) ($hook_extra['type'] ?? '');
        if ($type !== 'plugin' && $type !== 'theme') {
            return; // core is logged by on_core_updated(); translations aren't logged
        }

        if (($hook_extra['action'] ?? '') === 'install') {
            self::on_install($upgrader, $type);
            return;
        }

        $items  = self::extract_items($hook_extra, $type);
        $result = isset($upgrader->result) ? $upgrader->result : null;

        foreach ($items as $item) {
            $key  = $type . ':' . $item;
            $data = self::item_data($type, $item);
            $to   = $data && isset($data['Version']) ? (string) $data['Version'] : '';
            $name = $data && !empty($data['Name']) ? (string) $data['Name'] : self::display_name($item);
            $from = self::$pre[$key] ?? '';

            if (isset(self::$results[$key])) {
                $ok = self::$results[$key] && $to !== '';
            } elseif (isset(self::$pre[$key])) {
                // No per-item result reported: a readable version means the files landed.
                $ok = ($to !== '') && !(is_wp_error($result) && count($items) === 1);
            } else {
                // The package never reached the install step (download or unpack failed).
                $ok = false;
            }

            // A failed update leaves (or restores) the old files: log the version still installed as
            // "from", and no "to".
            self::insert('update', $type, $name, $item, $ok ? $from : ($from !== '' ? $from : $to), $ok ? $to : '', $ok);
        }
    }

    /** An install, or an uploaded ZIP that replaced an existing plugin or theme (logged as an update). */
    private static function on_install($upgrader, string $type): void
    {
        $item = '';
        if ($type === 'plugin' && is_object($upgrader) && method_exists($upgrader, 'plugin_info')) {
            $item = (string) $upgrader->plugin_info();
        } elseif ($type === 'theme' && is_object($upgrader) && method_exists($upgrader, 'theme_info')) {
            $theme = $upgrader->theme_info();
            $item  = $theme instanceof WP_Theme ? (string) $theme->get_stylesheet() : '';
        }

        $skin_result = (is_object($upgrader) && isset($upgrader->skin->result)) ? $upgrader->skin->result : null;
        $failed      = is_wp_error($skin_result) || $item === '';

        if ($item === '') {
            // Uploading a zip of something already installed: WordPress stops to ask "Replace current
            // with uploaded?". That isn't a failure; the replacement, if confirmed, is logged as an update.
            if (is_wp_error($skin_result) && $skin_result->get_error_code() === 'folder_exists') {
                return;
            }
            // Nothing landed. Name the package if WordPress read its header before failing.
            $field = $type === 'theme' ? 'new_theme_data' : 'new_plugin_data';
            $new   = (is_object($upgrader) && !empty($upgrader->$field) && is_array($upgrader->$field)) ? $upgrader->$field : array();
            if (!empty($new['Name'])) {
                self::insert('install', $type, (string) $new['Name'], '', '', '', false);
            }
            return;
        }

        $folder   = $type === 'theme' ? $item : (strpos($item, '/') !== false ? strstr($item, '/', true) : '');
        $existing = ($folder !== '' && isset(self::$pre_install[$type . ':' . $folder])) ? self::$pre_install[$type . ':' . $folder] : array();
        $data     = self::item_data($type, $item);
        $name     = $data && !empty($data['Name']) ? (string) $data['Name'] : self::display_name($item);
        $to       = $data && isset($data['Version']) ? (string) $data['Version'] : '';
        $ok       = !$failed && $to !== '';

        if (array_key_exists($item, $existing)) {
            self::insert('update', $type, $name, $item, $existing[$item], $ok ? $to : '', $ok);
        } else {
            self::insert('install', $type, $name, $item, '', $to, $ok);
        }
    }

    public static function on_activate($plugin, $network_wide = false): void
    {
        $data = self::plugin_data((string) $plugin);
        self::insert('activate', 'plugin', $data['Name'] ?? self::display_name($plugin), (string) $plugin, '', $data['Version'] ?? '', true);
    }

    public static function on_deactivate($plugin, $network_wide = false): void
    {
        $data = self::plugin_data((string) $plugin);
        self::insert('deactivate', 'plugin', $data['Name'] ?? self::display_name($plugin), (string) $plugin, '', $data['Version'] ?? '', true);
    }

    /** Action: read name/version while the files still exist — they are gone by the time "deleted_plugin" fires. */
    public static function capture_pre_delete($plugin_file): void
    {
        $data = self::plugin_data((string) $plugin_file);
        if ($data) {
            self::$pre_delete['plugin:' . (string) $plugin_file] = array(
                'name'    => (string) $data['Name'],
                'version' => isset($data['Version']) ? (string) $data['Version'] : '',
            );
        }
    }

    public static function on_delete($plugin_file, $deleted = true): void
    {
        $plugin_file = (string) $plugin_file;
        $snap        = self::$pre_delete['plugin:' . $plugin_file] ?? array();
        self::insert('delete', 'plugin', $snap['name'] ?? self::display_name($plugin_file), $plugin_file, '', $snap['version'] ?? '', (bool) $deleted);
    }

    /** A theme switch is logged as the old theme deactivated and the new one activated. */
    public static function on_switch_theme($new_name, $new_theme = null, $old_theme = null): void
    {
        if ($old_theme instanceof WP_Theme && $old_theme->exists()) {
            self::insert('deactivate', 'theme', (string) $old_theme->get('Name'), (string) $old_theme->get_stylesheet(), '', (string) $old_theme->get('Version'), true);
        }
        if ($new_theme instanceof WP_Theme) {
            self::insert('activate', 'theme', (string) $new_theme->get('Name'), (string) $new_theme->get_stylesheet(), '', (string) $new_theme->get('Version'), true);
        }
    }

    public static function capture_pre_delete_theme($stylesheet): void
    {
        $data = self::theme_data((string) $stylesheet);
        if ($data) {
            self::$pre_delete['theme:' . (string) $stylesheet] = array('name' => $data['Name'], 'version' => $data['Version']);
        }
    }

    public static function on_delete_theme($stylesheet, $deleted = true): void
    {
        $stylesheet = (string) $stylesheet;
        $snap       = self::$pre_delete['theme:' . $stylesheet] ?? array();
        self::insert('delete', 'theme', $snap['name'] ?? $stylesheet, $stylesheet, '', $snap['version'] ?? '', (bool) $deleted);
    }

    /** Core updates, manual or automatic. WordPress passes the new version. */
    public static function on_core_updated($new_version): void
    {
        self::insert('update', 'core', 'WordPress', 'wordpress', self::$core_from, (string) $new_version, true);
        self::$core_from = (string) $new_version;
    }

    /** Failed automatic core updates (successful ones are logged by on_core_updated()). */
    public static function on_automatic_updates($results): void
    {
        if (empty($results['core']) || !is_array($results['core'])) {
            return;
        }
        foreach ($results['core'] as $update) {
            if (is_object($update) && isset($update->result) && is_wp_error($update->result)) {
                $to = isset($update->item->current) ? (string) $update->item->current : '';
                self::insert('update', 'core', 'WordPress', 'wordpress', self::$core_from, $to, false);
            }
        }
    }

    private static function display_name($file): string
    {
        // Fall back to the folder/file name when no header is available.
        $file  = (string) $file;
        $parts = explode('/', $file);
        return $parts[0] !== '' ? $parts[0] : $file;
    }

    private static function insert(string $event, string $type, string $name, string $slug, string $from, string $to, bool $success): void
    {
        global $wpdb;

        $uid = get_current_user_id();
        if ($uid) {
            $user      = wp_get_current_user();
            $user_name = $user->display_name ? $user->display_name : $user->user_login;
        } else {
            $user_name = __('Auto-update / system', 'honeill-update-log');
        }

        // Values longer than their column make $wpdb->insert() refuse the whole row, which would let
        // an item with an over-long name or version slip past the log. Trim to fit instead.
        $entry = array(
            'logged_at'    => current_time('mysql', true), // GMT
            'event'        => $event,
            'item_type'    => $type,
            'item_name'    => self::fit($name !== '' ? $name : $slug, 191),
            'item_slug'    => self::fit($slug, 191),
            'version_from' => self::fit($from, 32),
            'version_to'   => self::fit($to, 32),
            'success'      => $success ? 1 : 0,
            'user_id'      => $uid,
            'user_name'    => self::fit((string) $user_name, 191),
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- writing to this plugin's own audit table; not cacheable
        $ok = $wpdb->insert(self::table(), $entry, array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s'));

        if ($ok === false) {
            Honeill_Update_Log_Logger::error('insert_failed', __('A change couldn\'t be written to the log.', 'honeill-update-log'), array('event' => $event, 'item' => $entry['item_name'], 'db_error' => $wpdb->last_error));
            return;
        }
        $entry['id'] = (int) $wpdb->insert_id;
        Honeill_Update_Log_Logger::debug('logged', 'Change recorded.', array('event' => $event, 'type' => $type, 'item' => $entry['item_name'], 'success' => $success));

        /**
         * Fires after a change is recorded: one array with the columns of the new log row.
         * Alerts use this; integrations can too.
         */
        do_action('honeill_update_log_logged', $entry);
    }

    public static function fit(string $value, int $length): string
    {
        $value = wp_check_invalid_utf8($value, true);
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }

    /* -----------------------------------------------------------------------
     * Querying (shared by the screen, the export, the widget and WP-CLI)
     * --------------------------------------------------------------------- */

    /** @return array<string,string> */
    public static function events(): array
    {
        return array(
            'install'    => __('Installed', 'honeill-update-log'),
            'update'     => __('Updated', 'honeill-update-log'),
            'activate'   => __('Activated', 'honeill-update-log'),
            'deactivate' => __('Deactivated', 'honeill-update-log'),
            'delete'     => __('Deleted', 'honeill-update-log'),
            'cleared'    => __('Log cleared', 'honeill-update-log'),
        );
    }

    /** @return array<string,string> */
    public static function types(): array
    {
        return array(
            'plugin' => __('Plugin', 'honeill-update-log'),
            'theme'  => __('Theme', 'honeill-update-log'),
            'core'   => __('WordPress', 'honeill-update-log'),
        );
    }

    /**
     * Clean a set of filters (from the request or WP-CLI). Unknown values are dropped.
     *
     * @param array<string,mixed> $raw
     * @return array{event:string,type:string,user:int,from:string,to:string,search:string}
     */
    public static function clean_filters(array $raw): array
    {
        $date = static function ($value): string {
            $value = is_string($value) ? trim($value) : '';
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
        };
        $event = is_string($raw['event'] ?? null) ? sanitize_key($raw['event']) : '';
        $type  = is_string($raw['type'] ?? null) ? sanitize_key($raw['type']) : '';

        return array(
            'event'  => array_key_exists($event, self::events()) ? $event : '',
            'type'   => array_key_exists($type, self::types()) ? $type : '',
            'user'   => isset($raw['user']) ? absint($raw['user']) : 0,
            'from'   => $date($raw['from'] ?? ''),
            'to'     => $date($raw['to'] ?? ''),
            'search' => is_string($raw['search'] ?? null) ? mb_substr(sanitize_text_field($raw['search']), 0, 100) : '',
        );
    }

    /**
     * The WHERE clause and its values for a set of clean filters. Dates are the site's local
     * dates, converted to the UTC the log is stored in.
     *
     * @param array{event:string,type:string,user:int,from:string,to:string,search:string} $filters
     * @return array{0:string,1:array<int,string|int>}
     */
    public static function build_where(array $filters, string $like_search = ''): array
    {
        $where  = array('1=1');
        $values = array();

        if ($filters['event'] !== '') {
            $where[]  = 'event = %s';
            $values[] = $filters['event'];
        }
        if ($filters['type'] !== '') {
            $where[]  = 'item_type = %s';
            $values[] = $filters['type'];
        }
        if ($filters['user'] > 0) {
            $where[]  = 'user_id = %d';
            $values[] = $filters['user'];
        }
        if ($filters['from'] !== '') {
            $where[]  = 'logged_at >= %s';
            $values[] = get_gmt_from_date($filters['from'] . ' 00:00:00');
        }
        if ($filters['to'] !== '') {
            $where[]  = 'logged_at <= %s';
            $values[] = get_gmt_from_date($filters['to'] . ' 23:59:59');
        }
        if (!empty($filters['since'])) {
            $where[]  = 'logged_at >= %s';
            $values[] = (string) $filters['since'];
        }
        if ($filters['search'] !== '' && $like_search !== '') {
            $where[]  = '(item_name LIKE %s OR item_slug LIKE %s)';
            $values[] = $like_search;
            $values[] = $like_search;
        }

        return array(implode(' AND ', $where), $values);
    }

    /**
     * @param array{event:string,type:string,user:int,from:string,to:string,search:string} $filters
     * @return array{total:int,rows:array<int,object>}
     */
    public static function query(array $filters, int $limit, int $offset = 0): array
    {
        global $wpdb;
        $table = self::table();
        $like  = $filters['search'] !== '' ? '%' . $wpdb->esc_like($filters['search']) . '%' : '';
        list($where, $values) = self::build_where($filters, $like);

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table; $where is built from fixed fragments by build_where() and every value is a placeholder, passed as one array (which the placeholder counter can't follow).
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
        $total     = (int) $wpdb->get_var($values ? $wpdb->prepare($count_sql, $values) : $count_sql);
        $rows      = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge($values, array($limit, $offset))));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return array('total' => $total, 'rows' => is_array($rows) ? $rows : array());
    }

    /** "1.2.0 → 1.3.0", "1.3.0" or "—". */
    public static function version_label(string $from, string $to): string
    {
        if ($from !== '' && $to !== '') {
            return $from . ' → ' . $to;
        }
        if ($to !== '') {
            return $to;
        }
        return $from !== '' ? $from : '—';
    }

    /* -----------------------------------------------------------------------
     * Maintenance
     * --------------------------------------------------------------------- */

    public static function prune(): void
    {
        global $wpdb;
        $table = self::table();

        $cutoff = gmdate('Y-m-d H:i:s', time() - (self::retention_days() * DAY_IN_SECONDS));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- maintenance on this plugin's own table
        $old = (int) $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE logged_at < %s", $cutoff));

        // Keep at most the configured number of rows.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- maintenance on this plugin's own table
        $boundary = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::max_rows()));
        if ($boundary) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- maintenance on this plugin's own table
            $old += (int) $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE id <= %d", (int) $boundary));
        }
        if ($old > 0) {
            Honeill_Update_Log_Logger::info('pruned', __('Old entries were removed under the retention settings.', 'honeill-update-log'), array('removed' => $old));
        }
    }

    /* -----------------------------------------------------------------------
     * Privacy (UK GDPR / GDPR): policy text, export and erasure
     * --------------------------------------------------------------------- */

    private static function privacy_policy_content(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $content = '<p class="privacy-policy-tutorial">' . esc_html__('Honeill Update Log keeps an audit log of changes to plugins, themes and WordPress itself. It records the display name and user ID of the logged-in user who made each change. It records nothing about visitors. If you turn on alerts, those details are also sent to the email addresses and webhook you choose (for example a Slack channel), so mention that service if you use one.', 'honeill-update-log') . '</p>'
            . '<p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'honeill-update-log') . ' </strong>'
            /* translators: %d: number of days entries are kept. */
            . esc_html(sprintf(__('If you have an account on this site and install, update, activate, deactivate or delete a plugin or theme, or update WordPress, we record your name, your user ID, what changed and when, so we can keep the site secure and work out what caused a problem. These records stay on this site and are deleted after %d days. If alerts are switched on, details of each change (including your name) are also emailed to the addresses the site chooses or posted to its chosen chat channel, where they are kept under those services\' own rules. You can ask for the records on this site to be exported, or for your name to be removed from them.', 'honeill-update-log'), self::retention_days())) . '</p>';
        wp_add_privacy_policy_content(__('Honeill Update Log', 'honeill-update-log'), wp_kses_post($content));
    }

    public static function register_exporter(array $exporters): array
    {
        $exporters['honeill-update-log'] = array(
            'exporter_friendly_name' => __('Plugin and theme change log', 'honeill-update-log'),
            'callback'               => array(__CLASS__, 'export_personal_data'),
        );
        return $exporters;
    }

    public static function register_eraser(array $erasers): array
    {
        $erasers['honeill-update-log'] = array(
            'eraser_friendly_name' => __('Plugin and theme change log', 'honeill-update-log'),
            'callback'             => array(__CLASS__, 'erase_personal_data'),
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
        $table    = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; values prepared
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d", $user->ID, $per_page, ($page - 1) * $per_page));

        $events = self::events();
        $types  = self::types();
        $data   = array();
        foreach ((array) $rows as $row) {
            $data[] = array(
                'group_id'    => 'honeill-update-log',
                'group_label' => __('Plugin and theme change log', 'honeill-update-log'),
                'item_id'     => 'honeill-update-log-' . (int) $row->id,
                'data'        => array(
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

    /* -----------------------------------------------------------------------
     * Admin screens
     * --------------------------------------------------------------------- */

    public static function menu(): void
    {
        add_management_page(
            __('Honeill Update Log', 'honeill-update-log'),
            __('Honeill Update Log', 'honeill-update-log'),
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
            __('Honeill Update Log', 'honeill-update-log'),
            __('Honeill Update Log', 'honeill-update-log'),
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

    private static function page_url(array $args = array()): string
    {
        $base = is_network_admin() ? network_admin_url('settings.php') : admin_url('tools.php');
        return add_query_arg(array_merge(array('page' => self::PAGE), $args), $base);
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, 'page_' . self::PAGE) === false && $hook !== 'index.php') {
            return;
        }
        wp_register_style('honeill-update-log', false, array(), self::VERSION);
        wp_enqueue_style('honeill-update-log');
        wp_add_inline_style('honeill-update-log', '.honeill-ul-filters{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:flex-end;margin:12px 0}.honeill-ul-filters label{display:flex;flex-direction:column;gap:2px}.honeill-ul-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:8px 0 12px}.honeill-ul-actions form{display:inline}.honeill-ul-muted{color:#646970;font-size:12px}.honeill-ul-ok{color:#007017}.honeill-ul-failed{color:#b32d2e;font-weight:600}.honeill-ul-scroll{overflow-x:auto;margin-top:10px}.honeill-ul-scroll:focus{outline:2px solid #2271b1;outline-offset:2px}.honeill-ul-buttons{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:16px 0}.honeill-ul-field{width:100%;max-width:40em}');

        if ($hook === 'index.php') {
            return;
        }
        wp_register_script('honeill-update-log', '', array(), self::VERSION, true);
        wp_enqueue_script('honeill-update-log');
        wp_add_inline_script('honeill-update-log', "document.addEventListener('submit',function(e){var f=e.target;if(f&&f.getAttribute&&f.getAttribute('data-confirm')&&!window.confirm(f.getAttribute('data-confirm'))){e.preventDefault();}});"
            . "document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('[data-copy]');if(!b){return;}var t=document.getElementById(b.getAttribute('data-copy'));var s=b.parentNode.querySelector('.honeill-ul-copied');var done=function(){if(s){s.textContent=" . wp_json_encode(__('Copied.', 'honeill-update-log')) . ";}};if(navigator.clipboard){navigator.clipboard.writeText(t.value).then(done);}else{t.select();document.execCommand('copy');done();}});");
    }

    /**
     * Who may clear the log and change how long entries are kept — deliberately stricter than
     * viewing: super admins on multisite, administrators on single sites. Return false from this
     * filter to disable clearing entirely, e.g. add_filter('honeill_update_log_can_clear', '__return_false');
     */
    private static function can_clear(): bool
    {
        $cap = is_multisite() ? 'manage_network_options' : 'manage_options';
        return (bool) apply_filters('honeill_update_log_can_clear', current_user_can($cap));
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

    /** @return array<int,string> user ID => name recorded for them */
    private static function logged_users(): array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; no user input
        $rows  = $wpdb->get_results("SELECT user_id, MAX(user_name) AS user_name FROM {$table} WHERE user_id > 0 GROUP BY user_id ORDER BY user_name ASC LIMIT 200");
        $users = array();
        foreach ((array) $rows as $row) {
            $users[(int) $row->user_id] = (string) $row->user_name;
        }
        return $users;
    }

    public static function render(): void
    {
        if (!current_user_can(self::view_capability())) {
            wp_die(esc_html__('You do not have permission to access this page.', 'honeill-update-log'));
        }

        $events  = self::events();
        $types   = self::types();
        $filters = self::request_filters();
        $active  = array_filter($filters);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination value
        $paged  = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $result = self::query($filters, self::PER_PAGE, ($paged - 1) * self::PER_PAGE);

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Honeill Update Log', 'honeill-update-log') . '</h1>';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch, checked against the known tabs
        $tab  = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'log';
        $tabs = array(
            'log'         => __('Log', 'honeill-update-log'),
            'settings'    => __('Settings', 'honeill-update-log'),
            'diagnostics' => __('Diagnostics', 'honeill-update-log'),
        );
        if (!isset($tabs[$tab])) {
            $tab = 'log';
        }
        echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__('Secondary menu', 'honeill-update-log') . '">';
        foreach ($tabs as $slug => $label) {
            $current = $tab === $slug;
            echo '<a href="' . esc_url(self::page_url($slug === 'log' ? array() : array('tab' => $slug))) . '" class="nav-tab' . ($current ? ' nav-tab-active' : '') . '"' . ($current ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag
        $notice   = isset($_GET['honeill_notice']) ? sanitize_key(wp_unslash($_GET['honeill_notice'])) : '';
        $messages = array(
            'cleared'     => array('success', __('Log cleared.', 'honeill-update-log')),
            'saved'       => array('success', __('Settings saved.', 'honeill-update-log')),
            'test_sent'   => array('success', __('Test alert sent. If it doesn\'t arrive, the Diagnostics tab says why.', 'honeill-update-log')),
            'test_failed' => array('error', __('The test alert couldn\'t be sent. The Diagnostics tab says why.', 'honeill-update-log')),
            'test_partial' => array('warning', __('The test alert went out on some channels but not all (for example the email was sent but the webhook refused it). The Diagnostics tab says which and why.', 'honeill-update-log')),
            'test_none'   => array('warning', __('Add an email address or a webhook first.', 'honeill-update-log')),
            'webhook_bad' => array('error', __('That webhook address wasn\'t saved: it must start with https:// and point to a public address, like the one Slack or Discord gives you. Everything else was saved.', 'honeill-update-log')),
            'diag_saved'  => array('success', __('Logging level saved.', 'honeill-update-log')),
            'diag_clear'  => array('success', __('Diagnostics cleared.', 'honeill-update-log')),
        );
        if (isset($messages[$notice])) {
            echo '<div class="notice notice-' . esc_attr($messages[$notice][0]) . ' is-dismissible"><p>' . esc_html($messages[$notice][1]) . '</p></div>';
        }

        if ($tab === 'settings') {
            self::render_settings();
            self::render_notifications();
            if (!is_network_admin()) {
                echo '<h2>' . esc_html__('Usage statistics', 'honeill-update-log') . '</h2>';
                Honeill_Update_Log_Telemetry::render_setting();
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
        wp_nonce_field('honeill_update_log_export', '_honeill_ul_export_nonce');
        echo '<input type="hidden" name="action" value="honeill_update_log_export">';
        foreach ($active as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }
        submit_button($active ? __('Export these entries (CSV)', 'honeill-update-log') : __('Export CSV', 'honeill-update-log'), 'secondary', 'submit', false, array('id' => 'honeill-ul-export'));
        echo '</form>';

        if (self::can_clear()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Clear the whole log? This cannot be undone.', 'honeill-update-log') . '">';
            wp_nonce_field('honeill_update_log_clear', '_honeill_ul_clear_log_nonce');
            echo '<input type="hidden" name="action" value="honeill_update_log_clear">';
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
            echo '<tr><td colspan="6">' . esc_html($active ? __('No entries match these filters.', 'honeill-update-log') : __('No events logged yet.', 'honeill-update-log')) . '</td></tr>';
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
                'base'    => add_query_arg('paged', '%#%', self::page_url(array_map('rawurlencode', $active))), // a search with & or # must survive onto page 2
                'format'  => '',
                'current' => $paged,
                'total'   => $pages,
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

    private static function render_settings(): void
    {
        echo '<h2>' . esc_html__('Keeping entries', 'honeill-update-log') . '</h2>';
        if (!self::can_change_settings()) {
            /* translators: 1: number of entries kept, 2: days entries are kept. */
            echo '<p class="description">' . esc_html(sprintf(__('Keeps up to %1$s entries, pruned daily after %2$d days.', 'honeill-update-log'), number_format_i18n(self::max_rows()), self::retention_days())) . '</p>';
            return;
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('honeill_update_log_settings', '_honeill_ul_settings_nonce');
        echo '<input type="hidden" name="action" value="honeill_update_log_settings">';
        echo '<input type="hidden" name="network" value="' . (is_network_admin() ? '1' : '0') . '">';
        echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="honeill-ul-days">' . esc_html__('Delete entries older than', 'honeill-update-log') . '</label></th><td>';
        echo '<input id="honeill-ul-days" type="number" min="30" max="3650" name="retention_days" value="' . esc_attr((string) self::retention_days()) . '" class="small-text" aria-describedby="honeill-ul-days-help"> ' . esc_html__('days', 'honeill-update-log');
        echo '<p class="description" id="honeill-ul-days-help">' . esc_html__('Between 30 days and 10 years. Keep it no longer than you need: the log records who made each change.', 'honeill-update-log') . '</p></td></tr>';
        echo '<tr><th scope="row"><label for="honeill-ul-rows">' . esc_html__('Keep at most', 'honeill-update-log') . '</label></th><td>';
        echo '<input id="honeill-ul-rows" type="number" min="500" max="100000" step="100" name="max_rows" value="' . esc_attr((string) self::max_rows()) . '" class="small-text"> ' . esc_html__('entries', 'honeill-update-log') . '</td></tr></table>';
        submit_button(__('Save', 'honeill-update-log'), 'secondary', 'submit', true, array('id' => 'honeill-ul-settings-save'));
        echo '</form>';
    }

    public static function save_settings(): void
    {
        if (!self::can_change_settings()) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-update-log'));
        }
        check_admin_referer('honeill_update_log_settings', '_honeill_ul_settings_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
        $days    = isset($_POST['retention_days']) ? absint($_POST['retention_days']) : self::RETENTION_DAYS;
        $rows    = isset($_POST['max_rows']) ? absint($_POST['max_rows']) : self::MAX_ROWS;
        $network = !empty($_POST['network']);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        update_option(self::OPT_RETENTION, max(30, min(3650, $days)), false);
        update_option(self::OPT_MAX_ROWS, max(500, min(100000, $rows)), false);
        self::prune();

        $base = $network ? network_admin_url('settings.php') : admin_url('tools.php');
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'tab' => 'settings', 'honeill_notice' => 'saved'), $base));
        exit;
    }

    private static function render_notifications(): void
    {
        echo '<h2>' . esc_html__('Alerts', 'honeill-update-log') . '</h2>';
        if (!self::can_change_settings()) {
            echo '<p class="description">' . esc_html__('A network administrator can set up email or webhook alerts here.', 'honeill-update-log') . '</p>';
            return;
        }
        $n = 'Honeill_Update_Log_Notifications';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('honeill_update_log_notifications', '_honeill_ul_alerts_nonce');
        echo '<input type="hidden" name="action" value="honeill_update_log_notifications">';
        echo '<input type="hidden" name="network" value="' . (is_network_admin() ? '1' : '0') . '">';
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row"><label for="honeill-ul-notify">' . esc_html__('Send an alert for', 'honeill-update-log') . '</label></th><td><select id="honeill-ul-notify" name="notify">';
        foreach (array('off' => __('Nothing (off)', 'honeill-update-log'), 'failures' => __('Failed updates and installs only', 'honeill-update-log'), 'all' => __('Every change', 'honeill-update-log')) as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($n::mode(), $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select><p class="description">' . esc_html__('Changes made together, like a bulk update, arrive as one message.', 'honeill-update-log') . '</p></td></tr>';
        echo '<tr><th scope="row"><label for="honeill-ul-emails">' . esc_html__('Email to', 'honeill-update-log') . '</label></th><td><input id="honeill-ul-emails" name="emails" type="text" class="honeill-ul-field" value="' . esc_attr((string) get_option($n::OPT_EMAILS, '')) . '" placeholder="' . esc_attr((string) get_option('admin_email')) . '" aria-describedby="honeill-ul-emails-help">';
        echo '<p class="description" id="honeill-ul-emails-help">' . esc_html__('Separate addresses with commas. Leave empty to use the site\'s admin email.', 'honeill-update-log') . '</p></td></tr>';
        // Write-only, like a password: the saved address is never sent back to the browser.
        $saved_hook = (string) get_option($n::OPT_WEBHOOK, '');
        $hook_hint  = $saved_hook !== '' ? (string) wp_parse_url($saved_hook, PHP_URL_HOST) . '/…' . substr($saved_hook, -4) : 'https://hooks.slack.com/services/…';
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
        echo '<div class="honeill-ul-buttons">';
        submit_button(__('Save alerts', 'honeill-update-log'), 'primary', 'save', false, array('id' => 'honeill-ul-alerts-save'));
        submit_button(__('Save and send a test', 'honeill-update-log'), 'secondary', 'test', false, array('id' => 'honeill-ul-alerts-test'));
        echo '</div></form>';
    }

    public static function save_notifications(): void
    {
        if (!self::can_change_settings()) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-update-log'));
        }
        check_admin_referer('honeill_update_log_notifications', '_honeill_ul_alerts_nonce');
        $n = 'Honeill_Update_Log_Notifications';

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
        $mode    = isset($_POST['notify']) ? sanitize_key(wp_unslash($_POST['notify'])) : 'off';
        $emails  = isset($_POST['emails']) ? implode(', ', $n::parse_emails(sanitize_text_field(wp_unslash($_POST['emails'])))) : '';
        $raw     = isset($_POST['webhook']) ? trim(esc_url_raw(wp_unslash($_POST['webhook']))) : '';
        $remove  = !empty($_POST['webhook_remove']);
        // Blank keeps the saved webhook (it is never shown, so the field is always blank); "Remove" clears it.
        $webhook = $remove ? '' : ($raw === '' ? (string) get_option($n::OPT_WEBHOOK, '') : $n::clean_webhook($raw));
        $weekly  = empty($_POST['weekly']) ? '' : '1';
        $test    = isset($_POST['test']);
        $network = !empty($_POST['network']);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        update_option($n::OPT_MODE, in_array($mode, array('off', 'failures', 'all'), true) ? $mode : 'off', false);
        update_option($n::OPT_EMAILS, $emails, false);
        if ($remove || $raw === '' || $webhook !== '') {
            update_option($n::OPT_WEBHOOK, $webhook, false); // a refused new address keeps the old one
        }
        update_option($n::OPT_WEEKLY, $weekly, false);
        $n::sync_schedule();

        $notice = $raw !== '' && $webhook === '' ? 'webhook_bad' : 'saved';
        if ($test && $notice === 'saved') {
            if (!$n::recipients() && $n::webhook() === '') {
                $notice = 'test_none';
            } else {
                $user = wp_get_current_user();
                /* translators: %s: name of the person who sent the test. */
                $test_line = sprintf(__('This is a test, sent by %s. Alerts are working.', 'honeill-update-log'), $user->display_name);
                $result = $n::send(__('Test alert from Honeill Update Log', 'honeill-update-log'), array($test_line));
                $notice = $result['failed'] === 0 ? 'test_sent' : ($result['sent'] > 0 ? 'test_partial' : 'test_failed');
            }
        }

        $base = $network ? network_admin_url('settings.php') : admin_url('tools.php');
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'tab' => 'settings', 'honeill_notice' => $notice), $base));
        exit;
    }

    /* -----------------------------------------------------------------------
     * Diagnostics: the plugin's own activity and error log (not the update log)
     * --------------------------------------------------------------------- */

    private static function render_diagnostics(): void
    {
        $L       = 'Honeill_Update_Log_Logger';
        $level   = $L::level();
        $setting = get_option('honeill_update_log_log_level', array());
        $names   = array(1 => __('Error', 'honeill-update-log'), 2 => __('Warning', 'honeill-update-log'), 3 => __('Info', 'honeill-update-log'), 4 => __('Debug', 'honeill-update-log'));

        echo '<p>' . esc_html__('What Honeill Update Log itself has been doing: problems writing to the log, alerts sent or refused, and clean-ups. The changes to your site are on the Log tab.', 'honeill-update-log') . '</p>';
        if (self::can_change_settings()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('honeill_update_log_diagnostics', '_honeill_ul_level_nonce');
            echo '<input type="hidden" name="action" value="honeill_update_log_diagnostics">';
            echo '<input type="hidden" name="network" value="' . (is_network_admin() ? '1' : '0') . '">';
            echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="honeill-ul-log-level">' . esc_html__('What to record', 'honeill-update-log') . '</label></th><td><select id="honeill-ul-log-level" name="level">';
            foreach ($L::levels() as $value => $label) {
                echo '<option value="' . esc_attr((string) $value) . '"' . selected($level, $value, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            if ($level === $L::DEBUG && !empty($setting['until'])) {
                /* translators: %s: date and time. */
                echo '<p class="description">' . esc_html(sprintf(__('Debug logging switches itself off at %s.', 'honeill-update-log'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $setting['until']))) . '</p>';
            } else {
                echo '<p class="description">' . esc_html__('Entries are kept for 30 days (at most 1,000). Webhook addresses are never recorded.', 'honeill-update-log') . '</p>';
            }
            echo '</td></tr></table>';
            submit_button(__('Save', 'honeill-update-log'), 'primary', 'submit', false, array('id' => 'honeill-ul-log-save'));
            echo '</form>';
        }

        $entries = $L::entries($L::DEBUG, 200);
        echo '<h2>' . esc_html__('Recent entries', 'honeill-update-log') . '</h2>';
        if (!$entries) {
            echo '<p>' . esc_html__('Nothing recorded yet. Problems writing to the log or sending alerts will appear here.', 'honeill-update-log') . '</p>';
            return;
        }
        echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Diagnostic entries, newest first', 'honeill-update-log') . '</caption><thead><tr><th scope="col">' . esc_html__('Time', 'honeill-update-log') . '</th><th scope="col">' . esc_html__('Level', 'honeill-update-log') . '</th><th scope="col">' . esc_html__('Message', 'honeill-update-log') . '</th></tr></thead><tbody>';
        foreach ($entries as $row) {
            $time = strtotime($row->logged_at . ' UTC');
            echo '<tr><td>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time ? $time : 0)) . '</td><td>' . esc_html($names[(int) $row->level] ?? '') . '</td><td>' . esc_html($row->message) . ' <code>' . esc_html($row->code) . '</code>';
            if ($row->context !== '[]' && $row->context !== '') {
                echo '<details><summary>' . esc_html__('Details', 'honeill-update-log') . '</summary><pre style="white-space:pre-wrap">' . esc_html((string) wp_json_encode(json_decode($row->context, true), JSON_PRETTY_PRINT)) . '</pre></details>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h2>' . esc_html__('Copy for support', 'honeill-update-log') . '</h2>';
        echo '<p><label for="honeill-ul-log-export">' . esc_html__('The diagnostics as plain text, with secrets already removed.', 'honeill-update-log') . '</label></p>';
        echo '<textarea id="honeill-ul-log-export" class="large-text code" rows="8" readonly>' . esc_textarea('Honeill Update Log ' . self::VERSION . ', WordPress ' . get_bloginfo('version') . ', PHP ' . PHP_VERSION . "\n" . $L::export()) . '</textarea>';
        echo '<div class="honeill-ul-actions"><button type="button" class="button" data-copy="honeill-ul-log-export">' . esc_html__('Copy to clipboard', 'honeill-update-log') . '</button><span role="status" class="honeill-ul-copied"></span>';
        if (self::can_change_settings()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Delete every diagnostic entry? The update log itself isn\'t affected.', 'honeill-update-log') . '">';
            wp_nonce_field('honeill_update_log_diagnostics', '_honeill_ul_clear_nonce');
            echo '<input type="hidden" name="action" value="honeill_update_log_diagnostics"><input type="hidden" name="clear" value="1">';
            echo '<input type="hidden" name="network" value="' . (is_network_admin() ? '1' : '0') . '">';
            submit_button(__('Clear diagnostics', 'honeill-update-log'), 'delete', 'submit', false, array('id' => 'honeill-ul-log-clear'));
            echo '</form>';
        }
        echo '</div>';
    }

    public static function save_diagnostics(): void
    {
        if (!self::can_change_settings()) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-update-log'));
        }
        check_admin_referer('honeill_update_log_diagnostics', isset($_POST['_honeill_ul_clear_nonce']) ? '_honeill_ul_clear_nonce' : '_honeill_ul_level_nonce');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
        $clear   = isset($_POST['clear']);
        $level   = isset($_POST['level']) ? absint($_POST['level']) : Honeill_Update_Log_Logger::WARNING;
        $network = !empty($_POST['network']);
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if ($clear) {
            Honeill_Update_Log_Logger::clear();
        } else {
            Honeill_Update_Log_Logger::set_level($level);
        }
        $base = $network ? network_admin_url('settings.php') : admin_url('tools.php');
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'tab' => 'diagnostics', 'honeill_notice' => $clear ? 'diag_clear' : 'diag_saved'), $base));
        exit;
    }

    /* -----------------------------------------------------------------------
     * Site Health
     * --------------------------------------------------------------------- */

    public static function site_health_tests(array $tests): array
    {
        $tests['direct']['honeill_update_log'] = array(
            'label' => __('Honeill Update Log', 'honeill-update-log'),
            'test'  => array(__CLASS__, 'site_health'),
        );
        return $tests;
    }

    /** @return array<string,mixed> */
    public static function site_health(): array
    {
        $result = array(
            'label'       => __('Changes to plugins, themes and WordPress are being logged', 'honeill-update-log'),
            'status'      => 'good',
            'badge'       => array('label' => __('Honeill Update Log', 'honeill-update-log'), 'color' => 'blue'),
            'description' => '<p>' . esc_html__('Honeill Update Log is recording installs, updates, activations and deletions.', 'honeill-update-log') . '</p>',
            'actions'     => '<p><a href="' . esc_url(admin_url('tools.php?page=' . self::PAGE)) . '">' . esc_html__('View the log', 'honeill-update-log') . '</a></p>',
            'test'        => 'honeill_update_log',
        );
        $errors = Honeill_Update_Log_Logger::count_since(Honeill_Update_Log_Logger::ERROR, time() - DAY_IN_SECONDS);
        if (get_option(self::OPT_DB_VERSION) !== self::DB_VERSION) {
            $result['status']      = 'critical';
            $result['label']       = __('Honeill Update Log can\'t record changes: its table is missing', 'honeill-update-log');
            $result['description'] = '<p>' . esc_html__('The log table couldn\'t be created. The Diagnostics tab has the database error to show your host.', 'honeill-update-log') . '</p>';
            $result['actions']     = '<p><a href="' . esc_url(admin_url('tools.php?page=' . self::PAGE . '&tab=diagnostics')) . '">' . esc_html__('Open Diagnostics', 'honeill-update-log') . '</a></p>';
        } elseif (Honeill_Update_Log_Notifications::overdue() > 0) {
            $result['status']      = 'recommended';
            $result['label']       = __('Honeill Update Log has alerts waiting to be sent', 'honeill-update-log');
            $result['description'] = '<p>' . esc_html__('Alerts are sent by WordPress\'s scheduled tasks (WP-Cron), and they haven\'t run for over an hour. If your host turned WP-Cron off, ask them to run it from a server cron job every few minutes.', 'honeill-update-log') . '</p>';
        } elseif ($errors > 0) {
            $result['status'] = 'recommended';
            /* translators: %d: number of errors. */
            $result['label']       = sprintf(_n('Honeill Update Log hit %d problem in the last 24 hours', 'Honeill Update Log hit %d problems in the last 24 hours', $errors, 'honeill-update-log'), $errors);
            $result['description'] = '<p>' . esc_html__('For example an alert that couldn\'t be sent. The Diagnostics tab explains what happened and what to do.', 'honeill-update-log') . '</p>';
            $result['actions']     = '<p><a href="' . esc_url(admin_url('tools.php?page=' . self::PAGE . '&tab=diagnostics')) . '">' . esc_html__('Open Diagnostics', 'honeill-update-log') . '</a></p>';
        }
        return $result;
    }

    /* -----------------------------------------------------------------------
     * Dashboard widget
     * --------------------------------------------------------------------- */

    public static function dashboard_widget(): void
    {
        if (current_user_can('manage_options')) {
            wp_add_dashboard_widget('honeill_update_log_recent', __('Recent plugin and theme changes', 'honeill-update-log'), array(__CLASS__, 'render_dashboard_widget'));
        }
    }

    public static function render_dashboard_widget(): void
    {
        $result = self::query(self::clean_filters(array()), 5);
        if (empty($result['rows'])) {
            echo '<p>' . esc_html__('No changes logged yet.', 'honeill-update-log') . '</p>';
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

    /* -----------------------------------------------------------------------
     * Export / clear
     * --------------------------------------------------------------------- */

    public static function export(): void
    {
        if (!current_user_can('manage_options') && !current_user_can('manage_network_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-update-log'));
        }
        check_admin_referer('honeill_update_log_export', '_honeill_ul_export_nonce');

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above; sanitised by clean_filters().
        $filters = self::clean_filters(wp_unslash($_POST));

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=honeill-update-log-' . gmdate('Ymd-His') . '.csv');

        // phpcs:disable WordPress.WP.AlternativeFunctions -- streaming a CSV download to php://output is the standard approach; WP_Filesystem cannot stream to the client.
        $out = fopen('php://output', 'w');
        // Explicit separator/enclosure/escape: RFC 4180 output, and no PHP 8.4 deprecation notice.
        fputcsv($out, array('Logged at (UTC)', 'Event', 'Type', 'Item', 'File or folder', 'From', 'To', 'Success', 'By'), ',', '"', '');
        // In pages of 1,000 rows, so a large log never has to fit in memory at once.
        for ($offset = 0; $offset < self::max_rows(); $offset += 1000) {
            $rows = self::query($filters, min(1000, self::max_rows() - $offset), $offset)['rows'];
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                fputcsv($out, array(
                    $row->logged_at,
                    $row->event,
                    $row->item_type,
                    self::csv_safe($row->item_name),
                    self::csv_safe($row->item_slug),
                    self::csv_safe($row->version_from),
                    self::csv_safe($row->version_to),
                    $row->success ? 'yes' : 'no',
                    self::csv_safe($row->user_name),
                ), ',', '"', '');
            }
            if (count($rows) < 1000) {
                break;
            }
        }
        fclose($out);
        // phpcs:enable WordPress.WP.AlternativeFunctions
        exit;
    }

    /** Neutralise spreadsheet formula injection in free-text cells (names and versions come from plugin headers). */
    public static function csv_safe($value): string
    {
        $value = (string) $value;
        if ($value !== '' && in_array($value[0], array('=', '+', '-', '@', "\t", "\r"), true)) {
            return "'" . $value;
        }
        return $value;
    }

    public static function clear(): void
    {
        if (!self::can_clear()) {
            wp_die(esc_html__('You do not have permission to clear the log.', 'honeill-update-log'));
        }
        check_admin_referer('honeill_update_log_clear', '_honeill_ul_clear_log_nonce');

        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; no user input
        $wpdb->query("DELETE FROM {$table}");

        // Record the clear itself, so the log can never be wiped silently — there is always a
        // "log cleared by X" entry left behind that only another (also-logged) clear can remove.
        self::insert('cleared', 'plugin', __('Audit log cleared', 'honeill-update-log'), '', '', '', true);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
        $base = !empty($_POST['network']) ? network_admin_url('settings.php') : admin_url('tools.php');
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'honeill_notice' => 'cleared'), $base));
        exit;
    }
}

if (defined('WP_CLI') && WP_CLI) {
    /**
     * Read the plugin, theme and core change log.
     */
    final class Honeill_Update_Log_CLI
    {
        /**
         * List log entries, newest first.
         *
         * ## OPTIONS
         *
         * [--event=<event>]
         * : install, update, activate, deactivate, delete or cleared.
         *
         * [--type=<type>]
         * : plugin, theme or core.
         *
         * [--from=<date>]
         * : Entries on or after this date (YYYY-MM-DD, site time).
         *
         * [--to=<date>]
         * : Entries on or before this date (YYYY-MM-DD, site time).
         *
         * [--search=<text>]
         * : Match the item's name or folder.
         *
         * [--limit=<number>]
         * : How many entries. Default 50.
         *
         * [--format=<format>]
         * : table, csv, json or yaml. Default table.
         *
         * ## EXAMPLES
         *
         *     wp honeill-update-log list --type=plugin --event=update --limit=20
         *
         * @subcommand list
         * @param array<int,string>    $args
         * @param array<string,string> $assoc
         */
        public function list_($args, $assoc): void
        {
            $filters = Honeill_Update_Log::clean_filters($assoc);
            $limit   = max(1, min(10000, (int) ($assoc['limit'] ?? 50)));
            $result  = Honeill_Update_Log::query($filters, $limit);

            $items = array();
            foreach ($result['rows'] as $row) {
                $items[] = array(
                    'when'    => get_date_from_gmt($row->logged_at),
                    'event'   => $row->event,
                    'type'    => $row->item_type,
                    'item'    => $row->item_name,
                    'version' => Honeill_Update_Log::version_label($row->version_from, $row->version_to),
                    'success' => $row->success ? 'yes' : 'no',
                    'by'      => $row->user_name,
                );
            }

            WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $items, array('when', 'event', 'type', 'item', 'version', 'success', 'by'));
        }

        /**
         * Delete entries past the retention period or row limit now, instead of waiting for the daily clean-up.
         *
         * @param array<int,string>    $args
         * @param array<string,string> $assoc
         */
        public function prune($args, $assoc): void
        {
            Honeill_Update_Log::prune();
            WP_CLI::success('Old entries pruned.');
        }

        /**
         * Show Update Log's own diagnostics (not the update log), or empty them.
         *
         * ## OPTIONS
         *
         * [<action>]
         * : "clear" empties the diagnostics.
         *
         * [--limit=<limit>]
         * : How many entries. Default 50.
         *
         * [--format=<format>]
         * : table, json or csv. Default table.
         *
         * @param array<int,string>    $args
         * @param array<string,string> $assoc
         */
        public function diagnostics($args, $assoc): void
        {
            if (($args[0] ?? '') === 'clear') {
                Honeill_Update_Log_Logger::clear();
                WP_CLI::success('Diagnostics cleared.');
                return;
            }
            $names = array(1 => 'error', 2 => 'warning', 3 => 'info', 4 => 'debug');
            $rows  = array();
            foreach (Honeill_Update_Log_Logger::entries(Honeill_Update_Log_Logger::DEBUG, max(1, (int) ($assoc['limit'] ?? 50))) as $row) {
                $rows[] = array('time' => $row->logged_at, 'level' => $names[(int) $row->level] ?? '', 'code' => $row->code, 'message' => $row->message, 'context' => $row->context);
            }
            WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('time', 'level', 'code', 'message', 'context'));
        }
    }
}

require_once __DIR__ . '/includes/telemetry.php';
Honeill_Update_Log_Telemetry::boot(__FILE__, Honeill_Update_Log::VERSION, array('tools_page_honeill-update-log'), static function () {
    return __('how many changes and failed changes were logged in the past week, which alerts are switched on (email, a webhook and the weekly summary), and how long entries are kept', 'honeill-update-log');
});
add_filter('honeill_update_log_telemetry_metrics', array('Honeill_Update_Log', 'telemetry_metrics'));
require_once __DIR__ . '/includes/logger.php';
Honeill_Update_Log_Logger::boot(static function () {
    return array((string) get_option('honeill_update_log_notify_webhook', '')); // webhook URLs work like passwords
});
require_once __DIR__ . '/includes/notifications.php';
Honeill_Update_Log_Notifications::boot();

add_filter('plugin_action_links_' . plugin_basename(__FILE__), array('Honeill_Update_Log', 'action_links'));
add_filter('network_admin_plugin_action_links_' . plugin_basename(__FILE__), array('Honeill_Update_Log', 'action_links'));
register_activation_hook(__FILE__, array('Honeill_Update_Log', 'activate'));
register_deactivation_hook(__FILE__, array('Honeill_Update_Log', 'deactivate'));
Honeill_Update_Log::boot();
