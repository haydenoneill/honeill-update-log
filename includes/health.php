<?php
/**
 * Site Health: warns when the log's table is missing or changes have been failing.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_UL_Health
{
    public static function site_health_tests(array $tests): array
    {
        $tests['direct']['honeill_ul'] = array(
            'label' => __('Honeill Update Log', 'honeill-update-log'),
            'test' => array(__CLASS__, 'site_health'),
        );
        return $tests;
    }

    /** @return array<string,mixed> */
    public static function site_health(): array
    {
        $result = array(
            'label' => __('Changes to plugins, themes and WordPress are being logged', 'honeill-update-log'),
            'status' => 'good',
            'badge' => array('label' => __('Honeill Update Log', 'honeill-update-log'), 'color' => 'blue'),
            'description' => '<p>' . esc_html__('Honeill Update Log is recording installs, updates, activations and deletions.', 'honeill-update-log') . '</p>',
            'actions' => '<p><a href="' . esc_url(admin_url('tools.php?page=' . self::PAGE)) . '">' . esc_html__('View the log', 'honeill-update-log') . '</a></p>',
            'test' => 'honeill_ul',
        );
        $errors = Honeill_UL_Logger::count_since(Honeill_UL_Logger::ERROR, time() - DAY_IN_SECONDS);
        if (get_option(self::OPT_DB_VERSION) !== self::DB_VERSION) {
            $result['status'] = 'critical';
            $result['label'] = __('Honeill Update Log can\'t record changes: its table is missing', 'honeill-update-log');
            $result['description'] = '<p>' . esc_html__('The log table couldn\'t be created. The Diagnostics tab has the database error to show your host.', 'honeill-update-log') . '</p>';
            $result['actions'] = '<p><a href="' . esc_url(admin_url('tools.php?page=' . self::PAGE . '&tab=diagnostics')) . '">' . esc_html__('Open Diagnostics', 'honeill-update-log') . '</a></p>';
        } elseif (Honeill_UL_Notifications::overdue() > 0) {
            $result['status'] = 'recommended';
            $result['label'] = __('Honeill Update Log has alerts waiting to be sent', 'honeill-update-log');
            $result['description'] = '<p>' . esc_html__('Alerts are sent by WordPress\'s scheduled tasks (WP-Cron), and they haven\'t run for over an hour. If your host turned WP-Cron off, ask them to run it from a server cron job every few minutes.', 'honeill-update-log') . '</p>';
        } elseif ($errors > 0) {
            $result['status'] = 'recommended';
            /* translators: %d: number of errors. */
            $result['label'] = sprintf(_n('Honeill Update Log hit %d problem in the last 24 hours', 'Honeill Update Log hit %d problems in the last 24 hours', $errors, 'honeill-update-log'), $errors);
            $result['description'] = '<p>' . esc_html__('For example an alert that couldn\'t be sent. The Diagnostics tab explains what happened and what to do.', 'honeill-update-log') . '</p>';
            $result['actions'] = '<p><a href="' . esc_url(admin_url('tools.php?page=' . self::PAGE . '&tab=diagnostics')) . '">' . esc_html__('Open Diagnostics', 'honeill-update-log') . '</a></p>';
        }
        return $result;
    }
}
