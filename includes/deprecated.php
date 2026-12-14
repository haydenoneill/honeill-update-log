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
