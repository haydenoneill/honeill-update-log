<?php
/**
 * Names from before 1.7.0, kept working so code written for them doesn't break. Each one hands
 * straight over to its honeill_ul_ / Honeill_UL replacement. They are removed in a later major
 * release, once every known site has moved to the new names.
 */

if (!defined('ABSPATH')) {
    exit;
}

// The main class under its earlier name: Honeill_Update_Log::query(), ::clean_filters(), ::events(), ::types(), ::version_label(), ::prune().
class_alias('Honeill_UL', 'Honeill_Update_Log');

// Filters the plugin asks: callbacks still attached to an old name are run, with WordPress's deprecation notice for developers.
foreach (array('can_clear', 'log_days', 'log_max_rows', 'telemetry_metrics') as $honeill_ul_name) {
    add_filter('honeill_ul_' . $honeill_ul_name, static function ($value) use ($honeill_ul_name) {
        return apply_filters_deprecated('honeill_update_log_' . $honeill_ul_name, array($value), '1.7.0', 'honeill_ul_' . $honeill_ul_name);
    });
}
unset($honeill_ul_name);

// The action fired after each entry is written.
add_action('honeill_ul_logged', static function ($entry) {
    do_action_deprecated('honeill_update_log_logged', array($entry), '1.7.0', 'honeill_ul_logged');
});

/**
 * Notes that something on the site used one of these names today, so the old names are only removed
 * once nobody relies on them. The date only — never which name, what used it or how often — and only
 * when the site agreed to share this feature count. Both options it reads load with the others, so a
 * site that shares nothing pays no database query. Nothing here touches how the old names are answered.
 */
function honeill_ul_note_old_name() {
    $today = gmdate('Ymd');
    if (get_option('honeill_ul_old_names_day', '') !== $today && Honeill_UL_Telemetry::shares_list(2)) {
        update_option('honeill_ul_old_names_day', $today, true);
    }
}

// The old hooks callbacks are still attached to: WordPress announces each use. The class's earlier name
// can't be seen this way (an alias leaves no trace), so the count says nothing about it.
add_action('deprecated_hook_run', static function ($name) {
    if (strpos((string) $name, 'honeill_update_log_') === 0) {
        honeill_ul_note_old_name();
    }
});

// The feature count itself: yes or no for the last 30 days.
add_filter('honeill_ul_telemetry_metrics', static function ($metrics) {
    if (!Honeill_UL_Telemetry::shares_list(2)) {
        return $metrics;
    }
    return array_merge((array) $metrics, array('old_names' => (string) get_option('honeill_ul_old_names_day', '') > gmdate('Ymd', time() - 30 * DAY_IN_SECONDS)));
});
