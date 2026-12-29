<?php
/**
 * Alerts for HONeill Update Log: an email and/or webhook message when something changes, batched
 * so one bulk update sends one message, plus an optional weekly summary email.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_UL_Notifications
{
    const OPT_MODE = 'honeill_ul_notify';          // off | failures | all
    const OPT_EMAILS = 'honeill_ul_notify_emails';   // comma-separated
    const OPT_WEBHOOK = 'honeill_ul_notify_webhook';  // https URL (Slack, Discord or anything that accepts JSON)
    const OPT_WEEKLY = 'honeill_ul_weekly';          // '1' or ''
    const OPT_WEEKLY_SINCE = 'honeill_ul_weekly_since'; // up to when (UTC) the last summary went
    const CRON_WEEKLY = 'honeill_ul_weekly_summary';
    const CRON_SEND = 'honeill_ul_send_alert';
    const RETRY_DELAYS = array(5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS);

    /** @var array<int,array<string,mixed>> entries logged during this request, waiting to be sent */
    private static $pending = array();

    public static function boot(): void
    {
        add_action('honeill_ul_logged', array(__CLASS__, 'queue'));
        add_action(self::CRON_WEEKLY, array(__CLASS__, 'send_weekly'));
        add_action(self::CRON_SEND, array(__CLASS__, 'deliver'));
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

    /** @return string[] what stands in the list that isn't an email address, as it was typed */
    public static function refused_emails(string $list): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;]+/', $list)), static function (string $part): bool {
            return (bool) array_filter(preg_split('/\s+/', $part, -1, PREG_SPLIT_NO_EMPTY), static function (string $email): bool {
                return !is_email(sanitize_email($email));
            });
        }));
    }

    /** Only https URLs are accepted; anything else counts as no webhook. */
    public static function clean_webhook(string $url): string
    {
        $url = esc_url_raw(trim($url), array('https'));
        return stripos($url, 'https://') === 0 && wp_http_validate_url($url) ? $url : '';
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

    /**
     * At the end of the request, hand the batch to WP-Cron so nobody waits for the mail server or
     * the webhook. Already inside cron (automatic updates) it is sent straight away, and so is a
     * change to this plugin itself: once it is deactivated or deleted, nothing would send it later.
     */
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

        $job = array(
            'id' => wp_generate_uuid4(),
            'subject' => $subject,
            'lines' => array_map(array(__CLASS__, 'line'), $entries),
            'channels' => array('email', 'webhook'),
            'attempt' => 1,
        );
        $own = plugin_basename(dirname(__DIR__) . '/honeill-update-log.php');
        $about_self = in_array($own, array_column($entries, 'item_slug'), true);
        if ($about_self || wp_doing_cron() || !wp_schedule_single_event(time(), self::CRON_SEND, array($job))) {
            self::deliver($job);
            return;
        }
        if (!defined('DISABLE_WP_CRON') && !defined('ALTERNATE_WP_CRON') && function_exists('spawn_cron')) {
            spawn_cron(); // a non-blocking request that runs the queue now rather than on the next visit
        }
    }

    /**
     * Send one queued alert. Channels that fail are tried again later (5 minutes, 30 minutes, then
     * 2 hours); only channels that failed are retried, so nobody gets the same email twice.
     *
     * @param array<string,mixed> $job
     */
    public static function deliver($job): void
    {
        if (!is_array($job) || empty($job['subject']) || empty($job['lines']) || self::mode() === 'off') {
            return; // switching alerts off also stops any still waiting to be sent or retried
        }
        $attempt = max(1, (int) ($job['attempt'] ?? 1));
        $final = $attempt > count(self::RETRY_DELAYS);
        $channels = array_values(array_intersect((array) ($job['channels'] ?? array()), array('email', 'webhook')));
        $result = self::send((string) $job['subject'], array_map('strval', (array) $job['lines']), $channels, $final);
        if (!$result['failed_channels'] || $final) {
            return;
        }
        $job['channels'] = $result['failed_channels'];
        $job['attempt'] = $attempt + 1;
        $when = time() + self::RETRY_DELAYS[$attempt - 1];
        wp_schedule_single_event($when, self::CRON_SEND, array($job));
        Honeill_UL_Logger::warning('alert_retry', __('An alert couldn\'t be sent, so it will be tried again.', 'honeill-update-log'), array('channels' => $job['channels'], 'attempt' => $attempt, 'next_try' => gmdate('Y-m-d H:i:s', $when) . ' UTC'));
    }

    /** How many alerts have waited more than an hour past their time: WP-Cron isn't running. */
    public static function overdue(): int
    {
        $overdue = 0;
        foreach ((array) _get_cron_array() as $time => $hooks) {
            if ((int) $time < time() - HOUR_IN_SECONDS && !empty($hooks[self::CRON_SEND])) {
                $overdue += count($hooks[self::CRON_SEND]);
            }
        }
        return $overdue;
    }

    /** One readable line, e.g. "Updated Yoast SEO (plugin) 26.4 → 26.5, by Hayden" or "… FAILED". */
    public static function line(array $entry): string
    {
        $events = Honeill_UL::events();
        $types = Honeill_UL::types();
        $line = ($events[$entry['event']] ?? $entry['event']) . ' ' . $entry['item_name'];
        if (!in_array($entry['event'], array('cleared'), true) && $entry['item_type'] !== 'core' && isset($types[$entry['item_type']])) {
            $line .= ' (' . $types[$entry['item_type']] . ')';
        }
        $versions = Honeill_UL::version_label((string) $entry['version_from'], (string) $entry['version_to']);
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
     * Send to every configured channel (or just the ones given). A failure that will be retried is
     * recorded as a warning; the last try, and a test, as an error.
     *
     * @param string[] $lines
     * @param string[] $channels
     * @return array{sent:int,failed:int,failed_channels:string[]} how many channels accepted and refused the message
     */
    public static function send(string $subject, array $lines, array $channels = array('email', 'webhook'), bool $final = true): array
    {
        $link = admin_url('tools.php?page=' . Honeill_UL::PAGE);
        $body = $subject . "\n\n" . implode("\n", $lines) . "\n\n" . $link;
        $sent = 0;
        $failed = array();
        $fail_level = $final ? Honeill_UL_Logger::ERROR : Honeill_UL_Logger::WARNING;

        $to = in_array('email', $channels, true) ? self::recipients() : array();
        if ($to) {
            /* translators: %s: subject line. */
            $ok = wp_mail($to, sprintf(__('[HONeill Update Log] %s', 'honeill-update-log'), $subject), $body);
            if ($ok) {
                $sent++;
                Honeill_UL_Logger::info('email_sent', __('Alert email sent.', 'honeill-update-log'), array('recipients' => count($to), 'lines' => count($lines)));
            } else {
                $failed[] = 'email';
                Honeill_UL_Logger::log($fail_level, 'email_failed', __('The alert email couldn\'t be sent. WordPress\'s mail settings may need an SMTP plugin; check that other site emails arrive.', 'honeill-update-log'), array('recipients' => count($to)));
            }
        }

        $url = in_array('webhook', $channels, true) ? self::webhook() : '';
        if ($url !== '') {
            $response = wp_safe_remote_post($url, array(
                'timeout' => 5,
                'headers' => array('Content-Type' => 'application/json'),
                // "text" for Slack and most services, "content" for Discord. Plugin and user names come from
                // outside, so they must never ping a channel: Slack's control characters are escaped and
                // Discord is told to ignore every mention.
                'body' => (string) wp_json_encode(array(
                    'text' => strtr($body, array('&' => '&amp;', '<' => '&lt;', '>' => '&gt;')),
                    'content' => function_exists('mb_strcut') ? mb_strcut($body, 0, 1900, 'UTF-8') : substr($body, 0, 1900),
                    'allowed_mentions' => array('parse' => array()),
                )),
            ));
            $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            if ($code >= 200 && $code < 300) {
                $sent++;
                Honeill_UL_Logger::info('webhook_sent', __('Alert webhook sent.', 'honeill-update-log'), array('status' => $code));
            } else {
                $failed[] = 'webhook';
                Honeill_UL_Logger::log($fail_level, 'webhook_failed', __('The alert webhook was refused or couldn\'t be reached. Check the webhook address in Settings.', 'honeill-update-log'), array(
                    'status' => $code,
                    'error' => is_wp_error($response) ? $response->get_error_message() : '',
                ));
            }
        }

        return array('sent' => $sent, 'failed' => count($failed), 'failed_channels' => $failed);
    }

    /**
     * One event at a time, each for the next Monday 08:00 in the site's own time zone. A repeating
     * weekly event would drift by an hour at every clock change, so 1.6.0's is replaced.
     */
    public static function sync_schedule(): void
    {
        $event = wp_get_scheduled_event(self::CRON_WEEKLY);
        if ($event && (get_option(self::OPT_WEEKLY) !== '1' || $event->schedule !== false)) {
            wp_clear_scheduled_hook(self::CRON_WEEKLY);
            $event = false;
        }
        if (get_option(self::OPT_WEEKLY) === '1' && !$event) {
            wp_schedule_single_event(self::next_monday(), self::CRON_WEEKLY);
        }
    }

    public static function next_monday(?int $now = null): int
    {
        $now = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(wp_timezone());
        // On a Monday, 'next monday' is a week away. Eight hours earlier it is still Sunday, so 08:00 that day counts.
        return $now->modify('-8 hours')->modify('next monday 08:00')->getTimestamp();
    }

    /**
     * The weekly summary email, or nothing if nothing changed. It starts where the last one stopped (the first one, seven
     * days ago): one that goes out late, because nobody visited the site, leaves nothing out, and the next repeats nothing.
     */
    public static function send_weekly(): void
    {
        if (get_option(self::OPT_WEEKLY) !== '1') {
            return;
        }
        self::sync_schedule(); // book next week's before sending this one
        $now = gmdate('Y-m-d H:i:s');
        $filters = Honeill_UL::clean_filters(array());
        $filters['since'] = (string) get_option(self::OPT_WEEKLY_SINCE, '') ?: gmdate('Y-m-d H:i:s', time() - WEEK_IN_SECONDS);
        $result = Honeill_UL::query($filters, 100);
        if (empty($result['rows'])) {
            update_option(self::OPT_WEEKLY_SINCE, $now, false);
            Honeill_UL_Logger::info('weekly_skipped', __('Nothing has changed since the last weekly summary, so none was sent.', 'honeill-update-log'));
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
        $ok = wp_mail($to, sprintf(__('[HONeill Update Log] %s', 'honeill-update-log'), $subject), $subject . "\n\n" . implode("\n", $lines) . "\n\n" . admin_url('tools.php?page=' . Honeill_UL::PAGE));
        if ($ok) {
            update_option(self::OPT_WEEKLY_SINCE, $now, false);
            Honeill_UL_Logger::info('weekly_sent', __('Weekly summary sent.', 'honeill-update-log'), array('entries' => (int) $result['total']));
        } else {
            Honeill_UL_Logger::error('weekly_failed', __('The weekly summary email couldn\'t be sent. Check that other site emails arrive.', 'honeill-update-log'));
        }
    }
}
