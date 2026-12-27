<?php
/**
 * Stand-in for WordPress's wp-admin/includes/upgrade.php in tests/run.php (ABSPATH is the tests folder there):
 * dbDelta() "makes" the fake database's table and counts how often it was asked to. $GLOBALS['dbdelta_error'] is why it can't.
 */
function dbDelta($sql) {
    $GLOBALS['dbdelta'] = ($GLOBALS['dbdelta'] ?? 0) + 1;
    $GLOBALS['wpdb']->last_error = $GLOBALS['dbdelta_error'] ?? '';
    $GLOBALS['wpdb']->missing = $GLOBALS['wpdb']->last_error !== '';
    return array();
}
