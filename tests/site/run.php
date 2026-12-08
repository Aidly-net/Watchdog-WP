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

if (!defined('AIDLY_INCIDENT_ALERTS_VERSION')) {
    fwrite(STDERR, "The Aidly Incident Alerts plugin is not active on this site.\n");
    exit(1);
}

require_once __DIR__ . '/Runner.php';

$aidly_incident_alerts_args = isset($args) && is_array($args) ? $args : [];
$aidly_incident_alerts_verbose = in_array('--verbose', $aidly_incident_alerts_args, true);
$aidly_incident_alerts_filter = '';
foreach ($aidly_incident_alerts_args as $aidly_incident_alerts_arg) {
    if ('--verbose' !== $aidly_incident_alerts_arg) {
        $aidly_incident_alerts_filter = (string) $aidly_incident_alerts_arg;
        break;
    }
}

$aidly_incident_alerts_results = \AidlyIncidentAlerts\Agent\SelfTest\Runner::run($aidly_incident_alerts_filter);
echo \AidlyIncidentAlerts\Agent\SelfTest\Runner::text($aidly_incident_alerts_results, $aidly_incident_alerts_verbose);

$aidly_incident_alerts_summary = \AidlyIncidentAlerts\Agent\SelfTest\Runner::summarize($aidly_incident_alerts_results);
if ($aidly_incident_alerts_summary['fail'] + $aidly_incident_alerts_summary['error'] > 0) {
    if (class_exists('WP_CLI')) {
        WP_CLI::halt(1);
    }
    exit(1);
}
