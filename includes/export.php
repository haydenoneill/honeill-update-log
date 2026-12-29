<?php
/**
 * Getting the log out, and emptying it: the CSV export and the Clear log action.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_UL_Export
{
    public static function export(): void
    {
        if (!current_user_can('manage_options') && !current_user_can('manage_network_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-update-log'), '', array('response' => 403));
        }
        check_admin_referer('honeill_ul_export');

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

    private static function clear_question(): string
    {
        return __('Clear the whole log? This cannot be undone.', 'honeill-update-log');
    }

    public static function clear(): void
    {
        if (!self::can_clear()) {
            wp_die(esc_html__('You do not have permission to clear the log.', 'honeill-update-log'), '', array('response' => 403));
        }
        check_admin_referer('honeill_ul_clear');
        Honeill_UL_Logger::ask_first(self::clear_question());

        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; no user input
        $wpdb->query("DELETE FROM {$table}");

        // Record the clear itself, so the log can never be wiped silently — there is always a
        // "log cleared by X" entry left behind that only another (also-logged) clear can remove.
        self::insert('cleared', 'plugin', __('Audit log cleared', 'honeill-update-log'), '', '', '', true);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
        $base = !empty($_POST['network']) ? network_admin_url('settings.php') : admin_url('tools.php');
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'honeill_ul_notice' => 'cleared'), $base));
        exit;
    }
}
