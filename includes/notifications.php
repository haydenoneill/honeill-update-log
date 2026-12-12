<?php
/**
 * Alerts for Honeill Update Log: an email and/or webhook message when something changes, batched
 * so one bulk update sends one message, plus an optional weekly summary email.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_Update_Log_Notifications
{
    const OPT_MODE    = 'honeill_update_log_notify';          // off | failures | all
    const OPT_EMAILS  = 'honeill_update_log_notify_emails';   // comma-separated
    const OPT_WEBHOOK = 'honeill_update_log_notify_webhook';  // https URL (Slack, Discord or anything that accepts JSON)
    const OPT_WEEKLY  = 'honeill_update_log_weekly';          // '1' or ''
    const CRON_WEEKLY = 'honeill_update_log_weekly_summary';

    /** @var array<int,array<string,mixed>> entries logged during this request, waiting to be sent */
    private static $pending = array();

    public static function boot(): void
    {
        add_action('honeill_update_log_logged', array(__CLASS__, 'queue'));
        add_action(self::CRON_WEEKLY, array(__CLASS__, 'send_weekly'));
        add_action('admin_init', array(__CLASS__, 'sync_schedule'));
    }

    public static function mode(): string
    {
        $mode = (string) get_option(self::OPT_MODE, 'off');
        return in_array($mode, array('off', 'failures', 'all'), true) ? $mode : 'off';
    }

    /** @return string[] valid addresses from the saved list, or the site admin email when the list is empty */
    public static function recipients(): array
    {
        $saved = self::parse_emails((string) get_option(self::OPT_EMAILS, ''));
        return $saved ? $saved : array_filter(array((string) get_option('admin_email')), 'is_email');
    }

    /** @return string[] */
    public static function parse_emails(string $list): array
    {
        $out = array();
        foreach (preg_split('/[\s,;]+/', $list) as $email) {
            $email = sanitize_email($email);
            if ($email !== '' && is_email($email) && !isset($out[strtolower($email)])) {
                $out[strtolower($email)] = $email;
            }
        }
        return array_values(array_slice($out, 0, 20));
    }

    /** Only https URLs are accepted; anything else counts as no webhook. */
    public static function clean_webhook(string $url): string
    {
        $url = esc_url_raw(trim($url), array('https'));
        return wp_http_validate_url($url) ? $url : '';
    }

    public static function webhook(): string
    {
        return self::clean_webhook((string) get_option(self::OPT_WEBHOOK, ''));
    }

    /** Collect an entry for the end of this request, so a bulk update sends one message. */
    public static function queue(array $entry): void
    {
        $mode = self::mode();
        if ($mode === 'off' || ($mode === 'failures' && !empty($entry['success']))) {
            return;
        }
        if (!self::$pending) {
            add_action('shutdown', array(__CLASS__, 'flush'));
        }
        self::$pending[] = $entry;
    }

    public static function flush(): void
    {
        if (!self::$pending) {
            return;
        }
        $entries = self::$pending;
        self::$pending = array();

        $failed = count(array_filter($entries, static function ($e) {
            return empty($e['success']);
        }));
        $subject = $failed
            /* translators: 1: number of failed changes, 2: site name. */
            ? sprintf(_n('%1$d change failed on %2$s', '%1$d changes failed on %2$s', $failed, 'honeill-update-log'), $failed, self::site_name())
            /* translators: 1: number of changes, 2: site name. */
            : sprintf(_n('%1$d change on %2$s', '%1$d changes on %2$s', count($entries), 'honeill-update-log'), count($entries), self::site_name());

        self::send($subject, array_map(array(__CLASS__, 'line'), $entries));
    }

    /** One readable line, e.g. "Updated Yoast SEO (plugin) 26.4 → 26.5, by Hayden" or "… FAILED". */
    public static function line(array $entry): string
    {
        $events = Honeill_Update_Log::events();
        $types  = Honeill_Update_Log::types();
        $line   = ($events[$entry['event']] ?? $entry['event']) . ' ' . $entry['item_name'];
        if (!in_array($entry['event'], array('cleared'), true) && $entry['item_type'] !== 'core' && isset($types[$entry['item_type']])) {
            $line .= ' (' . $types[$entry['item_type']] . ')';
        }
        $versions = Honeill_Update_Log::version_label((string) $entry['version_from'], (string) $entry['version_to']);
        if ($versions !== '' && $versions !== '—') {
            $line .= ' ' . $versions;
        }
        /* translators: %s: person or "Auto-update / system". */
        $line .= ', ' . sprintf(__('by %s', 'honeill-update-log'), $entry['user_name']);
        if (empty($entry['success'])) {
            $line .= ' — ' . __('FAILED', 'honeill-update-log');
        }
        return $line;
    }

    private static function site_name(): string
    {
        $name = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        return $name !== '' ? $name : (string) wp_parse_url(home_url(), PHP_URL_HOST);
    }

    /**
     * Send to every configured channel.
     *
     * @param string[] $lines
     * @return array{sent:int,failed:int} how many channels accepted and refused the message
     */
    public static function send(string $subject, array $lines): array
    {
        $link = admin_url('tools.php?page=' . Honeill_Update_Log::PAGE);
        $body = $subject . "\n\n" . implode("\n", $lines) . "\n\n" . $link;
        $sent   = 0;
        $failed = 0;

        $to = self::recipients();
        if ($to) {
            /* translators: %s: subject line. */
            $ok = wp_mail($to, sprintf(__('[Honeill Update Log] %s', 'honeill-update-log'), $subject), $body);
            if ($ok) {
                $sent++;
                Honeill_Update_Log_Logger::info('email_sent', __('Alert email sent.', 'honeill-update-log'), array('recipients' => count($to), 'lines' => count($lines)));
            } else {
                $failed++;
                Honeill_Update_Log_Logger::error('email_failed', __('The alert email couldn\'t be sent. WordPress\'s mail settings may need an SMTP plugin; check that other site emails arrive.', 'honeill-update-log'), array('recipients' => count($to)));
            }
        }

        $url = self::webhook();
        if ($url !== '') {
            $response = wp_safe_remote_post($url, array(
                'timeout' => 5,
                'headers' => array('Content-Type' => 'application/json'),
                // "text" for Slack and most services, "content" for Discord. Plugin and user names come from
                // outside, so they must never ping a channel: Slack's control characters are escaped and
                // Discord is told to ignore every mention.
                'body'    => (string) wp_json_encode(array(
                    'text'             => strtr($body, array('&' => '&amp;', '<' => '&lt;', '>' => '&gt;')),
                    'content'          => function_exists('mb_strcut') ? mb_strcut($body, 0, 1900, 'UTF-8') : substr($body, 0, 1900),
                    'allowed_mentions' => array('parse' => array()),
                )),
            ));
            $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            if ($code >= 200 && $code < 300) {
                $sent++;
                Honeill_Update_Log_Logger::info('webhook_sent', __('Alert webhook sent.', 'honeill-update-log'), array('status' => $code));
            } else {
                $failed++;
                Honeill_Update_Log_Logger::error('webhook_failed', __('The alert webhook was refused or couldn\'t be reached. Check the webhook address in Settings.', 'honeill-update-log'), array(
                    'status' => $code,
                    'error'  => is_wp_error($response) ? $response->get_error_message() : '',
                ));
            }
        }

        return array('sent' => $sent, 'failed' => $failed);
    }

    public static function sync_schedule(): void
    {
        $scheduled = wp_next_scheduled(self::CRON_WEEKLY);
        if (get_option(self::OPT_WEEKLY) === '1' && !$scheduled) {
            // Monday 08:00 in the site's own time zone, not the server's UTC.
            $next = (new DateTimeImmutable('next monday 08:00', wp_timezone()))->getTimestamp();
            wp_schedule_event($next, 'weekly', self::CRON_WEEKLY);
        } elseif (get_option(self::OPT_WEEKLY) !== '1' && $scheduled) {
            wp_clear_scheduled_hook(self::CRON_WEEKLY);
        }
    }

    /** The weekly summary email: everything from the last 7 days, or nothing if nothing changed. */
    public static function send_weekly(): void
    {
        $filters = Honeill_Update_Log::clean_filters(array('from' => wp_date('Y-m-d', time() - WEEK_IN_SECONDS))); // the filters take the site's local dates
        $result  = Honeill_Update_Log::query($filters, 100);
        if (empty($result['rows'])) {
            Honeill_Update_Log_Logger::info('weekly_skipped', __('No changes in the last week, so no summary was sent.', 'honeill-update-log'));
            return;
        }
        $lines = array();
        foreach ($result['rows'] as $row) {
            $lines[] = wp_date('j M H:i', strtotime($row->logged_at . ' UTC')) . '  ' . self::line((array) $row);
        }
        if ($result['total'] > count($lines)) {
            /* translators: %d: number of further entries. */
            $lines[] = sprintf(__('…and %d more.', 'honeill-update-log'), $result['total'] - count($lines));
        }
        $to = self::recipients();
        if (!$to) {
            return;
        }
        /* translators: 1: number of changes, 2: site name. */
        $subject = sprintf(_n('%1$d change on %2$s this week', '%1$d changes on %2$s this week', (int) $result['total'], 'honeill-update-log'), (int) $result['total'], self::site_name());
        /* translators: %s: subject line. */
        $ok = wp_mail($to, sprintf(__('[Honeill Update Log] %s', 'honeill-update-log'), $subject), $subject . "\n\n" . implode("\n", $lines) . "\n\n" . admin_url('tools.php?page=' . Honeill_Update_Log::PAGE));
        if ($ok) {
            Honeill_Update_Log_Logger::info('weekly_sent', __('Weekly summary sent.', 'honeill-update-log'), array('entries' => (int) $result['total']));
        } else {
            Honeill_Update_Log_Logger::error('weekly_failed', __('The weekly summary email couldn\'t be sent. Check that other site emails arrive.', 'honeill-update-log'));
        }
    }
}
