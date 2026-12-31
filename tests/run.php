<?php
/**
 * Logic checks for the parts of the plugin that don't need a WordPress install.
 * WordPress functions are replaced by small stand-ins below. Run: php tests/run.php
 */

define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);
define('WEEK_IN_SECONDS', 604800);

$GLOBALS['actions'] = array();
$GLOBALS['options'] = array('honeill_ul_log_db' => '1', 'admin_email' => 'owner@example.com', 'blogname' => 'Test Site');
$GLOBALS['mails'] = array();
$GLOBALS['posts'] = array();
function add_action($hook, $cb = null) { $GLOBALS['actions'][$hook][] = $cb; }
function do_action($hook, ...$args) { foreach ($GLOBALS['actions'][$hook] ?? array() as $cb) { $cb(...$args); } }
function add_filter(...$a) {}
function apply_filters($hook, $value) { return $value; }
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function update_option($k, $v) { $GLOBALS['options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['options'][$k]); return true; }
function get_bloginfo($k) { return $k === 'name' ? $GLOBALS['options']['blogname'] : '7.2'; }
function wp_specialchars_decode($s) { return $s; }
function home_url() { return 'https://example.com'; }
function admin_url($p = '') { return 'https://example.com/wp-admin/' . $p; }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function _n($a, $b, $n) { return $n === 1 ? $a : $b; }
function sanitize_email($e) { return trim((string) $e); }
function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
function esc_url_raw($u, $protocols = null) { $scheme = strtolower((string) parse_url((string) $u, PHP_URL_SCHEME)); return $protocols && strpos($u, '//') !== 0 && !in_array($scheme, $protocols, true) ? '' : (string) $u; } // "//host" passes, as in WordPress
function wp_http_validate_url($u) { return parse_url($u, PHP_URL_HOST) && !preg_match('#//(localhost|127\.|10\.)#', $u) ? $u : false; }
function wp_mail($to, $subject, $body) { $GLOBALS['mails'][] = compact('to', 'subject', 'body'); return empty($GLOBALS['mail_fails']); }
function wp_safe_remote_post($url, $args) { $GLOBALS['posts'][] = array('url' => $url) + $args; return array('response' => array('code' => $GLOBALS['webhook_status'])); }
function wp_remote_retrieve_response_code($r) { return $r['response']['code']; }
final class WP_Error { private $c; public function __construct($c = '') { $this->c = $c; } public function get_error_code() { return $this->c; } public function get_error_message() { return $this->c; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function wp_hash($s) { return hash('sha256', 'salt' . $s); }
$GLOBALS['cron'] = array();
$GLOBALS['in_cron'] = false;
$GLOBALS['webhook_status'] = 200;
function wp_next_scheduled() { return false; }
function wp_schedule_event($time, $recurrence, $hook) { $GLOBALS['repeating'][$hook] = $recurrence; return true; }
function wp_schedule_single_event($time, $hook, $args = array()) { $GLOBALS['cron'][] = compact('time', 'hook', 'args'); return true; }
$GLOBALS['event'] = false;
$GLOBALS['cleared'] = array();
function wp_clear_scheduled_hook($hook = '') { $GLOBALS['cleared'][] = $hook; return 0; }
function wp_get_scheduled_event() { return $GLOBALS['event']; }
function _get_cron_array() { return array(); }
function wp_doing_cron() { return $GLOBALS['in_cron']; }
function spawn_cron() { $GLOBALS['spawned'] = true; }
function wp_generate_uuid4() { return uniqid('', true); }
function plugin_basename($f) { return basename(dirname($f)) . '/' . basename($f); }
function wp_timezone() { return new DateTimeZone('Europe/London'); }
function wp_date($format, $time) { return (new DateTimeImmutable('@' . $time))->setTimezone(wp_timezone())->format($format); }
function current_time() { return '2026-12-11 21:00:00'; }
function get_current_user_id() { return 0; }
final class Fake_WPDB
{
    public $prefix = 'wp_';
    public $rows = array();
    public $insert_id = 0;
    public $last_error = '';
    public $fail = false;
    public $missing = false;
    public function get_charset_collate() { return ''; }
    public $show_errors = true;
    public $printed = 0; // how often WordPress would have put an error on the page
    public function hide_errors() { return $this->show_errors(false); }
    public function show_errors($show = true) { $was = $this->show_errors; $this->show_errors = $show; return $was; }
    public function esc_like($s) { return $s; }
    public function get_var($sql) { $this->last_error = ''; return $this->missing ? null : 'WP_honeill_ul_entries'; } // as WordPress does, a query clears the error before it. And the name comes in another case, as a Windows server's can
    /** @var array<int,mixed> What the last query was given, and what it finds. */
    public $given = array();
    public $found = array();
    public function prepare($sql, ...$args) { $this->given = isset($args[0]) && is_array($args[0]) ? $args[0] : $args; return $sql; }
    public function get_results($sql) { return $this->found; }
    public function get_row($sql) { $log = array_filter($this->rows, function ($r) { return $r['table'] === 'wp_honeill_ul_entries'; }); return (object) array('total' => count($log), 'failed' => count(array_filter($log, function ($r) { return empty($r['success']); }))); }
    public function insert($table, $data) { if (($this->missing || $this->fail) && $table === 'wp_honeill_ul_entries') { $this->last_error = $this->missing ? "Table 'wp_honeill_ul_entries' doesn't exist" : 'Table is full'; $this->printed += (int) $this->show_errors; return false; } $this->rows[] = array('table' => $table) + $data; $this->insert_id = count($this->rows); return 1; }
}
$GLOBALS['wpdb'] = new Fake_WPDB();
function register_activation_hook(...$a) {}
function register_deactivation_hook(...$a) {}
function __($s) { return $s; }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function absint($n) { return abs((int) $n); }
function wp_check_invalid_utf8($s) { return mb_check_encoding($s, 'UTF-8') ? $s : ''; }
function get_gmt_from_date($local) { return gmdate('Y-m-d H:i:s', strtotime($local . ' Europe/London')); }

final class Honeill_UL_Telemetry
{
    public static function boot(...$a) {}
}

function do_action_deprecated($hook, $args, $version, $replacement = '') { do_action($hook, ...$args); }
function apply_filters_deprecated($hook, $args, $version, $replacement = '') { return $args[0]; }

// The plugin's files are loaded by hand, so the stand-in telemetry class above is used and nothing boots twice.
$main = dirname(__DIR__) . '/honeill-update-log.php';
define('HONEILL_UL_VERSION', preg_match('/^ \* Version: (\S+)$/m', (string) file_get_contents($main), $m) ? $m[1] : '');
define('HONEILL_UL_FILE', $main);
foreach (array('capture', 'query', 'privacy', 'admin', 'health', 'export', 'core', 'logger', 'notifications', 'deprecated') as $honeill_ul_file) {
    require dirname(__DIR__) . '/includes/' . $honeill_ul_file . '.php';
}
Honeill_UL_Notifications::boot();
function honeill_ul_upgrade() { $GLOBALS['upgraded'][] = $GLOBALS['dbdelta'] ?? 0; } // the one-time upgrade has its own checks (tests/upgrade.php)

$failures = 0;
function check(string $name, $actual, $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "ok   {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL {$name}\n     expected: " . var_export($expected, true) . "\n     actual:   " . var_export($actual, true) . "\n";
}

$L = 'Honeill_UL';

// Filters: unknown values are dropped, dates must be YYYY-MM-DD.
check('filters drop unknown values', $L::clean_filters(array('event' => 'hack', 'type' => 'core', 'user' => '7', 'from' => '2026-12-01', 'to' => 'yesterday', 'search' => '<b>Yoast</b>')), array('event' => '', 'type' => 'core', 'user' => 7, 'from' => '2026-12-01', 'to' => '', 'search' => 'Yoast'));

// WHERE clause: fixed fragments, values as placeholders, local dates converted to UTC (London is UTC+1 in June).
list($where, $values) = $L::build_where($L::clean_filters(array('event' => 'update', 'from' => '2026-06-01', 'search' => 'x')), '%x%');
check('where clause uses placeholders only', $where, '1=1 AND event = %s AND logged_at >= %s AND (item_name LIKE %s OR item_slug LIKE %s)');
check('where values in order, date in UTC', $values, array('update', '2026-05-31 23:00:00', '%x%', '%x%'));
check('no filters, no conditions', $L::build_where($L::clean_filters(array())), array('1=1', array()));

// Version labels.
check('update label', $L::version_label('1.2.0', '1.3.0'), '1.2.0 → 1.3.0');
check('install label', $L::version_label('', '1.3.0'), '1.3.0');
check('failed update label', $L::version_label('1.2.0', ''), '1.2.0');
check('no version', $L::version_label('', ''), '—');

// CSV formula injection.
check('formula is neutralised', $L::csv_safe('=HYPERLINK("x")'), "'=HYPERLINK(\"x\")");
check('tab prefix is neutralised', $L::csv_safe("\tcmd"), "'\tcmd");
check('plain text is untouched', $L::csv_safe('Yoast SEO'), 'Yoast SEO');

// Over-long values are trimmed rather than rejected.
check('long values are trimmed to fit', mb_strlen($L::fit(str_repeat('é', 300), 191)), 191);

// Upgrader context.
check('bulk plugin update', array($L::hook_type(array('plugins' => array('a/a.php'), 'plugin' => 'a/a.php')), $L::extract_items(array('plugins' => array('a/a.php', 'b/b.php')), 'plugin')), array('plugin', array('a/a.php', 'b/b.php')));
check('single theme update', array($L::hook_type(array('type' => 'theme', 'theme' => 'twentytwentyfive')), $L::extract_items(array('theme' => 'twentytwentyfive'), 'theme')), array('theme', array('twentytwentyfive')));
check('core and translations are not plugin/theme events', array($L::hook_type(array('type' => 'core')), $L::hook_type(array('type' => 'translation'))), array('', ''));

// --- Recording a change: the row is written and the honeill_ul_logged action fires. -----------
$insert = new ReflectionMethod($L, 'insert');
$insert->setAccessible(true);
$GLOBALS['options']['honeill_ul_notify'] = 'off';
$seen = array();
add_action('honeill_ul_logged', function ($entry) use (&$seen) { $seen[] = $entry; });
$insert->invoke(null, 'update', 'plugin', 'Yoast SEO', 'wordpress-seo/wp-seo.php', '26.4', '26.5', true);
check('a recorded change fires honeill_ul_logged once', count($seen), 1);
check('with the row\'s columns plus its id', array_keys($seen[0]), array('logged_at', 'event', 'item_type', 'item_name', 'item_slug', 'version_from', 'version_to', 'success', 'user_id', 'user_name', 'id'));
$GLOBALS['wpdb']->fail = true;
$insert->invoke(null, 'update', 'plugin', 'Broken', 'broken/broken.php', '1', '2', true);
$GLOBALS['wpdb']->fail = false;
$diag = array_values(array_filter($GLOBALS['wpdb']->rows, function ($r) { return $r['table'] === 'wp_honeill_ul_log'; }));
check('a failed write is recorded in Diagnostics, with the database error', array(count($seen), $diag[0]['code'] ?? '', strpos($diag[0]['context'] ?? '', 'Table is full') !== false), array(1, 'insert_failed', true));
check('and not on the page, where it would spoil another plugin\'s activation', array($GLOBALS['wpdb']->printed, $GLOBALS['wpdb']->show_errors), array(0, true));

// --- A site that has never made its table (on a network, one whose dashboard hasn't been opened): made on its first change. ---
unset($GLOBALS['options']['honeill_ul_db_version']);
$GLOBALS['wpdb']->missing = true;
$GLOBALS['dbdelta'] = 0;
$GLOBALS['upgraded'] = array();
$GLOBALS['repeating'] = array();
$insert->invoke(null, 'activate', 'plugin', 'Hello Dolly', 'hello.php', '', '1.7.2', true);
check('a change on a site with no table yet makes the table and is recorded', array(count($seen), $seen[1]['item_name'] ?? '', $GLOBALS['dbdelta'], get_option('honeill_ul_db_version')), array(2, 'Hello Dolly', 1, '3'));
check('and books the daily clean-up, or its entries would outlive the retention settings', $GLOBALS['repeating']['honeill_ul_prune'] ?? '', 'daily');
check('after the one-time upgrade, or a log still under its earlier name would be left behind', $GLOBALS['upgraded'], array(0));
$GLOBALS['wpdb']->fail = true;
$insert->invoke(null, 'activate', 'plugin', 'Another', 'another.php', '', '1', true);
$GLOBALS['wpdb']->fail = false;
check('once the table is made, a failed write does not try to make it again', array(count($seen), $GLOBALS['dbdelta']), array(2, 1));

// --- A database user who may not make tables: Diagnostics has the reason, as Site Health promises. ---
unset($GLOBALS['options']['honeill_ul_db_version']);
$GLOBALS['wpdb']->missing = true;
$GLOBALS['dbdelta_error'] = 'CREATE command denied';
$insert->invoke(null, 'activate', 'plugin', 'Third', 'third.php', '', '1', true);
unset($GLOBALS['dbdelta_error']);
$GLOBALS['dbdelta'] = 1;
$diag = array_values(array_filter($GLOBALS['wpdb']->rows, function ($r) { return ($r['code'] ?? '') === 'table_missing'; }));
check('a table that can\'t be made is recorded with the database error', array(count($diag), strpos($diag[0]['context'] ?? '', 'CREATE command denied') !== false), array(1, true));
$none = new ReflectionMethod($L, 'none');
$none->setAccessible(true);
$refused = $none->invoke(null, 'No events logged yet.');
$GLOBALS['options']['honeill_ul_db_version'] = '3';
check('and the log\'s screen says so instead of "no events"', array(strpos($refused, 'couldn\'t be created') !== false, $none->invoke(null, 'No events logged yet.')), array(true, 'No events logged yet.'));

// --- Deactivated, uninstalled and deleted in one request, as WP-CLI does: the table that was just removed is not made again. ---
unset($GLOBALS['options']['honeill_ul_db_version']);
$GLOBALS['wpdb']->missing = true;
$GLOBALS['honeill_ul_uninstalled'] = true;
$rows = count($GLOBALS['wpdb']->rows);
$insert->invoke(null, 'delete', 'plugin', 'HONeill Update Log', 'honeill-update-log/honeill-update-log.php', '', '1', true);
check('once uninstalled, the plugin logs nothing more and makes no table', array(count($GLOBALS['wpdb']->rows) - $rows, $GLOBALS['dbdelta']), array(0, 1));
check('uninstall.php says that it has run', strpos((string) file_get_contents(dirname(__DIR__) . '/uninstall.php'), "\$GLOBALS['honeill_ul_uninstalled'] = true;") !== false, true);
unset($GLOBALS['honeill_ul_uninstalled']);
$GLOBALS['wpdb']->missing = false;
$GLOBALS['options']['honeill_ul_db_version'] = '3';

// --- Uploading something already installed: WordPress's "replace?" pause isn't a failed install. ---
$on_install = new ReflectionMethod($L, 'on_install');
$on_install->setAccessible(true);
$before = count($seen);
$upgrader = (object) array('skin' => (object) array('result' => new WP_Error('folder_exists')), 'new_plugin_data' => array('Name' => 'HONeill Update Log'));
$on_install->invoke(null, $upgrader, 'plugin');
check('the "replace current with uploaded?" step is not logged as a failed install', count($seen), $before);
$upgrader->skin->result = new WP_Error('incompatible_archive');
$on_install->invoke(null, $upgrader, 'plugin');
check('a genuinely failed install still is', array(count($seen), $seen[count($seen) - 1]['success'] ?? null), array($before + 1, 0));

// --- Alerts. ----------------------------------------------------------------------------------------
$N = 'Honeill_UL_Notifications';
check('email lists are tidied: invalid dropped, duplicates removed', $N::parse_emails('a@example.com, nope, A@example.com; b@example.com'), array('a@example.com', 'b@example.com'));
check('what isn\'t an email address is named as it was typed', $N::refused_emails('bob at example, a@example.com;b@example.com c@example.com , nope'), array('bob at example', 'nope'));
check('a list of good addresses, or an empty one, has nothing to name', array($N::refused_emails('a@example.com, b@example.com c@example.com;'), $N::refused_emails('')), array(array(), array()));
check('an empty list falls back to the admin email', $N::recipients(), array('owner@example.com'));
check('only https webhooks are accepted', array($N::clean_webhook('https://hooks.slack.com/services/T/B/x'), $N::clean_webhook('http://hooks.slack.com/x'), $N::clean_webhook('javascript:alert(1)'), $N::clean_webhook('//example.com/hook')), array('https://hooks.slack.com/services/T/B/x', '', '', ''));
$row = array('event' => 'update', 'item_type' => 'plugin', 'item_name' => 'Yoast SEO', 'version_from' => '26.4', 'version_to' => '26.5', 'user_name' => 'Hayden', 'success' => 1);
check('a readable alert line', $N::line($row), 'Updated Yoast SEO (Plugin) 26.4 → 26.5, by Hayden');
check('failures say so', $N::line(array('success' => 0, 'event' => 'install', 'version_to' => '', 'version_from' => '') + $row), 'Installed Yoast SEO (Plugin), by Hayden — FAILED');
check('core updates read naturally', $N::line(array('item_type' => 'core', 'item_name' => 'WordPress') + $row), 'Updated WordPress 26.4 → 26.5, by Hayden');

$GLOBALS['actions']['shutdown'] = array();
$GLOBALS['options']['honeill_ul_notify'] = 'failures';
$N::queue($row);
check('"failed only": a successful update sends nothing', count($GLOBALS['actions']['shutdown']), 0);
$GLOBALS['options']['honeill_ul_notify'] = 'all';
$GLOBALS['options']['honeill_ul_notify_webhook'] = 'https://hooks.slack.com/services/T/B/secret';
$N::queue($row);
$N::queue(array('item_name' => 'Akismet', 'success' => 0) + $row);
do_action('shutdown');
check('alerts are not sent during the request', array(count($GLOBALS['mails']), count($GLOBALS['posts'])), array(0, 0));
check('…but queued as ONE background job, and cron is nudged', array(count($GLOBALS['cron']), $GLOBALS['cron'][0]['hook'] ?? '', !empty($GLOBALS['spawned'])), array(1, 'honeill_ul_send_alert', true));
$job = $GLOBALS['cron'][0]['args'][0];
$GLOBALS['cron'] = array();
$N::deliver($job);
check('a bulk update sends ONE email', count($GLOBALS['mails']), 1);
check('…listing every change', substr_count($GLOBALS['mails'][0]['body'], "\n") >= 3 && strpos($GLOBALS['mails'][0]['body'], 'Akismet') !== false, true);
check('…with a subject that leads with the failure', $GLOBALS['mails'][0]['subject'], '[HONeill Update Log] 1 change failed on Test Site');
check('and ONE webhook post, in Slack and Discord formats', array(count($GLOBALS['posts']), array_keys(json_decode($GLOBALS['posts'][0]['body'], true))), array(1, array('text', 'content', 'allowed_mentions')));
$hook = json_decode($GLOBALS['posts'][0]['body'], true);
check('the webhook never pings anyone on Discord', $hook['allowed_mentions'], array('parse' => array()));
$N::send('Test', array('Updated <!channel> Evil (plugin), by @everyone'));
$hook = json_decode(end($GLOBALS['posts'])['body'], true);
check('a plugin name can\'t ping a Slack channel', strpos($hook['text'], '<!channel>') === false && strpos($hook['text'], '&lt;!channel&gt;') !== false, true);
// Retries: only the channel that failed is tried again, and the last try gives up.
$GLOBALS['mails'] = array();
$GLOBALS['posts'] = array();
$GLOBALS['webhook_status'] = 500;
$N::deliver($job);
check('a refused webhook is retried, the delivered email isn\'t resent', array(count($GLOBALS['cron']), $GLOBALS['cron'][0]['args'][0]['channels'] ?? null, $GLOBALS['cron'][0]['args'][0]['attempt'] ?? null), array(1, array('webhook'), 2));
check('…5 minutes later', $GLOBALS['cron'][0]['time'] - time() >= 299 && $GLOBALS['cron'][0]['time'] - time() <= 301, true);
$retry = $GLOBALS['cron'][0]['args'][0];
$GLOBALS['cron'] = array();
$GLOBALS['mails'] = array();
$N::deliver($retry);
check('the retry sends only the webhook', array(count($GLOBALS['mails']), count($GLOBALS['posts'])), array(0, 2));
$GLOBALS['cron'] = array();
$N::deliver(array('attempt' => 4) + $retry);
check('after the fourth try it gives up', count($GLOBALS['cron']), 0);
$GLOBALS['webhook_status'] = 200;
$GLOBALS['options']['honeill_ul_notify'] = 'off';
$GLOBALS['mails'] = array();
$GLOBALS['posts'] = array();
$N::deliver($job);
check('switching alerts off drops alerts still waiting to be sent or retried', array(count($GLOBALS['mails']), count($GLOBALS['posts']), count($GLOBALS['cron'])), array(0, 0, 0));
$GLOBALS['options']['honeill_ul_notify'] = 'all';

// Changes to this plugin itself (deactivating or deleting it) can't wait for a cron that won't run.
$GLOBALS['mails'] = array();
$N::queue(array('event' => 'deactivate', 'item_slug' => basename(dirname(__DIR__)) . '/honeill-update-log.php', 'item_name' => 'HONeill Update Log') + $row);
do_action('shutdown');
check('deactivating Update Log itself alerts straight away', array(count($GLOBALS['mails']), count($GLOBALS['cron'])), array(1, 0));
$GLOBALS['mails'] = array();
$GLOBALS['in_cron'] = true;
$N::queue($row);
do_action('shutdown');
$GLOBALS['in_cron'] = false;
check('inside cron (automatic updates) alerts go straight away', array(count($GLOBALS['mails']), count($GLOBALS['cron'])), array(1, 0));

// Weekly summary: Monday 08:00 London time on both sides of a clock change.
check('next Monday 08:00 in winter (GMT)', gmdate('Y-m-d H:i', $N::next_monday(strtotime('2026-12-14 08:00:30 UTC'))), '2026-12-21 08:00');
check('next Monday 08:00 in summer (BST)', gmdate('Y-m-d H:i', $N::next_monday(strtotime('2027-03-24 12:00 UTC'))), '2027-03-29 07:00');
check('a summary switched on before 08:00 on a Monday goes out that day', gmdate('Y-m-d H:i', $N::next_monday(strtotime('2026-12-21 07:59:59 UTC'))), '2026-12-21 08:00');
check('…by the site\'s clock, when it is still Sunday in UTC', gmdate('Y-m-d H:i', $N::next_monday(strtotime('2027-06-06 23:15 UTC'))), '2027-06-07 07:00');
check('…and from 08:00 on it is the next week\'s', gmdate('Y-m-d H:i', $N::next_monday(strtotime('2026-12-21 08:00 UTC'))), '2026-12-28 08:00');

// Upgrading from 1.6.0: its repeating weekly event is swapped for one booked Monday 8am at a time.
$GLOBALS['options']['honeill_ul_weekly'] = '1';
$GLOBALS['event'] = (object) array('schedule' => 'weekly', 'timestamp' => time());
$GLOBALS['cron'] = array();
$N::sync_schedule();
check('the old repeating weekly summary is replaced by a single Monday booking', array($GLOBALS['cleared'], count($GLOBALS['cron']), $GLOBALS['cron'][0]['hook'] ?? ''), array(array('honeill_ul_weekly_summary'), 1, 'honeill_ul_weekly_summary'));
$GLOBALS['event'] = (object) array('schedule' => false, 'timestamp' => time());
$GLOBALS['cleared'] = array();
$GLOBALS['cron'] = array();
$N::sync_schedule();
check('an existing single booking is left alone', array($GLOBALS['cleared'], count($GLOBALS['cron'])), array(array(), 0));
$GLOBALS['options']['honeill_ul_weekly'] = '';
$N::sync_schedule();
check('turning the summary off removes the booking', $GLOBALS['cleared'], array('honeill_ul_weekly_summary'));
$GLOBALS['event'] = false;

// Each summary starts where the last one stopped, however late that one was.
$GLOBALS['options']['honeill_ul_weekly'] = '1';
$summary = static function () use ($N): array {
    $GLOBALS['mails'] = array();
    $N::send_weekly();
    return array($GLOBALS['wpdb']->given[0], count($GLOBALS['mails']));
};
$GLOBALS['wpdb']->found = array((object) (array('logged_at' => gmdate('Y-m-d H:i:s')) + $row));
$near = static function (string $time, int $ago): bool { return abs(time() - $ago - (int) strtotime($time . ' UTC')) < 5; };
list($from, $sent) = $summary();
check('the first weekly summary is of the last seven days', array($near($from, 7 * 86400), $sent), array(true, 1));
$GLOBALS['options']['honeill_ul_weekly_since'] = $long_ago = gmdate('Y-m-d H:i:s', time() - 10 * 86400);
$GLOBALS['mail_fails'] = true;
check('one that goes out late has everything since the last one', $summary(), array($long_ago, 1));
unset($GLOBALS['mail_fails']);
check('and so has the next when that one couldn\'t be sent', $summary(), array($long_ago, 1));
$GLOBALS['wpdb']->found = array();
list($from, $sent) = $summary();
check('after one that was sent, the next repeats nothing', array($near($from, 0), $sent), array(true, 0));
$GLOBALS['options']['honeill_ul_weekly_since'] = $long_ago;
$summary();
check('a week without changes counts as told', $near($GLOBALS['options']['honeill_ul_weekly_since'], 0), true);
$GLOBALS['options']['honeill_ul_weekly'] = '';

// The plugin boots the logger with the webhook as a secret (see the bottom of honeill-update-log.php).
preg_match("/Honeill_UL_Logger::boot\\((static function \\(\\) \\{.*?\\})\\);/s", file_get_contents(__DIR__ . '/../honeill-update-log.php'), $m);
Honeill_UL_Logger::boot(eval('return ' . $m[1] . ';'));
$GLOBALS['options']['honeill_ul_log_level'] = array('level' => 4, 'until' => time() + 60);
Honeill_UL_Logger::error('webhook_failed', 'cURL error 28 for https://hooks.slack.com/services/T/B/secret', array('error' => 'Failed https://hooks.slack.com/services/T/B/secret'));
$last = end($GLOBALS['wpdb']->rows);
check('a webhook address in an error is redacted before it reaches Diagnostics', array(strpos($last['message'] . $last['context'], 'secret'), strpos($last['message'], '[redacted]') !== false), array(false, true));

// --- Public API contract: never rename or remove in a minor release. ----------------------------------
foreach (array('query', 'clean_filters', 'build_where', 'events', 'types', 'version_label', 'csv_safe', 'prune', 'site_health') as $method) {
    check("public method Honeill_UL::{$method}() exists", is_callable(array($L, $method)), true);
}
check('event keys', array_keys($L::events()), array('install', 'update', 'activate', 'deactivate', 'delete', 'cleared'));
check('type keys', array_keys($L::types()), array('plugin', 'theme', 'core'));

// --- Feature counts: exactly the keys the telemetry server accepts, nothing else. ----------------
$m = Honeill_UL::telemetry_metrics(array());
check('feature counts send only the agreed keys', array_keys($m), array('entries_7d', 'failures_7d', 'alerts', 'webhook', 'weekly_summary', 'retention_days'));
check('feature counts never include the webhook address', is_bool($m['webhook']) && in_array($m['alerts'], array('off', 'failures', 'all'), true), true);

// Names from before 1.7.0 (includes/deprecated.php) keep working.
check('the class\'s earlier name still reaches its public methods', array(Honeill_Update_Log::version_label('1.2', '1.3'), array_keys(Honeill_Update_Log::events()), Honeill_Update_Log::VERSION), array(Honeill_UL::version_label('1.2', '1.3'), array_keys(Honeill_UL::events()), Honeill_UL::VERSION));
$GLOBALS['old_action'] = null;
add_action('honeill_update_log_logged', function ($entry) { $GLOBALS['old_action'] = $entry; });
do_action('honeill_ul_logged', array('event' => 'update', 'item_name' => 'Example'));
check('callbacks on the earlier action name still run, with the entry', $GLOBALS['old_action'], array('event' => 'update', 'item_name' => 'Example'));
check('the readme\'s Stable tag and the plugin header agree', preg_match('/^Stable tag: (\S+)$/m', (string) file_get_contents(dirname(__DIR__) . '/readme.txt'), $m) === 1 ? $m[1] : '', HONEILL_UL_VERSION);
$GLOBALS['options']['honeill_ul_old_table'] = '1';
$GLOBALS['wpdb']->rows = array();
Honeill_UL::fit('x', 1);
$table = (new ReflectionMethod('Honeill_UL', 'table'));
$table->setAccessible(true);
check('a site whose database refused the rename keeps using its original table', $table->invoke(null), 'wp_honeill_update_log');
unset($GLOBALS['options']['honeill_ul_old_table']);
check('every other site uses the renamed table', $table->invoke(null), 'wp_honeill_ul_entries');

// The one-time upgrade has its own stand-ins, so it runs in its own process
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/upgrade.php'), $upgrade_failed);
$failures += $upgrade_failed ? 1 : 0;
// So have the checks of what every HONeill plugin shares
foreach (array('telemetry', 'logger', 'uninstall') as $shared) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $shared . '.php'), $shared_failed);
    $failures += $shared_failed ? 1 : 0;
}
// The old-names feature count needs hooks that behave as WordPress's do, so it has its own stand-ins as well
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/old-names.php'), $old_names_failed);
$failures += $old_names_failed ? 1 : 0;

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
