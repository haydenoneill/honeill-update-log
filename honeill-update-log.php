<?php
/**
 * Plugin Name: HONeill Update Log
 * Description: Know exactly what changed and when. Logs every plugin and theme install, update, activation, deactivation and deletion, and WordPress core updates — with who did it, the from/to version, and whether it worked — all viewable, filterable and exportable under Tools.
 * Version: 1.8.5
 * Author: Hayden O'Neill
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: honeill-update-log
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * HONeill Update Log is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or (at your option) any
 * later version. It is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR
 * A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 */

if (!defined('ABSPATH')) {
    exit;
}

const HONEILL_UL_VERSION = '1.8.5';
const HONEILL_UL_FILE = __FILE__;

require_once __DIR__ . '/includes/upgrade.php';
honeill_ul_upgrade();

require_once __DIR__ . '/includes/capture.php';
require_once __DIR__ . '/includes/query.php';
require_once __DIR__ . '/includes/privacy.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/health.php';
require_once __DIR__ . '/includes/export.php';
require_once __DIR__ . '/includes/help.php';
require_once __DIR__ . '/includes/core.php';
if (defined('WP_CLI') && WP_CLI) {
    require_once __DIR__ . '/includes/cli.php';
}

require_once __DIR__ . '/includes/telemetry.php';
Honeill_UL_Telemetry::boot(__FILE__, Honeill_UL::VERSION, array('tools_page_honeill-update-log'), array(
    1 => static function () {
        return __('how many changes and failed changes were logged in the past week, which alerts are switched on (email, a webhook and the weekly summary), and how long entries are kept', 'honeill-update-log');
    },
    2 => static function () {
        return __('whether anything on the site still uses the names this plugin\'s action and filters had before version 1.7.0 (yes or no, never which or how often)', 'honeill-update-log');
    },
));
add_filter('honeill_ul_telemetry_metrics', array('Honeill_UL', 'telemetry_metrics'));
require_once __DIR__ . '/includes/logger.php';
Honeill_UL_Logger::boot(static function () {
    return array((string) get_option('honeill_ul_notify_webhook', '')); // webhook URLs work like passwords
});
require_once __DIR__ . '/includes/notifications.php';
Honeill_UL_Notifications::boot();
require_once __DIR__ . '/includes/deprecated.php';

add_filter('plugin_action_links_' . plugin_basename(__FILE__), array('Honeill_UL', 'action_links'));
add_filter('network_admin_plugin_action_links_' . plugin_basename(__FILE__), array('Honeill_UL', 'action_links'));
register_activation_hook(__FILE__, array('Honeill_UL', 'activate'));
register_deactivation_hook(__FILE__, array('Honeill_UL', 'deactivate'));
Honeill_UL::boot();
