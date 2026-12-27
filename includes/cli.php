<?php
/**
 * WP-CLI: wp honeill-update-log list | prune | diagnostics [clear].
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read the plugin, theme and core change log.
 */
final class Honeill_UL_CLI
{
    /**
     * List log entries, newest first.
     *
     * ## OPTIONS
     *
     * [--event=<event>]
     * : install, update, activate, deactivate, delete or cleared.
     *
     * [--type=<type>]
     * : plugin, theme or core.
     *
     * [--from=<date>]
     * : Entries on or after this date (YYYY-MM-DD, site time).
     *
     * [--to=<date>]
     * : Entries on or before this date (YYYY-MM-DD, site time).
     *
     * [--search=<text>]
     * : Match the item's name or folder.
     *
     * [--limit=<number>]
     * : How many entries. Default 50.
     *
     * [--format=<format>]
     * : table, csv, json or yaml. Default table.
     *
     * ## EXAMPLES
     *
     *     wp honeill-update-log list --type=plugin --event=update --limit=20
     *
     * @subcommand list
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function list_($args, $assoc): void
    {
        $filters = Honeill_UL::clean_filters($assoc);
        foreach (array('event', 'type', 'from', 'to') as $name) {
            if (($assoc[$name] ?? '') !== '' && $filters[$name] === '') { // left out, it would list everything
                WP_CLI::error("Not a value --{$name} takes: {$assoc[$name]}. See wp help honeill-update-log list.");
            }
        }
        $limit = max(1, min(10000, (int) ($assoc['limit'] ?? 50)));
        $result = Honeill_UL::query($filters, $limit);

        $items = array();
        foreach ($result['rows'] as $row) {
            $items[] = array(
                'when' => get_date_from_gmt($row->logged_at),
                'event' => $row->event,
                'type' => $row->item_type,
                'item' => $row->item_name,
                'version' => Honeill_UL::version_label($row->version_from, $row->version_to),
                'success' => $row->success ? 'yes' : 'no',
                'by' => $row->user_name,
            );
        }

        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $items, array('when', 'event', 'type', 'item', 'version', 'success', 'by'));
    }

    /**
     * Delete entries past the retention period or row limit now, instead of waiting for the daily clean-up.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function prune($args, $assoc): void
    {
        Honeill_UL::prune();
        WP_CLI::success('Old entries pruned.');
    }

    /**
     * Show Update Log's own diagnostics (not the update log), or empty them.
     *
     * ## OPTIONS
     *
     * [<action>]
     * : "clear" empties the diagnostics.
     *
     * [--limit=<limit>]
     * : How many entries. Default 50.
     *
     * [--format=<format>]
     * : table, json or csv. Default table.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function diagnostics($args, $assoc): void
    {
        Honeill_UL_Logger::cli($args, $assoc);
    }
}
