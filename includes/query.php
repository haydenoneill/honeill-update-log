<?php
/**
 * Reading the log: the event and type lists, validated filters, the query behind every screen and export,
 * and pruning by age and row count.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_UL_Query
{
    /** @return array<string,string> */
    public static function events(): array
    {
        return array(
            'install' => __('Installed', 'honeill-update-log'),
            'update' => __('Updated', 'honeill-update-log'),
            'activate' => __('Activated', 'honeill-update-log'),
            'deactivate' => __('Deactivated', 'honeill-update-log'),
            'delete' => __('Deleted', 'honeill-update-log'),
            'cleared' => __('Log cleared', 'honeill-update-log'),
        );
    }

    /** @return array<string,string> */
    public static function types(): array
    {
        return array(
            'plugin' => __('Plugin', 'honeill-update-log'),
            'theme' => __('Theme', 'honeill-update-log'),
            'core' => __('WordPress', 'honeill-update-log'),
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
        $type = is_string($raw['type'] ?? null) ? sanitize_key($raw['type']) : '';

        return array(
            'event' => array_key_exists($event, self::events()) ? $event : '',
            'type' => array_key_exists($type, self::types()) ? $type : '',
            'user' => isset($raw['user']) ? absint($raw['user']) : 0,
            'from' => $date($raw['from'] ?? ''),
            'to' => $date($raw['to'] ?? ''),
            'search' => is_string($raw['search'] ?? null) ? mb_substr(sanitize_text_field($raw['search']), 0, 100) : '',
        );
    }

    /**
     * The WHERE clause and its values for a set of clean filters. Dates are the site's local
     * dates, converted to the UTC the log is stored in.
     *
     * @param array{event:string,type:string,user:int,from:string,to:string,search:string,since?:string} $filters
     * @return array{0:string,1:array<int,string|int>}
     */
    public static function build_where(array $filters, string $like_search = ''): array
    {
        $where = array('1=1');
        $values = array();

        if ($filters['event'] !== '') {
            $where[] = 'event = %s';
            $values[] = $filters['event'];
        }
        if ($filters['type'] !== '') {
            $where[] = 'item_type = %s';
            $values[] = $filters['type'];
        }
        if ($filters['user'] > 0) {
            $where[] = 'user_id = %d';
            $values[] = $filters['user'];
        }
        if ($filters['from'] !== '') {
            $where[] = 'logged_at >= %s';
            $values[] = get_gmt_from_date($filters['from'] . ' 00:00:00');
        }
        if ($filters['to'] !== '') {
            $where[] = 'logged_at <= %s';
            $values[] = get_gmt_from_date($filters['to'] . ' 23:59:59');
        }
        if (!empty($filters['since'])) {
            $where[] = 'logged_at >= %s';
            $values[] = (string) $filters['since'];
        }
        if ($filters['search'] !== '' && $like_search !== '') {
            $where[] = '(item_name LIKE %s OR item_slug LIKE %s)';
            $values[] = $like_search;
            $values[] = $like_search;
        }

        return array(implode(' AND ', $where), $values);
    }

    /**
     * @param array{event:string,type:string,user:int,from:string,to:string,search:string,since?:string} $filters
     * @return array{total:int,rows:array<int,object>}
     */
    public static function query(array $filters, int $limit, int $offset = 0): array
    {
        global $wpdb;
        $table = self::table();
        $like = $filters['search'] !== '' ? '%' . $wpdb->esc_like($filters['search']) . '%' : '';
        list($where, $values) = self::build_where($filters, $like);

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table; $where is built from fixed fragments by build_where() and every value is a placeholder, passed as one array (which the placeholder counter can't follow).
        $shown = $wpdb->hide_errors(); // without its table the log is empty, and its screen says why
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
        $total = (int) $wpdb->get_var($values ? $wpdb->prepare($count_sql, $values) : $count_sql);
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge($values, array($limit, $offset))));
        $wpdb->show_errors($shown);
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
            Honeill_UL_Logger::info('pruned', __('Old entries were removed under the retention settings.', 'honeill-update-log'), array('removed' => $old));
        }
    }
}
