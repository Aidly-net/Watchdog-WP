<?php
/**
 * WP-CLI entry point. Run from the WordPress root on any site where the plugin is active:
 *
 *   wp eval-file wp-content/plugins/<plugin-dir>/tests/site/run.php [name-filter] [--verbose]
 *
 * Exits non-zero when any test fails, so it can be used in deploy scripts.
 */

if (!defined('ABSPATH')) {
    fwrite(STDERR, "Run this file through WordPress: wp eval-file tests/site/run.php\n");
    exit(1);
}

if (!defined('WEBSITE_WATCHDOG_VERSION')) {
    fwrite(STDERR, "The Website Watchdog plugin is not active on this site.\n");
    exit(1);
}

require_once __DIR__ . '/Runner.php';

$aidly_website_watchdog_args = isset($args) && is_array($args) ? $args : [];
$aidly_website_watchdog_verbose = in_array('--verbose', $aidly_website_watchdog_args, true);
$aidly_website_watchdog_filter = '';
foreach ($aidly_website_watchdog_args as $aidly_website_watchdog_arg) {
    if ('--verbose' !== $aidly_website_watchdog_arg) {
        $aidly_website_watchdog_filter = (string) $aidly_website_watchdog_arg;
        break;
    }
}

$aidly_website_watchdog_results = \WebsiteWatchdog\Agent\SelfTest\Runner::run($aidly_website_watchdog_filter);
echo \WebsiteWatchdog\Agent\SelfTest\Runner::text($aidly_website_watchdog_results, $aidly_website_watchdog_verbose);

$aidly_website_watchdog_summary = \WebsiteWatchdog\Agent\SelfTest\Runner::summarize($aidly_website_watchdog_results);
if ($aidly_website_watchdog_summary['fail'] + $aidly_website_watchdog_summary['error'] > 0) {
    if (class_exists('WP_CLI')) {
        WP_CLI::halt(1);
    }
    exit(1);
}
