<?php
/**
 * Recording what changes: installs, updates, activations, deactivations, deletions and theme switches,
 * for plugins, themes and WordPress itself, each written to the log as one entry.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_UL_Capture
{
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
        $type = (string) ($hook_extra['type'] ?? '');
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

        $items = self::extract_items($hook_extra, $type);
        $result = isset($upgrader->result) ? $upgrader->result : null;

        foreach ($items as $item) {
            $key = $type . ':' . $item;
            $data = self::item_data($type, $item);
            $to = $data && isset($data['Version']) ? (string) $data['Version'] : '';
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
            $item = $theme instanceof WP_Theme ? (string) $theme->get_stylesheet() : '';
        }

        $skin_result = (is_object($upgrader) && isset($upgrader->skin->result)) ? $upgrader->skin->result : null;
        $failed = is_wp_error($skin_result) || $item === '';

        if ($item === '') {
            // Uploading a zip of something already installed: WordPress stops to ask "Replace current
            // with uploaded?". That isn't a failure; the replacement, if confirmed, is logged as an update.
            if (is_wp_error($skin_result) && $skin_result->get_error_code() === 'folder_exists') {
                return;
            }
            // Nothing landed. Name the package if WordPress read its header before failing.
            $field = $type === 'theme' ? 'new_theme_data' : 'new_plugin_data';
            $new = (is_object($upgrader) && !empty($upgrader->$field) && is_array($upgrader->$field)) ? $upgrader->$field : array();
            if (!empty($new['Name'])) {
                self::insert('install', $type, (string) $new['Name'], '', '', '', false);
            }
            return;
        }

        $folder = $type === 'theme' ? $item : (strpos($item, '/') !== false ? strstr($item, '/', true) : '');
        $existing = ($folder !== '' && isset(self::$pre_install[$type . ':' . $folder])) ? self::$pre_install[$type . ':' . $folder] : array();
        $data = self::item_data($type, $item);
        $name = $data && !empty($data['Name']) ? (string) $data['Name'] : self::display_name($item);
        $to = $data && isset($data['Version']) ? (string) $data['Version'] : '';
        $ok = !$failed && $to !== '';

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
                'name' => (string) $data['Name'],
                'version' => isset($data['Version']) ? (string) $data['Version'] : '',
            );
        }
    }

    public static function on_delete($plugin_file, $deleted = true): void
    {
        $plugin_file = (string) $plugin_file;
        $snap = self::$pre_delete['plugin:' . $plugin_file] ?? array();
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
        $snap = self::$pre_delete['theme:' . $stylesheet] ?? array();
        self::insert('delete', 'theme', $snap['name'] ?? $stylesheet, $stylesheet, '', $snap['version'] ?? '', (bool) $deleted);
    }

    /** Core updates, manual or automatic. WordPress passes the new version. */
    public static function on_core_updated($new_version): void
    {
        self::insert('update', 'core', 'WordPress', 'wordpress', self::$core_from, (string) $new_version, true); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the stored slug for core, not text.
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
                self::insert('update', 'core', 'WordPress', 'wordpress', self::$core_from, $to, false); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the stored slug for core, not text.
            }
        }
    }

    private static function display_name($file): string
    {
        // Fall back to the folder/file name when no header is available.
        $file = (string) $file;
        $parts = explode('/', $file);
        return $parts[0] !== '' ? $parts[0] : $file;
    }

    private static function insert(string $event, string $type, string $name, string $slug, string $from, string $to, bool $success): void
    {
        if (!empty($GLOBALS['honeill_ul_uninstalled'])) {
            return; // uninstalled earlier in this request (uninstall.php): its tables have to stay gone
        }
        global $wpdb;

        $uid = get_current_user_id();
        if ($uid) {
            $user = wp_get_current_user();
            $user_name = $user->display_name ? $user->display_name : $user->user_login;
        } else {
            $user_name = __('Auto-update / system', 'honeill-update-log');
        }

        // Values longer than their column make $wpdb->insert() refuse the whole row, which would let
        // an item with an over-long name or version slip past the log. Trim to fit instead.
        $entry = array(
            'logged_at' => current_time('mysql', true), // GMT
            'event' => $event,
            'item_type' => $type,
            'item_name' => self::fit($name !== '' ? $name : $slug, 191),
            'item_slug' => self::fit($slug, 191),
            'version_from' => self::fit($from, 32),
            'version_to' => self::fit($to, 32),
            'success' => $success ? 1 : 0,
            'user_id' => $uid,
            'user_name' => self::fit((string) $user_name, 191),
        );
        $formats = array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s');
        $shown = $wpdb->hide_errors(); // a failure goes in Diagnostics, not on the page
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- writing to this plugin's own audit table; not cacheable
        $ok = $wpdb->insert(self::table(), $entry, $formats);
        if ($ok === false && get_option(self::OPT_DB_VERSION) !== self::DB_VERSION) {
            // The table is made on an admin page load, which a site on a network may never have had: make it now and try once more.
            // It may not have had any request since the plugin was updated either, and until then its log keeps its earlier name.
            honeill_ul_upgrade();
            self::activate(); // the table, and the daily clean-up that keeps to the retention settings
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above
            $ok = $wpdb->insert(self::table(), $entry, $formats);
        }
        $wpdb->show_errors($shown);

        if ($ok === false) {
            Honeill_UL_Logger::error('insert_failed', __('A change couldn\'t be written to the log.', 'honeill-update-log'), array('event' => $event, 'item' => $entry['item_name'], 'db_error' => $wpdb->last_error));
            return;
        }
        $entry['id'] = (int) $wpdb->insert_id;
        Honeill_UL_Logger::debug('logged', 'Change recorded.', array('event' => $event, 'type' => $type, 'item' => $entry['item_name'], 'success' => $success));

        /**
         * Fires after a change is recorded: one array with the columns of the new log row.
         * Alerts use this; integrations can too.
         */
        do_action('honeill_ul_logged', $entry);
    }

    public static function fit(string $value, int $length): string
    {
        $value = wp_check_invalid_utf8($value, true);
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }
}
