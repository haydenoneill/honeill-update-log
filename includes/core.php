<?php
/**
 * The plugin's main class: its constants and the state shared between hooks, the boot that attaches
 * every hook, activation, the log's table, and the retention settings. The methods for each area are
 * in the trait files next to this one.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_UL
{
    use Honeill_UL_Capture;
    use Honeill_UL_Query;
    use Honeill_UL_Privacy;
    use Honeill_UL_Admin;
    use Honeill_UL_Health;
    use Honeill_UL_Export;

    const VERSION = HONEILL_UL_VERSION;
    const TABLE = 'honeill_ul_entries';
    const OPT_DB_VERSION = 'honeill_ul_db_version';
    const OPT_SNAPSHOT = 'honeill_ul_versions';
    const OPT_RETENTION = 'honeill_ul_retention_days';
    const OPT_MAX_ROWS = 'honeill_ul_max_rows';
    const CRON_PRUNE = 'honeill_ul_prune';
    const DB_VERSION = '3';
    const RETENTION_DAYS = 365;
    const MAX_ROWS = 5000;
    const PER_PAGE = 50;
    const PAGE = 'honeill-update-log';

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
        add_filter('removable_query_args', array(__CLASS__, 'forget_notice'));
        add_action('wp_dashboard_setup', array(__CLASS__, 'dashboard_widget'));
        add_action('admin_post_honeill_ul_export', array(__CLASS__, 'export'));
        add_action('admin_post_honeill_ul_clear', array(__CLASS__, 'clear'));
        add_action('admin_post_honeill_ul_settings', array(__CLASS__, 'save_settings'));
        add_action(self::CRON_PRUNE, array(__CLASS__, 'prune'));
        add_action(self::CRON_PRUNE, array('Honeill_UL_Logger', 'prune'));
        add_action('admin_post_honeill_ul_diagnostics', array(__CLASS__, 'save_diagnostics'));
        add_filter('site_status_tests', array(__CLASS__, 'site_health_tests'));

        add_filter('wp_privacy_personal_data_exporters', array(__CLASS__, 'register_exporter'));
        add_filter('wp_privacy_personal_data_erasers', array(__CLASS__, 'register_eraser'));

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('honeill-update-log', 'Honeill_UL_CLI');
        }
    }

    public static function activate(): void
    {
        Honeill_UL_Logger::maybe_install();
        self::create_table();
        if (!wp_next_scheduled(self::CRON_PRUNE)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', self::CRON_PRUNE);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_PRUNE);
        wp_clear_scheduled_hook(Honeill_UL_Notifications::CRON_WEEKLY);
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
        $mode = (string) get_option(Honeill_UL_Notifications::OPT_MODE, 'off');

        return array_merge((array) $metrics, array(
            'entries_7d' => $row ? (int) $row->total : 0,
            'failures_7d' => $row ? (int) $row->failed : 0,
            'alerts' => in_array($mode, array('off', 'failures', 'all'), true) ? $mode : 'off',
            'webhook' => (string) get_option(Honeill_UL_Notifications::OPT_WEBHOOK, '') !== '',
            'weekly_summary' => get_option(Honeill_UL_Notifications::OPT_WEEKLY) === '1',
            'retention_days' => self::retention_days(),
        ));
    }

    private static function table(): string
    {
        global $wpdb;
        // A site whose database refused the 1.7.0 rename keeps its original table (includes/upgrade.php).
        return $wpdb->prefix . (get_option('honeill_ul_old_table') === '1' ? 'honeill_update_log' : self::TABLE);
    }

    private static function create_table(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table();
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

        $shown = $wpdb->hide_errors(); // a refusal goes in the log, not on the page
        dbDelta($sql);
        $wpdb->show_errors($shown);
        $db_error = $wpdb->last_error; // the question below clears it
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checking this plugin's own table exists
        if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) { // not compared: a Windows server answers in lower case
            Honeill_UL_Logger::error('table_missing', __('The log table couldn\'t be created, so changes aren\'t being recorded. Your database user may not be allowed to add tables; ask your host.', 'honeill-update-log'), array('db_error' => $db_error));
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
}
