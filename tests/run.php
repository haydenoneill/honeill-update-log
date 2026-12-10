<?php
/**
 * Logic checks for the parts of the plugin that don't need a WordPress install.
 * WordPress functions are replaced by small stand-ins below. Run: php tests/run.php
 */

define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);

function add_action(...$a) {}
function add_filter(...$a) {}
function register_activation_hook(...$a) {}
function register_deactivation_hook(...$a) {}
function __($s) { return $s; }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function absint($n) { return abs((int) $n); }
function wp_check_invalid_utf8($s) { return mb_check_encoding($s, 'UTF-8') ? $s : ''; }
function get_gmt_from_date($local) { return gmdate('Y-m-d H:i:s', strtotime($local . ' Europe/London')); }

final class Honeill_Update_Log_Telemetry
{
    public static function boot(...$a) {}
}

$source = file_get_contents(__DIR__ . '/../honeill-update-log.php');
$source = substr($source, 0, strpos($source, "if (defined('WP_CLI') && WP_CLI) {\n    /**"));
eval('?>' . $source);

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

$L = 'Honeill_Update_Log';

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

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
